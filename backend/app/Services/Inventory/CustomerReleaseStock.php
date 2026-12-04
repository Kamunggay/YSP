<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\InventoryLot;
use App\Models\LotRestrictionAssignment;
use App\Services\Shared\BcMath;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final class CustomerReleaseStock
{
    public function __construct(
        private readonly StockEligibilityEvaluator $eligibility,
        private readonly StockViewQueryService $stockView,
    ) {}

    /** @param Collection<string, InventoryLot> $lots Lots locked by the caller in ID order. */
    public function rejection(Collection $lots, array $lines, CarbonInterface $at): ?string
    {
        $requested = [];
        foreach ($lines as $line) {
            foreach ($line['intervals'] as $interval) {
                $lot = $lots->get($interval['lot_id']);
                if (! $lot || $lot->variant_id !== $line['variant_id'] || $lot->unit_id !== $line['unit_id']
                    || $lot->location_id !== $line['location_id']) {
                    return 'stock_ineligible';
                }
                $requested[$lot->id][] = $interval;
            }
        }

        $restricted = LotRestrictionAssignment::whereIn('lot_id', array_keys($requested))->pluck('lot_id')->flip();
        foreach ($requested as $lotId => $intervals) {
            $lot = $lots->get($lotId);
            if (strtoupper($lot->condition) !== 'USABLE' || strtoupper($lot->custody) !== 'STOCKROOM') {
                return 'stock_ineligible';
            }

            $segments = collect($this->eligibility->segments($lot))->keyBy('basis_segment_id');
            $holds = $this->stockView->getActiveHoldRangesForLot($lot->chapter_id, $lotId);
            $occupied = $this->stockView->getConsumedIntervalsForLot($lot)['consumed_intervals'];
            $total = '0';
            foreach ($intervals as $interval) {
                $offset = $interval['offset_quantity'];
                $quantity = $interval['quantity'];
                $segment = $segments->get($interval['basis_segment_id']);
                if (! $segment || ! BcMath::intervalContains($segment['offset'], $segment['quantity'], $offset, $quantity)) {
                    return 'reservation_conflict';
                }
                $state = $this->eligibility->restrictionState($lot, $segment['restrictions'], $restricted->has($lotId), 'sale', $at);
                if (! in_array($state, ['unrestricted', 'bounded'], true)) {
                    return 'stock_ineligible';
                }
                foreach ($holds as $hold) {
                    if (BcMath::intervalsOverlap($offset, $quantity, $hold['offset'], $hold['quantity'])) {
                        return 'stock_held';
                    }
                }
                foreach ($occupied as $range) {
                    if (BcMath::intervalsOverlap($offset, $quantity, $range['offset'], $range['quantity'])) {
                        return 'reservation_conflict';
                    }
                }
                $occupied[] = ['offset' => $offset, 'quantity' => $quantity];
                $total = BcMath::add($total, $quantity);
            }
            if (BcMath::comp($lot->quantity_on_hand, $total) < 0) {
                return 'reservation_conflict';
            }
        }

        return null;
    }
}
