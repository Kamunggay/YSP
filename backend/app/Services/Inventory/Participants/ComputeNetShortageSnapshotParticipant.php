<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

use App\Exceptions\ContractException;
use App\Models\CatalogueVariant;
use App\Models\InternalRfLine;
use App\Models\InventoryLot;
use App\Models\SalesOrderLine;
use App\Models\SoStockReservation;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Inventory\InventoryPolicyResolver;
use App\Services\Inventory\RfStockMatcher;
use App\Services\Inventory\StockEligibilityEvaluator;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class ComputeNetShortageSnapshotParticipant implements NetShortageSnapshotParticipant
{
    public function __construct(
        private readonly StockEligibilityEvaluator $eligibility,
        private readonly StockViewQueryService $stockViews,
        private readonly InventoryPolicyResolver $policies,
        private readonly OpenProcurementSupplyProvider $supply,
        private readonly RfStockMatcher $matcher,
    ) {}

    public function computeNetShortageSnapshot(array $input): array
    {
        $chapterId = $input['chapter_id'];
        $actor = User::find($input['actor_id']);
        try {
            $authority = $actor ? ChapterAuthority::forChapter($actor, $chapterId) : null;
        } catch (ContractException $exception) {
            return ['outcome' => 'rejected', 'code' => $exception->errorCode, 'message' => $exception->getMessage()];
        }
        if ($authority === null) {
            return ['outcome' => 'rejected', 'code' => 'chapter_not_found', 'message' => 'Chapter not found.'];
        }

        if ($input['variant_ids'] === [] || count($input['variant_ids']) > 100) {
            return ['outcome' => 'rejected', 'code' => 'resource_not_found', 'message' => 'Expected 1 to 100 active catalogue variants.'];
        }

        return $this->forVariants($authority, $input);
    }

    /** Evaluate one catalogue scope with shared stock and policy reads. */
    public function forVariants(ChapterAuthority $authority, array $input): array
    {
        $chapterId = $authority->chapter->id;
        $requestedIds = $input['variant_ids'];
        $at = CarbonImmutable::parse($input['observed_at'])->utc();
        $observedAt = $at->format('Y-m-d\TH:i:s.u\Z');
        $requested = CatalogueVariant::where('chapter_id', $chapterId)->where('is_active', true)
            ->whereIn('id', $requestedIds)->get()->keyBy('id');
        if ($requested->count() !== count($requestedIds)) {
            return ['outcome' => 'rejected', 'code' => 'resource_not_found', 'message' => 'Active catalogue variant not found.'];
        }

        $policies = $this->policies->lockChapterPolicies($authority, ['quantity_scale', 'rop', 'target_level', 'allocation_priority']);
        $scales = $thresholds = $blockers = [];
        foreach ($requested as $variant) {
            $scalePolicy = $this->policies->resolveQuantityScale($authority, $policies, $variant->id);
            if (! $scalePolicy['effective']) {
                $blockers[] = $scalePolicy['blocker'];

                continue;
            }
            $scales[$variant->id] = $scalePolicy['scale'];
            $threshold = $thresholds[$variant->item_id] ??= $this->policies->resolveItemThresholds(
                $authority, $policies, $variant->item_id,
            );
            if ($scalePolicy['unit_id'] !== $variant->unit_id
                || ($threshold['rop_unit_id'] !== null && $threshold['rop_unit_id'] !== $variant->unit_id)
                || ($threshold['target_level_unit_id'] !== null && $threshold['target_level_unit_id'] !== $variant->unit_id)) {
                return ['outcome' => 'rejected', 'code' => 'unit_mismatch', 'message' => 'Approved policy unit does not match catalogue variant.'];
            }
        }
        if ($input['require_rop_and_target_policies']) {
            foreach ($thresholds as $threshold) {
                array_push($blockers, ...$threshold['blockers']);
            }
        }
        if ($blockers !== []) {
            return ['outcome' => 'setup_blocked', 'blockers' => array_slice($blockers, 0, 50)];
        }

        try {
            $priority = $this->policies->requireAllocationPriority($authority, $policies, $at);
        } catch (ContractException $exception) {
            if ($exception->errorCode !== 'setup_blocked') {
                throw $exception;
            }
            $priority = ['unit_ranks' => [], 'active_overrides' => []];
        }

        // Include sibling variants to apply the item-level target once, even when only one sibling was requested.
        $variants = CatalogueVariant::where('chapter_id', $chapterId)->where('is_active', true)
            ->whereIn('item_id', $requested->pluck('item_id')->unique())
            ->with(['item', 'unit'])->orderBy('code')->orderBy('id')->get();
        $variantIds = $variants->pluck('id')->all();
        $lots = InventoryLot::where('chapter_id', $chapterId)->whereIn('variant_id', $variantIds)
            ->withExists('restrictions')->orderBy('created_at')->orderBy('id')->get();
        $ranges = $this->stockViews->loadLotRanges($lots, protectSales: true, observedAt: $at);
        $lines = InternalRfLine::whereIn('variant_id', $variantIds)
            ->whereHas('rf', fn ($query) => $query->where('chapter_id', $chapterId)->where('status', 'approved'))
            ->with(['rf', 'reservations' => fn ($query) => $query->active()->where('source_type', 'RF')->with('allocations')])
            ->get();
        $inbound = collect($this->supply->getInboundSourcesForVariants(
            $chapterId, $variantIds, $input['exclude_repf_id'], $observedAt, lock: false,
        ))->groupBy('variant_id');

        $soReservationsByVariant = Schema::hasTable('so_stock_reservations')
            ? SoStockReservation::where('chapter_id', $chapterId)
                ->whereIn('variant_id', $variantIds)
                ->whereIn('status', ['reserved_unpaid', 'reserved_paid_protected', 'backorder_replenished_protected'])
                ->get(['variant_id', 'unit_id', 'quantity_active', 'version'])
                ->groupBy('variant_id')
            : collect();

        $fundedSoLinesByVariant = Schema::hasTable('sales_order_lines') && Schema::hasColumn('sales_order_lines', 'demand_state')
            ? SalesOrderLine::whereIn('variant_id', $variantIds)
                ->whereIn('demand_state', ['backorder_funded', 'backorder_replenished_protected'])
                ->where('accepted_backorder_quantity', '>', 0)
                ->whereHas('salesOrder', fn ($q) => $q->where('chapter_id', $chapterId)->whereIn('status', ['approved', 'partially_fulfilled']))
                ->with('salesOrder')
                ->get()
                ->groupBy('variant_id')
            : collect();

        $lotsByVariant = $lots->groupBy('variant_id');
        $linesByVariant = $lines->groupBy('variant_id');
        $summaries = $variants->mapWithKeys(function (CatalogueVariant $variant) use (
            $scales, $lotsByVariant, $linesByVariant, $ranges, $inbound, $soReservationsByVariant, $fundedSoLinesByVariant, $priority, $at, $input
        ): array {
            $scale = $scales[$variant->id] ?? $variant->quantity_scale;
            $stock = $this->summarizeStock(
                $variant, $lotsByVariant->get($variant->id, collect()), $ranges,
                $linesByVariant->get($variant->id, collect()), $priority, $at, $scale, $input['include_rf_line_breakdown'],
            );
            $supply = $this->summarizeInbound($inbound->get($variant->id, collect()), $variant, $scale);
            $soSummary = $this->summarizeSalesOrders(
                $variant,
                $soReservationsByVariant->get($variant->id, collect()),
                $fundedSoLinesByVariant->get($variant->id, collect()),
                $supply['so_inbound_by_line'],
                $scale,
            );

            unset($supply['so_inbound_by_line']);

            return [$variant->id => $stock + $soSummary + $supply];
        });

        $targets = $this->allocateItemTopUps($variants, $summaries, $thresholds);
        $variants = $variants->keyBy('id');
        $items = [];
        foreach ($requestedIds as $variantId) {
            $variant = $variants[$variantId];
            $summary = $summaries[$variantId];
            $threshold = $thresholds[$variant->item_id];
            $scale = $scales[$variantId];
            $format = fn ($quantity) => BcMath::format($quantity, $scale);
            $target = $targets[$variantId];
            $rfShortage = $summary['unreserved_approved_rf_shortage'];
            $chapterInbound = $summary['open_chapter_inbound_coverage'];
            $fundedSoNeed = $summary['gross_funded_so_shortage_need'];
            $uncoveredRf = BcMath::max('0', BcMath::sub($rfShortage, $chapterInbound));
            $inboundAfterRf = BcMath::max('0', BcMath::sub($chapterInbound, $rfShortage));
            $uncoveredRop = BcMath::max('0', BcMath::sub($target['quantity'], $inboundAfterRf));
            $uncoveredFundedSo = $summary['uncovered_funded_so_shortage_quantity'];

            $items[] = [
                'chapter_id' => $chapterId,
                'item_id' => $variant->item_id,
                'item_code' => $variant->item->code,
                'variant_id' => $variantId,
                'variant_code' => $variant->code ?? $variant->sku,
                'display_name' => $variant->label ?: ($variant->name ?: $variant->item->name),
                'unit_id' => $variant->unit_id,
                'unit_code' => $variant->unit->code,
                'quantity_scale' => $scale,
                'approved_rop' => $threshold['approved_rop'] === null ? null : $format($threshold['approved_rop']),
                'rop_policy' => $threshold['rop_policy'],
                'approved_target_level' => $threshold['approved_target_level'] === null ? null : $format($threshold['approved_target_level']),
                'target_level_policy' => $threshold['target_level_policy'],
                'low_stock_breach' => $target['breach'],
                'gross_rf_shortage_need' => $format($rfShortage),
                'gross_rop_replenishment_need' => $format($target['quantity']),
                'gross_funded_so_shortage_need' => $format($fundedSoNeed),
                'gross_combined_need' => $format(BcMath::add(BcMath::add($rfShortage, $target['quantity']), $fundedSoNeed)),
                'uncovered_rf_shortage_quantity' => $format($uncoveredRf),
                'uncovered_rop_replenishment_quantity' => $format($uncoveredRop),
                'uncovered_funded_so_shortage_quantity' => $format($uncoveredFundedSo),
                'proposed_uncovered_quantity' => $format(BcMath::add(BcMath::add($uncoveredRf, $uncoveredRop), $uncoveredFundedSo)),
                'contributing_rf_lines' => $summary['contributing_rf_lines'],
                'contributing_funded_so_lines' => $summary['contributing_funded_so_lines'],
                'inbound_sources' => $summary['inbound_sources'],
                'setup_blockers' => $threshold['blockers'],
                'unfunded_so_shortage_excluded' => true,
                'so_funded_inbound_isolated_from_chapter_inbound' => true,
                'observed_at' => $observedAt,
            ] + array_map($format, array_diff_key($summary, [
                'contributing_rf_lines' => true,
                'contributing_funded_so_lines' => true,
                'inbound_sources' => true,
                'chapter_inbound_coverage_states' => true,
                'uncovered_so_by_line' => true,
            ]));
        }

        $soVersionBump = (int) $soReservationsByVariant->flatten()->sum('version')
            + (int) $fundedSoLinesByVariant->flatten()->sum(fn (SalesOrderLine $l) => (int) ($l->salesOrder?->version ?? 0));

        return [
            'outcome' => 'ready',
            'snapshot_version' => min(2147483647, max(1, (int) $authority->chapter->version
                + (int) $policies->sum('policy_version') + (int) $lots->sum('stock_version')
                + (int) $lines->sum(fn (InternalRfLine $line) => $line->rf->version)
                + $soVersionBump)),
            'observed_at' => $observedAt,
            'items' => $items,
            'uncovered_so_by_line' => $summaries->only($requestedIds)->pluck('uncovered_so_by_line')->collapse()->all(),
            'chapter_inbound_coverage_states' => $summaries->only($requestedIds)
                ->map(fn (array $summary) => $summary['chapter_inbound_coverage_states'])->all(),
        ];
    }

    private function summarizeStock(
        CatalogueVariant $variant, Collection $lots, array $ranges, Collection $lines, array $priority,
        CarbonImmutable $at, int $scale, bool $includeLines,
    ): array {
        $onHand = $eligible = $reserved = $available = $unreserved = $shortage = '0';
        $pools = $breakdown = $demands = $legacy = [];
        foreach ($lots->where('unit_id', $variant->unit_id) as $lot) {
            $projection = $this->stockViews->getLotAvailability(
                $lot, $at, null, ranges: $ranges[$lot->id], potentialUses: ['internal_use', 'booth_custody'],
            );
            $onHand = BcMath::add($onHand, $projection['usable_stockroom_on_hand']);
            $eligible = BcMath::add($eligible, $projection['eligible_unheld_quantity']);
            $available = BcMath::add($available, $projection['eligible_free_quantity']);
            $segments = array_column($this->eligibility->segments($lot), 'restrictions', 'basis_segment_id');
            foreach ($projection['free_intervals'] as $range) {
                $pools[] = [
                    'lot' => $lot,
                    'restriction' => $segments[$range['basis_segment_id']],
                    'quantity' => $range['quantity'],
                ];
            }
        }

        foreach ($lines as $line) {
            $rf = $line->rf;
            $lineReserved = '0';
            foreach ($line->reservations as $reservation) {
                $quantity = $reservation->active_quantity ?? $reservation->quantity;
                $lineReserved = BcMath::add($lineReserved, $quantity);
                if ($reservation->allocations->isEmpty() && BcMath::isPositive($quantity)) {
                    $legacy[] = [
                        'quantity' => $quantity,
                        'ranges' => $this->eligibleRanges($pools, $line, $at, $reservation->lot_id),
                    ];
                }
            }
            $reserved = BcMath::add($reserved, $lineReserved);
            $outstanding = BcMath::sub($line->approved_quantity, BcMath::add(
                $lineReserved, BcMath::add($line->issued_quantity, $line->canceled_quantity),
            ));
            if (! BcMath::isPositive($outstanding)) {
                continue;
            }

            $unreserved = BcMath::add($unreserved, $outstanding);
            $override = $priority['active_overrides'][$line->id] ?? null;
            $hasOverride = $override !== null && in_array($override['rf_id'], ['', $rf->id], true);
            $demands[] = [
                'line' => $line,
                'quantity' => $outstanding,
                'reserved' => $lineReserved,
                'ranges' => $this->eligibleRanges($pools, $line, $at),
                'priority' => [
                    BcMath::isPositive($lineReserved) ? 1 : ($hasOverride ? 2 : 3),
                    $priority['unit_ranks'][$rf->requesting_unit_id] ?? PHP_INT_MAX,
                    $rf->needed_at?->getTimestamp() ?? PHP_INT_MAX, $rf->needed_at?->micro ?? 0,
                    $rf->approved_at?->getTimestamp() ?? PHP_INT_MAX, $rf->approved_at?->micro ?? 0,
                    $line->id,
                ],
            ];
        }

        usort($demands, fn (array $a, array $b) => $a['priority'] <=> $b['priority']);
        $uncovered = $this->matcher->uncovered(array_column($pools, 'quantity'), [...$legacy, ...$demands]);
        foreach ($legacy as $index => $commitment) {
            $available = BcMath::sub($available, BcMath::sub($commitment['quantity'], $uncovered[$index]));
        }
        foreach ($demands as $index => $entry) {
            $shortage = BcMath::add($shortage, $uncovered[count($legacy) + $index]);
            if ($includeLines && $index < 200) {
                $line = $entry['line'];
                $rf = $line->rf;
                $breakdown[] = [
                    'rf_id' => $rf->id,
                    'rf_reference' => $rf->rf_number,
                    'rf_line_id' => $line->id,
                    'rf_material_version' => (int) $rf->material_version,
                    'requesting_unit_id' => $rf->requesting_unit_id,
                    'needed_at' => ($rf->needed_at ?? $rf->approved_at ?? $rf->created_at)->utc()->format('Y-m-d\TH:i:s.u\Z'),
                    'approved_quantity' => BcMath::format($line->approved_quantity, $scale),
                    'issued_quantity' => BcMath::format($line->issued_quantity, $scale),
                    'canceled_quantity' => BcMath::format($line->canceled_quantity, $scale),
                    'active_reserved_quantity' => BcMath::format($entry['reserved'], $scale),
                    'unreserved_outstanding_quantity' => BcMath::format($entry['quantity'], $scale),
                ];
            }
        }

        return [
            'usable_stockroom_on_hand' => $onHand,
            'eligible_usable_stockroom_on_hand' => $eligible,
            'active_rf_reservations' => $reserved,
            'eligible_available_to_allocate' => $available,
            'total_unreserved_approved_rf_demand' => $unreserved,
            'unreserved_approved_rf_shortage' => $shortage,
            'contributing_rf_lines' => $breakdown,
        ];
    }

    private function eligibleRanges(array $pools, InternalRfLine $line, CarbonImmutable $at, ?string $lotId = null): array
    {
        $eligible = [];
        foreach ($pools as $index => $pool) {
            $lot = $pool['lot'];
            if ($lot->unit_id === $line->unit_id && ($lotId === null || $lot->id === $lotId)
                && in_array($this->eligibility->restrictionState(
                    $lot, $pool['restriction'], (bool) $lot->restrictions_exists, $line->rf->purpose, $at, $line->rf,
                ), ['unrestricted', 'bounded'], true)) {
                $eligible[] = $index;
            }
        }

        return $eligible;
    }

    /**
     * @param  Collection<int, SoStockReservation>  $soReservations
     * @param  Collection<int, SalesOrderLine>  $fundedLines
     * @param  array<string, string>  $inboundByLine
     * @return array<string, mixed>
     */
    private function summarizeSalesOrders(
        CatalogueVariant $variant, Collection $soReservations, Collection $fundedLines, array $inboundByLine, int $scale,
    ): array {
        $activeSo = '0';
        foreach ($soReservations->where('unit_id', $variant->unit_id) as $res) {
            $activeSo = BcMath::add($activeSo, (string) $res->quantity_active);
        }

        $grossFundedNeed = $uncoveredFundedNeed = '0';
        $contributing = $uncoveredByLine = [];
        foreach ($fundedLines->where('unit_id', $variant->unit_id)->sortBy([
            [fn (SalesOrderLine $l) => $l->salesOrder?->so_reference ?? '', 'asc'],
            ['id', 'asc'],
        ]) as $line) {
            $qty = (string) $line->accepted_backorder_quantity;
            $cost = $line->approved_procurement_cost_php !== null ? (string) $line->approved_procurement_cost_php : '0';
            $funding = (string) $line->verified_designated_funding_php;
            $designations = is_array($line->funding_designation_ids) ? array_values($line->funding_designation_ids) : [];
            if (! BcMath::isPositive($qty) || ! BcMath::isPositive($cost)
                || BcMath::comp($funding, $cost) < 0 || $designations === []
                || ! $line->salesOrder?->so_reference) {
                continue;
            }
            $grossFundedNeed = BcMath::add($grossFundedNeed, $qty);
            $uncoveredByLine[$line->id] = BcMath::format(
                BcMath::max('0', BcMath::sub($qty, $inboundByLine[$line->id] ?? '0')), $scale,
            );
            $uncoveredFundedNeed = BcMath::add($uncoveredFundedNeed, $uncoveredByLine[$line->id]);
            if (count($contributing) < 200) {
                $contributing[] = [
                    'so_id' => $line->salesOrder->id,
                    'so_reference' => $line->salesOrder->so_reference,
                    'so_line_id' => $line->id,
                    'variant_id' => $variant->id,
                    'quantity_scale' => $scale,
                    'funded_backorder_quantity' => BcMath::format($qty, $scale),
                    'verified_designated_funding_php' => BcMath::format($funding, 2),
                    'approved_procurement_cost_php' => BcMath::format($cost, 2),
                    'funding_designation_ids' => $designations,
                ];
            }
        }

        return [
            'active_so_reservations' => $activeSo,
            'gross_funded_so_shortage_need' => $grossFundedNeed,
            'uncovered_funded_so_shortage_quantity' => $uncoveredFundedNeed,
            'contributing_funded_so_lines' => $contributing,
            'uncovered_so_by_line' => $uncoveredByLine,
        ];
    }

    private function summarizeInbound(Collection $sources, CatalogueVariant $variant, int $scale): array
    {
        $repf = $po = $excluded = $chapterInbound = $soFundedInbound = '0';
        $details = $soInboundByLine = $chapterCoverageStates = [];
        foreach ($sources->where('unit_id', $variant->unit_id)->sortBy([
            ['source_kind', 'asc'], ['source_reference', 'asc'], ['source_id', 'asc'], ['coverage_state', 'asc'], ['exclusion_reason', 'asc'],
        ]) as $source) {
            $quantity = $source['open_quantity'];
            $bucket = $source['funding_bucket'] ?? 'chapter_funded';
            if ($bucket === 'chapter_funded' && $source['source_reference'] !== null) {
                $chapterCoverageStates[$source['source_id']][$source['coverage_state']] = true;
            }
            if ($source['coverage_state'] !== 'counted') {
                $excluded = BcMath::add($excluded, $quantity);
            } else {
                if ($source['source_kind'] === 'repf') {
                    $repf = BcMath::add($repf, $quantity);
                } else {
                    $po = BcMath::add($po, $quantity);
                }
                if ($bucket === 'so_funded') {
                    $soFundedInbound = BcMath::add($soFundedInbound, $quantity);
                    foreach ($source['so_quantities_by_line'] ?? [] as $soLineId => $lineQuantity) {
                        $soInboundByLine[$soLineId] = BcMath::add($soInboundByLine[$soLineId] ?? '0', $lineQuantity);
                    }
                } else {
                    $chapterInbound = BcMath::add($chapterInbound, $quantity);
                }
            }

            if (count($details) < 200 && $source['source_reference'] !== null) {
                $source['open_quantity'] = BcMath::format($quantity, $scale);
                $details[] = array_diff_key($source, [
                    'variant_id' => true, 'unit_id' => true, 'funding_bucket' => true, 'so_quantities_by_line' => true,
                ]);
            }
        }

        return [
            'open_repf_quantity' => $repf,
            'open_po_inbound_quantity' => $po,
            'open_chapter_inbound_coverage' => $chapterInbound,
            'open_so_funded_inbound_coverage' => $soFundedInbound,
            'total_open_inbound_coverage' => BcMath::add($chapterInbound, $soFundedInbound),
            'excluded_inbound_quantity' => $excluded,
            'inbound_sources' => $details,
            'so_inbound_by_line' => $soInboundByLine,
            'chapter_inbound_coverage_states' => $chapterCoverageStates,
        ];
    }

    private function allocateItemTopUps(Collection $variants, Collection $summaries, array $thresholds): array
    {
        $targets = [];
        foreach ($variants->groupBy(fn (CatalogueVariant $variant) => $variant->item_id.'|'.$variant->unit_id) as $siblings) {
            $primary = $siblings->first();
            $threshold = $thresholds[$primary->item_id];
            $onHand = $postRf = '0';
            foreach ($siblings as $variant) {
                $summary = $summaries[$variant->id];
                $onHand = BcMath::add($onHand, $summary['usable_stockroom_on_hand']);
                $matchedRf = BcMath::sub($summary['total_unreserved_approved_rf_demand'], $summary['unreserved_approved_rf_shortage']);
                $postRf = BcMath::add($postRf, BcMath::sub($summary['eligible_available_to_allocate'], $matchedRf));
            }

            $breach = $threshold['rop_unit_id'] === $primary->unit_id
                && BcMath::comp($onHand, $threshold['approved_rop']) <= 0;
            $remaining = $breach && $threshold['target_level_unit_id'] === $primary->unit_id
                ? BcMath::max('0', BcMath::sub($threshold['approved_target_level'], BcMath::max('0', $postRf)))
                : '0';

            foreach ($siblings as $variant) {
                $summary = $summaries[$variant->id];
                $leftoverInbound = BcMath::max('0', BcMath::sub(
                    $summary['open_chapter_inbound_coverage'], $summary['unreserved_approved_rf_shortage'],
                ));
                $topUp = BcMath::min($remaining, $leftoverInbound);
                $targets[$variant->id] = ['breach' => $breach, 'quantity' => $topUp];
                $remaining = BcMath::sub($remaining, $topUp);
            }
            $targets[$primary->id]['quantity'] = BcMath::add($targets[$primary->id]['quantity'], $remaining);
        }

        return $targets;
    }
}
