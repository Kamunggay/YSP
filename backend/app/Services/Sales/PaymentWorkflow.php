<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Http\Requests\Stage3FinanceInput;
use App\Http\Resources\BuyerResource;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\SalesInvoiceResource;
use App\Http\Resources\SalesOrderResource;
use App\Models\ActionReceipt;
use App\Models\CustomerRelease;
use App\Models\EvidenceRecord;
use App\Models\FinancialResolutionObligation;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PaymentHistory;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoStockReservation;
use App\Models\User;
use App\Models\VerifiedPaymentReference;
use App\Services\Authority\ChapterAuthority;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Sales\Participants\ProcessDueSoDeadlinesParticipantInterface;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use App\Services\Shared\SnapshotPage;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PaymentWorkflow
{
    public const ACTIONS = [
        'recordPaymentSubmission' => 'payments.submit',
        'verifyPaymentAndIssueOr' => 'payments.verify',
        'rejectPaymentSubmission' => 'payments.verify',
        'allocatePaymentCredit' => 'payments.allocate',
    ];

    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly SoDemandTransitionService $transitions,
        private readonly ProcessDueSoDeadlinesService $deadlines,
        private readonly ProcessDueSoDeadlinesParticipantInterface $deadlineParticipant,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    public function listPaymentAccountCandidates(Request $request): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'q', 'channel']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $search = $this->parseSearch($selectors['q'] ?? null);
        $channel = $selectors['channel'] ?? 'all';

        if (! in_array($channel, ['all', ...Stage3FinanceInput::CHANNELS], true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported payment channel selector.');
        }

        $now = CarbonImmutable::instance(now('UTC'))->utc();
        $policies = SalesFinancePolicyResolver::lockChapterPolicies($chapterId);
        $blockers = [];
        $policy = SalesFinancePolicyResolver::findEffectivePolicy(
            $policies,
            'payment_accounts',
            'FINANCE',
            'PaymentAccountsPolicyValue',
            null,
            $now,
            $blockers,
        );
        if ($blockers !== [] || $policy === null) {
            return response()->json([
                'request_id' => (string) Str::uuid(),
                'error' => [
                    'code' => 'setup_blocked',
                    'message' => 'Approved payment_accounts policy is missing or not effective for this chapter.',
                    'blockers' => $blockers,
                ],
            ], 409)->header('Cache-Control', 'no-store');
        }

        $candidates = [];
        foreach (SalesFinancePolicyResolver::activeAccountsFromPolicy($policy, $chapterId) as $candidate) {
            if ($channel !== 'all' && $candidate['channel'] !== $channel) {
                continue;
            }
            if ($search !== null) {
                $haystacks = [
                    $candidate['account_code'],
                    $candidate['label'],
                    $candidate['treasury_or_account_holder'],
                    $candidate['masked_account_number'],
                ];
                $matched = false;
                foreach ($haystacks as $h) {
                    if (is_string($h) && $h !== '' && mb_stripos($h, $search) !== false) {
                        $matched = true;

                        break;
                    }
                }
                if (! $matched) {
                    continue;
                }
            }
            $candidates[] = $candidate;
        }

        usort($candidates, static function (array $a, array $b): int {
            return strcmp($a['account_code'], $b['account_code'])
                ?: strcmp($a['payment_account_id'], $b['payment_account_id']);
        });

        return SnapshotPage::response(
            $request,
            $chapterId,
            'candidates:payment-accounts',
            ['q' => $search, 'channel' => $channel],
            $limit,
            $selectors['cursor'] ?? null,
            $candidates,
            max(1, (int) $authority->chapter->version + (int) $policy->policy_version),
        )->header('Cache-Control', 'no-store');
    }

    public function list(Request $request): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'q', 'so_id', 'status', 'channel', 'eligible_for']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $search = $this->parseSearch($selectors['q'] ?? null);
        $soId = isset($selectors['so_id']) ? OpeningDraftInput::requireUuid($selectors['so_id'], 'sales order identifier') : null;
        $status = $selectors['status'] ?? null;
        $channel = $selectors['channel'] ?? 'all';
        $eligibleFor = $selectors['eligible_for'] ?? null;

        if ($status !== null && ! in_array($status, ['pending_verification', 'verified', 'rejected'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported payment status selector.');
        }
        if (! in_array($channel, ['all', ...Stage3FinanceInput::CHANNELS], true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported payment channel selector.');
        }
        if ($eligibleFor !== null && ! in_array($eligibleFor, ['verify', 'reject', 'allocate', 'print'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported eligible_for selector.');
        }

        $query = Payment::where('chapter_id', $chapterId)
            ->whereNotNull('so_id')
            ->with(['allocations'])
            ->withSum('refundAdjustments as refunded_unallocated_credit', 'unallocated_credit_reduction_php')
            ->orderByDesc('submitted_at')
            ->orderBy('id');

        if ($soId !== null) {
            $query->where('so_id', $soId);
        }
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($channel !== 'all') {
            $query->where('channel', $channel);
        }

        $rows = $query->sharedLock()->get();
        $items = [];
        foreach ($rows as $payment) {
            if ($eligibleFor !== null && ! $this->isEligibleFor($payment, $eligibleFor)) {
                continue;
            }
            if ($search !== null && ! $this->matchesSearch($payment, $search)) {
                continue;
            }
            $items[] = PaymentResource::serialize($payment, $authority);
        }

        $snapshotVersion = max(1, (int) $authority->chapter->version + (int) $rows->sum(fn (Payment $p) => (int) $p->version));

        return SnapshotPage::response(
            $request,
            $chapterId,
            'payments:list',
            ['q' => $search, 'so_id' => $soId, 'status' => $status, 'channel' => $channel, 'eligible_for' => $eligibleFor],
            $limit,
            $selectors['cursor'] ?? null,
            $items,
            $snapshotVersion,
        )->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $paymentId): JsonResponse
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $payment = $this->findPayment($request, $paymentId, 'shared');

        return response()
            ->json(['data' => PaymentResource::serialize($payment, $authority)])
            ->header('Cache-Control', 'no-store');
    }

    public function history(Request $request, string $paymentId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $payment = $this->findPayment($request, $paymentId, 'shared');

        $entries = PaymentHistory::where('chapter_id', $authority->chapter->id)
            ->where('payment_id', $payment->id)
            ->orderByDesc('sequence_no')
            ->orderByDesc('id')
            ->sharedLock()
            ->get()
            ->map(fn (PaymentHistory $entry) => PaymentResource::historyArray($entry))
            ->values()
            ->all();

        return SnapshotPage::response(
            $request,
            $authority->chapter->id,
            'payments:history:'.$payment->id,
            ['payment_id' => $payment->id],
            $limit,
            $selectors['cursor'] ?? null,
            $entries,
            (int) $payment->version,
        )->header('Cache-Control', 'no-store');
    }

    public function related(Request $request, string $paymentId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $payment = $this->findPayment($request, $paymentId, 'shared');
        $chapterId = $authority->chapter->id;

        $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($payment->so_id)->sharedLock()->first();
        $si = SalesInvoice::where('chapter_id', $chapterId)->where('so_id', $payment->so_id)->sharedLock()->first();
        $obligations = FinancialResolutionObligation::where('chapter_id', $chapterId)
            ->where('so_id', $payment->so_id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->sharedLock()
            ->get();

        $records = [];
        if ($so) {
            $records[] = [
                'kind' => 'sales_order',
                'id' => $so->id,
                'reference' => $so->so_reference,
                'material_version' => (int) ($so->material_version ?? 1),
                'state' => (string) $so->status,
            ];
        }
        if ($si) {
            $records[] = [
                'kind' => 'sales_invoice',
                'id' => $si->id,
                'reference' => $si->si_reference,
                'material_version' => (int) $si->material_version,
                'state' => (string) $si->status,
            ];
        }
        foreach ($obligations as $obl) {
            $records[] = [
                'kind' => 'financial_resolution_obligation',
                'id' => $obl->id,
                'reference' => null,
                'material_version' => 1,
                'state' => (string) ($obl->status ?? 'pending_stage4_resolution'),
            ];
        }
        $allocationIds = $payment->allocations->where('chapter_id', $chapterId)
            ->pluck('id')
            ->all();

        $releases = CustomerRelease::where('chapter_id', $chapterId)
            ->where('so_id', $payment->so_id)
            ->where('status', 'posted')
            ->orderBy('created_at')
            ->orderBy('id')
            ->sharedLock()
            ->get();
        foreach ($releases as $rel) {
            if (! collect($rel->line_coverages_json)->contains(
                static fn (array $coverage): bool => array_intersect($coverage['source_allocation_ids'] ?? [], $allocationIds) !== [],
            )) {
                continue;
            }

            $records[] = [
                'kind' => 'customer_release',
                'id' => $rel->id,
                'reference' => $rel->dr_reference,
                'material_version' => (int) $rel->material_version,
                'state' => (string) $rel->status,
            ];
        }

        return SnapshotPage::response(
            $request,
            $chapterId,
            'payments:related:'.$payment->id,
            ['payment_id' => $payment->id],
            $limit,
            $selectors['cursor'] ?? null,
            $records,
            (int) $payment->version,
        )->header('Cache-Control', 'no-store');
    }

    public function printHtml(Request $request, string $paymentId): Response
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $payment = $this->findPayment($request, $paymentId, 'shared');
        $html = view('sales.payment-print', [
            'payment' => PaymentResource::serialize($payment, $authority),
            'chapter' => (string) ($authority->chapter->name ?? $authority->chapter->code),
        ])->render();

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function financialSummary(Request $request, string $soId): JsonResponse
    {
        RepfInput::selectors($request);
        $soUuid = OpeningDraftInput::requireUuid($soId, 'sales order identifier');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;

        $so = SalesOrder::where('chapter_id', $chapterId)
            ->whereKey($soUuid)
            ->with([
                'lines', 'salesInvoice', 'payments.allocations', 'financialResolutionObligations',
                'payments' => fn ($query) => $query->withSum('refundAdjustments as refunded_unallocated_credit', 'unallocated_credit_reduction_php'),
            ])
            ->sharedLock()
            ->first();

        if (! $so) {
            throw new ContractException(404, 'resource_not_found', 'Sales Order not found.');
        }

        $si = $so->salesInvoice;
        $netDue = $si !== null ? BcMath::format((string) $si->net_invoice_due_php, 2) : '0.00';

        $pending = '0.00';
        $verifiedTotal = '0.00';
        $allocatedTotal = '0.00';
        $unallocatedTotal = '0.00';
        $fundingTotal = '0.00';
        $consumedTotal = '0.00';
        $availableTotal = '0.00';
        $verifiedReceipts = [];

        $verifiedPayments = $so->payments->where('status', 'verified')->sortBy('actual_received_at')->values();
        foreach ($so->payments as $p) {
            if ($p->status === 'pending_verification') {
                $pending = BcMath::add($pending, (string) $p->amount_php);
            }
        }

        $verifiedAllocs = $verifiedPayments->flatMap(fn (Payment $p) => $p->allocations);
        foreach ($verifiedPayments as $vp) {
            $verifiedTotal = BcMath::add($verifiedTotal, (string) $vp->amount_php);
            $allocatedTotal = BcMath::add($allocatedTotal, (string) $vp->allocated_total_php);
            $unallocated = $vp->availableUnallocatedCredit();
            $unallocatedTotal = BcMath::add($unallocatedTotal, $unallocated);
            $verifiedReceipts[] = [
                'payment_id' => $vp->id,
                'or_reference' => $vp->or_reference,
                'channel' => $vp->channel,
                'amount_php' => BcMath::format((string) $vp->amount_php, 2),
                'allocated_amount_php' => BcMath::format((string) $vp->allocated_total_php, 2),
                'unallocated_amount_php' => $unallocated,
                'actual_received_at' => $vp->actual_received_at->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'independent_reconciliation_required' => (bool) $vp->independent_reconciliation_required,
            ];
        }

        $lineSummaries = $so->lines->sortBy('line_number')->values()->map(function (SalesOrderLine $line) use ($verifiedAllocs, &$fundingTotal, &$consumedTotal, &$availableTotal) {
            $lineAllocs = $verifiedAllocs->where('so_line_id', $line->id);
            $lineAllocated = '0.00';
            $lineFunding = '0.00';
            $lineConsumed = '0.00';
            $lineAvailable = '0.00';

            foreach ($lineAllocs as $al) {
                $amt = BcMath::format((string) $al->amount_php, 2);
                $lineAllocated = BcMath::add($lineAllocated, $amt);
                if ($al->purpose === 'procurement_funding') {
                    $lineFunding = BcMath::add($lineFunding, $amt);
                }
                $lineConsumed = BcMath::add($lineConsumed, (string) $al->consumed_release_coverage_php);
                $lineAvailable = BcMath::add($lineAvailable, (string) $al->unconsumed_release_coverage_php);
            }

            $fundingTotal = BcMath::add($fundingTotal, $lineFunding);
            $consumedTotal = BcMath::add($consumedTotal, $lineConsumed);
            $availableTotal = BcMath::add($availableTotal, $lineAvailable);

            return [
                'so_line_id' => $line->id,
                'line_number' => (int) $line->line_number,
                'variant_id' => $line->variant_id,
                'demand_state' => (string) ($line->demand_state ?? 'unsplit'),
                'line_net_php' => BcMath::format((string) ($line->line_net_php ?? '0.00'), 2),
                'approved_procurement_cost_php' => $line->approved_procurement_cost_php !== null
                    ? BcMath::format((string) $line->approved_procurement_cost_php, 2)
                    : null,
                'allocated_credit_php' => BcMath::format($lineAllocated, 2),
                'procurement_funding_designated_php' => BcMath::format($lineFunding, 2),
                'release_coverage_consumed_php' => BcMath::format($lineConsumed, 2),
                'release_coverage_available_php' => BcMath::format($lineAvailable, 2),
                'isolated_to_line' => true,
            ];
        })->all();

        $remainingDue = BcMath::format(BcMath::max('0.00', BcMath::sub($netDue, $verifiedTotal)), 2);

        return response()
            ->json([
                'data' => [
                    'so_id' => $so->id,
                    'chapter_id' => $chapterId,
                    'so_reference' => $so->so_reference,
                    'so_status' => (string) $so->status,
                    'currency' => 'PHP',
                    'sales_invoice' => $si ? SalesInvoiceResource::brief($si) : null,
                    'net_invoice_due_php' => $netDue,
                    'pending_unverified_amount_php' => BcMath::format($pending, 2),
                    'total_verified_received_php' => BcMath::format($verifiedTotal, 2),
                    'total_allocated_credit_php' => BcMath::format($allocatedTotal, 2),
                    'total_unallocated_credit_php' => BcMath::format($unallocatedTotal, 2),
                    'total_procurement_funding_designated_php' => BcMath::format($fundingTotal, 2),
                    'total_release_coverage_consumed_php' => BcMath::format($consumedTotal, 2),
                    'total_release_coverage_available_php' => BcMath::format($availableTotal, 2),
                    'remaining_balance_due_php' => $remainingDue,
                    'verified_official_receipts' => $verifiedReceipts,
                    'lines' => $lineSummaries,
                    'financial_resolution_obligations' => $so->financialResolutionObligations
                        ->sortBy('created_at')
                        ->values()
                        ->map(fn (FinancialResolutionObligation $o) => SalesOrderResource::obligationArray($o))
                        ->all(),
                ],
            ])
            ->header('Cache-Control', 'no-store');
    }

    public function submit(Request $request, string $actionKey): JsonResponse
    {
        $input = Stage3FinanceInput::write($request, 'recordPaymentSubmission');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();

        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'recordPaymentSubmission',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256(['recordPaymentSubmission', $input]);
        $receipts = ActionReceipt::where($scope);

        if ($existing = (clone $receipts)->first()) {
            return $this->replay($existing, $fingerprint, $authority);
        }

        try {
            return DB::transaction(function () use ($input, $chapterId, $actor, $authority, $actionKey, $scope, $fingerprint, $receipts): JsonResponse {
                if ($existing = (clone $receipts)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint, $authority);
                }

                $so = SalesOrder::where('chapter_id', $chapterId)
                    ->whereKey($input['so_id'])
                    ->lockForUpdate()
                    ->first();

                if (! $so) {
                    throw new ContractException(404, 'resource_not_found', 'Sales Order not found.');
                }

                $now = CarbonImmutable::instance(now('UTC'))->utc();

                $policies = SalesFinancePolicyResolver::lockChapterPolicies($chapterId);
                $blockers = [];
                $accountsPolicy = SalesFinancePolicyResolver::findEffectivePolicy(
                    $policies,
                    'payment_accounts',
                    'FINANCE',
                    'PaymentAccountsPolicyValue',
                    null,
                    $now,
                    $blockers,
                );
                if ($blockers !== [] || $accountsPolicy === null) {
                    throw SalesFinancePolicyResolver::conflict(
                        'setup_blocked',
                        'FINANCE-approved payment_accounts policy is required before recording payment submissions.',
                        null,
                        $blockers,
                    );
                }

                $accountCandidate = collect(SalesFinancePolicyResolver::activeAccountsFromPolicy($accountsPolicy, $chapterId))
                    ->firstWhere('payment_account_id', $input['payment_account_id']);
                if ($accountCandidate === null || $accountCandidate['channel'] !== $input['channel']) {
                    throw OpeningDraftInput::invalidInput([
                        RepfInput::field('/payment_account_id', 'Select an active FINANCE-approved chapter payment account matching the channel.'),
                    ]);
                }

                if (! in_array($so->status, ['approved', 'partially_fulfilled', 'fulfilled'], true)) {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'Payments can only be submitted against active approved Sales Orders.',
                        null,
                    );
                }

                $si = SalesInvoice::where('chapter_id', $chapterId)
                    ->where('so_id', $so->id)
                    ->sharedLock()
                    ->first();

                $paymentId = (string) Str::uuid();
                $directFinanceCash = $input['channel'] === 'cash'
                    && (bool) $input['direct_finance_cash_collection']
                    && $authority->allowsDuty('FINANCE');

                $submissionBinding = null;
                if ($input['evidence_id'] !== null) {
                    $boundPayment = Payment::where('chapter_id', $chapterId)
                        ->where('so_id', $so->id)
                        ->where('submission_evidence_binding->bytes->evidence_id', $input['evidence_id'])
                        ->sharedLock()
                        ->first(['id']);
                    if ($boundPayment !== null) {
                        throw SalesFinancePolicyResolver::conflict(
                            'evidence_mismatch',
                            'Submission evidence is already bound to another payment.',
                            null,
                        );
                    }

                    $submissionBinding = $this->bindEvidence(
                        $chapterId,
                        $actor->id,
                        'payment_submission_proof',
                        fn (EvidenceRecord $r): bool => $r->record_id === $so->id || $r->record_id === $paymentId,
                        (string) $input['evidence_id'],
                        (string) $input['evidence_version_id'],
                        (string) $input['evidence_sha256'],
                        1,
                        CarbonImmutable::parse((string) $input['buyer_paid_at'])->utc(),
                        $so->buyer_id,
                        (string) ($so->buyer_snapshot['display_name'] ?? $actor->full_name ?? 'Buyer'),
                        null,
                    );
                }

                $submittedByJson = BuyerResource::actor($actor, $actor->id);
                $payment = Payment::create([
                    'id' => $paymentId,
                    'chapter_id' => $chapterId,
                    'so_id' => $so->id,
                    'so_reference' => (string) $so->so_reference,
                    'si_id' => $si?->id,
                    'buyer_snapshot' => $so->buyer_snapshot,
                    'status' => 'pending_verification',
                    'version' => 1,
                    'material_version' => 1,
                    'currency' => 'PHP',
                    'channel' => $input['channel'],
                    'payment_account_id' => $accountCandidate['payment_account_id'],
                    'payment_account_snapshot' => SalesFinancePolicyResolver::accountSnapshot($accountCandidate),
                    'amount_php' => BcMath::format($input['amount_php'], 2),
                    'channel_transaction_reference' => $input['channel_transaction_reference'],
                    'buyer_paid_at' => CarbonImmutable::parse((string) $input['buyer_paid_at'])->utc(),
                    'actual_received_at' => null,
                    'or_reference' => null,
                    'direct_finance_cash_collection' => $directFinanceCash,
                    'independent_reconciliation_required' => false,
                    'grants_credit_authority' => false,
                    'grants_funding_authority' => false,
                    'grants_release_authority' => false,
                    'allocated_total_php' => '0.00',
                    'unallocated_credit_php' => '0.00',
                    'submission_evidence_binding' => $submissionBinding,
                    'verification_evidence_binding' => null,
                    'submitted_by' => $actor->id,
                    'submitted_by_json' => $submittedByJson,
                    'submitted_at' => $now,
                    'verified_by' => null,
                    'verified_by_json' => null,
                    'verified_at' => null,
                    'rejected_by' => null,
                    'rejected_by_json' => null,
                    'rejected_at' => null,
                    'rejection_reason' => null,
                    'so_line_effects' => [],
                    'notes' => $input['notes'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                PaymentHistory::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'payment_id' => $payment->id,
                    'sequence_no' => 1,
                    'version' => 1,
                    'material_version' => 1,
                    'action' => 'submitted',
                    'from_status' => null,
                    'to_status' => 'pending_verification',
                    'actor_json' => $submittedByJson,
                    'reason' => $input['notes'] ?? 'Payment proof submitted for Finance verification.',
                    'or_reference' => null,
                    'occurred_at' => $now,
                ]);

                $payment->load(['allocations']);
                $serialized = PaymentResource::serialize($payment, $authority);
                $fullResult = PaymentResource::serialize($payment, null);
                $operationId = (string) Str::uuid();

                ActionReceipt::create($scope + [
                    'id' => $operationId,
                    'fingerprint' => $fingerprint,
                    'status' => 201,
                    'result' => ['data' => [
                        'operation_id' => $operationId,
                        'chapter_id' => $chapterId,
                        'actor_id' => $actor->id,
                        'operation_name' => 'recordPaymentSubmission',
                        'action_key' => $actionKey,
                        'resource_kind' => 'payment',
                        'resource_id' => $payment->id,
                        'committed_version' => 1,
                        'committed_material_version' => 1,
                        'status_code' => 201,
                        'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
                        'outcome' => 'committed',
                        'result' => $fullResult,
                    ]],
                ]);

                $this->outbox->recordIntent(
                    'stage3.payment.changed.v1',
                    $chapterId,
                    $payment->id,
                    1,
                    1,
                    committedAt: $now,
                );

                return response()
                    ->json(['data' => $serialized], 201, ['X-Action-Replayed' => 'false'])
                    ->header('Cache-Control', 'no-store');
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = (clone $receipts)->sharedLock()->first();
            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $fingerprint, $authority);
        }
    }

    /**
     * PAY-07: Replacing payment_submission_proof in-place on an unverified Payment updates the
     * submission evidence binding and records evidence_reuploaded history WITHOUT bumping version.
     */
    public static function onSubmissionEvidenceReplaced(
        EvidenceRecord $record,
        EloquentCollection $blobs,
        User $actor,
        string $reason,
        DomainNotificationOutboxService $outbox,
    ): void {
        $firstBlob = $blobs->first();
        if ($record->purpose !== 'payment_submission_proof' || $firstBlob === null) {
            return;
        }

        $payments = Payment::where('chapter_id', $record->chapter_id)
            ->where(fn ($query) => $query->whereKey($record->record_id)->orWhere('so_id', $record->record_id))
            ->where('submission_evidence_binding->bytes->evidence_id', $record->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $payment = $payments->first();
        if ($payment === null || $payments->count() !== 1
            || $payment->status !== 'pending_verification'
            || data_get($payment->submission_evidence_binding, 'bytes.version_id') !== $firstBlob->supersedes_version_id) {
            throw new ContractException(409, 'target_locked', 'The evidence does not match an editable payment submission.');
        }

        $now = CarbonImmutable::instance(now('UTC'))->utc();
        $priorBinding = $payment->submission_evidence_binding;
        $updatedBinding = [
            'acknowledgment_id' => $priorBinding['acknowledgment_id'] ?? (string) Str::uuid(),
            'matched_by' => $actor->id,
            'matched_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'recipient_id' => null,
            'acknowledged_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'snapshot' => [
                'target' => ['purpose' => 'payment_submission_proof', 'record_id' => $record->record_id],
                'material_version' => (int) $payment->material_version,
                'sha256' => CanonicalJson::sha256(['evidence_reupload', $record->id, $firstBlob->version_id, $firstBlob->sha256_hash]),
            ],
            'bytes' => [
                'evidence_id' => $record->id,
                'version_id' => $firstBlob->version_id,
                'attachments' => $blobs->map(fn ($b) => ['attachment_id' => $b->id, 'sha256' => $b->sha256_hash])->values()->all(),
            ],
        ];

        $payment->update([
            'submission_evidence_binding' => $updatedBinding,
            'updated_at' => $now,
        ]);

        $seq = ((int) PaymentHistory::where('payment_id', $payment->id)->max('sequence_no')) + 1;
        PaymentHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $payment->chapter_id,
            'payment_id' => $payment->id,
            'sequence_no' => $seq,
            'version' => (int) $payment->version,
            'material_version' => (int) $payment->material_version,
            'action' => 'evidence_reuploaded',
            'from_status' => 'pending_verification',
            'to_status' => 'pending_verification',
            'actor_json' => BuyerResource::actor($actor, $actor->id),
            'reason' => $reason !== '' ? $reason : 'Payment submission evidence replaced before Finance verification.',
            'or_reference' => $payment->or_reference,
            'occurred_at' => $now,
        ]);

        $outbox->recordIntent(
            'stage3.payment.changed.v1',
            $payment->chapter_id,
            $payment->id,
            (int) $payment->version,
            (int) $payment->material_version,
            committedAt: $now,
        );
    }

    public function verify(Request $request, string $paymentId, string $actionKey): JsonResponse
    {
        $payUuid = OpeningDraftInput::requireUuid($paymentId, 'payment identifier');
        $input = Stage3FinanceInput::write($request, 'verifyPaymentAndIssueOr');

        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();

        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'verifyPaymentAndIssueOr',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256(['verifyPaymentAndIssueOr', $payUuid, $input]);
        $receipts = ActionReceipt::where($scope);

        if ($existing = (clone $receipts)->first()) {
            return $this->replay($existing, $fingerprint, $authority);
        }

        try {
            return DB::transaction(function () use ($payUuid, $input, $chapterId, $actor, $authority, $actionKey, $scope, $fingerprint, $receipts): JsonResponse {
                if ($existing = (clone $receipts)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint, $authority);
                }

                $now = $this->evaluatePaymentDeadlines($chapterId, $payUuid);

                $payment = Payment::where('chapter_id', $chapterId)
                    ->whereKey($payUuid)
                    ->with(['allocations'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $current = PaymentResource::serialize($payment, $authority);

                $policies = SalesFinancePolicyResolver::lockChapterPolicies($chapterId);
                $blockers = [];
                SalesFinancePolicyResolver::findEffectivePolicy(
                    $policies,
                    'reference_series',
                    'FINANCE',
                    'OrReferenceSeriesPolicyValue',
                    null,
                    $now,
                    $blockers,
                );
                $accountsPolicy = SalesFinancePolicyResolver::findEffectivePolicy(
                    $policies,
                    'payment_accounts',
                    'FINANCE',
                    'PaymentAccountsPolicyValue',
                    null,
                    $now,
                    $blockers,
                );
                if ($blockers !== [] || $accountsPolicy === null) {
                    throw SalesFinancePolicyResolver::conflict(
                        'setup_blocked',
                        'FINANCE-approved OR reference_series and payment_accounts policies are required before verifying payments.',
                        $current,
                        $blockers,
                    );
                }

                // GOV-07 independence: submitter cannot verify their own GCash submission;
                // direct Finance cash self-verification requires explicit flag + direct collection.
                $selfSubmitted = $payment->submitted_by === $actor->id;
                $directCashSelfVerify = $selfSubmitted
                    && $input['channel'] === 'cash'
                    && $payment->channel === 'cash'
                    && $payment->direct_finance_cash_collection === true
                    && $input['direct_finance_cash_self_verification'] === true;

                if ($selfSubmitted && ! $directCashSelfVerify) {
                    throw new ContractException(
                        403,
                        'independence_required',
                        'Submitter cannot verify their own GCash or non-direct payment submission under GOV-07.'
                    );
                }

                if ((int) $payment->version !== (int) $input['expected_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'version_conflict',
                        'Payment version changed; reload current Payment before verifying.',
                        $current,
                    );
                }
                if ((int) $payment->material_version !== (int) $input['expected_material_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'material_version_conflict',
                        'Payment material_version changed; reload current Payment before verifying.',
                        $current,
                    );
                }
                if ($payment->status !== 'pending_verification') {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'Only pending_verification payments can be verified.',
                        $current,
                    );
                }

                if (BcMath::comp($input['verified_amount_php'], (string) $payment->amount_php) !== 0) {
                    throw OpeningDraftInput::invalidInput([
                        RepfInput::field('/verified_amount_php', 'Verified amount must equal the submitted payment amount.'),
                    ]);
                }

                $accountCandidate = collect(SalesFinancePolicyResolver::activeAccountsFromPolicy($accountsPolicy, $chapterId))
                    ->firstWhere('payment_account_id', $input['payment_account_id']);
                if ($accountCandidate === null || $accountCandidate['channel'] !== $input['channel']) {
                    throw OpeningDraftInput::invalidInput([
                        RepfInput::field('/payment_account_id', 'Payment account must be active in approved payment_accounts policy and match channel.'),
                    ]);
                }

                $channelRef = $input['channel_transaction_reference'];
                if ($channelRef !== null) {
                    $dupExists = VerifiedPaymentReference::where('payment_account_id', $accountCandidate['payment_account_id'])
                        ->where('channel_transaction_reference', $channelRef)
                        ->lockForUpdate()
                        ->exists();
                    if ($dupExists) {
                        throw SalesFinancePolicyResolver::conflict(
                            'duplicate_payment_reference',
                            'Channel transaction reference is already verified for this payment account.',
                            null,
                        );
                    }
                }

                $newVer = (int) $payment->version + 1;
                $newMatVer = (int) $payment->material_version + 1;
                $actualReceivedAt = CarbonImmutable::parse((string) $input['actual_received_at'])->utc();
                $verifiedAmount = BcMath::format($input['verified_amount_php'], 2);

                $verificationBinding = null;
                if ($input['evidence_id'] !== null) {
                    $verificationBinding = $this->bindEvidence(
                        $chapterId,
                        $actor->id,
                        'payment_verification_proof',
                        fn (EvidenceRecord $r): bool => $r->record_id === $payment->id,
                        (string) $input['evidence_id'],
                        (string) $input['evidence_version_id'],
                        (string) $input['evidence_sha256'],
                        $newMatVer,
                        $actualReceivedAt,
                        $actor->id,
                        (string) ($actor->full_name ?: 'Finance Officer'),
                        $current,
                    );
                }

                $orReference = $this->sequences->nextReference($chapterId, 'OR', requireApprovedPolicy: true)['reference'];

                if ($channelRef !== null) {
                    VerifiedPaymentReference::create([
                        'id' => (string) Str::uuid(),
                        'payment_account_id' => $accountCandidate['payment_account_id'],
                        'channel_transaction_reference' => $channelRef,
                        'payment_id' => $payment->id,
                        'chapter_id' => $chapterId,
                        'verified_at' => $now,
                    ]);
                }

                $verifiedByJson = BuyerResource::actor($actor, $actor->id);
                $payment->update([
                    'status' => 'verified',
                    'version' => $newVer,
                    'material_version' => $newMatVer,
                    'channel' => $input['channel'],
                    'payment_account_id' => $accountCandidate['payment_account_id'],
                    'payment_account_snapshot' => SalesFinancePolicyResolver::accountSnapshot($accountCandidate),
                    'amount_php' => $verifiedAmount,
                    'channel_transaction_reference' => $channelRef,
                    'actual_received_at' => $actualReceivedAt,
                    'or_reference' => $orReference,
                    'independent_reconciliation_required' => $directCashSelfVerify,
                    'grants_credit_authority' => true,
                    'grants_funding_authority' => true,
                    'grants_release_authority' => true,
                    'unallocated_credit_php' => $verifiedAmount,
                    'verification_evidence_binding' => $verificationBinding,
                    'verified_by' => $actor->id,
                    'verified_by_json' => $verifiedByJson,
                    'verified_at' => $now,
                    'notes' => $input['verification_notes'] ?? $payment->notes,
                    'updated_at' => $now,
                ]);

                $seq = ((int) PaymentHistory::where('payment_id', $payment->id)->max('sequence_no')) + 1;
                PaymentHistory::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'payment_id' => $payment->id,
                    'sequence_no' => $seq,
                    'version' => $newVer,
                    'material_version' => $newMatVer,
                    'action' => 'verified_or_issued',
                    'from_status' => 'pending_verification',
                    'to_status' => 'verified',
                    'actor_json' => $verifiedByJson,
                    'reason' => $input['verification_notes'] ?? 'Payment verified and Official Receipt issued.',
                    'or_reference' => $orReference,
                    'occurred_at' => $now,
                ]);

                $payment->load(['allocations']);
                $serialized = PaymentResource::serialize($payment, $authority);
                $fullResult = PaymentResource::serialize($payment, null);
                $operationId = (string) Str::uuid();

                ActionReceipt::create($scope + [
                    'id' => $operationId,
                    'fingerprint' => $fingerprint,
                    'status' => 200,
                    'result' => ['data' => [
                        'operation_id' => $operationId,
                        'chapter_id' => $chapterId,
                        'actor_id' => $actor->id,
                        'operation_name' => 'verifyPaymentAndIssueOr',
                        'action_key' => $actionKey,
                        'resource_kind' => 'payment',
                        'resource_id' => $payment->id,
                        'committed_version' => $newVer,
                        'committed_material_version' => $newMatVer,
                        'status_code' => 200,
                        'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
                        'outcome' => 'committed',
                        'result' => $fullResult,
                    ]],
                ]);

                $this->outbox->recordIntent(
                    'stage3.payment.changed.v1',
                    $chapterId,
                    $payment->id,
                    $newVer,
                    $newMatVer,
                    committedAt: $now,
                );

                return response()
                    ->json(['data' => $serialized], 200, ['X-Action-Replayed' => 'false'])
                    ->header('Cache-Control', 'no-store');
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = (clone $receipts)->sharedLock()->first();
            if ($existing !== null) {
                return $this->replay($existing, $fingerprint, $authority);
            }

            if ($input['channel_transaction_reference'] !== null) {
                $dup = VerifiedPaymentReference::where('payment_account_id', $input['payment_account_id'])
                    ->where('channel_transaction_reference', $input['channel_transaction_reference'])
                    ->exists();
                if ($dup) {
                    throw SalesFinancePolicyResolver::conflict(
                        'duplicate_payment_reference',
                        'Channel transaction reference is already verified for this payment account.',
                        null,
                    );
                }
            }

            throw $exception;
        }
    }

    public function reject(Request $request, string $paymentId, string $actionKey): JsonResponse
    {
        $payUuid = OpeningDraftInput::requireUuid($paymentId, 'payment identifier');
        $input = Stage3FinanceInput::write($request, 'rejectPaymentSubmission');

        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();

        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'rejectPaymentSubmission',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256(['rejectPaymentSubmission', $payUuid, $input]);
        $receipts = ActionReceipt::where($scope);

        if ($existing = (clone $receipts)->first()) {
            return $this->replay($existing, $fingerprint, $authority);
        }

        try {
            return DB::transaction(function () use ($payUuid, $input, $chapterId, $actor, $authority, $actionKey, $scope, $fingerprint, $receipts): JsonResponse {
                if ($existing = (clone $receipts)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint, $authority);
                }

                $now = CarbonImmutable::instance(now('UTC'))->utc();

                $payment = Payment::where('chapter_id', $chapterId)
                    ->whereKey($payUuid)
                    ->with(['allocations'])
                    ->lockForUpdate()
                    ->first();

                if (! $payment) {
                    throw new ContractException(404, 'resource_not_found', 'Payment not found.');
                }

                $current = PaymentResource::serialize($payment, $authority);
                if ((int) $payment->version !== (int) $input['expected_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'version_conflict',
                        'Payment version changed; reload current Payment before rejecting.',
                        $current,
                    );
                }
                if ((int) $payment->material_version !== (int) $input['expected_material_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'material_version_conflict',
                        'Payment material_version changed; reload current Payment before rejecting.',
                        $current,
                    );
                }
                if ($payment->status !== 'pending_verification') {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'Only pending_verification payments can be rejected.',
                        $current,
                    );
                }

                $newVer = (int) $payment->version + 1;
                $newMatVer = (int) $payment->material_version + 1;
                $rejectedByJson = BuyerResource::actor($actor, $actor->id);

                $payment->update([
                    'status' => 'rejected',
                    'version' => $newVer,
                    'material_version' => $newMatVer,
                    'grants_credit_authority' => false,
                    'grants_funding_authority' => false,
                    'grants_release_authority' => false,
                    'rejected_by' => $actor->id,
                    'rejected_by_json' => $rejectedByJson,
                    'rejected_at' => $now,
                    'rejection_reason' => $input['reason'],
                    'updated_at' => $now,
                ]);

                $seq = ((int) PaymentHistory::where('payment_id', $payment->id)->max('sequence_no')) + 1;
                PaymentHistory::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'payment_id' => $payment->id,
                    'sequence_no' => $seq,
                    'version' => $newVer,
                    'material_version' => $newMatVer,
                    'action' => 'rejected',
                    'from_status' => 'pending_verification',
                    'to_status' => 'rejected',
                    'actor_json' => $rejectedByJson,
                    'reason' => $input['reason'],
                    'or_reference' => null,
                    'occurred_at' => $now,
                ]);

                $payment->load(['allocations']);
                $serialized = PaymentResource::serialize($payment, $authority);
                $fullResult = PaymentResource::serialize($payment, null);
                $operationId = (string) Str::uuid();

                ActionReceipt::create($scope + [
                    'id' => $operationId,
                    'fingerprint' => $fingerprint,
                    'status' => 200,
                    'result' => ['data' => [
                        'operation_id' => $operationId,
                        'chapter_id' => $chapterId,
                        'actor_id' => $actor->id,
                        'operation_name' => 'rejectPaymentSubmission',
                        'action_key' => $actionKey,
                        'resource_kind' => 'payment',
                        'resource_id' => $payment->id,
                        'committed_version' => $newVer,
                        'committed_material_version' => $newMatVer,
                        'status_code' => 200,
                        'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
                        'outcome' => 'committed',
                        'result' => $fullResult,
                    ]],
                ]);

                $this->outbox->recordIntent(
                    'stage3.payment.changed.v1',
                    $chapterId,
                    $payment->id,
                    $newVer,
                    $newMatVer,
                    committedAt: $now,
                );

                return response()
                    ->json(['data' => $serialized], 200, ['X-Action-Replayed' => 'false'])
                    ->header('Cache-Control', 'no-store');
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = (clone $receipts)->sharedLock()->first();
            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $fingerprint, $authority);
        }
    }

    public function allocate(Request $request, string $paymentId, string $actionKey): JsonResponse
    {
        $payUuid = OpeningDraftInput::requireUuid($paymentId, 'payment identifier');
        $input = Stage3FinanceInput::write($request, 'allocatePaymentCredit');

        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();

        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'allocatePaymentCredit',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256(['allocatePaymentCredit', $payUuid, $input]);
        $receipts = ActionReceipt::where($scope);

        if ($existing = (clone $receipts)->first()) {
            return $this->replay($existing, $fingerprint, $authority);
        }

        try {
            return DB::transaction(function () use ($payUuid, $input, $chapterId, $actor, $authority, $actionKey, $scope, $fingerprint, $receipts): JsonResponse {
                if ($existing = (clone $receipts)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint, $authority);
                }

                $now = $this->evaluatePaymentDeadlines($chapterId, $payUuid);
                $payment = Payment::where('chapter_id', $chapterId)
                    ->whereKey($payUuid)
                    ->with(['allocations'])
                    ->lockForUpdate()
                    ->firstOrFail();
                $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($payment->so_id)->lockForUpdate()->firstOrFail();
                $lines = SalesOrderLine::where('so_id', $so->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                $reservationsByLine = SoStockReservation::where('so_id', $so->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->groupBy('so_line_id');
                $allVerifiedSoAllocs = PaymentCreditAllocation::where('chapter_id', $chapterId)
                    ->where('so_id', $so->id)
                    ->whereHas('payment', fn ($q) => $q->where('status', 'verified'))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->groupBy('so_line_id');

                $current = PaymentResource::serialize($payment, $authority);

                if ((int) $payment->version !== (int) $input['expected_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'version_conflict',
                        'Payment version changed; reload current Payment before allocating credit.',
                        $current,
                    );
                }
                if ((int) $payment->material_version !== (int) $input['expected_material_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'material_version_conflict',
                        'Payment material_version changed; reload current Payment before allocating credit.',
                        $current,
                    );
                }
                if ($payment->status !== 'verified' || $payment->or_reference === null) {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'Only verified Official Receipts can have credit allocated.',
                        $current,
                    );
                }
                if ($input['so_id'] !== $payment->so_id) {
                    throw OpeningDraftInput::invalidInput([
                        RepfInput::field('/so_id', 'Allocation so_id must match the payment Sales Order.'),
                    ]);
                }

                $reqTotal = '0.00';
                foreach ($input['allocations'] as $idx => $item) {
                    $line = $lines->get($item['so_line_id']);
                    if (! $line) {
                        throw OpeningDraftInput::invalidInput([
                            RepfInput::field("/allocations/$idx/so_line_id", 'Allocation target line must belong to this Payment\'s Sales Order.'),
                        ]);
                    }
                    $reqTotal = BcMath::add($reqTotal, BcMath::format($item['amount_php'], 2));
                }

                if (BcMath::comp($reqTotal, $payment->availableUnallocatedCredit(lock: true)) > 0) {
                    throw SalesFinancePolicyResolver::conflict(
                        'allocation_exceeds_credit',
                        'Requested credit allocation total exceeds payment unallocated_credit_php.',
                        $current,
                    );
                }

                $allocatedByJson = BuyerResource::actor($actor, $actor->id);
                $effects = is_array($payment->so_line_effects) ? $payment->so_line_effects : [];
                $soMutated = false;

                foreach ($input['allocations'] as $item) {
                    /** @var SalesOrderLine $line */
                    $line = $lines->get($item['so_line_id']);
                    $purpose = (string) $item['purpose'];
                    $amt = BcMath::format($item['amount_php'], 2);
                    $fromDemandState = (string) ($line->demand_state ?? 'unsplit');

                    if ($purpose === 'procurement_funding') {
                        if ($fromDemandState === 'backorder_cost_review_required') {
                            throw SalesFinancePolicyResolver::conflict(
                                'backorder_cost_review_required',
                                'Backorder line exceeds agreed selling price and requires RSV-06 resolution before procurement funding.',
                                $current,
                            );
                        }
                        if ($fromDemandState !== 'backorder_awaiting_deposit') {
                            throw SalesFinancePolicyResolver::conflict(
                                'invalid_transition',
                                'Procurement funding allocations require an accepted backorder line in backorder_awaiting_deposit.',
                                $current,
                            );
                        }
                    }

                    $alloc = PaymentCreditAllocation::create([
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $chapterId,
                        'payment_id' => $payment->id,
                        'or_reference' => (string) $payment->or_reference,
                        'so_id' => $so->id,
                        'so_line_id' => $line->id,
                        'purpose' => $purpose,
                        'amount_php' => $amt,
                        'consumed_release_coverage_php' => '0.00',
                        'unconsumed_release_coverage_php' => $amt,
                        'allocated_by' => $actor->id,
                        'allocated_by_json' => $allocatedByJson,
                        'allocated_at' => $now,
                        'notes' => $item['notes'] ?? null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    if ($purpose === 'procurement_funding') {
                        $existingFunding = $allVerifiedSoAllocs->get($line->id, collect())->where('purpose', 'procurement_funding');
                        $totalFunding = $amt;
                        $fundingIds = [];
                        foreach ($existingFunding as $ef) {
                            $totalFunding = BcMath::add($totalFunding, (string) $ef->amount_php);
                            $fundingIds[] = $ef->id;
                        }
                        $fundingIds[] = $alloc->id;

                        $updatedLine = $this->transitions->recordBackorderFundingProgress(
                            $chapterId,
                            $line->id,
                            BcMath::format($totalFunding, 2),
                            $fundingIds,
                            $now,
                        );
                        $lines->put($line->id, $updatedLine);
                        $soMutated = true;
                        $effects[] = [
                            'so_line_id' => $line->id,
                            'from_demand_state' => $fromDemandState,
                            'to_demand_state' => (string) $updatedLine->demand_state,
                        ];
                    } else {
                        $lineReservations = $reservationsByLine->get($line->id, collect());
                        $unconsumedOnLine = $allVerifiedSoAllocs->get($line->id, collect())
                            ->where('purpose', 'release_coverage')
                            ->reduce(fn (string $total, PaymentCreditAllocation $allocation): string => BcMath::add($total, (string) $allocation->unconsumed_release_coverage_php), $amt);
                        $unitPrice = BcMath::format((string) ($line->effective_unit_price_php ?? '0.00'), 2);
                        $scale = (int) $line->quantity_scale;
                        $alreadyProtected = $lineReservations->where('status', 'reserved_paid_protected')
                            ->reduce(fn (string $total, SoStockReservation $reservation): string => BcMath::add($total, (string) $reservation->quantity_active), '0');
                        $additionalPaidQuantity = BcMath::max('0', BcMath::sub(
                            Stage3FinanceInput::floorQuantityForCredit($unconsumedOnLine, $unitPrice, $scale),
                            $alreadyProtected,
                        ));

                        $expiredHoldWithOpenDemand = $fromDemandState === 'payment_hold_reservation_expired'
                            || ($fromDemandState === 'reserved_paid_protected' && $line->expiry_alert_active
                                && BcMath::comp((string) $line->ordered_quantity, BcMath::add(
                                    (string) $line->reserved_quantity,
                                    BcMath::add((string) $line->fulfilled_quantity, (string) $line->canceled_quantity),
                                )) > 0);

                        if ($fromDemandState === 'reserved_unpaid') {
                            $lineActiveUnpaid = $lineReservations->where('status', 'reserved_unpaid')
                                ->reduce(fn (string $total, SoStockReservation $reservation): string => BcMath::add($total, (string) $reservation->quantity_active), '0');
                            $protectedQty = BcMath::min($lineActiveUnpaid, $additionalPaidQuantity);
                            if (BcMath::isPositive($protectedQty)) {
                                $this->transitions->promotePaidProtectedReservations(
                                    $chapterId,
                                    $so->id,
                                    [$line->id => $protectedQty],
                                    $payment->id,
                                    $now,
                                );
                                $reservationsByLine->put($line->id, SoStockReservation::where('so_line_id', $line->id)
                                    ->orderBy('id')->lockForUpdate()->get());
                                $soMutated = true;
                            }
                            $line->refresh();
                            $effects[] = [
                                'so_line_id' => $line->id,
                                'from_demand_state' => $fromDemandState,
                                'to_demand_state' => (string) ($line->demand_state ?? $fromDemandState),
                            ];
                        } elseif ($expiredHoldWithOpenDemand && BcMath::isPositive($additionalPaidQuantity)) {
                            $availableCredit = (string) BigDecimal::of($unconsumedOnLine)->minus(BigDecimal::of($alreadyProtected)->multipliedBy($unitPrice));
                            $lateRoute = $this->deadlines->routeLateVerifiedPayment($so, $line, $payment, $amt, $now, $actor, $availableCredit);
                            if ($lateRoute['route_taken'] === 'new_reserved_paid_protected') {
                                $reservationsByLine->put($line->id, SoStockReservation::where('so_line_id', $line->id)
                                    ->orderBy('id')->lockForUpdate()->get());
                            }
                            $soMutated = true;
                            $line->refresh();
                            $effects[] = [
                                'so_line_id' => $line->id,
                                'from_demand_state' => $fromDemandState,
                                'to_demand_state' => (string) ($line->demand_state ?? $fromDemandState),
                            ];
                        } else {
                            $effects[] = [
                                'so_line_id' => $line->id,
                                'from_demand_state' => $fromDemandState,
                                'to_demand_state' => $fromDemandState,
                            ];
                        }
                    }

                    $allVerifiedSoAllocs->put($line->id, $allVerifiedSoAllocs->get($line->id, collect())->push($alloc));
                }

                $newAllocated = BcMath::format(BcMath::add((string) $payment->allocated_total_php, $reqTotal), 2);
                $newUnallocated = BcMath::format(BcMath::max('0.00', BcMath::sub((string) $payment->unallocated_credit_php, $reqTotal)), 2);
                $newVer = (int) $payment->version + 1;
                $newMatVer = (int) $payment->material_version + 1;

                $payment->update([
                    'allocated_total_php' => $newAllocated,
                    'unallocated_credit_php' => $newUnallocated,
                    'so_line_effects' => $effects,
                    'version' => $newVer,
                    'material_version' => $newMatVer,
                    'updated_at' => $now,
                ]);

                $seq = ((int) PaymentHistory::where('payment_id', $payment->id)->max('sequence_no')) + 1;
                PaymentHistory::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'payment_id' => $payment->id,
                    'sequence_no' => $seq,
                    'version' => $newVer,
                    'material_version' => $newMatVer,
                    'action' => 'credit_allocated',
                    'from_status' => 'verified',
                    'to_status' => 'verified',
                    'actor_json' => $allocatedByJson,
                    'reason' => 'Allocated verified OR credit to Sales Order lines.',
                    'or_reference' => $payment->or_reference,
                    'occurred_at' => $now,
                ]);

                if ($soMutated) {
                    $so->refresh();
                    $this->outbox->recordIntent(
                        'stage3.sales-order.changed.v1',
                        $chapterId,
                        $so->id,
                        (int) ($so->version ?? 1),
                        (int) ($so->material_version ?? 1),
                        committedAt: $now,
                    );
                }

                $payment->load(['allocations']);
                $serialized = PaymentResource::serialize($payment, $authority);
                $fullResult = PaymentResource::serialize($payment, null);
                $operationId = (string) Str::uuid();

                ActionReceipt::create($scope + [
                    'id' => $operationId,
                    'fingerprint' => $fingerprint,
                    'status' => 200,
                    'result' => ['data' => [
                        'operation_id' => $operationId,
                        'chapter_id' => $chapterId,
                        'actor_id' => $actor->id,
                        'operation_name' => 'allocatePaymentCredit',
                        'action_key' => $actionKey,
                        'resource_kind' => 'payment',
                        'resource_id' => $payment->id,
                        'committed_version' => $newVer,
                        'committed_material_version' => $newMatVer,
                        'status_code' => 200,
                        'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
                        'outcome' => 'committed',
                        'result' => $fullResult,
                    ]],
                ]);

                $this->outbox->recordIntent(
                    'stage3.payment.changed.v1',
                    $chapterId,
                    $payment->id,
                    $newVer,
                    $newMatVer,
                    committedAt: $now,
                );

                return response()
                    ->json(['data' => $serialized], 200, ['X-Action-Replayed' => 'false'])
                    ->header('Cache-Control', 'no-store');
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = (clone $receipts)->sharedLock()->first();
            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $fingerprint, $authority);
        }
    }

    private function evaluatePaymentDeadlines(string $chapterId, string $paymentId): CarbonImmutable
    {
        $soId = Payment::where('chapter_id', $chapterId)->whereKey($paymentId)->value('so_id');
        if ($soId === null) {
            throw new ContractException(404, 'resource_not_found', 'Payment not found.');
        }

        $result = $this->deadlineParticipant->processDueSoDeadlines([
            'chapter_id' => $chapterId,
            'trigger_mode' => 'inline_commit_time_lock',
            'evaluated_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'target_so_ids' => [$soId],
            'public_http_bypass_used' => false,
            'candidate_commitments' => [],
        ]);

        return CarbonImmutable::parse($result['evaluated_at'])->utc();
    }

    /**
     * Validate and bind Stage 2/3 paper evidence on payment submission or verification.
     *
     * @param  callable(EvidenceRecord): bool  $targetMatches
     * @param  array<string, mixed>|null  $current
     * @return array<string, mixed>
     */
    private function bindEvidence(
        string $chapterId,
        string $actorId,
        string $purpose,
        callable $targetMatches,
        string $evidenceId,
        string $versionId,
        string $sha256,
        int $materialVersion,
        CarbonImmutable $acknowledgedAt,
        ?string $recipientId,
        string $recipientName,
        ?array $current,
    ): array {
        $record = EvidenceRecord::where('chapter_id', $chapterId)
            ->whereKey($evidenceId)
            ->sharedLock()
            ->first();

        if (! $record) {
            throw SalesFinancePolicyResolver::conflict('evidence_missing', 'Signed paper evidence record was not found.', $current);
        }
        if ($record->purpose !== $purpose || ! $targetMatches($record)) {
            throw SalesFinancePolicyResolver::conflict('evidence_mismatch', 'Evidence record does not match this payment target.', $current);
        }

        $blobs = $record->exactVersion($versionId);
        if ($blobs->isEmpty() || ! $blobs->contains('sha256_hash', $sha256)) {
            throw SalesFinancePolicyResolver::conflict('evidence_mismatch', 'Evidence version or attachment SHA-256 mismatch.', $current);
        }

        $bytes = [
            'evidence_id' => $record->id,
            'version_id' => $versionId,
            'attachments' => $blobs->map(fn ($b) => ['attachment_id' => $b->id, 'sha256' => $b->sha256_hash])->values()->all(),
        ];

        $snapshot = [
            'target' => ['purpose' => $purpose, 'record_id' => $record->record_id],
            'material_version' => $materialVersion,
            'sha256' => CanonicalJson::sha256([$purpose, $record->id, $versionId, $sha256]),
        ];

        $binding = $this->evidence->recordMatch(
            $chapterId,
            $actorId,
            $snapshot,
            $bytes,
            $recipientId,
            $recipientName !== '' ? $recipientName : 'Officer',
            $acknowledgedAt->format('Y-m-d\TH:i:s.u\Z'),
            $current,
        );

        return $binding->match_projection ?? [
            'acknowledgment_id' => (string) Str::uuid(),
            'matched_by' => $actorId,
            'matched_at' => now('UTC')->toImmutable()->format('Y-m-d\TH:i:s.u\Z'),
            'recipient_id' => $recipientId,
            'acknowledged_at' => $acknowledgedAt->format('Y-m-d\TH:i:s.u\Z'),
            'snapshot' => $snapshot,
            'bytes' => $bytes,
        ];
    }

    private function findPayment(Request $request, string $paymentId, string $lock = 'shared'): Payment
    {
        $id = OpeningDraftInput::requireUuid($paymentId, 'payment identifier');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $query = Payment::where('chapter_id', $authority->chapter->id)
            ->whereNotNull('so_id')
            ->whereKey($id)
            ->with(['allocations']);

        $payment = ($lock === 'update' ? $query->lockForUpdate() : $query->sharedLock())->first();
        if (! $payment) {
            throw new ContractException(404, 'resource_not_found', 'Payment not found.');
        }

        return $payment;
    }

    private function isEligibleFor(Payment $payment, string $eligibleFor): bool
    {
        return match ($eligibleFor) {
            'verify', 'reject' => $payment->status === 'pending_verification',
            'allocate' => $payment->status === 'verified' && BcMath::isPositive($payment->availableUnallocatedCredit()),
            'print' => $payment->status === 'verified',
            default => false,
        };
    }

    private function matchesSearch(Payment $payment, string $search): bool
    {
        $haystacks = [
            $payment->so_reference,
            $payment->or_reference,
            $payment->channel_transaction_reference,
            $payment->buyer_snapshot['display_name'] ?? null,
            $payment->buyer_snapshot['organization_name'] ?? null,
            $payment->payment_account_snapshot['account_code'] ?? null,
            $payment->notes,
        ];
        foreach ($haystacks as $val) {
            if (is_string($val) && $val !== '' && mb_stripos($val, $search) !== false) {
                return true;
            }
        }

        return false;
    }

    private function replay(ActionReceipt $existing, string $fingerprint, ChapterAuthority $authority): JsonResponse
    {
        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            throw SalesFinancePolicyResolver::conflict(
                'action_key_conflict',
                'X-Action-Key was already committed with a different canonical payload.',
                null,
            );
        }

        $result = PaymentResource::redactEvidence($existing->result['data']['result'], $authority);

        return response()
            ->json(['data' => $result], $existing->status, ['X-Action-Replayed' => 'true'])
            ->header('Cache-Control', 'no-store');
    }

    private function parseLimit(?string $raw): int
    {
        if ($raw === null) {
            return 25;
        }
        if (! preg_match('/\A[1-9][0-9]{0,2}\z/', $raw)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid limit selector.');
        }
        $limit = (int) $raw;
        if ($limit < 1 || $limit > 100) {
            throw new ContractException(400, 'invalid_selector', 'Invalid limit selector.');
        }

        return $limit;
    }

    private function parseSearch(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw, ' ');
        if ($trimmed === '' || ! preg_match('/\S/u', $trimmed) || mb_strlen($trimmed) > 80) {
            throw new ContractException(400, 'invalid_selector', 'Search query q must not be blank.');
        }

        return $trimmed;
    }
}
