<?php

namespace Tests\Feature\Stage3;

use App\Http\Resources\BuyerResource;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\SalesOrder;
use App\Models\SalesOrderHistory;
use App\Models\SalesOrderLine;
use App\Models\SoStockReservation;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class DemandSplitTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $foreignChapterId;

    private string $officerId;

    private string $reviewerId;

    private string $unitId;

    private string $locationId;

    private string $shirtVariantId;

    private string $hoodieVariantId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chapterId = (string) Str::uuid();
        $this->foreignChapterId = (string) Str::uuid();
        $this->officerId = (string) Str::uuid();
        $this->reviewerId = (string) Str::uuid();
        $this->unitId = (string) Str::uuid();
        $this->locationId = (string) Str::uuid();
        $this->shirtVariantId = (string) Str::uuid();
        $this->hoodieVariantId = (string) Str::uuid();

        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-SPLIT', 'name' => 'Cebu Chapter', 'status' => 'live', 'version' => 1]);
        Chapter::create(['id' => $this->foreignChapterId, 'code' => 'MNL-02', 'name' => 'Manila Chapter', 'status' => 'live', 'version' => 1]);

        foreach ([$this->officerId => 'sales.split@example.invalid', $this->reviewerId => 'sales.rev@example.invalid'] as $uid => $email) {
            User::create([
                'id' => $uid,
                'public_id' => $email,
                'name' => 'Sales User',
                'email' => $email,
                'password_hash' => hash('sha256', 'Password123!'),
                'status' => 'active',
                'version' => 1,
            ]);
            foreach ([$this->chapterId, $this->foreignChapterId] as $cid) {
                ChapterMembership::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $cid,
                    'user_id' => $uid,
                    'membership_status' => 'active',
                    'version' => 1,
                ]);
            }
        }

        foreach ([$this->chapterId, $this->foreignChapterId] as $cid) {
            DutyGrant::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $cid,
                'user_id' => $this->officerId,
                'duty_code' => 'SALES_OFFICER',
                'status' => 'active',
                'is_alternate' => false,
                'valid_from' => CarbonImmutable::parse('2026-01-01T00:00:00Z'),
                'version' => 1,
            ]);
        }

        CatalogueUnit::create([
            'id' => $this->unitId,
            'chapter_id' => $this->chapterId,
            'code' => 'PCS',
            'name' => 'Pieces',
            'quantity_kind' => 'piece',
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);

        $itemId = (string) Str::uuid();
        CatalogueItem::create([
            'id' => $itemId,
            'chapter_id' => $this->chapterId,
            'code' => 'ITEM-APPAREL',
            'name' => 'Chapter Apparel',
            'unit_id' => $this->unitId,
            'state' => 'active',
            'material_version' => 1,
        ]);

        CatalogueVariant::create([
            'id' => $this->shirtVariantId,
            'chapter_id' => $this->chapterId,
            'item_id' => $itemId,
            'code' => 'VAR-SHIRT-M-BLU',
            'sku' => 'VAR-SHIRT-M-BLU',
            'name' => 'Shirt M Blue',
            'label' => 'Shirt M Blue',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);

        CatalogueVariant::create([
            'id' => $this->hoodieVariantId,
            'chapter_id' => $this->chapterId,
            'item_id' => $itemId,
            'code' => 'VAR-HOODIE-L',
            'sku' => 'VAR-HOODIE-L',
            'name' => 'Hoodie L',
            'label' => 'Hoodie L',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);

        CatalogueLocation::create([
            'id' => $this->locationId,
            'chapter_id' => $this->chapterId,
            'code' => 'LOC-MAIN',
            'name' => 'Main Stockroom',
            'kind' => 'stockroom',
            'state' => 'active',
            'material_version' => 1,
        ]);
    }

    private function seedApprovedOrder(string $variantId, string $qty): SalesOrder
    {
        $buyer = Buyer::create([
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'status' => 'active',
            'display_name' => 'St. Ignatius Parish',
            'name' => 'St. Ignatius Parish',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->officerId,
        ]);

        $so = SalesOrder::create([
            'chapter_id' => $this->chapterId,
            'so_number' => 'SO-2026-'.random_int(100000, 999999),
            'so_reference' => 'SO-2026-'.random_int(100000, 999999),
            'buyer_id' => $buyer->id,
            'buyer_snapshot' => BuyerResource::snapshot($buyer),
            'order_kind' => 'standard',
            'status' => 'approved',
            'version' => 1,
            'material_version' => 1,
            'currency' => 'PHP',
            'gross_total_php' => '2500.00',
            'discount_total_php' => '0.00',
            'net_total_php' => '2500.00',
            'price_policy_status' => 'bound_from_stage1_price',
            'prepared_by' => $this->officerId,
            'created_by' => $this->officerId,
            'approved_by' => $this->reviewerId,
            'financial_resolution_status' => 'none',
            'blocks_so_closure' => false,
        ]);

        SalesOrderLine::create([
            'so_id' => $so->id,
            'line_number' => 1,
            'variant_id' => $variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'ordered_quantity' => $qty,
            'discount_percent' => '0.00',
            'approved_unit_price_php' => '250.00',
            'effective_unit_price_php' => '250.00',
            'line_net_php' => (string) BigDecimal::of($qty)->multipliedBy('250.00')->toScale(2),
            'unit_price' => 250.00,
            'line_total' => (float) (string) BigDecimal::of($qty)->multipliedBy('250.00')->toScale(2),
            'demand_state' => 'unsplit',
            'material_version' => 1,
        ]);

        return $so->fresh(['lines']);
    }

    private function seedUsableStock(string $variantId, int $qty): void
    {
        app(PhysicalPostingService::class)->createPosting(
            $this->chapterId,
            'IPC',
            (string) Str::uuid(),
            $this->officerId,
            [[
                'variant_id' => $variantId,
                'unit_id' => $this->unitId,
                'location_id' => $this->locationId,
                'condition' => 'USABLE',
                'custody' => 'STOCKROOM',
                'lot_code' => 'LOT-'.substr((string) Str::uuid(), 0, 6),
                'quantity' => $qty,
            ]]
        );
    }

    public function test_deterministic_reservation_splits_available_stock_with_48h_rsv01_expiry(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-03T09:00:00.000000Z'));
        $this->seedUsableStock($this->shirtVariantId, 6);
        $so = $this->seedApprovedOrder($this->shirtVariantId, '10');

        $res = $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/reservations", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'mode' => 'deterministic',
                'targets' => [],
            ])
            ->assertOk()
            ->assertJsonPath('data.lines.0.reserved_quantity', '6')
            ->assertJsonPath('data.lines.0.shortage_quantity', '4')
            ->assertJsonPath('data.lines.0.demand_state', 'reserved_unpaid')
            ->json('data');

        $lineId = $res['lines'][0]['id'];
        $this->assertDatabaseHas('so_stock_reservations', [
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_line_id' => $lineId,
            'status' => 'reserved_unpaid',
            'quantity_active' => 6,
        ]);
        $reservation = SoStockReservation::where('so_id', $so->id)->firstOrFail();
        $this->assertSame('2026-11-05T09:00:00.000000Z', $reservation->rsv_01_expires_at?->utc()->format('Y-m-d\TH:i:s.u\Z'));

        // Legacy placeholder endpoints must stay removed (404)
        $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/split-demand", [])
            ->assertNotFound();
        $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/contact-logs", [])
            ->assertNotFound();
    }

    public function test_buyer_acceptance_backorder_decline_communications_and_chapter_scoping(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-03T10:00:00.000000Z'));
        $this->seedUsableStock($this->shirtVariantId, 6);
        $so = $this->seedApprovedOrder($this->shirtVariantId, '10');
        $lineId = $so->lines->first()->id;

        $reserved = $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/reservations", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'mode' => 'deterministic',
                'targets' => [],
            ])
            ->assertOk()
            ->json('data');

        // Communication logged append-only at parent version
        $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/communications", [
                'expected_so_version' => $reserved['version'],
                'channel' => 'phone',
                'purpose' => 'shortage_lead_time_notice',
                'outcome' => 'reached_confirmed',
                'communicated_at' => '2026-11-03T10:30:00.000000Z',
                'summary' => 'Customer agreed to backorder wait time.',
                'next_follow_up_at' => null,
            ])
            ->assertCreated()
            ->assertJsonPath('data.channel', 'phone');

        SalesOrderLine::findOrFail($lineId)->update(['approved_procurement_cost_php' => '300.00']);

        // Record backorder acceptance -> sets rsv_04_funding_expires_at = accepted_at + 48h
        $accepted = $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/acceptance", [
                'expected_version' => $reserved['version'],
                'expected_material_version' => $reserved['material_version'],
                'decision' => 'backorder',
                'accepted_at' => '2026-11-03T11:00:00.000000Z',
                'channel' => 'phone',
                'evidence_id' => null,
                'evidence_version_id' => null,
                'evidence_sha256' => null,
                'line_decisions' => [[
                    'so_line_id' => $lineId,
                    'accepted_available_quantity' => '6',
                    'accepted_backorder_quantity' => '4',
                    'declined_quantity' => '0',
                ]],
                'notes' => 'Backorder accepted.',
            ])
            ->assertOk()
            ->assertJsonPath('data.lines.0.demand_state', 'backorder_awaiting_deposit')
            ->assertJsonPath('data.lines.0.rsv_04_funding_expires_at', '2026-11-05T11:00:00.000000Z')
            ->json('data');

        // Cross-chapter scoping returns 404
        $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->foreignChapterId}/sales-orders/{$so->id}/acceptance", [
                'expected_version' => $accepted['version'],
                'expected_material_version' => $accepted['material_version'],
                'decision' => 'decline',
                'accepted_at' => '2026-11-03T11:05:00.000000Z',
                'channel' => 'phone',
                'evidence_id' => null,
                'evidence_version_id' => null,
                'evidence_sha256' => null,
                'line_decisions' => [[
                    'so_line_id' => $lineId,
                    'accepted_available_quantity' => '0',
                    'accepted_backorder_quantity' => '0',
                    'declined_quantity' => '10',
                ]],
                'notes' => null,
            ])
            ->assertNotFound();

        // Decline on a fresh split SO releases unpaid reservation & cancels SO (per x-stage3-so-transitions)
        $this->seedUsableStock($this->hoodieVariantId, 4);
        $soDecline = $this->seedApprovedOrder($this->hoodieVariantId, '10');
        $declineLineId = $soDecline->lines->first()->id;
        $declReserved = $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soDecline->id}/reservations", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'mode' => 'deterministic',
                'targets' => [],
            ])
            ->assertOk()
            ->json('data');

        $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soDecline->id}/acceptance", [
                'expected_version' => $declReserved['version'],
                'expected_material_version' => $declReserved['material_version'],
                'decision' => 'decline',
                'accepted_at' => '2026-11-03T11:10:00.000000Z',
                'channel' => 'phone',
                'evidence_id' => null,
                'evidence_version_id' => null,
                'evidence_sha256' => null,
                'line_decisions' => [[
                    'so_line_id' => $declineLineId,
                    'accepted_available_quantity' => '0',
                    'accepted_backorder_quantity' => '0',
                    'declined_quantity' => '10',
                ]],
                'notes' => 'Customer declined backorder terms.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.lines.0.reserved_quantity', '0');

        $this->assertSame(0, SoStockReservation::where('so_id', $soDecline->id)->where('status', 'reserved_unpaid')->count());
        $this->assertSame(1, SalesOrderHistory::where('so_id', $soDecline->id)->where('to_status', 'canceled')->count());
    }
}
