<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Models\FinancialResolutionObligation;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Synchronous, transaction-local SO reservation & demand/clock transition helper seam
 * consumed by Efren 3A (credit allocation, backorder cost/funding gates, deadline worker)
 * under the canonical lock order:
 * sales_orders -> sales_order_lines -> inventory_lots -> so_stock_reservations ->
 * so_reservation_lot_intervals -> financial_resolution_obligations.
 *
 * Exposes zero public HTTP routes.
 */
final class SoDemandTransitionService
{
    /**
     * Promote unpaid RSV-01 reservations into paid-protected reservations up to $protectedQuantity,
     * splitting partially covered reservations into an exact paid-protected portion (rsv_01_expires_at = null)
     * plus an unpaid remainder preserving the original rsv_01_expires_at.
     *
     * @param  array<string, string>  $protectedQuantitiesByLineId
     * @return array<string, mixed>
     */
    public function promotePaidProtectedReservations(
        string $chapterId,
        string $soId,
        array $protectedQuantitiesByLineId,
        string $paymentId,
        CarbonImmutable $at,
        ?string $reservationId = null,
    ): array {
        $run = function () use ($chapterId, $soId, $protectedQuantitiesByLineId, $paymentId, $at, $reservationId): array {
            $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($soId)->lockForUpdate()->firstOrFail();
            $lineIds = array_keys($protectedQuantitiesByLineId);
            $lines = SalesOrderLine::where('so_id', $so->id)->whereIn('id', $lineIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $reservations = SoStockReservation::where('chapter_id', $chapterId)
                ->where('so_id', $so->id)
                ->whereIn('so_line_id', $lineIds)
                ->where('status', 'reserved_unpaid')
                ->when($reservationId !== null, fn ($query) => $query->whereKey($reservationId))
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $intervalsByRes = SoReservationLotInterval::where('chapter_id', $chapterId)
                ->whereIn('so_reservation_id', $reservations->pluck('id')->all())
                ->where('status', 'active')
                ->orderBy('lot_id')
                ->orderBy('offset_quantity')
                ->lockForUpdate()
                ->get()
                ->groupBy('so_reservation_id');

            $promoted = [];
            $splitUnpaid = [];

            foreach ($protectedQuantitiesByLineId as $lineId => $rawQty) {
                $targetProtect = BcMath::str($rawQty);
                $line = $lines->get($lineId);
                if (! $line || ! BcMath::isPositive($targetProtect)) {
                    continue;
                }

                $lineResList = $reservations->where('so_line_id', $lineId);
                foreach ($lineResList as $res) {
                    if (! BcMath::isPositive($targetProtect)) {
                        break;
                    }
                    $activeQty = BcMath::str((string) $res->quantity_active);
                    if (! BcMath::isPositive($activeQty)) {
                        continue;
                    }
                    $scale = (int) $res->quantity_scale;
                    $protectHere = BcMath::min($targetProtect, $activeQty);
                    $remainingUnpaid = BcMath::sub($activeQty, $protectHere);
                    $originalExpiry = $res->rsv_01_expires_at;

                    if (! BcMath::isPositive($remainingUnpaid)) {
                        $res->update([
                            'status' => 'reserved_paid_protected',
                            'rsv_01_expires_at' => null,
                            'protected_at' => $at,
                            'protected_by_payment_id' => $paymentId,
                            'version' => (int) $res->version + 1,
                            'updated_at' => $at,
                        ]);
                        $promoted[] = $res->id;
                    } else {
                        // Partial floor protection: reduce this reservation to the paid-protected quantity
                        // and split the unpaid remainder into a new reserved_unpaid row holding exact remainder intervals.
                        $resInts = $intervalsByRes->get($res->id, collect());
                        $toMove = $remainingUnpaid;
                        $movedIntervals = [];

                        foreach ($resInts as $int) {
                            if (! BcMath::isPositive($toMove)) {
                                break;
                            }
                            $intAvail = BcMath::sub(
                                (string) $int->quantity,
                                BcMath::add((string) $int->consumed_quantity, (string) $int->released_quantity)
                            );
                            if (! BcMath::isPositive($intAvail)) {
                                continue;
                            }
                            $moveHere = BcMath::min($toMove, $intAvail);
                            $keepHere = BcMath::sub($intAvail, $moveHere);

                            // Move trailing portion [offset + keepHere, offset + intAvail) to unpaid child
                            $movedOffset = BcMath::add((string) $int->offset_quantity, $keepHere);
                            if (BcMath::isPositive($keepHere)) {
                                $int->update([
                                    'quantity' => BcMath::add($keepHere, BcMath::add((string) $int->consumed_quantity, (string) $int->released_quantity)),
                                    'updated_at' => $at,
                                ]);
                            } else {
                                $int->update([
                                    'released_quantity' => BcMath::add((string) $int->released_quantity, $moveHere),
                                    'status' => 'released',
                                    'updated_at' => $at,
                                ]);
                            }

                            $movedIntervals[] = [
                                'lot_id' => $int->lot_id,
                                'basis_segment_id' => $int->basis_segment_id,
                                'offset_quantity' => BcMath::format($movedOffset, $scale),
                                'quantity' => BcMath::format($moveHere, $scale),
                            ];

                            $toMove = BcMath::sub($toMove, $moveHere);
                        }

                        $res->update([
                            'status' => 'reserved_paid_protected',
                            'quantity_reserved' => BcMath::format($protectHere, $scale),
                            'quantity_active' => BcMath::format($protectHere, $scale),
                            'rsv_01_expires_at' => null,
                            'protected_at' => $at,
                            'protected_by_payment_id' => $paymentId,
                            'version' => (int) $res->version + 1,
                            'updated_at' => $at,
                        ]);
                        $promoted[] = $res->id;

                        $unpaidChild = SoStockReservation::create([
                            'id' => (string) Str::uuid(),
                            'chapter_id' => $chapterId,
                            'so_id' => $so->id,
                            'so_line_id' => $line->id,
                            'variant_id' => $res->variant_id,
                            'unit_id' => $res->unit_id,
                            'quantity_scale' => $scale,
                            'status' => 'reserved_unpaid',
                            'quantity_reserved' => BcMath::format($remainingUnpaid, $scale),
                            'quantity_consumed' => BcMath::format('0', $scale),
                            'quantity_released' => BcMath::format('0', $scale),
                            'quantity_active' => BcMath::format($remainingUnpaid, $scale),
                            'excluded_non_saleable_lot_ids' => $res->excluded_non_saleable_lot_ids,
                            'rsv_01_expires_at' => $originalExpiry,
                            'created_by' => $res->created_by,
                            'version' => 1,
                            'created_at' => $at,
                            'updated_at' => $at,
                        ]);
                        foreach ($movedIntervals as $mi) {
                            SoReservationLotInterval::create([
                                'chapter_id' => $chapterId,
                                'so_reservation_id' => $unpaidChild->id,
                                'so_id' => $so->id,
                                'so_line_id' => $line->id,
                                'lot_id' => $mi['lot_id'],
                                'basis_segment_id' => $mi['basis_segment_id'],
                                'offset_quantity' => $mi['offset_quantity'],
                                'quantity' => $mi['quantity'],
                                'consumed_quantity' => BcMath::format('0', $scale),
                                'released_quantity' => BcMath::format('0', $scale),
                                'status' => 'active',
                                'created_at' => $at,
                                'updated_at' => $at,
                            ]);
                        }
                        $splitUnpaid[] = $unpaidChild->id;
                    }

                    $targetProtect = BcMath::sub($targetProtect, $protectHere);
                }

                // Update line demand_state if no unpaid reservations remain on this line.
                $hasRemainingUnpaid = SoStockReservation::where('so_line_id', $line->id)
                    ->where('status', 'reserved_unpaid')
                    ->lockForUpdate()
                    ->first(['id']) !== null;
                if (! $hasRemainingUnpaid && $line->demand_state === 'reserved_unpaid') {
                    $line->update([
                        'demand_state' => 'reserved_paid_protected',
                        'rsv_01_expires_at' => null,
                    ]);
                }
            }

            return ['promoted_ids' => $promoted, 'split_unpaid_ids' => $splitUnpaid];
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    /**
     * Expire a single unpaid RSV-01 reservation at deadline. Never touches paid-protected reservations.
     *
     * @return array<string, mixed>
     */
    public function expireUnpaidReservation(
        string $chapterId,
        string $reservationId,
        CarbonImmutable $observedAt,
        string $reason = 'RSV-01 unpaid 48-hour hold window elapsed.',
    ): array {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Sales Order deadline transitions require an active transaction.');
        }

        $observedAt = $observedAt->utc();

        $reservation = SoStockReservation::where('chapter_id', $chapterId)->whereKey($reservationId)
            ->firstOrFail(['so_id', 'so_line_id']);
        $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($reservation->so_id)->lockForUpdate()->firstOrFail();
        $line = SalesOrderLine::where('so_id', $so->id)->whereKey($reservation->so_line_id)->lockForUpdate()->firstOrFail();
        $reservations = SoStockReservation::where('chapter_id', $chapterId)
            ->where('so_id', $so->id)
            ->where('so_line_id', $line->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $res = $reservations->findOrFail($reservationId);

        if ($res->status !== 'reserved_unpaid'
            || $res->rsv_01_expires_at === null
            || $observedAt->lt($res->rsv_01_expires_at)
            || ! BcMath::isPositive($res->quantity_active)) {
            return ['expired' => false, 'status' => $res->status];
        }

        $intervals = SoReservationLotInterval::where('so_reservation_id', $res->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $releasedQty = BcMath::str((string) $res->quantity_active);
        foreach ($intervals as $int) {
            $rem = BcMath::sub(
                (string) $int->quantity,
                BcMath::add((string) $int->consumed_quantity, (string) $int->released_quantity)
            );
            $int->update([
                'released_quantity' => BcMath::add((string) $int->released_quantity, $rem),
                'status' => 'expired',
                'updated_at' => $observedAt,
            ]);
        }

        $scale = (int) $res->quantity_scale;
        $res->update([
            'status' => 'payment_hold_reservation_expired',
            'quantity_released' => BcMath::add((string) $res->quantity_released, $releasedQty),
            'quantity_active' => BcMath::format('0', $scale),
            'expired_at' => $observedAt,
            'release_reason' => $reason,
            'version' => (int) $res->version + 1,
            'updated_at' => $observedAt,
        ]);

        $newReserved = BcMath::max('0', BcMath::sub((string) $line->reserved_quantity, $releasedQty));
        $nextExpiry = $reservations->where('status', 'reserved_unpaid')->min('rsv_01_expires_at');
        $line->update([
            'reserved_quantity' => $newReserved,
            'rsv_01_expires_at' => $nextExpiry,
            'demand_state' => $nextExpiry === null && $line->demand_state === 'reserved_unpaid'
                ? 'payment_hold_reservation_expired'
                : $line->demand_state,
        ]);

        return ['expired' => true, 'released_quantity' => BcMath::format($releasedQty, $scale), 'demand_state' => $line->demand_state];
    }

    /**
     * Record designated backorder funding progress (RSV-04) toward approved_procurement_cost_php.
     *
     * @param  list<string>  $fundingDesignationIds
     */
    public function recordBackorderFundingProgress(
        string $chapterId,
        string $soLineId,
        string $verifiedDesignatedFundingPhp,
        array $fundingDesignationIds,
        CarbonImmutable $at,
    ): SalesOrderLine {
        $run = function () use ($chapterId, $soLineId, $verifiedDesignatedFundingPhp, $fundingDesignationIds, $at): SalesOrderLine {
            $line = SalesOrderLine::whereKey($soLineId)
                ->whereHas('salesOrder', fn ($q) => $q->where('chapter_id', $chapterId))
                ->lockForUpdate()
                ->firstOrFail();

            $existingIds = is_array($line->funding_designation_ids) ? $line->funding_designation_ids : [];
            $mergedIds = array_values(array_unique([...$existingIds, ...$fundingDesignationIds]));

            $cost = $line->approved_procurement_cost_php !== null ? (string) $line->approved_procurement_cost_php : null;
            $funded = $cost !== null
                && BcMath::isPositive($cost)
                && BcMath::comp($verifiedDesignatedFundingPhp, $cost) >= 0
                && $mergedIds !== [];

            $nextState = $funded ? 'backorder_funded' : $line->demand_state;
            $line->update([
                'verified_designated_funding_php' => $verifiedDesignatedFundingPhp,
                'funding_designation_ids' => $mergedIds,
                'demand_state' => $nextState,
                'rsv_04_funding_expires_at' => $funded ? null : $line->rsv_04_funding_expires_at,
                'updated_at' => $at,
            ]);

            return $line->fresh();
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }

    /**
     * Lapse an unfunded or underfunded backorder line after RSV-04 deadline without forfeiting paid funds.
     *
     * @param  list<string>  $orIds
     */
    public function expireBackorderFundingWindow(
        string $chapterId,
        string $soLineId,
        CarbonImmutable $observedAt,
        array $orIds = [],
        string $reason = 'RSV-04 48-hour backorder funding window elapsed without full procurement deposit.',
        ?string $actorId = null,
    ): SalesOrderLine {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Sales Order deadline transitions require an active transaction.');
        }

        $observedAt = $observedAt->utc();

        $soId = SalesOrderLine::whereKey($soLineId)->firstOrFail(['so_id'])->so_id;
        $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($soId)->lockForUpdate()->firstOrFail();
        $line = SalesOrderLine::where('so_id', $so->id)->whereKey($soLineId)->lockForUpdate()->firstOrFail();
        SoStockReservation::where('chapter_id', $chapterId)
            ->where('so_id', $so->id)
            ->where('so_line_id', $line->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        if ($line->demand_state !== 'backorder_awaiting_deposit'
            || $line->rsv_04_funding_expires_at === null
            || $observedAt->lt($line->rsv_04_funding_expires_at)
            || ! BcMath::isPositive($line->accepted_backorder_quantity)) {
            return $line;
        }

        $paidAmount = (string) $line->verified_designated_funding_php;
        if (BcMath::isPositive($paidAmount)) {
            $this->recordFinancialResolutionObligation(
                $chapterId,
                $so->id,
                $line->id,
                'partial_deposit_unfunded_lapse',
                $paidAmount,
                $orIds,
                null,
                null,
                false,
                $reason,
                $observedAt,
                $actorId
            );
        }

        $line->update([
            'accepted_backorder_quantity' => BcMath::format('0', (int) $line->quantity_scale),
            'rsv_04_funding_expires_at' => null,
            'demand_state' => 'backorder_unfunded_lapsed',
            'updated_at' => $observedAt,
        ]);

        return $line->fresh();
    }

    /**
     * Record a read-only Stage 4 FinancialResolutionObligation and mark the SO as blocking closure.
     *
     * @param  list<string>  $orIds
     */
    public function recordFinancialResolutionObligation(
        string $chapterId,
        string $soId,
        ?string $soLineId,
        string $kind,
        string $amountPhp,
        array $orIds,
        ?string $repfId,
        ?string $poId,
        bool $linkedDemandCanceled,
        string $reason,
        CarbonImmutable $at,
        ?string $createdBy = null,
    ): FinancialResolutionObligation {
        $run = function () use (
            $chapterId, $soId, $soLineId, $kind, $amountPhp, $orIds,
            $repfId, $poId, $linkedDemandCanceled, $reason, $at, $createdBy
        ): FinancialResolutionObligation {
            $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($soId)->lockForUpdate()->firstOrFail();

            $obligation = FinancialResolutionObligation::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'so_id' => $so->id,
                'so_line_id' => $soLineId,
                'status' => 'pending_stage4_resolution',
                'kind' => $kind,
                'amount_php' => number_format((float) $amountPhp, 2, '.', ''),
                'or_ids' => array_values(array_unique($orIds)),
                'repf_id' => $repfId,
                'po_id' => $poId,
                'linked_demand_canceled' => $linkedDemandCanceled,
                'blocks_so_closure' => true,
                'read_only_in_stage3' => true,
                'reason' => $reason,
                'created_at' => $at,
                'created_by' => $createdBy,
            ]);

            $so->update([
                'financial_resolution_status' => 'pending_stage4_resolution',
                'blocks_so_closure' => true,
            ]);

            return $obligation;
        };

        return DB::transactionLevel() > 0 ? $run() : DB::transaction($run);
    }
}
