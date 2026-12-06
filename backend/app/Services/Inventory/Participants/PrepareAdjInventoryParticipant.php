<?php

declare(strict_types=1);

namespace App\Services\Inventory\Participants;

use App\Models\Adj;
use App\Models\AdjReplacementHandover;
use App\Models\Booth;
use App\Models\BoothSaleLine;
use App\Models\CatalogueLocation;
use App\Models\CatalogueVariant;
use App\Models\CustomerRelease;
use App\Models\CustomerReleaseMovement;
use App\Models\InventoryLot;
use App\Models\LotRestrictionAssignment;
use App\Models\StockHold;
use App\Models\StockHoldHistory;
use App\Models\StockHoldRange;
use App\Services\Delivery\AdjSupport;
use App\Services\Delivery\BoothSupport;
use App\Services\Inventory\InventoryReport;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Inventory\StockEligibilityEvaluator;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Private internal participant for posting an approved ADJ (participant_action: post_adjustment),
 * replacement handover (post_replacement), or quarantine disposition (dispose_quarantine).
 */
final class PrepareAdjInventoryParticipant
{
    public function __construct(
        private readonly PhysicalPostingService $postingService,
        private readonly StockViewQueryService $stockView,
        private readonly StockEligibilityEvaluator $eligibility,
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

        if ($adj->adj_kind === 'stockroom_count_variance') {
            return $this->postStockroomVariance($adj, $lines, $variantIds, $variants, $actorId, $now);
        }

        if (in_array($adj->adj_kind, AdjSupport::CLAIM_KINDS, true)) {
            return $this->postClaim($adj, $actorId, $now);
        }

        throw new RuntimeException("Unsupported ADJ kind: {$adj->adj_kind}");
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<string>  $variantIds
     * @return array<string, mixed>
     */
    private function postStockroomVariance(
        Adj $adj,
        array $lines,
        array $variantIds,
        $variants,
        string $actorId,
        CarbonInterface $now,
    ): array {
        $chapterId = $adj->chapter_id;
        $stockroomLocId = CatalogueLocation::where('chapter_id', $chapterId)
            ->where('kind', 'stockroom')
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');
        if (! $stockroomLocId) {
            throw BoothSupport::conflict('invalid_transition', 'Active stockroom location is required.');
        }

        $lots = InventoryLot::where('chapter_id', $chapterId)
            ->where('custody', 'STOCKROOM')
            ->where('condition', 'USABLE')
            ->whereIn('variant_id', $variantIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $observedAt = $now instanceof CarbonImmutable ? $now : CarbonImmutable::instance($now->toDateTime())->utc();
        $ranges = $this->stockView->loadLotRanges($lots, protectSales: true, lock: true, observedAt: $observedAt);

        $recountByLine = [];
        foreach ($adj->recount_json['lines'] ?? [] as $rl) {
            $recountByLine[(string) $rl['source_line_id']] = (string) $rl['recounted_quantity'];
        }

        $postingMovements = [];
        $changedLotIds = [];

        foreach ($lines as $line) {
            $vid = (string) $line['variant_id'];
            $variant = $variants->get($vid);
            $scale = (int) ($variant?->quantity_scale ?? 0);
            $expected = BcMath::format((string) $line['expected_quantity'], $scale);
            $counted = BcMath::format((string) ($recountByLine[$line['source_line_id']] ?? $line['counted_quantity']), $scale);
            $delta = BcMath::sub($counted, $expected, $scale);

            if (BcMath::comp($delta, '0', $scale) === 0) {
                continue;
            }

            $targetLot = ! empty($line['stock_lot_id']) ? $lots->firstWhere('id', $line['stock_lot_id']) : null;
            if (! $targetLot && BcMath::comp($delta, '0', $scale) < 0) {
                $targetLot = $lots->where('variant_id', $vid)->first();
            }

            if (BcMath::comp($delta, '0', $scale) < 0) {
                $remaining = substr($delta, 1);
                $candidates = $targetLot
                    ? collect([$targetLot])->merge($lots->where('variant_id', $vid)->where('id', '!=', $targetLot->id))
                    : $lots->where('variant_id', $vid);
                foreach ($candidates as $lot) {
                    if (! BcMath::isPositive($remaining)) {
                        break;
                    }
                    $proj = $this->stockView->getLotAvailability($lot, $observedAt, null, null, null, null, null, $ranges[$lot->id] ?? null);
                    $free = BcMath::str((string) ($proj['eligible_free_quantity'] ?? '0'));
                    if (! BcMath::isPositive($free)) {
                        continue;
                    }
                    $take = BcMath::comp($free, $remaining, $scale) >= 0 ? $remaining : $free;
                    $takeFmt = BcMath::format($take, $scale);
                    $postingMovements[] = [
                        'lot_id' => $lot->id,
                        'variant_id' => $lot->variant_id,
                        'unit_id' => $lot->unit_id,
                        'location_id' => $lot->location_id,
                        'condition' => 'USABLE',
                        'custody' => 'STOCKROOM',
                        'lot_code' => $lot->lot_code,
                        'quantity' => '-'.$takeFmt,
                    ];
                    $changedLotIds[] = $lot->id;
                    $remaining = BcMath::sub($remaining, $takeFmt, $scale);
                }
                if (BcMath::isPositive($remaining)) {
                    throw BoothSupport::conflict('invalid_transition', 'Insufficient unreserved, unheld stockroom stock for variance write-down.');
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
                        'custody' => 'STOCKROOM',
                        'lot_code' => $targetLot->lot_code,
                        'quantity' => $addFmt,
                    ];
                    $changedLotIds[] = $targetLot->id;
                } else {
                    $postingMovements[] = [
                        'variant_id' => $vid,
                        'unit_id' => $variant->unit_id,
                        'location_id' => $stockroomLocId,
                        'condition' => 'USABLE',
                        'custody' => 'STOCKROOM',
                        'custodian_user_id' => null,
                        'lot_code' => 'STKVAR#'.substr($adj->id, 0, 8),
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
                "Stockroom variance ADJ {$adj->reference_number}",
                $adj->reference_number,
            )
            : null;

        if ($posting) {
            foreach ($posting->movements as $mov) {
                $changedLotIds[] = $mov->lot_id;
            }
        }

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
            'movement_ids' => $posting ? $posting->movements->pluck('id')->all() : [],
            'followups' => [
                'replacement_pending' => false,
                'quarantine_pending' => false,
                'financial_pending' => false,
                'supplier_pending' => false,
            ],
            'quarantine_pending' => false,
            'rop_visibility_refreshed' => true,
            'rop_snapshots' => $ropSnapshots,
        ];
    }

    /** @return array<string, mixed> */
    private function postClaim(Adj $adj, string $actorId, CarbonInterface $now): array
    {
        $chapterId = $adj->chapter_id;
        $stockroomLocId = CatalogueLocation::where('chapter_id', $chapterId)
            ->where('kind', 'stockroom')
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');
        if (! $stockroomLocId) {
            throw BoothSupport::conflict('invalid_transition', 'Active stockroom location is required.');
        }

        $source = is_array($adj->source_json) ? $adj->source_json : [];
        $track = (string) ($source['source_track'] ?? '');
        $inspLines = array_values($adj->inspection_json['lines'] ?? []);
        if ($inspLines === []) {
            throw BoothSupport::conflict('invalid_transition', 'Inspection lines are required before posting claim ADJ.');
        }

        $srcMetaByLine = $this->loadClaimSourceLineProvenance($chapterId, $track, $source);
        $variantIds = array_values(array_unique(array_filter(array_column($srcMetaByLine, 'variant_id'))));
        sort($variantIds);
        $variants = CatalogueVariant::where('chapter_id', $chapterId)->whereIn('id', $variantIds)->get()->keyBy('id');

        $origLotIds = array_values(array_unique(array_filter(array_column($srcMetaByLine, 'orig_lot_id'))));
        sort($origLotIds);
        $origLots = $origLotIds === [] ? collect() : InventoryLot::where('chapter_id', $chapterId)
            ->whereIn('id', $origLotIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $postingMovements = [];
        $lotCopySpecs = [];
        $totalQuarantined = '0';
        $totalDefective = '0';

        foreach ($inspLines as $idx => $il) {
            $srcLineId = (string) $il['source_line_id'];
            $meta = $srcMetaByLine[$srcLineId] ?? null;
            if (! $meta) {
                throw BoothSupport::conflict('invalid_transition', "Unknown source line {$srcLineId} on ADJ.");
            }
            $vid = $meta['variant_id'];
            $variant = $variants->get($vid);
            $scale = (int) ($variant?->quantity_scale ?? 0);
            $origLot = $meta['orig_lot_id'] ? $origLots->get($meta['orig_lot_id']) : null;
            $baseCode = substr(($origLot?->lot_code ?: 'CLAIM'), 0, 24);

            $resalable = BcMath::format((string) $il['resalable_quantity'], $scale);
            $unsalable = BcMath::format((string) $il['unsalable_nondefective_quantity'], $scale);
            $defective = BcMath::format((string) $il['defective_quantity'], $scale);
            $quarantined = BcMath::add($unsalable, $defective, $scale);

            if (BcMath::isPositive($resalable)) {
                $rCode = "{$baseCode}#RTN-".substr($adj->id, 0, 8)."-{$idx}";
                $postingMovements[] = [
                    'variant_id' => $vid,
                    'unit_id' => $meta['unit_id'] ?? $variant->unit_id,
                    'location_id' => $origLot && strtoupper($origLot->custody) === 'STOCKROOM' ? $origLot->location_id : $stockroomLocId,
                    'condition' => 'USABLE',
                    'custody' => 'STOCKROOM',
                    'custodian_user_id' => null,
                    'lot_code' => $rCode,
                    'basis_segment_id' => $origLot?->basis_segment_id ?? $origLot?->id,
                    'quantity_scale' => $scale,
                    'source_type' => 'ADJ_CLAIM_RETURN',
                    'source_id' => $adj->id,
                    'source_reference' => $adj->reference_number,
                    'quantity' => $resalable,
                ];
                if ($origLot) {
                    $lotCopySpecs[$rCode] = ['src' => $origLot, 'allocatable' => (bool) $origLot->immediately_allocatable];
                }
            }

            if (BcMath::isPositive($quarantined)) {
                $totalQuarantined = BcMath::add($totalQuarantined, $quarantined, $scale);
                if (BcMath::isPositive($defective)) {
                    $totalDefective = BcMath::add($totalDefective, $defective, $scale);
                }
                $qCode = "{$baseCode}#Q-".substr($adj->id, 0, 8)."-{$idx}";
                $postingMovements[] = [
                    'variant_id' => $vid,
                    'unit_id' => $meta['unit_id'] ?? $variant->unit_id,
                    'location_id' => $stockroomLocId,
                    'condition' => 'QUARANTINE',
                    'custody' => 'STOCKROOM',
                    'custodian_user_id' => null,
                    'lot_code' => $qCode,
                    'basis_segment_id' => $origLot?->basis_segment_id ?? $origLot?->id,
                    'quantity_scale' => $scale,
                    'source_type' => 'ADJ_QUARANTINE',
                    'source_id' => $adj->id,
                    'source_reference' => $adj->reference_number,
                    'quantity' => $quarantined,
                ];
                if ($origLot) {
                    $lotCopySpecs[$qCode] = ['src' => $origLot, 'allocatable' => false];
                }
            }
        }

        $posting = $postingMovements !== []
            ? $this->postingService->createPosting(
                $chapterId,
                'ADJ_CLAIM',
                $adj->id,
                $actorId,
                $postingMovements,
                "Claim ADJ {$adj->reference_number}",
                $adj->reference_number,
            )
            : null;

        $changedLotIds = [];
        if ($posting) {
            $movLotIds = $posting->movements->pluck('lot_id')->unique()->values()->all();
            $createdLots = InventoryLot::where('chapter_id', $chapterId)
                ->whereIn('id', $movLotIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('lot_code');

            foreach ($lotCopySpecs as $lotCode => $spec) {
                /** @var InventoryLot|null $newLot */
                $newLot = $createdLots->get($lotCode);
                /** @var InventoryLot $srcLot */
                $srcLot = $spec['src'];
                if (! $newLot) {
                    continue;
                }
                $newLot->restrictions_json = $srcLot->restrictions_json;
                $newLot->restriction_state = $srcLot->restriction_state;
                $newLot->immediately_allocatable = $spec['allocatable'];
                $newLot->donor_name = $srcLot->donor_name;
                $newLot->source_kind = $srcLot->source_kind;
                $newLot->origin_source_id = $srcLot->origin_source_id;
                $newLot->origin_source_line_id = $srcLot->origin_source_line_id;
                $newLot->origin_source_reference = $srcLot->origin_source_reference;
                $newLot->save();

                foreach (LotRestrictionAssignment::where('lot_id', $srcLot->id)->get() as $lra) {
                    LotRestrictionAssignment::create([
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $chapterId,
                        'lot_id' => $newLot->id,
                        'restriction_type' => $lra->restriction_type,
                        'restriction_value' => $lra->restriction_value,
                        'notes' => $lra->notes,
                    ]);
                }
            }
            $changedLotIds = $movLotIds;
        }

        $ropSnapshots = $this->refreshRopSnapshots($chapterId, $variantIds, $now);
        foreach ($changedLotIds as $lid) {
            $fresh = InventoryLot::whereKey($lid)->first();
            if ($fresh) {
                $this->outbox->recordIntent('stage1.stock-lot.changed.v1', $chapterId, $fresh->id, (int) $fresh->stock_version, (int) $fresh->material_version, committedAt: $now);
            }
        }

        $supplierPending = $adj->adj_kind === 'claim_defective_replacement' && BcMath::isPositive($totalDefective);
        if ($supplierPending && Schema::hasTable('supplier_followups')) {
            $sfRows = DB::table('supplier_followups')
                ->where('chapter_id', $chapterId)
                ->where('adj_id', $adj->id)
                ->sharedLock()
                ->get(['status']);
            if ($sfRows->isNotEmpty()) {
                $supplierPending = $sfRows->contains(fn (object $r): bool => (string) ($r->status ?? '') !== 'resolved');
            }
        }

        $followups = [
            'replacement_pending' => in_array($adj->adj_kind, ['claim_even_exchange', 'claim_defective_replacement', 'claim_unequal_exchange'], true),
            'quarantine_pending' => BcMath::isPositive($totalQuarantined),
            'financial_pending' => in_array($adj->adj_kind, ['claim_return_refund', 'claim_unequal_exchange'], true),
            'supplier_pending' => $supplierPending,
        ];
        $anyPending = $followups['replacement_pending']
            || $followups['quarantine_pending']
            || $followups['financial_pending']
            || $followups['supplier_pending'];

        return [
            'outcome' => 'ready',
            'status' => $anyPending ? 'posted_pending_followup' : 'resolved',
            'posting_id' => $posting?->id,
            'movement_ids' => $posting ? $posting->movements->pluck('id')->all() : [],
            'followups' => $followups,
            'quarantine_pending' => $followups['quarantine_pending'],
            'rop_visibility_refreshed' => true,
            'rop_snapshots' => $ropSnapshots,
        ];
    }

    /** @return array<string, array{variant_id: string, unit_id: ?string, orig_lot_id: ?string}> */
    private function loadClaimSourceLineProvenance(string $chapterId, string $track, array $source): array
    {
        $out = [];
        if ($track === 'track1') {
            $releaseId = (string) ($source['customer_dr_id'] ?? '');
            $movements = CustomerReleaseMovement::where('chapter_id', $chapterId)
                ->where('release_id', $releaseId)
                ->orderBy('id')
                ->sharedLock()
                ->get();
            foreach ($movements as $m) {
                $origLotId = $m->intervals_json[0]['lot_id'] ?? null;
                $entry = ['variant_id' => $m->variant_id, 'unit_id' => $m->unit_id, 'orig_lot_id' => $origLotId];
                $out[$m->id] = $entry;

            }

            if ($movements->isEmpty()) {
                $release = CustomerRelease::where('chapter_id', $chapterId)->whereKey($releaseId)->sharedLock()->first();
                foreach ($release?->material_json['lines'] ?? [] as $line) {
                    $out[$line['so_line_id']] = [
                        'variant_id' => $line['variant_id'],
                        'unit_id' => $line['unit_id'] ?? null,
                        'orig_lot_id' => $line['intervals'][0]['lot_id'] ?? null,
                    ];
                }
            }

            return $out;
        }

        $saleId = (string) ($source['booth_sale_id'] ?? '');
        $saleLines = BoothSaleLine::where('chapter_id', $chapterId)
            ->where('booth_sale_id', $saleId)
            ->orderBy('id')
            ->sharedLock()
            ->get();
        foreach ($saleLines as $sl) {
            $origLotId = $sl->movements_json[0]['lot_id'] ?? null;
            $out[$sl->id] = ['variant_id' => $sl->variant_id, 'unit_id' => null, 'orig_lot_id' => $origLotId];
        }

        return $out;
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
                    throw BoothSupport::conflict('invalid_transition', 'Insufficient booth custody for variance write-down.');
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
                throw BoothSupport::conflict('invalid_transition', 'Insufficient booth custody for damaged stock transfer.');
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

    public function requireReplacementRange(
        InventoryLot $lot,
        string $segmentId,
        string $offset,
        string $quantity,
        CarbonInterface $at,
        array $ranges,
    ): void {
        $segment = collect($this->eligibility->segments($lot))->firstWhere('basis_segment_id', $segmentId);
        if ($segment === null || ! BcMath::intervalContains($segment['offset'], $segment['quantity'], $offset, $quantity)) {
            throw BoothSupport::conflict('invalid_transition', 'Replacement range is outside the selected basis segment.');
        }

        foreach ([$lot->restrictions_json, $segment['restrictions']] as $restriction) {
            $state = $this->eligibility->restrictionState($lot, $restriction, false, 'sale', $at);
            if (! in_array($state, ['unrestricted', 'bounded'], true)) {
                throw BoothSupport::conflict('invalid_transition', 'Replacement range is not sale-eligible under ADR 0004.');
            }
        }

        $projection = $this->stockView->getLotAvailability($lot, $at, 'sale', ranges: $ranges);
        foreach ($projection['free_intervals'] as $free) {
            if ($free['basis_segment_id'] === $segmentId
                && BcMath::intervalContains($free['offset_quantity'], $free['quantity'], $offset, $quantity)) {
                return;
            }
        }

        throw BoothSupport::conflict('stock_held', 'Replacement range is no longer free.');
    }

    /** @return array<string, mixed> */
    public function postReplacementHandover(
        Adj $adj,
        AdjReplacementHandover $handover,
        string $actorId,
        CarbonInterface $now,
    ): array {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('prepareAdjInventory requires an active outer transaction.');
        }

        $chapterId = $adj->chapter_id;
        $lines = array_values($handover->material_json['lines'] ?? []);
        if ($lines === []) {
            throw BoothSupport::conflict('invalid_transition', 'Replacement handover has no lines.');
        }

        $lotIds = array_values(array_unique(array_column($lines, 'stock_lot_id')));
        sort($lotIds);
        $variantIds = array_values(array_unique(array_column($lines, 'variant_id')));
        sort($variantIds);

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
        $variants = CatalogueVariant::where('chapter_id', $chapterId)->whereIn('id', $variantIds)->get()->keyBy('id');

        $observedAt = $now instanceof CarbonImmutable ? $now : CarbonImmutable::instance($now->toDateTime())->utc();
        $ranges = $this->stockView->loadLotRanges($lots->values(), protectSales: true, lock: true, observedAt: $observedAt);

        $postingMovements = [];
        foreach ($lines as $line) {
            $lotId = (string) $line['stock_lot_id'];
            $lot = $lots->get($lotId);
            if (! $lot || $lot->variant_id !== $line['variant_id']
                || strtoupper($lot->condition) !== 'USABLE'
                || strtoupper($lot->custody) !== 'STOCKROOM') {
                throw BoothSupport::conflict('invalid_transition', 'Replacement stock lot is not eligible USABLE STOCKROOM stock.');
            }
            $offset = (string) $line['offset_quantity'];
            $qty = (string) $line['quantity'];
            foreach ($activeHoldRanges->where('lot_id', $lot->id) as $hr) {
                if (BcMath::intervalsOverlap($offset, $qty, $hr->offset_quantity, $hr->quantity)) {
                    throw BoothSupport::conflict('stock_held', 'Target replacement interval is covered by an active stock hold.');
                }
            }

            $scale = (int) ($variants->get($lot->variant_id)?->quantity_scale ?? 0);
            $qtyFmt = BcMath::format($qty, $scale);
            $this->requireReplacementRange($lot, $line['basis_segment_id'], $offset, $qty, $observedAt, $ranges[$lot->id]);

            $postingMovements[] = [
                'lot_id' => $lot->id,
                'variant_id' => $lot->variant_id,
                'unit_id' => $lot->unit_id,
                'location_id' => $lot->location_id,
                'condition' => 'USABLE',
                'custody' => 'STOCKROOM',
                'lot_code' => $lot->lot_code,
                'quantity' => '-'.$qtyFmt,
            ];
        }

        $posting = $this->postingService->createPosting(
            $chapterId,
            'ADJ_REPLACEMENT',
            $handover->id,
            $actorId,
            $postingMovements,
            "Replacement handover ADJ {$adj->reference_number}",
            $adj->reference_number,
        );

        $ropSnapshots = $this->refreshRopSnapshots($chapterId, $variantIds, $now);
        foreach ($lotIds as $lid) {
            $fresh = InventoryLot::whereKey($lid)->first();
            if ($fresh) {
                $this->outbox->recordIntent('stage1.stock-lot.changed.v1', $chapterId, $fresh->id, (int) $fresh->stock_version, (int) $fresh->material_version, committedAt: $now);
            }
        }

        return [
            'outcome' => 'ready',
            'posting_id' => $posting->id,
            'movement_ids' => $posting->movements->pluck('id')->all(),
            'rop_visibility_refreshed' => true,
            'rop_snapshots' => $ropSnapshots,
        ];
    }

    /** @return array<string, mixed> */
    public function disposeQuarantine(
        Adj $adj,
        string $dispositionId,
        InventoryLot $quarantineLot,
        string $quantity,
        string $disposition,
        string $actorId,
        CarbonInterface $now,
    ): array {
        if (DB::transactionLevel() < 1) {
            throw new RuntimeException('prepareAdjInventory requires an active outer transaction.');
        }

        $chapterId = $adj->chapter_id;
        $lot = InventoryLot::where('chapter_id', $chapterId)->whereKey($quarantineLot->id)->lockForUpdate()->firstOrFail();
        $variant = CatalogueVariant::where('chapter_id', $chapterId)->whereKey($lot->variant_id)->first();
        $scale = (int) ($variant?->quantity_scale ?? 0);
        $qtyFmt = BcMath::format($quantity, $scale);

        if (strtoupper($lot->condition) !== 'QUARANTINE' || strtoupper($lot->custody) !== 'STOCKROOM') {
            throw BoothSupport::conflict('invalid_transition', 'Target stock lot is not in stockroom quarantine.');
        }
        if (BcMath::comp((string) $lot->quantity_on_hand, $qtyFmt, $scale) < 0) {
            throw BoothSupport::conflict('invalid_transition', 'Disposition quantity exceeds remaining quarantine lot balance.');
        }

        $movements = [[
            'lot_id' => $lot->id,
            'variant_id' => $lot->variant_id,
            'unit_id' => $lot->unit_id,
            'location_id' => $lot->location_id,
            'condition' => 'QUARANTINE',
            'custody' => 'STOCKROOM',
            'lot_code' => $lot->lot_code,
            'quantity' => '-'.$qtyFmt,
        ]];

        $clearLotCode = null;
        if ($disposition === 'cleared_to_usable') {
            $stockroomLocId = CatalogueLocation::where('chapter_id', $chapterId)
                ->where('kind', 'stockroom')
                ->where('is_active', true)
                ->orderBy('id')
                ->value('id') ?? $lot->location_id;
            $clearLotCode = substr(($lot->lot_code ?: 'Q'), 0, 24).'#CLR-'.substr($dispositionId, 0, 8);
            $movements[] = [
                'variant_id' => $lot->variant_id,
                'unit_id' => $lot->unit_id,
                'location_id' => $stockroomLocId,
                'condition' => 'USABLE',
                'custody' => 'STOCKROOM',
                'custodian_user_id' => null,
                'lot_code' => $clearLotCode,
                'basis_segment_id' => $lot->basis_segment_id ?? $lot->id,
                'quantity_scale' => $scale,
                'source_type' => 'ADJ_QUARANTINE_CLEAR',
                'source_id' => $dispositionId,
                'source_reference' => $adj->reference_number,
                'quantity' => $qtyFmt,
            ];
        }

        $posting = $this->postingService->createPosting(
            $chapterId,
            'ADJ_QUARANTINE_DISPOSITION',
            $dispositionId,
            $actorId,
            $movements,
            "Quarantine disposition ({$disposition}) ADJ {$adj->reference_number}",
            $adj->reference_number,
        );

        $changedLotIds = [$lot->id];
        if ($clearLotCode !== null) {
            $newLot = InventoryLot::where('chapter_id', $chapterId)->where('lot_code', $clearLotCode)->lockForUpdate()->first();
            if ($newLot) {
                $newLot->restrictions_json = $lot->restrictions_json;
                $newLot->restriction_state = $lot->restriction_state;
                $newLot->immediately_allocatable = $lot->restriction_state !== 'uninterpreted';
                $newLot->donor_name = $lot->donor_name;
                $newLot->source_kind = $lot->source_kind;
                $newLot->origin_source_id = $lot->origin_source_id;
                $newLot->origin_source_line_id = $lot->origin_source_line_id;
                $newLot->origin_source_reference = $lot->origin_source_reference;
                $newLot->save();

                foreach (LotRestrictionAssignment::where('lot_id', $lot->id)->get() as $lra) {
                    LotRestrictionAssignment::create([
                        'id' => (string) Str::uuid(),
                        'chapter_id' => $chapterId,
                        'lot_id' => $newLot->id,
                        'restriction_type' => $lra->restriction_type,
                        'restriction_value' => $lra->restriction_value,
                        'notes' => $lra->notes,
                    ]);
                }
                $changedLotIds[] = $newLot->id;
            }
        }

        $ropSnapshots = $this->refreshRopSnapshots($chapterId, [$lot->variant_id], $now);
        foreach (array_values(array_unique($changedLotIds)) as $lid) {
            $fresh = InventoryLot::whereKey($lid)->first();
            if ($fresh) {
                $this->outbox->recordIntent('stage1.stock-lot.changed.v1', $chapterId, $fresh->id, (int) $fresh->stock_version, (int) $fresh->material_version, committedAt: $now);
            }
        }

        $outboundMovement = $posting->movements->firstWhere('lot_id', $lot->id) ?? $posting->movements->first();

        return [
            'outcome' => 'ready',
            'posting_id' => $posting->id,
            'movement_id' => $outboundMovement?->id,
            'movement_ids' => $posting->movements->pluck('id')->all(),
            'rop_visibility_refreshed' => true,
            'rop_snapshots' => $ropSnapshots,
        ];
    }
}
