<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

use App\Models\Booth;
use App\Models\CatalogueVariant;
use App\Models\InventoryLot;
use App\Models\LotRestrictionAssignment;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Services\Delivery\BoothSupport;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Inventory\StockEligibilityEvaluator;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PostBoothSaleInventoryParticipant
{
    public function __construct(
        private readonly PhysicalPostingService $postingService,
        private readonly StockEligibilityEvaluator $eligibility,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    /**
     * Debit eligible BOOTH USABLE lots inside recordBoothLiveSale or recordBoothManualSale transaction.
     *
     * @param  list<array{variant_id: string, quantity: string, quantity_scale: int}>  $lines
     * @return array{
     *   outcome: string,
     *   sale_id: string,
     *   booth_id: string,
     *   event_id: string,
     *   booth_debits: list<array{variant_id: string, quantity: string}>,
     *   stockroom_debit_count: int,
     *   posting_id: string,
     *   movements_by_variant: array<string, list<array<string, mixed>>>
     * }
     */
    public function execute(
        Booth $booth,
        string $saleId,
        array $lines,
        string $actorId,
        CarbonInterface $now,
        string $reference,
    ): array {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('postBoothSaleInventory requires an active outer transaction.');
        }

        $chapterId = $booth->chapter_id;
        $variantIds = array_values(array_unique(array_column($lines, 'variant_id')));
        sort($variantIds);

        // Lock eligible BOOTH USABLE lots for (chapter, booth.location, variant) in deterministic id order
        $lots = InventoryLot::where('chapter_id', $chapterId)
            ->where('location_id', $booth->location_id)
            ->where('condition', 'USABLE')
            ->where('custody', 'BOOTH')
            ->whereIn('variant_id', $variantIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $lotIds = $lots->pluck('id')->all();
        StockHold::where('chapter_id', $chapterId)->where('status', 'active')->orderBy('id')->lockForUpdate()->get();
        $holdRanges = $lotIds === [] ? collect() : StockHoldRange::where('chapter_id', $chapterId)
            ->whereIn('lot_id', $lotIds)
            ->whereHas('hold', fn ($q) => $q->where('status', 'active'))
            ->get();

        $restrictedLotIds = $lotIds === [] ? [] : LotRestrictionAssignment::whereIn('lot_id', $lotIds)->pluck('lot_id')->all();
        $variants = CatalogueVariant::whereIn('id', $variantIds)->get()->keyBy('id');

        $postingMovements = [];
        $boothDebits = [];
        $movementsByVariant = [];
        $debitedLotIds = [];

        foreach ($lines as $line) {
            $variantId = $line['variant_id'];
            $scale = (int) ($line['quantity_scale'] ?? ($variants->get($variantId)?->quantity_scale ?? 0));
            $needed = BcMath::format($line['quantity'], $scale);
            $remainingNeed = $needed;
            $variantMoves = [];

            foreach ($lots->where('variant_id', $variantId) as $lot) {
                if (! BcMath::isPositive($remainingNeed)) {
                    break;
                }
                if (in_array($lot->id, $restrictedLotIds, true)) {
                    continue;
                }
                $restrictionState = $this->eligibility->restrictionState(
                    $lot,
                    $lot->restrictions_json,
                    false,
                    'sale',
                    $now,
                    null,
                    null,
                    $booth->event_id,
                    null,
                );
                if (! in_array($restrictionState, ['unrestricted', 'bounded'], true)) {
                    continue;
                }

                $onHand = BcMath::str((string) $lot->quantity_on_hand);
                if (! BcMath::isPositive($onHand)) {
                    continue;
                }

                // Subtract active holds on this booth lot
                $heldQty = '0';
                foreach ($holdRanges->where('lot_id', $lot->id) as $hr) {
                    $heldQty = BcMath::add($heldQty, (string) $hr->quantity, $scale);
                }
                $available = BcMath::sub($onHand, $heldQty, $scale);
                if (! BcMath::isPositive($available)) {
                    continue;
                }

                $take = BcMath::comp($available, $remainingNeed, $scale) >= 0 ? $remainingNeed : $available;
                $takeFormatted = BcMath::format($take, $scale);

                $postingMovements[] = [
                    'lot_id' => $lot->id,
                    'variant_id' => $lot->variant_id,
                    'unit_id' => $lot->unit_id,
                    'location_id' => $lot->location_id,
                    'condition' => 'USABLE',
                    'custody' => 'BOOTH',
                    'lot_code' => $lot->lot_code,
                    'quantity' => '-'.$takeFormatted,
                ];
                $variantMoves[] = [
                    'lot_id' => $lot->id,
                    'quantity' => $takeFormatted,
                    'custody' => 'BOOTH',
                ];
                $debitedLotIds[] = $lot->id;
                $remainingNeed = BcMath::sub($remainingNeed, $takeFormatted, $scale);
            }

            if (BcMath::isPositive($remainingNeed)) {
                throw BoothSupport::conflict('insufficient_booth_stock', 'Insufficient eligible booth custody stock for requested sale.');
            }

            $boothDebits[] = ['variant_id' => $variantId, 'quantity' => $needed];
            $movementsByVariant[$variantId] = $variantMoves;
        }

        $posting = $this->postingService->createPosting(
            $chapterId,
            'BOOTH_SALE',
            $saleId,
            $actorId,
            $postingMovements,
            "Booth sale {$reference}",
            $reference,
        );

        $debitedLotIds = array_values(array_unique($debitedLotIds));
        foreach ($debitedLotIds as $lotId) {
            $freshLot = InventoryLot::whereKey($lotId)->first();
            if ($freshLot) {
                $this->outbox->recordIntent('stage1.stock-lot.changed.v1', $chapterId, $freshLot->id, (int) $freshLot->stock_version, (int) $freshLot->material_version, committedAt: $now);
            }
        }

        return [
            'outcome' => 'ready',
            'sale_id' => $saleId,
            'booth_id' => $booth->id,
            'event_id' => $booth->event_id,
            'booth_debits' => $boothDebits,
            'stockroom_debit_count' => 0,
            'posting_id' => $posting->id,
            'movements_by_variant' => $movementsByVariant,
        ];
    }
}
