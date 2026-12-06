<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

use App\Exceptions\ContractException;
use App\Models\Booth;
use App\Models\BoothCheckout;
use App\Models\BoothCheckoutMovement;
use App\Models\CatalogueVariant;
use App\Models\InternalRf;
use App\Models\InternalRfLine;
use App\Models\InternalRfVersion;
use App\Models\InventoryLot;
use App\Models\RfReservationAllocation;
use App\Models\RfReservationHistory;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Models\StockReservation;
use App\Services\Delivery\BoothSupport;
use App\Services\Inventory\InternalRfService;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Inventory\ReservationService;
use App\Services\Inventory\StockEligibilityEvaluator;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class PrepareBoothCheckoutInventoryParticipant
{
    public function __construct(
        private readonly PhysicalPostingService $postingService,
        private readonly ReservationService $reservationService,
        private readonly PrepareRfDemandChangeParticipant $demandParticipant,
        private readonly InternalRfService $rfService,
        private readonly StockEligibilityEvaluator $eligibility,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    /**
     * Execute synchronous stockroom-to-booth custody transfer inside postBoothCheckout's outer transaction.
     *
     * @return array{
     *   outcome: string,
     *   booth_id: string,
     *   event_id: string,
     *   movements: list<array<string, mixed>>,
     *   revenue_recognized_php: string,
     *   posting_id: string,
     *   changed_lot_ids: list<string>
     * }
     */
    public function execute(
        Booth $booth,
        BoothCheckout $checkout,
        string $actorId,
        string $operationId,
        CarbonInterface $now,
    ): array {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('prepareBoothCheckoutInventory requires an active outer transaction.');
        }

        $chapterId = $booth->chapter_id;
        $checkoutLines = $checkout->lines()->orderBy('id')->lockForUpdate()->get();
        if ($checkoutLines->isEmpty()) {
            throw BoothSupport::conflict('invalid_transition', 'Booth checkout has no lines to post.');
        }

        // 4. Lock linked InternalRf, lines, reservations, and allocations
        $rf = InternalRf::where('chapter_id', $chapterId)
            ->where('id', $checkout->rf_id)
            ->lockForUpdate()
            ->first();
        if (! $rf || strtolower((string) $rf->purpose) !== 'booth_checkout'
            || $rf->event_id !== $booth->event_id
            || ($rf->booth_id !== null && $rf->booth_id !== $booth->id)
            || $rf->status !== 'approved') {
            throw BoothSupport::conflict('reservation_ineligible', 'Booth checkout RF is no longer eligible for posting.');
        }

        InternalRfLine::where('rf_id', $rf->id)->orderBy('id')->lockForUpdate()->get();

        $reservationIds = $checkoutLines->pluck('reservation_id')->unique()->sort()->values()->all();
        $reservations = StockReservation::where('chapter_id', $chapterId)
            ->whereIn('id', $reservationIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $allocations = RfReservationAllocation::whereIn('reservation_id', $reservationIds)
            ->where('status', 'active')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // 5. Lock STOCKROOM USABLE lots & active holds
        $lotIds = $checkoutLines->pluck('lot_id')->unique()->sort()->values()->all();
        StockHold::where('chapter_id', $chapterId)->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
        $activeHoldRanges = StockHoldRange::where('chapter_id', $chapterId)
            ->whereIn('lot_id', $lotIds)
            ->whereHas('hold', fn ($q) => $q->where('status', 'active'))
            ->get();

        $lots = InventoryLot::where('chapter_id', $chapterId)
            ->whereIn('id', $lotIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $consumedByRfLine = [];
        $postingMovements = [];
        $sourceMetadataByDestLotCode = [];
        $materialLines = collect($checkout->material_json['lines'] ?? []);

        foreach ($checkoutLines as $line) {
            /** @var StockReservation|null $res */
            $res = $reservations->get($line->reservation_id);
            if (! $res || $res->status !== 'ACTIVE'
                || (int) $res->material_version !== (int) $line->reservation_material_version) {
                throw BoothSupport::conflict('reservation_conflict', 'RF reservation changed before booth checkout posting.');
            }

            /** @var InventoryLot|null $lot */
            $lot = $lots->get($line->lot_id);
            if (! $lot || strtoupper($lot->condition) !== 'USABLE' || strtoupper($lot->custody) !== 'STOCKROOM') {
                throw BoothSupport::conflict('reservation_ineligible', 'Source stockroom lot is no longer usable.');
            }

            $restrictionState = $this->eligibility->restrictionState(
                $lot,
                $lot->restrictions_json,
                false,
                'booth_custody',
                $now,
                $rf,
                $rf->requesting_unit_id,
                $booth->event_id,
                $rf->needed_at,
            );
            if (! in_array($restrictionState, ['unrestricted', 'bounded'], true)) {
                throw BoothSupport::conflict('reservation_ineligible', 'Source stock lot restrictions exclude this booth event.');
            }

            $resAllocs = $allocations->where('reservation_id', $res->id);
            $qtyTotal = BcMath::str((string) $line->actual_quantity);
            $ranges = is_array($line->ranges_json) ? $line->ranges_json : [];
            $matLine = $materialLines->firstWhere('reservation_id', $line->reservation_id);
            $matRanges = is_array($matLine['ranges'] ?? null) ? $matLine['ranges'] : [];

            foreach ($ranges as $idx => $range) {
                $segId = (string) ($range['basis_segment_id'] ?? $lot->basis_segment_id ?? $lot->id);
                $offset = BcMath::str((string) ($range['offset_quantity'] ?? '0'));
                $qty = BcMath::str((string) ($range['quantity'] ?? '0'));

                if (isset($matRanges[$idx]['expected_stock_version'])
                    && (int) $matRanges[$idx]['expected_stock_version'] !== (int) $lot->stock_version) {
                    throw BoothSupport::conflict('version_conflict', 'Source stock lot version changed since checkout preparation.');
                }
                if (isset($matRanges[$idx]['expected_lot_material_version'])
                    && (int) $matRanges[$idx]['expected_lot_material_version'] !== (int) $lot->material_version) {
                    throw BoothSupport::conflict('material_version_conflict', 'Source stock lot material version changed since checkout preparation.');
                }

                foreach ($activeHoldRanges->where('lot_id', $lot->id) as $hr) {
                    if (BcMath::intervalsOverlap($offset, $qty, $hr->offset_quantity, $hr->quantity)) {
                        throw BoothSupport::conflict('stock_held', 'An active stock hold covers part of the prepared checkout range.');
                    }
                }

                if ($resAllocs->isNotEmpty()) {
                    $consumed = $this->reservationService->consumeOrReleaseAllocationInterval(
                        $resAllocs,
                        $lot->id,
                        $segId,
                        $offset,
                        $qty,
                        'consumed',
                    );
                    if (! $consumed) {
                        throw BoothSupport::conflict('reservation_conflict', 'Checkout range is no longer held by active RF reservation.');
                    }
                }
            }

            $res->active_quantity = BcMath::sub($res->active_quantity ?? $res->quantity, $qtyTotal);
            $res->fulfilled_quantity = BcMath::add($res->fulfilled_quantity, $qtyTotal);
            $res->version += 1;
            $res->material_version += 1;
            $this->reservationService->syncReservationStateAndBlocked($res);
            $res->save();

            RfReservationHistory::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'reservation_id' => $res->id,
                'version' => (int) $res->version,
                'material_version' => (int) $res->material_version,
                'event_type' => 'consumed',
                'actor_user_id' => $actorId,
                'reason' => "Booth checkout {$checkout->reference} posted",
                'snapshot_json' => $this->reservationService->formatReservation($res->fresh('allocations')),
                'created_at' => $now,
            ]);
            $this->outbox->recordIntent('stage1.rf-reservation.changed.v1', $chapterId, $res->id, (int) $res->version, (int) $res->material_version, committedAt: $now);

            $consumedByRfLine[$line->rf_line_id] = BcMath::add($consumedByRfLine[$line->rf_line_id] ?? '0', $qtyTotal);

            $variant = CatalogueVariant::whereKey($line->variant_id)->first();
            $qtyScale = (int) ($variant?->quantity_scale ?? $lot->quantity_scale ?? 0);
            $destLotCode = substr($lot->lot_code ?: 'DEFAULT', 0, 32).'#BTH-'.substr($checkout->id, 0, 8).'-'.substr($lot->id, 0, 8);

            $postingMovements[] = [
                'lot_id' => $lot->id,
                'variant_id' => $line->variant_id,
                'unit_id' => $line->unit_id,
                'location_id' => $lot->location_id,
                'condition' => 'USABLE',
                'custody' => 'STOCKROOM',
                'lot_code' => $lot->lot_code,
                'quantity' => '-'.BcMath::format($qtyTotal, $qtyScale),
            ];
            $postingMovements[] = [
                'variant_id' => $line->variant_id,
                'unit_id' => $line->unit_id,
                'location_id' => $booth->location_id,
                'condition' => 'USABLE',
                'custody' => 'BOOTH',
                'custodian_user_id' => $booth->custodian_id,
                'lot_code' => $destLotCode,
                'basis_segment_id' => $lot->basis_segment_id ?? $lot->id,
                'quantity_scale' => $qtyScale,
                'segments' => [[
                    'basis_segment_id' => $lot->basis_segment_id ?? $lot->id,
                    'offset_quantity' => '0',
                    'quantity' => BcMath::format($qtyTotal, $qtyScale),
                    'restrictions' => $lot->restrictions_json,
                ]],
                'source_type' => 'BOOTH_CHECKOUT',
                'source_id' => $checkout->id,
                'source_reference' => $checkout->reference,
                'quantity' => BcMath::format($qtyTotal, $qtyScale),
            ];
            $sourceMetadataByDestLotCode[$destLotCode] = $lot;
        }

        // Update RF demand progress
        foreach ($consumedByRfLine as $rfLineId => $consumeQty) {
            $this->demandParticipant->execute([
                'actor_id' => $actorId,
                'chapter_id' => $chapterId,
                'operation_id' => $operationId,
                'change' => 'consume',
                'rf_id' => $rf->id,
                'rf_line_id' => $rfLineId,
                'expected_rf_version' => (int) $rf->version,
                'expected_rf_material_version' => (int) $rf->material_version,
                'expected_rf_progress_version' => (int) $rf->progress_version,
                'quantity' => $consumeQty,
            ]);
            $rf->refresh();
        }

        $freshRf = $rf->fresh('lines');
        InternalRfVersion::create([
            'id' => (string) Str::uuid(),
            'rf_id' => $freshRf->id,
            'chapter_id' => $chapterId,
            'version' => (int) $freshRf->version,
            'material_version' => (int) $freshRf->material_version,
            'progress_version' => (int) $freshRf->progress_version,
            'event_type' => 'booth_checkout_posted',
            'actor_user_id' => $actorId,
            'reason' => "Booth checkout {$checkout->reference} posted",
            'snapshot_json' => $this->rfService->formatRf($freshRf),
            'created_at' => $now,
        ]);
        $this->outbox->recordIntent('stage1.internal-rf.changed.v1', $chapterId, $freshRf->id, (int) $freshRf->version, (int) $freshRf->material_version, committedAt: $now);

        $posting = $this->postingService->createPosting(
            $chapterId,
            'BOOTH_CHECKOUT',
            $checkout->id,
            $actorId,
            $postingMovements,
            "Booth checkout {$checkout->reference}",
            $checkout->reference,
        );

        // Preserve donor/restriction provenance on newly created BOOTH lots and record movement details
        $changedLotIds = $lotIds;
        $movementsOut = [];
        $destLots = InventoryLot::where('chapter_id', $chapterId)
            ->where('location_id', $booth->location_id)
            ->where('custody', 'BOOTH')
            ->whereIn('lot_code', array_keys($sourceMetadataByDestLotCode))
            ->lockForUpdate()
            ->get()
            ->keyBy('lot_code');

        foreach ($sourceMetadataByDestLotCode as $destLotCode => $sourceLot) {
            /** @var InventoryLot|null $destLot */
            $destLot = $destLots->get($destLotCode);
            if ($destLot) {
                $destLot->restrictions_json = $sourceLot->restrictions_json;
                $destLot->restriction_state = $sourceLot->restriction_state;
                $destLot->immediately_allocatable = $sourceLot->immediately_allocatable ?? true;
                $destLot->donor_name = $sourceLot->donor_name;
                $destLot->source_kind = $sourceLot->source_kind;
                $destLot->origin_source_id = $sourceLot->origin_source_id;
                $destLot->origin_source_line_id = $sourceLot->origin_source_line_id;
                $destLot->origin_source_reference = $sourceLot->origin_source_reference;
                $destLot->custodian_user_id = $booth->custodian_id;
                $destLot->save();
                $changedLotIds[] = $destLot->id;
            }
        }

        foreach ($checkoutLines as $line) {
            $sourceLot = $lots->get($line->lot_id);
            $destLotCode = substr($sourceLot->lot_code ?: 'DEFAULT', 0, 32).'#BTH-'.substr($checkout->id, 0, 8).'-'.substr($sourceLot->id, 0, 8);
            $destLot = $destLots->get($destLotCode);
            $qtyFormatted = BcMath::format((string) $line->actual_quantity, (int) ($sourceLot->quantity_scale ?? 0));

            BoothCheckoutMovement::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'checkout_id' => $checkout->id,
                'booth_id' => $booth->id,
                'reservation_id' => $line->reservation_id,
                'lot_id' => $line->lot_id,
                'target_lot_id' => $destLot?->id ?? $line->lot_id,
                'reservation_material_version' => (int) $line->reservation_material_version,
                'ranges_json' => $line->ranges_json,
                'actual_quantity' => $qtyFormatted,
                'from_custody' => 'STOCKROOM',
                'to_custody' => 'BOOTH',
                'condition' => 'USABLE',
                'inventory_posting_id' => $posting->id,
                'created_at' => $now,
            ]);

            $movementsOut[] = [
                'reservation_id' => $line->reservation_id,
                'lot_id' => $line->lot_id,
                'reservation_material_version' => (int) $line->reservation_material_version,
                'ranges' => $line->ranges_json,
                'actual_quantity' => $qtyFormatted,
                'from_custody' => 'STOCKROOM',
                'to_custody' => 'BOOTH',
                'condition' => 'USABLE',
            ];
        }

        $changedLotIds = array_values(array_unique($changedLotIds));
        foreach ($changedLotIds as $changedId) {
            $lotRow = InventoryLot::whereKey($changedId)->first();
            if ($lotRow) {
                $this->outbox->recordIntent('stage1.stock-lot.changed.v1', $chapterId, $lotRow->id, (int) $lotRow->stock_version, (int) $lotRow->material_version, committedAt: $now);
            }
        }

        return [
            'outcome' => 'ready',
            'booth_id' => $booth->id,
            'event_id' => $booth->event_id,
            'movements' => $movementsOut,
            'revenue_recognized_php' => '0.00',
            'posting_id' => $posting->id,
            'changed_lot_ids' => $changedLotIds,
        ];
    }
}
