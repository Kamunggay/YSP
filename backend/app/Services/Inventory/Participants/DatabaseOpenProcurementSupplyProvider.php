<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reads live open procurement supply from Stage 2 RepFs and Purchase Orders
 * when Stage 2 tables are present in the schema.
 */
final class DatabaseOpenProcurementSupplyProvider implements OpenProcurementSupplyProvider
{
    private const OPEN_REPF_STATUSES = [
        'pending_budget_review',
        'held',
        'approved',
        'partially_ordered',
    ];

    private const OPEN_PO_STATUSES = [
        'issued',
        'partially_received',
    ];

    public function getInboundSourcesForVariants(
        string $chapterId,
        array $variantIds,
        ?string $excludeRepfId = null,
        ?string $observedAt = null,
        bool $lock = true,
    ): array {
        if ($variantIds === []) {
            return [];
        }

        $observedMoment = $observedAt
            ? CarbonImmutable::parse($observedAt)->utc()
            : CarbonImmutable::now('UTC');
        $observedDate = $observedMoment->toDateString();

        $sources = [];

        $hasSoCol = Schema::hasColumn('repf_lines', 'so_line_id');
        if (Schema::hasTable('repfs') && Schema::hasTable('repf_lines')) {
            $repfRows = DB::table('repf_lines')
                ->join('repfs', 'repfs.id', '=', 'repf_lines.repf_id')
                ->where('repfs.chapter_id', $chapterId)
                ->whereIn('repfs.status', self::OPEN_REPF_STATUSES)
                ->whereIn('repf_lines.variant_id', $variantIds)
                ->when($excludeRepfId !== null, fn ($q) => $q->where('repfs.id', '!=', $excludeRepfId))
                ->whereRaw('repf_lines.remaining_to_order_quantity > 0')
                ->select([
                    'repfs.id as source_id',
                    'repfs.repf_reference as source_reference',
                    'repfs.status as status',
                    'repf_lines.trigger_kind as trigger_kind',
                    ...($hasSoCol ? ['repf_lines.so_line_id as so_line_id'] : []),
                    'repf_lines.variant_id as variant_id',
                    'repf_lines.unit_id as unit_id',
                    'repf_lines.remaining_to_order_quantity as open_quantity',
                    'repf_lines.linked_demand_canceled as line_demand_canceled',
                    'repf_lines.needed_by as needed_by',
                ])
                ->when($lock, fn ($query) => $query->sharedLock())
                ->get();

            foreach ($repfRows as $row) {
                $qty = BcMath::str((string) $row->open_quantity);
                if (! BcMath::isPositive($qty)) {
                    continue;
                }

                $soLineId = $row->so_line_id ?? null;
                $bucket = $row->trigger_kind === 'so_shortage' || $soLineId !== null
                    ? 'so_funded'
                    : 'chapter_funded';

                $coverageState = 'counted';
                $reason = null;

                if ($row->line_demand_canceled) {
                    $coverageState = 'ineligible';
                    $reason = $bucket === 'so_funded'
                        ? 'Linked funded Sales Order demand was canceled.'
                        : 'Linked internal RF demand was canceled.';
                } elseif ($bucket === 'so_funded' && ($row->trigger_kind !== 'so_shortage' || $soLineId === null)) {
                    $coverageState = 'ineligible';
                    $reason = 'Funded supply has no consistent Sales Order line attribution.';
                } elseif ($row->status === 'held') {
                    $coverageState = 'disputed';
                    $reason = 'Requisition is held pending budget review clarification.';
                } elseif ($row->needed_by !== null && (string) $row->needed_by < $observedDate) {
                    $coverageState = 'late';
                    $reason = 'Expected replenishment date has already passed.';
                }

                $key = "repf|{$bucket}|{$row->variant_id}|{$row->unit_id}|{$row->source_id}|{$coverageState}|".($reason ?? '');
                if (! isset($sources[$key])) {
                    $sources[$key] = [
                        'variant_id' => (string) $row->variant_id,
                        'unit_id' => (string) $row->unit_id,
                        'source_kind' => 'repf',
                        'source_id' => (string) $row->source_id,
                        'source_reference' => $row->source_reference !== null ? (string) $row->source_reference : null,
                        'status' => (string) $row->status,
                        'open_quantity' => $qty,
                        'coverage_state' => $coverageState,
                        'exclusion_reason' => $reason,
                        'funding_bucket' => $bucket,
                    ];
                } else {
                    $sources[$key]['open_quantity'] = BcMath::add($sources[$key]['open_quantity'], $qty);
                }
                if ($coverageState === 'counted' && $soLineId !== null) {
                    $sources[$key]['so_quantities_by_line'][$soLineId] = BcMath::add(
                        $sources[$key]['so_quantities_by_line'][$soLineId] ?? '0', $qty,
                    );
                }
            }
        }

        if (Schema::hasTable('purchase_orders') && Schema::hasTable('purchase_order_lines')) {
            $hasPoSoCol = Schema::hasColumn('purchase_order_lines', 'so_line_id');
            $poRows = DB::table('purchase_order_lines')
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.po_id')
                ->leftJoin('repf_lines', 'repf_lines.id', '=', 'purchase_order_lines.repf_line_id')
                ->where('purchase_orders.chapter_id', $chapterId)
                ->whereIn('purchase_orders.status', self::OPEN_PO_STATUSES)
                ->whereIn('purchase_order_lines.variant_id', $variantIds)
                ->whereRaw('purchase_order_lines.outstanding_quantity > 0')
                ->select([
                    'purchase_orders.id as source_id',
                    'purchase_orders.po_reference as source_reference',
                    'purchase_orders.status as status',
                    'purchase_orders.expected_delivery_date as expected_delivery_date',
                    'purchase_orders.revised_expected_delivery_date as revised_expected_delivery_date',
                    'purchase_order_lines.id as po_line_id',
                    ...($hasPoSoCol ? ['purchase_order_lines.so_line_id as po_so_line_id'] : []),
                    'repf_lines.trigger_kind as repf_trigger_kind',
                    'repf_lines.linked_demand_canceled as repf_line_demand_canceled',
                    ...($hasSoCol ? ['repf_lines.so_line_id as so_line_id'] : []),
                    'purchase_order_lines.variant_id as variant_id',
                    'purchase_order_lines.unit_id as unit_id',
                    'purchase_order_lines.outstanding_quantity as open_quantity',
                    'purchase_order_lines.linked_demand_canceled as line_demand_canceled',
                ])
                ->when($lock, fn ($query) => $query->sharedLock())
                ->get();

            $disputedPoLineIds = [];
            if ($poRows->isNotEmpty() && Schema::hasTable('receiving_discrepancies')) {
                $disputedPoLineIds = DB::table('receiving_discrepancies')
                    ->where('chapter_id', $chapterId)
                    ->where('source_kind', 'po')
                    ->where('status', 'open')
                    ->whereIn('source_line_id', $poRows->pluck('po_line_id')->all())
                    ->pluck('source_line_id')
                    ->flip()
                    ->all();
            }

            foreach ($poRows as $row) {
                $qty = BcMath::str((string) $row->open_quantity);
                if (! BcMath::isPositive($qty)) {
                    continue;
                }

                $soLineId = $row->so_line_id ?? null;
                $poSoLineId = $row->po_so_line_id ?? null;
                $bucket = $row->repf_trigger_kind === 'so_shortage' || $soLineId !== null || $poSoLineId !== null
                    ? 'so_funded'
                    : 'chapter_funded';

                $effectiveEta = $row->revised_expected_delivery_date ?? $row->expected_delivery_date;
                $coverageState = 'counted';
                $reason = null;

                if ($row->line_demand_canceled || $row->repf_line_demand_canceled) {
                    $coverageState = 'ineligible';
                    $reason = $bucket === 'so_funded'
                        ? 'Linked funded Sales Order demand was canceled.'
                        : 'Linked internal RF demand was canceled.';
                } elseif ($bucket === 'so_funded' && ($row->repf_trigger_kind !== 'so_shortage'
                    || $soLineId === null || ($poSoLineId ?? $soLineId) !== $soLineId)) {
                    $coverageState = 'ineligible';
                    $reason = 'Funded supply has no consistent Sales Order line attribution.';
                } elseif (isset($disputedPoLineIds[(string) $row->po_line_id])) {
                    $coverageState = 'disputed';
                    $reason = 'Open receiving discrepancy on this purchase order line.';
                } elseif ($effectiveEta !== null && (string) $effectiveEta < $observedDate) {
                    $coverageState = 'late';
                    $reason = 'Expected supplier delivery date has passed.';
                }

                $key = "po|{$bucket}|{$row->variant_id}|{$row->unit_id}|{$row->source_id}|{$coverageState}|".($reason ?? '');
                if (! isset($sources[$key])) {
                    $sources[$key] = [
                        'variant_id' => (string) $row->variant_id,
                        'unit_id' => (string) $row->unit_id,
                        'source_kind' => 'po',
                        'source_id' => (string) $row->source_id,
                        'source_reference' => $row->source_reference !== null ? (string) $row->source_reference : null,
                        'status' => (string) $row->status,
                        'open_quantity' => $qty,
                        'coverage_state' => $coverageState,
                        'exclusion_reason' => $reason,
                        'funding_bucket' => $bucket,
                    ];
                } else {
                    $sources[$key]['open_quantity'] = BcMath::add($sources[$key]['open_quantity'], $qty);
                }
                if ($coverageState === 'counted' && $soLineId !== null) {
                    $sources[$key]['so_quantities_by_line'][$soLineId] = BcMath::add(
                        $sources[$key]['so_quantities_by_line'][$soLineId] ?? '0', $qty,
                    );
                }
            }
        }

        return array_values($sources);
    }
}
