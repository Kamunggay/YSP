<?php

namespace Tests\Feature\Stage2;

use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\Donation;
use App\Models\InventoryLot;
use App\Models\PurchaseOrder;
use App\Models\ReceivingDiscrepancy;
use App\Models\ReceivingHold;
use App\Models\ReceivingReport;
use App\Models\ReceivingReportLine;
use App\Models\Repf;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Notifications\NotificationSubjectRead;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Tests\Feature\Concerns\ConnectsToNotificationGateway;
use Tests\TestCase;

class Stage2NotificationDeliveryTest extends TestCase
{
    use ConnectsToNotificationGateway;
    use DatabaseTruncation;

    private const PASSWORD = 'synthetic stage2 notification password';

    protected function setUp(): void
    {
        if (! getenv('NOTIFICATION_TEST_GATEWAY')) {
            $this->markTestSkipped('Requires the isolated gateway, Reverb and MySQL test services.');
        }

        parent::setUp();
        $this->useNotificationGateway();
    }

    public function test_stage2_outbox_delivers_all_events_with_closed_envelopes_and_revocation_fencing(): void
    {
        $chapter = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'SYN-S2WS', 'name' => 'Stage 2 Reverb Chapter', 'status' => 'live']);
        $reader = $this->officer($chapter, ['INVENTORY', 'RECEIVING', 'PURCHASING', 'CHAPTER_HEAD']);
        $denied = $this->officer($chapter, ['SALES_OFFICER']);
        $membershipVictim = $this->officer($chapter, ['INVENTORY']);
        $accountVictim = $this->officer($chapter, ['RECEIVING']);

        $unit = CatalogueUnit::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'code' => 'PCS', 'name' => 'Pieces', 'quantity_kind' => 'counted', 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1]);
        $item = CatalogueItem::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'code' => 'ITEM', 'name' => 'Item', 'unit_id' => $unit->id, 'state' => 'active', 'is_active' => true, 'material_version' => 1]);
        $variant = CatalogueVariant::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'item_id' => $item->id, 'unit_id' => $unit->id, 'code' => 'VAR-1', 'sku' => 'VAR-1', 'name' => 'Var 1', 'label' => 'Var 1', 'quantity_scale' => 0, 'state' => 'active', 'is_active' => true, 'material_version' => 1]);
        $location = CatalogueLocation::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'code' => 'STK-1', 'name' => 'Stockroom', 'kind' => 'stockroom', 'custodian_id' => $reader->id, 'state' => 'active', 'material_version' => 1]);

        $repf = Repf::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'prepared_by' => $reader->id, 'status' => 'draft', 'version' => 1, 'material_version' => 1]);
        $po = PurchaseOrder::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'repf_id' => $repf->id, 'supplier_selection_id' => (string) Str::uuid(),
            'prepared_by' => $reader->id, 'status' => 'draft', 'version' => 1, 'material_version' => 1,
            'supplier' => ['supplier_name' => 'Vendor', 'supplier_subtype' => 'wholesaler', 'contact_reference' => 'v@example.invalid', 'supplier_reference' => 'V1'],
            'delivery_location' => 'Stockroom', 'expected_delivery_date' => '2026-12-20', 'payment_and_delivery_terms' => 'Net 15', 'total_amount_php' => '100.00',
        ]);
        $donation = Donation::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'prepared_by' => $reader->id, 'status' => 'draft', 'version' => 1, 'material_version' => 1,
            'donor_name' => 'Donor', 'valuation_policy_id' => (string) Str::uuid(), 'valuation_policy_version' => 1,
            'valuation_policy' => ['rounding_mode' => 'half_up'], 'pledged_total_value_php' => '100.00',
        ]);
        $sourceLineId = (string) Str::uuid();
        $rm = ReceivingReport::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'status' => 'draft', 'version' => 1, 'material_version' => 1,
            'source_kind' => 'po', 'source_id' => $po->id, 'source_reference' => 'PO-1', 'source_material_version' => 1,
            'location_id' => $location->id, 'prepared_by' => $reader->id,
        ]);
        $rmLine = ReceivingReportLine::create([
            'id' => (string) Str::uuid(), 'rm_id' => $rm->id, 'source_line_id' => $sourceLineId, 'line_number' => 1,
            'variant_id' => $variant->id, 'unit_id' => $unit->id, 'quantity_scale' => 0, 'delivered_quantity' => '1.000000',
        ]);
        $disc = ReceivingDiscrepancy::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'rm_id' => $rm->id, 'rm_line_id' => $rmLine->id,
            'source_kind' => 'po', 'source_id' => $po->id, 'source_line_id' => $sourceLineId,
            'variant_id' => $variant->id, 'unit_id' => $unit->id, 'quantity_scale' => 0,
            'damaged_quantity' => '0.000000', 'rejected_quantity' => '1.000000', 'status' => 'open', 'version' => 1, 'material_version' => 1,
            'discrepancy_notes' => 'Damaged',
        ]);
        $hold = ReceivingHold::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'status' => 'held', 'version' => 1, 'material_version' => 1,
            'arrived_at' => now('UTC'), 'holding_location_id' => $location->id, 'carrier_or_sender_name' => 'Carrier', 'sender_kind' => 'carrier',
            'hold_reason' => 'No PO', 'items' => [['variant_id' => $variant->id, 'unit_id' => $unit->id, 'item_description' => 'Box', 'arrived_quantity' => '1', 'condition_notes' => 'Intact']],
            'recorded_by' => $reader->id,
        ]);
        $lot = InventoryLot::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'variant_id' => $variant->id, 'unit_id' => $unit->id, 'location_id' => $location->id,
            'lot_code' => 'LOT-NOTIF-1', 'source_kind' => 'da_rm', 'source_type' => 'da_rm', 'source_id' => $rm->id,
            'origin_source_id' => $donation->id, 'origin_source_line_id' => $sourceLineId, 'historical_variant_label' => 'Var 1',
            'condition' => 'USABLE', 'custody' => 'STOCKROOM', 'quantity_on_hand' => '5.000000', 'original_quantity' => '5.000000', 'quantity_scale' => 0,
            'stock_version' => 1, 'material_version' => 1, 'immediately_allocatable' => true, 'basis_segment_id' => (string) Str::uuid(),
            'segments' => [], 'restrictions_json' => ['state' => 'unrestricted'],
        ]);

        $readerCookies = $this->signIn($reader);
        $deniedCookies = $this->signIn($denied);
        $memberCookies = $this->signIn($membershipVictim);
        $accountCookies = $this->signIn($accountVictim);

        [$readerSocket, $readerId] = $this->connect($readerCookies);
        [$deniedSocket, $deniedId] = $this->connect($deniedCookies);
        [$memberSocket, $memberId] = $this->connect($memberCookies);
        [$accountSocket, $accountId] = $this->connect($accountCookies);

        $authPath = "/api/v1/chapters/{$chapter->id}/notification-subscriptions/authorize";
        $readerChannel = "private-stage1.chapter.{$chapter->id}.user.{$reader->id}";
        $this->subscribe($readerSocket, $authPath, ['socket_id' => $readerId, 'channel_name' => $readerChannel], $readerCookies);
        $this->subscribe($deniedSocket, $authPath, ['socket_id' => $deniedId, 'channel_name' => "private-stage1.chapter.{$chapter->id}.user.{$denied->id}"], $deniedCookies);
        $this->subscribe($memberSocket, $authPath, ['socket_id' => $memberId, 'channel_name' => "private-stage1.chapter.{$chapter->id}.user.{$membershipVictim->id}"], $memberCookies);
        $this->subscribe($accountSocket, $authPath, ['socket_id' => $accountId, 'channel_name' => "private-stage1.chapter.{$chapter->id}.user.{$accountVictim->id}"], $accountCookies);

        $outbox = app(DomainNotificationOutboxService::class);
        $subjectRead = app(NotificationSubjectRead::class);

        // 1. Rolled-back Stage 2 intent emits nothing
        DB::beginTransaction();
        $rolledBack = $outbox->recordIntent('stage2.repf.changed.v1', $chapter->id, $repf->id, 1, 1);
        DB::rollBack();
        $this->assertDatabaseMissing('domain_notification_outbox', ['id' => $rolledBack->id]);
        $this->assertQuiet($readerSocket);

        // 2. Commit all 6 Stage 2 events + co-emitted stage1.stock-lot.changed.v1
        $specs = [
            ['stage2.repf.changed.v1', 'repf', $repf->id],
            ['stage2.purchase-order.changed.v1', 'purchase_order', $po->id],
            ['stage2.donation.changed.v1', 'donation', $donation->id],
            ['stage2.receiving-report.changed.v1', 'receiving_report', $rm->id],
            ['stage2.receiving-discrepancy.changed.v1', 'receiving_discrepancy', $disc->id],
            ['stage2.receiving-hold.changed.v1', 'receiving_hold', $hold->id],
            ['stage1.stock-lot.changed.v1', 'stock_lot', $lot->id],
        ];

        $events = [];
        DB::transaction(function () use ($outbox, $chapter, $specs, &$events): void {
            foreach ($specs as [$eventName, , $resourceId]) {
                $events[$eventName] = $outbox->recordIntent($eventName, $chapter->id, $resourceId, 1, 1)->fresh();
            }
        });

        // Quiet before dispatch
        $this->assertQuiet($readerSocket);
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));

        $receivedByEvent = [];
        for ($i = 0; $i < count($specs); $i++) {
            $wire = $this->receive($readerSocket);
            $this->assertNotNull($wire);
            $this->assertSame($readerChannel, $wire['channel']);
            $decoded = json_decode($wire['data'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertEqualsCanonicalizing([
                'event_id', 'event_name', 'chapter_id', 'resource_kind',
                'resource_id', 'resource_version', 'material_version', 'committed_at',
            ], array_keys($decoded));
            $receivedByEvent[$wire['event']] = $decoded;
        }

        foreach ($specs as [$eventName, $kind, $resourceId]) {
            $this->assertArrayHasKey($eventName, $receivedByEvent);
            $this->assertSame($kind, $receivedByEvent[$eventName]['resource_kind']);
            $this->assertSame($resourceId, $receivedByEvent[$eventName]['resource_id']);
            $this->assertSame($chapter->id, $receivedByEvent[$eventName]['chapter_id']);
            $this->assertSame($events[$eventName]->id, $receivedByEvent[$eventName]['event_id']);
            DB::transaction(function () use ($subjectRead, $reader, $denied, $events, $eventName): void {
                $this->assertTrue($subjectRead->allows($reader, $events[$eventName]));
                $this->assertFalse($subjectRead->allows($denied, $events[$eventName]));
            });
        }

        // Denied SALES_OFFICER socket receives zero Stage 2 events
        $this->assertQuiet($deniedSocket);

        // Drain step-2 events already delivered to active victim sockets before revoking them
        $this->assertGreaterThan(0, $this->drainFrames($memberSocket));
        $this->assertGreaterThan(0, $this->drainFrames($accountSocket));

        // 3. Immediate dispatch revocation fencing:
        // A) Duty revocation fences reader before dispatch
        $reader->dutyGrants()->update(['status' => 'revoked', 'version' => 2]);
        // B) Membership revocation fences membershipVictim before dispatch
        $membershipVictim->memberships()->update(['membership_status' => 'revoked', 'version' => 2]);
        // C) Account deactivation fences accountVictim before dispatch
        $accountVictim->update(['status' => 'disabled', 'version' => 2]);

        DB::transaction(function () use ($outbox, $chapter, $repf, $donation, $hold): void {
            $outbox->recordIntent('stage2.repf.changed.v1', $chapter->id, $repf->id, 2, 1);
            $outbox->recordIntent('stage2.donation.changed.v1', $chapter->id, $donation->id, 2, 1);
            $outbox->recordIntent('stage2.receiving-hold.changed.v1', $chapter->id, $hold->id, 2, 1);
        });
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        $this->assertFenced($readerSocket);
        $this->assertFenced($memberSocket);
        $this->assertFenced($accountSocket);

        fclose($readerSocket);
        fclose($deniedSocket);
        fclose($memberSocket);
        fclose($accountSocket);
    }

    public function test_sales_order_commit_reaches_an_independent_authorized_session(): void
    {
        $chapter = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'SYN-S3WS', 'name' => 'Stage 3 Reverb Chapter', 'status' => 'live']);
        $writer = $this->officer($chapter, ['SALES_OFFICER']);
        $reader = $this->officer($chapter, ['SALES_OFFICER']);
        $denied = $this->officer($chapter, ['COMMITTEE_REQUESTER']);
        $buyer = Buyer::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'buyer_type' => 'external', 'status' => 'active',
            'display_name' => 'Buyer', 'name' => 'Buyer', 'created_by' => $writer->id,
        ]);
        $so = SalesOrder::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'buyer_id' => $buyer->id, 'status' => 'approved',
            'so_number' => 'SO-SOCKET', 'so_reference' => 'SO-SOCKET', 'created_by' => $writer->id,
            'version' => 1, 'material_version' => 1,
        ]);
        $line = SalesOrderLine::create([
            'id' => (string) Str::uuid(), 'so_id' => $so->id, 'variant_id' => (string) Str::uuid(), 'unit_id' => (string) Str::uuid(),
            'line_number' => 1, 'ordered_quantity' => '2', 'shortage_quantity' => '2',
            'unit_price' => '10.00', 'line_total' => '20.00',
            'effective_unit_price_php' => '10.00', 'line_net_php' => '20.00',
            'demand_state' => 'backorder_awaiting_deposit',
        ]);

        $base = "/api/v1/chapters/{$chapter->id}";
        $authPath = "{$base}/notification-subscriptions/authorize";
        $writerCookies = $this->signIn($writer);
        $readerCookies = $this->signIn($reader);
        $deniedCookies = $this->signIn($denied);
        $this->assertSame(200, $this->http($readerCookies)->get("{$base}/sales-orders/{$so->id}")->status());
        $this->assertSame(403, $this->http($deniedCookies)->get("{$base}/sales-orders/{$so->id}")->status());
        [$readerSocket, $readerId] = $this->connect($readerCookies);
        [$deniedSocket, $deniedId] = $this->connect($deniedCookies);
        $readerChannel = "private-stage1.chapter.{$chapter->id}.user.{$reader->id}";
        $this->subscribe($readerSocket, $authPath, ['socket_id' => $readerId, 'channel_name' => $readerChannel], $readerCookies);
        $this->subscribe($deniedSocket, $authPath, [
            'socket_id' => $deniedId,
            'channel_name' => "private-stage1.chapter.{$chapter->id}.user.{$denied->id}",
        ], $deniedCookies);

        $payload = [
            'expected_version' => 1, 'expected_material_version' => 1,
            'reason' => 'Buyer canceled the backorder.', 'cancel_line_ids' => [$line->id],
        ];
        $cancel = fn (array $cookies, array $body) => $this->http($cookies, ['X-Action-Key' => (string) Str::uuid()])
            ->post("{$base}/sales-orders/{$so->id}/cancel", $body);
        $this->assertSame(403, $cancel($deniedCookies, $payload)->status());
        $this->assertSame(409, $cancel($writerCookies, array_replace($payload, ['expected_version' => 2]))->status());

        DB::beginTransaction();
        app(DomainNotificationOutboxService::class)->recordIntent('stage3.sales-order.changed.v1', $chapter->id, $so->id, 2, 1);
        DB::rollBack();
        $this->assertDatabaseCount('domain_notification_outbox', 0);

        $response = $cancel($writerCookies, $payload);
        $this->assertSame(200, $response->status(), $response->body());
        $this->assertDatabaseCount('domain_notification_outbox', 1);
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        $wire = $this->receive($readerSocket);
        $this->assertNotNull($wire);
        $this->assertSame($readerChannel, $wire['channel']);
        $this->assertSame('stage3.sales-order.changed.v1', $wire['event']);
        $this->assertSame($so->id, json_decode($wire['data'], true, flags: JSON_THROW_ON_ERROR)['resource_id']);
        $this->assertQuiet($deniedSocket);
        fclose($readerSocket);
        fclose($deniedSocket);
    }

    private function officer(Chapter $chapter, array $duties): User
    {
        $user = User::create([
            'id' => (string) Str::uuid(),
            'name' => 'Stage 2 officer',
            'public_id' => (string) Str::uuid(),
            'email' => Str::uuid().'@example.invalid',
            'password_hash' => Hash::make(self::PASSWORD),
            'status' => 'active',
            'version' => 1,
        ]);
        $user->memberships()->create(['id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'membership_status' => 'active', 'version' => 1]);
        foreach ($duties as $duty) {
            $user->dutyGrants()->create(['id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'duty_code' => $duty, 'status' => 'active', 'version' => 1]);
        }
        if (array_intersect($duties, ['CHAPTER_HEAD', 'FINANCE', 'RF_APPROVER', 'SALES_REVIEWER', 'BUDGET_APPROVER']) !== []) {
            $user->mfaCredential()->create(['secret' => '', 'encrypted_seed' => TOTP::generate()->getSecret(), 'is_confirmed' => true]);
        }

        return $user;
    }
}
