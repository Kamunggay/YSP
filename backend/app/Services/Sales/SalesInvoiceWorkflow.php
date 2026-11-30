<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Http\Requests\Stage3FinanceInput;
use App\Http\Resources\BuyerResource;
use App\Http\Resources\SalesInvoiceResource;
use App\Models\ActionReceipt;
use App\Models\FinancialResolutionObligation;
use App\Models\Payment;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceAdjustment;
use App\Models\SalesInvoiceAdjustmentLine;
use App\Models\SalesInvoiceHistory;
use App\Models\SalesInvoiceLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use App\Services\Shared\SnapshotPage;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SalesInvoiceWorkflow
{
    public const ACTIONS = [
        'issueSalesInvoice' => 'sales_invoices.manage',
        'recordSalesInvoiceAdjustment' => 'sales_invoices.adjust',
    ];

    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    public function list(Request $request): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'q', 'so_id', 'status', 'eligible_for']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $search = $this->parseSearch($selectors['q'] ?? null);
        $soId = isset($selectors['so_id']) ? OpeningDraftInput::requireUuid($selectors['so_id'], 'sales order identifier') : null;
        $status = $selectors['status'] ?? null;
        $eligibleFor = $selectors['eligible_for'] ?? null;

        if ($status !== null && ! in_array($status, ['issued', 'adjusted'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported sales invoice status selector.');
        }
        if ($eligibleFor !== null && ! in_array($eligibleFor, ['payment', 'adjust', 'print'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Unsupported eligible_for selector.');
        }

        $query = SalesInvoice::where('chapter_id', $authority->chapter->id)
            ->with(['lines', 'adjustments.lines', 'salesOrder'])
            ->orderByDesc('issued_at')
            ->orderBy('id');

        if ($soId !== null) {
            $query->where('so_id', $soId);
        }
        if ($status !== null) {
            $query->where('status', $status);
        }

        $rows = $query->sharedLock()->get();
        $items = [];
        foreach ($rows as $si) {
            if ($eligibleFor !== null && ! $this->isEligibleFor($si, $eligibleFor)) {
                continue;
            }
            if ($search !== null && ! $this->matchesSearch($si, $search)) {
                continue;
            }
            $items[] = SalesInvoiceResource::serialize($si);
        }

        $snapshotVersion = max(1, (int) $authority->chapter->version + (int) $rows->sum(fn (SalesInvoice $si) => (int) $si->version));

        return SnapshotPage::response(
            $request,
            $authority->chapter->id,
            'sales_invoices:list',
            ['q' => $search, 'so_id' => $soId, 'status' => $status, 'eligible_for' => $eligibleFor],
            $limit,
            $selectors['cursor'] ?? null,
            $items,
            $snapshotVersion,
        )->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $siId): JsonResponse
    {
        RepfInput::selectors($request);
        $si = $this->findSi($request, $siId, 'shared');

        return response()
            ->json(['data' => SalesInvoiceResource::serialize($si)])
            ->header('Cache-Control', 'no-store');
    }

    public function history(Request $request, string $siId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $si = $this->findSi($request, $siId, 'shared');

        $entries = SalesInvoiceHistory::where('chapter_id', $authority->chapter->id)
            ->where('si_id', $si->id)
            ->orderByDesc('sequence_no')
            ->orderByDesc('id')
            ->sharedLock()
            ->get()
            ->map(fn (SalesInvoiceHistory $entry) => SalesInvoiceResource::historyArray($entry))
            ->values()
            ->all();

        return SnapshotPage::response(
            $request,
            $authority->chapter->id,
            'sales_invoices:history:'.$si->id,
            ['si_id' => $si->id],
            $limit,
            $selectors['cursor'] ?? null,
            $entries,
            (int) $si->version,
        )->header('Cache-Control', 'no-store');
    }

    public function related(Request $request, string $siId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = $this->parseLimit($selectors['limit'] ?? null);
        $si = $this->findSi($request, $siId, 'shared');
        $chapterId = $authority->chapter->id;

        $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($si->so_id)->sharedLock()->first();
        $payments = Payment::where('chapter_id', $chapterId)
            ->where('so_id', $si->so_id)
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->sharedLock()
            ->get();
        $obligations = FinancialResolutionObligation::where('chapter_id', $chapterId)
            ->where('so_id', $si->so_id)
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

        foreach ($payments as $p) {
            $records[] = [
                'kind' => 'payment',
                'id' => $p->id,
                'reference' => $p->or_reference,
                'material_version' => (int) $p->material_version,
                'state' => (string) $p->status,
            ];
            if ($p->status === 'verified' && $p->or_reference !== null) {
                $records[] = [
                    'kind' => 'official_receipt',
                    'id' => $p->id,
                    'reference' => $p->or_reference,
                    'material_version' => (int) $p->material_version,
                    'state' => (string) $p->status,
                ];
            }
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

        return SnapshotPage::response(
            $request,
            $chapterId,
            'sales_invoices:related:'.$si->id,
            ['si_id' => $si->id],
            $limit,
            $selectors['cursor'] ?? null,
            $records,
            (int) $si->version,
        )->header('Cache-Control', 'no-store');
    }

    public function printHtml(Request $request, string $siId): Response
    {
        RepfInput::selectors($request);
        $authority = $request->attributes->get(ChapterAuthority::class);
        $si = $this->findSi($request, $siId, 'shared');
        $html = view('sales.invoice-print', [
            'si' => SalesInvoiceResource::serialize($si),
            'chapter' => (string) ($authority->chapter->name ?? $authority->chapter->code),
        ])->render();

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function issueSalesInvoice(Request $request, string $soId, string $actionKey): JsonResponse
    {
        $soUuid = OpeningDraftInput::requireUuid($soId, 'sales order identifier');
        $input = Stage3FinanceInput::write($request, 'issueSalesInvoice');

        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();

        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'issueSalesInvoice',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256(['issueSalesInvoice', $soUuid, $input]);
        $receipts = ActionReceipt::where($scope);

        if ($existing = (clone $receipts)->first()) {
            return $this->replay($existing, $fingerprint);
        }

        try {
            return DB::transaction(function () use ($soUuid, $input, $chapterId, $actor, $actionKey, $scope, $fingerprint, $receipts): JsonResponse {
                if ($existing = (clone $receipts)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                $now = CarbonImmutable::instance(now('UTC'))->utc();

                $so = SalesOrder::where('chapter_id', $chapterId)
                    ->whereKey($soUuid)
                    ->with(['lines', 'buyer'])
                    ->lockForUpdate()
                    ->first();

                if (! $so) {
                    throw new ContractException(404, 'resource_not_found', 'Sales Order not found.');
                }

                $existingSi = SalesInvoice::where('chapter_id', $chapterId)
                    ->where('so_id', $so->id)
                    ->with(['lines', 'adjustments.lines'])
                    ->lockForUpdate()
                    ->first();
                $currentExisting = $existingSi ? SalesInvoiceResource::serialize($existingSi) : null;

                $policies = SalesFinancePolicyResolver::lockChapterPolicies($chapterId);
                $blockers = [];
                SalesFinancePolicyResolver::findEffectivePolicy(
                    $policies,
                    'reference_series',
                    'FINANCE',
                    'SiReferenceSeriesPolicyValue',
                    null,
                    $now,
                    $blockers,
                );
                if ($blockers !== []) {
                    throw SalesFinancePolicyResolver::conflict(
                        'setup_blocked',
                        'Approved FINANCE SI reference_series policy is required before issuing a Sales Invoice.',
                        $currentExisting,
                        $blockers,
                    );
                }

                if ($existingSi !== null) {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'Sales Invoice has already been issued for this Sales Order (SI-01 once-only rule).',
                        $currentExisting,
                    );
                }

                if (! in_array($so->status, ['approved', 'partially_fulfilled', 'fulfilled'], true)) {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'Sales Invoice can only be issued for approved or active Sales Orders.',
                        null,
                    );
                }

                if ((int) ($so->version ?? 1) !== (int) $input['expected_so_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'so_version_conflict',
                        'Sales Order version changed; reload the current Sales Order before issuing the Sales Invoice.',
                        null,
                    );
                }
                if ((int) ($so->material_version ?? 1) !== (int) $input['expected_so_material_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'material_version_conflict',
                        'Sales Order material_version changed; reload the current Sales Order before issuing the Sales Invoice.',
                        null,
                    );
                }

                if ($so->lines->isEmpty() || $so->lines->contains(
                    fn (SalesOrderLine $line) => in_array($line->demand_state, [null, 'unsplit', 'backorder_awaiting_acceptance'], true)
                        || BcMath::comp((string) $line->shortage_quantity, (string) $line->accepted_backorder_quantity) > 0,
                )) {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'Sales Order lines must be split and any required buyer acceptance recorded before invoicing.',
                        null,
                    );
                }

                $siReference = $this->sequences->nextReference($chapterId, 'SI', requireApprovedPolicy: true)['reference'];
                $siId = (string) Str::uuid();
                $issuedByJson = BuyerResource::actor($actor, $actor->id);

                $originalTotal = BigDecimal::zero();
                $linePayloads = [];
                foreach ($so->lines->sortBy('line_number') as $line) {
                    if ($line->approved_unit_price_php === null || $line->effective_unit_price_php === null) {
                        throw SalesFinancePolicyResolver::conflict(
                            'invalid_transition',
                            'Sales Order lines must have approved Stage 1 pricing before issuing a Sales Invoice.',
                            null,
                        );
                    }

                    $scale = (int) $line->quantity_scale;
                    $ordered = BcMath::format(BcMath::sub((string) $line->ordered_quantity, (string) $line->canceled_quantity), $scale);
                    $backordered = BcMath::format((string) $line->shortage_quantity, $scale);
                    $available = BcMath::format(BcMath::sub($ordered, $backordered), $scale);

                    $approvedUnit = BcMath::format((string) $line->approved_unit_price_php, 2);
                    $effectiveUnit = BcMath::format((string) $line->effective_unit_price_php, 2);
                    $discountPct = BcMath::format((string) ($line->discount_percent ?? '0.00'), 2);

                    $lineGross = BigDecimal::of($ordered)
                        ->multipliedBy(BigDecimal::of($approvedUnit))
                        ->toScale(2, RoundingMode::HalfUp);
                    $lineNet = $line->line_net_php !== null
                        ? BigDecimal::of(BcMath::format((string) $line->line_net_php, 2))->toScale(2, RoundingMode::HalfUp)
                        : BigDecimal::of($ordered)->multipliedBy(BigDecimal::of($effectiveUnit))->toScale(2, RoundingMode::HalfUp);
                    $discountAmount = $lineGross->minus($lineNet);
                    if ($discountAmount->isNegative()) {
                        $discountAmount = BigDecimal::zero()->toScale(2);
                    }

                    $originalTotal = $originalTotal->plus($lineNet);

                    $linePayloads[] = [
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $chapterId,
                        'si_id' => $siId,
                        'so_line_id' => $line->id,
                        'line_number' => (int) $line->line_number,
                        'variant_id' => $line->variant_id,
                        'unit_id' => $line->unit_id,
                        'quantity_scale' => $scale,
                        'ordered_quantity' => $ordered,
                        'available_quantity' => $available,
                        'backordered_quantity' => $backordered,
                        'approved_unit_price_php' => $approvedUnit,
                        'discount_percent' => $discountPct,
                        'discount_amount_php' => BcMath::format($discountAmount->__toString(), 2),
                        'effective_unit_price_php' => $effectiveUnit,
                        'line_gross_php' => BcMath::format($lineGross->__toString(), 2),
                        'line_net_php' => BcMath::format($lineNet->__toString(), 2),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                $originalTotalStr = BcMath::format($originalTotal->__toString(), 2);

                $si = SalesInvoice::create([
                    'id' => $siId,
                    'chapter_id' => $chapterId,
                    'so_id' => $so->id,
                    'so_reference' => (string) $so->so_reference,
                    'si_reference' => $siReference,
                    'status' => 'issued',
                    'version' => 1,
                    'material_version' => 1,
                    'currency' => 'PHP',
                    'buyer_snapshot' => $so->buyer_snapshot,
                    'original_invoice_total_php' => $originalTotalStr,
                    'adjustments_total_php' => '0.00',
                    'net_invoice_due_php' => $originalTotalStr,
                    'is_proof_of_payment' => false,
                    'authorizes_release' => false,
                    'issued_by' => $actor->id,
                    'issued_by_json' => $issuedByJson,
                    'issued_at' => $now,
                    'notes' => $input['notes'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                foreach ($linePayloads as $lp) {
                    SalesInvoiceLine::create($lp);
                }

                SalesInvoiceHistory::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'si_id' => $si->id,
                    'sequence_no' => 1,
                    'version' => 1,
                    'material_version' => 1,
                    'action' => 'issued',
                    'from_status' => null,
                    'to_status' => 'issued',
                    'actor_json' => $issuedByJson,
                    'reason' => $input['notes'] ?? 'Sales Invoice issued for approved Sales Order.',
                    'si_reference' => $siReference,
                    'occurred_at' => $now,
                ]);

                $si->load(['lines', 'adjustments.lines']);
                $serialized = SalesInvoiceResource::serialize($si);
                $operationId = (string) Str::uuid();

                ActionReceipt::create($scope + [
                    'id' => $operationId,
                    'fingerprint' => $fingerprint,
                    'status' => 201,
                    'result' => ['data' => [
                        'operation_id' => $operationId,
                        'chapter_id' => $chapterId,
                        'actor_id' => $actor->id,
                        'operation_name' => 'issueSalesInvoice',
                        'action_key' => $actionKey,
                        'resource_kind' => 'sales_invoice',
                        'resource_id' => $si->id,
                        'committed_version' => 1,
                        'committed_material_version' => 1,
                        'status_code' => 201,
                        'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
                        'outcome' => 'committed',
                        'result' => $serialized,
                    ]],
                ]);

                $this->outbox->recordIntent(
                    'stage3.sales-invoice.changed.v1',
                    $chapterId,
                    $si->id,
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
            if ($existing !== null) {
                return $this->replay($existing, $fingerprint);
            }

            $siNow = SalesInvoice::where('chapter_id', $chapterId)
                ->where('so_id', $soUuid)
                ->with(['lines', 'adjustments.lines'])
                ->sharedLock()
                ->first();
            if ($siNow !== null) {
                throw SalesFinancePolicyResolver::conflict(
                    'invalid_transition',
                    'Sales Invoice has already been issued for this Sales Order (SI-01 once-only rule).',
                    SalesInvoiceResource::serialize($siNow),
                );
            }

            throw $exception;
        }
    }

    public function recordSalesInvoiceAdjustment(Request $request, string $siId, string $actionKey): JsonResponse
    {
        $siUuid = OpeningDraftInput::requireUuid($siId, 'sales invoice identifier');
        $input = Stage3FinanceInput::write($request, 'recordSalesInvoiceAdjustment');

        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $actor = $request->user();

        $scope = [
            'chapter_id' => $chapterId,
            'user_id' => $actor->id,
            'operation' => 'recordSalesInvoiceAdjustment',
            'key' => $actionKey,
            'evidence_scope' => '',
        ];
        $fingerprint = CanonicalJson::sha256(['recordSalesInvoiceAdjustment', $siUuid, $input]);
        $receipts = ActionReceipt::where($scope);

        if ($existing = (clone $receipts)->first()) {
            return $this->replay($existing, $fingerprint);
        }

        try {
            return DB::transaction(function () use ($siUuid, $input, $chapterId, $actor, $actionKey, $scope, $fingerprint, $receipts): JsonResponse {
                if ($existing = (clone $receipts)->sharedLock()->first()) {
                    return $this->replay($existing, $fingerprint);
                }

                $now = CarbonImmutable::instance(now('UTC'))->utc();

                $si = SalesInvoice::where('chapter_id', $chapterId)
                    ->whereKey($siUuid)
                    ->with(['lines', 'adjustments.lines'])
                    ->lockForUpdate()
                    ->first();

                if (! $si) {
                    throw new ContractException(404, 'resource_not_found', 'Sales Invoice not found.');
                }

                $current = SalesInvoiceResource::serialize($si);
                if ((int) $si->version !== (int) $input['expected_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'version_conflict',
                        'Sales Invoice version changed; reload current Sales Invoice before recording an adjustment.',
                        $current,
                    );
                }
                if ((int) $si->material_version !== (int) $input['expected_material_version']) {
                    throw SalesFinancePolicyResolver::conflict(
                        'material_version_conflict',
                        'Sales Invoice material_version changed; reload current Sales Invoice before recording an adjustment.',
                        $current,
                    );
                }

                $linesById = $si->lines->keyBy('id');
                $sumLineAmounts = BigDecimal::zero()->toScale(2);
                $adjLineRows = [];

                foreach ($input['lines'] as $idx => $rawLine) {
                    $siLine = $linesById->get($rawLine['si_line_id']);
                    if (! $siLine) {
                        throw OpeningDraftInput::invalidInput([
                            RepfInput::field("/lines/$idx/si_line_id", 'Adjustment line must reference a line belonging to this Sales Invoice.'),
                        ]);
                    }
                    $scale = (int) $siLine->quantity_scale;
                    if (BigDecimal::of($rawLine['quantity_reduced'])->getScale() !== $scale
                        || BcMath::comp($rawLine['quantity_reduced'], '0') <= 0
                        || BcMath::comp($rawLine['quantity_reduced'], (string) $siLine->ordered_quantity) > 0) {
                        throw OpeningDraftInput::invalidInput([
                            RepfInput::field("/lines/$idx/quantity_reduced", 'Quantity reduced must be positive, match line scale, and not exceed ordered quantity.'),
                        ]);
                    }

                    $lineAmount = BigDecimal::of($rawLine['adjustment_amount_php'])->toScale(2, RoundingMode::HalfUp);
                    if (! $lineAmount->isNegative()) {
                        throw OpeningDraftInput::invalidInput([
                            RepfInput::field("/lines/$idx/adjustment_amount_php", 'Sales Invoice adjustment line amount must be negative.'),
                        ]);
                    }
                    $sumLineAmounts = $sumLineAmounts->plus($lineAmount);

                    $adjLineRows[] = [
                        'si_line_id' => $siLine->id,
                        'so_line_id' => $siLine->so_line_id,
                        'quantity_reduced' => BcMath::format($rawLine['quantity_reduced'], $scale),
                        'adjustment_amount_php' => SalesInvoiceResource::formatSignedPhp($lineAmount->__toString()),
                    ];
                }

                $headerAmount = $sumLineAmounts->toScale(2, RoundingMode::HalfUp);
                if (! $headerAmount->isNegative()) {
                    throw OpeningDraftInput::invalidInput([
                        RepfInput::field('/lines', 'Sales Invoice adjustment total must be negative.'),
                    ]);
                }

                $newAdjustmentsTotal = BigDecimal::of((string) $si->adjustments_total_php)->plus($headerAmount)->toScale(2);
                $newNetDue = BigDecimal::of((string) $si->original_invoice_total_php)->plus($newAdjustmentsTotal)->toScale(2);
                if ($newNetDue->isNegative()) {
                    throw SalesFinancePolicyResolver::conflict(
                        'invalid_transition',
                        'Cumulative Sales Invoice adjustments cannot reduce net_invoice_due_php below 0.00.',
                        $current,
                    );
                }

                $fromStatus = (string) $si->status;
                $adjNumber = $si->adjustments->count() + 1;
                $actorJson = BuyerResource::actor($actor, $actor->id);
                $adjId = (string) Str::uuid();

                SalesInvoiceAdjustment::create([
                    'id' => $adjId,
                    'chapter_id' => $chapterId,
                    'si_id' => $si->id,
                    'adjustment_number' => $adjNumber,
                    'kind' => $input['kind'],
                    'reason' => $input['reason'],
                    'adjustment_amount_php' => SalesInvoiceResource::formatSignedPhp($headerAmount->__toString()),
                    'recorded_by' => $actor->id,
                    'recorded_by_json' => $actorJson,
                    'recorded_at' => $now,
                ]);

                foreach ($adjLineRows as $row) {
                    SalesInvoiceAdjustmentLine::create($row + [
                        'id' => (string) Str::uuid(),
                        'adjustment_id' => $adjId,
                    ]);
                }

                $newVersion = (int) $si->version + 1;
                $newMatVersion = (int) $si->material_version + 1;
                $si->update([
                    'status' => 'adjusted',
                    'version' => $newVersion,
                    'material_version' => $newMatVersion,
                    'adjustments_total_php' => SalesInvoiceResource::formatSignedPhp($newAdjustmentsTotal->__toString()),
                    'net_invoice_due_php' => BcMath::format($newNetDue->__toString(), 2),
                    'updated_at' => $now,
                ]);

                $seq = ((int) SalesInvoiceHistory::where('si_id', $si->id)->max('sequence_no')) + 1;
                SalesInvoiceHistory::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'si_id' => $si->id,
                    'sequence_no' => $seq,
                    'version' => $newVersion,
                    'material_version' => $newMatVersion,
                    'action' => 'adjustment_recorded',
                    'from_status' => $fromStatus,
                    'to_status' => 'adjusted',
                    'actor_json' => $actorJson,
                    'reason' => $input['reason'],
                    'si_reference' => $si->si_reference,
                    'occurred_at' => $now,
                ]);

                $si->load(['lines', 'adjustments.lines']);
                $serialized = SalesInvoiceResource::serialize($si);
                $operationId = (string) Str::uuid();

                ActionReceipt::create($scope + [
                    'id' => $operationId,
                    'fingerprint' => $fingerprint,
                    'status' => 200,
                    'result' => ['data' => [
                        'operation_id' => $operationId,
                        'chapter_id' => $chapterId,
                        'actor_id' => $actor->id,
                        'operation_name' => 'recordSalesInvoiceAdjustment',
                        'action_key' => $actionKey,
                        'resource_kind' => 'sales_invoice',
                        'resource_id' => $si->id,
                        'committed_version' => $newVersion,
                        'committed_material_version' => $newMatVersion,
                        'status_code' => 200,
                        'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
                        'outcome' => 'committed',
                        'result' => $serialized,
                    ]],
                ]);

                $this->outbox->recordIntent(
                    'stage3.sales-invoice.changed.v1',
                    $chapterId,
                    $si->id,
                    $newVersion,
                    $newMatVersion,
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

            return $this->replay($existing, $fingerprint);
        }
    }

    /**
     * Post an automatic immutable negative SI adjustment inside an existing DB transaction
     * (used by RSV-04 backorder lapse or RSV-06 line cancellation).
     */
    public static function postAutomaticNegativeAdjustment(
        SalesInvoice $si,
        SalesOrderLine $soLine,
        string $quantityReduced,
        string $kind,
        string $reason,
        ?User $actor,
        ?string $fallbackActorId,
        CarbonImmutable $at,
        DomainNotificationOutboxService $outbox,
    ): ?SalesInvoiceAdjustment {
        $si->loadMissing(['lines', 'adjustments.lines']);
        $siLine = $si->lines->firstWhere('so_line_id', $soLine->id);
        if (! $siLine) {
            return null;
        }

        $scale = (int) $siLine->quantity_scale;
        $qtyFormatted = BcMath::format($quantityReduced, $scale);
        if (! BcMath::isPositive($qtyFormatted)) {
            return null;
        }

        $unitPrice = BigDecimal::of(BcMath::format((string) ($siLine->effective_unit_price_php ?? '0.00'), 2));
        $rawReduction = BigDecimal::of($qtyFormatted)->multipliedBy($unitPrice)->toScale(2, RoundingMode::HalfUp);
        $currentNet = BigDecimal::of(BcMath::format((string) $si->net_invoice_due_php, 2));
        $cappedReduction = $rawReduction->compareTo($currentNet) > 0 ? $currentNet : $rawReduction;
        if ($cappedReduction->isZero() || $cappedReduction->isNegative()) {
            return null;
        }

        $negAmount = $cappedReduction->negated()->toScale(2);
        $negFormatted = SalesInvoiceResource::formatSignedPhp($negAmount->__toString());

        $newAdjTotal = BigDecimal::of((string) $si->adjustments_total_php)->plus($negAmount)->toScale(2);
        $newNetDue = BigDecimal::of((string) $si->original_invoice_total_php)->plus($newAdjTotal)->toScale(2);
        if ($newNetDue->isNegative()) {
            $newNetDue = BigDecimal::zero()->toScale(2);
        }

        $fromStatus = (string) $si->status;
        $adjNumber = $si->adjustments->count() + 1;
        $actorJson = BuyerResource::actor($actor, $fallbackActorId);
        $adjId = (string) Str::uuid();

        $adjustment = SalesInvoiceAdjustment::create([
            'id' => $adjId,
            'chapter_id' => $si->chapter_id,
            'si_id' => $si->id,
            'adjustment_number' => $adjNumber,
            'kind' => $kind,
            'reason' => $reason,
            'adjustment_amount_php' => $negFormatted,
            'recorded_by' => $actor?->id ?? ($fallbackActorId ?? $si->issued_by),
            'recorded_by_json' => $actorJson,
            'recorded_at' => $at,
        ]);

        SalesInvoiceAdjustmentLine::create([
            'id' => (string) Str::uuid(),
            'adjustment_id' => $adjId,
            'si_line_id' => $siLine->id,
            'so_line_id' => $soLine->id,
            'quantity_reduced' => $qtyFormatted,
            'adjustment_amount_php' => $negFormatted,
        ]);

        $newVersion = (int) $si->version + 1;
        $newMatVersion = (int) $si->material_version + 1;
        $si->update([
            'status' => 'adjusted',
            'version' => $newVersion,
            'material_version' => $newMatVersion,
            'adjustments_total_php' => SalesInvoiceResource::formatSignedPhp($newAdjTotal->__toString()),
            'net_invoice_due_php' => BcMath::format($newNetDue->__toString(), 2),
            'updated_at' => $at,
        ]);

        $seq = ((int) SalesInvoiceHistory::where('si_id', $si->id)->max('sequence_no')) + 1;
        SalesInvoiceHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $si->chapter_id,
            'si_id' => $si->id,
            'sequence_no' => $seq,
            'version' => $newVersion,
            'material_version' => $newMatVersion,
            'action' => 'adjustment_recorded',
            'from_status' => $fromStatus,
            'to_status' => 'adjusted',
            'actor_json' => $actorJson,
            'reason' => $reason,
            'si_reference' => $si->si_reference,
            'occurred_at' => $at,
        ]);

        $outbox->recordIntent(
            'stage3.sales-invoice.changed.v1',
            $si->chapter_id,
            $si->id,
            $newVersion,
            $newMatVersion,
            committedAt: $at,
        );

        return $adjustment;
    }

    private function findSi(Request $request, string $siId, string $lock = 'shared'): SalesInvoice
    {
        $id = OpeningDraftInput::requireUuid($siId, 'sales invoice identifier');
        $authority = $request->attributes->get(ChapterAuthority::class);
        $query = SalesInvoice::where('chapter_id', $authority->chapter->id)
            ->whereKey($id)
            ->with(['lines', 'adjustments.lines']);

        $si = ($lock === 'update' ? $query->lockForUpdate() : $query->sharedLock())->first();
        if (! $si) {
            throw new ContractException(404, 'resource_not_found', 'Sales Invoice not found.');
        }

        return $si;
    }

    private function isEligibleFor(SalesInvoice $si, string $eligibleFor): bool
    {
        $soStatus = $si->salesOrder?->status;

        return match ($eligibleFor) {
            'payment' => in_array($soStatus, ['approved', 'partially_fulfilled', 'fulfilled'], true)
                && BcMath::isPositive((string) $si->net_invoice_due_php),
            'adjust' => BcMath::isPositive((string) $si->net_invoice_due_php),
            'print' => true,
            default => false,
        };
    }

    private function matchesSearch(SalesInvoice $si, string $search): bool
    {
        $haystacks = [
            $si->si_reference,
            $si->so_reference,
            $si->buyer_snapshot['display_name'] ?? null,
            $si->buyer_snapshot['organization_name'] ?? null,
            $si->notes,
        ];
        foreach ($haystacks as $val) {
            if (is_string($val) && $val !== '' && mb_stripos($val, $search) !== false) {
                return true;
            }
        }

        return false;
    }

    private function replay(ActionReceipt $existing, string $fingerprint): JsonResponse
    {
        if (! hash_equals($existing->fingerprint, $fingerprint)) {
            throw SalesFinancePolicyResolver::conflict(
                'action_key_conflict',
                'X-Action-Key was already committed with a different canonical payload.',
                null,
            );
        }

        return response()
            ->json(['data' => $existing->result['data']['result']], $existing->status, ['X-Action-Replayed' => 'true'])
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
