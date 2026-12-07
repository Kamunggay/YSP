<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Http\Resources\BuyerResource;
use App\Models\ActionReceipt;
use App\Models\Adj;
use App\Models\Booth;
use App\Models\BoothSale;
use App\Models\CustomerRelease;
use App\Models\EvidenceRecord;
use App\Models\FinancialResolution;
use App\Models\FinancialResolutionHistory;
use App\Models\FinancialResolutionObligation;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PaymentRefundAdjustment;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\VerifiedPaymentReference;
use App\Services\Authority\ChapterAuthority;
use App\Services\Delivery\AdjSupport;
use App\Services\Delivery\BoothSupport;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Inventory\AdjAndFinanceHistoryReadService;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use App\Services\Shared\SnapshotPage;
use App\Services\Stage4\Stage4ClosureRecomputeService;
use App\Services\Stage4\Stage4Value;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class FinancialResolutionService
{
    public const ACTIONS = [
        'createFinancialResolution' => 'financial_resolutions.manage',
        'approveFinancialResolution' => 'financial_resolutions.approve',
        'rejectFinancialResolution' => 'financial_resolutions.approve',
        'executeFinancialResolution' => 'financial_resolutions.execute',
        'collectUnequalExchangePayment' => 'financial_resolutions.execute',
    ];

    public function __construct(
        private readonly ReferenceSequenceService $sequences,
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly DomainNotificationOutboxService $outbox,
        private readonly BoothReconciliationReadService $boothRecon,
        private readonly AdjAndFinanceHistoryReadService $historyRead,
        private readonly Stage4ClosureRecomputeService $closureRecompute,
    ) {}

    public function obligationCandidates(Request $request, string $chapterId): JsonResponse
    {
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'q', 'kind', 'so_id']);
        $kind = $selectors['kind'] ?? null;
        if ($kind !== null && ! in_array($kind, ['partial_deposit_unfunded_lapse', 'late_payment_no_stock', 'funded_so_cancellation', 'excess_credit_balance'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid kind selector.');
        }
        $soFilter = $this->optionalUuidSelector($selectors['so_id'] ?? null, 'so_id');
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $search = BoothSupport::parseSearch($selectors['q'] ?? null);

        return DB::transaction(function () use ($request, $chapterId, $selectors, $limit, $search, $kind, $soFilter): JsonResponse {
            $obligations = FinancialResolutionObligation::with('salesOrder')
                ->where('chapter_id', $chapterId)
                ->where('status', 'pending_stage4_resolution')
                ->when($kind !== null, fn ($q) => $q->where('kind', $kind))
                ->when($soFilter !== null, fn ($q) => $q->where('so_id', $soFilter))
                ->orderByDesc('created_at')
                ->orderBy('id')
                ->sharedLock()
                ->get();

            $items = [];
            $maxVer = 1;
            foreach ($obligations as $ob) {
                $so = $ob->salesOrder;
                $soRef = (string) $so?->so_reference;
                $buyerLabel = $so?->buyer_snapshot['display_name'] ?? $so?->buyer_snapshot['name'] ?? null;
                $maxVer = max($maxVer, (int) ($so?->version ?? 1));

                if ($search !== null) {
                    $hay = strtolower($soRef.' '.(is_string($buyerLabel) ? $buyerLabel : ''));
                    if (! str_contains($hay, $search)) {
                        continue;
                    }
                }

                $items[] = [
                    'obligation_id' => $ob->id,
                    'chapter_id' => $ob->chapter_id,
                    'so_id' => $ob->so_id,
                    'so_line_id' => $ob->so_line_id,
                    'status' => 'pending_stage4_resolution',
                    'kind' => (string) $ob->kind,
                    'amount_php' => Stage4Value::php($ob->amount_php),
                    'or_ids' => array_values($ob->or_ids ?? []),
                    'repf_id' => $ob->repf_id,
                    'po_id' => $ob->po_id,
                    'linked_demand_canceled' => (bool) $ob->linked_demand_canceled,
                    'blocks_so_closure' => true,
                    'read_only_in_stage3' => true,
                    'reason' => (string) $ob->reason,
                    'created_at' => BoothSupport::formatUtc($ob->created_at),
                    'so_reference' => $soRef,
                    'buyer_label' => is_string($buyerLabel) && trim($buyerLabel) !== '' ? trim($buyerLabel) : '',
                ];
            }

            return SnapshotPage::response(
                $request,
                $chapterId,
                'financial_resolutions.obligation_candidates',
                ['q' => $search, 'kind' => $kind, 'so_id' => $soFilter],
                $limit,
                $selectors['cursor'] ?? null,
                $items,
                $maxVer,
                snapshotContext: ['versioned_view' => true],
                filterMismatchIsStale: true,
            )->header('Cache-Control', 'no-store');
        });
    }

    public function list(Request $request, string $chapterId): JsonResponse
    {
        $selectors = RepfInput::selectors($request, ['limit', 'cursor', 'q', 'status', 'resolution_mode', 'source_kind', 'adj_id', 'so_id', 'booth_id']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $search = BoothSupport::parseSearch($selectors['q'] ?? null);
        $statusFilter = $selectors['status'] ?? null;
        $modeFilter = $selectors['resolution_mode'] ?? null;
        $sourceKindFilter = $selectors['source_kind'] ?? null;

        if ($statusFilter !== null && ! in_array($statusFilter, ['pending_finance_approval', 'approved_pending_execution', 'rejected', 'executed'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid status selector.');
        }
        if ($modeFilter !== null && ! in_array($modeFilter, ['refund_disbursement', 'credit_reapplication', 'additional_payment_collection'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid resolution_mode selector.');
        }
        if ($sourceKindFilter !== null && ! in_array($sourceKindFilter, ['adj', 'financial_obligation'], true)) {
            throw new ContractException(400, 'invalid_selector', 'Invalid source_kind selector.');
        }

        $adjFilter = $this->optionalUuidSelector($selectors['adj_id'] ?? null, 'adj_id');
        $soFilter = $this->optionalUuidSelector($selectors['so_id'] ?? null, 'so_id');
        $boothFilter = $this->optionalUuidSelector($selectors['booth_id'] ?? null, 'booth_id');

        return DB::transaction(function () use ($request, $chapterId, $selectors, $limit, $search, $statusFilter, $modeFilter, $sourceKindFilter, $adjFilter, $soFilter, $boothFilter): JsonResponse {
            $rows = FinancialResolution::where('chapter_id', $chapterId)
                ->when($statusFilter !== null, fn ($q) => $q->where('status', $statusFilter))
                ->when($modeFilter !== null, fn ($q) => $q->where('resolution_mode', $modeFilter))
                ->when($sourceKindFilter !== null, fn ($q) => $q->where('source_kind', $sourceKindFilter))
                ->when($adjFilter !== null, fn ($q) => $q->where('adj_id', $adjFilter))
                ->when($soFilter !== null, fn ($q) => $q->where('so_id', $soFilter))
                ->when($boothFilter !== null, fn ($q) => $q->where('booth_id', $boothFilter))
                ->orderByDesc('updated_at')
                ->orderBy('id')
                ->sharedLock()
                ->get();

            $items = [];
            $maxVer = 1;
            foreach ($rows as $res) {
                $maxVer = max($maxVer, (int) $res->version);
                if ($search !== null) {
                    $hay = strtolower(implode(' ', array_filter([
                        $res->refund_reference ?? '',
                        $res->payment_json['official_receipt_reference'] ?? '',
                        $res->source_kind,
                        $res->adj_id,
                        $res->obligation_id,
                        $res->so_id,
                        $res->resolution_mode,
                        $res->reason,
                    ])));
                    if (! str_contains($hay, $search)) {
                        continue;
                    }
                }
                $items[] = $this->serialize($res);
            }

            return SnapshotPage::response(
                $request,
                $chapterId,
                'financial_resolutions.list',
                [
                    'q' => $search,
                    'status' => $statusFilter,
                    'resolution_mode' => $modeFilter,
                    'source_kind' => $sourceKindFilter,
                    'adj_id' => $adjFilter,
                    'so_id' => $soFilter,
                    'booth_id' => $boothFilter,
                ],
                $limit,
                $selectors['cursor'] ?? null,
                $items,
                $maxVer,
                snapshotContext: ['versioned_view' => true],
                filterMismatchIsStale: true,
            )->header('Cache-Control', 'no-store');
        });
    }

    public function create(Request $request, string $chapterId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['source_kind', 'adj_id', 'obligation_id', 'resolution_mode', 'amount_php', 'reason']);

        $sourceKind = $raw['source_kind'] ?? null;
        if (! in_array($sourceKind, ['adj', 'financial_obligation'], true)) {
            throw BoothSupport::validationError('/source_kind', 'invalid_format', 'source_kind must be adj or financial_obligation.');
        }
        $mode = $raw['resolution_mode'] ?? null;
        if (! in_array($mode, ['refund_disbursement', 'credit_reapplication', 'additional_payment_collection'], true)) {
            throw BoothSupport::validationError('/resolution_mode', 'invalid_format', 'Invalid resolution_mode.');
        }
        $amountPhp = $this->requirePositivePhp($raw['amount_php'] ?? null, '/amount_php');
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');

        $adjId = $raw['adj_id'] ?? null;
        $obId = $raw['obligation_id'] ?? null;
        if ($sourceKind === 'adj') {
            $adjId = BoothSupport::requireUuid($adjId, '/adj_id', 'adj_id');
            if ($obId !== null) {
                throw BoothSupport::validationError('/obligation_id', 'invalid_format', 'obligation_id must be null when source_kind is adj.');
            }
        } else {
            $obId = BoothSupport::requireUuid($obId, '/obligation_id', 'obligation_id');
            if ($adjId !== null) {
                throw BoothSupport::validationError('/adj_id', 'invalid_format', 'adj_id must be null when source_kind is financial_obligation.');
            }
        }

        $fingerprint = CanonicalJson::sha256(['op' => 'createFinancialResolution', 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'createFinancialResolution', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $actor, $sourceKind, $adjId, $obId, $mode, $amountPhp, $reason): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('financial_resolutions.manage');
            $authority->lockPoliciesFor(['financial_resolutions.manage']);

            $adj = null;
            $obligation = null;
            $soId = null;
            $boothId = null;

            if ($sourceKind === 'adj') {
                $adjRef = Adj::where('chapter_id', $chapterId)->whereKey($adjId)->first(['id', 'booth_id', 'source_json', 'material_version']);
                if (! $adjRef) {
                    throw new ContractException(404, 'resource_not_found', 'ADJ not found.');
                }
                if ($adjRef->booth_id !== null) {
                    BoothSupport::findBooth($chapterId, $adjRef->booth_id, forUpdate: true);
                }
                $this->lockClaimSource($chapterId, $adjRef);
                $adj = Adj::where('chapter_id', $chapterId)->whereKey($adjId)->lockForUpdate()->firstOrFail();
                $this->requireCurrentClaimSource($adj, $adjRef);
                if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                    return BoothSupport::replay($existing, $fingerprint);
                }

                if ($mode === 'credit_reapplication') {
                    throw BoothSupport::conflict('invalid_transition', 'credit_reapplication is only supported for Stage 3->4 financial obligations.');
                }
                if ($mode === 'additional_payment_collection') {
                    if ($adj->adj_kind !== 'claim_unequal_exchange' || ! in_array($adj->status, ['approved', 'posted_pending_followup'], true)) {
                        throw BoothSupport::conflict('invalid_transition', 'additional_payment_collection requires an approved or posted claim_unequal_exchange ADJ.');
                    }
                    $dup = FinancialResolution::where('chapter_id', $chapterId)
                        ->where('adj_id', $adj->id)
                        ->where('resolution_mode', 'additional_payment_collection')
                        ->where('status', '!=', 'rejected')
                        ->lockForUpdate()
                        ->exists();
                    if ($dup) {
                        throw BoothSupport::conflict('invalid_transition', 'An active additional payment resolution already exists for this ADJ.');
                    }
                } else {
                    if (! in_array($adj->adj_kind, ['claim_return_refund', 'claim_unequal_exchange'], true)
                        || ! in_array($adj->status, ['approved', 'posted_pending_followup'], true)) {
                        throw BoothSupport::conflict('invalid_transition', 'refund_disbursement requires an approved or posted refund or unequal-exchange ADJ.');
                    }
                    $maxRefund = Stage4Value::php($adj->refundable_php ?? '0.00');
                    if ($adj->adj_kind === 'claim_unequal_exchange') {
                        foreach ($adj->replacement_entitlement_json ?? [] as $line) {
                            $lineValue = BigDecimal::of($line['quantity'])->multipliedBy($line['unit_value_php'])->toScale(2, RoundingMode::HalfUp);
                            $maxRefund = BcMath::add($maxRefund, (string) $lineValue, 2);
                        }
                    }
                    $existingSum = $this->activeResolutionSum($chapterId, adjId: $adj->id, obligationId: null);
                    if (BcMath::comp(BcMath::add($existingSum, $amountPhp, 2), $maxRefund, 2) > 0) {
                        throw BoothSupport::conflict('invalid_transition', 'Financial resolution amount exceeds ADJ refundable balance.');
                    }
                }

                $boothId = $adj->booth_id;
                if (($adj->source_json['source_track'] ?? null) === 'track1' && ! empty($adj->source_json['customer_dr_id'])) {
                    $soId = CustomerRelease::where('chapter_id', $chapterId)
                        ->whereKey($adj->source_json['customer_dr_id'])
                        ->value('so_id');
                }
            } else {
                if ($mode === 'additional_payment_collection') {
                    throw BoothSupport::conflict('invalid_transition', 'additional_payment_collection is only valid on claim_unequal_exchange ADJs.');
                }
                $obligationQuery = FinancialResolutionObligation::where('chapter_id', $chapterId)->whereKey($obId);
                $sourceSoId = (clone $obligationQuery)->value('so_id');
                SalesOrder::where('chapter_id', $chapterId)->whereKey($sourceSoId)->lockForUpdate()->first();
                $obligation = $obligationQuery->lockForUpdate()->first();
                if (! $obligation) {
                    throw new ContractException(404, 'resource_not_found', 'Financial obligation not found.');
                }
                if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                    return BoothSupport::replay($existing, $fingerprint);
                }
                if ($obligation->status !== 'pending_stage4_resolution') {
                    throw BoothSupport::conflict('invalid_transition', 'Financial obligation is already resolved.');
                }
                $existingSum = $this->activeResolutionSum($chapterId, adjId: null, obligationId: $obId);
                if (BcMath::comp(BcMath::add($existingSum, $amountPhp, 2), Stage4Value::php($obligation->amount_php), 2) > 0) {
                    throw BoothSupport::conflict('invalid_transition', 'Financial resolution amount exceeds obligation balance.');
                }
                $soId = $obligation->so_id;
            }

            $now = now('UTC');
            $res = FinancialResolution::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'version' => 1,
                'material_version' => 1,
                'source_kind' => $sourceKind,
                'adj_id' => $adjId,
                'obligation_id' => $obId,
                'so_id' => $soId,
                'booth_id' => $boothId,
                'resolution_mode' => $mode,
                'amount_php' => $amountPhp,
                'reason' => $reason,
                'status' => 'pending_finance_approval',
                'prepared_by' => $actor->id,
            ]);

            if ($adj !== null && $mode === 'additional_payment_collection') {
                $adj->financial_resolution_id = $res->id;
                $adj->buyer_balance_due_php = $amountPhp;
                $adj->version += 1;
                $adj->save();
                $policy = $this->effectiveOperationalPolicyRules($chapterId);
                AdjSupport::recordHistory($adj, 'createFinancialResolution', $actor->id, $now, $reason, $this->historyRead, $authority, $policy);
                $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);
            } elseif ($adj !== null && $adj->financial_resolution_id === null) {
                $adj->financial_resolution_id = $res->id;
                $adj->version += 1;
                $adj->save();
                $policy = $this->effectiveOperationalPolicyRules($chapterId);
                AdjSupport::recordHistory($adj, 'createFinancialResolution', $actor->id, $now, $reason, $this->historyRead, $authority, $policy);
                $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);
            }

            $serialized = $this->serialize($res);
            $this->recordHistory($res, 'createFinancialResolution', $actor->id, $now, $reason, $serialized);
            BoothSupport::storeReceipt($scope, $fingerprint, 'financial_resolution', $res->id, 1, 1, $serialized, 201, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.financial-resolution.changed.v1', $chapterId, $res->id, 1, 1, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 201);
        }, attempts: 3);
    }

    public function show(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        RepfInput::selectors($request);
        $uuid = OpeningDraftInput::requireUuid($resolutionId, 'resolution identifier');

        return DB::transaction(function () use ($chapterId, $uuid): JsonResponse {
            $res = FinancialResolution::where('chapter_id', $chapterId)->whereKey($uuid)->sharedLock()->first();
            if (! $res) {
                throw new ContractException(404, 'resource_not_found', 'Financial resolution not found.');
            }

            return BoothSupport::createdOrOk($this->serialize($res), 200);
        });
    }

    public function history(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $uuid = OpeningDraftInput::requireUuid($resolutionId, 'resolution identifier');

        return DB::transaction(function () use ($request, $chapterId, $uuid, $selectors, $limit): JsonResponse {
            $res = FinancialResolution::where('chapter_id', $chapterId)->whereKey($uuid)->sharedLock()->first();
            if (! $res) {
                throw new ContractException(404, 'resource_not_found', 'Financial resolution not found.');
            }

            $entries = FinancialResolutionHistory::where('chapter_id', $chapterId)
                ->where('financial_resolution_id', $res->id)
                ->orderByDesc('recorded_at')
                ->orderByDesc('version')
                ->orderBy('id')
                ->sharedLock()
                ->get()
                ->map(fn (FinancialResolutionHistory $h): array => [
                    'version' => (int) $h->version,
                    'actor_id' => $h->actor_id,
                    'recorded_at' => BoothSupport::formatUtc($h->recorded_at),
                    'action' => $h->action,
                    'status' => $h->status,
                    'reason' => $h->reason,
                ])
                ->all();

            return SnapshotPage::response(
                $request,
                $chapterId,
                'financial_resolutions.history',
                ['resolution_id' => $res->id],
                $limit,
                $selectors['cursor'] ?? null,
                $entries,
                max(1, (int) $res->version),
            )->header('Cache-Control', 'no-store');
        });
    }

    public function related(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['limit', 'cursor']);
        $limit = BoothSupport::parseLimit($selectors['limit'] ?? null);
        $uuid = OpeningDraftInput::requireUuid($resolutionId, 'resolution identifier');

        return DB::transaction(function () use ($request, $authority, $chapterId, $uuid, $selectors, $limit): JsonResponse {
            $res = FinancialResolution::where('chapter_id', $chapterId)->whereKey($uuid)->sharedLock()->first();
            if (! $res) {
                throw new ContractException(404, 'resource_not_found', 'Financial resolution not found.');
            }

            $records = [];
            if ($res->adj_id !== null && $authority->allows('adjs.read')) {
                $adj = Adj::where('chapter_id', $chapterId)->whereKey($res->adj_id)->first();
                if ($adj) {
                    $records[] = [
                        'kind' => 'adj',
                        'id' => $adj->id,
                        'label' => 'ADJ '.($adj->reference_number ?? $adj->id),
                    ];
                }
            }
            if ($res->so_id !== null && $authority->allows('sales_orders.read')) {
                $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($res->so_id)->first();
                if ($so) {
                    $records[] = [
                        'kind' => 'sales_order',
                        'id' => $so->id,
                        'label' => 'Sales Order '.$so->so_reference,
                    ];
                }
            }
            if ($res->booth_id !== null && $authority->allows('booths.read')) {
                $booth = Booth::where('chapter_id', $chapterId)->whereKey($res->booth_id)->first();
                if ($booth && $authority->canReadBooth($booth, 'booths.read')) {
                    $records[] = [
                        'kind' => 'booth',
                        'id' => $booth->id,
                        'label' => 'Booth '.$booth->reference,
                    ];
                }
            }
            if (is_array($res->payment_json) && ! empty($res->payment_json['official_receipt_id']) && $authority->allows('payments.read')) {
                $records[] = [
                    'kind' => 'official_receipt',
                    'id' => (string) $res->payment_json['official_receipt_id'],
                    'label' => 'Additional Payment '.($res->payment_json['official_receipt_reference'] ?? ''),
                ];
            }
            if ($res->obligation_id !== null
                && FinancialResolutionObligation::where('chapter_id', $chapterId)->whereKey($res->obligation_id)->exists()) {
                $records[] = ['kind' => 'financial_obligation', 'id' => $res->obligation_id, 'label' => 'Financial obligation'];
            }
            if ($authority->allows('supplier_followups.read') && Schema::hasTable('supplier_followups')) {
                $sourceKey = $res->source_kind === 'adj' ? 'adj_id' : 'obligation_id';
                $sourceId = $res->{$sourceKey};
                $followups = $sourceId === null ? [] : DB::table('supplier_followups')
                    ->where('chapter_id', $chapterId)->where($sourceKey, $sourceId)->pluck('id');
                foreach ($followups as $id) {
                    $records[] = ['kind' => 'supplier_followup', 'id' => $id, 'label' => 'Supplier follow-up'];
                }
            }
            usort($records, fn (array $a, array $b): int => [$a['kind'], $a['id']] <=> [$b['kind'], $b['id']]);

            return SnapshotPage::response(
                $request,
                $chapterId,
                'financial_resolutions.related',
                ['resolution_id' => $res->id],
                $limit,
                $selectors['cursor'] ?? null,
                $records,
                max(1, (int) $res->version),
                snapshotContext: ['versioned_view' => true],
            )->header('Cache-Control', 'no-store');
        });
    }

    public function print(Request $request, string $chapterId, string $resolutionId): Response
    {
        RepfInput::selectors($request);
        $uuid = OpeningDraftInput::requireUuid($resolutionId, 'resolution identifier');
        $res = FinancialResolution::where('chapter_id', $chapterId)->whereKey($uuid)->sharedLock()->first();
        if (! $res) {
            throw new ContractException(404, 'resource_not_found', 'Financial resolution not found.');
        }

        return BoothSupport::printHtml('Financial Resolution '.$res->id, [
            'Resolution ID' => $res->id,
            'Source Kind' => $res->source_kind,
            'Mode' => $res->resolution_mode,
            'Status' => $res->status,
            'Amount (PHP)' => Stage4Value::php($res->amount_php),
            'Reason' => $res->reason,
            'Prepared By' => $res->prepared_by,
            'Approved By' => (string) ($res->approved_by ?? 'Pending'),
            'Approved At' => BoothSupport::formatUtc($res->approved_at) ?? 'Pending',
            'Executed By' => (string) ($res->executed_by ?? 'Pending'),
            'Executed At' => BoothSupport::formatUtc($res->executed_at) ?? 'Pending',
            'Refund Reference (RFND)' => (string) ($res->refund_reference ?? 'None'),
            'OR Reference' => (string) ($res->payment_json['official_receipt_reference'] ?? 'None'),
        ]);
    }

    public function approve(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $uuid = OpeningDraftInput::requireUuid($resolutionId, 'resolution identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);

        $fingerprint = CanonicalJson::sha256(['op' => 'approveFinancialResolution', 'resolution_id' => $uuid, 'expected_version' => $expectedVersion]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'approveFinancialResolution', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $uuid, $actor, $expectedVersion): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('financial_resolutions.approve');
            $authority->lockPoliciesFor(['financial_resolutions.approve']);

            $res = FinancialResolution::where('chapter_id', $chapterId)->whereKey($uuid)->lockForUpdate()->first();
            if (! $res) {
                throw new ContractException(404, 'resource_not_found', 'Financial resolution not found.');
            }
            if ($actor->id === $res->prepared_by) {
                throw new ContractException(403, 'independence_required', 'Preparers cannot approve their own financial resolution.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            if ((int) $res->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'Financial resolution version mismatch.');
            }
            if ($res->status !== 'pending_finance_approval') {
                throw BoothSupport::conflict('invalid_transition', 'Financial resolution must be in pending_finance_approval status.');
            }

            $now = now('UTC');
            $res->status = 'approved_pending_execution';
            $res->approved_by = $actor->id;
            $res->approved_at = $now;
            $res->version += 1;
            $res->save();

            $serialized = $this->serialize($res);
            $this->recordHistory($res, 'approveFinancialResolution', $actor->id, $now, null, $serialized);
            BoothSupport::storeReceipt($scope, $fingerprint, 'financial_resolution', $res->id, (int) $res->version, (int) $res->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.financial-resolution.changed.v1', $chapterId, $res->id, (int) $res->version, (int) $res->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function reject(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $uuid = OpeningDraftInput::requireUuid($resolutionId, 'resolution identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'reason']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $reason = $this->requireReason($raw['reason'] ?? null, '/reason');

        $fingerprint = CanonicalJson::sha256(['op' => 'rejectFinancialResolution', 'resolution_id' => $uuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'rejectFinancialResolution', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $uuid, $actor, $expectedVersion, $reason): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('financial_resolutions.approve');
            $authority->lockPoliciesFor(['financial_resolutions.approve']);

            $resRef = FinancialResolution::where('chapter_id', $chapterId)->whereKey($uuid)->first(['id', 'adj_id']);
            if (! $resRef) {
                throw new ContractException(404, 'resource_not_found', 'Financial resolution not found.');
            }
            $adj = $resRef->adj_id !== null
                ? Adj::where('chapter_id', $chapterId)->whereKey($resRef->adj_id)->lockForUpdate()->first()
                : null;
            $res = FinancialResolution::where('chapter_id', $chapterId)->whereKey($uuid)->lockForUpdate()->firstOrFail();

            if ($actor->id === $res->prepared_by) {
                throw new ContractException(403, 'independence_required', 'Preparers cannot reject their own financial resolution.');
            }
            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            if ((int) $res->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'Financial resolution version mismatch.');
            }
            if ($res->status !== 'pending_finance_approval') {
                throw BoothSupport::conflict('invalid_transition', 'Financial resolution must be in pending_finance_approval status.');
            }

            $now = now('UTC');
            $res->status = 'rejected';
            $res->rejection_reason = $reason;
            $res->version += 1;
            $res->save();

            if ($adj !== null && $adj->financial_resolution_id === $res->id) {
                $adj->financial_resolution_id = null;
                $adj->version += 1;
                $adj->save();
                $policy = $this->effectiveOperationalPolicyRules($chapterId);
                AdjSupport::recordHistory($adj, 'rejectFinancialResolution', $actor->id, $now, $reason, $this->historyRead, $authority, $policy);
                $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);
            }

            $serialized = $this->serialize($res);
            $this->recordHistory($res, 'rejectFinancialResolution', $actor->id, $now, $reason, $serialized);
            BoothSupport::storeReceipt($scope, $fingerprint, 'financial_resolution', $res->id, (int) $res->version, (int) $res->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.financial-resolution.changed.v1', $chapterId, $res->id, (int) $res->version, (int) $res->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        });
    }

    public function execute(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $uuid = OpeningDraftInput::requireUuid($resolutionId, 'resolution identifier');
        $raw = $request->all();

        $fingerprint = CanonicalJson::sha256(['op' => 'executeFinancialResolution', 'resolution_id' => $uuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'executeFinancialResolution', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $uuid, $actor, $raw): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('financial_resolutions.execute');
            $authority->lockPoliciesFor(['financial_resolutions.execute']);

            $resMeta = FinancialResolution::where('chapter_id', $chapterId)->whereKey($uuid)->first(['id', 'booth_id', 'adj_id', 'obligation_id', 'so_id', 'resolution_mode']);
            if (! $resMeta) {
                throw new ContractException(404, 'resource_not_found', 'Financial resolution not found.');
            }

            if ($resMeta->obligation_id !== null && $resMeta->so_id !== null) {
                $soIds = [$resMeta->so_id];
                $targetSoId = $raw['target_so_id'] ?? null;
                if ($resMeta->resolution_mode === 'credit_reapplication' && is_string($targetSoId) && Str::isUuid($targetSoId)) {
                    $soIds[] = $targetSoId;
                }
                SalesOrder::where('chapter_id', $chapterId)->whereIn('id', $soIds)
                    ->orderBy('id')->lockForUpdate()->get();
                FinancialResolutionObligation::where('chapter_id', $chapterId)->where('so_id', $resMeta->so_id)
                    ->orderBy('id')->lockForUpdate()->get();
            }

            $booth = null;
            $reqBoothId = is_string($raw['booth_id'] ?? null) ? $raw['booth_id'] : null;
            $lockBoothId = $resMeta->booth_id ?? $reqBoothId;
            if ($lockBoothId !== null && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $lockBoothId) === 1) {
                $booth = Booth::where('chapter_id', $chapterId)->whereKey($lockBoothId)->lockForUpdate()->first();
            }
            $adjRef = $resMeta->adj_id !== null ? Adj::where('chapter_id', $chapterId)->whereKey($resMeta->adj_id)->first() : null;
            $sourceSale = $this->lockClaimSource($chapterId, $adjRef);
            $boothSales = ($raw['disbursement_source'] ?? null) === 'booth_cash' && $booth !== null
                ? $this->boothRecon->lockSalesForCashRefund($booth)
                : [];
            $adj = $resMeta->adj_id !== null
                ? Adj::where('chapter_id', $chapterId)->whereKey($resMeta->adj_id)->lockForUpdate()->first()
                : null;
            $this->requireCurrentClaimSource($adj, $adjRef);
            $resolutionQuery = FinancialResolution::where('chapter_id', $chapterId);
            $res = $resMeta->obligation_id === null
                ? $resolutionQuery->whereKey($uuid)->lockForUpdate()->firstOrFail()
                : $resolutionQuery->where('obligation_id', $resMeta->obligation_id)->orderBy('id')
                    ->lockForUpdate()->get()->firstWhere('id', $uuid);

            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            if ($res->resolution_mode === 'additional_payment_collection') {
                throw BoothSupport::conflict('invalid_transition', 'Use collectUnequalExchangePayment for additional_payment_collection.');
            }
            if ($res->resolution_mode === 'refund_disbursement') {
                return $this->executeRefund($authority, $res, $adj, $booth, $sourceSale, $boothSales, $actor->id, $raw, $scope, $fingerprint);
            }

            return $this->executeCreditReapplication($authority, $res, $actor->id, $raw, $scope, $fingerprint);
        }, attempts: 3);
    }

    public function collectAdditionalPayment(Request $request, string $chapterId, string $resolutionId): JsonResponse
    {
        $actionKey = BoothSupport::requireActionKey($request);
        $actor = $request->user();
        $uuid = OpeningDraftInput::requireUuid($resolutionId, 'resolution identifier');
        $raw = $request->all();
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'amount_php', 'channel', 'received_at', 'payment_account_id', 'channel_transaction_reference']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $amountPhp = $this->requirePositivePhp($raw['amount_php'] ?? null, '/amount_php');
        $channel = $raw['channel'] ?? null;
        if (! in_array($channel, ['cash', 'gcash'], true)) {
            throw BoothSupport::validationError('/channel', 'invalid_format', 'channel must be cash or gcash.');
        }
        $receivedAt = BoothSupport::parseUtcInstant($raw['received_at'] ?? null, '/received_at');
        $accountId = $raw['payment_account_id'] ?? null;
        $channelRef = $raw['channel_transaction_reference'] ?? null;
        if ($channel === 'cash') {
            if ($accountId !== null || $channelRef !== null) {
                throw BoothSupport::validationError('/payment_account_id', 'invalid_format', 'Cash collection must omit payment_account_id and channel_transaction_reference.');
            }
        } else {
            $accountId = BoothSupport::requireUuid($accountId, '/payment_account_id', 'payment_account_id');
            if (! is_string($channelRef) || trim($channelRef) === '' || mb_strlen($channelRef) > 120) {
                throw BoothSupport::validationError('/channel_transaction_reference', 'required', 'channel_transaction_reference is required for gcash.');
            }
            $channelRef = trim($channelRef);
        }

        $fingerprint = CanonicalJson::sha256(['op' => 'collectUnequalExchangePayment', 'resolution_id' => $uuid, 'body' => $raw]);
        $scope = BoothSupport::actionScope($chapterId, $actor->id, 'collectUnequalExchangePayment', $actionKey);

        return DB::transaction(function () use ($scope, $fingerprint, $chapterId, $uuid, $actor, $expectedVersion, $amountPhp, $channel, $receivedAt, $accountId, $channelRef): JsonResponse {
            $authority = ChapterAuthority::forChapter($actor, $chapterId);
            $authority->requireAction('financial_resolutions.execute');
            $authority->lockPoliciesFor(['financial_resolutions.execute']);

            $resMeta = FinancialResolution::where('chapter_id', $chapterId)->whereKey($uuid)->first(['id', 'booth_id', 'adj_id']);
            if (! $resMeta) {
                throw new ContractException(404, 'resource_not_found', 'Financial resolution not found.');
            }
            $booth = $resMeta->booth_id !== null
                ? BoothSupport::findBooth($chapterId, $resMeta->booth_id, forUpdate: true)
                : null;
            $adjRef = $resMeta->adj_id !== null ? Adj::where('chapter_id', $chapterId)->whereKey($resMeta->adj_id)->first() : null;
            $this->lockClaimSource($chapterId, $adjRef);
            $adj = $resMeta->adj_id !== null
                ? Adj::where('chapter_id', $chapterId)->whereKey($resMeta->adj_id)->lockForUpdate()->first()
                : null;
            $this->requireCurrentClaimSource($adj, $adjRef);
            $res = FinancialResolution::where('chapter_id', $chapterId)->whereKey($uuid)->lockForUpdate()->firstOrFail();

            if ($existing = ActionReceipt::where($scope)->sharedLock()->first()) {
                return BoothSupport::replay($existing, $fingerprint);
            }

            if ((int) $res->version !== $expectedVersion) {
                throw BoothSupport::conflict('version_conflict', 'Financial resolution version mismatch.');
            }
            if ($res->resolution_mode !== 'additional_payment_collection' || $res->status !== 'approved_pending_execution') {
                throw BoothSupport::conflict('invalid_transition', 'Resolution must be an approved additional_payment_collection.');
            }
            if (! $adj) {
                throw BoothSupport::conflict('invalid_transition', 'Linked ADJ not found.');
            }

            $accountsPolicy = BoothSupport::requirePaymentAccountsPolicy($chapterId);
            BoothSupport::requireChapterPolicy($chapterId, 'reference_series', 'FINANCE', 'OrReferenceSeriesPolicyValue');

            $expectedResAmt = Stage4Value::php($res->amount_php);
            $expectedAdjDue = $adj->buyer_balance_due_php !== null ? Stage4Value::php($adj->buyer_balance_due_php) : null;
            if (BcMath::comp($amountPhp, $expectedResAmt, 2) !== 0
                || ($expectedAdjDue !== null && BcMath::comp($amountPhp, $expectedAdjDue, 2) !== 0)) {
                throw BoothSupport::conflict('additional_payment_unverified', 'Collected payment amount must equal buyer_balance_due_php.');
            }

            $accountSnap = null;
            if ($channel === 'gcash') {
                $account = collect(SalesFinancePolicyResolver::activeAccountsFromPolicy($accountsPolicy, $chapterId))
                    ->firstWhere('payment_account_id', $accountId);
                if (! $account || ($account['channel'] ?? null) !== 'gcash') {
                    throw BoothSupport::validationError('/payment_account_id', 'invalid_format', 'payment_account_id must be an active FINANCE-approved gcash account.');
                }
                $accountSnap = SalesFinancePolicyResolver::accountSnapshot($account);
            } else {
                $cashAccount = collect(SalesFinancePolicyResolver::activeAccountsFromPolicy($accountsPolicy, $chapterId))
                    ->firstWhere('channel', 'cash');
                if (! $cashAccount) {
                    throw BoothSupport::conflict('additional_payment_unverified', 'Collection requires an active FINANCE-approved cash account.');
                }
                $accountId = $cashAccount['payment_account_id'];
                $accountSnap = SalesFinancePolicyResolver::accountSnapshot($cashAccount);
            }

            $so = $res->so_id !== null
                ? SalesOrder::where('chapter_id', $chapterId)->whereKey($res->so_id)->lockForUpdate()->firstOrFail()
                : null;
            $now = now('UTC');
            $paymentId = (string) Str::uuid();
            if ($channel === 'gcash') {
                try {
                    VerifiedPaymentReference::create([
                        'id' => (string) Str::uuid(),
                        'payment_account_id' => $accountId,
                        'channel_transaction_reference' => $channelRef,
                        'payment_id' => $paymentId,
                        'chapter_id' => $chapterId,
                        'verified_at' => $now,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw BoothSupport::conflict('duplicate_payment_reference', 'Channel transaction reference has already been verified.');
                }
            }

            $followups = is_array($adj->followups_json) ? $adj->followups_json : [];
            $followups['financial_pending'] = false;
            $adj->followups_json = $followups;
            $adj->version += 1;
            $this->closureRecompute->recomputeAdj($adj);

            $orRef = $this->sequences->nextReference($chapterId, 'OR', requireApprovedPolicy: true)['reference'];
            $actorJson = BuyerResource::actor($actor, $actor->id);
            Payment::create([
                'id' => $paymentId,
                'chapter_id' => $chapterId,
                'so_id' => $so?->id,
                'so_reference' => (string) $so?->so_reference,
                'si_id' => null,
                'buyer_snapshot' => $so?->buyer_snapshot ?? ['display_name' => 'Buyer'],
                'status' => 'verified',
                'version' => 1,
                'material_version' => 1,
                'currency' => 'PHP',
                'channel' => $channel,
                'payment_account_id' => $accountId,
                'payment_account_snapshot' => $accountSnap,
                'amount_php' => $amountPhp,
                'channel_transaction_reference' => $channelRef,
                'buyer_paid_at' => $receivedAt,
                'actual_received_at' => $receivedAt,
                'or_reference' => $orRef,
                'direct_finance_cash_collection' => $channel === 'cash',
                'independent_reconciliation_required' => false,
                'grants_credit_authority' => false,
                'grants_funding_authority' => false,
                'grants_release_authority' => false,
                'allocated_total_php' => $amountPhp,
                'unallocated_credit_php' => '0.00',
                'submitted_by' => $actor->id,
                'submitted_by_json' => $actorJson,
                'submitted_at' => $now,
                'verified_by' => $actor->id,
                'verified_by_json' => $actorJson,
                'verified_at' => $now,
            ]);
            if ($so !== null) {
                $this->outbox->recordIntent('stage3.payment.changed.v1', $chapterId, $paymentId, 1, 1, committedAt: $now);
            }

            $res->status = 'executed';
            $res->executed_by = $actor->id;
            $res->executed_at = $now;
            $res->payment_json = [
                'payment_id' => $paymentId,
                'official_receipt_id' => $paymentId,
                'official_receipt_reference' => $orRef,
            ];
            $res->version += 1;
            $res->save();

            $policy = $this->effectiveOperationalPolicyRules($chapterId);
            AdjSupport::recordHistory($adj, 'collectUnequalExchangePayment', $actor->id, $now, null, $this->historyRead, $authority, $policy);
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);

            if ($booth !== null) {
                $booth->version += 1;
                $booth->save();
                BoothSupport::recordBoothHistory($booth, $actor->id, $now, "additional_payment_collected:{$orRef}");
                $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);
            }

            $serialized = $this->serialize($res);
            $this->recordHistory($res, 'collectUnequalExchangePayment', $actor->id, $now, null, $serialized);
            BoothSupport::storeReceipt($scope, $fingerprint, 'financial_resolution', $res->id, (int) $res->version, (int) $res->material_version, $serialized, 200, $now, (string) Str::uuid());
            $this->outbox->recordIntent('stage4.financial-resolution.changed.v1', $chapterId, $res->id, (int) $res->version, (int) $res->material_version, committedAt: $now);

            return BoothSupport::createdOrOk($serialized, 200);
        }, attempts: 3);
    }

    private function requireCurrentClaimSource(?Adj $adj, ?Adj $snapshot): void
    {
        if ($adj?->material_version !== $snapshot?->material_version) {
            throw BoothSupport::conflict('version_conflict', 'The linked ADJ material changed.');
        }
    }

    private function lockClaimSource(string $chapterId, ?Adj $adj): ?BoothSale
    {
        $source = $adj?->source_json ?? [];
        if (isset($source['booth_sale_id'])) {
            return BoothSale::where('chapter_id', $chapterId)->whereKey($source['booth_sale_id'])->lockForUpdate()->firstOrFail();
        } elseif (isset($source['customer_dr_id'])) {
            CustomerRelease::where('chapter_id', $chapterId)->whereKey($source['customer_dr_id'])->lockForUpdate()->firstOrFail();
        }

        return null;
    }

    /** @param list<array<string, mixed>> $boothSales */
    private function executeRefund(
        ChapterAuthority $authority,
        FinancialResolution $res,
        ?Adj $adj,
        ?Booth $booth,
        ?BoothSale $sourceSale,
        array $boothSales,
        string $actorId,
        array $raw,
        array $scope,
        string $fingerprint,
    ): JsonResponse {
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'disbursement_source', 'disbursement_channel', 'booth_id', 'disbursed_at', 'refund_execution_proof']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $source = $raw['disbursement_source'] ?? null;
        $channel = $raw['disbursement_channel'] ?? null;
        if (! in_array($source, ['chapter_treasury', 'booth_cash'], true)) {
            throw BoothSupport::validationError('/disbursement_source', 'invalid_format', 'Invalid disbursement_source.');
        }
        if (! in_array($channel, ['cash', 'gcash'], true)) {
            throw BoothSupport::validationError('/disbursement_channel', 'invalid_format', 'Invalid disbursement_channel.');
        }
        $reqBoothId = $raw['booth_id'] ?? null;
        if ($source === 'chapter_treasury') {
            if ($reqBoothId !== null) {
                throw BoothSupport::validationError('/booth_id', 'invalid_format', 'booth_id must be null for chapter_treasury refunds.');
            }
        } else {
            $reqBoothId = BoothSupport::requireUuid($reqBoothId, '/booth_id', 'booth_id');
            if ($channel !== 'cash') {
                throw BoothSupport::validationError('/disbursement_channel', 'invalid_format', 'booth_cash refunds require cash disbursement_channel.');
            }
        }
        $disbursedAt = BoothSupport::parseUtcInstant($raw['disbursed_at'] ?? null, '/disbursed_at');

        if ((int) $res->version !== $expectedVersion) {
            throw BoothSupport::conflict('version_conflict', 'Financial resolution version mismatch.');
        }
        if ($res->status !== 'approved_pending_execution') {
            throw BoothSupport::conflict('invalid_transition', 'Financial resolution must be approved_pending_execution.');
        }

        $chapterId = $res->chapter_id;
        $finPolicy = BoothSupport::requireChapterPolicy($chapterId, 'adj_financial_policy', 'FINANCE', 'AdjFinancialPolicyValue')['rules'];
        BoothSupport::requireChapterPolicy($chapterId, 'reference_series', 'FINANCE', 'RfndReferenceSeriesPolicyValue');

        if (empty($raw['refund_execution_proof'])) {
            throw BoothSupport::conflict('evidence_missing', 'Refund execution proof is required.');
        }
        $proofBytes = BoothSupport::validateEvidenceBytes($raw['refund_execution_proof'], '/refund_execution_proof');

        $allowedSources = $finPolicy['allowed_refund_disbursement_sources'] ?? [];
        if (! in_array($source, $allowedSources, true)) {
            throw BoothSupport::conflict('invalid_transition', "Disbursement source {$source} is disallowed by adj_financial_policy.");
        }

        $amountPhp = Stage4Value::php($res->amount_php);
        if ($source === 'booth_cash') {
            if (! ($finPolicy['allow_booth_cash_refunds'] ?? false)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth cash refunds are disabled by adj_financial_policy.');
            }
            if (! $booth || $res->booth_id === null || $reqBoothId !== $res->booth_id) {
                throw BoothSupport::conflict('invalid_transition', 'booth_cash refund requires matching linked booth.');
            }
            if (! in_array($booth->status, ['trading', 'closing_in_progress'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Booth cash refunds require an active trading or closing_in_progress booth.');
            }
            $maxRefund = Stage4Value::php($finPolicy['max_booth_cash_refund_php'] ?? '0.00');
            if (BcMath::comp($amountPhp, $maxRefund, 2) > 0) {
                throw BoothSupport::conflict('invalid_transition', 'Refund amount exceeds policy max_booth_cash_refund_php ceiling.');
            }
            $boothCash = $this->boothRecon->salesCashStillDueForRefund($booth, $boothSales);
            if (BcMath::comp($amountPhp, $boothCash, 2) > 0) {
                throw BoothSupport::conflict('invalid_transition', 'Refund amount exceeds open booth sales cash.');
            }
        }

        $material = [
            'resolution_id' => $res->id,
            'amount_php' => $amountPhp,
            'disbursement_source' => $source,
            'disbursement_channel' => $channel,
            'booth_id' => $reqBoothId,
            'disbursed_at' => BoothSupport::formatUtc($disbursedAt),
        ];
        $now = now('UTC');
        $coverageResult = $this->adjustPaymentCoverageForRefund($res, $adj, $sourceSale, $actorId, $now);
        $obligation = $this->lockResolutionObligation($res);
        $so = $res->so_id === null ? null
            : SalesOrder::where('chapter_id', $chapterId)->whereKey($res->so_id)->lockForUpdate()->firstOrFail();

        $res->status = 'executed';
        $res->executed_by = $actorId;
        $res->executed_at = $now;
        $res->disbursement_source = $source;
        if ($obligation !== null && $so !== null) {
            $res->save();
            $this->closureRecompute->recomputeObligations($so, $actorId, $now);
        }
        if ($adj !== null) {
            $followups = is_array($adj->followups_json) ? $adj->followups_json : [];
            $followups['financial_pending'] = false;
            $adj->followups_json = $followups;
            $adj->version += 1;
            $this->closureRecompute->recomputeAdj($adj);
        }

        $verifiedProof = $this->evidence->verifyCurrentBytes(
            $chapterId,
            $proofBytes,
            'refund_execution_proof',
            fn (EvidenceRecord $r): bool => $r->record_id === $res->id,
        );
        $this->evidence->recordMatch($chapterId, $actorId, [
            'target' => ['purpose' => 'refund_execution_proof', 'record_id' => $res->id],
            'material_version' => (int) $res->material_version,
            'sha256' => CanonicalJson::sha256($material),
        ], $verifiedProof, null, 'Refund execution', $material['disbursed_at'], null);

        $rfndRef = $this->sequences->nextReference($chapterId, 'RFND', requireApprovedPolicy: true)['reference'];

        $res->refund_reference = $rfndRef;
        $res->evidence_version_id = $verifiedProof['version_id'];
        $res->refund_json = [
            'material' => $material,
            'refund_reference' => $rfndRef,
            'refund_execution_proof' => $verifiedProof,
        ];
        $res->refund_coverage_adjustment_json = [
            'adjusted_amount_php' => $coverageResult['adjusted_amount_php'],
            'remaining_unconsumed_credit_php' => $coverageResult['remaining_unconsumed_credit_php'],
        ];
        $res->version += 1;
        $res->save();

        if ($source === 'booth_cash' && $booth !== null) {
            $booth->version += 1;
            $booth->save();
            BoothSupport::recordBoothHistory($booth, $actorId, $now, "refund_executed:{$rfndRef}");
            $this->outbox->recordIntent('stage4.booth.changed.v1', $chapterId, $booth->id, (int) $booth->version, (int) $booth->material_version, committedAt: $now);
        }

        if ($adj !== null) {
            $opPolicy = $this->effectiveOperationalPolicyRules($chapterId);
            AdjSupport::recordHistory($adj, 'executeFinancialResolution', $actorId, $now, null, $this->historyRead, $authority, $opPolicy);
            $this->outbox->recordIntent('stage4.adj.changed.v1', $chapterId, $adj->id, (int) $adj->version, (int) $adj->material_version, committedAt: $now);
        }

        foreach ($coverageResult['touched_payment_ids'] as $pid) {
            $p = Payment::whereKey($pid)->first();
            if ($p) {
                $this->outbox->recordIntent('stage3.payment.changed.v1', $chapterId, $p->id, (int) $p->version, (int) $p->material_version, committedAt: $now);
            }
        }

        $serialized = $this->serialize($res);
        $this->recordHistory($res, 'executeFinancialResolution', $actorId, $now, null, $serialized);
        BoothSupport::storeReceipt($scope, $fingerprint, 'financial_resolution', $res->id, (int) $res->version, (int) $res->material_version, $serialized, 200, $now, (string) Str::uuid());
        $this->outbox->recordIntent('stage4.financial-resolution.changed.v1', $chapterId, $res->id, (int) $res->version, (int) $res->material_version, committedAt: $now);

        return BoothSupport::createdOrOk($serialized, 200);
    }

    private function lockResolutionObligation(FinancialResolution $res): ?FinancialResolutionObligation
    {
        if ($res->obligation_id === null) {
            return null;
        }

        return FinancialResolutionObligation::where('chapter_id', $res->chapter_id)
            ->where('so_id', $res->so_id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->firstWhere('id', $res->obligation_id)
            ?? throw BoothSupport::conflict('invalid_transition', 'Financial obligation not found.');
    }

    private function executeCreditReapplication(
        ChapterAuthority $authority,
        FinancialResolution $res,
        string $actorId,
        array $raw,
        array $scope,
        string $fingerprint,
    ): JsonResponse {
        BoothSupport::rejectUnexpectedFields($raw, ['expected_version', 'target_so_id']);
        $expectedVersion = $this->requireExpectedVersion($raw['expected_version'] ?? null);
        $targetSoId = BoothSupport::requireUuid($raw['target_so_id'] ?? null, '/target_so_id', 'target_so_id');

        if ((int) $res->version !== $expectedVersion) {
            throw BoothSupport::conflict('version_conflict', 'Financial resolution version mismatch.');
        }
        if ($res->status !== 'approved_pending_execution' || $res->source_kind !== 'financial_obligation' || $res->obligation_id === null) {
            throw BoothSupport::conflict('invalid_transition', 'credit_reapplication requires an approved financial_obligation resolution.');
        }
        if ($targetSoId === $res->so_id) {
            throw BoothSupport::conflict('invalid_transition', 'target_so_id must differ from the source Sales Order.');
        }

        $chapterId = $res->chapter_id;
        $amountPhp = Stage4Value::php($res->amount_php);
        $orIds = FinancialResolutionObligation::where('chapter_id', $chapterId)->whereKey($res->obligation_id)->firstOrFail()->or_ids ?? [];
        $payments = $this->lockSourcePayments($chapterId, $res->so_id, $orIds);
        $allocations = PaymentCreditAllocation::where('chapter_id', $chapterId)
            ->where('so_id', $res->so_id)
            ->whereIn('payment_id', $payments->modelKeys())
            ->where('unconsumed_release_coverage_php', '>', 0)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->sortBy([['allocated_at', 'asc'], ['id', 'asc']]);

        $obligation = $this->lockResolutionObligation($res);

        $soIds = array_values(array_unique(array_filter([$res->so_id, $targetSoId])));
        sort($soIds);
        $sos = SalesOrder::with('lines')
            ->where('chapter_id', $chapterId)
            ->whereIn('id', $soIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        /** @var SalesOrder|null $sourceSo */
        $sourceSo = $res->so_id !== null ? $sos->get($res->so_id) : null;
        /** @var SalesOrder|null $targetSo */
        $targetSo = $sos->get($targetSoId);
        if (! $targetSo || in_array($targetSo->status, ['canceled', 'rejected', 'closed'], true)) {
            throw BoothSupport::conflict('invalid_transition', 'target_so_id must be an active Sales Order in the same chapter.');
        }
        if ($sourceSo && $sourceSo->buyer_id !== null && $targetSo->buyer_id !== null && $sourceSo->buyer_id !== $targetSo->buyer_id) {
            throw BoothSupport::conflict('invalid_transition', 'target_so_id must belong to the same buyer.');
        }
        $targetLine = $targetSo->lines->sortBy('line_number')->first();
        if (! $targetLine) {
            throw BoothSupport::conflict('invalid_transition', 'target_so_id has no Sales Order lines.');
        }

        $totalUnconsumed = '0.00';
        foreach ($allocations as $a) {
            $totalUnconsumed = BcMath::add($totalUnconsumed, Stage4Value::php($a->unconsumed_release_coverage_php), 2);
        }
        if (BcMath::comp($amountPhp, $totalUnconsumed, 2) > 0) {
            throw BoothSupport::conflict('refund_exceeds_unconsumed_credit', 'Credit reapplication exceeds unconsumed obligation credit.');
        }

        $now = now('UTC');
        $remaining = $amountPhp;
        $sourcePayment = null;
        foreach ($allocations as $alloc) {
            if (! BcMath::isPositive($remaining)) {
                break;
            }
            $avail = Stage4Value::php($alloc->unconsumed_release_coverage_php);
            $take = BcMath::comp($avail, $remaining, 2) >= 0 ? $remaining : $avail;
            $alloc->unconsumed_release_coverage_php = BcMath::sub($avail, $take, 2);
            $alloc->save();
            $sourcePayment ??= $payments->firstWhere('id', $alloc->payment_id);
            $remaining = BcMath::sub($remaining, $take, 2);
        }
        if (! $sourcePayment) {
            throw BoothSupport::conflict('refund_exceeds_unconsumed_credit', 'Source verified payment not found for credit reapplication.');
        }

        $actorUser = User::whereKey($actorId)->first();
        $newAlloc = PaymentCreditAllocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapterId,
            'payment_id' => $sourcePayment->id,
            'or_reference' => (string) $sourcePayment->or_reference,
            'so_id' => $targetSo->id,
            'so_line_id' => $targetLine->id,
            'purpose' => 'credit_reapplication',
            'amount_php' => $amountPhp,
            'consumed_release_coverage_php' => '0.00',
            'unconsumed_release_coverage_php' => $amountPhp,
            'allocated_by' => $actorId,
            'allocated_by_json' => BuyerResource::actor($actorUser ?? $authority->membership->user, $actorId),
            'allocated_at' => $now,
            'notes' => "Credit reapplied from obligation {$obligation->id}",
        ]);

        $res->status = 'executed';
        $res->executed_by = $actorId;
        $res->executed_at = $now;
        $res->credit_json = [
            'target_so_id' => $targetSo->id,
            'credit_allocation_id' => $newAlloc->id,
        ];
        $res->version += 1;
        $res->save();

        $this->closureRecompute->recomputeObligations($sourceSo, $actorId, $now);

        $sourcePayment->version += 1;
        $sourcePayment->save();
        $this->outbox->recordIntent('stage3.payment.changed.v1', $chapterId, $sourcePayment->id, (int) $sourcePayment->version, (int) $sourcePayment->material_version, committedAt: $now);

        $serialized = $this->serialize($res);
        $this->recordHistory($res, 'executeFinancialResolution', $actorId, $now, null, $serialized);
        BoothSupport::storeReceipt($scope, $fingerprint, 'financial_resolution', $res->id, (int) $res->version, (int) $res->material_version, $serialized, 200, $now, (string) Str::uuid());
        $this->outbox->recordIntent('stage4.financial-resolution.changed.v1', $chapterId, $res->id, (int) $res->version, (int) $res->material_version, committedAt: $now);

        return BoothSupport::createdOrOk($serialized, 200);
    }

    /**
     * Private internal participant: reduce unconsumed payment coverage FIFO keeping original ORs immutable.
     *
     * @return array{adjusted_amount_php: string, remaining_unconsumed_credit_php: string, touched_payment_ids: list<string>}
     */
    private function adjustPaymentCoverageForRefund(
        FinancialResolution $res,
        ?Adj $adj,
        ?BoothSale $sale,
        string $actorId,
        CarbonInterface $now,
    ): array {
        $chapterId = $res->chapter_id;
        $amountPhp = Stage4Value::php($res->amount_php);
        $sourceTrack = $adj?->source_json['source_track'] ?? null;

        if ($sale !== null) {
            $priorAdjusted = (string) PaymentRefundAdjustment::where('chapter_id', $chapterId)
                ->where('booth_sale_id', $sale->id)
                ->lockForUpdate()
                ->sum('adjusted_amount_php');
            $unconsumed = BcMath::sub(Stage4Value::php($sale->total_php), Stage4Value::php($priorAdjusted), 2);
            if (BcMath::comp($amountPhp, $unconsumed, 2) > 0) {
                throw BoothSupport::conflict('refund_exceeds_unconsumed_credit', 'Refund exceeds remaining unconsumed booth sale amount.');
            }
            $remAfter = BcMath::sub($unconsumed, $amountPhp, 2);
            PaymentRefundAdjustment::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'financial_resolution_id' => $res->id,
                'payment_id' => $sale->id,
                'allocation_id' => null,
                'booth_sale_id' => $sale->id,
                'adjusted_amount_php' => $amountPhp,
                'remaining_unconsumed_credit_php' => $remAfter,
                'recorded_by' => $actorId,
                'recorded_at' => $now,
            ]);

            return [
                'adjusted_amount_php' => $amountPhp,
                'remaining_unconsumed_credit_php' => $remAfter,
                'touched_payment_ids' => [],
            ];
        }

        $orIds = [];
        $soId = $res->so_id;
        if ($res->obligation_id !== null) {
            $ob = FinancialResolutionObligation::where('chapter_id', $chapterId)->whereKey($res->obligation_id)->first();
            if ($ob) {
                $orIds = array_values(array_filter($ob->or_ids ?? []));
                $soId ??= $ob->so_id;
            }
        } elseif ($sourceTrack === 'track1' && ! empty($adj?->source_json['official_receipt_id'])) {
            $orIds = [(string) $adj->source_json['official_receipt_id']];
        }

        $payments = $this->lockSourcePayments($chapterId, $soId, $orIds);
        if ($payments->isEmpty()) {
            throw BoothSupport::conflict('refund_exceeds_unconsumed_credit', 'No verified payment covers this refund.');
        }

        $allocations = PaymentCreditAllocation::where('chapter_id', $chapterId)
            ->whereIn('payment_id', $payments->modelKeys())
            ->when($sourceTrack !== 'track1', fn ($q) => $q->where('so_id', $soId))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $sourceAllocations = $allocations->where('so_id', $soId)->filter(fn ($allocation) => BcMath::isPositive($allocation->unconsumed_release_coverage_php))->sortBy([['allocated_at', 'asc'], ['id', 'asc']]);
        $totalUnconsumed = '0.00';
        foreach ($sourceAllocations as $a) {
            $totalUnconsumed = BcMath::add($totalUnconsumed, Stage4Value::php($a->unconsumed_release_coverage_php), 2);
        }
        $unallocated = [];
        foreach ($payments as $payment) {
            $unallocated[$payment->id] = $payment->availableUnallocatedCredit(lock: true);
            $totalUnconsumed = BcMath::add($totalUnconsumed, $unallocated[$payment->id], 2);
        }

        $releaseReturnPool = '0.00';
        if ($sourceTrack === 'track1') {
            $priorRefunds = PaymentRefundAdjustment::where('chapter_id', $chapterId)
                ->whereIn('payment_id', $payments->modelKeys())
                ->whereNull('booth_sale_id')
                ->lockForUpdate()
                ->get(['allocation_id', 'adjusted_amount_php', 'unallocated_credit_reduction_php']);
            $receiptTotal = '0.00';
            $legacyUnallocatedRefunds = '0.00';
            foreach ($payments as $payment) {
                $receiptTotal = BcMath::add($receiptTotal, $payment->amount_php, 2);
                // Older refunds debited the stored unallocated balance before adjustments tracked that split.
                $legacyDebit = BcMath::sub(BcMath::sub($payment->amount_php, $payment->allocated_total_php, 2), $payment->unallocated_credit_php, 2);
                $legacyUnallocatedRefunds = BcMath::add($legacyUnallocatedRefunds, BcMath::max('0.00', $legacyDebit, 2), 2);
            }
            $netReceiptTotal = $receiptTotal;
            foreach ($priorRefunds as $adjustment) {
                $netReceiptTotal = BcMath::sub($netReceiptTotal, $adjustment->adjusted_amount_php, 2);
            }
            foreach ($allocations->where('so_id', '!=', $soId) as $allocation) {
                $netReceiptTotal = BcMath::sub($netReceiptTotal, Stage4Value::php($allocation->unconsumed_release_coverage_php), 2);
                $netReceiptTotal = BcMath::sub($netReceiptTotal, Stage4Value::php($allocation->consumed_release_coverage_php), 2);
            }
            if (BcMath::comp($amountPhp, $netReceiptTotal, 2) > 0) {
                throw BoothSupport::conflict('refund_exceeds_unconsumed_credit', 'Refund amount exceeds remaining receipt value.');
            }
            $consumedCoverage = '0.00';
            foreach ($allocations->where('so_id', $soId) as $allocation) {
                $consumedCoverage = BcMath::add($consumedCoverage, $allocation->consumed_release_coverage_php, 2);
            }
            $unlinkedRefunds = '0.00';
            foreach ($priorRefunds->whereNull('allocation_id') as $adjustment) {
                $unlinkedRefunds = BcMath::add($unlinkedRefunds, BcMath::sub($adjustment->adjusted_amount_php, $adjustment->unallocated_credit_reduction_php, 2), 2);
            }
            $consumedRefunds = BcMath::max('0.00', BcMath::sub($unlinkedRefunds, $legacyUnallocatedRefunds, 2), 2);
            $releaseReturnPool = BcMath::max('0.00', BcMath::sub($consumedCoverage, $consumedRefunds, 2), 2);
        }

        if (BcMath::comp($amountPhp, BcMath::add($totalUnconsumed, $releaseReturnPool, 2), 2) > 0) {
            throw BoothSupport::conflict('refund_exceeds_unconsumed_credit', 'Refund amount exceeds unconsumed payment credit.');
        }

        $remaining = $amountPhp;
        $runningUnconsumed = $totalUnconsumed;
        $touchedPayments = [];

        foreach ($sourceAllocations as $alloc) {
            if (! BcMath::isPositive($remaining)) {
                break;
            }
            $avail = Stage4Value::php($alloc->unconsumed_release_coverage_php);
            $take = BcMath::comp($avail, $remaining, 2) >= 0 ? $remaining : $avail;
            $alloc->unconsumed_release_coverage_php = BcMath::sub($avail, $take, 2);
            $alloc->save();

            $runningUnconsumed = BcMath::sub($runningUnconsumed, $take, 2);
            PaymentRefundAdjustment::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'financial_resolution_id' => $res->id,
                'payment_id' => $alloc->payment_id,
                'allocation_id' => $alloc->id,
                'booth_sale_id' => null,
                'adjusted_amount_php' => $take,
                'remaining_unconsumed_credit_php' => $runningUnconsumed,
                'recorded_by' => $actorId,
                'recorded_at' => $now,
            ]);
            $touchedPayments[$alloc->payment_id] = true;
            $remaining = BcMath::sub($remaining, $take, 2);
        }

        foreach ($payments as $p) {
            if (! BcMath::isPositive($remaining)) {
                break;
            }
            $avail = $unallocated[$p->id];
            if (! BcMath::isPositive($avail)) {
                continue;
            }
            $take = BcMath::comp($avail, $remaining, 2) >= 0 ? $remaining : $avail;

            $runningUnconsumed = BcMath::sub($runningUnconsumed, $take, 2);
            PaymentRefundAdjustment::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'financial_resolution_id' => $res->id,
                'payment_id' => $p->id,
                'allocation_id' => null,
                'booth_sale_id' => null,
                'adjusted_amount_php' => $take,
                'unallocated_credit_reduction_php' => $take,
                'remaining_unconsumed_credit_php' => $runningUnconsumed,
                'recorded_by' => $actorId,
                'recorded_at' => $now,
            ]);
            $touchedPayments[$p->id] = true;
            $remaining = BcMath::sub($remaining, $take, 2);
        }

        if (BcMath::isPositive($remaining)) {
            $payment = $payments->first();
            PaymentRefundAdjustment::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'financial_resolution_id' => $res->id,
                'payment_id' => $payment->id,
                'allocation_id' => null,
                'booth_sale_id' => null,
                'adjusted_amount_php' => $remaining,
                'remaining_unconsumed_credit_php' => $runningUnconsumed,
                'recorded_by' => $actorId,
                'recorded_at' => $now,
            ]);
            $touchedPayments[$payment->id] = true;
        }

        foreach ($payments as $payment) {
            if (isset($touchedPayments[$payment->id])) {
                $payment->increment('version');
            }
        }

        return [
            'adjusted_amount_php' => $amountPhp,
            'remaining_unconsumed_credit_php' => $runningUnconsumed,
            'touched_payment_ids' => array_keys($touchedPayments),
        ];
    }

    /** @return Collection<int, Payment> */
    private function lockSourcePayments(string $chapterId, ?string $soId, array $orIds): Collection
    {
        return Payment::where('chapter_id', $chapterId)
            ->where('status', 'verified')
            ->whereNotNull('so_id')
            ->when($orIds !== [], fn ($q) => $q->whereIn('id', $orIds), fn ($q) => $q->where('so_id', $soId))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /** @return array<string, mixed> */
    private function serialize(FinancialResolution $res): array
    {
        $isExecuted = $res->status === 'executed';
        $isApproved = in_array($res->status, ['approved_pending_execution', 'executed'], true);

        return [
            'id' => $res->id,
            'chapter_id' => $res->chapter_id,
            'version' => (int) $res->version,
            'material_version' => (int) $res->material_version,
            'source_kind' => $res->source_kind,
            'adj_id' => $res->adj_id,
            'obligation_id' => $res->obligation_id,
            'so_id' => $res->so_id,
            'booth_id' => $res->booth_id,
            'resolution_mode' => $res->resolution_mode,
            'amount_php' => Stage4Value::php($res->amount_php),
            'reason' => $res->reason,
            'status' => $res->status,
            'prepared_by' => $res->prepared_by,
            'updated_at' => BoothSupport::formatUtc($res->updated_at),
            'approved_by' => $isApproved ? $res->approved_by : null,
            'approved_at' => $isApproved ? BoothSupport::formatUtc($res->approved_at) : null,
            'rejection_reason' => $res->status === 'rejected' ? $res->rejection_reason : null,
            'executed_by' => $isExecuted ? $res->executed_by : null,
            'executed_at' => $isExecuted ? BoothSupport::formatUtc($res->executed_at) : null,
            'refund' => $isExecuted && $res->resolution_mode === 'refund_disbursement' ? $res->refund_json : null,
            'credit' => $isExecuted && $res->resolution_mode === 'credit_reapplication' ? $res->credit_json : null,
            'payment' => $isExecuted && $res->resolution_mode === 'additional_payment_collection' ? $res->payment_json : null,
        ];
    }

    private function recordHistory(
        FinancialResolution $res,
        string $action,
        string $actorId,
        CarbonInterface $at,
        ?string $reason,
        array $snapshot,
    ): void {
        FinancialResolutionHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $res->chapter_id,
            'financial_resolution_id' => $res->id,
            'version' => (int) $res->version,
            'actor_id' => $actorId,
            'recorded_at' => $at,
            'action' => $action,
            'status' => $res->status,
            'reason' => $reason,
            'snapshot_json' => $snapshot,
        ]);
    }

    private function activeResolutionSum(string $chapterId, ?string $adjId, ?string $obligationId): string
    {
        $rows = FinancialResolution::where('chapter_id', $chapterId)
            ->when($adjId !== null, fn ($q) => $q->where('adj_id', $adjId))
            ->when($obligationId !== null, fn ($q) => $q->where('obligation_id', $obligationId))
            ->where('status', '!=', 'rejected')
            ->when($adjId !== null, fn ($q) => $q->where('resolution_mode', 'refund_disbursement'))
            ->lockForUpdate()
            ->get(['amount_php']);
        $sum = '0.00';
        foreach ($rows as $r) {
            $sum = BcMath::add($sum, Stage4Value::php($r->amount_php), 2);
        }

        return $sum;
    }

    /** @return array<string, mixed> */
    private function effectiveOperationalPolicyRules(string $chapterId): array
    {
        $at = now();
        $policies = PolicyRecord::where('chapter_id', $chapterId)
            ->where('policy_code', 'adj_operational_policy')
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->sortByDesc('policy_version');
        $effective = $policies->first(fn (PolicyRecord $row) => ChapterAuthority::policyState($row, 'CHAPTER_HEAD', 'AdjOperationalPolicyValue', at: $at) === 'effective');

        return $effective && is_array($effective->rules_json) ? $effective->rules_json : [];
    }

    private function optionalUuidSelector(mixed $val, string $name): ?string
    {
        if ($val === null) {
            return null;
        }
        try {
            return OpeningDraftInput::requireUuid($val, $name);
        } catch (ContractException) {
            throw new ContractException(400, 'invalid_selector', "Invalid {$name} selector.");
        }
    }

    private function requireExpectedVersion(mixed $val): int
    {
        if (! is_int($val) || $val < 1) {
            throw BoothSupport::validationError('/expected_version', 'invalid_type', 'expected_version must be a positive integer.');
        }

        return $val;
    }

    private function requirePositivePhp(mixed $val, string $pointer): string
    {
        if (! is_string($val) || preg_match('/\A(?:0|[1-9][0-9]*)\.[0-9]{2}\z/', $val) !== 1 || ! BcMath::isPositive($val)) {
            throw BoothSupport::validationError($pointer, 'invalid_format', "{$pointer} must be a positive PHP amount.");
        }

        return $val;
    }

    private function requireReason(mixed $val, string $pointer): string
    {
        if (! is_string($val) || trim($val) === '' || mb_strlen($val) > 500) {
            throw BoothSupport::validationError($pointer, 'required', "{$pointer} must be a non-empty string up to 500 chars.");
        }

        return trim($val);
    }
}
