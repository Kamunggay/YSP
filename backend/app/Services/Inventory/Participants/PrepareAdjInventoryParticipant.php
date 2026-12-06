<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

use App\Models\Adj;
use App\Models\Booth;
use App\Models\CatalogueLocation;
use App\Models\CatalogueVariant;
use App\Models\InventoryLot;
use App\Models\LotRestrictionAssignment;
use App\Models\StockHold;
use App\Models\StockHoldHistory;
use App\Services\Delivery\BoothSupport;
use App\Services\Inventory\InventoryReport;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Private internal participant for posting an approved ADJ (participant_action: post_adjustment).
 * Stage 4B scope: booth_count_variance and booth_damage only; zero public HTTP routes.
 */
final class PrepareAdjInventoryParticipant
{
    public function __construct(
        private readonly PhysicalPostingService $postingService,
        private readonly StockViewQueryService $stockView,
        private readonly InventoryReport $inventoryReport,
        private readonly DomainNotificationOutboxService $outbox,
    ) {}

    /** @return array<string, mixed> */
    public function execute(
        Adj $adj,
        ?Booth $booth,
        string $actorId,
        CarbonInterface $now,
    ): array {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('prepareAdjInventory requires an active outer transaction.');
        }

        $chapterId = $adj->chapter_id;
        $lines = array_values($adj->lines_json ?? []);
        $variantIds = array_values(array_unique(array_filter(array_column($lines, 'variant_id'))));
        sort($variantIds);
        $variants = CatalogueVariant::where('chapter_id', $chapterId)->whereIn('id', $variantIds)->get()->keyBy('id');

        if ($adj->adj_kind === 'booth_count_variance') {
            return $this->postBoothVariance($adj, $booth, $lines, $variantIds, $variants, $actorId, $now);
        }

        if ($adj->adj_kind === 'booth_damage') {
            return $this->postBoothDamage($adj, $booth, $lines, $variantIds, $variants, $actorId, $now);
        }

        throw new RuntimeException("Unsupported ADJ kind in Stage 4B: {$adj->adj_kind}");
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<string>  $variantIds
     * @return array<string, mixed>
     */
    private function postBoothVariance(
        Adj $adj,
        ?Booth $booth,
        array $lines,
        array $variantIds,
        $variants,
        string $actorId,
        CarbonInterface $now,
    ): array {
        if (! $booth) {
            throw new RuntimeException('booth_count_variance requires linked booth.');
        }

        $chapterId = $adj->chapter_id;
        $boothLots = InventoryLot::where('chapter_id', $chapterId)
            ->where('location_id', $booth->location_id)
            ->where('custody', 'BOOTH')
            ->where('condition', 'USABLE')
            ->whereIn('variant_id', $variantIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $postingMovements = [];
        $changedLotIds = [];

        foreach ($lines as $line) {
            $vid = (string) $line['variant_id'];
            $variant = $variants->get($vid);
            $scale = (int) ($variant?->quantity_scale ?? 0);
            $expected = BcMath::format((string) $line['expected_quantity'], $scale);
            $counted = BcMath::format((string) $line['counted_quantity'], $scale);
            $delta = BcMath::sub($counted, $expected, $scale);

            if (BcMath::comp($delta, '0', $scale) === 0) {
                continue;
            }

            $targetLot = ! empty($line['stock_lot_id'])
                ? $boothLots->firstWhere('id', $line['stock_lot_id'])
                : null;
            if (! $targetLot) {
                $targetLot = $boothLots->where('variant_id', $vid)->first();
            }

            if (BcMath::comp($delta, '0', $scale) < 0) {
                $needed = substr($delta, 1);
                $remaining = $needed;
                $candidates = $targetLot
                    ? collect([$targetLot])->merge($boothLots->where('variant_id', $vid)->where('id', '!=', $targetLot->id))
                    : $boothLots->where('variant_id', $vid);
                foreach ($candidates as $lot) {
                    if (! BcMath::isPositive($remaining)) {
                        break;
                    }
                    $onHand = BcMath::str((string) $lot->quantity_on_hand);
                    if (! BcMath::isPositive($onHand)) {
                        continue;
                    }
                    $take = BcMath::comp($onHand, $remaining, $scale) >= 0 ? $remaining : $onHand;
                    $takeFmt = BcMath::format($take, $scale);
                    $postingMovements[] = [
                        'lot_id' => $lot->id,
                        'variant_id' => $lot->variant_id,
                        'unit_id' => $lot->unit_id,
                        'location_id' => $lot->location_id,
                        'condition' => 'USABLE',
                        'custody' => 'BOOTH',
                        'lot_code' => $lot->lot_code,
                        'quantity' => '-'.$takeFmt,
                    ];
                    $changedLotIds[] = $lot->id;
                    $remaining = BcMath::sub($remaining, $takeFmt, $scale);
                }
                if (BcMath::isPositive($remaining)) {
                    throw BoothSupport::conflict('insufficient_booth_stock', 'Insufficient booth custody for variance write-down.');
                }
            } else {
                $addFmt = BcMath::format($delta, $scale);
                if ($targetLot) {
                    $postingMovements[] = [
                        'lot_id' => $targetLot->id,
                        'variant_id' => $targetLot->variant_id,
                        'unit_id' => $targetLot->unit_id,
                        'location_id' => $targetLot->location_id,
                        'condition' => 'USABLE',
                        'custody' => 'BOOTH',
                        'lot_code' => $targetLot->lot_code,
                        'quantity' => $addFmt,
                    ];
                    $changedLotIds[] = $targetLot->id;
                } else {
                    $postingMovements[] = [
                        'variant_id' => $vid,
                        'unit_id' => $variant->unit_id,
                        'location_id' => $booth->location_id,
                        'condition' => 'USABLE',
                        'custody' => 'BOOTH',
                        'custodian_user_id' => $booth->custodian_id,
                        'lot_code' => 'VAR#'.substr($adj->id, 0, 8),
                        'quantity_scale' => $scale,
                        'source_type' => 'ADJ_VARIANCE',
                        'source_id' => $adj->id,
                        'source_reference' => $adj->reference_number,
                        'quantity' => $addFmt,
                    ];
                }
            }
        }

        $posting = $postingMovements !== []
            ? $this->postingService->createPosting(
                $chapterId,
                'ADJ_VARIANCE',
                $adj->id,
                $actorId,
                $postingMovements,
                "Booth variance ADJ {$adj->reference_number}",
                $adj->reference_number,
            )
            : null;

        $movementIds = $posting ? $posting->movements->pluck('id')->all() : [];
        $ropSnapshots = $this->refreshRopSnapshots($chapterId, $variantIds, $now);

        foreach (array_values(array_unique($changedLotIds)) as $lid) {
            $fresh = InventoryLot::whereKey($lid)->first();
            if ($fresh) {
                $this->outbox->recordIntent('stage1.stock-lot.changed.v1', $chapterId, $fresh->id, (int) $fresh->stock_version, (int) $fresh->material_version, committedAt: $now);
            }
        }

        return [
            'outcome' => 'ready',
            'status' => 'resolved',
            'posting_id' => $posting?->id,
            'movement_ids' => $movementIds,
            'quarantine_pending' => false,
            'rop_visibility_refreshed' => true,
            'rop_snapshots' => $ropSnapshots,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<string>  $variantIds
     * @return array<string, mixed>
     */
    private function postBoothDamage(
        Adj $adj,
        ?Booth $booth,
        array $lines,
        array $variantIds,
        $variants,
        string $actorId,
        CarbonInterface $now,
    ): array {
        if (! $booth) {
            throw new RuntimeException('booth_damage requires linked booth.');
        }

        $chapterId = $adj->chapter_id;

        // Release temporary damage hold created at closing count.
        $holdId = $adj->followups_json['_damage_hold_id'] ?? null;
        if (is_string($holdId) && $holdId !== '') {
            $hold = StockHold::where('chapter_id', $chapterId)->whereKey($holdId)->lockForUpdate()->first();
            if ($hold && $hold->status === 'active') {
                $hold->status = 'cleared';
                $hold->cleared_by_user_id = $actorId;
                $hold->cleared_at = $now;
                $hold->version += 1;
                $hold->save();
                StockHoldHistory::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $chapterId,
                    'hold_id' => $hold->id,
                    'version' => (int) $hold->version,
                    'material_version' => (int) $hold->material_version,
                    'event_type' => 'cleared',
                    'actor_user_id' => $actorId,
                    'snapshot_json' => ['hold_id' => $hold->id, 'adj_id' => $adj->id],
                    'created_at' => $now,
                ]);
            }
        }

        $boothLots = InventoryLot::where('chapter_id', $chapterId)
            ->where('location_id', $booth->location_id)
            ->where('custody', 'BOOTH')
            ->where('condition', 'USABLE')
            ->whereIn('variant_id', $variantIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $stockroomLocId = CatalogueLocation::where('chapter_id', $chapterId)
            ->where('kind', 'stockroom')
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id') ?? $booth->location_id;

        InventoryLot::where('chapter_id', $chapterId)
            ->where('location_id', $stockroomLocId)
            ->where('custody', 'STOCKROOM')
            ->where('condition', 'QUARANTINE')
            ->whereIn('variant_id', $variantIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $postingMovements = [];
        $debitedLotIds = [];
        $quarantineMetadata = [];
        $totalDamaged = '0';

        foreach ($lines as $line) {
            $vid = (string) $line['variant_id'];
            $variant = $variants->get($vid);
            $scale = (int) ($variant?->quantity_scale ?? 0);
            $expected = BcMath::format((string) $line['expected_quantity'], $scale);
            $counted = BcMath::format((string) $line['counted_quantity'], $scale);
            $damageQty = BcMath::sub($expected, $counted, $scale);

            if (! BcMath::isPositive($damageQty)) {
                continue;
            }
            $totalDamaged = BcMath::add($totalDamaged, $damageQty, $scale);

            $remaining = $damageQty;
            $preferred = ! empty($line['stock_lot_id']) ? $boothLots->firstWhere('id', $line['stock_lot_id']) : null;
            $candidates = $preferred
                ? collect([$preferred])->merge($boothLots->where('variant_id', $vid)->where('id', '!=', $preferred->id))
                : $boothLots->where('variant_id', $vid);

            foreach ($candidates as $lot) {
                if (! BcMath::isPositive($remaining)) {
                    break;
                }
                $onHand = BcMath::str((string) $lot->quantity_on_hand);
                if (! BcMath::isPositive($onHand)) {
                    continue;
                }
                $take = BcMath::comp($onHand, $remaining, $scale) >= 0 ? $remaining : $onHand;
                $takeFmt = BcMath::format($take, $scale);
                $qCode = substr($lot->lot_code ?: 'DEFAULT', 0, 32).'#DMG-'.substr($adj->id, 0, 8);

                $postingMovements[] = [
                    'lot_id' => $lot->id,
                    'variant_id' => $lot->variant_id,
                    'unit_id' => $lot->unit_id,
                    'location_id' => $lot->location_id,
                    'condition' => 'USABLE',
                    'custody' => 'BOOTH',
                    'lot_code' => $lot->lot_code,
                    'quantity' => '-'.$takeFmt,
                ];
                $postingMovements[] = [
                    'variant_id' => $lot->variant_id,
                    'unit_id' => $lot->unit_id,
                    'location_id' => $stockroomLocId,
                    'condition' => 'QUARANTINE',
                    'custody' => 'STOCKROOM',
                    'custodian_user_id' => null,
                    'lot_code' => $qCode,
                    'basis_segment_id' => $lot->basis_segment_id ?? $lot->id,
                    'quantity_scale' => $scale,
                    'source_type' => 'ADJ_DAMAGE',
                    'source_id' => $adj->id,
                    'source_reference' => $adj->reference_number,
                    'quantity' => $takeFmt,
                ];
                $debitedLotIds[] = $lot->id;
                $quarantineMetadata[$qCode] = $lot;
                $remaining = BcMath::sub($remaining, $takeFmt, $scale);
            }

            if (BcMath::isPositive($remaining)) {
                throw BoothSupport::conflict('insufficient_booth_stock', 'Insufficient booth custody for damaged stock transfer.');
            }
        }

        $posting = $postingMovements !== []
            ? $this->postingService->createPosting(
                $chapterId,
                'ADJ_DAMAGE',
                $adj->id,
                $actorId,
                $postingMovements,
                "Booth damage ADJ {$adj->reference_number}",
                $adj->reference_number,
            )
            : null;

        $qLots = $quarantineMetadata === [] ? collect() : InventoryLot::where('chapter_id', $chapterId)
            ->where('location_id', $stockroomLocId)
            ->where('custody', 'STOCKROOM')
            ->where('condition', 'QUARANTINE')
            ->whereIn('lot_code', array_keys($quarantineMetadata))
            ->lockForUpdate()
            ->get()
            ->keyBy('lot_code');

        $changedLotIds = $debitedLotIds;
        foreach ($quarantineMetadata as $qCode => $srcLot) {
            /** @var InventoryLot|null $qLot */
            $qLot = $qLots->get($qCode);
            if ($qLot) {
                $qLot->restrictions_json = $srcLot->restrictions_json;
                $qLot->restriction_state = $srcLot->restriction_state;
                $qLot->immediately_allocatable = false;
                $qLot->donor_name = $srcLot->donor_name;
                $qLot->source_kind = $srcLot->source_kind;
                $qLot->origin_source_id = $srcLot->origin_source_id;
                $qLot->origin_source_line_id = $srcLot->origin_source_line_id;
                $qLot->origin_source_reference = $srcLot->origin_source_reference;
                $qLot->save();

                foreach (LotRestrictionAssignment::where('lot_id', $srcLot->id)->get() as $lra) {
                    LotRestrictionAssignment::create([
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $chapterId,
                        'lot_id' => $qLot->id,
                        'restriction_type' => $lra->restriction_type,
                        'restriction_value' => $lra->restriction_value,
                        'notes' => $lra->notes,
                    ]);
                }
                $changedLotIds[] = $qLot->id;
            }
        }

        $ropSnapshots = $this->refreshRopSnapshots($chapterId, $variantIds, $now);
        foreach (array_values(array_unique($changedLotIds)) as $lid) {
            $fresh = InventoryLot::whereKey($lid)->first();
            if ($fresh) {
                $this->outbox->recordIntent('stage1.stock-lot.changed.v1', $chapterId, $fresh->id, (int) $fresh->stock_version, (int) $fresh->material_version, committedAt: $now);
            }
        }

        $hasQuarantine = BcMath::isPositive($totalDamaged);

        return [
            'outcome' => 'ready',
            'status' => $hasQuarantine ? 'posted_pending_followup' : 'resolved',
            'posting_id' => $posting?->id,
            'movement_ids' => $posting ? $posting->movements->pluck('id')->all() : [],
            'quarantine_pending' => $hasQuarantine,
            'rop_visibility_refreshed' => true,
            'rop_snapshots' => $ropSnapshots,
        ];
    }

    /**
     * @param  list<string>  $variantIds
     * @return list<array<string, mixed>>
     */
    private function refreshRopSnapshots(string $chapterId, array $variantIds, CarbonInterface $now): array
    {
        if ($variantIds === []) {
            return [];
        }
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
