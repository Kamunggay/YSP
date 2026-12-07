<?php

namespace App\Services\Inventory;

use App\Http\Resources\RepfResource;
use App\Models\Adj;
use App\Models\Booth;
use App\Models\Donation;
use App\Models\FinancialResolutionObligation;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\ReceivingDiscrepancy;
use App\Models\ReceivingHold;
use App\Models\Repf;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SupplierFollowup;
use App\Services\Authority\ChapterAuthority;
use App\Services\Delivery\AdjService;
use App\Services\Delivery\AdjSupport;
use App\Services\Sales\BoothReconciliationReadService;
use App\Services\Shared\BcMath;
use App\Services\Shared\Stage2ReportRecords as Records;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OfficerAlerts
{
    public const TYPES = [
        'low_stock_rop', 'repf_pending_approval', 'po_pending_approval', 'da_pending_acknowledgment',
        'demand_changed', 'open_receiving_discrepancy', 'active_missing_source_hold', 'open_rf_shortage',
        'so_pending_review', 'so_backorder_cost_pending', 'so_backorder_cost_exceeded',
        'so_payment_verification_pending', 'so_reservation_expired_notify_buyer', 'so_backorder_funding_lapsed',
        'so_pickup_overdue', 'so_financial_resolution_pending', 'booth_pending_approval',
        'booth_manual_or_reconciliation_pending', 'booth_open_variance_or_damage', 'booth_remittance_discrepancy',
        'adj_pending_inspection_or_recount', 'adj_pending_approval', 'adj_variance_pending_second_approval',
        'refund_approved_pending_execution', 'supplier_followup_pending',
    ];

    public function __construct(private InventoryReport $inventory, private BoothReconciliationReadService $reconciliation, private AdjAndFinanceHistoryReadService $adjHistory, private AdjService $adjService) {}

    public function build(ChapterAuthority $authority, array $duties, array $filters, CarbonImmutable $now): array
    {
        $chapterId = $authority->chapter->id;
        $alerts = [];
        $add = function (string $type, string $severity, string $kind, array $responsible, string $route, string $summary, callable $rows) use ($authority, $chapterId, $duties, $filters, &$alerts): void {
            $eligible = array_values(array_intersect($responsible, $duties));
            if (isset($filters['responsible_duty'])) {
                $eligible = array_intersect($eligible, [$filters['responsible_duty']]);
            }
            if ($eligible === [] || ($filters['alert_type'] ?? $type) !== $type || ($filters['severity'] ?? $severity) !== $severity) {
                return;
            }

            foreach ($rows() as $row) {
                [$id, $reference, $detectedAt] = $row;
                $duty = collect($eligible)->first(fn (string $code) => (! isset($row['duties']) || in_array($code, $row['duties'], true))
                    && ($authority->allowsDuty($code, $row['unit_id'] ?? null) || (($row['adj_approval'] ?? false) && $authority->adjAlternateGrant($id, [$code]) !== null)));
                if ($duty === null) {
                    continue;
                }
                $path = str_replace('{id}', $row['target_id'] ?? $id, $route);
                $alerts[] = [
                    'alert_key' => "$type:$kind:$id", 'alert_type' => $type, 'severity' => $severity,
                    'record_kind' => $kind, 'record_id' => $id, 'record_reference' => $reference,
                    'responsible_duty' => $duty, 'summary' => $summary,
                    'target_route_hint' => "/api/v1/chapters/$chapterId/$path",
                    'detected_at' => $detectedAt,
                ];
            }
        };

        $add('low_stock_rop', 'warning', 'variant', ['INVENTORY', 'PURCHASING'],
            'replenishment/needs?variant_id={id}', 'Usable stockroom balance is at or below the approved reorder point.',
            fn () => $this->lowStock($chapterId, $now));
        $approvers = ['BUDGET_APPROVER', 'CHAPTER_HEAD'];
        $repfs = Repf::where('chapter_id', $chapterId)->orderBy('id');
        $orders = PurchaseOrder::where('chapter_id', $chapterId)->orderBy('id');
        $add('repf_pending_approval', 'warning', 'repf', $approvers,
            'repfs/{id}', 'Replenishment request is awaiting independent budget review.',
            fn () => (clone $repfs)->where('status', 'pending_budget_review')->get()->map(fn ($row) => [
                $row->id, $row->repf_reference, $row->review_json['submitted_at'] ?? self::timestamp($row),
            ]));
        $add('po_pending_approval', 'warning', 'purchase_order', $approvers,
            'purchase-orders/{id}', 'Purchase Order is awaiting approval.',
            fn () => (clone $orders)->where('status', 'pending_approval')->get()->map(fn ($row) => [
                $row->id, $row->po_reference, $row->review_json['submitted_at'] ?? self::timestamp($row),
            ]));
        $daPolicy = Records::policy($chapterId, 'da_authorization', 'CHAPTER_HEAD', 'DaAuthorizationPolicyValue', $now);
        $add('da_pending_acknowledgment', 'info', 'donation', $daPolicy['acknowledge_duties'] ?? ['CHAPTER_HEAD', 'FINANCE', 'INVENTORY', 'RECEIVING'],
            'donations/{id}', 'Donation is awaiting signed acknowledgment.',
            fn () => Donation::where('chapter_id', $chapterId)->where('status', 'pending_acknowledgment')->orderBy('id')->get()
                ->map(fn ($row) => [$row->id, $row->reference, self::timestamp($row)]));

        $demandDuties = ['PURCHASING', ...$approvers];
        $add('demand_changed', 'critical', 'repf', $demandDuties,
            'repfs/{id}', 'Linked RF demand was canceled. Review the remaining replenishment request.',
            fn () => $repfs->where('linked_demand_canceled', true)
                ->whereNotIn('status', ['ordered', 'canceled', 'rejected'])->get()
                ->map(fn ($row) => [$row->id, $row->repf_reference, self::timestamp($row, $row->linked_demand_canceled_at)]));
        $add('demand_changed', 'critical', 'purchase_order', $demandDuties,
            'purchase-orders/{id}', 'Linked RF demand was canceled. Review the remaining Purchase Order.',
            fn () => $orders->where('linked_demand_canceled', true)
                ->whereIn('status', ['draft', 'returned_for_revision', 'pending_approval', ...Records::OPEN_PO])->get()
                ->map(fn ($row) => [$row->id, $row->po_reference, self::timestamp($row, $row->linked_demand_canceled_at)]));
        $add('open_receiving_discrepancy', 'critical', 'receiving_discrepancy', ['RECEIVING', 'PURCHASING', 'INVENTORY', 'CHAPTER_HEAD'],
            'receiving-discrepancies/{id}', 'Receiving discrepancy is awaiting resolution.',
            fn () => ReceivingDiscrepancy::where('chapter_id', $chapterId)->whereIn('status', Records::OPEN_DISCREPANCY)
                ->with('receivingReport')->orderBy('id')->get()->map(fn ($row) => [
                    $row->id, $row->receivingReport?->rm_reference, self::timestamp($row, $row->created_at),
                ]));
        $add('active_missing_source_hold', 'warning', 'receiving_hold', ['RECEIVING', 'INVENTORY', 'CHAPTER_HEAD'],
            'receiving-holds/{id}', 'Undocumented delivery is awaiting source linkage or refusal.',
            fn () => ReceivingHold::where('chapter_id', $chapterId)->where('status', 'held')->orderBy('id')->get()
                ->map(fn ($row) => [$row->id, null, self::timestamp($row, $row->arrived_at)]));
        $add('open_rf_shortage', 'warning', 'internal_rf', ['INVENTORY', 'PURCHASING', 'DISPATCH'],
            'allocation-queue?rf_id={id}', 'Approved RF has outstanding demand without an active reservation.',
            fn () => Records::rfLines($chapterId)->get()
                ->filter(fn ($line) => $line->rf->status === 'approved' && BcMath::isPositive(Records::shortage($line)))
                ->unique('rf_id')->sortBy('rf_id')->map(fn ($line) => [
                    $line->rf_id, $line->rf->rf_number, RepfResource::instant($line->rf->approved_at), 'unit_id' => $line->rf->requesting_unit_id,
                ]));

        $this->salesAlerts($authority, $now, $add);
        $this->deliveryAlerts($authority, $add);

        return $alerts;
    }

    private function salesAlerts(ChapterAuthority $authority, CarbonImmutable $now, callable $add): void
    {
        $chapter = $authority->chapter->id;
        $orders = SalesOrder::where('chapter_id', $chapter)->orderBy('id');
        $orderRow = fn ($order, $at = null) => [$order->id, $order->so_reference, self::timestamp($order, $at)];
        $route = 'sales-orders/{id}';

        if ($authority->allows('sales_orders.read')) {
            $add('so_pending_review', 'warning', 'sales_order', ['SALES_REVIEWER', 'FINANCE'], $route,
                'Sales Order is awaiting review.', fn () => (clone $orders)->where('status', 'pending_review')->get()->map(fn ($order) => $orderRow($order)));
            $lines = SalesOrderLine::whereHas('salesOrder', fn ($query) => $query->where('chapter_id', $chapter)->whereNotIn('status', ['canceled', 'closed']))
                ->with('salesOrder')->orderBy('id');
            foreach ([
                ['so_backorder_cost_pending', 'backorder_pending_cost', ['FINANCE'], 'Backorder is awaiting cost approval.'],
                ['so_backorder_cost_exceeded', 'backorder_cost_review_required', ['SALES_REVIEWER', 'BUDGET_APPROVER', 'CHAPTER_HEAD'], 'Backorder cost exceeds its approved threshold.'],
                ['so_backorder_funding_lapsed', 'backorder_unfunded_lapsed', ['SALES_OFFICER', 'FINANCE'], 'Backorder funding deadline has lapsed.'],
            ] as [$type, $state, $duties, $summary]) {
                $add($type, 'warning', 'sales_order_line', $duties, $route, $summary,
                    fn () => (clone $lines)->where('demand_state', $state)->get()->map(fn ($line) => [
                        $line->id, $line->salesOrder->so_reference, self::timestamp($line), 'target_id' => $line->so_id,
                    ]));
            }

            $add('so_reservation_expired_notify_buyer', 'warning', 'sales_order', ['SALES_OFFICER'], $route,
                'An unpaid reservation expired. Contact the buyer.',
                fn () => (clone $orders)->whereHas('soReservations', fn ($query) => $query->whereNotNull('expired_at'))
                    ->withMax('soReservations', 'expired_at')
                    ->withMax(['communications as last_expiry_notice' => fn ($query) => $query->where('purpose', 'reservation_expiry_notice')], 'communicated_at')
                    ->get()->filter(fn ($order) => $order->last_expiry_notice === null
                        || CarbonImmutable::parse($order->last_expiry_notice, 'UTC')->lt(CarbonImmutable::parse($order->so_reservations_max_expired_at, 'UTC')))
                    ->map(fn ($order) => $orderRow($order, CarbonImmutable::parse($order->so_reservations_max_expired_at, 'UTC'))));

            $add('so_pickup_overdue', 'warning', 'sales_order', ['SALES_OFFICER', 'DISPATCH'], $route,
                'Protected goods are awaiting overdue pickup or delivery.',
                fn () => (clone $orders)->whereIn('status', ['approved', 'partially_fulfilled'])
                    ->where('pickup_deadline_at', '<=', $now)
                    ->whereHas('soReservations', fn ($query) => $query->whereIn('status', ['reserved_paid_protected', 'backorder_replenished_protected'])
                        ->where('quantity_active', '>', 0))
                    ->get()->map(fn ($order) => $orderRow($order, $order->pickup_deadline_at)));

            $add('so_financial_resolution_pending', 'warning', 'financial_resolution_obligation', ['FINANCE', 'SALES_REVIEWER', 'CHAPTER_HEAD'], $route,
                'Sales Order has an unresolved financial obligation.',
                fn () => FinancialResolutionObligation::where('chapter_id', $chapter)->where('status', 'pending_stage4_resolution')
                    ->whereHas('salesOrder', fn ($query) => $query->where('chapter_id', $chapter))
                    ->with('salesOrder')->orderBy('id')->get()->map(fn ($obligation) => [
                        $obligation->id, $obligation->salesOrder->so_reference, self::timestamp($obligation), 'target_id' => $obligation->so_id,
                    ]));
        }

        if ($authority->allows('payments.read')) {
            $add('so_payment_verification_pending', 'warning', 'payment', ['FINANCE'], 'payments/{id}',
                'Payment is awaiting verification.', fn () => Payment::where('chapter_id', $chapter)
                    ->where('status', 'pending_verification')->orderBy('id')->get()
                    ->map(fn ($payment) => [$payment->id, null, self::timestamp($payment, $payment->submitted_at)]));
        }
    }

    private function deliveryAlerts(ChapterAuthority $authority, callable $add): void
    {
        $chapter = $authority->chapter->id;
        $actor = $authority->membership->user_id;
        $booths = Booth::where('chapter_id', $chapter)->orderBy('id');
        $add('booth_pending_approval', 'warning', 'booth', ['CHAPTER_HEAD', 'FINANCE'], 'booths/{id}',
            'Booth setup is awaiting an independent approval.',
            fn () => (clone $booths)->whereIn('status', ['pending_approval', 'operational_approved', 'financial_approved'])
                ->get()->filter(fn ($booth) => $authority->canReadBooth($booth) && ! in_array($actor, [$booth->prepared_by, $booth->custodian_id], true))
                ->map(fn ($booth) => [
                    $booth->id, $booth->reference, self::timestamp($booth),
                    'duties' => array_keys(array_filter([
                        'CHAPTER_HEAD' => $booth->status !== 'operational_approved' && $actor !== ($booth->financial_approval_json['actor_id'] ?? null),
                        'FINANCE' => $booth->status !== 'financial_approved' && $actor !== ($booth->operational_approval_json['actor_id'] ?? null),
                    ])),
                ]));

        $projections = [];
        foreach ([
            ['booth_manual_or_reconciliation_pending', ['FINANCE', 'INDEPENDENT_REVIEWER'], 'Manual OR booklet reconciliation is incomplete.', ['manual_or_unreconciled', 'manual_or_missing_numbers']],
            ['booth_open_variance_or_damage', ['INVENTORY', 'CHAPTER_HEAD', 'FINANCE'], 'Booth has unresolved damage or count variance.', ['unresolved_damage_adj', 'unresolved_count_variance_adj']],
            ['booth_remittance_discrepancy', ['FINANCE'], 'Booth has an unresolved remittance discrepancy.', []],
        ] as [$type, $duties, $summary, $codes]) {
            $add($type, 'warning', 'booth', $duties, 'booths/{id}', $summary, function () use ($booths, $authority, $codes, &$projections) {
                return (clone $booths)->whereNotIn('status', ['closed', 'canceled'])->withExists('closeoutReviews')->get()
                    ->filter(function (Booth $booth) use ($authority, $codes, &$projections): bool {
                        if (! $authority->canReadBooth($booth) || ($codes === [] && ! $booth->closeout_reviews_exists)) {
                            return false;
                        }
                        if (! isset($projections[$booth->id])) {
                            $projection = $this->reconciliation->projectBooth($booth);
                            $cash = $projection['cash_reconciliation'];
                            $projections[$booth->id] = [
                                'blockers' => array_column($projection['closure_blockers'], 'code'),
                                'discrepancy' => $cash['cash_difference_php'] !== '0.00' || $cash['gcash_difference_php'] !== '0.00',
                            ];
                        }

                        return $codes === []
                            ? $projections[$booth->id]['discrepancy']
                            : array_intersect($codes, $projections[$booth->id]['blockers']) !== [];
                    })->map(fn ($booth) => [$booth->id, $booth->reference, self::timestamp($booth)]);
            });
        }

        $policy = null;
        $approvers = ['INVENTORY', 'FINANCE', 'CHAPTER_HEAD', 'SALES_OFFICER', 'SALES_REVIEWER', 'DISPATCH', 'BOOTH_CUSTODIAN', 'INDEPENDENT_REVIEWER'];
        foreach ([
            ['adj_pending_inspection_or_recount', ['INVENTORY', 'INDEPENDENT_REVIEWER'], ['pending_inspection', 'pending_recount'], 'Adjustment is awaiting inspection or recount.'],
            ['adj_pending_approval', $approvers, ['pending_approval'], 'Adjustment is awaiting independent approval.'],
            ['adj_variance_pending_second_approval', ['CHAPTER_HEAD', 'FINANCE', 'INDEPENDENT_REVIEWER', 'SALES_OFFICER', 'SALES_REVIEWER', 'INVENTORY', 'DISPATCH', 'BOOTH_CUSTODIAN'], ['pending_second_approval'], 'Variance adjustment requires a remaining independent approval.'],
        ] as [$type, $duties, $statuses, $summary]) {
            $add($type, 'warning', 'adj', $duties, 'adjs/{id}', $summary, function () use ($authority, $chapter, $actor, $statuses, &$policy) {
                $adjs = Adj::where('chapter_id', $chapter)->whereIn('status', $statuses)->with('approvals')->orderBy('id')->get();
                if ($adjs->isEmpty()) {
                    return [];
                }

                $policy ??= $this->adjService->effectiveOperationalPolicyRules($chapter);
                $linkedBooths = Booth::where('chapter_id', $chapter)->whereIn('id', $adjs->pluck('booth_id')->filter())->get()->keyBy('id');

                return $adjs->map(function (Adj $adj) use ($authority, $actor, $policy, $linkedBooths) {
                    $booth = $linkedBooths->get($adj->booth_id);
                    $variance = in_array($adj->adj_kind, [...AdjSupport::VARIANCE_KINDS, 'stockroom_count_variance'], true);
                    if (($adj->status === 'pending_second_approval' && ! $variance)
                        || ! $this->adjService->canAccessAdj($authority, $adj, $booth, 'adjs.read', $policy)) {
                        return null;
                    }
                    $excluded = $variance
                        ? AdjSupport::excludedVarianceActors($adj, $booth)
                        : [$adj->prepared_by, ...($adj->affected_custodian_user_ids_json ?? [])];
                    if ($adj->status !== 'pending_inspection' && in_array($actor, $excluded, true)) {
                        return null;
                    }
                    $eligible = match ($adj->status) {
                        'pending_inspection' => ['INVENTORY'],
                        'pending_recount' => ['INVENTORY', 'INDEPENDENT_REVIEWER'],
                        default => $this->adjApprovalDuties($adj, $authority, $policy, $excluded, $variance),
                    };
                    if ($booth === null || $booth->custodian_id !== $actor) {
                        $eligible = array_diff($eligible, ['BOOTH_CUSTODIAN']);
                    }

                    return [$adj->id, $adj->reference_number, self::timestamp($adj), 'duties' => $eligible, 'adj_approval' => in_array($adj->status, ['pending_approval', 'pending_second_approval'], true)];
                })->filter();
            });
        }

        if ($authority->allows('financial_resolutions.read') && $authority->allows('financial_resolutions.execute')) {
            $add('refund_approved_pending_execution', 'warning', 'financial_resolution', ['FINANCE'], 'financial-resolutions/{id}',
                'Approved refund awaits independent execution.', function () use ($chapter, $actor) {
                    if (! Schema::hasTable('financial_resolutions')) {
                        return [];
                    }

                    return DB::table('financial_resolutions')->where('chapter_id', $chapter)
                        ->where('status', 'approved_pending_execution')->where('resolution_mode', 'refund_disbursement')
                        ->where('prepared_by', '!=', $actor)->where('approved_by', '!=', $actor)
                        ->orderBy('id')->get()->map(fn ($resolution) => [
                            $resolution->id, null, RepfResource::instant(CarbonImmutable::parse($resolution->updated_at, 'UTC')),
                        ]);
                });
        }

        if ($authority->allows('supplier_followups.read')) {
            $add('supplier_followup_pending', 'warning', 'supplier_followup', ['PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD'],
                'supplier-followups/{id}', 'Supplier follow-up remains unresolved.',
                fn () => SupplierFollowup::where('chapter_id', $chapter)->where('status', '!=', 'resolved')->orderBy('id')->get()
                    ->map(fn ($followup) => [$followup->id, null, self::timestamp($followup)]));
        }
    }

    private function adjApprovalDuties(Adj $adj, ChapterAuthority $authority, array $policy, array $excluded, bool $variance): array
    {
        $approvals = $adj->approvals->map(function ($approval) {
            $data = $approval->getAttributes();
            $data['actor'] = ['user_id' => $approval->actor_user_id];
            if ($data['slot'] === 'claim_finance') {
                $data['slot'] = 'finance';
            }

            return $data;
        })->all();
        $route = $this->adjHistory->projectApprovalRoute($authority, [
            'id' => $adj->id,
            'adj_kind' => $adj->adj_kind,
            'material_version' => $adj->material_version,
            'affected_custodian_user_ids' => $excluded,
            'recount' => $adj->recount_json,
            'inspection' => $adj->inspection_json,
        ], $approvals, $policy);

        if (array_intersect($route['blockers'], ['inspection_required', 'recount_required']) !== []) {
            return [];
        }

        $duties = [];
        foreach ($route['slot_authority'] as $slot) {
            if (! in_array($slot['slot'], $route['eligible_slots_for_actor'], true)) {
                continue;
            }
            $slotDuties = $slot['allowed_duties'];
            if ($slot['slot'] === 'independent_co_approver') {
                $alternate = $authority->adjAlternateGrant($adj->id, ['CHAPTER_HEAD', 'FINANCE']);
                if ($alternate) {
                    $slotDuties[] = $alternate->duty_code;
                }
            }
            foreach ($slotDuties as $duty) {
                if ($authority->allowsDuty($duty) || ($variance && $authority->adjAlternateGrant($adj->id, [$duty]))) {
                    $duties[] = $duty;
                }
            }
        }

        return $duties;
    }

    private function lowStock(string $chapterId, CarbonImmutable $now): Collection
    {
        $variants = Records::variants($chapterId)->where('is_active', true)->where('state', 'active')->orderBy('id')->get();
        $thresholds = $this->inventory->thresholds($chapterId, $now, $variants);
        $breaches = $this->inventory->breaches($chapterId, $variants, $thresholds);

        return $variants->whereIn('id', array_keys($breaches))
            ->map(fn ($variant) => [
                $variant->id, $variant->code, RepfResource::instant($breaches[$variant->id]),
            ]);
    }

    private static function timestamp($record, ?\DateTimeInterface $at = null): string
    {
        return RepfResource::instant($at ?? $record->updated_at ?? $record->created_at ?? CarbonImmutable::createFromTimestampUTC(0));
    }
}
