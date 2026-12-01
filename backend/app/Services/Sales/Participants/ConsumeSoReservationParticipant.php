<?php

declare(strict_types=1);

namespace App\Services\Sales\Participants;

use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\StockHoldRange;
use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ConsumeSoReservationParticipant implements ConsumeSoReservationParticipantInterface
{
    private const PROTECTED_STATUSES = [
        'reserved_paid_protected',
        'backorder_replenished_protected',
    ];

    public function consumeSoReservation(array $input): array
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
        $soId = (string) $input['so_id'];
        $committedAt = CarbonImmutable::parse((string) $input['committed_at'])->utc();
        $items = $input['items'] ?? [];

        if ($items === []) {
            return $this->rejected('reservation_expired_or_released');
        }

        $so = SalesOrder::where('chapter_id', $chapterId)
            ->whereKey($soId)
            ->lockForUpdate()
            ->first();
        if (! $so || ! in_array(strtolower((string) $so->status), ['approved', 'partially_fulfilled'], true)) {
            return $this->rejected('reservation_expired_or_released');
        }

        $lineIds = array_values(array_unique(array_column($items, 'so_line_id')));
        $lines = SalesOrderLine::where('so_id', $so->id)
            ->whereIn('id', $lineIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $resIds = array_values(array_unique(array_column($items, 'reservation_id')));
        $reservations = SoStockReservation::where('chapter_id', $chapterId)
            ->where('so_id', $so->id)
            ->whereIn('id', $resIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $intervalsByRes = SoReservationLotInterval::where('chapter_id', $chapterId)
            ->whereIn('so_reservation_id', $resIds)
            ->where('status', 'active')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('so_reservation_id');

        $lotIds = $intervalsByRes->flatten()->pluck('lot_id')->unique()->values()->all();
        $activeHolds = $lotIds === []
            ? collect()
            : StockHoldRange::where('chapter_id', $chapterId)
                ->whereIn('lot_id', $lotIds)
                ->whereHas('hold', fn ($q) => $q->where('status', 'active'))
                ->orderBy('id')
                ->sharedLock()
                ->get()
                ->groupBy('lot_id');

        // Validate every item before applying any mutation.
        $intervalSlices = [];
        $remainingByReservation = [];
        $consumedByInterval = [];
        foreach ($intervalsByRes->flatten() as $cand) {
            $rem = BcMath::sub(
                (string) $cand->quantity,
                BcMath::add((string) $cand->consumed_quantity, (string) $cand->released_quantity)
            );
            $intervalSlices[$cand->id] = BcMath::isPositive($rem)
                ? [['offset' => BcMath::str((string) $cand->offset_quantity), 'rem' => $rem]]
                : [];
        }

        $plans = [];
        foreach ($items as $item) {
            $resId = (string) $item['reservation_id'];
            $lineId = (string) $item['so_line_id'];
            $consumeQty = BcMath::str((string) $item['consume_quantity']);
            $requestedIntervals = $item['intervals'] ?? [];

            $reservation = $reservations->get($resId);
            $line = $lines->get($lineId);
            if (! $reservation || ! $line || $reservation->so_line_id !== $lineId) {
                return $this->rejected('reservation_expired_or_released');
            }
            if ($reservation->status === 'reserved_unpaid') {
                return $this->rejected('reservation_not_protected');
            }
            if (! in_array($reservation->status, self::PROTECTED_STATUSES, true)) {
                return $this->rejected('reservation_expired_or_released');
            }
            $scale = (int) $reservation->quantity_scale;
            $remaining = $remainingByReservation[$resId] ?? (string) $reservation->quantity_active;
            if (! BcMath::isPositive($consumeQty) || BcMath::comp($consumeQty, $remaining) > 0
                || BcMath::comp($consumeQty, BcMath::str($consumeQty, $scale)) !== 0) {
                return $this->rejected('interval_quantity_exceeded');
            }

            $resIntervals = $intervalsByRes->get($resId, collect());
            $intervalSum = BcMath::str('0');

            foreach ($requestedIntervals as $reqInt) {
                $reqQty = BcMath::str((string) $reqInt['quantity']);
                $reqOffset = BcMath::str((string) $reqInt['offset_quantity']);
                if (! BcMath::isPositive($reqQty) || BcMath::comp($reqQty, BcMath::str($reqQty, $scale)) !== 0
                    || BcMath::comp($reqOffset, BcMath::str($reqOffset, $scale)) !== 0) {
                    return $this->rejected('interval_quantity_exceeded');
                }
                $intervalSum = BcMath::add($intervalSum, $reqQty);

                // Check overlapping active holds on this lot interval.
                foreach ($activeHolds->get((string) $reqInt['lot_id'], collect()) as $hold) {
                    if (BcMath::intervalsOverlap(
                        $reqOffset,
                        $reqQty,
                        BcMath::str((string) $hold->offset_quantity),
                        BcMath::str((string) $hold->quantity)
                    )) {
                        return $this->rejected('interval_quantity_exceeded');
                    }
                }

                $matchedCandidate = null;
                foreach ($resIntervals as $candidate) {
                    if ($candidate->lot_id !== (string) $reqInt['lot_id']
                        || $candidate->basis_segment_id !== (string) $reqInt['basis_segment_id']) {
                        continue;
                    }
                    $newSlices = [];
                    $foundInCandidate = false;
                    foreach ($intervalSlices[$candidate->id] as $slice) {
                        if (! $foundInCandidate && BcMath::intervalContains($slice['offset'], $slice['rem'], $reqOffset, $reqQty)) {
                            $foundInCandidate = true;
                            $frontLen = BcMath::sub($reqOffset, $slice['offset']);
                            if (BcMath::isPositive($frontLen)) {
                                $newSlices[] = ['offset' => $slice['offset'], 'rem' => $frontLen];
                            }
                            $reqEnd = BcMath::add($reqOffset, $reqQty);
                            $sliceEnd = BcMath::add($slice['offset'], $slice['rem']);
                            $tailLen = BcMath::sub($sliceEnd, $reqEnd);
                            if (BcMath::isPositive($tailLen)) {
                                $newSlices[] = ['offset' => $reqEnd, 'rem' => $tailLen];
                            }
                        } else {
                            $newSlices[] = $slice;
                        }
                    }
                    if ($foundInCandidate) {
                        $intervalSlices[$candidate->id] = $newSlices;
                        $matchedCandidate = $candidate;
                        break;
                    }
                }

                if (! $matchedCandidate) {
                    return $this->rejected('interval_quantity_exceeded');
                }

                $cid = $matchedCandidate->id;
                $consumedByInterval[$cid] ??= ['model' => $matchedCandidate, 'qty' => BcMath::str('0'), 'slices' => []];
                $consumedByInterval[$cid]['qty'] = BcMath::add($consumedByInterval[$cid]['qty'], $reqQty);
                $consumedByInterval[$cid]['slices'] = $intervalSlices[$cid];
            }

            if (BcMath::comp($intervalSum, $consumeQty) !== 0) {
                return $this->rejected('interval_quantity_exceeded');
            }

            $remainingByReservation[$resId] = BcMath::sub($remaining, $consumeQty);
            $plans[] = [
                'reservation' => $reservation,
                'line' => $line,
                'consume_qty' => $consumeQty,
            ];
        }

        // Apply mutations inside the locked transaction.
        foreach ($consumedByInterval as $entry) {
            /** @var SoReservationLotInterval $dbInt */
            $dbInt = $entry['model'];
            $newConsumedInt = BcMath::add((string) $dbInt->consumed_quantity, $entry['qty']);
            $slices = $entry['slices'];

            if ($slices === []) {
                $dbInt->update([
                    'consumed_quantity' => $newConsumedInt,
                    'status' => 'consumed',
                    'updated_at' => $committedAt,
                ]);
            } else {
                $first = array_shift($slices);
                $firstQty = BcMath::add($first['rem'], BcMath::add($newConsumedInt, (string) $dbInt->released_quantity));
                $dbInt->update([
                    'offset_quantity' => $first['offset'],
                    'quantity' => $firstQty,
                    'consumed_quantity' => $newConsumedInt,
                    'status' => 'active',
                    'updated_at' => $committedAt,
                ]);
                foreach ($slices as $tail) {
                    SoReservationLotInterval::create([
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $dbInt->chapter_id,
                        'so_reservation_id' => $dbInt->so_reservation_id,
                        'so_id' => $dbInt->so_id,
                        'so_line_id' => $dbInt->so_line_id,
                        'lot_id' => $dbInt->lot_id,
                        'basis_segment_id' => $dbInt->basis_segment_id,
                        'offset_quantity' => $tail['offset'],
                        'quantity' => $tail['rem'],
                        'consumed_quantity' => BcMath::str('0'),
                        'released_quantity' => BcMath::str('0'),
                        'status' => 'active',
                        'created_at' => $committedAt,
                        'updated_at' => $committedAt,
                    ]);
                }
            }
        }

        $consumedItems = [];
        foreach ($plans as $plan) {
            /** @var SoStockReservation $reservation */
            $reservation = $plan['reservation'];
            /** @var SalesOrderLine $line */
            $line = $plan['line'];
            $qty = $plan['consume_qty'];
            $scale = (int) $reservation->quantity_scale;

            $newConsumed = BcMath::add((string) $reservation->quantity_consumed, $qty);
            $newActive = BcMath::max('0', BcMath::sub((string) $reservation->quantity_active, $qty));
            $statusAfter = BcMath::isPositive($newActive) ? $reservation->status : 'consumed';

            $reservation->update([
                'quantity_consumed' => $newConsumed,
                'quantity_active' => $newActive,
                'status' => $statusAfter,
                'version' => (int) $reservation->version + 1,
                'updated_at' => $committedAt,
            ]);

            $newLineReserved = BcMath::max('0', BcMath::sub((string) $line->reserved_quantity, $qty));
            $newLineFulfilled = BcMath::add((string) $line->fulfilled_quantity, $qty);
            $newLineDelivered = BcMath::add((string) $line->delivered_quantity, $qty);
            $remainingDemand = BcMath::sub(
                (string) $line->ordered_quantity,
                BcMath::add($newLineFulfilled, (string) $line->canceled_quantity)
            );
            $lineStateAfter = ! BcMath::isPositive($remainingDemand) && ! BcMath::isPositive($newLineReserved)
                ? 'fulfilled'
                : $line->demand_state;

            $line->update([
                'reserved_quantity' => $newLineReserved,
                'fulfilled_quantity' => $newLineFulfilled,
                'delivered_quantity' => $newLineDelivered,
                'demand_state' => $lineStateAfter,
            ]);

            $consumedItems[] = [
                'reservation_id' => $reservation->id,
                'so_line_id' => $line->id,
                'consumed_quantity' => BcMath::format($qty, $scale),
                'remaining_reserved_quantity' => BcMath::format($newActive, $scale),
                'reservation_status_after' => $statusAfter,
                'line_demand_state_after' => $lineStateAfter,
            ];
        }

        return [
            'outcome' => 'ready',
            'rejection_code' => null,
            'consumed_items' => $consumedItems,
        ];
    }

    private function rejected(string $code): array
    {
        return [
            'outcome' => 'rejected',
            'rejection_code' => $code,
            'consumed_items' => [],
        ];
    }
}
