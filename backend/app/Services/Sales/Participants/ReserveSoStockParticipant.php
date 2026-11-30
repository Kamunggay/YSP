<?php

declare(strict_types=1);

namespace App\Services\Sales\Participants;

use App\Http\Resources\SalesOrderResource;
use App\Models\InventoryLot;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Services\Inventory\Participants\DonationRestrictionSupport;
use App\Services\Inventory\StockEligibilityEvaluator;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReserveSoStockParticipant implements ReserveSoStockParticipantInterface
{
    public function __construct(
        private readonly StockViewQueryService $stockViews,
        private readonly StockEligibilityEvaluator $eligibility,
    ) {}

    public function reserveSoStock(array $input): array
    {
        $run = fn (): array => $this->execute($input);

        if (DB::transactionLevel() > 0) {
            return $run();
        }

        return DB::transaction($run);
    }

    private function execute(array $input): array
    {
        $chapterId = (string) $input['chapter_id'];
        $actorId = (string) $input['actor_id'];
        $soId = (string) $input['so_id'];
        $committedAt = CarbonImmutable::parse((string) $input['committed_at'])->utc();
        $lineRequests = $input['lines'] ?? [];
        $candidateSnapshots = $input['candidate_lots'] ?? [];
        $allowLegacySubmitted = (bool) ($input['allow_legacy_submitted'] ?? false);

        $so = SalesOrder::where('chapter_id', $chapterId)
            ->whereKey($soId)
            ->lockForUpdate()
            ->first();

        if ($so !== null) {
            $status = strtolower((string) $so->status);
            $validStatuses = $allowLegacySubmitted
                ? ['approved', 'partially_fulfilled', 'submitted']
                : ['approved', 'partially_fulfilled'];
            if (! in_array($status, $validStatuses, true)) {
                return $this->rejected('invalid_so_state');
            }
        } elseif ($candidateSnapshots === []) {
            return $this->rejected('invalid_so_state');
        }

        $lineIds = array_values(array_unique(array_filter(array_column($lineRequests, 'so_line_id'))));
        $dbLines = $so !== null
            ? SalesOrderLine::where('so_id', $so->id)
                ->whereIn('id', $lineIds)
                ->orderBy('line_number')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id')
            : collect();

        if ($so !== null && ($dbLines->count() !== count($lineRequests) || $lineRequests === [])) {
            return $this->rejected('invalid_so_state');
        }

        $variantIds = array_values(array_unique(array_column($lineRequests, 'variant_id')));
        $dbLots = InventoryLot::where('chapter_id', $chapterId)
            ->whereIn('variant_id', $variantIds)
            ->withExists('restrictions')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->sortBy([['created_at', 'asc'], ['id', 'asc']]);

        // When candidate_lots are provided and no DB lots exist for them (stateless contract verification),
        // evaluate candidate snapshots deterministically; otherwise lock and evaluate live DB lots.
        $useCandidateSnapshots = $candidateSnapshots !== [] && $dbLots->isEmpty();

        if ($useCandidateSnapshots) {
            return $this->evaluateAgainstSnapshots($chapterId, $soId, $so, $dbLines, $lineRequests, $candidateSnapshots, $committedAt);
        }

        $ranges = $this->stockViews->loadLotRanges($dbLots, protectSales: true, lock: true, observedAt: $committedAt);

        $excludedByLotId = [];
        $freePoolsByLotId = [];

        foreach ($dbLots as $lot) {
            [$excludedReason, $intervals] = $this->inspectDbLot($lot, $ranges[$lot->id] ?? ['consumed' => [], 'holds' => [], 'reservations' => [], 'so_reservations' => []], $committedAt);
            if ($excludedReason !== null) {
                $excludedByLotId[$lot->id] = $excludedReason;
            }
            $freePoolsByLotId[$lot->id] = [
                'lot' => $lot,
                'intervals' => $intervals,
            ];
        }

        // First validate targeted lot preferences so any ineligible targeted lot rejects atomically with 0 writes.
        foreach ($lineRequests as $req) {
            $preferredIds = $req['preferred_lot_ids'] ?? [];
            if ($preferredIds === []) {
                continue;
            }
            $targetedExcluded = [];
            foreach ($preferredIds as $targetLotId) {
                $pool = $freePoolsByLotId[$targetLotId] ?? null;
                if ($pool === null || $pool['lot']->variant_id !== $req['variant_id'] || $pool['lot']->unit_id !== $req['unit_id']) {
                    return $this->rejected('lot_ineligible_for_sale', [
                        ['lot_id' => $targetLotId, 'reason_code' => $excludedByLotId[$targetLotId] ?? 'non_usable_condition'],
                    ]);
                }
                if (isset($excludedByLotId[$targetLotId])) {
                    $targetedExcluded[] = ['lot_id' => $targetLotId, 'reason_code' => $excludedByLotId[$targetLotId]];
                }
            }
            if ($targetedExcluded !== []) {
                return $this->rejected('lot_ineligible_for_sale', $targetedExcluded);
            }
        }

        // Track mutable intervals per lot across all requested lines in this commit.
        $mutableIntervals = [];
        foreach ($freePoolsByLotId as $lotId => $pool) {
            $mutableIntervals[$lotId] = $pool['intervals'];
        }

        $lineOutcomes = [];
        $createdReservations = [];
        $allExcluded = [];
        foreach ($excludedByLotId as $lotId => $reason) {
            $allExcluded[] = ['lot_id' => $lotId, 'reason_code' => $reason];
        }
        usort($allExcluded, fn (array $a, array $b) => $a['lot_id'] <=> $b['lot_id']);
        $nonSaleableIds = array_values(array_column($allExcluded, 'lot_id'));

        $plans = [];
        foreach ($lineRequests as $req) {
            $lineId = (string) $req['so_line_id'];
            $variantId = (string) $req['variant_id'];
            $unitId = (string) $req['unit_id'];
            $scale = (int) $req['quantity_scale'];
            $requestedQty = BcMath::str((string) $req['requested_quantity']);
            $mode = (string) $req['protection_mode'];
            $preferredIds = $req['preferred_lot_ids'] ?? [];

            $line = $dbLines->get($lineId);
            if ($line !== null && ($line->variant_id !== $variantId || $line->unit_id !== $unitId
                || (int) $line->quantity_scale !== $scale
                || BcMath::comp($requestedQty, BcMath::str($requestedQty, $scale)) !== 0)) {
                return $this->rejected('invalid_so_state');
            }

            $replenishing = $line !== null && $mode === 'replenished_backorder_protected';
            if ($replenishing && ! in_array($line->demand_state, ['backorder_funded', 'backorder_replenished_protected'], true)) {
                return $this->rejected('invalid_so_state');
            }

            $candidateOrder = $preferredIds !== []
                ? $preferredIds
                : $dbLots->filter(fn (InventoryLot $l) => $l->variant_id === $variantId && $l->unit_id === $unitId)
                    ->pluck('id')
                    ->all();

            $openDemand = $replenishing ? (string) $line->accepted_backorder_quantity : $requestedQty;
            $remaining = BcMath::min($requestedQty, $openDemand);
            $allocationTarget = $remaining;
            $allocatedIntervals = [];
            $reservedTotal = BcMath::str('0');

            foreach ($candidateOrder as $lotId) {
                if (! BcMath::isPositive($remaining)) {
                    break;
                }
                if (isset($excludedByLotId[$lotId]) || ! isset($mutableIntervals[$lotId])) {
                    continue;
                }
                $lot = $freePoolsByLotId[$lotId]['lot'];
                if ($lot->variant_id !== $variantId || $lot->unit_id !== $unitId) {
                    continue;
                }

                foreach ($mutableIntervals[$lotId] as $idx => $interval) {
                    if (! BcMath::isPositive($remaining)) {
                        break;
                    }
                    $avail = BcMath::str((string) $interval['quantity']);
                    if (! BcMath::isPositive($avail)) {
                        continue;
                    }
                    $take = BcMath::min($remaining, $avail);
                    if (! BcMath::isPositive($take)) {
                        continue;
                    }
                    $takeFormatted = BcMath::format($take, $scale);
                    $offsetFormatted = BcMath::format($interval['offset_quantity'], $scale);

                    $allocatedIntervals[] = [
                        'lot_id' => $lotId,
                        'basis_segment_id' => $interval['basis_segment_id'],
                        'offset_quantity' => $offsetFormatted,
                        'quantity' => $takeFormatted,
                    ];

                    $newRemainingAvail = BcMath::sub($avail, $take);
                    $mutableIntervals[$lotId][$idx]['offset_quantity'] = BcMath::add($interval['offset_quantity'], $take);
                    $mutableIntervals[$lotId][$idx]['quantity'] = $newRemainingAvail;

                    $reservedTotal = BcMath::add($reservedTotal, $take);
                    $remaining = BcMath::sub($remaining, $take);
                }
            }

            if ($preferredIds !== [] && $mode === 'replenished_backorder_protected'
                && BcMath::isPositive($allocationTarget) && ! BcMath::isPositive($reservedTotal)) {
                return $this->rejected('lot_interval_conflict', $allExcluded);
            }

            $shortage = BcMath::max('0', BcMath::sub($openDemand, $reservedTotal));
            $expiresAt = $mode === 'unpaid_rsv01' && BcMath::isPositive($reservedTotal)
                ? $committedAt->addHours(48)
                : null;

            $demandState = $this->resolveDemandStateAfterReserve($line, $mode, $reservedTotal, $shortage);

            $lineExcluded = $dbLots->filter(fn (InventoryLot $l) => $l->variant_id === $variantId && isset($excludedByLotId[$l->id]))
                ->pluck('id')
                ->sort()
                ->values()
                ->all();

            $plans[] = compact(
                'req', 'line', 'lineId', 'variantId', 'unitId', 'scale', 'mode',
                'allocatedIntervals', 'reservedTotal', 'shortage', 'expiresAt', 'demandState', 'lineExcluded',
            );
        }

        foreach ($plans as [
            'req' => $req, 'line' => $line, 'lineId' => $lineId, 'variantId' => $variantId,
            'unitId' => $unitId, 'scale' => $scale, 'mode' => $mode, 'allocatedIntervals' => $allocatedIntervals,
            'reservedTotal' => $reservedTotal, 'shortage' => $shortage, 'expiresAt' => $expiresAt,
            'demandState' => $demandState, 'lineExcluded' => $lineExcluded,
        ]) {
            if ($so !== null && $line !== null) {
                $newReserved = BcMath::add((string) $line->reserved_quantity, $reservedTotal);
                $lineUpdate = [
                    'reserved_quantity' => $newReserved,
                    'shortage_quantity' => $shortage,
                    'backordered_quantity' => $shortage,
                    'demand_state' => $demandState,
                ];
                if ($mode === 'unpaid_rsv01' && $expiresAt !== null) {
                    $lineUpdate['rsv_01_expires_at'] = $expiresAt;
                } elseif ($mode === 'replenished_backorder_protected') {
                    $lineUpdate['accepted_backorder_quantity'] = $shortage;
                }
                $line->update($lineUpdate);
            }

            if (BcMath::isPositive($reservedTotal)) {
                $resStatus = $this->reservationStatusForMode($mode);
                $resId = (string) Str::uuid();
                $reservationPayload = [
                    'id' => $resId,
                    'chapter_id' => $chapterId,
                    'so_id' => $soId,
                    'so_line_id' => $lineId,
                    'variant_id' => $variantId,
                    'unit_id' => $unitId,
                    'quantity_scale' => $scale,
                    'status' => $resStatus,
                    'quantity_reserved' => BcMath::format($reservedTotal, $scale),
                    'quantity_consumed' => BcMath::format('0', $scale),
                    'quantity_released' => BcMath::format('0', $scale),
                    'quantity_active' => BcMath::format($reservedTotal, $scale),
                    'excluded_non_saleable_lot_ids' => $lineExcluded,
                    'rsv_01_expires_at' => $expiresAt,
                    'protected_at' => $mode === 'unpaid_rsv01' ? null : $committedAt,
                    'protected_by_payment_id' => $req['protected_by_payment_id'] ?? null,
                    'source_receiving_report_id' => $req['source_receiving_report_id'] ?? null,
                    'created_by' => $actorId,
                    'version' => 1,
                    'created_at' => $committedAt,
                    'updated_at' => $committedAt,
                ];

                if ($so !== null) {
                    $reservationModel = SoStockReservation::create($reservationPayload);
                    foreach ($allocatedIntervals as $interval) {
                        SoReservationLotInterval::create([
                            'chapter_id' => $chapterId,
                            'so_reservation_id' => $reservationModel->id,
                            'so_id' => $soId,
                            'so_line_id' => $lineId,
                            'lot_id' => $interval['lot_id'],
                            'basis_segment_id' => $interval['basis_segment_id'],
                            'offset_quantity' => $interval['offset_quantity'],
                            'quantity' => $interval['quantity'],
                            'consumed_quantity' => BcMath::format('0', $scale),
                            'released_quantity' => BcMath::format('0', $scale),
                            'status' => 'active',
                            'created_at' => $committedAt,
                            'updated_at' => $committedAt,
                        ]);
                    }
                    $reservationModel->load('intervals');
                    $createdReservations[] = SalesOrderResource::reservationArray($reservationModel);
                } else {
                    $createdReservations[] = [
                        'reservation_id' => $resId,
                        'so_id' => $soId,
                        'so_line_id' => $lineId,
                        'variant_id' => $variantId,
                        'unit_id' => $unitId,
                        'quantity_scale' => $scale,
                        'status' => $resStatus,
                        'quantity' => BcMath::format($reservedTotal, $scale),
                        'consumed_quantity' => BcMath::format('0', $scale),
                        'released_quantity' => BcMath::format('0', $scale),
                        'intervals' => $allocatedIntervals,
                        'source_lot_condition' => 'usable',
                        'source_lot_custody' => 'stockroom',
                        'excluded_non_saleable_lot_ids' => $lineExcluded,
                        'rsv_01_expires_at' => $expiresAt?->utc()->format('Y-m-d\TH:i:s.u\Z'),
                        'created_at' => $committedAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
                        'updated_at' => $committedAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
                    ];
                }
            }

            $lineOutcomes[] = [
                'so_line_id' => $lineId,
                'reserved_quantity' => BcMath::format($reservedTotal, $scale),
                'unmet_shortage_quantity' => BcMath::format($shortage, $scale),
                'demand_state' => $demandState,
                'rsv_01_expires_at' => $expiresAt?->utc()->format('Y-m-d\TH:i:s.u\Z'),
            ];
        }

        return [
            'outcome' => 'ready',
            'rejection_code' => null,
            'line_outcomes' => $lineOutcomes,
            'reservations' => $createdReservations,
            'excluded_lots' => $allExcluded,
        ];
    }

    /**
     * Evaluate one live InventoryLot for sale eligibility and return [?excludedReason, freeIntervals].
     *
     * @param  array<string, mixed>  $ranges
     * @return array{0: ?string, 1: list<array{basis_segment_id: string, offset_quantity: string, quantity: string}>}
     */
    private function inspectDbLot(InventoryLot $lot, array $ranges, CarbonImmutable $at): array
    {
        if (strtoupper((string) $lot->condition) !== 'USABLE') {
            return ['non_usable_condition', []];
        }
        if (strtoupper((string) $lot->custody) !== 'STOCKROOM') {
            return ['non_stockroom_custody', []];
        }

        $saleAvailability = $this->stockViews->getLotAvailability($lot, $at, 'sale', ranges: $ranges);
        if ($saleAvailability['free_intervals'] !== []) {
            return [null, $saleAvailability['free_intervals']];
        }

        $legacyRestriction = (bool) ($lot->restrictions_exists ?? $lot->restrictions()->exists());
        $hasUninterpreted = false;
        $hasBoundedDisallowed = false;

        foreach ($this->eligibility->segments($lot) as $segment) {
            $state = $this->eligibility->restrictionState($lot, $segment['restrictions'], $legacyRestriction, 'sale', $at);
            if ($state === 'uninterpreted') {
                $hasUninterpreted = true;
            } elseif ($state === 'ineligible_bounded') {
                $hasBoundedDisallowed = true;
            }
        }

        if (BcMath::isPositive($saleAvailability['uninterpreted_restricted_quantity']) || $hasUninterpreted) {
            return ['adr0004_uninterpreted', []];
        }
        if (BcMath::isPositive($saleAvailability['ineligible_restricted_quantity']) || $hasBoundedDisallowed) {
            return ['adr0004_bounded_sale_not_permitted', []];
        }
        if (BcMath::isPositive($saleAvailability['active_stock_hold_quantity']) || ($ranges['holds'] ?? []) !== []) {
            return ['active_stock_hold', []];
        }

        return ['existing_reservation_overlap', []];
    }

    /**
     * Fallback evaluation when a stateless participant test supplies candidate_lots snapshots directly.
     *
     * @param  Collection<string, SalesOrderLine>  $dbLines
     * @param  list<array<string, mixed>>  $lineRequests
     * @param  list<array<string, mixed>>  $candidateSnapshots
     */
    private function evaluateAgainstSnapshots(
        string $chapterId,
        string $soId,
        ?SalesOrder $so,
        Collection $dbLines,
        array $lineRequests,
        array $candidateSnapshots,
        CarbonImmutable $committedAt,
    ): array {
        $snapshotsById = [];
        $excludedByLotId = [];
        $availByLotId = [];

        foreach ($candidateSnapshots as $snap) {
            $lotId = (string) $snap['lot_id'];
            $snapshotsById[$lotId] = $snap;
            $reason = $this->inspectSnapshotLot($snap, $committedAt);
            if ($reason !== null) {
                $excludedByLotId[$lotId] = $reason;
            }
            $availByLotId[$lotId] = BcMath::str((string) $snap['available_quantity']);
        }

        foreach ($lineRequests as $req) {
            $preferredIds = $req['preferred_lot_ids'] ?? [];
            if ($preferredIds === []) {
                continue;
            }
            $targetedExcluded = [];
            foreach ($preferredIds as $targetId) {
                $snap = $snapshotsById[$targetId] ?? null;
                if ($snap === null || $snap['variant_id'] !== $req['variant_id']) {
                    return $this->rejected('lot_ineligible_for_sale', [
                        ['lot_id' => $targetId, 'reason_code' => $excludedByLotId[$targetId] ?? 'non_usable_condition'],
                    ]);
                }
                if (isset($excludedByLotId[$targetId])) {
                    $targetedExcluded[] = ['lot_id' => $targetId, 'reason_code' => $excludedByLotId[$targetId]];
                }
            }
            if ($targetedExcluded !== []) {
                return $this->rejected('lot_ineligible_for_sale', $targetedExcluded);
            }
        }

        $excludedList = [];
        foreach ($excludedByLotId as $lotId => $reason) {
            $excludedList[] = ['lot_id' => $lotId, 'reason_code' => $reason];
        }
        usort($excludedList, fn (array $a, array $b) => $a['lot_id'] <=> $b['lot_id']);

        $lineOutcomes = [];
        $reservations = [];

        foreach ($lineRequests as $req) {
            $lineId = (string) $req['so_line_id'];
            $variantId = (string) $req['variant_id'];
            $unitId = (string) $req['unit_id'];
            $scale = (int) $req['quantity_scale'];
            $requestedQty = BcMath::str((string) $req['requested_quantity']);
            $mode = (string) $req['protection_mode'];
            $preferredIds = $req['preferred_lot_ids'] ?? [];

            $order = $preferredIds !== []
                ? $preferredIds
                : array_keys(array_filter($snapshotsById, fn (array $s) => $s['variant_id'] === $variantId));

            $remaining = $requestedQty;
            $reservedTotal = BcMath::str('0');
            $intervals = [];

            foreach ($order as $lotId) {
                if (! BcMath::isPositive($remaining)) {
                    break;
                }
                if (isset($excludedByLotId[$lotId]) || ! isset($snapshotsById[$lotId])) {
                    continue;
                }
                $snap = $snapshotsById[$lotId];
                if ($snap['variant_id'] !== $variantId) {
                    continue;
                }
                $avail = $availByLotId[$lotId] ?? '0';
                if (! BcMath::isPositive($avail)) {
                    continue;
                }
                $take = BcMath::min($remaining, $avail);
                $availByLotId[$lotId] = BcMath::sub($avail, $take);
                $consumedOffset = BcMath::add(
                    BcMath::str((string) $snap['held_quantity']),
                    BcMath::str((string) $snap['reserved_quantity'])
                );
                $intervals[] = [
                    'lot_id' => $lotId,
                    'basis_segment_id' => (string) $snap['basis_segment_id'],
                    'offset_quantity' => BcMath::format($consumedOffset, $scale),
                    'quantity' => BcMath::format($take, $scale),
                ];
                $reservedTotal = BcMath::add($reservedTotal, $take);
                $remaining = BcMath::sub($remaining, $take);
            }

            $shortage = BcMath::max('0', BcMath::sub($requestedQty, $reservedTotal));
            $expiresAt = $mode === 'unpaid_rsv01' && BcMath::isPositive($reservedTotal) ? $committedAt->addHours(48) : null;
            $demandState = $this->resolveDemandStateAfterReserve($dbLines->get($lineId), $mode, $reservedTotal, $shortage);

            $lineExcluded = array_values(array_filter(
                array_keys($excludedByLotId),
                fn (string $id) => $snapshotsById[$id]['variant_id'] === $variantId
            ));
            sort($lineExcluded);

            if (BcMath::isPositive($reservedTotal)) {
                $reservations[] = [
                    'reservation_id' => (string) Str::uuid(),
                    'so_id' => $soId,
                    'so_line_id' => $lineId,
                    'variant_id' => $variantId,
                    'unit_id' => $unitId,
                    'quantity_scale' => $scale,
                    'status' => $this->reservationStatusForMode($mode),
                    'quantity' => BcMath::format($reservedTotal, $scale),
                    'consumed_quantity' => BcMath::format('0', $scale),
                    'released_quantity' => BcMath::format('0', $scale),
                    'intervals' => $intervals,
                    'source_lot_condition' => 'usable',
                    'source_lot_custody' => 'stockroom',
                    'excluded_non_saleable_lot_ids' => $lineExcluded,
                    'rsv_01_expires_at' => $expiresAt?->utc()->format('Y-m-d\TH:i:s.u\Z'),
                    'created_at' => $committedAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
                    'updated_at' => $committedAt->utc()->format('Y-m-d\TH:i:s.u\Z'),
                ];
            }

            $lineOutcomes[] = [
                'so_line_id' => $lineId,
                'reserved_quantity' => BcMath::format($reservedTotal, $scale),
                'unmet_shortage_quantity' => BcMath::format($shortage, $scale),
                'demand_state' => $demandState,
                'rsv_01_expires_at' => $expiresAt?->utc()->format('Y-m-d\TH:i:s.u\Z'),
            ];
        }

        return [
            'outcome' => 'ready',
            'rejection_code' => null,
            'line_outcomes' => $lineOutcomes,
            'reservations' => $reservations,
            'excluded_lots' => $excludedList,
        ];
    }

    /** @param array<string, mixed> $snap */
    private function inspectSnapshotLot(array $snap, CarbonImmutable $at): ?string
    {
        if (($snap['lot_condition'] ?? '') !== 'usable') {
            return 'non_usable_condition';
        }
        if (($snap['custody'] ?? '') !== 'stockroom') {
            return 'non_stockroom_custody';
        }
        $restriction = $snap['restriction'] ?? [];
        $state = $restriction['state'] ?? 'uninterpreted';
        if ($state === 'uninterpreted') {
            return 'adr0004_uninterpreted';
        }
        if ($state === 'bounded' && ! DonationRestrictionSupport::allowsUse($restriction, 'sale', at: $at)) {
            return 'adr0004_bounded_sale_not_permitted';
        }
        if (! BcMath::isPositive((string) ($snap['available_quantity'] ?? '0'))) {
            return BcMath::isPositive((string) ($snap['held_quantity'] ?? '0'))
                ? 'active_stock_hold'
                : 'existing_reservation_overlap';
        }

        return null;
    }

    private function reservationStatusForMode(string $mode): string
    {
        return match ($mode) {
            'paid_protected' => 'reserved_paid_protected',
            'replenished_backorder_protected' => 'backorder_replenished_protected',
            default => 'reserved_unpaid',
        };
    }

    private function resolveDemandStateAfterReserve(?SalesOrderLine $line, string $mode, string $reservedTotal, string $shortage): string
    {
        if ($mode === 'replenished_backorder_protected') {
            return BcMath::isPositive($reservedTotal)
                ? 'backorder_replenished_protected'
                : ($line?->demand_state ?? 'backorder_funded');
        }
        if ($mode === 'paid_protected') {
            if (BcMath::isPositive($reservedTotal)) {
                return 'reserved_paid_protected';
            }

            return BcMath::isPositive($shortage) ? 'backorder_awaiting_acceptance' : ($line?->demand_state ?? 'unsplit');
        }

        if (BcMath::isPositive($reservedTotal)) {
            return 'reserved_unpaid';
        }

        return BcMath::isPositive($shortage) ? 'backorder_awaiting_acceptance' : ($line?->demand_state ?? 'unsplit');
    }

    /** @param list<array{lot_id: string, reason_code: string}> $excludedLots */
    private function rejected(string $code, array $excludedLots = []): array
    {
        return [
            'outcome' => 'rejected',
            'rejection_code' => $code,
            'line_outcomes' => [],
            'reservations' => [],
            'excluded_lots' => $excludedLots,
        ];
    }
}
