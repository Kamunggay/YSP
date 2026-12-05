<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4;

use App\Models\Booth;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\InternalRf;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\InventoryPosting;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Models\User;
use App\Services\Inventory\BoothCustodyQueryService;
use App\Services\Inventory\StockViewQueryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage4ABoothEligibleStockAndRfTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $foreignChapterId;

    private string $eventAId;

    private string $eventBId;

    private string $foreignEventId;

    private string $stockroomLocId;

    private string $boothALocId;

    private string $boothBLocId;

    private string $foreignBoothLocId;

    private string $unitId;

    private string $measuredUnitId;

    private string $itemId;

    private string $custodianAId;

    private string $cashierAId;

    private string $otherCashierId;

    private string $financeId;

    private string $headId;

    private string $requesterId;

    private string $approverId;

    private string $inventoryId;

    private string $unitOrgAId;

    private string $unitOrgBId;

    private Booth $boothA;

    private Booth $boothB;

    private Booth $foreignBooth;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chapterId = (string) Str::uuid();
        $this->foreignChapterId = (string) Str::uuid();

        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-4A', 'name' => 'Cebu Chapter Stage 4A', 'status' => 'live', 'version' => 1]);
        Chapter::create(['id' => $this->foreignChapterId, 'code' => 'DVO-4A', 'name' => 'Davao Chapter Stage 4A', 'status' => 'live', 'version' => 1]);

        $this->eventAId = $this->seedEvent($this->chapterId, 'EVT-FAIR-A', 'December Fair');
        $this->eventBId = $this->seedEvent($this->chapterId, 'EVT-OUTREACH-B', 'January Outreach');
        $this->foreignEventId = $this->seedEvent($this->foreignChapterId, 'EVT-FOREIGN', 'Foreign Event');

        $this->unitOrgAId = $this->seedOrgUnit($this->chapterId, 'UNIT-A', 'Unit Alpha');
        $this->unitOrgBId = $this->seedOrgUnit($this->chapterId, 'UNIT-B', 'Unit Beta');

        $this->stockroomLocId = CatalogueLocation::create(['chapter_id' => $this->chapterId, 'code' => 'STK-MAIN', 'name' => 'Main Stockroom', 'kind' => 'stockroom'])->id;
        $this->boothALocId = CatalogueLocation::create(['chapter_id' => $this->chapterId, 'code' => 'BTH-A', 'name' => 'Booth Alpha', 'kind' => 'booth'])->id;
        $this->boothBLocId = CatalogueLocation::create(['chapter_id' => $this->chapterId, 'code' => 'BTH-B', 'name' => 'Booth Beta', 'kind' => 'booth'])->id;
        $this->foreignBoothLocId = CatalogueLocation::create(['chapter_id' => $this->foreignChapterId, 'code' => 'BTH-FOR', 'name' => 'Foreign Booth', 'kind' => 'booth'])->id;

        $this->unitId = CatalogueUnit::create(['chapter_id' => $this->chapterId, 'code' => 'KIT', 'name' => 'Kit', 'quantity_kind' => 'kit', 'quantity_scale' => 0])->id;
        $this->measuredUnitId = CatalogueUnit::create(['chapter_id' => $this->chapterId, 'code' => 'KG', 'name' => 'Kilogram', 'quantity_kind' => 'measured', 'quantity_scale' => 3])->id;
        $this->itemId = CatalogueItem::create(['chapter_id' => $this->chapterId, 'code' => 'ITEM-4A', 'name' => 'Event Item', 'unit_id' => $this->unitId])->id;

        $this->custodianAId = $this->seedUser($this->chapterId, 'custodian.a@ysp.invalid', ['BOOTH_CUSTODIAN']);
        $this->cashierAId = $this->seedUser($this->chapterId, 'cashier.a@ysp.invalid', ['BOOTH_CASHIER']);
        $this->otherCashierId = $this->seedUser($this->chapterId, 'cashier.b@ysp.invalid', ['BOOTH_CASHIER']);
        $this->financeId = $this->seedUser($this->chapterId, 'finance@ysp.invalid', ['FINANCE']);
        $this->headId = $this->seedUser($this->chapterId, 'head@ysp.invalid', ['CHAPTER_HEAD']);
        $this->requesterId = $this->seedUser($this->chapterId, 'req@ysp.invalid', [['COMMITTEE_REQUESTER', $this->unitOrgAId]]);
        $this->approverId = $this->seedUser($this->chapterId, 'app@ysp.invalid', ['RF_APPROVER']);
        $this->inventoryId = $this->seedUser($this->chapterId, 'inv@ysp.invalid', ['INVENTORY']);

        $this->boothA = $this->seedBooth($this->chapterId, $this->eventAId, $this->boothALocId, 'Booth Alpha Fair', 'CEB-BOOTH-2026-000001', $this->custodianAId, $this->cashierAId, 'trading');
        $this->boothB = $this->seedBooth($this->chapterId, $this->eventBId, $this->boothBLocId, 'Booth Beta Outreach', 'CEB-BOOTH-2026-000002', $this->otherCashierId, $this->otherCashierId, 'trading');
        $this->foreignBooth = $this->seedBooth($this->foreignChapterId, $this->foreignEventId, $this->foreignBoothLocId, 'Foreign Booth', 'DVO-BOOTH-2026-000001', $this->cashierAId, $this->cashierAId, 'trading');
    }

    public function test_booth_eligible_stock_pagination_scoping_search_revocation_and_stale_cursors(): void
    {
        $prices = [];
        $variants = [];
        for ($i = 1; $i <= 5; $i++) {
            $sku = sprintf('SKU-%02d', 10 - $i); // unsorts insertion vs alphabetical SKU
            $v = CatalogueVariant::create([
                'chapter_id' => $this->chapterId,
                'item_id' => $this->itemId,
                'unit_id' => $this->unitId,
                'code' => $sku,
                'sku' => $sku,
                'label' => "Kit Alpha {$i}",
                'name' => "Kit Alpha {$i}",
                'quantity_scale' => 0,
            ]);
            $variants[] = $v;
            $prices[] = ['variant_id' => $v->id, 'price_php' => '50.00', 'source' => 'catalogue_price', 'approval_reference' => 'PRICE-1'];
            InventoryLot::create([
                'chapter_id' => $this->chapterId,
                'variant_id' => $v->id,
                'unit_id' => $this->unitId,
                'location_id' => $this->boothALocId,
                'lot_code' => "LOT-{$i}",
                'condition' => 'USABLE',
                'custody' => 'BOOTH',
                'custodian_user_id' => $this->custodianAId,
                'quantity_on_hand' => (string) (10 + $i),
                'original_quantity' => (string) (10 + $i),
                'quantity_scale' => 0,
            ]);
        }

        // Seed Booth B stock and foreign chapter booth stock that must NEVER leak into Booth A
        InventoryLot::create([
            'chapter_id' => $this->chapterId,
            'variant_id' => $variants[0]->id,
            'unit_id' => $this->unitId,
            'location_id' => $this->boothBLocId,
            'lot_code' => 'LOT-B-ONLY',
            'condition' => 'USABLE',
            'custody' => 'BOOTH',
            'custodian_user_id' => $this->otherCashierId,
            'quantity_on_hand' => '99',
            'original_quantity' => '99',
            'quantity_scale' => 0,
        ]);
        $this->boothA->update(['prices_json' => $prices]);
        $this->boothB->update(['prices_json' => $prices]);

        $url = "/api/v1/chapters/{$this->chapterId}/booths/{$this->boothA->id}/eligible-stock";

        // 1. Multi-page iteration (limit=2 across 5 items = 3 pages), verifying normalized SKU sort & No-Store header
        $collected = [];
        $cursor = null;
        $pages = 0;
        do {
            $qs = $cursor === null ? '?limit=2' : '?limit=2&cursor='.urlencode($cursor);
            $res = $this->asBrowserOfficer($this->cashierAId)->get($url.$qs)
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store');
            $collected = array_merge($collected, $res->json('data'));
            $cursor = $res->json('page.next_cursor');
            if ($cursor !== null) {
                $this->assertLessThanOrEqual(1024, strlen($cursor));
            }
            $this->assertGreaterThanOrEqual(1, $res->json('page.snapshot_version'));
            $pages++;
        } while ($cursor !== null);

        $this->assertSame(3, $pages);
        $this->assertSame(['SKU-05', 'SKU-06', 'SKU-07', 'SKU-08', 'SKU-09'], array_column($collected, 'sku'));

        // 2. Search trimming outer ASCII spaces + literal substring match (no SQL wildcards)
        $this->asBrowserOfficer($this->cashierAId)->get($url.'?q='.urlencode('  sku-07  '))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sku', 'SKU-07')
            ->assertJsonPath('data.0.event_unit_price_php', '50.00');
        $this->asBrowserOfficer($this->cashierAId)->get($url.'?q='.urlencode('%'))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // 3. Invalid selectors & foreign parent / outside-assignment checks
        $this->get($url.'?unexpected=1')->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->get($url.'?limit=0')->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->get($url.'?limit=2&limit=3')->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->get($url.'?q=%20%20%20')->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->get("/api/v1/chapters/{$this->chapterId}/booths/not-a-uuid/eligible-stock")
            ->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');

        // Foreign chapter booth returns 404 resource_not_found
        $this->get("/api/v1/chapters/{$this->chapterId}/booths/{$this->foreignBooth->id}/eligible-stock")
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');

        // Cashier B (assigned only to Booth B) gets 404 resource_not_found on Booth A
        $this->asBrowserOfficer($this->otherCashierId)->get($url)
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');

        // Inventory officer without booth_sales.read gets 403 duty_denied
        $this->asBrowserOfficer($this->inventoryId)->get($url)
            ->assertForbidden()->assertJsonPath('error.code', 'duty_denied');

        // Finance oversight CAN read Booth A
        $this->asBrowserOfficer($this->financeId)->get($url)->assertOk()->assertJsonCount(5, 'data');

        // 4. Cursor isolation & snapshot staleness across pages
        $p1 = $this->asBrowserOfficer($this->cashierAId)->get($url.'?limit=2')->assertOk();
        $p1Cursor = $p1->json('page.next_cursor');

        // Wrong user / changed filter / changed limit -> 400 invalid_selector
        $this->asBrowserOfficer($this->financeId)->get($url.'?limit=2&cursor='.urlencode($p1Cursor))
            ->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->asBrowserOfficer($this->cashierAId)->get($url.'?limit=3&cursor='.urlencode($p1Cursor))
            ->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->asBrowserOfficer($this->cashierAId)->get($url.'?limit=2&q=SKU&cursor='.urlencode($p1Cursor))
            ->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->asBrowserOfficer($this->cashierAId)->get($url.'?limit=2&cursor='.str_repeat('A', 1025))
            ->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');

        // Underlying stock mutation between page 1 and page 2 -> 409 snapshot_stale
        InventoryLot::where('chapter_id', $this->chapterId)
            ->where('location_id', $this->boothALocId)
            ->where('lot_code', 'LOT-1')
            ->update(['quantity_on_hand' => '5']);
        $this->asBrowserOfficer($this->cashierAId)->get($url.'?limit=2&cursor='.urlencode($p1Cursor))
            ->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');

        // Fresh page 1, then travel 301s past 5-minute TTL -> 409 snapshot_stale
        $freshCursor = $this->asBrowserOfficer($this->cashierAId)->get($url.'?limit=2')->assertOk()->json('page.next_cursor');
        $this->travel(301)->seconds();
        $this->asBrowserOfficer($this->cashierAId)->get($url.'?limit=2&cursor='.urlencode($freshCursor))
            ->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');
        $this->travelBack();

        // Booth price change between page 1 and page 2 (re-approved at material_version 2) -> 409 snapshot_stale
        $p1PriceCursor = $this->asBrowserOfficer($this->cashierAId)->get($url.'?limit=2')->assertOk()->json('page.next_cursor');
        $this->boothA->update([
            'prices_json' => array_map(
                fn (array $row): array => $row['variant_id'] === $variants[0]->id ? [...$row, 'price_php' => '55.00'] : $row,
                $prices,
            ),
            'version' => 2,
            'material_version' => 2,
            'operational_approval_json' => ['actor_id' => $this->headId, 'approved_at' => now()->subMinute()->toISOString(), 'material_version' => 2],
            'financial_approval_json' => ['actor_id' => $this->financeId, 'approved_at' => now()->subMinute()->toISOString(), 'material_version' => 2],
        ]);
        $this->asBrowserOfficer($this->cashierAId)->get($url.'?limit=2&cursor='.urlencode($p1PriceCursor))
            ->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');

        // Reassign Booth A cashier away from cashierA after page 1 -> next request returns 404 before any rows
        $this->boothA->update(['cashier_id' => $this->otherCashierId]);
        $this->asBrowserOfficer($this->cashierAId)->get($url.'?limit=2&cursor='.urlencode($p1PriceCursor))
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');

        // Revoke BOOTH_CASHIER duty on otherCashier after page 1 -> next request returns 403 duty_denied before returning rows
        $p1Other = $this->asBrowserOfficer($this->otherCashierId)->get($url.'?limit=2')->assertOk()->json('page.next_cursor');
        DutyGrant::where('chapter_id', $this->chapterId)->where('user_id', $this->otherCashierId)->update(['status' => 'revoked']);
        $this->asBrowserOfficer($this->otherCashierId)->get($url.'?limit=2&cursor='.urlencode($p1Other))
            ->assertForbidden()->assertJsonPath('error.code', 'duty_denied');

        // Suspend Finance membership after page 1 -> next request returns 404 chapter_not_found before any rows
        $p1Finance = $this->asBrowserOfficer($this->financeId)->get($url.'?limit=2')->assertOk()->json('page.next_cursor');
        ChapterMembership::where('chapter_id', $this->chapterId)->where('user_id', $this->financeId)->update(['membership_status' => 'suspended']);
        $this->asBrowserOfficer($this->financeId)->get($url.'?limit=2&cursor='.urlencode($p1Finance))
            ->assertNotFound()->assertJsonPath('error.code', 'chapter_not_found');
    }

    public function test_candidate_eligibility_excludes_held_damaged_restricted_stockroom_and_price_ineligible_stock(): void
    {
        $kit = CatalogueVariant::create([
            'chapter_id' => $this->chapterId,
            'item_id' => $this->itemId,
            'unit_id' => $this->unitId,
            'code' => 'ELIG-MIXED',
            'sku' => 'ELIG-MIXED',
            'label' => 'Mixed Eligibility Kit',
            'name' => 'Mixed Eligibility Kit',
            'quantity_scale' => 0,
        ]);
        $measured = CatalogueVariant::create([
            'chapter_id' => $this->chapterId,
            'item_id' => $this->itemId,
            'unit_id' => $this->measuredUnitId,
            'code' => 'MEAS-KG',
            'sku' => 'MEAS-KG',
            'label' => 'Measured Goods',
            'name' => 'Measured Goods',
            'quantity_scale' => 3,
        ]);
        $unpriced = CatalogueVariant::create([
            'chapter_id' => $this->chapterId,
            'item_id' => $this->itemId,
            'unit_id' => $this->unitId,
            'code' => 'NO-PRICE',
            'sku' => 'NO-PRICE',
            'label' => 'Unpriced Variant',
            'name' => 'Unpriced Variant',
            'quantity_scale' => 0,
        ]);

        // Only ELIG-MIXED (catalogue_price with null approval_reference) and MEAS-KG (event_override) have approved booth event prices
        $this->boothA->update([
            'prices_json' => [
                ['variant_id' => $kit->id, 'price_php' => '150.00', 'source' => 'catalogue_price', 'approval_reference' => null],
                ['variant_id' => $measured->id, 'price_php' => '85.50', 'source' => 'event_override', 'approval_reference' => 'FIN-OVR-1'],
            ],
        ]);
        $this->boothB->update([
            'prices_json' => [
                ['variant_id' => $kit->id, 'price_php' => '150.00', 'source' => 'catalogue_price', 'approval_reference' => null],
            ],
        ]);

        // Stockroom usable lot (must NOT count in booth eligible stock)
        InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $kit->id, 'unit_id' => $this->unitId,
            'location_id' => $this->stockroomLocId, 'lot_code' => 'STK-1',
            'condition' => 'USABLE', 'custody' => 'STOCKROOM', 'quantity_on_hand' => '50', 'original_quantity' => '50',
        ]);
        // Other booth usable lot (must NOT count in Booth A)
        InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $kit->id, 'unit_id' => $this->unitId,
            'location_id' => $this->boothBLocId, 'lot_code' => 'BTHB-1',
            'condition' => 'USABLE', 'custody' => 'BOOTH', 'quantity_on_hand' => '30', 'original_quantity' => '30',
        ]);
        // Booth A usable lot = 20 with an active hold on [0..6) => 14 eligible
        $heldLot = InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $kit->id, 'unit_id' => $this->unitId,
            'location_id' => $this->boothALocId, 'lot_code' => 'BTHA-USABLE',
            'condition' => 'USABLE', 'custody' => 'BOOTH', 'quantity_on_hand' => '20', 'original_quantity' => '20',
        ]);
        $hold = StockHold::create([
            'chapter_id' => $this->chapterId, 'reason_code' => 'damage_suspicion', 'status' => 'active',
            'reason' => 'Damaged outer wrap check', 'placed_by_user_id' => $this->custodianAId, 'placed_at' => now(),
        ]);
        StockHoldRange::create([
            'chapter_id' => $this->chapterId, 'hold_id' => $hold->id, 'lot_id' => $heldLot->id,
            'basis_segment_id' => $heldLot->id, 'offset_quantity' => '0', 'quantity' => '6',
        ]);
        // Booth A damaged / quarantined lot = 5 (excluded)
        InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $kit->id, 'unit_id' => $this->unitId,
            'location_id' => $this->boothALocId, 'lot_code' => 'BTHA-DMG',
            'condition' => 'DAMAGED', 'custody' => 'BOOTH', 'quantity_on_hand' => '5', 'original_quantity' => '5',
        ]);
        // Booth A lot restricted to internal_use only (excluded for sale)
        $segInternal = (string) Str::uuid();
        InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $kit->id, 'unit_id' => $this->unitId,
            'location_id' => $this->boothALocId, 'lot_code' => 'BTHA-REST-INT',
            'condition' => 'USABLE', 'custody' => 'BOOTH', 'quantity_on_hand' => '9', 'original_quantity' => '9',
            'restriction_state' => 'bounded',
            'segments' => [[
                'basis_segment_id' => $segInternal,
                'offset_quantity' => '0',
                'quantity' => '9',
                'restrictions' => [
                    'state' => 'bounded',
                    'allowed_uses' => ['internal_use'],
                    'event_ids' => [],
                    'requesting_unit_ids' => [],
                    'effective_from' => null,
                    'effective_until' => null,
                    'interpretation_id' => (string) Str::uuid(),
                    'source_condition_reference' => 'DON-INT',
                ],
            ]],
        ]);
        // Booth A lot restricted to wrong event (excluded)
        InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $kit->id, 'unit_id' => $this->unitId,
            'location_id' => $this->boothALocId, 'lot_code' => 'BTHA-REST-EVTB',
            'condition' => 'USABLE', 'custody' => 'BOOTH', 'quantity_on_hand' => '8', 'original_quantity' => '8',
            'restriction_state' => 'bounded',
            'segments' => [[
                'basis_segment_id' => (string) Str::uuid(),
                'offset_quantity' => '0',
                'quantity' => '8',
                'restrictions' => [
                    'state' => 'bounded',
                    'allowed_uses' => ['sale'],
                    'event_ids' => [$this->eventBId],
                    'requesting_unit_ids' => [],
                    'effective_from' => null,
                    'effective_until' => null,
                    'interpretation_id' => (string) Str::uuid(),
                    'source_condition_reference' => 'DON-EVTB',
                ],
            ]],
        ]);
        // Booth A measured lot bounded to event A and sale = exact scale 3 ('12.500')
        InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $measured->id, 'unit_id' => $this->measuredUnitId,
            'location_id' => $this->boothALocId, 'lot_code' => 'BTHA-MEAS',
            'condition' => 'USABLE', 'custody' => 'BOOTH', 'quantity_on_hand' => '12.500', 'original_quantity' => '12.500',
            'quantity_scale' => 3,
            'restriction_state' => 'bounded',
            'segments' => [[
                'basis_segment_id' => (string) Str::uuid(),
                'offset_quantity' => '0',
                'quantity' => '12.500',
                'restrictions' => [
                    'state' => 'bounded',
                    'allowed_uses' => ['sale', 'booth_custody'],
                    'event_ids' => [$this->eventAId],
                    'requesting_unit_ids' => [],
                    'effective_from' => null,
                    'effective_until' => null,
                    'interpretation_id' => (string) Str::uuid(),
                    'source_condition_reference' => 'DON-EVTA',
                ],
            ]],
        ]);
        // Price-ineligible lot at Booth A (no approved price entry on Booth A)
        InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $unpriced->id, 'unit_id' => $this->unitId,
            'location_id' => $this->boothALocId, 'lot_code' => 'BTHA-UNPRICED',
            'condition' => 'USABLE', 'custody' => 'BOOTH', 'quantity_on_hand' => '11', 'original_quantity' => '11',
        ]);

        $res = $this->asBrowserOfficer($this->cashierAId)
            ->get("/api/v1/chapters/{$this->chapterId}/booths/{$this->boothA->id}/eligible-stock")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store');

        $rows = $res->json('data');
        $this->assertCount(2, $rows);
        $this->assertSame(['ELIG-MIXED', 'MEAS-KG'], array_column($rows, 'sku'));
        $this->assertSame('14', $rows[0]['eligible_quantity']);
        $this->assertSame(0, $rows[0]['quantity_scale']);
        $this->assertSame('150.00', $rows[0]['event_unit_price_php']);
        $this->assertArrayNotHasKey('lot_id', $rows[0]);
        $this->assertArrayNotHasKey('segments', $rows[0]);

        $this->assertSame('12.500', $rows[1]['eligible_quantity']);
        $this->assertSame(3, $rows[1]['quantity_scale']);
        $this->assertSame('85.50', $rows[1]['event_unit_price_php']);

        // Booth B sees only its own 30 units of ELIG-MIXED
        $resB = $this->asBrowserOfficer($this->otherCashierId)
            ->get("/api/v1/chapters/{$this->chapterId}/booths/{$this->boothB->id}/eligible-stock")
            ->assertOk();
        $this->assertCount(1, $resB->json('data'));
        $this->assertSame('30', $resB->json('data.0.eligible_quantity'));

        // Closing booth is no longer eligible for live sales candidates
        $this->boothB->update(['status' => 'closing_in_progress']);
        $this->asBrowserOfficer($this->otherCashierId)
            ->get("/api/v1/chapters/{$this->chapterId}/booths/{$this->boothB->id}/eligible-stock")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_ac05_booth_and_stockroom_balances_and_depleted_omission(): void
    {
        $kit = CatalogueVariant::create([
            'chapter_id' => $this->chapterId,
            'item_id' => $this->itemId,
            'unit_id' => $this->unitId,
            'code' => 'AC05-KIT',
            'sku' => 'AC05-KIT',
            'label' => 'AC-05 Kit',
            'name' => 'AC-05 Kit',
            'quantity_scale' => 0,
        ]);
        $this->boothA->update([
            'prices_json' => [['variant_id' => $kit->id, 'price_php' => '50.00', 'source' => 'catalogue_price', 'approval_reference' => 'PRICE-AC05']],
        ]);
        $this->boothB->update([
            'prices_json' => [['variant_id' => $kit->id, 'price_php' => '50.00', 'source' => 'catalogue_price', 'approval_reference' => 'PRICE-AC05']],
        ]);

        // Seed Booth B with 20 units independently
        InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $kit->id, 'unit_id' => $this->unitId,
            'location_id' => $this->boothBLocId, 'lot_code' => 'BTHB-20',
            'condition' => 'USABLE', 'custody' => 'BOOTH', 'quantity_on_hand' => '20', 'original_quantity' => '20',
        ]);

        $stockLot = InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $kit->id, 'unit_id' => $this->unitId,
            'location_id' => $this->stockroomLocId, 'lot_code' => 'STK-AC05',
            'condition' => 'USABLE', 'custody' => 'STOCKROOM', 'quantity_on_hand' => '100', 'original_quantity' => '100',
        ]);
        $boothLot = InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $kit->id, 'unit_id' => $this->unitId,
            'location_id' => $this->boothALocId, 'lot_code' => 'BTHA-AC05',
            'condition' => 'USABLE', 'custody' => 'BOOTH', 'quantity_on_hand' => '0', 'original_quantity' => '100',
        ]);

        /** @var StockViewQueryService $stockViews */
        $stockViews = app(StockViewQueryService::class);
        /** @var BoothCustodyQueryService $custody */
        $custody = app(BoothCustodyQueryService::class);

        // 1. Checkout 100: stockroom -> 0, booth A -> 100
        $stockLot->update(['quantity_on_hand' => '0']);
        $boothLot->update(['quantity_on_hand' => '100']);
        $chkPosting = InventoryPosting::create([
            'chapter_id' => $this->chapterId, 'posting_reference' => 'ISAR-AC05-CHK',
            'source_type' => 'BOOTH_CHECKOUT', 'source_id' => $this->boothA->id, 'actor_id' => $this->custodianAId,
        ]);
        InventoryMovement::create([
            'posting_id' => $chkPosting->id, 'chapter_id' => $this->chapterId, 'variant_id' => $kit->id,
            'unit_id' => $this->unitId, 'location_id' => $this->boothALocId, 'condition' => 'USABLE',
            'quantity' => '100', 'balance_after' => '100',
        ]);

        $raw1 = $stockViews->getRawMetrics($this->chapterId, $kit->id);
        $this->assertSame('0.000000', $raw1['usable_on_hand_str']);
        $this->assertSame('120.000000', $raw1['booth_custody_str']);
        $this->asBrowserOfficer($this->cashierAId)->get("/api/v1/chapters/{$this->chapterId}/booths/{$this->boothA->id}/eligible-stock")
            ->assertOk()->assertJsonPath('data.0.eligible_quantity', '100');

        // 2. Booth A sale of 30: stockroom stays 0, booth A drops to 70
        $boothLot->update(['quantity_on_hand' => '70']);
        $salePosting = InventoryPosting::create([
            'chapter_id' => $this->chapterId, 'posting_reference' => 'OR-AC05-1',
            'source_type' => 'BOOTH_SALE', 'source_id' => $this->boothA->id, 'actor_id' => $this->cashierAId,
        ]);
        InventoryMovement::create([
            'posting_id' => $salePosting->id, 'chapter_id' => $this->chapterId, 'variant_id' => $kit->id,
            'unit_id' => $this->unitId, 'location_id' => $this->boothALocId, 'condition' => 'USABLE',
            'quantity' => '-30', 'balance_after' => '70',
        ]);

        $this->asBrowserOfficer($this->cashierAId)->get("/api/v1/chapters/{$this->chapterId}/booths/{$this->boothA->id}/eligible-stock")
            ->assertOk()->assertJsonPath('data.0.eligible_quantity', '70');

        // 3. Signed double-entry return of 70 (booth -70, stockroom +70): stockroom -> 70, booth A -> 0, Booth B keeps 20
        $boothLot->update(['quantity_on_hand' => '0']);
        $stockLot->update(['quantity_on_hand' => '70']);
        $retPosting = InventoryPosting::create([
            'chapter_id' => $this->chapterId, 'posting_reference' => 'ISAR-AC05-RET',
            'source_type' => 'BOOTH_RETURN', 'source_id' => $this->boothA->id, 'actor_id' => $this->inventoryId,
        ]);
        InventoryMovement::create([
            'posting_id' => $retPosting->id, 'chapter_id' => $this->chapterId, 'variant_id' => $kit->id,
            'unit_id' => $this->unitId, 'location_id' => $this->boothALocId, 'condition' => 'USABLE',
            'quantity' => '-70', 'balance_after' => '0',
        ]);
        InventoryMovement::create([
            'posting_id' => $retPosting->id, 'chapter_id' => $this->chapterId, 'variant_id' => $kit->id,
            'unit_id' => $this->unitId, 'location_id' => $this->stockroomLocId, 'condition' => 'USABLE',
            'quantity' => '70', 'balance_after' => '70',
        ]);

        $this->asBrowserOfficer($this->cashierAId)->get("/api/v1/chapters/{$this->chapterId}/booths/{$this->boothA->id}/eligible-stock")
            ->assertOk()->assertJsonCount(0, 'data');
        $this->asBrowserOfficer($this->otherCashierId)->get("/api/v1/chapters/{$this->chapterId}/booths/{$this->boothB->id}/eligible-stock")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.eligible_quantity', '20');

        $locBalances = collect($custody->projectLocationBalances($this->chapterId, $kit->id))->keyBy('location_id');
        $this->assertSame('70', $locBalances->get($this->stockroomLocId)['stockroom_usable']);
        $this->assertSame('0', $locBalances->get($this->stockroomLocId)['posted_return_quantity']);
        $this->assertSame('0', $locBalances->get($this->boothALocId)['booth_total_custody']);
        $this->assertSame('100', $locBalances->get($this->boothALocId)['posted_checkout_quantity']);
        $this->assertSame('30', $locBalances->get($this->boothALocId)['posted_sales_quantity']);
        $this->assertSame('70', $locBalances->get($this->boothALocId)['posted_return_quantity']);
        $this->assertSame('20', $locBalances->get($this->boothBLocId)['booth_usable_custody']);
    }

    public function test_rf_compatibility_booth_checkout_filters_pagination_isolation_and_actual_issue_guard(): void
    {
        $kit = CatalogueVariant::create([
            'chapter_id' => $this->chapterId, 'item_id' => $this->itemId, 'unit_id' => $this->unitId,
            'code' => 'RF-KIT', 'sku' => 'RF-KIT', 'label' => 'RF Kit', 'name' => 'RF Kit', 'quantity_scale' => 0,
        ]);

        // Seed effective rf_approval_route policy so submission/approval succeed
        $this->seedRfRoutePolicy();

        // Create approved booth_checkout RF via POST /internal-rfs
        $createBoothRf = $this->asBrowserOfficer($this->requesterId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/internal-rfs", [
                'purpose' => 'booth_checkout',
                'requesting_unit_id' => $this->unitOrgAId,
                'event_id' => $this->eventAId,
                'booth_id' => $this->boothA->id,
                'needed_at' => '2026-12-06T08:00:00.000000Z',
                'justification' => 'Booth Fair Stock',
                'lines' => [[
                    'line_id' => null,
                    'variant_id' => $kit->id,
                    'unit_id' => $this->unitId,
                    'requested_quantity' => '100',
                ]],
            ])
            ->assertCreated();
        $boothRfId = (string) $createBoothRf->json('data.rf_id');
        $this->assertSame('booth_checkout', $createBoothRf->json('data.result.purpose'));
        $this->assertSame($this->boothA->id, $createBoothRf->json('data.result.booth_id'));
        $this->assertSame($this->eventAId, $createBoothRf->json('data.result.event_id'));

        $this->asBrowserOfficer($this->requesterId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/internal-rfs/{$boothRfId}/submit", ['expected_version' => 1, 'expected_material_version' => 1])
            ->assertOk();
        $this->asBrowserOfficer($this->approverId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/internal-rfs/{$boothRfId}/approve", ['expected_version' => 2, 'expected_material_version' => 1])
            ->assertOk();

        // Ordinary Actual Issue must block booth_checkout RF (Connector E)
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/internal-rfs/{$boothRfId}/actual-issues", [
                'expected_rf_version' => 3,
                'expected_rf_progress_version' => 1,
                'recipient_id' => $this->requesterId,
                'lines' => [['rf_line_id' => $createBoothRf->json('data.result.lines.0.id'), 'quantity' => '10', 'lot_id' => (string) Str::uuid()]],
            ])
            ->assertConflict();

        // Create ordinary internal_use RF (must omit booth_id!) and out-of-scope private draft for Unit B
        $ordinaryRf = InternalRf::create([
            'chapter_id' => $this->chapterId, 'requester_user_id' => $this->requesterId,
            'requesting_unit_id' => $this->unitOrgAId, 'purpose' => 'INTERNAL_USE',
            'status' => 'approved', 'fulfillment_status' => 'outstanding', 'approved_at' => now(),
        ]);
        InternalRf::create([
            'chapter_id' => $this->chapterId, 'requester_user_id' => $this->otherCashierId,
            'requesting_unit_id' => $this->unitOrgBId, 'booth_id' => $this->boothB->id, 'event_id' => $this->eventBId,
            'purpose' => 'BOOTH_CHECKOUT', 'status' => 'draft', 'fulfillment_status' => 'not_approved',
        ]);

        // Filter by purpose=booth_checkout & booth_id & event_id as Inventory
        $listUrl = "/api/v1/chapters/{$this->chapterId}/internal-rfs";
        $boothOnly = $this->asBrowserOfficer($this->inventoryId)
            ->get($listUrl."?purpose=booth_checkout&booth_id={$this->boothA->id}&event_id={$this->eventAId}&limit=10")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->json('data');
        $this->assertCount(1, $boothOnly);
        $this->assertSame($boothRfId, $boothOnly[0]['id']);
        $this->assertSame('booth_checkout', $boothOnly[0]['purpose']);
        $this->assertSame($this->boothA->id, $boothOnly[0]['booth_id']);
        $this->assertSame($this->eventAId, $boothOnly[0]['event_id']);

        // Ordinary internal_use query omits booth_id completely
        $ordOnly = $this->asBrowserOfficer($this->inventoryId)
            ->get($listUrl.'?purpose=internal_use')
            ->assertOk()
            ->json('data');
        $this->assertCount(1, $ordOnly);
        $this->assertSame($ordinaryRf->id, $ordOnly[0]['id']);
        $this->assertSame('internal_use', $ordOnly[0]['purpose']);
        $this->assertArrayNotHasKey('booth_id', $ordOnly[0]);

        // Multi-page pagination across 2 authorized RFs + cursor length + foreign filter checks
        $page1 = $this->asBrowserOfficer($this->inventoryId)->get($listUrl.'?limit=1')->assertOk();
        $cursor1 = $page1->json('page.next_cursor');
        $this->assertNotNull($cursor1);
        $this->assertLessThanOrEqual(1024, strlen($cursor1));
        $page2 = $this->asBrowserOfficer($this->inventoryId)->get($listUrl.'?limit=1&cursor='.urlencode($cursor1))->assertOk();
        $this->assertNull($page2->json('page.next_cursor'));
        $this->assertCount(2, array_unique([$page1->json('data.0.id'), $page2->json('data.0.id')]));

        // Foreign booth/event/unit selectors return 404; invalid selector returns 400
        $this->get($listUrl."?booth_id={$this->foreignBooth->id}")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->get($listUrl."?event_id={$this->foreignEventId}")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->get($listUrl.'?purpose=sale')->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->get($listUrl.'?limit=1&purpose=booth_checkout&cursor='.urlencode($cursor1))
            ->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');

        // Expired RF cursor (>300s) returns 409 snapshot_stale
        $rfCursor = $this->asBrowserOfficer($this->inventoryId)->get($listUrl.'?limit=1')->assertOk()->json('page.next_cursor');
        $this->travel(301)->seconds();
        $this->asBrowserOfficer($this->inventoryId)->get($listUrl.'?limit=1&cursor='.urlencode($rfCursor))
            ->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');
        $this->travelBack();

        // Scope change on unit-scoped requester between RF page 1 and page 2 returns 409 snapshot_stale
        $reqP1 = $this->asBrowserOfficer($this->requesterId)->get($listUrl.'?limit=1')->assertOk()->json('page.next_cursor');
        DutyGrant::where('chapter_id', $this->chapterId)
            ->where('user_id', $this->requesterId)
            ->where('duty_code', 'COMMITTEE_REQUESTER')
            ->update(['scope' => ['unit_id' => $this->unitOrgBId]]);
        $this->asBrowserOfficer($this->requesterId)->get($listUrl.'?limit=1&cursor='.urlencode($reqP1))
            ->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');

        // Revoked rf.read duty after page 1 returns 403 duty_denied before returning rows
        $invP1 = $this->asBrowserOfficer($this->inventoryId)->get($listUrl.'?limit=1')->assertOk()->json('page.next_cursor');
        DutyGrant::where('chapter_id', $this->chapterId)->where('user_id', $this->inventoryId)->update(['status' => 'revoked']);
        $this->asBrowserOfficer($this->inventoryId)->get($listUrl.'?limit=1&cursor='.urlencode($invP1))
            ->assertForbidden()->assertJsonPath('error.code', 'duty_denied');

        // Restore requester unit A scope and check submit-time booth_checkout rejection if linked booth is closed
        DutyGrant::where('chapter_id', $this->chapterId)
            ->where('user_id', $this->requesterId)
            ->where('duty_code', 'COMMITTEE_REQUESTER')
            ->update(['scope' => ['unit_id' => $this->unitOrgAId]]);
        $draftRes = $this->asBrowserOfficer($this->requesterId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/internal-rfs", [
                'purpose' => 'booth_checkout',
                'requesting_unit_id' => $this->unitOrgAId,
                'event_id' => $this->eventAId,
                'booth_id' => $this->boothA->id,
                'needed_at' => '2026-12-06T09:00:00.000000Z',
                'justification' => 'Check booth closed at submit',
                'lines' => [[
                    'line_id' => null, 'variant_id' => $kit->id, 'unit_id' => $this->unitId, 'requested_quantity' => '10',
                ]],
            ])
            ->assertCreated();
        $this->boothA->update(['status' => 'closed']);
        $this->asBrowserOfficer($this->requesterId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/internal-rfs/{$draftRes->json('data.rf_id')}/submit", [
                'expected_version' => 1, 'expected_material_version' => 1,
            ])
            ->assertConflict()->assertJsonPath('error.code', 'state_conflict');
    }

    private function seedEvent(string $chapterId, string $code, string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('chapter_events')->insert([
            'id' => $id,
            'chapter_id' => $chapterId,
            'code' => $code,
            'name' => $name,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(5),
        ]);

        return $id;
    }

    private function seedOrgUnit(string $chapterId, string $code, string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('chapter_organizational_units')->insert([
            'id' => $id,
            'chapter_id' => $chapterId,
            'code' => $code,
            'name' => $name,
        ]);

        return $id;
    }

    /** @param list<string|array{0:string,1:string}> $duties */
    private function seedUser(string $chapterId, string $email, array $duties): string
    {
        $id = (string) Str::uuid();
        User::create([
            'id' => $id, 'public_id' => $email, 'name' => ucfirst(strtok($email, '@')),
            'email' => $email, 'password_hash' => hash('sha256', 'Password123!'), 'status' => 'active', 'version' => 1,
        ]);
        ChapterMembership::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapterId, 'user_id' => $id, 'membership_status' => 'active', 'version' => 1,
        ]);
        foreach ($duties as $duty) {
            $code = is_array($duty) ? $duty[0] : $duty;
            $scope = is_array($duty) ? ['unit_id' => $duty[1]] : null;
            DutyGrant::create([
                'id' => (string) Str::uuid(), 'chapter_id' => $chapterId, 'user_id' => $id,
                'duty_code' => $code, 'scope' => $scope, 'status' => 'active', 'is_alternate' => false,
                'valid_from' => now()->subDay(), 'version' => 1,
            ]);
        }

        return $id;
    }

    private function seedBooth(
        string $chapterId,
        string $eventId,
        string $locationId,
        string $name,
        string $reference,
        string $custodianId,
        string $cashierId,
        string $status,
    ): Booth {
        return Booth::create([
            'chapter_id' => $chapterId,
            'event_id' => $eventId,
            'reference' => $reference,
            'name' => $name,
            'location_id' => $locationId,
            'status' => $status,
            'version' => 1,
            'material_version' => 1,
            'prepared_by' => $custodianId,
            'custodian_id' => $custodianId,
            'cashier_id' => $cashierId,
            'opens_at' => now()->subHours(2),
            'closes_at' => now()->addHours(8),
            'authorized_float_php' => '2000.00',
            'remittance_due_at' => now()->addHours(12),
            'prices_json' => [],
            'operational_approval_json' => ['actor_id' => $this->headId, 'approved_at' => now()->subHour()->toISOString(), 'material_version' => 1],
            'financial_approval_json' => ['actor_id' => $this->financeId, 'approved_at' => now()->subHour()->toISOString(), 'material_version' => 1],
        ]);
    }

    private function seedRfRoutePolicy(): void
    {
        $approverGrantId = DutyGrant::query()
            ->where('chapter_id', $this->chapterId)
            ->where('user_id', $this->approverId)
            ->where('duty_code', 'RF_APPROVER')
            ->value('id');

        $this->seedEffectiveStage1Policies(
            $this->chapterId,
            $this->headId,
            $this->financeId,
            $this->unitOrgAId,
            $approverGrantId,
        );
    }
}
