<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

use App\Models\Booth;
use App\Models\BoothCount;
use App\Models\BoothReturn;
use App\Models\CatalogueLocation;
use App\Models\CatalogueVariant;
use App\Models\InventoryLot;
use App\Models\LotRestrictionAssignment;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Services\Delivery\BoothSupport;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use App\Services\Inventory\InventoryReport;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Inventory\StockEligibilityEvaluator;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Private internal participant for posting an acknowledged booth-to-stockroom usable return.
 * Must only be invoked inside BoothReturnService::post()'s outer transaction; zero public routes.
 */
final class PrepareBoothReturnInventoryParticipant
{
    public function __construct(
        private readonly CheckEvidenceBindingParticipant $evidence,
        private readonly PhysicalPostingService $postingService,
        private readonly StockViewQueryService $stockView,
        private readonly StockEligibilityEvaluator $eligibility,
        private readonly InventoryReport $inventoryReport,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    /** @return array<string, mixed> */
    public function execute(
        Booth $booth,
        BoothReturn $return,
        string $actorId,
        CarbonInterface $now,
        array $currentSerialized,
    ): array {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('prepareBoothReturnInventory requires an active outer transaction.');
        }

        $chapterId = $booth->chapter_id;

        // 3. Re-verify ready evidence bytes, snapshot SHA-256, and receiver under commit locks.
        $ack = $return->acknowledgment_json;
        if (! is_array($ack) || ($ack['recipient_id'] ?? null) !== $return->stockroom_receiver_id) {
            throw BoothSupport::conflict('acknowledgment_missing', 'Booth return requires matched receiver acknowledgment.', $currentSerialized);
        }
        $ackMode = (string) ($ack['mode'] ?? '');
        $this->evidence->verifyMatch(
            $chapterId,
            $actorId,
            $return->snapshot_json,
            $ack['bytes'] ?? null,
            $ack,
            $currentSerialized,
            $ackMode === 'canvas_signature' ? 'image/png' : null,
            $ackMode === 'canvas_signature',
        );

        // 4. Lock BoothCount, BOOTH USABLE lots, and StockHoldRanges.
        $count = BoothCount::where('chapter_id', $chapterId)
            ->where('booth_id', $booth->id)
            ->whereKey($return->count_id)
            ->sharedLock()
            ->first();
        if (! $count) {
            throw BoothSupport::conflict('invalid_transition', 'Linked booth closing count not found.', $currentSerialized);
        }

        $lines = array_values($return->lines_json ?? []);
        $lotIds = array_values(array_unique(array_column($lines, 'lot_id')));
        sort($lotIds);
        $variantIds = array_values(array_unique(array_column($lines, 'variant_id')));
        sort($variantIds);

        $boothLots = InventoryLot::where('chapter_id', $chapterId)
            ->where('location_id', $booth->location_id)
            ->where('custody', 'BOOTH')
            ->where('condition', 'USABLE')
            ->whereIn('id', $lotIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        StockHold::where('chapter_id', $chapterId)->where('status', 'active')->orderBy('id')->sharedLock()->get();
        if ($lotIds !== []) {
            StockHoldRange::where('chapter_id', $chapterId)->whereIn('lot_id', $lotIds)->orderBy('id')->sharedLock()->get();
        }

        // 5. Lock destination STOCKROOM USABLE lots and resolve stockroom location.
        $destLocationId = $this->resolveStockroomLocationId($chapterId, $lotIds);
        InventoryLot::where('chapter_id', $chapterId)
            ->where('location_id', $destLocationId)
            ->where('custody', 'STOCKROOM')
            ->where('condition', 'USABLE')
            ->whereIn('variant_id', $variantIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $variants = CatalogueVariant::where('chapter_id', $chapterId)->whereIn('id', $variantIds)->get()->keyBy('id');

        // Re-verify unheld BOOTH USABLE ranges against live holds/consumed/other posted returns.
        $eventIdsByLot = $boothLots->mapWithKeys(fn (InventoryLot $l): array => [$l->id => $booth->event_id])->all();
        $lotRanges = $this->stockView->loadBoothLotRanges($boothLots->values(), lock: true, at: $now, eventIdsByLot: $eventIdsByLot);

        $postingMovements = [];
        $destMetadataByCode = [];
        $debitedLotIds = [];

        foreach ($lines as $line) {
            $lotId = (string) $line['lot_id'];
            $variantId = (string) $line['variant_id'];
            /** @var InventoryLot|null $boothLot */
            $boothLot = $boothLots->get($lotId);
            $variant = $variants->get($variantId);
            if (! $boothLot || ! $variant || $boothLot->variant_id !== $variantId) {
                throw BoothSupport::conflict('insufficient_booth_stock', 'Target booth lot is no longer eligible USABLE booth stock.', $currentSerialized);
            }
            $scale = (int) $variant->quantity_scale;
            $lineQty = BcMath::format((string) $line['quantity'], $scale);

            $segIntervals = array_map(fn (array $s): array => [
                'basis_segment_id' => $s['basis_segment_id'],
                'offset' => BcMath::str($s['offset']),
                'quantity' => BcMath::str($s['quantity']),
            ], $this->eligibility->segments($boothLot));
            // Subtract consumed + holds + OTHER posted/pending returns (excluding this return's own ranges).
            $otherReturnRanges = $this->otherActiveReturnRanges($chapterId, $return->id, $lotId);
            $blocked = [
                ...($lotRanges[$lotId]['consumed'] ?? []),
                ...($lotRanges[$lotId]['holds'] ?? []),
                ...$otherReturnRanges,
            ];
            $free = BcMath::subtractIntervals($segIntervals, $blocked);

            foreach ($line['ranges'] ?? [] as $r) {
                $rOffset = BcMath::format((string) $r['offset_quantity'], $scale);
                $rQty = BcMath::format((string) $r['quantity'], $scale);
                $covered = false;
                foreach ($free as $interval) {
                    if (BcMath::intervalContains($interval['offset'], $interval['quantity'], $rOffset, $rQty)) {
                        $covered = true;
                        break;
                    }
                }
                if (! $covered) {
                    throw BoothSupport::conflict('insufficient_booth_stock', 'Booth return range is now held or unavailable.', $currentSerialized);
                }
            }

            if (BcMath::comp((string) $boothLot->quantity_on_hand, $lineQty, $scale) < 0) {
                throw BoothSupport::conflict('insufficient_booth_stock', 'Booth lot quantity on hand is below return quantity.', $currentSerialized);
            }

            $destLotCode = substr($boothLot->lot_code ?: 'DEFAULT', 0, 32).'#RET-'.substr($return->id, 0, 8);
            $postingMovements[] = [
                'lot_id' => $boothLot->id,
                'variant_id' => $boothLot->variant_id,
                'unit_id' => $boothLot->unit_id,
                'location_id' => $boothLot->location_id,
                'condition' => 'USABLE',
                'custody' => 'BOOTH',
                'lot_code' => $boothLot->lot_code,
                'quantity' => '-'.$lineQty,
            ];
            $postingMovements[] = [
                'variant_id' => $boothLot->variant_id,
                'unit_id' => $boothLot->unit_id,
                'location_id' => $destLocationId,
                'condition' => 'USABLE',
                'custody' => 'STOCKROOM',
                'custodian_user_id' => null,
                'lot_code' => $destLotCode,
                'basis_segment_id' => $boothLot->basis_segment_id ?? $boothLot->id,
                'quantity_scale' => $scale,
                'segments' => [[
                    'basis_segment_id' => $boothLot->basis_segment_id ?? $boothLot->id,
                    'offset_quantity' => '0',
                    'quantity' => $lineQty,
                    'restrictions' => $boothLot->restrictions_json,
                ]],
                'source_type' => 'BOOTH_RETURN',
                'source_id' => $return->id,
                'source_reference' => $return->reference,
                'quantity' => $lineQty,
            ];
            $destMetadataByCode[$destLotCode] = $boothLot;
            $debitedLotIds[] = $boothLot->id;
        }

        $posting = $this->postingService->createPosting(
            $chapterId,
            'BOOTH_RETURN',
            $return->id,
            $actorId,
            $postingMovements,
            "Booth return {$return->reference}",
            $return->reference,
        );

        $destLots = InventoryLot::where('chapter_id', $chapterId)
            ->where('location_id', $destLocationId)
            ->where('custody', 'STOCKROOM')
            ->whereIn('lot_code', array_keys($destMetadataByCode))
            ->lockForUpdate()
            ->get()
            ->keyBy('lot_code');

        $changedLotIds = $debitedLotIds;
        foreach ($destMetadataByCode as $destCode => $sourceBoothLot) {
            /** @var InventoryLot|null $destLot */
            $destLot = $destLots->get($destCode);
            if ($destLot) {
                $destLot->restrictions_json = $sourceBoothLot->restrictions_json;
                $destLot->restriction_state = $sourceBoothLot->restriction_state;
                $destLot->immediately_allocatable = $sourceBoothLot->immediately_allocatable ?? true;
                $destLot->donor_name = $sourceBoothLot->donor_name;
                $destLot->source_kind = $sourceBoothLot->source_kind;
                $destLot->origin_source_id = $sourceBoothLot->origin_source_id;
                $destLot->origin_source_line_id = $sourceBoothLot->origin_source_line_id;
                $destLot->origin_source_reference = $sourceBoothLot->origin_source_reference;
                $destLot->custodian_user_id = null;
                $destLot->save();

                foreach (LotRestrictionAssignment::where('lot_id', $sourceBoothLot->id)->get() as $lra) {
                    LotRestrictionAssignment::create([
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $chapterId,
                        'lot_id' => $destLot->id,
                        'restriction_type' => $lra->restriction_type,
                        'restriction_value' => $lra->restriction_value,
                        'notes' => $lra->notes,
                    ]);
                }
                $changedLotIds[] = $destLot->id;
            }
        }

        // Refresh ROP visibility inside the posting transaction.
        $ropSnapshots = $this->refreshRopSnapshots($chapterId, $variantIds, $now);

        foreach (array_values(array_unique($changedLotIds)) as $lid) {
            $fresh = InventoryLot::whereKey($lid)->first();
            if ($fresh) {
                $this->outbox->recordIntent('stage1.stock-lot.changed.v1', $chapterId, $fresh->id, (int) $fresh->stock_version, (int) $fresh->material_version, committedAt: $now);
            }
        }

        return [
            'outcome' => 'ready',
            'posting_id' => $posting->id,
            'rop_visibility_refreshed' => true,
            'rop_snapshots' => $ropSnapshots,
        ];
    }

    /** @param list<string> $boothLotIds */
    private function resolveStockroomLocationId(string $chapterId, array $boothLotIds): string
    {
        if ($boothLotIds !== []) {
            $origId = DB::table('booth_checkout_movements')
                ->where('chapter_id', $chapterId)
                ->whereIn('target_lot_id', $boothLotIds)
                ->value('lot_id');
            if ($origId) {
                $locId = InventoryLot::where('chapter_id', $chapterId)->whereKey($origId)->value('location_id');
                if ($locId) {
                    return (string) $locId;
                }
            }
        }

        $loc = CatalogueLocation::where('chapter_id', $chapterId)
            ->where('kind', 'stockroom')
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');
        if (! $loc) {
            throw new RuntimeException('Chapter stockroom location not found.');
        }

        return (string) $loc;
    }

    /** @return list<array{offset: string, quantity: string}> */
    private function otherActiveReturnRanges(string $chapterId, string $currentReturnId, string $lotId): array
    {
        $rows = DB::table('booth_return_lines as brl')
            ->join('booth_returns as br', 'br.id', '=', 'brl.booth_return_id')
            ->where('br.chapter_id', $chapterId)
            ->where('br.id', '!=', $currentReturnId)
            ->whereIn('br.status', ['prepared', 'acknowledgment_matched', 'posted'])
            ->where('brl.lot_id', $lotId)
            ->get(['brl.ranges_json']);

        $out = [];
        foreach ($rows as $row) {
            $ranges = is_string($row->ranges_json ?? null) ? json_decode($row->ranges_json, true) : ($row->ranges_json ?? []);
            if (! is_array($ranges)) {
                continue;
            }
            foreach ($ranges as $r) {
                $qty = BcMath::str((string) ($r['quantity'] ?? '0'));
                if (BcMath::isPositive($qty)) {
                    $out[] = ['offset' => BcMath::str((string) ($r['offset_quantity'] ?? '0')), 'quantity' => $qty];
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $variantIds
     * @return list<array<string, mixed>>
     */
    private function refreshRopSnapshots(string $chapterId, array $variantIds, CarbonInterface $now): array
    {
        $observedAt = $now instanceof CarbonImmutable ? $now : CarbonImmutable::instance($now->toDateTime())->utc();
        $variants = CatalogueVariant::where('chapter_id', $chapterId)->whereIn('id', $variantIds)->orderBy('id')->get()->keyBy('id');
        $thresholds = $this->inventoryReport->thresholds($chapterId, $observedAt, $variants);
        $lots = InventoryLot::where('chapter_id', $chapterId)
            ->whereIn('variant_id', $variantIds)
            ->whereIn('condition', ['USABLE', 'usable'])
            ->whereIn('custody', ['STOCKROOM', 'stockroom'])
            ->withExists('restrictions')
            ->orderBy('id')
            ->get();
        $ranges = $this->stockView->loadLotRanges($lots, protectSales: false, lock: false, observedAt: $observedAt);
        $lotsByVariant = $lots->groupBy('variant_id');

        $snapshots = [];
        foreach ($variantIds as $vid) {
            $scale = (int) ($variants->get($vid)?->quantity_scale ?? 0);
            $onHand = '0';
            $available = '0';
            foreach ($lotsByVariant->get($vid, collect()) as $lot) {
                $onHand = BcMath::add($onHand, (string) $lot->quantity_on_hand);
                $proj = $this->stockView->getLotAvailability($lot, $observedAt, null, null, null, null, null, $ranges[$lot->id] ?? null);
                $available = BcMath::add($available, (string) ($proj['eligible_free_quantity'] ?? '0'));
            }
            $ropRaw = $thresholds[$vid]['rop']['quantity'] ?? null;
            $ropFormatted = $ropRaw !== null ? BcMath::format((string) $ropRaw, $scale) : null;
            $onHandFormatted = BcMath::format($onHand, $scale);
            $snapshots[] = [
                'variant_id' => $vid,
                'on_hand_after' => $onHandFormatted,
                'available_to_allocate_after' => BcMath::format($available, $scale),
                'rop_threshold' => $ropFormatted,
                'below_rop_after' => $ropFormatted !== null && BcMath::comp($onHandFormatted, $ropFormatted) <= 0,
            ];
        }

        return $snapshots;
    }
}
