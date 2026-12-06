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
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Ratchet\RFC6455\Messaging\Frame;
use Tests\TestCase;

class Stage2NotificationDeliveryTest extends TestCase
{
    use DatabaseTruncation;

    private const PASSWORD = 'synthetic stage2 notification password';

    private string $gateway;

    private string $origin;

    protected function setUp(): void
    {
        if (! getenv('NOTIFICATION_TEST_GATEWAY')) {
            $this->markTestSkipped('Requires the isolated gateway, Reverb and MySQL test services.');
        }

        parent::setUp();
        $this->gateway = rtrim(getenv('NOTIFICATION_TEST_GATEWAY'), '/');
        $this->origin = rtrim(config('app.url'), '/');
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

    public function test_stage4_committed_subjects_reach_only_current_authorized_subscribers(): void
    {
        $chapter = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'SYN-S4WS', 'name' => 'Stage 4 Reverb Chapter', 'status' => 'live']);
        $custodian = $this->officer($chapter, ['BOOTH_CUSTODIAN']);
        $unassigned = $this->officer($chapter, ['BOOTH_CUSTODIAN']);
        $denied = $this->officer($chapter, ['COMMITTEE_REQUESTER']);
        $reader = $this->officer($chapter, ['CHAPTER_HEAD']);
        $member = $this->officer($chapter, ['CHAPTER_HEAD']);
        $account = $this->officer($chapter, ['CHAPTER_HEAD']);

        $boothId = (string) Str::uuid();
        $saleId = (string) Str::uuid();
        $adjId = (string) Str::uuid();
        $eventId = (string) Str::uuid();
        $scope = ['chapter_id' => $chapter->id, 'booth_id' => $boothId];
        DB::table('booths')->insert([
            'id' => $boothId, 'chapter_id' => $chapter->id, 'event_id' => $eventId,
            'name' => 'Reverb booth', 'location_id' => (string) Str::uuid(), 'status' => 'trading',
            'prepared_by' => $custodian->id, 'custodian_id' => $custodian->id, 'cashier_id' => $custodian->id,
            'opens_at' => now(), 'closes_at' => now()->addHour(), 'remittance_due_at' => now()->addDay(),
            'prices_json' => '[]',
        ]);
        DB::table('booth_sales')->insert($scope + [
            'id' => $saleId, 'event_id' => $eventId, 'entry_mode' => 'live', 'recorded_by' => $custodian->id,
            'original_sold_at' => now(), 'entered_at' => now(), 'receipt_reference' => 'OR-REVERB',
            'electronic_or_issued' => true, 'payment_json' => '{}', 'total_php' => '5.00',
        ]);
        DB::table('adjs')->insert($scope + [
            'id' => $adjId, 'adj_kind' => 'booth_count_variance', 'status' => 'pending_recount',
            'prepared_by' => $reader->id, 'affected_custodian_user_ids_json' => json_encode([$custodian->id]),
            'source_json' => '{}', 'lines_json' => '[]', 'reason' => 'Variance', 'movement_ids_json' => '[]', 'followups_json' => '[]',
        ]);

        $base = "/api/v1/chapters/{$chapter->id}";
        $specs = [
            'stage4.booth.changed.v1' => ['booth', $boothId, "booths/{$boothId}"],
            'stage4.booth-sale.changed.v1' => ['booth_sale', $saleId, "booths/{$boothId}/sales/{$saleId}"],
            'stage4.adj.changed.v1' => ['adj', $adjId, "adjs/{$adjId}"],
        ];
        $sockets = [];
        foreach ([$reader, $member, $account, $unassigned, $denied] as $officer) {
            $cookies = $this->signIn($officer);
            [$socket, $socketId] = $this->connect($cookies);
            $channel = "private-stage1.chapter.{$chapter->id}.user.{$officer->id}";
            $this->subscribe($socket, "{$base}/notification-subscriptions/authorize", [
                'socket_id' => $socketId, 'channel_name' => $channel,
            ], $cookies);
            $sockets[$officer->id] = [$socket, $channel];
            foreach ($specs as [, , $path]) {
                $response = $this->http($cookies)->get("{$base}/{$path}");
                $this->assertSame(! in_array($officer, [$unassigned, $denied], true), $response->successful(), $response->body());
            }
        }

        $outbox = app(DomainNotificationOutboxService::class);
        $record = function (int $version) use ($outbox, $chapter, $specs): array {
            $events = [];
            foreach ($specs as $name => [, $id]) {
                $events[$name] = $outbox->recordIntent($name, $chapter->id, $id, $version, 1);
            }

            return $events;
        };

        DB::beginTransaction();
        $record(1);
        DB::rollBack();
        $this->assertDatabaseCount('domain_notification_outbox', 0);
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        $this->assertQuiet($sockets[$reader->id][0]);

        $events = DB::transaction(fn () => $record(1));
        $subjectRead = app(NotificationSubjectRead::class);
        foreach ($events as $event) {
            $this->assertTrue($subjectRead->allows($reader, $event));
            $this->assertFalse($subjectRead->allows($unassigned, $event));
            $this->assertFalse($subjectRead->allows($denied, $event));
        }

        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        foreach ([$reader, $member, $account] as $recipient) {
            [$socket, $channel] = $sockets[$recipient->id];
            $seen = [];
            foreach ($specs as $_) {
                $wire = $this->receive($socket);
                $this->assertNotNull($wire);
                $this->assertSame($channel, $wire['channel']);
                $notice = json_decode($wire['data'], true, flags: JSON_THROW_ON_ERROR);
                $event = $events[$wire['event']];
                $this->assertSame($event->id, $notice['event_id']);
                $this->assertSame($event->resource_id, $notice['resource_id']);
                $this->assertSame($chapter->id, $notice['chapter_id']);
                $this->assertSame($specs[$wire['event']][0], $notice['resource_kind']);
                $seen[] = $wire['event'];
            }
            $this->assertEqualsCanonicalizing(array_keys($specs), $seen);
        }
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        foreach ($sockets as [$socket]) {
            $this->assertQuiet($socket);
        }

        $writer = $this->officer($chapter, ['INVENTORY', 'CHAPTER_HEAD']);
        $cookies = $this->signIn($writer);
        $cancel = fn (int $version, string $key) => $this->http($cookies, ['X-Action-Key' => $key])
            ->post("{$base}/adjs/{$adjId}/cancel", ['expected_version' => $version, 'reason' => 'Duplicate variance']);
        $failed = $cancel(2, (string) Str::uuid());
        $this->assertSame(409, $failed->status(), $failed->body());
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        $this->assertQuiet($sockets[$reader->id][0]);

        $key = (string) Str::uuid();
        $canceled = $cancel(1, $key);
        $this->assertSame(200, $canceled->status(), $canceled->body());
        $this->assertSame('canceled', $canceled->json('data.status'));
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        foreach ([$reader, $member, $account] as $recipient) {
            $wire = $this->receive($sockets[$recipient->id][0]);
            $this->assertSame('stage4.adj.changed.v1', $wire['event'] ?? null);
        }
        $replayed = $cancel(1, $key);
        $this->assertSame('true', $replayed->header('X-Action-Replayed'));
        $this->assertSame($canceled->json(), $replayed->json());
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        foreach ($sockets as [$socket]) {
            $this->assertQuiet($socket);
        }

        $reader->dutyGrants()->update(['status' => 'revoked', 'version' => 2]);
        $member->memberships()->update(['membership_status' => 'revoked', 'version' => 2]);
        $account->update(['status' => 'disabled', 'version' => 2]);
        [$control, $controlId] = $this->connect($cookies);
        $this->subscribe($control, "{$base}/notification-subscriptions/authorize", [
            'socket_id' => $controlId, 'channel_name' => "private-stage1.chapter.{$chapter->id}.user.{$writer->id}",
        ], $cookies);
        DB::transaction(fn () => $record(3));
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        $seen = [];
        foreach ($specs as $_) {
            $seen[] = $this->receive($control)['event'] ?? null;
        }
        $this->assertEqualsCanonicalizing(array_keys($specs), $seen);
        fclose($control);
        foreach ([$reader, $member, $account] as $revoked) {
            $this->assertFenced($sockets[$revoked->id][0]);
        }
        foreach ([$unassigned, $denied] as $unauthorized) {
            $this->assertQuiet($sockets[$unauthorized->id][0]);
        }
        foreach ($sockets as [$socket]) {
            fclose($socket);
        }
    }

    private function signIn(User $user): array
    {
        $anonymous = $this->http()->get('/api/v1/auth/csrf');
        $this->assertSame(204, $anonymous->status(), $anonymous->body());
        $signed = $this->http($this->cookies($anonymous), ['X-Action-Key' => (string) Str::uuid()])
            ->post('/api/v1/auth/sign-in', ['login' => $user->email, 'password' => self::PASSWORD]);
        $this->assertSame(200, $signed->status(), $signed->body());
        if ($signed->json('data.next_step') === 'challenge_authenticator') {
            $seed = (string) $user->mfaCredential()->where('is_confirmed', true)->value('encrypted_seed');
            $signed = $this->http($this->cookies($signed), ['X-Action-Key' => (string) Str::uuid()])
                ->post('/api/v1/auth/authenticator/challenge', ['authenticator_code' => TOTP::createFromSecret($seed)->at(now()->timestamp)]);
            $this->assertSame(200, $signed->status(), $signed->body());
        }
        $this->assertNull($signed->json('data.next_step'), $signed->body());

        return $this->cookies($signed);
    }

    private function cookies(Response $response): array
    {
        $result = [];
        foreach ($response->toPsrResponse()->getHeader('Set-Cookie') as $header) {
            [$name, $value] = explode('=', explode(';', $header, 2)[0], 2);
            $result[$name] = rawurldecode($value);
        }

        return $result;
    }

    private function http(array $cookies = [], array $headers = []): PendingRequest
    {
        $header = $headers + [
            'Host' => $this->authority(), 'Origin' => $this->origin, 'Sec-Fetch-Site' => 'same-origin',
            'X-XSRF-TOKEN' => $cookies['XSRF-TOKEN'] ?? '',
        ];
        if ($cookies !== []) {
            $header['Cookie'] = 'ysp_session='.$cookies['ysp_session'].'; XSRF-TOKEN='.$cookies['XSRF-TOKEN'];
        }

        return Http::baseUrl($this->gateway)->withOptions(['verify' => false])->timeout(10)->acceptJson()->withHeaders($header);
    }

    private function authority(): string
    {
        return substr($this->origin, strpos($this->origin, '://') + 3);
    }

    private function connect(array $cookies): array
    {
        $secure = str_starts_with($this->gateway, 'https://');
        $host = parse_url($this->gateway, PHP_URL_HOST);
        $port = parse_url($this->gateway, PHP_URL_PORT) ?: ($secure ? 443 : 80);
        $socket = stream_socket_client(($secure ? 'tls://' : 'tcp://')."{$host}:{$port}", timeout: 4,
            context: stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]));
        $this->assertIsResource($socket);
        stream_set_timeout($socket, 4);
        $key = base64_encode(random_bytes(16));
        $app = config('notifications.app_key');
        fwrite($socket, "GET /app/{$app}?protocol=7 HTTP/1.1\r\nHost: ".$this->authority()
            ."\r\nOrigin: {$this->origin}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Version: 13\r\n"
            ."Sec-WebSocket-Key: {$key}\r\nCookie: ysp_session={$cookies['ysp_session']}\r\n\r\n");
        $this->assertStringContainsString('101', fgets($socket));
        while (($line = fgets($socket)) !== false && $line !== "\r\n") {
        }
        $established = $this->receive($socket);
        $this->assertSame('pusher:connection_established', $established['event'] ?? null, json_encode($established));

        return [$socket, json_decode($established['data'], true, flags: JSON_THROW_ON_ERROR)['socket_id']];
    }

    private function subscribe($socket, string $path, array $body, array $cookies): void
    {
        $response = $this->http($cookies)->post($path, $body);
        $this->assertSame(200, $response->status(), $response->body());
        $signature = $response->json();
        $this->send($socket, 'pusher:subscribe', ['channel' => $body['channel_name'], ...$signature]);
        $this->assertSame('pusher_internal:subscription_succeeded', $this->receive($socket)['event']);
    }

    private function send($socket, string $event, array $data): void
    {
        fwrite($socket, (new Frame(json_encode(['event' => $event, 'data' => $data], JSON_THROW_ON_ERROR)))->maskPayload()->getContents());
    }

    private function receive($socket): ?array
    {
        $header = stream_get_contents($socket, 2);
        if (! $header || strlen($header) !== 2 || (ord($header[0]) & 0xF) === 8) {
            return null;
        }

        $length = ord($header[1]) & 0x7F;
        if ($length === 126) {
            $length = unpack('n', stream_get_contents($socket, 2))[1];
        }

        return json_decode(stream_get_contents($socket, $length), true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertQuiet($socket): void
    {
        $read = [$socket];
        $write = $except = [];
        $ready = stream_select($read, $write, $except, 0, 250000);
        if ($ready !== 0) {
            $this->assertSame(0, $ready, 'Unexpected frame: '.json_encode($this->receive($socket)));
        }
        $this->assertSame(0, $ready);
    }

    private function assertFenced($socket): void
    {
        $read = [$socket];
        $write = $except = [];
        $ready = stream_select($read, $write, $except, 0, 250000);
        if ($ready === 0) {
            return;
        }
        $frame = $this->receive($socket);
        $this->assertNull($frame, 'Unexpected frame on fenced socket: '.json_encode($frame));
        $this->assertFalse(stream_get_meta_data($socket)['timed_out']);
    }

    private function drainFrames($socket): int
    {
        $count = 0;
        while (true) {
            $read = [$socket];
            $write = $except = [];
            if (stream_select($read, $write, $except, 0, 250000) !== 1) {
                break;
            }
            $this->assertNotNull($this->receive($socket));
            $count++;
        }

        return $count;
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
