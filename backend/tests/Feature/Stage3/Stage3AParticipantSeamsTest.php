<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3;

use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\FinancialResolutionObligation;
use App\Models\InventoryLot;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Sales\Participants\ConsumeSoReservationParticipantInterface;
use App\Services\Sales\Participants\ReserveSoStockParticipantInterface;
use App\Services\Sales\SoDemandTransitionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class Stage3AParticipantSeamsTest extends TestCase
{
    use RefreshDatabase;

    private string $chapterId;

    private string $userId;

    private string $unitId;

    private string $variantId;

    private string $locationId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chapterId = (string) Str::uuid();
        $this->userId = (string) Str::uuid();
        $this->unitId = (string) Str::uuid();
        $this->variantId = (string) Str::uuid();
        $this->locationId = (string) Str::uuid();

        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3A-SEAM', 'name' => 'Cebu Chapter', 'status' => 'live', 'version' => 1]);
        User::create([
            'id' => $this->userId, 'public_id' => 'seam@ysp.invalid', 'name' => 'Seam User',
            'email' => 'seam@ysp.invalid', 'password_hash' => hash('sha256', 'Password123!'),
            'status' => 'active', 'version' => 1,
        ]);
        ChapterMembership::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $this->userId,
            'membership_status' => 'active', 'version' => 1,
        ]);
        DutyGrant::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $this->userId,
            'duty_code' => 'SALES_OFFICER', 'status' => 'active', 'is_alternate' => false,
            'valid_from' => CarbonImmutable::parse('2026-01-01T00:00:00Z'), 'version' => 1,
        ]);

        CatalogueUnit::create([
            'id' => $this->unitId, 'chapter_id' => $this->chapterId, 'code' => 'PCS', 'name' => 'Pieces',
            'quantity_kind' => 'piece', 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1,
        ]);
        $itemId = (string) Str::uuid();
        CatalogueItem::create([
            'id' => $itemId, 'chapter_id' => $this->chapterId, 'code' => 'ITEM-SEAM', 'name' => 'Seam Item',
            'unit_id' => $this->unitId, 'state' => 'active', 'material_version' => 1,
        ]);
        CatalogueVariant::create([
            'id' => $this->variantId, 'chapter_id' => $this->chapterId, 'item_id' => $itemId,
            'code' => 'VAR-SEAM', 'sku' => 'VAR-SEAM', 'name' => 'Seam Variant', 'label' => 'Seam Variant',
            'unit_id' => $this->unitId, 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1,
        ]);
        CatalogueLocation::create([
            'id' => $this->locationId, 'chapter_id' => $this->chapterId, 'code' => 'LOC-SEAM', 'name' => 'Seam Stockroom',
            'kind' => 'stockroom', 'state' => 'active', 'material_version' => 1,
        ]);
    }

    private function seedOrderWithLine(string $qty, string $demandState = 'unsplit'): array
    {
        $buyer = Buyer::create([
            'chapter_id' => $this->chapterId, 'buyer_type' => 'external', 'status' => 'active',
            'display_name' => 'Seam Buyer', 'name' => 'Seam Buyer', 'version' => 1, 'material_version' => 1,
            'created_by' => $this->userId,
        ]);
        $so = SalesOrder::create([
            'chapter_id' => $this->chapterId, 'so_number' => 'SO-SEAM-'.random_int(1000, 9999),
            'so_reference' => 'SO-SEAM-'.random_int(1000, 9999),
            'buyer_id' => $buyer->id, 'order_kind' => 'standard', 'status' => 'approved',
            'version' => 1, 'material_version' => 1, 'currency' => 'PHP', 'price_policy_status' => 'bound_from_stage1_price',
            'prepared_by' => $this->userId, 'created_by' => $this->userId,
        ]);
        $line = SalesOrderLine::create([
            'so_id' => $so->id, 'line_number' => 1, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId,
            'quantity_scale' => 0, 'ordered_quantity' => $qty, 'approved_unit_price_php' => '100.00',
            'effective_unit_price_php' => '100.00', 'line_net_php' => '500.00', 'unit_price' => 100.00,
            'line_total' => 500.00, 'demand_state' => $demandState, 'material_version' => 1,
        ]);

        return [$so, $line];
    }

    private function seedLot(int $qty, string $code = 'LOT-SEAM'): InventoryLot
    {
        app(PhysicalPostingService::class)->createPosting(
            $this->chapterId,
            'IPC',
            (string) Str::uuid(),
            $this->userId,
            [[
                'variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'location_id' => $this->locationId,
                'condition' => 'USABLE', 'custody' => 'STOCKROOM', 'lot_code' => $code, 'quantity' => $qty,
            ]]
        );

        return InventoryLot::where('chapter_id', $this->chapterId)->where('lot_code', $code)->firstOrFail();
    }

    public function test_internal_participants_have_zero_public_http_routes(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->implode("\n");
        $this->assertStringNotContainsString('reserve-so-stock', $uris);
        $this->assertStringNotContainsString('consume-so-reservation', $uris);
        $this->assertStringNotContainsString('reserveSoStock', $uris);
        $this->assertStringNotContainsString('consumeSoReservation', $uris);
    }

    public function test_reserve_participant_backorder_protection_keeps_excess_free_and_rejects_conflicts(): void
    {
        $lot = $this->seedLot(10, 'LOT-REPLEN');
        [$so, $line] = $this->seedOrderWithLine('4', 'backorder_funded');
        $participant = app(ReserveSoStockParticipantInterface::class);

        $res = $participant->reserveSoStock([
            'chapter_id' => $this->chapterId,
            'actor_id' => $this->userId,
            'so_id' => $so->id,
            'committed_at' => '2026-11-26T10:00:00.000000Z',
            'lines' => [[
                'so_line_id' => $line->id,
                'variant_id' => $this->variantId,
                'unit_id' => $this->unitId,
                'quantity_scale' => 0,
                'requested_quantity' => '4',
                'protection_mode' => 'replenished_backorder_protected',
                'preferred_lot_ids' => [$lot->id],
            ]],
            'candidate_lots' => [],
        ]);

        $this->assertSame('ready', $res['outcome']);
        $this->assertSame('backorder_replenished_protected', $res['reservations'][0]['status']);

        // 4 protected, 6 excess stockroom units remain completely free
        $views = app(StockViewQueryService::class)->getRawMetrics($this->chapterId, $this->variantId, 'sale');
        $this->assertSame(4.0, $views['so_reserved']);
        $this->assertSame(6.0, $views['available_to_allocate']);

        // Mismatched unit rejected
        $badUnit = $participant->reserveSoStock([
            'chapter_id' => $this->chapterId,
            'actor_id' => $this->userId,
            'so_id' => $so->id,
            'committed_at' => '2026-11-26T10:00:00.000000Z',
            'lines' => [[
                'so_line_id' => $line->id,
                'variant_id' => $this->variantId,
                'unit_id' => (string) Str::uuid(),
                'quantity_scale' => 0,
                'requested_quantity' => '1',
                'protection_mode' => 'unpaid_rsv01',
                'preferred_lot_ids' => [$lot->id],
            ]],
            'candidate_lots' => [],
        ]);
        $this->assertSame('rejected', $badUnit['outcome']);
        $this->assertSame('lot_ineligible_for_sale', $badUnit['rejection_code']);
    }

    public function test_consume_participant_validates_protection_holds_partial_intervals_and_does_not_deduct_physical_lot(): void
    {
        $lot = $this->seedLot(5, 'LOT-CONSUME');
        [$so, $line] = $this->seedOrderWithLine('5');
        $reserve = app(ReserveSoStockParticipantInterface::class);
        $consume = app(ConsumeSoReservationParticipantInterface::class);
        $transitions = app(SoDemandTransitionService::class);
        $now = CarbonImmutable::parse('2026-11-26T12:00:00Z');

        $reserved = $reserve->reserveSoStock([
            'chapter_id' => $this->chapterId,
            'actor_id' => $this->userId,
            'so_id' => $so->id,
            'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'lines' => [[
                'so_line_id' => $line->id,
                'variant_id' => $this->variantId,
                'unit_id' => $this->unitId,
                'quantity_scale' => 0,
                'requested_quantity' => '5',
                'protection_mode' => 'unpaid_rsv01',
                'preferred_lot_ids' => [],
            ]],
            'candidate_lots' => [],
        ]);
        $resId = $reserved['reservations'][0]['reservation_id'];

        // 1. Reject consumption while reserved_unpaid
        $unpaidReject = $consume->consumeSoReservation([
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'items' => [[
                'reservation_id' => $resId,
                'so_line_id' => $line->id,
                'consume_quantity' => '2',
                'intervals' => [[
                    'lot_id' => $lot->id,
                    'basis_segment_id' => $lot->basis_segment_id,
                    'offset_quantity' => '0',
                    'quantity' => '2',
                ]],
            ]],
        ]);
        $this->assertSame('rejected', $unpaidReject['outcome']);
        $this->assertSame('reservation_not_protected', $unpaidReject['rejection_code']);

        // 2. Promote ALL 5 units via payment protection
        $transitions->promotePaidProtectedReservations($this->chapterId, $so->id, [$line->id => '5'], (string) Str::uuid(), $now);

        // 3. Place a hold on [4, 5) -> attempting to consume [3, 5) is rejected due to overlapping hold
        $hold = StockHold::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId,
            'reason_code' => 'damage_review', 'reason' => 'Hold unit 4..5', 'status' => 'active',
            'placed_by_user_id' => $this->userId, 'version' => 1,
        ]);
        $holdRange = StockHoldRange::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'hold_id' => $hold->id,
            'lot_id' => $lot->id, 'basis_segment_id' => $lot->basis_segment_id,
            'offset_quantity' => '4', 'quantity' => '1',
        ]);
        $heldReject = $consume->consumeSoReservation([
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'items' => [[
                'reservation_id' => $resId,
                'so_line_id' => $line->id,
                'consume_quantity' => '2',
                'intervals' => [[
                    'lot_id' => $lot->id,
                    'basis_segment_id' => $lot->basis_segment_id,
                    'offset_quantity' => '3',
                    'quantity' => '2',
                ]],
            ]],
        ]);
        $this->assertSame('rejected', $heldReject['outcome']);
        $this->assertSame('interval_quantity_exceeded', $heldReject['rejection_code']);
        $holdRange->delete();
        $hold->delete();

        // 4. Consume front [0, 2) -> active interval must advance to offset 2, remaining 3
        $front = $consume->consumeSoReservation([
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'items' => [[
                'reservation_id' => $resId,
                'so_line_id' => $line->id,
                'consume_quantity' => '2',
                'intervals' => [[
                    'lot_id' => $lot->id,
                    'basis_segment_id' => $lot->basis_segment_id,
                    'offset_quantity' => '0',
                    'quantity' => '2',
                ]],
            ]],
        ]);
        $this->assertSame('ready', $front['outcome']);
        $interval = SoReservationLotInterval::where('so_reservation_id', $resId)->sole();
        $this->assertSame(2.0, (float) $interval->offset_quantity);
        $this->assertSame(2.0, (float) $interval->consumed_quantity);

        // Re-consuming already-consumed offset [0, 1) must be rejected
        $replayOffset = $consume->consumeSoReservation([
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'items' => [[
                'reservation_id' => $resId,
                'so_line_id' => $line->id,
                'consume_quantity' => '1',
                'intervals' => [[
                    'lot_id' => $lot->id,
                    'basis_segment_id' => $lot->basis_segment_id,
                    'offset_quantity' => '0',
                    'quantity' => '1',
                ]],
            ]],
        ]);
        $this->assertSame('rejected', $replayOffset['outcome']);

        // 5. Consume interior [3, 4) from [2, 5) -> splits cleanly leaving [2, 3) and [4, 5)
        $mid = $consume->consumeSoReservation([
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'items' => [[
                'reservation_id' => $resId,
                'so_line_id' => $line->id,
                'consume_quantity' => '1',
                'intervals' => [[
                    'lot_id' => $lot->id,
                    'basis_segment_id' => $lot->basis_segment_id,
                    'offset_quantity' => '3',
                    'quantity' => '1',
                ]],
            ]],
        ]);
        $this->assertSame('ready', $mid['outcome']);
        $activeSlices = SoReservationLotInterval::where('so_reservation_id', $resId)->where('status', 'active')->orderBy('offset_quantity')->get();
        $this->assertCount(2, $activeSlices);
        $this->assertSame(2.0, (float) $activeSlices[0]->offset_quantity);
        $this->assertSame(4.0, (float) $activeSlices[1]->offset_quantity);

        // 6. Consume remaining [2, 3) and [4, 5) -> reservation consumed, line fulfilled, physical lot untouched
        $finish = $consume->consumeSoReservation([
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'items' => [[
                'reservation_id' => $resId,
                'so_line_id' => $line->id,
                'consume_quantity' => '2',
                'intervals' => [
                    ['lot_id' => $lot->id, 'basis_segment_id' => $lot->basis_segment_id, 'offset_quantity' => '2', 'quantity' => '1'],
                    ['lot_id' => $lot->id, 'basis_segment_id' => $lot->basis_segment_id, 'offset_quantity' => '4', 'quantity' => '1'],
                ],
            ]],
        ]);
        $this->assertSame('ready', $finish['outcome']);
        $this->assertSame('consumed', $finish['consumed_items'][0]['reservation_status_after']);
        $this->assertSame('fulfilled', $finish['consumed_items'][0]['line_demand_state_after']);
        // Physical quantity_on_hand belongs to Efren's release posting, not consumeSoReservation
        $this->assertSame(5.0, (float) $lot->fresh()->quantity_on_hand);
    }

    public function test_demand_transition_partial_floor_split_unpaid_expiry_and_backorder_lapse_obligation(): void
    {
        $lot = $this->seedLot(5, 'LOT-SPLIT');
        [$so, $line] = $this->seedOrderWithLine('5');
        $reserve = app(ReserveSoStockParticipantInterface::class);
        $transitions = app(SoDemandTransitionService::class);
        $now = CarbonImmutable::parse('2026-11-26T14:00:00Z');

        $reserved = $reserve->reserveSoStock([
            'chapter_id' => $this->chapterId,
            'actor_id' => $this->userId,
            'so_id' => $so->id,
            'committed_at' => $now->format('Y-m-d\TH:i:s.u\Z'),
            'lines' => [[
                'so_line_id' => $line->id,
                'variant_id' => $this->variantId,
                'unit_id' => $this->unitId,
                'quantity_scale' => 0,
                'requested_quantity' => '5',
                'protection_mode' => 'unpaid_rsv01',
                'preferred_lot_ids' => [],
            ]],
            'candidate_lots' => [],
        ]);
        $origResId = $reserved['reservations'][0]['reservation_id'];

        // Floor payment covers 2 of 5 -> splits into 2 reserved_paid_protected + 3 reserved_unpaid
        $transitions->promotePaidProtectedReservations($this->chapterId, $so->id, [$line->id => '2'], (string) Str::uuid(), $now);

        $protected = SoStockReservation::where('so_line_id', $line->id)->where('status', 'reserved_paid_protected')->sole();
        $remainingUnpaid = SoStockReservation::where('so_line_id', $line->id)->where('status', 'reserved_unpaid')->sole();
        $this->assertSame(2.0, (float) $protected->quantity_active);
        $this->assertSame(3.0, (float) $remainingUnpaid->quantity_active);

        // Expiring unpaid reservation releases ONLY the 3 unpaid units and preserves the 2 protected units
        $expired = $transitions->expireUnpaidReservation($this->chapterId, $remainingUnpaid->id, $now->addHours(49));
        $this->assertTrue($expired['expired']);
        $this->assertSame('3', $expired['released_quantity']);
        $this->assertSame('payment_hold_reservation_expired', $expired['demand_state']);
        $this->assertSame('payment_hold_reservation_expired', $line->fresh()->demand_state);
        $this->assertSame(2.0, (float) $line->fresh()->reserved_quantity);
        $this->assertSame(2.0, (float) $protected->fresh()->quantity_active);
        $this->assertSame(3.0, app(StockViewQueryService::class)->getRawMetrics($this->chapterId, $this->variantId, 'sale')['available_to_allocate']);

        // Protected reservation ignores expiry call
        $noop = $transitions->expireUnpaidReservation($this->chapterId, $protected->id, $now->addHours(49));
        $this->assertFalse($noop['expired']);

        // Separate line: partial backorder deposit followed by funding window lapse creates Stage 4 FinancialResolutionObligation
        [$so2, $line2] = $this->seedOrderWithLine('4', 'backorder_awaiting_deposit');
        $line2->update(['approved_procurement_cost_php' => '500.00', 'accepted_backorder_quantity' => '4', 'shortage_quantity' => '4']);
        $orId = (string) Str::uuid();
        $partialLine = $transitions->recordBackorderFundingProgress($this->chapterId, $line2->id, '200.00', [$orId], $now);
        $this->assertSame('backorder_awaiting_deposit', $partialLine->demand_state);

        $lapsed = $transitions->expireBackorderFundingWindow($this->chapterId, $line2->id, $now->addHours(49), [$orId]);
        $this->assertSame('backorder_unfunded_lapsed', $lapsed->demand_state);
        $obl = FinancialResolutionObligation::where('so_id', $so2->id)->where('so_line_id', $line2->id)->sole();
        $this->assertSame('partial_deposit_unfunded_lapse', $obl->kind);
        $this->assertSame('200.00', (string) $obl->amount_php);
        $this->assertTrue((bool) $so2->fresh()->blocks_so_closure);
    }
}
