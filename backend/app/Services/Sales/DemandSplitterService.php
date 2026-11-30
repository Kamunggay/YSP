<?php

namespace App\Services\Sales;

use App\Models\InventoryLot;
use App\Models\SalesOrder;
use App\Models\StockReservation;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Sales\Participants\ReserveSoStockParticipantInterface;
use App\Services\Shared\BcMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class DemandSplitterService
{
    public function __construct(
        protected ?StockViewQueryService $stockViewQueryService = null,
        protected ?ReserveSoStockParticipantInterface $reserveParticipant = null,
    ) {
        $this->stockViewQueryService = $stockViewQueryService ?? app(StockViewQueryService::class);
        $this->reserveParticipant = $reserveParticipant ?? app(ReserveSoStockParticipantInterface::class);
    }

    /**
     * Check available stock and split order demand into reserved and backordered quantities.
     * Uses exact Stage 3 lot-interval reservations whenever InventoryLot rows exist for the chapter/variants.
     *
     * @param  array<string, float|int|string>  $availableStockByVariant
     * @return array<string, mixed>
     */
    public function checkAndSplitDemand(SalesOrder $so, array $availableStockByVariant = []): array
    {
        return DB::transaction(function () use ($so, $availableStockByVariant) {
            $lines = $so->lines()->get();
            $variantIds = $lines->pluck('variant_id')->filter()->unique()->sort()->values()->all();

            $hasLots = Schema::hasTable('inventory_lots')
                && $variantIds !== []
                && InventoryLot::where('chapter_id', $so->chapter_id)->whereIn('variant_id', $variantIds)->exists();

            if ($hasLots && Schema::hasTable('so_stock_reservations')) {
                $participantLines = [];
                foreach ($lines as $line) {
                    $variantId = (string) $line->variant_id;
                    $ordered = BcMath::str($line->ordered_quantity);
                    $cap = $availableStockByVariant === [] ? $ordered : BcMath::min($ordered, BcMath::str($availableStockByVariant[$variantId] ?? '0'));
                    $participantLines[] = [
                        'so_line_id' => $line->id,
                        'variant_id' => $variantId,
                        'unit_id' => (string) $line->unit_id,
                        'quantity_scale' => (int) ($line->quantity_scale ?? 0),
                        'requested_quantity' => BcMath::format($cap, (int) ($line->quantity_scale ?? 0)),
                        'protection_mode' => 'unpaid_rsv01',
                        'preferred_lot_ids' => [],
                    ];
                }

                $result = $this->reserveParticipant->reserveSoStock([
                    'chapter_id' => $so->chapter_id,
                    'actor_id' => (string) ($so->created_by ?? Str::uuid()),
                    'so_id' => $so->id,
                    'committed_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
                    'lines' => $participantLines,
                    'candidate_lots' => [],
                    'allow_legacy_submitted' => true,
                ]);

                if (($result['outcome'] ?? null) === 'ready') {
                    $resByLine = collect($result['reservations'])->keyBy('so_line_id');
                    $allocations = [];
                    $totalOrdered = BcMath::str('0');
                    $totalReserved = BcMath::str('0');
                    $totalBackordered = BcMath::str('0');

                    foreach ($lines->fresh() as $line) {
                        $ordered = BcMath::str($line->ordered_quantity);
                        $reserved = BcMath::str($line->reserved_quantity);
                        $backordered = BcMath::max('0', BcMath::sub($ordered, $reserved));
                        $line->update([
                            'shortage_quantity' => $backordered,
                            'backordered_quantity' => (float) $backordered,
                        ]);
                        $totalOrdered = BcMath::add($totalOrdered, $ordered);
                        $totalReserved = BcMath::add($totalReserved, $reserved);
                        $totalBackordered = BcMath::add($totalBackordered, $backordered);
                        $resDto = $resByLine->get($line->id);
                        $allocations[] = [
                            'line_id' => $line->id,
                            'variant_id' => (string) $line->variant_id,
                            'ordered_quantity' => (float) $ordered,
                            'reserved_quantity' => (float) $reserved,
                            'backordered_quantity' => (float) $backordered,
                            'reservation_id' => $resDto['reservation_id'] ?? null,
                            'expires_at' => $resDto['rsv_01_expires_at'] ?? null,
                        ];
                    }

                    return [
                        'so_id' => $so->id,
                        'chapter_id' => $so->chapter_id,
                        'total_ordered' => (float) $totalOrdered,
                        'total_reserved' => (float) $totalReserved,
                        'total_backordered' => (float) $totalBackordered,
                        'allocations' => $allocations,
                    ];
                }
            }

            $stockMap = $this->resolveAvailableStock($so, $lines, $availableStockByVariant);

            $allocations = [];
            $totalOrdered = BcMath::str('0');
            $totalReserved = BcMath::str('0');
            $totalBackordered = BcMath::str('0');

            foreach ($lines as $line) {
                $variantId = (string) $line->variant_id;
                $ordered = BcMath::str($line->ordered_quantity);
                $available = isset($stockMap[$variantId]) ? BcMath::str($stockMap[$variantId]) : BcMath::str('0');

                if (BcMath::comp($available, $ordered) >= 0) {
                    $reserved = $ordered;
                    $backordered = BcMath::str('0');
                    $stockMap[$variantId] = BcMath::sub($available, $ordered);
                } else {
                    $reserved = BcMath::comp($available, '0') > 0 ? $available : BcMath::str('0');
                    $backordered = BcMath::sub($ordered, $reserved);
                    $stockMap[$variantId] = BcMath::str('0');
                }

                $prevActive = StockReservation::where('chapter_id', $so->chapter_id)
                    ->where('source_type', 'SO')
                    ->where('source_id', $so->id)
                    ->where('source_line_id', $line->id)
                    ->where('status', 'ACTIVE')
                    ->lockForUpdate()
                    ->get();

                foreach ($prevActive as $prev) {
                    $prev->status = 'RELEASED';
                    $prev->state = 'released';
                    $prev->released_quantity = BcMath::add($prev->released_quantity ?? '0', $prev->active_quantity ?? $prev->quantity);
                    $prev->active_quantity = BcMath::str('0');
                    $prev->quantity = BcMath::str('0');
                    $prev->save();
                }

                $line->update([
                    'reserved_quantity' => (float) $reserved,
                    'backordered_quantity' => (float) $backordered,
                ]);

                $reservation = null;
                if (BcMath::isPositive($reserved)) {
                    $reservation = StockReservation::create([
                        'chapter_id' => $so->chapter_id,
                        'source_type' => 'SO',
                        'source_id' => $so->id,
                        'source_line_id' => $line->id,
                        'lot_id' => null,
                        'quantity' => $reserved,
                        'committed_quantity' => $reserved,
                        'active_quantity' => $reserved,
                        'fulfilled_quantity' => BcMath::str('0'),
                        'released_quantity' => BcMath::str('0'),
                        'blocked_quantity' => BcMath::str('0'),
                        'status' => 'ACTIVE',
                        'state' => 'active',
                        'expires_at' => now()->addHours(48),
                    ]);
                }

                $totalOrdered = BcMath::add($totalOrdered, $ordered);
                $totalReserved = BcMath::add($totalReserved, $reserved);
                $totalBackordered = BcMath::add($totalBackordered, $backordered);

                $allocations[] = [
                    'line_id' => $line->id,
                    'variant_id' => $variantId,
                    'ordered_quantity' => (float) $ordered,
                    'reserved_quantity' => (float) $reserved,
                    'backordered_quantity' => (float) $backordered,
                    'reservation_id' => $reservation?->id,
                    'expires_at' => $reservation?->expires_at?->toIso8601String(),
                ];
            }

            return [
                'so_id' => $so->id,
                'chapter_id' => $so->chapter_id,
                'total_ordered' => (float) $totalOrdered,
                'total_reserved' => (float) $totalReserved,
                'total_backordered' => (float) $totalBackordered,
                'allocations' => $allocations,
            ];
        });
    }

    /**
     * Resolve sale-eligible stock under lot locks. A supplied quantity can limit live stock.
     *
     * @param  array<string, float|int|string>  $providedStock
     * @return array<string, string>
     */
    protected function resolveAvailableStock(SalesOrder $so, $lines, array $providedStock = []): array
    {
        if (! Schema::hasTable('inventory_lots')) {
            return array_map(fn ($quantity) => BcMath::str($quantity), $providedStock);
        }

        $variantIds = $lines->pluck('variant_id')->filter()->unique()->sort()->values()->all();
        if (empty($variantIds)) {
            return [];
        }

        $stockedVariants = InventoryLot::where('chapter_id', $so->chapter_id)
            ->whereIn('variant_id', $variantIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['variant_id'])->pluck('variant_id')->flip();

        $stockMap = [];
        foreach ($variantIds as $variantId) {
            $provided = $providedStock === [] ? null : BcMath::str($providedStock[$variantId] ?? '0');
            if ($provided !== null && ! $stockedVariants->has($variantId)) {
                $stockMap[$variantId] = $provided;

                continue;
            }

            $metrics = $this->stockViewQueryService->getRawMetrics($so->chapter_id, (string) $variantId, use: 'sale');
            $live = $metrics['available_to_allocate_str'];
            $stockMap[$variantId] = $provided === null ? $live : BcMath::min($live, $provided);
        }

        return $stockMap;
    }
}
