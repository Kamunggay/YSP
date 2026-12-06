<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\Booth;
use App\Models\CatalogueLocation;
use App\Models\CatalogueVariant;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\PolicyRecord;
use App\Models\RfReservationAllocation;
use App\Models\SoReservationLotInterval;
use App\Models\StockHoldRange;
use App\Services\Authority\ChapterAuthority;
use App\Services\Shared\BcMath;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared Stage 4A custody projection separating stockroom and booth balances by location and
 * variant, preserving held, damaged, quarantined, unexplained, and event-restricted quantities.
 */
final class BoothCustodyQueryService
{
    private const ACTIVE_BOOTH_SELLING_STATUSES = [
        'checked_out',
        'trading',
    ];

    public function __construct(
        private readonly StockViewQueryService $stockViews,
        private readonly StockEligibilityEvaluator $eligibility,
        private readonly InventoryPolicyResolver $policies,
    ) {}

    /**
     * Project separate stockroom and booth custody balances per (location_id, variant_id).
     *
     * @return list<array<string, mixed>>
     */
    public function projectLocationBalances(
        string $chapterId,
        ?string $variantId = null,
        ?string $locationId = null,
        bool $lock = false,
    ): array {
        $locations = CatalogueLocation::where('chapter_id', $chapterId)
            ->when($locationId !== null, fn ($q) => $q->whereKey($locationId))
            ->when($lock, fn ($q) => $q->sharedLock())
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $boothsByLocation = Schema::hasTable('booths')
            ? Booth::where('chapter_id', $chapterId)
                ->when($locationId !== null, fn ($q) => $q->where('location_id', $locationId))
                ->when($lock, fn ($q) => $q->sharedLock())
                ->orderBy('id')
                ->get()
                ->keyBy('location_id')
            : collect();

        $variants = CatalogueVariant::where('chapter_id', $chapterId)
            ->when($variantId !== null, fn ($q) => $q->whereKey($variantId))
            ->with(['item', 'unit'])
            ->when($lock, fn ($q) => $q->sharedLock())
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $lots = InventoryLot::where('chapter_id', $chapterId)
            ->when($variantId !== null, fn ($q) => $q->where('variant_id', $variantId))
            ->when($locationId !== null, fn ($q) => $q->where('location_id', $locationId))
            ->withExists('restrictions')
            ->when($lock, fn ($q) => $q->sharedLock())
            ->orderBy('id')
            ->get();

        $stockroomLots = $lots->filter(
            fn (InventoryLot $lot): bool => strtoupper($lot->custody) === 'STOCKROOM' && strtoupper($lot->condition) === 'USABLE'
        )->values();
        $boothLots = $lots->filter(
            fn (InventoryLot $lot): bool => strtoupper($lot->custody) === 'BOOTH'
        )->values();

        $now = CarbonImmutable::now('UTC');
        $eventIdsByLot = $boothLots
            ->mapWithKeys(fn (InventoryLot $lot): array => [$lot->id => $boothsByLocation->get($lot->location_id)?->event_id])
            ->all();

        $stockRanges = $this->stockViews->loadLotRanges($stockroomLots, lock: $lock);
        $boothRanges = $this->stockViews->loadBoothLotRanges($boothLots, lock: $lock, at: $now, eventIdsByLot: $eventIdsByLot);
        $holdsByLot = $this->loadActiveHoldTotals($chapterId, $lots->pluck('id')->all(), $lock);
        $rfResByLot = $this->loadActiveRfReservedByLot($chapterId, $lots->pluck('id')->all(), $lock);
        $soResByLot = $this->loadActiveSoReservedByLot($chapterId, $lots->pluck('id')->all(), $lock);
        $movementTotals = $this->loadPostedBoothMovements($chapterId, $variantId, $locationId, $locations, $boothsByLocation, $lock);
        $unexplained = $this->loadUnexplainedShortages($chapterId, $boothsByLocation, $variantId, $lock);

        $buckets = [];

        $initBucket = function (string $locId, string $varId) use (&$buckets, $chapterId, $locations, $boothsByLocation, $variants): array {
            $key = $locId.'|'.$varId;
            if (! isset($buckets[$key])) {
                $loc = $locations->get($locId);
                $booth = $boothsByLocation->get($locId);
                $variant = $variants->get($varId);
                $scale = (int) ($variant?->quantity_scale ?? 0);

                $buckets[$key] = [
                    'chapter_id' => $chapterId,
                    'location_id' => $locId,
                    'location_code' => $loc?->code,
                    'location_name' => $loc?->name,
                    'location_kind' => $loc?->kind ?? ($booth ? 'booth' : 'stockroom'),
                    'booth_id' => $booth?->id,
                    'booth_status' => $booth?->status,
                    'event_id' => $booth?->event_id,
                    'variant_id' => $varId,
                    'sku' => (string) ($variant?->code ?? $variant?->sku ?? ''),
                    'variant_name' => (string) ($variant?->label ?? $variant?->name ?? $variant?->item?->name ?? ''),
                    'quantity_scale' => $scale,
                    'stockroom_usable' => '0',
                    'stockroom_available_to_allocate' => '0',
                    'stockroom_rf_reserved' => '0',
                    'stockroom_so_reserved' => '0',
                    'stockroom_active_holds' => '0',
                    'stockroom_quarantined_rejected' => '0',
                    'booth_usable_custody' => '0',
                    'booth_eligible_for_sale' => '0',
                    'booth_active_holds' => '0',
                    'booth_pending_return_reserved' => '0',
                    'booth_restricted_ineligible' => '0',
                    'booth_damaged_custody' => '0',
                    'booth_unexplained_shortage' => '0',
                    'booth_total_custody' => '0',
                    'posted_checkout_quantity' => '0',
                    'posted_sales_quantity' => '0',
                    'posted_return_quantity' => '0',
                ];
            }

            return $buckets[$key];
        };

        foreach ($lots as $lot) {
            $initBucket($lot->location_id, $lot->variant_id);
            $key = $lot->location_id.'|'.$lot->variant_id;
            $qty = BcMath::str($lot->quantity_on_hand);
            $cond = strtoupper($lot->condition);
            $cust = strtoupper($lot->custody);
            $held = $holdsByLot[$lot->id] ?? '0';

            if ($cust === 'STOCKROOM') {
                if ($cond === 'USABLE') {
                    $buckets[$key]['stockroom_usable'] = BcMath::add($buckets[$key]['stockroom_usable'], $qty);
                    $proj = $this->stockViews->getLotAvailability($lot, $now, null, ranges: $stockRanges[$lot->id] ?? null);
                    $buckets[$key]['stockroom_available_to_allocate'] = BcMath::add(
                        $buckets[$key]['stockroom_available_to_allocate'],
                        $proj['eligible_free_quantity'],
                    );
                    $buckets[$key]['stockroom_active_holds'] = BcMath::add($buckets[$key]['stockroom_active_holds'], $held);
                    $buckets[$key]['stockroom_rf_reserved'] = BcMath::add(
                        $buckets[$key]['stockroom_rf_reserved'],
                        $rfResByLot[$lot->id] ?? '0',
                    );
                    $buckets[$key]['stockroom_so_reserved'] = BcMath::add(
                        $buckets[$key]['stockroom_so_reserved'],
                        $soResByLot[$lot->id] ?? '0',
                    );
                } else {
                    $buckets[$key]['stockroom_quarantined_rejected'] = BcMath::add(
                        $buckets[$key]['stockroom_quarantined_rejected'],
                        $qty,
                    );
                }
            } elseif ($cust === 'BOOTH') {
                if ($cond === 'USABLE') {
                    $buckets[$key]['booth_usable_custody'] = BcMath::add($buckets[$key]['booth_usable_custody'], $qty);
                    $buckets[$key]['booth_active_holds'] = BcMath::add($buckets[$key]['booth_active_holds'], $held);

                    $booth = $boothsByLocation->get($lot->location_id);
                    $lr = $boothRanges[$lot->id] ?? ['consumed' => [], 'holds' => [], 'pending_returns' => []];
                    $pendingReturn = BcMath::intervalUnionLength($lr['pending_returns']);
                    $buckets[$key]['booth_pending_return_reserved'] = BcMath::add(
                        $buckets[$key]['booth_pending_return_reserved'],
                        $pendingReturn,
                    );

                    if ($booth !== null) {
                        $proj = $this->eligibility->projectBoothLot(
                            $lot,
                            $lr['consumed'],
                            $lr['holds'],
                            $lr['pending_returns'],
                            (bool) ($lot->restrictions_exists ?? false),
                            $now,
                            (string) $booth->event_id,
                        );
                        $eligible = BcMath::min($qty, $proj['eligible_free_quantity']);
                        $buckets[$key]['booth_eligible_for_sale'] = BcMath::add($buckets[$key]['booth_eligible_for_sale'], $eligible);
                        $restricted = BcMath::add(
                            $proj['ineligible_restricted_quantity'],
                            $proj['uninterpreted_restricted_quantity'],
                        );
                        $buckets[$key]['booth_restricted_ineligible'] = BcMath::add($buckets[$key]['booth_restricted_ineligible'], $restricted);
                    }
                } else {
                    $buckets[$key]['booth_damaged_custody'] = BcMath::add($buckets[$key]['booth_damaged_custody'], $qty);
                }
            }
        }

        foreach ($movementTotals as $key => $moves) {
            [$locId, $varId] = explode('|', $key, 2);
            $initBucket($locId, $varId);
            $buckets[$key]['posted_checkout_quantity'] = $moves['BOOTH_CHECKOUT'] ?? '0';
            $buckets[$key]['posted_sales_quantity'] = $moves['BOOTH_SALE'] ?? '0';
            $buckets[$key]['posted_return_quantity'] = $moves['BOOTH_RETURN'] ?? '0';
        }

        foreach ($unexplained as $key => $shortQty) {
            [$locId, $varId] = explode('|', $key, 2);
            $initBucket($locId, $varId);
            $buckets[$key]['booth_unexplained_shortage'] = BcMath::add($buckets[$key]['booth_unexplained_shortage'], $shortQty);
        }

        $quantityKeys = [
            'stockroom_usable',
            'stockroom_available_to_allocate',
            'stockroom_rf_reserved',
            'stockroom_so_reserved',
            'stockroom_active_holds',
            'stockroom_quarantined_rejected',
            'booth_usable_custody',
            'booth_eligible_for_sale',
            'booth_active_holds',
            'booth_pending_return_reserved',
            'booth_restricted_ineligible',
            'booth_damaged_custody',
            'booth_unexplained_shortage',
            'posted_checkout_quantity',
            'posted_sales_quantity',
            'posted_return_quantity',
        ];

        $out = [];
        foreach ($buckets as $row) {
            $row['booth_total_custody'] = BcMath::add(
                BcMath::add($row['booth_usable_custody'], $row['booth_damaged_custody']),
                $row['booth_unexplained_shortage'],
            );
            $scale = (int) $row['quantity_scale'];
            foreach ([...$quantityKeys, 'booth_total_custody'] as $qKey) {
                $row[$qKey] = BcMath::format($row[$qKey], $scale);
            }
            $out[] = $row;
        }

        usort($out, fn (array $a, array $b) => [
            (string) $a['location_id'],
            mb_strtolower((string) $a['sku']),
            (string) $a['variant_id'],
        ] <=> [
            (string) $b['location_id'],
            mb_strtolower((string) $b['sku']),
            (string) $b['variant_id'],
        ]);

        return $out;
    }

    /**
     * Project eligible sellable variants for one authorized Booth using exact scales,
     * active holds, pending returns, restriction rules, and Finance-approved event prices.
     *
     * @return array{
     *   candidates: list<array<string, mixed>>,
     *   excluded_variant_ids: list<string>,
     *   price_snapshot: array<string, string>
     * }
     */
    public function projectBoothEligibleStock(
        ChapterAuthority $authority,
        Booth $booth,
        CarbonImmutable $at,
        bool $lock = true,
    ): array {
        $chapterId = $authority->chapter->id;
        if (! in_array($booth->status, self::ACTIVE_BOOTH_SELLING_STATUSES, true)
            || ! $booth->isDualApprovedAtCurrentVersion()
            || ! $this->isEventActiveOrPlanned($chapterId, $booth->event_id, $lock)) {
            return [
                'candidates' => [],
                'excluded_variant_ids' => [],
                'price_snapshot' => [],
            ];
        }

        $policies = $this->policies->lockChapterPolicies($authority, [
            'quantity_scale',
            'booth_policy',
            'price',
        ]);
        $allowEventOverride = $this->allowEventPriceOverride($policies, $at);
        $approvedPrices = $this->approvedBoothPrices($authority, $booth, $policies, $allowEventOverride, $at);

        $lotsQuery = InventoryLot::where('chapter_id', $chapterId)
            ->where('location_id', $booth->location_id)
            ->where('custody', 'BOOTH')
            ->where('condition', 'USABLE')
            ->withExists('restrictions')
            ->orderBy('id');
        if (Schema::hasColumn('inventory_lots', 'booth_id')) {
            $lotsQuery->where(fn ($q) => $q->whereNull('booth_id')->orWhere('booth_id', $booth->id));
        }
        $lots = $lotsQuery->when($lock, fn ($q) => $q->sharedLock())->get();

        if ($lots->isEmpty()) {
            return [
                'candidates' => [],
                'excluded_variant_ids' => [],
                'price_snapshot' => $approvedPrices,
            ];
        }

        $variantIds = $lots->pluck('variant_id')->unique()->values()->all();
        $variants = CatalogueVariant::where('chapter_id', $chapterId)
            ->whereIn('id', $variantIds)
            ->with(['item', 'unit'])
            ->when($lock, fn ($q) => $q->sharedLock())
            ->get()
            ->keyBy('id');

        $eventIdsByLot = $lots->mapWithKeys(fn (InventoryLot $lot): array => [$lot->id => (string) $booth->event_id])->all();
        $ranges = $this->stockViews->loadBoothLotRanges($lots, lock: $lock, at: $at, eventIdsByLot: $eventIdsByLot);

        $eligibleByVariant = [];
        $excluded = [];
        foreach ($lots as $lot) {
            /** @var CatalogueVariant|null $variant */
            $variant = $variants->get($lot->variant_id);
            if (! $this->isVariantAndUnitActive($variant)) {
                $excluded[$lot->variant_id] = true;

                continue;
            }
            if (! isset($approvedPrices[$variant->id])) {
                $excluded[$variant->id] = true;

                continue;
            }

            $lr = $ranges[$lot->id] ?? ['consumed' => [], 'holds' => [], 'pending_returns' => []];
            $proj = $this->eligibility->projectBoothLot(
                $lot,
                $lr['consumed'],
                $lr['holds'],
                $lr['pending_returns'],
                (bool) ($lot->restrictions_exists ?? false),
                $at,
                $booth->event_id,
            );
            $lotEligible = BcMath::min(BcMath::str($lot->quantity_on_hand), $proj['eligible_free_quantity']);
            if (! BcMath::isPositive($lotEligible)) {
                continue;
            }

            $eligibleByVariant[$variant->id] = BcMath::add(
                $eligibleByVariant[$variant->id] ?? '0',
                $lotEligible,
            );
        }

        $candidates = [];
        foreach ($eligibleByVariant as $varId => $rawQty) {
            if (! BcMath::isPositive($rawQty)) {
                continue;
            }
            /** @var CatalogueVariant $variant */
            $variant = $variants->get($varId);
            $scale = $this->resolveVariantScale($authority, $policies, $variant);
            if ($scale === null) {
                $excluded[$varId] = true;

                continue;
            }
            $formattedQty = BcMath::format($rawQty, $scale);
            if (! BcMath::isPositive($formattedQty)) {
                continue;
            }
            $sku = trim((string) ($variant->code ?? $variant->sku ?? ''));
            $name = trim((string) ($variant->label ?? $variant->name ?? $variant->item?->name ?? ''));
            if ($sku === '' || $name === '') {
                continue;
            }

            $candidates[] = [
                'variant_id' => $variant->id,
                'sku' => mb_substr($sku, 0, 120),
                'name' => mb_substr($name, 0, 250),
                'quantity_scale' => $scale,
                'eligible_quantity' => $formattedQty,
                'event_unit_price_php' => $approvedPrices[$variant->id],
            ];
        }

        return [
            'candidates' => $candidates,
            'excluded_variant_ids' => array_values(array_keys($excluded)),
            'price_snapshot' => $approvedPrices,
        ];
    }

    private function isEventActiveOrPlanned(string $chapterId, string $eventId, bool $lock): bool
    {
        if (! Schema::hasTable('chapter_events')) {
            return true;
        }

        $query = DB::table('chapter_events')
            ->where('chapter_id', $chapterId)
            ->where('id', $eventId);
        if ($lock) {
            $query->lock('for share');
        }
        $event = $query->first(['status']);
        if (! $event) {
            return false;
        }

        return in_array((string) $event->status, ['planned', 'active'], true);
    }

    /** @param Collection<int, PolicyRecord> $policies */
    private function allowEventPriceOverride(Collection $policies, CarbonImmutable $at): bool
    {
        $matching = $policies->where('policy_code', 'booth_policy')->sortByDesc('policy_version')->values();

        foreach ($matching as $policy) {
            if (ChapterAuthority::policyState($policy, 'FINANCE', 'BoothPolicyValue', null, $at) === 'effective') {
                return ($policy->rules_json['allow_event_price_override'] ?? false) === true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, PolicyRecord>  $policies
     * @return array<string, string>
     */
    private function approvedBoothPrices(
        ChapterAuthority $authority,
        Booth $booth,
        Collection $policies,
        bool $allowEventOverride,
        CarbonImmutable $at,
    ): array {
        $prices = [];
        foreach (is_array($booth->prices_json) ? $booth->prices_json : [] as $entry) {
            if (! is_array($entry) || ! isset($entry['variant_id'], $entry['price_php'], $entry['source'])) {
                continue;
            }
            $variantId = (string) $entry['variant_id'];
            $source = (string) $entry['source'];
            $ref = $entry['approval_reference'] ?? null;
            if (! in_array($source, ['catalogue_price', 'event_override'], true)) {
                continue;
            }
            if ($source === 'event_override' && (! $allowEventOverride || ! is_string($ref) || trim($ref) === '' || mb_strlen($ref) > 120)) {
                continue;
            }
            if ($ref !== null && (! is_string($ref) || trim($ref) === '' || mb_strlen($ref) > 120)) {
                continue;
            }

            try {
                $amount = BigDecimal::of((string) $entry['price_php'])->toScale(2, RoundingMode::HalfUp);
            } catch (\Throwable) {
                continue;
            }
            if ($amount->compareTo('0.00') <= 0) {
                continue;
            }
            if ($source === 'catalogue_price' && ! $this->hasCompatibleCataloguePricePolicy($policies, $variantId, $amount, $at)) {
                continue;
            }

            $prices[$variantId] = (string) $amount;
        }

        return $prices;
    }

    /** @param Collection<int, PolicyRecord> $policies */
    private function hasCompatibleCataloguePricePolicy(
        Collection $policies,
        string $variantId,
        BigDecimal $entryPrice,
        CarbonImmutable $at,
    ): bool {
        $forVariant = $policies->where('policy_code', 'price')
            ->filter(fn (PolicyRecord $p): bool => ($p->setupEvidence()['subject_id'] ?? null) === $variantId)
            ->sortByDesc('policy_version')
            ->values();

        foreach ($forVariant as $policy) {
            if (ChapterAuthority::policyState($policy, 'FINANCE', 'CataloguePricePolicyValue', $variantId, $at) !== 'effective') {
                continue;
            }
            if (($policy->rules_json['currency'] ?? null) !== 'PHP') {
                return false;
            }
            $policyAmount = $policy->rules_json['amount'] ?? null;
            if ($policyAmount === null || (is_string($policyAmount) && trim($policyAmount) === '')) {
                return false;
            }

            try {
                return BigDecimal::of((string) $policyAmount)->toScale(2, RoundingMode::HalfUp)->compareTo($entryPrice) === 0;
            } catch (\Throwable) {
                return false;
            }
        }

        return false;
    }

    /** @param Collection<int, PolicyRecord> $policies */
    private function resolveVariantScale(ChapterAuthority $authority, Collection $policies, CatalogueVariant $variant): ?int
    {
        $forVariant = $policies->where('policy_code', 'quantity_scale')->filter(
            fn (PolicyRecord $p): bool => ($p->setupEvidence()['subject_id'] ?? null) === $variant->id
        );
        if ($forVariant->isEmpty()) {
            return max(0, min(6, (int) ($variant->quantity_scale ?? 0)));
        }

        $resolved = $this->policies->resolveQuantityScale($authority, $policies, $variant->id);
        if (! $resolved['effective']) {
            return null;
        }
        if ($resolved['unit_id'] !== null && $resolved['unit_id'] !== $variant->unit_id) {
            return null;
        }

        return max(0, min(6, (int) $resolved['scale']));
    }

    private function isVariantAndUnitActive(?CatalogueVariant $variant): bool
    {
        if (! $variant || ! $variant->is_active || $variant->state !== 'active') {
            return false;
        }
        if ($variant->item && (! $variant->item->is_active || $variant->item->state !== 'active')) {
            return false;
        }
        if ($variant->unit && $variant->unit->state !== 'active') {
            return false;
        }

        return true;
    }

    /**
     * @param  list<string>  $lotIds
     * @return array<string, string>
     */
    private function loadActiveHoldTotals(string $chapterId, array $lotIds, bool $lock): array
    {
        if ($lotIds === []) {
            return [];
        }
        $ranges = StockHoldRange::where('chapter_id', $chapterId)
            ->whereIn('lot_id', $lotIds)
            ->whereHas('hold', fn ($q) => $q->where('status', 'active'))
            ->when($lock, fn ($q) => $q->sharedLock())
            ->get()
            ->groupBy('lot_id');

        $out = [];
        foreach ($ranges as $lotId => $lotRanges) {
            $out[$lotId] = BcMath::intervalUnionLength($lotRanges->map(fn (StockHoldRange $r) => [
                'offset' => BcMath::str($r->offset_quantity),
                'quantity' => BcMath::str($r->quantity),
            ])->all());
        }

        return $out;
    }

    /**
     * @param  list<string>  $lotIds
     * @return array<string, string>
     */
    private function loadActiveRfReservedByLot(string $chapterId, array $lotIds, bool $lock): array
    {
        if ($lotIds === []) {
            return [];
        }
        $allocs = RfReservationAllocation::where('chapter_id', $chapterId)
            ->whereIn('lot_id', $lotIds)
            ->where('status', 'active')
            ->whereHas('reservation', fn ($q) => $q->where('status', 'ACTIVE'))
            ->when($lock, fn ($q) => $q->sharedLock())
            ->get()
            ->groupBy('lot_id');

        $out = [];
        foreach ($allocs as $lotId => $rows) {
            $out[$lotId] = BcMath::intervalUnionLength($rows->map(fn (RfReservationAllocation $a) => [
                'offset' => BcMath::str($a->offset_quantity),
                'quantity' => BcMath::max('0', BcMath::sub($a->quantity, BcMath::add($a->consumed_quantity, $a->released_quantity))),
            ])->all());
        }

        return $out;
    }

    /**
     * @param  list<string>  $lotIds
     * @return array<string, string>
     */
    private function loadActiveSoReservedByLot(string $chapterId, array $lotIds, bool $lock): array
    {
        if ($lotIds === [] || ! Schema::hasTable('so_reservation_lot_intervals')) {
            return [];
        }
        $intervals = SoReservationLotInterval::where('chapter_id', $chapterId)
            ->whereIn('lot_id', $lotIds)
            ->where('status', 'active')
            ->whereHas('reservation', fn ($q) => $q->whereIn('status', [
                'reserved_unpaid',
                'reserved_paid_protected',
                'backorder_replenished_protected',
            ]))
            ->when($lock, fn ($q) => $q->sharedLock())
            ->get()
            ->groupBy('lot_id');

        $out = [];
        foreach ($intervals as $lotId => $rows) {
            $out[$lotId] = BcMath::intervalUnionLength($rows->map(fn (SoReservationLotInterval $iv) => [
                'offset' => BcMath::str($iv->offset_quantity),
                'quantity' => BcMath::max('0', BcMath::sub($iv->quantity, BcMath::add($iv->consumed_quantity, $iv->released_quantity))),
            ])->all());
        }

        return $out;
    }

    /**
     * @param  Collection<string, CatalogueLocation>  $locations
     * @param  Collection<string, Booth>  $boothsByLocation
     * @return array<string, array<string, string>>
     */
    private function loadPostedBoothMovements(
        string $chapterId,
        ?string $variantId,
        ?string $locationId,
        Collection $locations,
        Collection $boothsByLocation,
        bool $lock,
    ): array {
        if (! Schema::hasTable('inventory_movements') || ! Schema::hasTable('inventory_postings')) {
            return [];
        }
        $query = InventoryMovement::query()
            ->join('inventory_postings', 'inventory_postings.id', '=', 'inventory_movements.posting_id')
            ->where('inventory_movements.chapter_id', $chapterId)
            ->whereIn('inventory_postings.source_type', ['BOOTH_CHECKOUT', 'BOOTH_SALE', 'BOOTH_RETURN'])
            ->when($variantId !== null, fn ($q) => $q->where('inventory_movements.variant_id', $variantId))
            ->when($locationId !== null, fn ($q) => $q->where('inventory_movements.location_id', $locationId))
            ->when($lock, fn ($q) => $q->sharedLock());

        $rows = $query->get([
            'inventory_movements.posting_id',
            'inventory_movements.location_id',
            'inventory_movements.variant_id',
            'inventory_movements.quantity',
            'inventory_postings.source_type',
        ]);

        // Detect paired BOOTH_RETURN debit rows on booth locations so signed -qty is preferred over positive stockroom/legacy rows.
        $negativeBoothReturnPostings = [];
        foreach ($rows as $row) {
            if ($row->source_type !== 'BOOTH_RETURN') {
                continue;
            }
            $isBoothLoc = ($locations->get($row->location_id)?->kind === 'booth') || $boothsByLocation->has($row->location_id);
            if ($isBoothLoc && str_starts_with(BcMath::str((string) $row->quantity), '-')) {
                $negativeBoothReturnPostings[(string) $row->posting_id.'|'.$row->location_id.'|'.$row->variant_id] = true;
            }
        }

        $totals = [];
        foreach ($rows as $row) {
            $locId = (string) $row->location_id;
            $isBoothLoc = ($locations->get($locId)?->kind === 'booth') || $boothsByLocation->has($locId);
            if (! $isBoothLoc) {
                continue;
            }

            $qty = BcMath::str((string) $row->quantity);
            $isNeg = str_starts_with($qty, '-');
            $absQty = $isNeg ? substr($qty, 1) : $qty;

            if ($row->source_type === 'BOOTH_CHECKOUT') {
                if ($isNeg) {
                    continue;
                }
            } elseif ($row->source_type === 'BOOTH_RETURN') {
                $pairKey = (string) $row->posting_id.'|'.$locId.'|'.$row->variant_id;
                if ($isNeg) {
                    $qty = $absQty;
                } elseif (isset($negativeBoothReturnPostings[$pairKey])) {
                    continue;
                }
            } elseif ($row->source_type === 'BOOTH_SALE') {
                $qty = $absQty;
            }

            if (! BcMath::isPositive($qty)) {
                continue;
            }
            $key = $locId.'|'.$row->variant_id;
            $totals[$key][$row->source_type] = BcMath::add($totals[$key][$row->source_type] ?? '0', $qty);
        }

        return $totals;
    }

    /**
     * Project open unexplained booth shortages from booth_counts (when present) less posted variance ADJs.
     *
     * @param  Collection<string, Booth>  $boothsByLocation
     * @return array<string, string>
     */
    private function loadUnexplainedShortages(
        string $chapterId,
        Collection $boothsByLocation,
        ?string $variantId,
        bool $lock,
    ): array {
        if ($boothsByLocation->isEmpty() || ! Schema::hasTable('booth_counts') || ! Schema::hasTable('booth_count_lines')) {
            return [];
        }

        $boothToLoc = $boothsByLocation->mapWithKeys(fn (Booth $b): array => [$b->id => $b->location_id]);
        $latestCounts = DB::table('booth_counts')
            ->where('chapter_id', $chapterId)
            ->whereIn('booth_id', $boothToLoc->keys()->all())
            ->orderByDesc('counted_at')
            ->orderByDesc('id');
        if ($lock) {
            $latestCounts->lock('for share');
        }

        $latestByBooth = [];
        foreach ($latestCounts->get(['id', 'booth_id']) as $c) {
            $latestByBooth[$c->booth_id] ??= $c->id;
        }
        if ($latestByBooth === []) {
            return [];
        }

        $lines = DB::table('booth_count_lines')
            ->whereIn('booth_count_id', array_values($latestByBooth))
            ->when($variantId !== null, fn ($q) => $q->where('variant_id', $variantId));
        if ($lock) {
            $lines->lock('for share');
        }

        $resolvedVarianceAdjIds = Schema::hasTable('adjs')
            ? DB::table('adjs')
                ->where('chapter_id', $chapterId)
                ->where('adj_kind', 'booth_count_variance')
                ->whereIn('status', ['resolved', 'posted_pending_followup', 'posted', 'closed', 'rejected', 'canceled'])
                ->pluck('id')
                ->flip()
                ->all()
            : [];

        $out = [];
        foreach ($lines->get() as $line) {
            $unexplained = BcMath::str((string) ($line->unexplained_quantity ?? '0'));
            if (! BcMath::isPositive($unexplained)) {
                continue;
            }
            $varianceAdjId = $line->variance_adj_id ?? null;
            if ($varianceAdjId !== null && isset($resolvedVarianceAdjIds[(string) $varianceAdjId])) {
                continue;
            }
            $boothId = array_search($line->booth_count_id, $latestByBooth, true);
            $locId = $boothId ? $boothToLoc->get($boothId) : null;
            if ($locId === null) {
                continue;
            }
            $key = $locId.'|'.$line->variant_id;
            $out[$key] = BcMath::add($out[$key] ?? '0', $unexplained);
        }

        return $out;
    }
}
