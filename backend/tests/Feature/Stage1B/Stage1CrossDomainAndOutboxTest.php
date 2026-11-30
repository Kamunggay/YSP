<?php

namespace Tests\Feature\Stage1B;

use App\Http\Resources\BuyerResource;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\InventoryLot;
use App\Models\SalesOrder;
use App\Models\SalesOrderHistory;
use App\Models\SalesOrderLine;
use App\Models\SoStockReservation;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Notifications\DomainNotificationOutboxService;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage1CrossDomainAndOutboxTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $foreignChapterId;

    private string $userId;

    private string $otherUserId;

    private string $unitId;

    private string $itemId;

    private string $variantId;

    private string $locationId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chapterId = (string) Str::uuid();
        $this->foreignChapterId = (string) Str::uuid();
        $this->userId = (string) Str::uuid();
        $this->otherUserId = (string) Str::uuid();

        Chapter::create([
            'id' => $this->chapterId,
            'code' => 'SYN-CEB',
            'name' => 'Cebu Chapter',
            'status' => 'live',
            'version' => 1,
        ]);

        Chapter::create([
            'id' => $this->foreignChapterId,
            'code' => 'SYN-DVO',
            'name' => 'Davao Chapter',
            'status' => 'live',
            'version' => 1,
        ]);

        foreach ([$this->userId => 'user1@example.invalid', $this->otherUserId => 'user2@example.invalid'] as $uid => $email) {
            User::create([
                'id' => $uid,
                'public_id' => $email,
                'name' => 'Test User',
                'email' => $email,
                'password_hash' => hash('sha256', 'Pass123!'),
                'status' => 'active',
                'version' => 1,
            ]);
        }

        ChapterMembership::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'user_id' => $this->userId,
            'membership_status' => 'active',
            'version' => 1,
        ]);

        foreach (['INVENTORY_CUSTODIAN', 'INVENTORY', 'SALES_OFFICER', 'COMMITTEE_REQUESTER', 'RF_APPROVER'] as $duty) {
            DutyGrant::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $this->chapterId,
                'user_id' => $this->userId,
                'duty_code' => $duty,
                'status' => 'active',
                'valid_from' => now()->subDay(),
                'version' => 1,
            ]);
        }

        $this->unitId = (string) Str::uuid();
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

        $this->itemId = (string) Str::uuid();
        CatalogueItem::create([
            'id' => $this->itemId,
            'chapter_id' => $this->chapterId,
            'code' => 'ITEM-SHIRT',
            'name' => 'Chapter Shirt',
            'unit_id' => $this->unitId,
            'state' => 'active',
            'material_version' => 1,
        ]);

        $this->variantId = (string) Str::uuid();
        CatalogueVariant::create([
            'id' => $this->variantId,
            'chapter_id' => $this->chapterId,
            'item_id' => $this->itemId,
            'sku' => 'VAR-SHIRT-M',
            'name' => 'Chapter Shirt M',
            'label' => 'Chapter Shirt M',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);

        $this->locationId = (string) Str::uuid();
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

    public function test_live_sales_split_demand_without_override_and_so_cancel_release_and_print_escaping(): void
    {
        // Post 8 usable units into live inventory
        app(PhysicalPostingService::class)->createPosting(
            $this->chapterId,
            'IPC',
            (string) Str::uuid(),
            $this->userId,
            [[
                'variant_id' => $this->variantId,
                'unit_id' => $this->unitId,
                'location_id' => $this->locationId,
                'condition' => 'USABLE',
                'custody' => 'STOCKROOM',
                'lot_code' => 'LOT-SO-1',
                'quantity' => 8,
            ]]
        );

        $lot = InventoryLot::where('chapter_id', $this->chapterId)->firstOrFail();

        // Place an active hold on 2 units [0, 2) -> available_to_allocate becomes 6
        $this->asBrowserOfficer($this->userId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/stock-holds", [
                'targets' => [[
                    'stock_lot_id' => $lot->id,
                    'basis_segment_id' => $lot->basis_segment_id,
                    'offset_quantity' => '0',
                    'quantity' => '2',
                    'expected_lot_material_version' => $lot->material_version,
                    'expected_stock_version' => $lot->stock_version,
                ]],
                'reason_code' => 'damage_review',
                'reason' => '2 units held',
            ])->assertStatus(201);

        // Create buyer with XSS payload in name to verify print escaping
        $buyer = Buyer::create([
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'status' => 'active',
            'member_reference' => null,
            'display_name' => '<script>alert("xss")</script>Parish',
            'name' => '<script>alert("xss")</script>Parish',
            'phone' => '09170000001',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->userId,
        ]);

        $so = SalesOrder::create([
            'chapter_id' => $this->chapterId,
            'so_number' => 'SO-2026-000001',
            'so_reference' => 'SO-2026-000001',
            'buyer_id' => $buyer->id,
            'buyer_snapshot' => BuyerResource::snapshot($buyer),
            'order_kind' => 'standard',
            'order_date' => '2026-11-10',
            'target_delivery_date' => '2026-11-20',
            'status' => 'approved',
            'version' => 1,
            'material_version' => 1,
            'currency' => 'PHP',
            'gross_total_php' => '1000.00',
            'discount_total_php' => '0.00',
            'net_total_php' => '1000.00',
            'price_policy_status' => 'bound_from_stage1_price',
            'prepared_by' => $this->userId,
            'created_by' => $this->userId,
            'approved_by' => $this->otherUserId,
            'financial_resolution_status' => 'none',
            'blocks_so_closure' => false,
        ]);

        SalesOrderLine::create([
            'so_id' => $so->id,
            'line_number' => 1,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'ordered_quantity' => 10,
            'discount_percent' => '0.00',
            'approved_unit_price_php' => '100.00',
            'effective_unit_price_php' => '100.00',
            'line_net_php' => '1000.00',
            'unit_price' => 100.00,
            'line_total' => 1000.00,
            'demand_state' => 'unsplit',
            'material_version' => 1,
        ]);

        // Reserve against live inventory (6 available out of 8 because 2 are held)
        $this->asBrowserOfficer($this->userId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/reservations", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'mode' => 'deterministic',
                'targets' => [],
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.lines.0.reserved_quantity', '6')
            ->assertJsonPath('data.lines.0.shortage_quantity', '4');

        $this->assertEquals(0.0, app(StockViewQueryService::class)->getRawMetrics($this->chapterId, $this->variantId)['available_to_allocate']);

        // Print SO escapes HTML & sets security + no-store headers
        $printResp = $this->asBrowserOfficer($this->userId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/print")
            ->assertStatus(200);
        $this->assertStringContainsString('text/html', (string) $printResp->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $printResp->headers->get('Cache-Control'));
        $this->assertNotEmpty($printResp->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $printResp->headers->get('X-Content-Type-Options'));
        $html = (string) $printResp->getContent();
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);

        // Cancel SO -> releases active SO reservations, resets reserved_quantity=0, writes SalesOrderHistory
        $this->asBrowserOfficer($this->userId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/cancel", [
                'expected_version' => 2,
                'expected_material_version' => 2,
                'reason' => 'Buyer withdrew',
                'cancel_line_ids' => null,
            ])->assertStatus(200)
            ->assertJsonPath('data.status', 'canceled');

        $this->assertSame(0, SoStockReservation::where('so_id', $so->id)->where('status', 'reserved_unpaid')->count());
        $this->assertDatabaseHas('sales_order_lines', [
            'so_id' => $so->id,
            'reserved_quantity' => 0,
            'demand_state' => 'canceled',
        ]);
        $this->assertSame(1, SalesOrderHistory::where('so_id', $so->id)->where('action', 'canceled')->where('reason', 'Buyer withdrew')->count());
        $this->assertEquals(6.0, app(StockViewQueryService::class)->getRawMetrics($this->chapterId, $this->variantId)['available_to_allocate']);
    }

    public function test_catalogue_unit_quantity_identity_locked_after_stock_posting(): void
    {
        $unit = CatalogueUnit::findOrFail($this->unitId);
        $this->assertFalse($unit->quantity_identity_locked);

        app(PhysicalPostingService::class)->createPosting(
            $this->chapterId,
            'IPC',
            (string) Str::uuid(),
            $this->userId,
            [[
                'variant_id' => $this->variantId,
                'unit_id' => $this->unitId,
                'location_id' => $this->locationId,
                'condition' => 'USABLE',
                'custody' => 'STOCKROOM',
                'lot_code' => 'LOT-LOCK',
                'quantity' => 5,
            ]]
        );

        $this->assertTrue($unit->fresh()->quantity_identity_locked);

        $this->asBrowserOfficer($this->userId, (string) Str::uuid())
            ->putJson("/api/v1/chapters/{$this->chapterId}/catalogue/units/{$this->unitId}", [
                'expected_material_version' => 1,
                'quantity_kind' => 'measured',
                'quantity_scale' => 2,
                'reason' => 'Attempt illegal scale mutation',
            ])->assertStatus(422)
            ->assertJsonPath('error.code', 'quantity_identity_locked');
    }

    public function test_notification_subscription_auth_and_channel_fences(): void
    {
        config(['app.url' => $this->browserOrigin]);
        app('url')->useOrigin($this->browserOrigin);
        app('url')->forceScheme('https');

        Http::fake([
            '*/internal/notifications/authorize' => function ($request) {
                $body = json_decode((string) $request->body(), true) ?: [];
                if (($body['chapter_id'] ?? null) === $this->foreignChapterId) {
                    return Http::response([], 403);
                }

                return Http::response([
                    'auth' => 'ysp-stage1:'.str_repeat('a', 64),
                ], 200);
            },
        ]);

        // Unauthenticated (with valid pre-auth CSRF cookie) -> 401
        $csrfResp = $this->withHeaders(['Origin' => $this->browserOrigin, 'Accept' => 'application/json'])
            ->get('/api/v1/auth/csrf');
        $csrfResp->assertNoContent();
        $sessionCookie = collect($csrfResp->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'ysp_session');
        $xsrfCookie = collect($csrfResp->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'XSRF-TOKEN');

        $this->flushHeaders()
            ->withCredentials()
            ->withUnencryptedCookie('ysp_session', (string) $sessionCookie?->getValue())
            ->withHeaders([
                'Origin' => $this->browserOrigin,
                'Accept' => 'application/json',
                'X-XSRF-TOKEN' => (string) $xsrfCookie?->getValue(),
            ])
            ->postJson('/api/v1/auth/notification-subscriptions/authorize', [
                'socket_id' => '123.456',
                'channel_name' => "private-stage1.user.{$this->userId}",
            ])->assertStatus(401)
            ->assertJsonPath('error.code', 'unauthenticated');

        // Foreign user channel -> 403
        $this->asBrowserOfficer($this->userId)
            ->postJson('/api/v1/auth/notification-subscriptions/authorize', [
                'socket_id' => '123.456',
                'channel_name' => "private-stage1.user.{$this->otherUserId}",
            ])->assertStatus(403);

        // Wildcard channel -> 422 invalid_input
        $this->asBrowserOfficer($this->userId)
            ->postJson('/api/v1/auth/notification-subscriptions/authorize', [
                'socket_id' => '123.456',
                'channel_name' => 'private-stage1.user.*',
            ])->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_input');

        // Valid session channel -> 200 with Cache-Control: no-store
        $sessResp = $this->asBrowserOfficer($this->userId)
            ->postJson('/api/v1/auth/notification-subscriptions/authorize', [
                'socket_id' => '123.456',
                'channel_name' => "private-stage1.user.{$this->userId}",
            ])->assertStatus(200)
            ->assertJsonStructure(['auth']);
        $this->assertStringContainsString('no-store', (string) $sessResp->headers->get('Cache-Control'));

        // Valid chapter channel -> 200
        $chapResp = $this->asBrowserOfficer($this->userId)
            ->postJson("/api/v1/chapters/{$this->chapterId}/notification-subscriptions/authorize", [
                'socket_id' => '123.456',
                'channel_name' => "private-stage1.chapter.{$this->chapterId}.user.{$this->userId}",
            ])->assertStatus(200)
            ->assertJsonStructure(['auth']);
        $this->assertStringContainsString('no-store', (string) $chapResp->headers->get('Cache-Control'));

        // Non-member chapter channel -> 403
        $this->asBrowserOfficer($this->userId)
            ->postJson("/api/v1/chapters/{$this->foreignChapterId}/notification-subscriptions/authorize", [
                'socket_id' => '123.456',
                'channel_name' => "private-stage1.chapter.{$this->foreignChapterId}.user.{$this->userId}",
            ])->assertStatus(403);

        // Foreign chapter channel name inside authorized chapter -> 403
        $this->asBrowserOfficer($this->userId)
            ->postJson("/api/v1/chapters/{$this->chapterId}/notification-subscriptions/authorize", [
                'socket_id' => '123.456',
                'channel_name' => "private-stage1.chapter.{$this->foreignChapterId}.user.{$this->userId}",
            ])->assertStatus(403);
    }

    public function test_outbox_retains_committed_intent_and_writes_zero_rows_on_rollback(): void
    {
        /** @var DomainNotificationOutboxService $outbox */
        $outbox = app(DomainNotificationOutboxService::class);
        $resId = (string) Str::uuid();

        // 1. Rollback leaves ZERO outbox rows
        try {
            DB::transaction(function () use ($outbox, $resId) {
                $outbox->recordIntent('stage1.internal-rf.changed.v1', $this->chapterId, $resId, 1, 1);
                throw new Exception('Force rollback');
            });
        } catch (Exception) {
            // Expected
        }

        $this->assertSame(0, DomainNotificationOutbox::where('resource_id', $resId)->count());

        // 2. A committed intent waits for publication with the locked envelope.
        $committedResId = (string) Str::uuid();
        DB::transaction(function () use ($outbox, $committedResId) {
            $outbox->recordIntent('stage1.internal-rf.changed.v1', $this->chapterId, $committedResId, 2, 1);
        });

        $row = DomainNotificationOutbox::where('resource_id', $committedResId)->first();
        $this->assertNotNull($row);
        $this->assertSame('pending', $row->status);
        $this->assertNull($row->dispatched_at);
        $this->assertEqualsCanonicalizing([
            'event_name',
            'event_id',
            'committed_at',
            'chapter_id',
            'resource_kind',
            'resource_id',
            'resource_version',
            'material_version',
        ], array_keys($row->payload_json));

        $baseline = $outbox->recordIntent('stage1.opening-baseline.changed.v1', $this->chapterId, $this->chapterId, 4, 3);
        $this->assertNull($baseline->payload_json['resource_version']);
        $this->assertNull($baseline->payload_json['material_version']);
    }

    public function test_unauthenticated_chapter_requests_return_401(): void
    {
        $this->flushHeaders();

        $this->getJson("/api/v1/chapters/{$this->chapterId}/sales-orders")
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'unauthenticated');

        $this->get("/api/v1/chapters/{$this->chapterId}/stock", ['Accept' => 'application/json'])
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'unauthenticated');
    }
}
