<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4B;

use App\Models\ActionReceipt;
use App\Models\Adj;
use App\Models\AuditLog;
use App\Models\Booth;
use App\Models\BoothCount;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\EvidenceBinding;
use App\Models\EvidenceRecord;
use App\Models\FinancialResolutionObligation;
use App\Models\InternalRf;
use App\Models\InternalRfLine;
use App\Models\InventoryLot;
use App\Models\InventoryPosting;
use App\Models\PolicyRecord;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\ReceivingReport;
use App\Models\Repf;
use App\Models\RepfLine;
use App\Models\RfReservationAllocation;
use App\Models\SalesOrder;
use App\Models\SalesOrderVersion;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Models\StockReservation;
use App\Models\SupplierFollowup;
use App\Models\SupplierFollowupHistory;
use App\Models\User;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Notifications\NotificationSubjectRead;
use App\Services\Sales\BoothReconciliationReadService;
use App\Services\Shared\CanonicalJson;
use App\Services\Stage4\BoothReconciliationDataSourceInterface;
use App\Services\Stage4\SupplierObligationClosureCoordinator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use OTPHP\TOTP;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\Feature\Concerns\ConnectsToNotificationGateway;
use Tests\Feature\Concerns\RunsOverlappingMysqlWorkers;
use Tests\Feature\Concerns\UploadsStage4Evidence;
use Tests\TestCase;

final class Stage4BBoothCloseoutAndAdjTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use ConnectsToNotificationGateway;
    use RefreshDatabase { connectionsToTransact as private transactionalTestConnections; }
    use RunsOverlappingMysqlWorkers;
    use UploadsStage4Evidence;

    private const PASSWORD = 'synthetic stage4 notification password';

    private bool $liveNotifications = false;

    private bool $supplierClosure = false;

    private string $chapterId;

    private string $otherChapterId;

    private string $eventId;

    private string $stockroomLocationId;

    private string $boothLocationId;

    private string $unitId;

    private string $variantId;

    private string $custodianId;

    private string $cashierId;

    private string $headId;

    private string $financeId;

    private string $inventoryId;

    private string $dispatchId;

    private string $reviewerId;

    private string $requesterId;

    private string $cashAccountId;

    private string $gcashAccountId;

    private CarbonImmutable $boothOpen;

    private CarbonImmutable $boothClose;

    protected function setUp(): void
    {
        $this->liveNotifications = $this->name() === 'test_stage4_committed_subjects_reach_only_current_authorized_subscribers';
        if ($this->liveNotifications && ! getenv('NOTIFICATION_TEST_GATEWAY')) {
            $this->markTestSkipped('Requires the isolated gateway, Reverb and MySQL test services.');
        }
        $this->supplierClosure = $this->name() === 'test_supplier_followup_closes_funded_obligation_after_both_legs';
        if ($this->supplierClosure || $this->liveNotifications) {
            RefreshDatabaseState::$migrated = false;
        }
        parent::setUp();
        if ($this->supplierClosure || $this->liveNotifications) {
            RefreshDatabaseState::$migrated = false;
        }
        if ($this->liveNotifications) {
            $this->useNotificationGateway();
        }

        Storage::fake('evidence');
        $this->browserOrigin = 'https://stage4b.example.invalid';
        config(['app.url' => $this->browserOrigin]);
        app('url')->useOrigin($this->browserOrigin);
        app('url')->forceScheme('https');

        $this->boothOpen = CarbonImmutable::now('UTC')->subHours(2);
        $this->boothClose = CarbonImmutable::now('UTC')->addHours(4);

        $chapter = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'CEB', 'name' => 'YSP Cebu', 'status' => 'active']);
        $this->chapterId = $chapter->id;
        $other = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'DVO', 'name' => 'YSP Davao', 'status' => 'active']);
        $this->otherChapterId = $other->id;

        $this->eventId = (string) Str::uuid();
        DB::table('chapter_events')->insert([
            'id' => $this->eventId,
            'chapter_id' => $this->chapterId,
            'code' => 'EVT-4B',
            'name' => 'Stage 4B Booth Event',
            'status' => 'active',
            'starts_at' => $this->boothOpen->subDay(),
            'ends_at' => $this->boothClose->addDay(),
        ]);

        $this->unitId = CatalogueUnit::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'PCS',
            'name' => 'Piece',
            'quantity_kind' => 'piece',
            'quantity_scale' => 0,
            'state' => 'active',
        ])->id;
        $item = CatalogueItem::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'SHIRT',
            'name' => 'YSP Event Shirt',
            'unit_id' => $this->unitId,
            'state' => 'active',
        ]);
        $this->variantId = CatalogueVariant::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'item_id' => $item->id,
            'unit_id' => $this->unitId,
            'sku' => 'SHIRT-4B',
            'label' => 'Event Shirt Medium',
            'quantity_scale' => 0,
            'state' => 'active',
        ])->id;

        $this->stockroomLocationId = CatalogueLocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'MAIN',
            'name' => 'Main Stockroom',
            'kind' => 'stockroom',
            'is_active' => true,
            'state' => 'active',
        ])->id;
        $this->boothLocationId = CatalogueLocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'BTH-4B',
            'name' => 'Main Fair Booth',
            'kind' => 'booth',
            'is_active' => true,
            'state' => 'active',
        ])->id;

        $this->custodianId = $this->seedOfficer($this->chapterId, ['BOOTH_CUSTODIAN'], 'Custodian');
        $this->cashierId = $this->seedOfficer($this->chapterId, ['BOOTH_CASHIER'], 'Cashier');
        $this->headId = $this->seedOfficer($this->chapterId, ['CHAPTER_HEAD'], 'Chapter Head');
        $this->financeId = $this->seedOfficer($this->chapterId, ['FINANCE'], 'Finance');
        $this->inventoryId = $this->seedOfficer($this->chapterId, ['INVENTORY'], 'Inventory');
        $this->dispatchId = $this->seedOfficer($this->chapterId, ['DISPATCH'], 'Dispatch');
        $this->reviewerId = $this->seedOfficer($this->chapterId, ['INDEPENDENT_REVIEWER'], 'Reviewer');
        $this->requesterId = $this->seedOfficer($this->chapterId, ['COMMITTEE_REQUESTER', 'RF_APPROVER'], 'Requester');

        $this->cashAccountId = (string) Str::uuid();
        $this->gcashAccountId = (string) Str::uuid();
        $this->seedEffectivePolicies();
    }

    protected function connectionsToTransact(): array
    {
        // Reverb and the gateway must see committed rows for this test.
        return $this->liveNotifications || $this->supplierClosure ? [] : $this->transactionalTestConnections();
    }

    public function test_ac05_exact_100_30_70_reconciliation_and_clean_closure(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $booth = $this->createCheckedOutBooth($base, '100', ['34', '33', '33']);
        $boothId = $booth['id'];

        // Issue PHP 2,000.00 float and record 30 cash sales (30 * 50.00 = 1500.00).
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/float-movements", [
                'expected_booth_version' => (int) $booth['version'],
                'direction' => 'issue',
                'amount_php' => '2000.00',
                'transferred_at' => $this->utc($this->boothOpen),
            ])->assertCreated();

        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '30']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '1500.00',
                    'payer_name' => 'Walk-in Buyer',
                    'received_at' => $this->utc($this->boothOpen->addMinutes(10)),
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                ],
            ])->assertCreated();

        $boothVer = (int) Booth::findOrFail($boothId)->version;

        // Current custodian/cashier (even if holding INVENTORY) must be rejected with 403 independence_required on closing count.
        DutyGrant::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $this->custodianId,
            'duty_code' => 'INVENTORY', 'status' => 'active', 'is_alternate' => false,
            'valid_from' => now('UTC')->subDay(), 'valid_until' => null,
        ]);
        $countEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->reviewerId, 'booth_count_sheet', $boothId, withInk: true);
        $countPayload = [
            'expected_booth_version' => $boothVer,
            'counted_at' => $this->utc($this->boothOpen->addHours(2)),
            'lines' => [[
                'variant_id' => $this->variantId,
                'usable_quantity' => '70',
                'damaged_quantity' => '0',
                'unexplained_quantity' => '0',
                'condition' => '70 clean units verified.',
            ]],
            'evidence' => $countEv,
        ];
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/counts", $countPayload)
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'independence_required');

        $countRes = $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/counts", $countPayload)
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store');
        $countId = $countRes->json('data.id');
        $this->assertSame('70', $countRes->json('data.lines.0.expected_quantity'));
        $this->assertNull($countRes->json('data.lines.0.damage_adj_id'));
        $this->assertNull($countRes->json('data.lines.0.variance_adj_id'));

        $this->asBrowserOfficer($this->inventoryId)
            ->get("{$base}/booths/{$boothId}/counts")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Prepare return of 70, cancel once to verify IS_AR retention + entitlement release, then re-prepare.
        $boothLots = InventoryLot::where('chapter_id', $this->chapterId)
            ->where('location_id', $this->boothLocationId)
            ->where('custody', 'BOOTH')
            ->get();
        $this->assertCount(3, $boothLots);
        $eligibility = fn (InventoryLot $lot) => $this->asBrowserOfficer($this->inventoryId)
            ->getJson("{$base}/stock/lots/{$lot->id}/eligibility?intended_use=booth_custody&event_id={$this->eventId}")
            ->assertOk()->assertHeader('Cache-Control', 'no-store')->json('data.free_intervals');
        $lines = $boothLots->map(function (InventoryLot $lot) use ($eligibility): array {
            $ranges = $eligibility($lot);
            $this->assertCount(1, $ranges);
            $range = $ranges[0];
            $this->assertSame($lot->basis_segment_id, $range['basis_segment_id']);
            $this->assertSame((string) (int) $lot->quantity_on_hand, $range['quantity']);
            $this->assertSame((string) ($lot->original_quantity - $lot->quantity_on_hand), $range['offset_quantity']);

            return [
                'variant_id' => $this->variantId,
                'lot_id' => $lot->id,
                'quantity' => $range['quantity'],
                'ranges' => [['stock_lot_id' => $lot->id, ...$range]],
            ];
        });
        $this->assertSame(70, $lines->sum('quantity'));
        $retPayload = [
            'expected_booth_version' => (int) Booth::findOrFail($boothId)->version,
            'count_id' => $countId,
            'stockroom_receiver_id' => $this->dispatchId,
            'lines' => $lines->all(),
        ];

        $ret1 = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns", $retPayload)
            ->assertCreated();
        $ret1Ref = $ret1->json('data.material.reference');
        foreach ($boothLots as $lot) {
            $this->assertSame([], $eligibility($lot));
        }
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns/{$ret1->json('data.id')}/cancel", [
                'expected_version' => 1,
                'reason' => 'Re-prepare after receiver verification.',
            ])->assertOk()
            ->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.material.reference', $ret1Ref);

        $ret2 = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns", $retPayload)
            ->assertCreated();
        $ret2Id = $ret2->json('data.id');
        $this->assertNotSame($ret1Ref, $ret2->json('data.material.reference'));

        // Reject blank canvas and wrong receiver before matching with valid canvas signature.
        $blankCanvas = $this->uploadAndPickPngEvidence($this->chapterId, $this->dispatchId, 'booth_return_acknowledgment', $ret2Id, withInk: false);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns/{$ret2Id}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'canvas_signature',
                'recipient_id' => $this->dispatchId,
                'acknowledged_at' => $this->utc($this->boothOpen->addHours(2)),
                'snapshot' => $ret2->json('data.snapshot'),
                'bytes' => $blankCanvas,
            ])->assertStatus(409)
            ->assertJsonPath('error.code', 'evidence_invalid');

        $inkCanvas = $this->uploadAndPickPngEvidence($this->chapterId, $this->dispatchId, 'booth_return_acknowledgment', $ret2Id, withInk: true);
        $acknowledgment = [
            'expected_version' => 1,
            'mode' => 'canvas_signature',
            'recipient_id' => $this->dispatchId,
            'acknowledged_at' => $this->utc($this->boothOpen->addHours(2)),
            'snapshot' => $ret2->json('data.snapshot'),
            'bytes' => $inkCanvas,
        ];
        foreach ([
            ['sha256' => str_repeat('0', 64)] + $acknowledgment['snapshot'],
            ['target' => ['purpose' => 'booth_return_acknowledgment']],
            ['extra' => true] + $acknowledgment['snapshot'],
        ] as $forgedSnapshot) {
            $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
                ->postJson("{$base}/booths/{$boothId}/returns/{$ret2Id}/acknowledgments", ['snapshot' => $forgedSnapshot] + $acknowledgment)
                ->assertConflict()->assertJsonPath('error.code', 'evidence_mismatch')
                ->assertJsonPath('current.id', $ret2Id);
        }

        $tampered = $acknowledgment;
        $tampered['bytes']['attachments'][0]['sha256'] = str_repeat('0', 64);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns/{$ret2Id}/acknowledgments", $tampered)
            ->assertConflict()->assertJsonPath('current.status', 'prepared');

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns/{$ret2Id}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'canvas_signature',
                'recipient_id' => $this->inventoryId,
                'acknowledged_at' => $this->utc($this->boothOpen->addHours(2)),
                'snapshot' => $ret2->json('data.snapshot'),
                'bytes' => $inkCanvas,
            ])->assertStatus(409)
            ->assertJsonPath('error.code', 'evidence_mismatch');

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns/{$ret2Id}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'canvas_signature',
                'recipient_id' => $this->dispatchId,
                'acknowledged_at' => $this->utc($this->boothOpen->addHours(2)),
                'snapshot' => $ret2->json('data.snapshot'),
                'bytes' => $inkCanvas,
            ])->assertOk()
            ->assertJsonPath('data.status', 'acknowledgment_matched');

        $postingsBefore = InventoryPosting::count();
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns/{$ret2Id}/post", ['expected_version' => 2])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');

        $this->assertSame($postingsBefore + 1, InventoryPosting::count());
        $this->assertSame('0', (string) (int) InventoryLot::where('chapter_id', $this->chapterId)->where('location_id', $this->boothLocationId)->where('custody', 'BOOTH')->sum('quantity_on_hand'));
        $this->assertSame('70', (string) (int) InventoryLot::where('chapter_id', $this->chapterId)->where('custody', 'STOCKROOM')->where('condition', 'USABLE')->sum('quantity_on_hand'));

        foreach ($boothLots as $lot) {
            $this->assertSame([], $eligibility($lot));
        }
        $blocked = $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/close", ['expected_version' => (int) Booth::findOrFail($boothId)->version])
            ->assertConflict()
            ->assertJsonPath('error.code', 'booth_closure_blocked');
        $codes = array_column($blocked->json('closure_blockers'), 'code');
        $this->assertContains('cash_unreconciled', $codes);
        $this->assertContains('independent_review_missing', $codes);

        $date = now('Asia/Manila')->toDateString();
        $reportLines = $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/reports/booths?date_from={$date}&date_to={$date}&booth_id={$boothId}")
            ->assertOk()->assertJsonCount(3, 'booths.0.checkouts.0.lines')->json('booths.0.checkouts.0.lines');
        $this->assertEqualsCanonicalizing(['34', '33', '33'], array_column($reportLines, 'actual_quantity'));

        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/reports/booths/print?date_from={$date}&date_to={$date}&booth_id={$boothId}")
            ->assertOk()->assertSee('Posted Stock Checkouts')->assertSee('<td>34</td>', false);

        // Protected HTML print omits raw evidence URLs / signature images.
        $print = $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/booths/{$boothId}/returns/{$ret2Id}/print")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringNotContainsString('<img', $print->getContent());

        // Return PHP 2,000.00 float + remit PHP 1,500.00 cash + sign independent closeout review -> closeBooth cleanly.
        $boothVer = (int) Booth::findOrFail($boothId)->version;
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/float-movements", [
                'expected_booth_version' => $boothVer,
                'direction' => 'return',
                'amount_php' => '2000.00',
                'transferred_at' => $this->utc($this->boothOpen->addHours(3)),
            ])->assertCreated();

        $remEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->financeId, 'booth_remittance_proof', $boothId, withInk: true);
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/remittances", [
                'expected_booth_version' => $boothVer + 1,
                'channel' => 'cash',
                'amount_php' => '1500.00',
                'transfer_reference' => 'CASH-AC05-01',
                'verified_at' => $this->utc($this->boothOpen->addHours(3)),
                'evidence' => $remEv,
            ])->assertCreated();

        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/closeout-review", [
                'expected_booth_version' => $boothVer + 2,
                'actual_counted_cash_php' => '0.00',
            ])->assertCreated();

        $beforeClose = DomainNotificationOutbox::count();
        $closeRes = $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/close", ['expected_version' => $boothVer + 2])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');

        $linkedRf = InternalRf::where('chapter_id', $this->chapterId)->where('booth_id', $boothId)->firstOrFail();
        $this->assertNotNull($linkedRf->closed_at);
        $this->assertSame($beforeClose + 2, DomainNotificationOutbox::count());
        $this->assertSame('stage1.internal-rf.changed.v1', DomainNotificationOutbox::where('resource_id', $linkedRf->id)
            ->where('resource_version', $linkedRf->version)->sole()->event_name);
        $this->assertSame('stage4.booth.changed.v1', DomainNotificationOutbox::where('resource_id', $boothId)
            ->where('resource_version', $closeRes->json('data.version'))->sole()->event_name);
        $this->assertSame('fulfilled', $linkedRf->fulfillment_status);
        $this->assertSame('closed', $closeRes->json('data.status'));
    }

    public function test_ac06_good_returns_post_while_damage_variance_manual_or_and_remittance_block_closure(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $booth = $this->createCheckedOutBooth($base, '71');
        $boothId = $booth['id'];

        // Allocate manual OR 101..105, record manual sale on 101 (cash 50.00) and verify_tail 104 unused -> missing 102, 103.
        $bookRes = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/manual-or-books", [
                'series_prefix' => 'M4B',
                'start_number' => 101,
                'end_number' => 105,
                'issued_to_user_id' => $this->cashierId,
            ])->assertCreated();
        $bookId = $bookRes->json('data.id');

        $slipEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '50.00',
                    'payer_name' => 'Manual Buyer',
                    'received_at' => $this->utc($this->boothOpen->addMinutes(15)),
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 101,
                'original_sold_at' => $this->utc($this->boothOpen->addMinutes(15)),
                'evidence' => $slipEv,
            ])->assertCreated();

        $soldDate = $this->boothOpen->addMinutes(15)->setTimezone('Asia/Manila')->toDateString();
        $reportPath = "{$base}/reports/booths";
        $saleWindow = "date_from={$soldDate}&date_to={$soldDate}";
        $reportSale = $this->asBrowserOfficer($this->financeId)->get("{$reportPath}?{$saleWindow}")
            ->assertOk()->assertJsonPath('booths.0.booth_id', $boothId)
            ->assertJsonPath('booths.0.sales.0.entry_mode', 'manual_outage')
            ->json('booths.0.sales.0');
        $this->assertSame($this->utc($this->boothOpen->addMinutes(15)), $reportSale['original_sold_at']);
        $this->assertNotSame($reportSale['original_sold_at'], $reportSale['entered_at']);

        DB::table('chapter_events')->where('id', $this->eventId)->update([
            'starts_at' => '2020-01-01 00:00:00', 'ends_at' => '2020-01-02 00:00:00',
        ]);
        DB::table('booth_checkouts')->where('booth_id', $boothId)->update(['posted_at' => '2020-01-01 01:00:00']);
        DB::table('booth_manual_or_books')->where('booth_id', $boothId)->update([
            'allocated_at' => '2020-01-01 01:00:00', 'updated_at' => '2020-01-01 01:00:00',
        ]);
        DB::table('booth_manual_or_slips')->where('booth_id', $boothId)->update(['recorded_at' => '2020-01-01 01:00:00']);
        $entry = $this->boothOpen->addDays(2);
        $entryDate = $entry->setTimezone('Asia/Manila')->toDateString();
        DB::table('booth_sales')->where('booth_id', $boothId)->update(['entered_at' => $entry->format('Y-m-d H:i:s.u')]);
        $this->asBrowserOfficer($this->financeId)->get("{$reportPath}?date_from={$entryDate}&date_to={$entryDate}")
            ->assertOk()->assertJsonCount(1, 'booths')->assertJsonCount(0, 'booths.0.sales')
            ->assertJsonPath('booths.0.sales_totals.gross_sales_php', '0.00');
        $this->asBrowserOfficer($this->financeId)->get("{$reportPath}?{$saleWindow}")
            ->assertOk()->assertJsonCount(1, 'booths')->assertJsonPath('booths.0.booth_id', $boothId);
        $eventWindow = 'date_from=2020-01-01&date_to=2020-01-01';
        $this->asBrowserOfficer($this->financeId)->get("{$reportPath}?{$eventWindow}")
            ->assertOk()->assertJsonCount(1, 'booths')->assertJsonCount(0, 'booths.0.sales');
        $emptyWindow = 'date_from=2020-02-01&date_to=2020-02-01';
        $this->asBrowserOfficer($this->financeId)->get("{$reportPath}?{$emptyWindow}&booth_id={$boothId}")
            ->assertOk()->assertJsonCount(0, 'booths');
        $this->asBrowserOfficer($this->financeId)->get("{$reportPath}/print?{$emptyWindow}")
            ->assertOk()->assertDontSee($boothId);
        $this->asBrowserOfficer($this->financeId)->get("{$reportPath}/print?{$saleWindow}&booth_id={$boothId}")
            ->assertOk()->assertSee($reportSale['original_sold_at'])->assertSee($this->utc($entry));

        $boothVerAfterBook = (int) Booth::findOrFail($boothId)->version;
        $countEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->inventoryId, 'booth_count_sheet', $boothId, withInk: true);
        $countRes = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/counts", [
                'expected_booth_version' => $boothVerAfterBook,
                'counted_at' => $this->utc($this->boothOpen->addHours(2)),
                'lines' => [[
                    'variant_id' => $this->variantId,
                    'usable_quantity' => '60',
                    'damaged_quantity' => '5',
                    'unexplained_quantity' => '5',
                    'condition' => 'Five damaged units held apart.',
                ]],
                'evidence' => $countEv,
            ])->assertCreated();
        $countId = $countRes->json('data.id');
        $damageAdjId = $countRes->json('data.lines.0.damage_adj_id');
        $varianceAdjId = $countRes->json('data.lines.0.variance_adj_id');
        $this->assertNotNull($damageAdjId);
        $this->assertNotNull($varianceAdjId);

        // Active damage_hold excludes the 5 damaged units (only 60 left unheld).
        $damageHoldIds = StockHold::where('chapter_id', $this->chapterId)->where('reason_code', 'booth_damage')->where('status', 'active')->pluck('id');
        $holdRanges = StockHoldRange::where('chapter_id', $this->chapterId)->whereIn('hold_id', $damageHoldIds)->get();
        $this->assertSame('5', (string) (int) $holdRanges->sum('quantity'));
        $freeOffset = (string) ((int) $holdRanges->firstOrFail()->offset_quantity + (int) $holdRanges->firstOrFail()->quantity);
        $boothLot = InventoryLot::where('chapter_id', $this->chapterId)
            ->where('location_id', $this->boothLocationId)
            ->where('custody', 'BOOTH')
            ->firstOrFail();
        $boothVer = (int) Booth::findOrFail($boothId)->version;
        $this->asBrowserOfficer($this->inventoryId)
            ->getJson("{$base}/stock/lots/{$boothLot->id}/eligibility?intended_use=booth_custody&event_id={$this->eventId}")
            ->assertOk()
            ->assertJsonCount(1, 'data.free_intervals')
            ->assertJsonPath('data.free_intervals.0.offset_quantity', $freeOffset)
            ->assertJsonPath('data.free_intervals.0.quantity', '65');
        $returnConflict = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns", [
                'expected_booth_version' => $boothVer,
                'count_id' => $countId,
                'stockroom_receiver_id' => $this->dispatchId,
                'lines' => [[
                    'variant_id' => $this->variantId,
                    'lot_id' => $boothLot->id,
                    'quantity' => '65',
                    'ranges' => [[
                        'stock_lot_id' => $boothLot->id,
                        'basis_segment_id' => $boothLot->basis_segment_id,
                        'offset_quantity' => $freeOffset,
                        'quantity' => '65',
                    ]],
                ]],
            ])->assertStatus(409);

        $this->assertLockedNullConflict($returnConflict, 'BoothReturnStateConflict', 'BoothReturnStateConflict');

        // Prepare, match (signed_paper_scan), and post the 60 usable units WHILE damage/variance/manual-OR stay open!
        $retRes = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns", [
                'expected_booth_version' => $boothVer,
                'count_id' => $countId,
                'stockroom_receiver_id' => $this->dispatchId,
                'lines' => [[
                    'variant_id' => $this->variantId,
                    'lot_id' => $boothLot->id,
                    'quantity' => '60',
                    'ranges' => [[
                        'stock_lot_id' => $boothLot->id,
                        'basis_segment_id' => $boothLot->basis_segment_id,
                        'offset_quantity' => $freeOffset,
                        'quantity' => '60',
                    ]],
                ]],
            ])->assertCreated();
        $retId = $retRes->json('data.id');
        $scanEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->dispatchId, 'booth_return_acknowledgment', $retId, withInk: true);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns/{$retId}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'signed_paper_scan',
                'recipient_id' => $this->dispatchId,
                'acknowledged_at' => $this->utc($this->boothOpen->addHours(2)),
                'snapshot' => $retRes->json('data.snapshot'),
                'bytes' => $scanEv,
            ])->assertOk();
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/returns/{$retId}/post", ['expected_version' => 2])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');

        $this->assertSame('60', (string) (int) InventoryLot::where('chapter_id', $this->chapterId)->where('custody', 'STOCKROOM')->where('condition', 'USABLE')->sum('quantity_on_hand'));
        $this->assertSame('10', (string) (int) InventoryLot::where('chapter_id', $this->chapterId)->where('location_id', $this->boothLocationId)->where('custody', 'BOOTH')->sum('quantity_on_hand'));

        // Verify tail at 104 leaving 102..103 missing, and close attempt must block with itemized blockers.
        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/manual-or-books/{$bookId}/reconcile", [
                'expected_version' => 2,
                'action' => 'verify_tail',
                'tail' => ['first_unused_number' => 104, 'all_used' => false],
            ])->assertOk();
        $boothVer = (int) Booth::findOrFail($boothId)->version;
        // Attempt closeBooth before resolving ADJs, manual OR, cash, or review -> 409 booth_closure_blocked.
        $closeBlocked = $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/close", ['expected_version' => $boothVer])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'booth_closure_blocked')
            ->assertJsonPath('failed_intent_committed', false);

        $codes = array_column($closeBlocked->json('closure_blockers'), 'code');
        $this->assertContains('remaining_custody', $codes);
        $this->assertContains('cash_unreconciled', $codes);
        $this->assertContains('manual_or_missing_numbers', $codes);
        $this->assertContains('unresolved_damage_adj', $codes);
        $this->assertContains('unresolved_count_variance_adj', $codes);
        $this->assertContains('independent_review_missing', $codes);

        // Verify remaining_custody uses variant_id as resource_id.
        $remCustody = collect($closeBlocked->json('closure_blockers'))->firstWhere('code', 'remaining_custody');
        $this->assertSame($this->variantId, $remCustody['resource_id']);
        $this->assertSame('closing_in_progress', Booth::findOrFail($boothId)->status);
    }

    public function test_gov06_dual_approval_independence_overlap_fallback_and_post_adj(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $booth = $this->createCheckedOutBooth($base, '20');
        $boothId = $booth['id'];

        $countEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->inventoryId, 'booth_count_sheet', $boothId, withInk: true);
        $countRes = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/counts", [
                'expected_booth_version' => (int) $booth['version'],
                'counted_at' => $this->utc($this->boothOpen->addHours(2)),
                'lines' => [[
                    'variant_id' => $this->variantId,
                    'usable_quantity' => '15',
                    'damaged_quantity' => '2',
                    'unexplained_quantity' => '3',
                    'condition' => '2 damaged, 3 unexplained missing.',
                ]],
                'evidence' => $countEv,
            ])->assertCreated();
        $varianceAdjId = $countRes->json('data.lines.0.variance_adj_id');
        $damageAdjId = $countRes->json('data.lines.0.damage_adj_id');

        $this->asBrowserOfficer($this->inventoryId)->get("{$base}/alerts?alert_type=booth_open_variance_or_damage")
            ->assertOk()->assertJsonPath('data.0.record_id', $boothId);

        // Missing ADJ / adj_operational_policy -> 409 setup_blocked on submitAdj.
        PolicyRecord::where('chapter_id', $this->chapterId)->where('policy_code', 'adj_operational_policy')->delete();
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/submit", ['expected_version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'setup_blocked');

        $this->seedAdjPolicies();

        $subRes = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/submit", ['expected_version' => 1])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_recount');
        $this->asBrowserOfficer($this->reviewerId)->get("{$base}/alerts?alert_type=adj_pending_inspection_or_recount")
            ->assertOk()->assertJsonPath('data.0.record_id', $varianceAdjId);
        $this->asBrowserOfficer($this->custodianId)->get("{$base}/alerts?alert_type=adj_pending_inspection_or_recount")
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('caller_matched_duties', ['BOOTH_CUSTODIAN']);
        $adjRef = $subRes->json('data.reference_number');
        $this->assertNotNull($adjRef);

        $this->asBrowserOfficer($this->reviewerId)->get("{$base}/adjs?eligible_for=recount")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $varianceAdjId);
        $this->asBrowserOfficer($this->inventoryId)->get("{$base}/adjs?eligible_for=recount")
            ->assertOk()->assertJsonCount(0, 'data');
        foreach (['source_track' => 'track3', 'eligible_for' => 'close'] as $filter => $value) {
            $this->asBrowserOfficer($this->reviewerId)->get("{$base}/adjs?{$filter}={$value}")
                ->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        }
        foreach (['track1', 'track2'] as $track) {
            $this->asBrowserOfficer($this->reviewerId)->get("{$base}/adjs?source_track={$track}&eligible_for=recount")
                ->assertOk()->assertJsonCount(0, 'data');
        }

        $cursor = $this->asBrowserOfficer($this->reviewerId)->get("{$base}/adjs?limit=1")
            ->assertOk()->json('page.next_cursor');
        $this->assertNotNull($cursor);
        foreach (['source_track=track1', 'eligible_for=recount'] as $selector) {
            $this->asBrowserOfficer($this->reviewerId)->get("{$base}/adjs?limit=1&{$selector}&cursor=".rawurlencode($cursor))
                ->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');
        }

        $this->travel(61)->seconds();

        // Preparer (inventoryId) and custodian/cashier blocked on recount (403 independence_required).
        $recountEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->reviewerId, 'adj_variance_count_sheet', $varianceAdjId, withInk: true);
        $recountLines = [['source_line_id' => $subRes->json('data.lines.0.source_line_id'), 'recounted_quantity' => '17']];
        $recountSnapshot = [
            'target' => ['purpose' => 'adj_variance_count_sheet', 'record_id' => $varianceAdjId],
            'material_version' => 1,
            'sha256' => CanonicalJson::sha256(['adj_id' => $varianceAdjId, 'material_version' => 1, 'lines' => $recountLines]),
        ];
        $recountBody = ['expected_version' => 2, 'lines' => $recountLines, 'evidence' => ['snapshot' => $recountSnapshot, 'bytes' => $recountEv]];

        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/recount", $recountBody)
            ->assertStatus(403)->assertJsonPath('error.code', 'independence_required');
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/recount", $recountBody)
            ->assertStatus(403)->assertJsonPath('error.code', 'duty_denied');
        DutyGrant::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $this->custodianId,
            'duty_code' => 'INDEPENDENT_REVIEWER', 'status' => 'active', 'is_alternate' => false,
            'valid_from' => now('UTC')->subDay(), 'valid_until' => null,
        ]);
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/recount", $recountBody)
            ->assertStatus(403)->assertJsonPath('error.code', 'independence_required');

        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/recount", $recountBody)
            ->assertOk()->assertJsonPath('data.status', 'pending_approval');

        $this->asBrowserOfficer($this->headId)->get("{$base}/alerts?alert_type=adj_pending_approval")
            ->assertOk()->assertJsonPath('data.0.record_id', $varianceAdjId);

        // Overlap fallback (ADD-AC-08): single actor holding CHAPTER_HEAD + FINANCE fills both -> needs independent_co_approver.
        $dualOfficerId = $this->seedOfficer($this->chapterId, ['CHAPTER_HEAD', 'FINANCE'], 'Dual Officer');
        // Custodian holding CHAPTER_HEAD must still be blocked with 403 independence_required.
        DutyGrant::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $this->custodianId,
            'duty_code' => 'CHAPTER_HEAD', 'status' => 'active', 'is_alternate' => false,
        ]);
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/approvals", ['expected_version' => 3, 'slot' => 'chapter_head', 'reason' => 'Self check'])
            ->assertStatus(403)->assertJsonPath('error.code', 'independence_required');

        $this->asBrowserOfficer($dualOfficerId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/approvals", ['expected_version' => 3, 'slot' => 'chapter_head', 'reason' => 'Head slot'])
            ->assertOk()->assertJsonPath('data.status', 'pending_second_approval');

        $overlapRes = $this->asBrowserOfficer($dualOfficerId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/approvals", ['expected_version' => 4, 'slot' => 'finance', 'reason' => 'Finance slot'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_second_approval')
            ->assertJsonPath('data.approval_route.requires_independent_co_approver', true);
        $this->assertContains('independent_co_approver', $overlapRes->json('data.approval_route.remaining_slots'));

        $fallbackAlert = "{$base}/alerts?alert_type=adj_variance_pending_second_approval";
        $this->asBrowserOfficer($this->reviewerId)->get($fallbackAlert)
            ->assertOk()->assertJsonPath('data.0.responsible_duty', 'INDEPENDENT_REVIEWER');
        $this->asBrowserOfficer($dualOfficerId)->get($fallbackAlert)->assertOk()->assertJsonCount(0, 'data');
        $this->asBrowserOfficer($this->custodianId)->get($fallbackAlert)->assertOk()->assertJsonCount(0, 'data');

        $this->travel(61)->seconds();

        // Posting before fallback slot is filled -> 409 dual_approval_incomplete.
        $postConflict = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/post", ['expected_version' => 5])
            ->assertStatus(409)->assertJsonPath('error.code', 'dual_approval_incomplete')->assertJsonPath('current', null);
        $this->assertLockedNullConflict($postConflict, 'PostAdjConflict', 'Stage4Conflict');

        foreach (['return', 'reject'] as $decision) {
            $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
                ->postJson("{$base}/adjs/{$varianceAdjId}/{$decision}", ['expected_version' => 5, 'reason' => 'No approval duty'])
                ->assertForbidden()->assertJsonPath('error.code', 'duty_denied');
        }

        // Return + revise keeps ADJ reference, increments material_version, and invalidates prior recount/approvals.
        $returnKey = (string) Str::uuid();
        $this->asBrowserOfficer($this->headId, $returnKey)
            ->postJson("{$base}/adjs/{$varianceAdjId}/return", ['expected_version' => 5, 'reason' => 'Confirm variance'])
            ->assertOk()->assertJsonPath('data.status', 'returned_for_revision');
        $revRes = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/revise", ['expected_version' => 6, 'reason' => 'Re-submitting'])
            ->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.material_version', 2)
            ->assertJsonPath('data.reference_number', $adjRef)
            ->assertJsonPath('data.recount', null)
            ->assertJsonPath('data.approval_route.approvals', []);

        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/submit", ['expected_version' => 7])
            ->assertOk()->assertJsonPath('data.reference_number', $adjRef);

        $recountEv2 = $this->uploadAndPickPngEvidence($this->chapterId, $this->reviewerId, 'adj_variance_count_sheet', $varianceAdjId, withInk: true);
        $recountSnapshot2 = [
            'target' => ['purpose' => 'adj_variance_count_sheet', 'record_id' => $varianceAdjId],
            'material_version' => 2,
            'sha256' => CanonicalJson::sha256(['adj_id' => $varianceAdjId, 'material_version' => 2, 'lines' => $recountLines]),
        ];
        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/recount", ['expected_version' => 8, 'lines' => $recountLines, 'evidence' => ['snapshot' => $recountSnapshot2, 'bytes' => $recountEv2]])
            ->assertOk();

        $alternateId = $this->seedOfficer($this->chapterId, [], 'Approved Alternate');
        $alternate = $this->seedAdjAlternate($alternateId, $dualOfficerId, 'CHAPTER_HEAD', $varianceAdjId);
        $this->asBrowserOfficer($alternateId)->get("{$base}/adjs/{$varianceAdjId}")
            ->assertOk()->assertJsonPath('data.approval_route.eligible_slots_for_actor', ['chapter_head']);
        $this->asBrowserOfficer($alternateId)->get("{$base}/adjs/{$damageAdjId}")->assertNotFound();
        $this->asBrowserOfficer($alternateId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$damageAdjId}/approvals", ['expected_version' => 1, 'slot' => 'chapter_head', 'reason' => 'Outside grant scope'])
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');

        $formerCashier = Booth::findOrFail($boothId)->cashier_id;
        $newCustodian = $this->seedOfficer($this->chapterId, ['BOOTH_CUSTODIAN'], 'Replacement Custodian');
        $newCashier = $this->seedOfficer($this->chapterId, ['BOOTH_CASHIER'], 'Replacement Cashier');
        Booth::whereKey($boothId)->update(['custodian_id' => $newCustodian, 'cashier_id' => $newCashier]);
        DutyGrant::create(['chapter_id' => $this->chapterId, 'user_id' => $formerCashier, 'duty_code' => 'CHAPTER_HEAD', 'status' => 'active']);
        foreach ([$this->custodianId, $formerCashier] as $formerAssignee) {
            $this->asBrowserOfficer($formerAssignee, (string) Str::uuid())
                ->postJson("{$base}/adjs/{$varianceAdjId}/approvals", ['expected_version' => 9, 'slot' => 'chapter_head', 'reason' => 'Former assignee'])
                ->assertForbidden()->assertJsonPath('error.code', 'independence_required');
        }

        foreach (['chapter_head' => 9, 'finance' => 10] as $slot => $version) {
            $this->asBrowserOfficer($dualOfficerId, (string) Str::uuid())
                ->postJson("{$base}/adjs/{$varianceAdjId}/approvals", ['expected_version' => $version, 'slot' => $slot, 'reason' => 'Material confirmed'])
                ->assertOk()->assertJsonPath('data.status', 'pending_second_approval');
        }
        $this->asBrowserOfficer($alternateId)->get("{$base}/adjs?eligible_for=approval")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $varianceAdjId);
        $this->asBrowserOfficer($dualOfficerId)->get("{$base}/adjs?eligible_for=approval")
            ->assertOk()->assertJsonCount(0, 'data');
        $this->asBrowserOfficer($alternateId)->get("{$base}/adjs/{$varianceAdjId}")
            ->assertOk()->assertJsonPath('data.approval_route.eligible_slots_for_actor', ['independent_co_approver']);
        $approvalKey = (string) Str::uuid();
        $approvedVariance = $this->asBrowserOfficer($alternateId, $approvalKey)
            ->postJson("{$base}/adjs/{$varianceAdjId}/approvals", ['expected_version' => 11, 'slot' => 'independent_co_approver', 'reason' => 'Independent confirmation'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame($alternate->id, collect($approvedVariance->json('data.approval_route.approvals'))
            ->firstWhere('slot', 'independent_co_approver')['alternate_authorization_id']);
        $this->asBrowserOfficer($this->dispatchId)->get("{$base}/adjs?eligible_for=posting")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $varianceAdjId);
        $this->asBrowserOfficer($this->headId)->get("{$base}/adjs?eligible_for=posting")
            ->assertOk()->assertJsonCount(0, 'data');
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varianceAdjId}/post", ['expected_version' => 12])
            ->assertOk()->assertJsonPath('data.status', 'resolved');

        // Post damage ADJ -> clears temporary hold and moves 2 units to QUARANTINE (posted_pending_followup).
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$damageAdjId}/submit", ['expected_version' => 1])
            ->assertOk();
        $originalLines = Adj::findOrFail($damageAdjId)->lines_json;
        $damageRecount = function (int $version, int $materialVersion, string $quantity) use ($base, $damageAdjId, $originalLines) {
            $lines = [['source_line_id' => $originalLines[0]['source_line_id'], 'recounted_quantity' => $quantity]];
            $evidence = $this->uploadAndPickPngEvidence($this->chapterId, $this->reviewerId, 'adj_variance_count_sheet', $damageAdjId, withInk: true);

            return $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
                ->postJson("{$base}/adjs/{$damageAdjId}/recount", [
                    'expected_version' => $version,
                    'lines' => $lines,
                    'evidence' => [
                        'snapshot' => ['target' => ['purpose' => 'adj_variance_count_sheet', 'record_id' => $damageAdjId], 'material_version' => $materialVersion, 'sha256' => CanonicalJson::sha256(['adj_id' => $damageAdjId, 'material_version' => $materialVersion, 'lines' => $lines])],
                        'bytes' => $evidence,
                    ],
                ]);
        };
        $damageRecount(2, 1, '1')->assertOk()
            ->assertJsonPath('data.status', 'returned_for_revision')
            ->assertJsonPath('data.lines', $originalLines)
            ->assertJsonPath('data.recount.lines.0.recounted_quantity', '1');
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$damageAdjId}/approvals", ['expected_version' => 3, 'slot' => 'chapter_head', 'reason' => 'Conflicting count'])
            ->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$damageAdjId}/revise", ['expected_version' => 3, 'reason' => 'Recheck contradictory count'])
            ->assertOk()->assertJsonPath('data.material_version', 2)->assertJsonPath('data.recount', null);
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$damageAdjId}/submit", ['expected_version' => 4])->assertOk();
        $damageRecount(5, 2, '0')->assertOk()
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.lines', $originalLines);
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$damageAdjId}/approvals", ['expected_version' => 6, 'slot' => 'chapter_head', 'reason' => 'Damage confirmed'])
            ->assertOk();
        $financeAlternateId = $this->seedOfficer($this->chapterId, [], 'Alternate Finance Officer');
        $financeAlternate = $this->seedAdjAlternate($financeAlternateId, $this->financeId, 'FINANCE', $damageAdjId);
        $this->asBrowserOfficer($financeAlternateId)->get("{$base}/adjs/{$damageAdjId}")
            ->assertOk()->assertJsonPath('data.approval_route.eligible_slots_for_actor', ['finance']);
        $approvedDamage = $this->asBrowserOfficer($financeAlternateId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$damageAdjId}/approvals", ['expected_version' => 7, 'slot' => 'finance', 'reason' => 'Damage write-off approved'])
            ->assertOk();
        $this->assertSame($financeAlternate->id, collect($approvedDamage->json('data.approval_route.approvals'))
            ->firstWhere('slot', 'finance')['alternate_authorization_id']);
        $outboxBeforePost = DomainNotificationOutbox::pluck('id');
        $postKey = (string) Str::uuid();
        $this->asBrowserOfficer($this->dispatchId, $postKey)
            ->postJson("{$base}/adjs/{$damageAdjId}/post", ['expected_version' => 8])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted_pending_followup')
            ->assertJsonPath('data.followups.quarantine_pending', true);
        $this->assertEqualsCanonicalizing([
            'stage4.adj.changed.v1', 'stage4.booth.changed.v1',
            'stage1.stock-lot.changed.v1', 'stage1.stock-lot.changed.v1',
        ], DomainNotificationOutbox::whereNotIn('id', $outboxBeforePost)->pluck('event_name')->all());
        $adjEvent = DomainNotificationOutbox::whereNotIn('id', $outboxBeforePost)
            ->where('event_name', 'stage4.adj.changed.v1')->sole();
        $this->assertTrue(app(NotificationSubjectRead::class)->allows(User::findOrFail($this->dispatchId), $adjEvent));
        $outboxAfterPost = DomainNotificationOutbox::count();
        $this->asBrowserOfficer($this->dispatchId, $postKey)
            ->postJson("{$base}/adjs/{$damageAdjId}/post", ['expected_version' => 8])
            ->assertOk()->assertHeader('X-Action-Replayed', 'true');
        $this->assertSame($outboxAfterPost, DomainNotificationOutbox::count());

        $this->assertSame('0', (string) StockHold::where('chapter_id', $this->chapterId)->where('status', 'active')->count());
        $this->assertSame('2', (string) (int) InventoryLot::where('chapter_id', $this->chapterId)->where('condition', 'QUARANTINE')->sum('quantity_on_hand'));

        foreach ([
            [$alternateId, 'approveAdj', $approvalKey, $alternate],
            [$this->headId, 'returnAdjForRevision', $returnKey, DutyGrant::where('user_id', $this->headId)->where('duty_code', 'CHAPTER_HEAD')->firstOrFail()],
        ] as [$actorId, $operation, $key, $grant]) {
            $byKey = "{$base}/adj-operations/by-key?operation_name={$operation}&action_key={$key}";
            $id = $this->asBrowserOfficer($actorId)->get($byKey)->assertOk()->json('data.operation_id');
            $this->asBrowserOfficer($actorId)->get("{$base}/adj-operations/{$id}")->assertOk();
            if ($actorId !== $alternateId) {
                DutyGrant::create(['chapter_id' => $this->chapterId, 'user_id' => $actorId, 'duty_code' => 'COMMITTEE_REQUESTER', 'status' => 'active']);
            }
            $grant->update(['status' => 'revoked']);
            $this->asBrowserOfficer($actorId)->get($byKey)->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');
            $this->asBrowserOfficer($actorId)->get("{$base}/adj-operations/{$id}")->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');
            $grant->update(['status' => 'active']);
        }

        // Recovery via /adj-operations/by-key strictly restricted to original actor.
        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/adj-operations/by-key?operation_name=postAdj&action_key={$postKey}")
            ->assertOk()->assertJsonPath('data.outcome', 'committed');
        $this->asBrowserOfficer($this->headId)
            ->get("{$base}/adj-operations/by-key?operation_name=postAdj&action_key={$postKey}")
            ->assertStatus(404)->assertJsonPath('error.code', 'operation_not_found');
        $this->asBrowserOfficer($this->headId)
            ->get("{$base}/adjs/{$varianceAdjId}/versions/1")
            ->assertOk()->assertJsonPath('data.status', 'draft');
        $this->asBrowserOfficer($this->headId)
            ->get("{$base}/adjs/{$varianceAdjId}/history")
            ->assertOk();
        $this->asBrowserOfficer($this->headId)
            ->get("{$base}/adjs/{$varianceAdjId}/related")
            ->assertOk();
        $this->asBrowserOfficer($this->headId)
            ->get("{$base}/adjs/{$varianceAdjId}/print")
            ->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_remittances_review_invalidation_booths_report_recovery_and_atomic_rollback(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $booth = $this->createCheckedOutBooth($base, '20');
        $boothId = $booth['id'];

        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/float-movements", [
                'expected_booth_version' => (int) $booth['version'],
                'direction' => 'issue',
                'amount_php' => '2000.00',
                'transferred_at' => $this->utc($this->boothOpen),
            ])->assertCreated();

        // Cash sale PHP 500 + GCash sale PHP 500.
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '10']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '500.00',
                    'payer_name' => 'Buyer Cash',
                    'received_at' => $this->utc($this->boothOpen->addMinutes(5)),
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                ],
            ])->assertCreated();
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '10']],
                'payment' => [
                    'channel' => 'gcash',
                    'amount_php' => '500.00',
                    'payment_account_id' => $this->gcashAccountId,
                    'channel_transaction_reference' => 'GCASH-4B-01',
                    'payer_name' => 'Buyer GCash',
                    'received_at' => $this->utc($this->boothOpen->addMinutes(10)),
                ],
            ])->assertCreated();

        $boothVer = (int) Booth::findOrFail($boothId)->version;
        $remEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->reviewerId, 'booth_remittance_proof', $boothId, withInk: true);

        // Excess cash over sales_cash_still_due_php rejected; custodian (even holding FINANCE) rejected 403 independence_required.
        DutyGrant::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $this->custodianId,
            'duty_code' => 'FINANCE', 'status' => 'active', 'is_alternate' => false,
            'valid_from' => now('UTC')->subDay(), 'valid_until' => null,
        ]);
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/remittances", [
                'expected_booth_version' => $boothVer, 'channel' => 'cash', 'amount_php' => '500.00',
                'transfer_reference' => 'CASH-1', 'verified_at' => $this->utc($this->boothOpen->addHours(1)), 'evidence' => $remEv,
            ])->assertStatus(403)->assertJsonPath('error.code', 'independence_required');

        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/remittances", [
                'expected_booth_version' => $boothVer, 'channel' => 'cash', 'amount_php' => '600.00',
                'transfer_reference' => 'CASH-EXCESS', 'verified_at' => $this->utc($this->boothOpen->addHours(1)), 'evidence' => $remEv,
            ])->assertStatus(409)->assertJsonPath('error.code', 'booth_payment_unverified');

        $remKey = (string) Str::uuid();
        $this->asBrowserOfficer($this->reviewerId, $remKey)
            ->postJson("{$base}/booths/{$boothId}/remittances", [
                'expected_booth_version' => $boothVer, 'channel' => 'cash', 'amount_php' => '500.00',
                'transfer_reference' => 'CASH-1', 'verified_at' => $this->utc($this->boothOpen->addHours(1)), 'evidence' => $remEv,
            ])->assertCreated();

        $newProof = $this->uploadAndPickPngEvidence($this->chapterId, $this->reviewerId, 'booth_remittance_proof', $boothId, withInk: true);
        $outboxAfterRemittance = DomainNotificationOutbox::count();
        $this->assertSame('stage4.booth.changed.v1', DomainNotificationOutbox::where('resource_id', $boothId)
            ->where('resource_version', $boothVer + 1)->sole()->event_name);
        foreach ([
            ['CASH-1', $newProof, 'duplicate_payment_reference'],
            ['CASH-REUSED-PROOF', $remEv, 'evidence_mismatch'],
        ] as [$reference, $proof, $code]) {
            $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
                ->postJson("{$base}/booths/{$boothId}/remittances", [
                    'expected_booth_version' => $boothVer + 1, 'channel' => 'cash', 'amount_php' => '1.00',
                    'transfer_reference' => $reference, 'verified_at' => $this->utc($this->boothOpen->addHours(1)), 'evidence' => $proof,
                ])->assertConflict()->assertJsonPath('error.code', $code);
        }

        // Action-key replay + conflict + recovery strictly by original actor.
        $this->asBrowserOfficer($this->reviewerId, $remKey)
            ->postJson("{$base}/booths/{$boothId}/remittances", [
                'expected_booth_version' => $boothVer, 'channel' => 'cash', 'amount_php' => '500.00',
                'transfer_reference' => 'CASH-1', 'verified_at' => $this->utc($this->boothOpen->addHours(1)), 'evidence' => $remEv,
            ])->assertCreated()->assertHeader('X-Action-Replayed', 'true');
        $this->asBrowserOfficer($this->reviewerId, $remKey)
            ->postJson("{$base}/booths/{$boothId}/remittances", [
                'expected_booth_version' => $boothVer, 'channel' => 'cash', 'amount_php' => '400.00',
                'transfer_reference' => 'CASH-1', 'verified_at' => $this->utc($this->boothOpen->addHours(1)), 'evidence' => $remEv,
            ])->assertStatus(409)->assertJsonPath('error.code', 'action_key_conflict');
        $this->asBrowserOfficer($this->reviewerId)
            ->get("{$base}/booth-operations/by-key?operation_name=recordBoothRemittance&action_key={$remKey}")
            ->assertOk()->assertJsonPath('data.outcome', 'committed');
        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/booth-operations/by-key?operation_name=recordBoothRemittance&action_key={$remKey}")
            ->assertStatus(404)->assertJsonPath('error.code', 'operation_not_found');

        $this->assertSame($outboxAfterRemittance, DomainNotificationOutbox::count());

        $countProof = $this->uploadAndPickPngEvidence($this->chapterId, $this->inventoryId, 'booth_count_sheet', $boothId, withInk: true);
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/counts", [
                'expected_booth_version' => $boothVer + 1,
                'counted_at' => $this->utc($this->boothOpen->addHours(2)),
                'lines' => [[
                    'variant_id' => $this->variantId, 'usable_quantity' => '0', 'damaged_quantity' => '0',
                    'unexplained_quantity' => '0', 'condition' => 'All units sold',
                ]],
                'evidence' => $countProof,
            ])->assertCreated();
        $boothVer++;

        // Review recorded at version N is invalidated when GCash remittance bumps booth version to N+1.
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/closeout-review", [
                'expected_booth_version' => $boothVer + 1,
                'actual_counted_cash_php' => '2000.00',
            ])->assertCreated();
        $remittanceAlert = "{$base}/alerts?alert_type=booth_remittance_discrepancy";
        $this->asBrowserOfficer($this->financeId)->get($remittanceAlert)
            ->assertOk()->assertJsonPath('data.0.record_id', $boothId);
        $this->get("{$base}/alerts?alert_type=refund_approved_pending_execution")->assertOk()->assertJsonCount(0, 'data');
        $gcashEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->financeId, 'booth_remittance_proof', $boothId, withInk: true);
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/remittances", [
                'expected_booth_version' => $boothVer + 1, 'channel' => 'gcash', 'amount_php' => '500.00',
                'transfer_reference' => 'GCASH-VERIFIED-1', 'verified_at' => $this->utc($this->boothOpen->addHours(1)), 'evidence' => $gcashEv,
            ])->assertCreated();

        $this->asBrowserOfficer($this->financeId)->get($remittanceAlert)->assertOk()->assertJsonCount(0, 'data');
        $beforeRejectedClose = DomainNotificationOutbox::count();
        $blocked = $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/close", ['expected_version' => $boothVer + 2])
            ->assertConflict()->assertJsonPath('error.code', 'booth_closure_blocked');
        $this->assertContains('independent_review_missing', array_column($blocked->json('closure_blockers'), 'code'));
        $this->assertSame($beforeRejectedClose, DomainNotificationOutbox::count());

        $remList = $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/booths/{$boothId}/remittances")
            ->assertOk()
            ->assertJsonPath('reconciliation.sales_cash_still_due_php', '0.00')
            ->assertJsonPath('reconciliation.float_still_due_php', '2000.00')
            ->assertJsonPath('reconciliation.gcash_difference_php', '0.00');
        $this->assertCount(2, $remList->json('data'));

        // BoothsReport JSON & Print + 366-day validation + foreign booth_id 404.
        $today = CarbonImmutable::now('Asia/Manila')->format('Y-m-d');
        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/reports/booths?date_from={$today}&date_to={$today}&booth_id={$boothId}")
            ->assertOk()
            ->assertJsonPath('currency', 'PHP')
            ->assertJsonPath('business_timezone', 'Asia/Manila')
            ->assertJsonPath('booths.0.sales_totals.gross_sales_php', '1000.00')
            ->assertJsonPath('booths.0.closure_ready', false);
        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/reports/booths?date_from=2025-01-01&date_to=2026-12-31")
            ->assertStatus(400)->assertJsonPath('error.code', 'invalid_selector');
        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/reports/booths?date_from={$today}&date_to={$today}&booth_id=".(string) Str::uuid())
            ->assertStatus(404)->assertJsonPath('error.code', 'resource_not_found');
        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/reports/booths/print?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $source = app(BoothReconciliationDataSourceInterface::class);
        $refundSource = $this->mock(BoothReconciliationDataSourceInterface::class);
        foreach (['checkouts', 'sales', 'manualOrBooks', 'returns', 'floatMovements', 'remittances', 'latestCloseoutReview', 'openBoothAdjs'] as $method) {
            $refundSource->shouldReceive($method)->andReturnUsing($source->{$method}(...));
        }
        $refundSource->shouldReceive('boothFinancialResolutions')->with($this->chapterId, $boothId, true)->andReturn([[
            'status' => 'executed', 'resolution_mode' => 'refund_disbursement', 'disbursement_source' => 'booth_cash',
            'amount_php' => '75.00', 'executed_at' => $this->utc($this->boothOpen->addHours(2)),
        ]]);
        $reconciliation = app(BoothReconciliationReadService::class)
            ->projectBooth(Booth::findOrFail($boothId), lock: true, source: $refundSource)['cash_reconciliation'];
        $this->assertSame('75.00', $reconciliation['executed_booth_cash_refunds_php']);
        $this->assertSame('-75.00', $reconciliation['sales_cash_still_due_php']);
        $this->app->instance(BoothReconciliationDataSourceInterface::class, $source);

        // Fault-injected late outbox rollback leaves zero booth_counts / adjs / outbox / action_receipt committed.
        $countBefore = BoothCount::count();
        $faultEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->reviewerId, 'booth_count_sheet', $boothId, withInk: true);
        $outboxBefore = DomainNotificationOutbox::count();
        $faultKey = (string) Str::uuid();
        $this->app->instance(DomainNotificationOutboxService::class, new class extends DomainNotificationOutboxService
        {
            public function recordIntent(string $eventName, ?string $chapterId, string $resourceId, ?int $resourceVersion = null, ?int $materialVersion = null, ?string $targetUserId = null, $committedAt = null): DomainNotificationOutbox
            {
                if ($eventName === 'stage4.booth.changed.v1') {
                    throw new RuntimeException('Simulated late outbox failure.');
                }

                return parent::recordIntent($eventName, $chapterId, $resourceId, $resourceVersion, $materialVersion, $targetUserId, $committedAt);
            }
        });
        Route::getRoutes()->getByName('recordBoothClosingCount')->flushController();
        $this->asBrowserOfficer($this->reviewerId, $faultKey)
            ->postJson("{$base}/booths/{$boothId}/counts", [
                'expected_booth_version' => $boothVer + 2,
                'counted_at' => $this->utc($this->boothOpen->addHours(2)),
                'lines' => [['variant_id' => $this->variantId, 'usable_quantity' => '0', 'damaged_quantity' => '0', 'unexplained_quantity' => '0', 'condition' => 'Empty']],
                'evidence' => $faultEv,
            ])->assertInternalServerError();
        $this->assertSame($countBefore, BoothCount::count());
        $this->assertSame($outboxBefore, DomainNotificationOutbox::count());
    }

    public function test_adj_crud_reject_cancel_list_routes_and_midflow_revocations(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $booth = $this->createCheckedOutBooth($base, '10');
        $boothId = $booth['id'];

        $countEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->inventoryId, 'booth_count_sheet', $boothId, withInk: true);
        $countRes = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/counts", [
                'expected_booth_version' => (int) $booth['version'],
                'counted_at' => $this->utc($this->boothOpen->addHours(2)),
                'lines' => [[
                    'variant_id' => $this->variantId,
                    'usable_quantity' => '10',
                    'damaged_quantity' => '0',
                    'unexplained_quantity' => '0',
                    'condition' => 'Clean 10 units',
                ]],
                'evidence' => $countEv,
            ])->assertCreated();
        $countId = $countRes->json('data.id');
        $countLineId = (string) BoothCount::findOrFail($countId)->lines()->firstOrFail()->id;

        $this->asBrowserOfficer($this->inventoryId)->get("{$base}/booths/{$boothId}/counts")->assertOk()->assertJsonCount(1, 'data');
        $this->asBrowserOfficer($this->inventoryId)->get("{$base}/booths/{$boothId}/returns")->assertOk()->assertJsonCount(0, 'data');

        // Explicit createAdj -> replaceAdj -> cancelAdj -> createAdj -> submit -> recount -> rejectAdj, plus readAdj & listAdjs.
        $createKey = (string) Str::uuid();
        $createBody = [
            'adj_kind' => 'booth_count_variance',
            'source' => ['booth_id' => $boothId, 'booth_closing_count_id' => $countId],
            'reason' => 'Initial manual variance draft',
            'lines' => [['source_line_id' => $countLineId, 'variant_id' => $this->variantId, 'stock_lot_id' => null, 'expected_quantity' => '10', 'counted_quantity' => '9']],
        ];
        $otherCustodian = $this->seedOfficer($this->chapterId, ['BOOTH_CUSTODIAN'], 'Other Booth Custodian');
        $this->asBrowserOfficer($otherCustodian, (string) Str::uuid())->postJson("{$base}/adjs", $createBody)
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $created = $this->asBrowserOfficer($this->inventoryId, $createKey)
            ->postJson("{$base}/adjs", $createBody)->assertCreated();
        $adjId = $created->json('data.id');
        foreach ([
            $createBody,
            ['adj_kind' => 'claim_return_refund'] + $createBody,
            ['source' => ['booth_closing_count_id' => (string) Str::uuid()] + $createBody['source']] + $createBody,
        ] as $invalidDraft) {
            $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())->postJson("{$base}/adjs", $invalidDraft)
                ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_input');
        }

        $this->asBrowserOfficer($otherCustodian)->get("{$base}/adjs?booth_id={$boothId}")->assertOk()->assertJsonCount(0, 'data');
        $this->asBrowserOfficer($this->custodianId)->get("{$base}/adjs?booth_id={$boothId}")->assertOk()->assertJsonCount(1, 'data');
        foreach (['', '/print', '/history', '/versions/1', '/related'] as $suffix) {
            $this->asBrowserOfficer($otherCustodian)->get("{$base}/adjs/{$adjId}{$suffix}")
                ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        }
        $this->asBrowserOfficer($otherCustodian, (string) Str::uuid())
            ->putJson("{$base}/adjs/{$adjId}", ['expected_version' => 1] + $createBody)
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        foreach (['submit', 'revise', 'cancel'] as $transition) {
            $body = ['expected_version' => 1];
            if ($transition !== 'submit') {
                $body['reason'] = 'Other booth';
            }
            $this->asBrowserOfficer($otherCustodian, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/{$transition}", $body)
                ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        }

        $foreignBase = "/api/v1/chapters/{$this->otherChapterId}";
        $foreignOfficer = $this->seedOfficer($this->otherChapterId, ['INVENTORY', 'FINANCE'], 'Foreign Officer');
        foreach ([
            "/booths/{$boothId}/counts", "/booths/{$boothId}/returns", "/booths/{$boothId}/remittances",
            "/adjs/{$adjId}", "/adjs/{$adjId}/print", "/adjs/{$adjId}/history", "/adjs/{$adjId}/related",
            "/reports/booths?date_from=2026-01-01&date_to=2026-01-01&booth_id={$boothId}",
            "/reports/booths/print?date_from=2026-01-01&date_to=2026-01-01&booth_id={$boothId}",
        ] as $path) {
            $this->asBrowserOfficer($foreignOfficer)->get($foreignBase.$path)
                ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        }

        $foreignOutbox = DomainNotificationOutbox::count();
        foreach (["/booths/{$boothId}/close", "/adjs/{$adjId}/submit"] as $foreignMutation) {
            $this->asBrowserOfficer($foreignOfficer, (string) Str::uuid())
                ->postJson($foreignBase.$foreignMutation, ['expected_version' => 1])
                ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        }
        $this->assertSame($foreignOutbox, DomainNotificationOutbox::count());

        $op = $this->asBrowserOfficer($this->inventoryId)
            ->get("{$base}/adj-operations/by-key?operation_name=createAdj&action_key={$createKey}")
            ->assertOk();
        $opId = $op->json('data.operation_id');
        $this->asBrowserOfficer($this->inventoryId)->get("{$base}/adj-operations/{$opId}")->assertOk()->assertJsonPath('data.operation_id', $opId);
        $this->asBrowserOfficer($this->inventoryId)->get("{$base}/adjs")->assertOk()->assertJsonCount(1, 'data');
        $this->asBrowserOfficer($this->inventoryId)->get("{$base}/adjs/{$adjId}")->assertOk()->assertJsonPath('data.status', 'draft');

        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->putJson("{$base}/adjs/{$adjId}", [
                'expected_version' => 1,
                'adj_kind' => 'booth_count_variance',
                'source' => ['booth_id' => $boothId, 'booth_closing_count_id' => $countId],
                'reason' => 'Replaced variance note',
                'lines' => [['source_line_id' => $countLineId, 'variant_id' => $this->variantId, 'stock_lot_id' => null, 'expected_quantity' => '10', 'counted_quantity' => '8']],
            ])->assertOk()->assertJsonPath('data.material_version', 2);

        // Submit -> recount -> rejectAdj (final negative state).
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/submit", ['expected_version' => 2])->assertOk();
        $recLines = [['source_line_id' => $countLineId, 'recounted_quantity' => '8']];
        $recEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->reviewerId, 'adj_variance_count_sheet', $adjId, withInk: true);
        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$adjId}/recount", [
                'expected_version' => 3,
                'lines' => $recLines,
                'evidence' => [
                    'snapshot' => ['target' => ['purpose' => 'adj_variance_count_sheet', 'record_id' => $adjId], 'material_version' => 2, 'sha256' => CanonicalJson::sha256(['adj_id' => $adjId, 'material_version' => 2, 'lines' => $recLines])],
                    'bytes' => $recEv,
                ],
            ])->assertOk();
        $rejectKey = (string) Str::uuid();
        $this->asBrowserOfficer($this->headId, $rejectKey)
            ->postJson("{$base}/adjs/{$adjId}/reject", ['expected_version' => 4, 'reason' => 'Count error ruled invalid'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $rejectRecovery = "{$base}/adj-operations/by-key?operation_name=rejectAdj&action_key={$rejectKey}";
        $rejectOperation = $this->asBrowserOfficer($this->headId)->get($rejectRecovery)->assertOk()->json('data.operation_id');
        $headGrant = DutyGrant::where('user_id', $this->headId)->where('duty_code', 'CHAPTER_HEAD')->firstOrFail();
        $headGrant->update(['status' => 'revoked']);
        $this->asBrowserOfficer($this->headId)->get($rejectRecovery)->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');
        $this->asBrowserOfficer($this->headId)->get("{$base}/adj-operations/{$rejectOperation}")->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');
        $headGrant->update(['status' => 'active']);

        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/counts", [
                'expected_booth_version' => (int) Booth::findOrFail($boothId)->version,
                'counted_at' => $this->utc($this->boothOpen->addHours(3)),
                'lines' => [['variant_id' => $this->variantId, 'usable_quantity' => '8', 'damaged_quantity' => '0', 'unexplained_quantity' => '2', 'condition' => '2 missing on re-check']],
                'evidence' => $countEv,
            ])->assertConflict()->assertJsonPath('error.code', 'evidence_mismatch');

        // Fresh count & draft ADJ canceled by cancelAdj.
        $count2Ev = $this->uploadAndPickPngEvidence($this->chapterId, $this->reviewerId, 'booth_count_sheet', $boothId, withInk: true);
        $count2Key = (string) Str::uuid();
        $count2Res = $this->asBrowserOfficer($this->reviewerId, $count2Key)
            ->postJson("{$base}/booths/{$boothId}/counts", [
                'expected_booth_version' => (int) Booth::findOrFail($boothId)->version,
                'counted_at' => $this->utc($this->boothOpen->addHours(3)),
                'lines' => [['variant_id' => $this->variantId, 'usable_quantity' => '8', 'damaged_quantity' => '0', 'unexplained_quantity' => '2', 'condition' => '2 missing on re-check']],
                'evidence' => $count2Ev,
            ])->assertCreated();
        $bOp = $this->asBrowserOfficer($this->reviewerId)
            ->get("{$base}/booth-operations/by-key?operation_name=recordBoothClosingCount&action_key={$count2Key}")
            ->assertOk();
        $this->asBrowserOfficer($this->reviewerId)->get("{$base}/booth-operations/".$bOp->json('data.operation_id'))->assertOk();
        $varAdj2 = $count2Res->json('data.lines.0.variance_adj_id');
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$varAdj2}/cancel", ['expected_version' => 1, 'reason' => 'Duplicate variance draft'])
            ->assertOk()->assertJsonPath('data.status', 'canceled');

        // Mid-flow duty revocation & membership suspension fail closed immediately.
        DutyGrant::where('chapter_id', $this->chapterId)->where('user_id', $this->inventoryId)->where('duty_code', 'INVENTORY')->update(['status' => 'revoked']);
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/counts", [
                'expected_booth_version' => (int) Booth::findOrFail($boothId)->version,
                'counted_at' => $this->utc($this->boothOpen->addHours(3)),
                'lines' => [['variant_id' => $this->variantId, 'usable_quantity' => '10', 'damaged_quantity' => '0', 'unexplained_quantity' => '0', 'condition' => 'Check']],
                'evidence' => $count2Ev,
            ])->assertStatus(403)->assertJsonPath('error.code', 'duty_denied');

        ChapterMembership::where('chapter_id', $this->chapterId)->where('user_id', $this->reviewerId)->update(['membership_status' => 'suspended']);
        $this->asBrowserOfficer($this->reviewerId)
            ->get("{$base}/booth-operations/by-key?operation_name=recordBoothClosingCount&action_key={$count2Key}")
            ->assertStatus(404)->assertJsonPath('error.code', 'chapter_not_found');
    }

    public function test_stage4_committed_subjects_reach_only_current_authorized_subscribers(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $booth = $this->createCheckedOutBooth($base, '10');
        $boothId = $booth['id'];
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));

        $unassigned = User::findOrFail($this->seedOfficer($this->chapterId, ['BOOTH_CUSTODIAN'], 'Unassigned'));
        $denied = User::findOrFail($this->requesterId);
        $reader = User::findOrFail($this->headId);
        $member = User::findOrFail($this->financeId);
        $account = User::findOrFail($this->reviewerId);

        $sockets = [];
        foreach ([$reader, $member, $account, $unassigned, $denied] as $officer) {
            $officer->update(['password_hash' => Hash::make(self::PASSWORD)]);
            $cookies = $this->signIn($officer);
            [$socket, $socketId] = $this->connect($cookies);
            $channel = "private-stage1.chapter.{$this->chapterId}.user.{$officer->id}";
            $this->subscribe($socket, "{$base}/notification-subscriptions/authorize", [
                'socket_id' => $socketId, 'channel_name' => $channel,
            ], $cookies);
            $sockets[$officer->id] = [$socket, $channel];
        }

        $sale = $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash', 'amount_php' => '50.00', 'payer_name' => 'Booth buyer',
                    'received_at' => $this->utc($this->boothOpen->addMinutes(5)),
                    'payment_account_id' => null, 'channel_transaction_reference' => null,
                ],
            ])->assertCreated();
        $saleId = $sale->json('data.id');
        $proof = $this->uploadAndPickPngEvidence($this->chapterId, $this->inventoryId, 'booth_count_sheet', $boothId, withInk: true);
        $count = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/counts", [
                'expected_booth_version' => Booth::findOrFail($boothId)->version,
                'counted_at' => $this->utc($this->boothOpen->addHours(2)),
                'lines' => [['variant_id' => $this->variantId, 'usable_quantity' => '8', 'damaged_quantity' => '0', 'unexplained_quantity' => '1', 'condition' => 'One missing']],
                'evidence' => $proof,
            ])->assertCreated();
        $adjId = $count->json('data.lines.0.variance_adj_id');
        $specs = [
            'stage4.booth.changed.v1' => ['booth', $boothId],
            'stage4.booth-sale.changed.v1' => ['booth_sale', $saleId],
            'stage4.adj.changed.v1' => ['adj', $adjId],
        ];

        foreach (["{$base}/booths/{$boothId}", "{$base}/booths/{$boothId}/sales/{$saleId}"] as $subjectUrl) {
            $this->asBrowserOfficer($unassigned->id)->get($subjectUrl)
                ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        }

        $pending = DomainNotificationOutbox::whereNull('dispatched_at')->get();
        $events = $pending->whereIn('event_name', array_keys($specs));
        $this->assertEqualsCanonicalizing(array_keys($specs), $events->pluck('event_name')->unique()->values()->all());
        $subjectRead = app(NotificationSubjectRead::class);
        $canRead = fn (User $user, DomainNotificationOutbox $event): bool => DB::transaction(fn () => $subjectRead->allows($user, $event));
        foreach ($events as $event) {
            $this->assertTrue($canRead($reader, $event));
            $this->assertFalse($canRead($unassigned, $event));
            $this->assertFalse($canRead($denied, $event));
        }

        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        foreach ([$reader, $member, $account, $unassigned, $denied] as $recipient) {
            [$socket, $channel] = $sockets[$recipient->id];
            $expected = $pending->filter(fn (DomainNotificationOutbox $event) => $canRead($recipient, $event));
            $seen = [];
            foreach ($expected as $_) {
                $wire = $this->receive($socket);
                $this->assertNotNull($wire);
                $this->assertSame($channel, $wire['channel']);
                $notice = json_decode($wire['data'], true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame($this->chapterId, $notice['chapter_id']);
                if (isset($specs[$wire['event']])) {
                    $this->assertSame($specs[$wire['event']][0], $notice['resource_kind']);
                    $this->assertSame($specs[$wire['event']][1], $notice['resource_id']);
                }
                $seen[] = $notice['event_id'];
            }
            $this->assertEqualsCanonicalizing($expected->values()->modelKeys(), $seen);
            $this->assertQuiet($socket);
        }

        $outbox = app(DomainNotificationOutboxService::class);
        $record = function (int $version) use ($outbox, $specs): void {
            foreach ($specs as $name => [, $id]) {
                $outbox->recordIntent($name, $this->chapterId, $id, $version, 1);
            }
        };
        DB::beginTransaction();
        $record(2);
        DB::rollBack();
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        foreach ($sockets as [$socket]) {
            $this->assertQuiet($socket);
        }

        $writer = User::findOrFail($this->seedOfficer($this->chapterId, ['INVENTORY', 'CHAPTER_HEAD'], 'Control'));
        $writer->update(['password_hash' => Hash::make(self::PASSWORD)]);
        $cookies = $this->signIn($writer);
        $cancel = fn (int $version, string $key) => $this->http($cookies, ['X-Action-Key' => $key])
            ->post("{$base}/adjs/{$adjId}/cancel", ['expected_version' => $version, 'reason' => 'Duplicate variance']);
        $failed = $cancel(2, (string) Str::uuid());
        $this->assertSame(409, $failed->status(), $failed->body());
        $this->assertSame('version_conflict', $failed->json('error.code'));
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        foreach ($sockets as [$socket]) {
            $this->assertQuiet($socket);
        }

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
        $this->assertSame(200, $replayed->status(), $replayed->body());
        $this->assertEquals($canceled->json(), $replayed->json());
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        foreach ($sockets as [$socket]) {
            $this->assertQuiet($socket);
        }

        $reader->dutyGrants()->update(['status' => 'revoked', 'version' => 2]);
        $member->memberships()->update(['membership_status' => 'revoked', 'version' => 2]);
        $account->update(['status' => 'disabled', 'version' => 2]);
        [$control, $controlId] = $this->connect($cookies);
        $this->subscribe($control, "{$base}/notification-subscriptions/authorize", [
            'socket_id' => $controlId, 'channel_name' => "private-stage1.chapter.{$this->chapterId}.user.{$writer->id}",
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

    /** @return array<string, mixed> */
    private function createCheckedOutBooth(string $base, string $qty, array $lotQuantities = []): array
    {
        $createRes = $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths", [
                'event_id' => $this->eventId,
                'name' => 'Stage 4B Booth',
                'location_id' => $this->boothLocationId,
                'opens_at' => $this->utc($this->boothOpen),
                'closes_at' => $this->utc($this->boothClose),
                'custodian_id' => $this->custodianId,
                'cashier_id' => $this->cashierId,
                'prices' => [['variant_id' => $this->variantId, 'source' => 'catalogue_price', 'price_php' => '50.00', 'approval_reference' => 'PRICE-001']],
                'authorized_float_php' => '2000.00',
                'remittance_due_at' => $this->utc($this->boothClose->addHours(2)),
            ])->assertCreated();
        $boothId = $createRes->json('data.id');
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())->postJson("{$base}/booths/{$boothId}/submit", ['expected_version' => 1])->assertOk();
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())->postJson("{$base}/booths/{$boothId}/approve-operational", ['expected_version' => 2])->assertOk();
        $approved = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/booths/{$boothId}/approve-financial", ['expected_version' => 3])->assertOk()->json('data');

        $rf = InternalRf::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'rf_number' => 'CEBRF-2026-'.Str::random(6),
            'requester_user_id' => $this->requesterId, 'event_id' => $this->eventId, 'booth_id' => $boothId,
            'purpose' => 'booth_checkout', 'justification' => 'Booth stock', 'needed_at' => $this->boothOpen,
            'status' => 'approved', 'fulfillment_status' => 'unfulfilled', 'version' => 1, 'material_version' => 1, 'progress_version' => 1,
        ]);
        $rfLine = InternalRfLine::create([
            'id' => (string) Str::uuid(), 'rf_id' => $rf->id, 'line_order' => 1, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId,
            'requested_quantity' => $qty, 'approved_quantity' => $qty, 'reserved_quantity' => $qty, 'issued_quantity' => '0', 'canceled_quantity' => '0',
        ]);
        $checkoutLines = [];
        foreach (($lotQuantities ?: [$qty]) as $index => $lotQty) {
            $lot = InventoryLot::create([
                'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId,
                'location_id' => $this->stockroomLocationId, 'lot_code' => 'STK-4B-'.$index, 'condition' => 'USABLE', 'custody' => 'STOCKROOM',
                'quantity_on_hand' => $lotQty, 'original_quantity' => $lotQty, 'quantity_scale' => 0, 'stock_version' => 1, 'material_version' => 1,
                'immediately_allocatable' => true, 'restriction_state' => 'unrestricted',
            ]);
            $lot->update(['basis_segment_id' => $lot->id, 'segments' => [['basis_segment_id' => $lot->id, 'offset_quantity' => '0', 'quantity' => $lotQty]]]);
            $res = StockReservation::create([
                'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'source_type' => 'REQUISITION', 'source_id' => $rf->id,
                'source_line_id' => $rfLine->id, 'rf_line_id' => $rfLine->id, 'lot_id' => $lot->id,
                'quantity' => $lotQty, 'committed_quantity' => $lotQty, 'active_quantity' => $lotQty, 'fulfilled_quantity' => '0',
                'status' => 'ACTIVE', 'state' => 'active', 'version' => 1, 'material_version' => 1,
            ]);
            RfReservationAllocation::create([
                'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'reservation_id' => $res->id, 'lot_id' => $lot->id,
                'basis_segment_id' => $lot->id, 'offset_quantity' => '0', 'quantity' => $lotQty, 'consumed_quantity' => '0', 'released_quantity' => '0', 'status' => 'active',
            ]);
            $checkoutLines[] = [
                'rf_line_id' => $rfLine->id, 'reservation_id' => $res->id, 'expected_reservation_version' => 1, 'expected_reservation_material_version' => 1,
                'targets' => [['stock_lot_id' => $lot->id, 'basis_segment_id' => $lot->id, 'offset_quantity' => '0', 'quantity' => $lotQty, 'expected_lot_material_version' => 1, 'expected_stock_version' => 1]],
            ];
        }

        $prep = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/checkouts", [
                'rf_id' => $rf->id, 'expected_rf_version' => 1, 'expected_booth_version' => (int) $approved['version'],
                'lines' => $checkoutLines,
            ])->assertCreated();
        $coId = $prep->json('data.id');
        $ev = $this->uploadAndPickPngEvidence($this->chapterId, $this->custodianId, 'booth_checkout_acknowledgment', $coId, withInk: true);
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/checkouts/{$coId}/acknowledgments", [
                'expected_version' => 1, 'mode' => 'signed_paper_scan', 'recipient_id' => $this->custodianId,
                'acknowledged_at' => $this->utc($this->boothOpen), 'snapshot' => $prep->json('data.snapshot'), 'bytes' => $ev,
            ])->assertOk();
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/checkouts/{$coId}/post", ['expected_version' => 2])
            ->assertOk();

        return Booth::findOrFail($boothId)->toArray();
    }

    private function seedAdjAlternate(string $actorId, string $primaryId, string $duty, string $adjId): DutyGrant
    {
        $grant = DutyGrant::create([
            'chapter_id' => $this->chapterId, 'user_id' => $actorId, 'duty_code' => $duty,
            'replaces_user_id' => $primaryId, 'status' => 'active', 'is_alternate' => true,
            'scope' => ['unit_id' => null], 'valid_from' => now()->subDay(), 'valid_until' => now()->addDay(),
        ])->refresh();
        AuditLog::create([
            'chapter_id' => $this->chapterId, 'user_id' => $this->headId, 'action' => 'controlled:setAlternate',
            'entity_type' => 'setAlternate', 'entity_id' => $grant->id,
            'details' => [
                'grant_sha256' => $grant->approvalDigest(), 'decision_scope_reference' => "adj:{$adjId}",
                'approvals' => [['id' => (string) Str::uuid(), 'authority' => 'CHAPTER_HEAD']],
            ],
        ]);

        return $grant;
    }

    public function test_supplier_followup_contact_keeps_immutable_snapshots_and_recoverable_receipts(): void
    {
        $actor = $this->seedOfficer($this->chapterId, ['PURCHASING', 'INVENTORY'], 'Purchaser');
        $adj = Adj::create([
            'chapter_id' => $this->chapterId, 'adj_kind' => 'claim_return_refund', 'reference_number' => 'CEBADJ-2026-000987',
            'status' => 'posted_pending_followup', 'prepared_by' => $this->headId,
            'affected_custodian_user_ids_json' => [], 'source_json' => [], 'lines_json' => [],
            'reason' => 'Damaged event merchandise', 'movement_ids_json' => [], 'followups_json' => ['quarantine_pending' => true],
            'posted_at' => now('UTC'), 'posted_by' => $this->headId,
        ]);
        $postedSnapshot = [
            'id' => $adj->id, 'version' => 1,
            'source' => ['source_track' => 'track1', 'official_receipt_id' => (string) Str::uuid()],
            'followups' => ['quarantine_pending' => true, 'supplier_pending' => false],
        ];
        $adj->histories()->create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'operation_name' => 'postAdj',
            'actor_user_id' => $this->headId, 'occurred_at' => $adj->posted_at, 'version' => 1, 'material_version' => 1,
            'status' => $adj->status, 'snapshot_json' => $postedSnapshot,
        ]);
        $lot = InventoryLot::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId,
            'location_id' => $this->stockroomLocationId, 'lot_code' => 'DMG-FOLLOWUP', 'condition' => 'QUARANTINE', 'custody' => 'STOCKROOM',
            'quantity_on_hand' => '2', 'original_quantity' => '2', 'quantity_scale' => 0, 'stock_version' => 1, 'material_version' => 1,
            'immediately_allocatable' => false, 'restriction_state' => 'unrestricted', 'source_type' => 'ADJ_DAMAGE', 'source_id' => $adj->id,
        ]);
        $base = "/api/v1/chapters/{$this->chapterId}";
        $register = "$base/supplier-followups";
        $input = [
            'kind' => 'defective_return_claim', 'adj_id' => $adj->id, 'quarantine_lot_id' => $lot->id,
            'obligation_id' => null, 'repf_id' => null, 'po_id' => null, 'reason' => 'Request supplier replacement',
        ];
        $createKey = (string) Str::uuid();
        $created = $this->asBrowserOfficer($actor, $createKey)->postJson($register, $input)
            ->assertCreated()->assertHeader('X-Action-Replayed', 'false')->assertJsonPath('data.status', 'open');
        $this->assertSupplierContract($created, 'post', '', 'SupplierFollowup');
        $id = $created->json('data.id');
        $proof = $this->uploadAndPickPngEvidence($this->chapterId, $actor, 'supplier_followup_evidence', $id, withInk: true);
        $resolution = [
            'expected_version' => 1, 'disposition' => 'approved_write_off', 'rm_id' => null,
            'supplier_followup_evidence' => $proof, 'reason' => 'Supplier accepted the write-off.',
        ];
        $resolveKey = (string) Str::uuid();
        $this->asBrowserOfficer($actor, $resolveKey)->postJson("$register/$id/resolve", $resolution)
            ->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $this->asBrowserOfficer($actor)->get("$base/alerts?alert_type=supplier_followup_pending")
            ->assertOk()->assertJsonPath('data.0.record_id', $id);
        $this->asBrowserOfficer($actor, (string) Str::uuid())->postJson($register, $input)
            ->assertConflict()->assertJsonPath('error.code', 'supplier_followup_pending');
        $this->assertTrue($adj->refresh()->followups_json['supplier_pending']);
        $this->asBrowserOfficer($this->headId)->get("$base/adjs/{$adj->id}/versions/{$adj->version}")
            ->assertOk()->assertJsonPath('data.followups.supplier_pending', true)
            ->assertJsonPath('data.source', $postedSnapshot['source']);
        $this->asBrowserOfficer($this->headId)->get("$base/adjs/{$adj->id}/history")
            ->assertOk()->assertJsonCount(1, 'data');
        $list = $this->asBrowserOfficer($actor)->get("$register?q=987&kind=defective_return_claim&adj_id={$adj->id}")
            ->assertOk()->assertJsonPath('data.0.id', $id);
        $this->assertSupplierContract($list, 'get', '', 'SupplierFollowup');
        $this->asBrowserOfficer($actor)->get("$register?limit=1&limit=2")->assertBadRequest();

        $contact = ['expected_version' => 1, 'status' => 'supplier_contacted', 'notes' => 'Sent purchase details'];
        $contactKey = (string) Str::uuid();
        $first = $this->asBrowserOfficer($actor, $contactKey)->postJson("$register/$id/contact", $contact)
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.last_contact', $contact['notes']);
        $this->assertSupplierContract($first, 'post', '/{followup_id}/contact', 'SupplierFollowup');
        $this->asBrowserOfficer($actor, $contactKey)->postJson("$register/$id/contact", $contact)
            ->assertOk()->assertHeader('X-Action-Replayed', 'true')->assertExactJson($first->json());
        $this->asBrowserOfficer($actor, $contactKey)->postJson("$register/$id/contact", array_replace($contact, ['notes' => 'Different intent']))
            ->assertConflict()->assertJsonPath('error.code', 'action_key_conflict');
        $this->asBrowserOfficer($actor, (string) Str::uuid())->postJson("$register/$id/contact", $contact)
            ->assertConflict()->assertJsonPath('error.code', 'version_conflict');

        $history = $this->asBrowserOfficer($actor)->get("$register/$id/history?limit=1")
            ->assertOk()->assertJsonPath('data.0.version', 2);
        $this->assertSupplierContract($history, 'get', '/{followup_id}/history', 'SupplierFollowupHistoryEntry');
        $cursor = urlencode($history->json('page.next_cursor'));
        $this->asBrowserOfficer($actor)->get("$register/$id/history?limit=1&cursor=$cursor")
            ->assertOk()->assertJsonPath('data.0.version', 1);
        $this->asBrowserOfficer($actor, (string) Str::uuid())->postJson("$register/$id/contact", [
            'expected_version' => 2, 'status' => 'under_review', 'notes' => 'Checking the response',
        ])->assertOk()->assertJsonPath('data.version', 3);
        $this->asBrowserOfficer($actor)->get("$register/$id/history?limit=1&cursor=$cursor")
            ->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');

        $byKey = "$base/procurement-operations/by-key?operation_name=createSupplierFollowup&action_key=$createKey";
        $receipt = $this->asBrowserOfficer($actor)->get($byKey)
            ->assertOk()->assertJsonPath('data.result.status', 'open')->assertJsonPath('data.resource_kind', 'supplier_followup');
        $this->assertSupplierContract($receipt, 'get', '/by-key', 'ProcurementOperationReceipt');
        $contactReceipt = $this->asBrowserOfficer($actor)
            ->get("$base/procurement-operations/by-key?operation_name=recordSupplierFollowupContact&action_key=$contactKey")
            ->assertOk()->assertJsonPath('data.result.version', 2);
        $this->assertSupplierContract($contactReceipt, 'get', '/by-key', 'ProcurementOperationReceipt');
        $this->asBrowserOfficer($actor)->get("$base/procurement-operations/".$receipt->json('data.operation_id'))
            ->assertOk()->assertExactJson($receipt->json());
        $this->asBrowserOfficer($this->headId)->get($byKey)
            ->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');
        $this->assertSame(3, DomainNotificationOutbox::where('event_name', 'stage4.supplier-followup.changed.v1')->count());
        $this->asBrowserOfficer($actor, $resolveKey)->postJson("$register/$id/resolve", $resolution)
            ->assertConflict()->assertJsonPath('error.code', 'version_conflict');
        $resolution['expected_version'] = 3;
        $missing = array_replace($proof, ['evidence_id' => (string) Str::uuid()]);
        $mismatch = array_replace($proof, ['version_id' => (string) Str::uuid()]);
        foreach (['evidence_missing' => $missing, 'evidence_mismatch' => $mismatch] as $code => $binding) {
            $conflict = $this->asBrowserOfficer($actor, $resolveKey)->postJson("$register/$id/resolve", array_replace($resolution, [
                'supplier_followup_evidence' => $binding,
            ]))->assertJsonPath('error.code', $code);
            $this->assertLockedNullConflict($conflict, 'ResolveSupplierFollowupConflict', 'Stage4Conflict');
        }
        $evidence = EvidenceRecord::findOrFail($proof['evidence_id']);
        $evidence->update(['technical_state' => 'invalid']);
        $this->asBrowserOfficer($actor, $resolveKey)->postJson("$register/$id/resolve", $resolution)
            ->assertConflict()->assertJsonPath('error.code', 'evidence_invalid');
        $evidence->update(['technical_state' => 'ready']);
        $binding = EvidenceBinding::create([
            'chapter_id' => $this->chapterId, 'source_type' => 'supplier_followup_evidence', 'source_id' => $id,
            'evidence_id' => $evidence->id, 'blob_id' => $proof['attachments'][0]['attachment_id'],
            'recipient_name' => '', 'item_fingerprint' => str_repeat('0', 64), 'status' => 'active',
        ]);
        $this->asBrowserOfficer($actor, $resolveKey)->postJson("$register/$id/resolve", $resolution)
            ->assertConflict()->assertJsonPath('error.code', 'evidence_mismatch');
        $binding->delete();
        $this->assertSame(3, SupplierFollowupHistory::where('followup_id', $id)->count());
        $this->assertSame(3, DomainNotificationOutbox::where('event_name', 'stage4.supplier-followup.changed.v1')->count());
        $resolved = $this->asBrowserOfficer($actor, $resolveKey)->postJson("$register/$id/resolve", $resolution)
            ->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.version', 4);
        $this->assertSupplierContract($resolved, 'post', '/{followup_id}/resolve', 'SupplierFollowup');
        $this->asBrowserOfficer($actor, $resolveKey)->postJson("$register/$id/resolve", $resolution)
            ->assertOk()->assertHeader('X-Action-Replayed', 'true')->assertExactJson($resolved->json());
        $this->asBrowserOfficer($actor, (string) Str::uuid())->postJson("$register/$id/resolve", array_replace($resolution, [
            'expected_version' => 4,
        ]))->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $this->assertFalse($adj->refresh()->followups_json['supplier_pending']);
        $this->assertSame('posted_pending_followup', $adj->status);
        $this->assertSame(4, DomainNotificationOutbox::where('event_name', 'stage4.supplier-followup.changed.v1')->count());
    }

    public function test_supplier_followup_requires_a_live_funded_cancellation_commitment(): void
    {
        $actor = $this->seedOfficer($this->chapterId, ['BUDGET_APPROVER'], 'Budget Approver');
        $buyer = Buyer::create(['chapter_id' => $this->chapterId, 'name' => 'Buyer']);
        $so = SalesOrder::create(['chapter_id' => $this->chapterId, 'buyer_id' => $buyer->id, 'status' => 'canceled']);
        $repf = Repf::create(['chapter_id' => $this->chapterId, 'prepared_by' => $actor, 'status' => 'approved']);
        $obligation = FinancialResolutionObligation::create([
            'chapter_id' => $this->chapterId, 'so_id' => $so->id, 'kind' => 'funded_so_cancellation',
            'amount_php' => '100.00', 'or_ids' => [], 'repf_id' => $repf->id, 'reason' => 'Canceled funded SO',
            'created_at' => now('UTC'),
        ]);

        $url = "/api/v1/chapters/{$this->chapterId}/supplier-followups";
        $input = [
            'kind' => 'funded_cancellation_commitment', 'adj_id' => null, 'quarantine_lot_id' => null,
            'obligation_id' => $obligation->id, 'repf_id' => $repf->id, 'po_id' => null, 'reason' => 'Verify RepF disposition',
        ];
        $key = (string) Str::uuid();
        $this->asBrowserOfficer($actor, $key)->postJson($url, array_replace($input, ['repf_id' => (string) Str::uuid()]))
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $repf->update(['status' => 'canceled']);
        $this->asBrowserOfficer($actor, $key)->postJson($url, $input)
            ->assertConflict()->assertJsonPath('error.code', 'target_locked');
        $repf->update(['status' => 'approved']);
        $created = $this->asBrowserOfficer($actor, $key)->postJson($url, $input)
            ->assertCreated()->assertJsonPath('data.obligation_id', $obligation->id);
        $this->asBrowserOfficer($actor, $key)->postJson($url, $input)
            ->assertCreated()->assertHeader('X-Action-Replayed', 'true')->assertExactJson($created->json());
        $detail = $this->asBrowserOfficer($actor)->get($url.'/'.$created->json('data.id'))
            ->assertOk()->assertExactJson($created->json());
        $this->assertSupplierContract($detail, 'get', '/{followup_id}', 'SupplierFollowup');

        $anotherObligation = $obligation->replicate();
        $anotherObligation->created_at = now('UTC');
        $anotherObligation->save();
        $this->asBrowserOfficer($actor, (string) Str::uuid())->postJson($url, array_replace($input, ['obligation_id' => $anotherObligation->id]))
            ->assertCreated();
        $list = $this->asBrowserOfficer($actor)->get("$url?limit=1")->assertOk();
        $next = urlencode($list->json('page.next_cursor'));
        $this->asBrowserOfficer($actor)->get("$url?limit=1&cursor=$next")->assertOk()->assertJsonCount(1, 'data');
        $this->travel(6)->minutes();
        $this->asBrowserOfficer($actor)->get("$url?limit=1&cursor=$next")
            ->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');
        $this->travelBack();

        $history = SupplierFollowupHistory::where('followup_id', $created->json('data.id'));
        foreach (['update', 'delete'] as $method) {
            try {
                $method === 'update' ? (clone $history)->update(['reason' => 'changed']) : (clone $history)->delete();
                $this->fail("History {$method} should be rejected");
            } catch (LogicException $exception) {
                $this->assertSame('Supplier follow-up history is append-only.', $exception->getMessage());
            }
        }
        $this->assertSame(1, $history->count());
    }

    public function test_supplier_followup_verifies_all_six_live_dispositions(): void
    {
        $actor = $this->seedOfficer($this->chapterId, ['PURCHASING', 'INVENTORY'], 'Purchaser');
        $buyer = Buyer::create(['chapter_id' => $this->chapterId, 'name' => 'Funded buyer']);
        $so = SalesOrder::create(['chapter_id' => $this->chapterId, 'buyer_id' => $buyer->id, 'status' => 'canceled']);
        $repf = Repf::create(['chapter_id' => $this->chapterId, 'prepared_by' => $actor, 'status' => 'approved']);
        $po = PurchaseOrder::create([
            'chapter_id' => $this->chapterId, 'prepared_by' => $actor, 'repf_id' => $repf->id,
            'status' => 'issued', 'supplier_selection_id' => (string) Str::uuid(), 'supplier' => [],
            'delivery_location' => 'Stockroom', 'expected_delivery_date' => now('UTC')->toDateString(),
            'payment_and_delivery_terms' => 'On delivery', 'total_amount_php' => '100.00',
        ]);
        $obligation = FinancialResolutionObligation::create([
            'chapter_id' => $this->chapterId, 'so_id' => $so->id, 'kind' => 'funded_so_cancellation',
            'amount_php' => '100.00', 'or_ids' => [], 'po_id' => $po->id, 'repf_id' => $repf->id,
            'reason' => 'Canceled funded SO', 'created_at' => now('UTC'),
        ]);
        $variant = ['variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'quantity_scale' => 0];
        $repfLine = RepfLine::create($variant + [
            'repf_id' => $repf->id, 'line_number' => 1, 'trigger_kind' => 'so',
            'item_id' => CatalogueVariant::findOrFail($this->variantId)->item_id,
            'so_id' => $so->id, 'requested_quantity' => 1, 'remaining_to_order_quantity' => 0,
            'estimated_unit_cost_php' => 100, 'estimated_line_total_php' => 100, 'net_need_breakdown' => [],
        ]);
        $line = PurchaseOrderLine::create($variant + [
            'po_id' => $po->id, 'repf_id' => $repf->id, 'repf_line_id' => $repfLine->id,
            'ordered_quantity' => 1, 'outstanding_quantity' => 0, 'unit_price_php' => 100,
            'line_total_php' => 100, 'accepted_quantity' => 1,
        ]);
        $rm = ReceivingReport::create([
            'chapter_id' => $this->chapterId, 'prepared_by' => $actor, 'status' => 'draft',
            'source_kind' => 'po', 'source_id' => $po->id, 'source_reference' => 'Test PO',
            'source_material_version' => 1, 'location_id' => $this->stockroomLocationId, 'posted_at' => now('UTC'),
        ]);
        $rmLine = $rm->lines()->create($variant + [
            'source_line_id' => $line->id, 'line_number' => 1, 'delivered_quantity' => 1, 'accepted_quantity' => 1,
        ]);

        foreach ([
            ['po_canceled', 'canceled', null],
            ['po_closed_short', 'closed_short', null],
            ['po_closed_short', 'receiving_complete', null],
            ['supplier_replacement_received', 'receiving_complete', $rm->id],
            ['reallocated_to_chapter_stock', 'receiving_complete', $rm->id],
            ['reallocated_to_chapter_stock', 'receiving_complete', null],
            ['supplier_credit_received', 'closed_short', null],
            ['approved_write_off', 'closed_short', null],
        ] as [$disposition, $verifiedStatus, $rmId]) {
            $po->update(['status' => 'issued']);
            $followup = SupplierFollowup::create([
                'chapter_id' => $this->chapterId, 'prepared_by' => $actor, 'status' => 'supplier_contacted',
                'kind' => 'funded_cancellation_commitment', 'obligation_id' => $obligation->id,
                'repf_id' => $repf->id, 'po_id' => $po->id, 'reason' => 'Verify the supplier disposition',
            ]);
            [, , $proof] = $this->storeReadyPaperEvidence($this->chapterId, $actor, 'supplier_followup_evidence', $followup->id);
            $url = "/api/v1/chapters/{$this->chapterId}/supplier-followups/{$followup->id}/resolve";
            $key = (string) Str::uuid();
            $resolve = [
                'expected_version' => 1, 'disposition' => $disposition, 'reason' => 'Supplier confirmed',
                'rm_id' => $rmId,
                'supplier_followup_evidence' => $proof,
            ];
            $this->asBrowserOfficer($actor, $key)->postJson($url, $resolve)
                ->assertConflict()->assertJsonPath('error.code', 'supplier_followup_pending');
            $po->update(['status' => $verifiedStatus]);
            if ($disposition === 'po_closed_short' && $verifiedStatus === 'receiving_complete') {
                $line->update(['so_id' => $so->id, 'outstanding_quantity' => 1]);
                $this->asBrowserOfficer($actor, $key)->postJson($url, $resolve)
                    ->assertConflict()->assertJsonPath('error.code', 'supplier_followup_pending');
                $line->update(['outstanding_quantity' => 0]);
            }
            if ($disposition === 'supplier_replacement_received') {
                $line->update(['so_id' => null]);
                $rm->update(['status' => 'posted', 'posted_at' => $obligation->created_at->addSecond()]);
                $this->asBrowserOfficer($actor, $key)->postJson($url, $resolve)
                    ->assertConflict()->assertJsonPath('error.code', 'supplier_followup_pending');
                $line->update(['so_id' => $so->id]);
            }
            if ($disposition === 'reallocated_to_chapter_stock' && $rmId !== null) {
                $line->update(['linked_demand_canceled' => true]);
                InventoryLot::create($variant + [
                    'chapter_id' => $this->chapterId, 'location_id' => $this->stockroomLocationId,
                    'lot_code' => 'REALLOCATED', 'condition' => 'USABLE', 'custody' => 'STOCKROOM',
                    'quantity_on_hand' => 1, 'original_quantity' => 1, 'source_type' => 'po_rm',
                    'source_id' => $rm->id, 'rm_line_id' => $rmLine->id,
                ]);
            }
            $response = $this->asBrowserOfficer($actor, $key)->postJson($url, $resolve);
            $this->assertSame(200, $response->status(), "$disposition: ".$response->getContent());
            $response->assertJsonPath('data.status', 'resolved');
        }
    }

    public function test_supplier_followup_closes_funded_obligation_after_both_legs(): void
    {
        $actor = $this->seedOfficer($this->chapterId, ['PURCHASING', 'INVENTORY', 'RECEIVING'], 'Purchaser');
        $url = "/api/v1/chapters/{$this->chapterId}/supplier-followups";
        foreach ([true, false] as $moneyFirst) {
            $buyer = Buyer::create(['chapter_id' => $this->chapterId, 'name' => 'Funded buyer']);
            $so = SalesOrder::create([
                'chapter_id' => $this->chapterId, 'buyer_id' => $buyer->id, 'status' => 'canceled',
                'blocks_so_closure' => true, 'financial_resolution_status' => 'pending_stage4_resolution',
            ]);
            $repf = Repf::create(['chapter_id' => $this->chapterId, 'prepared_by' => $actor, 'status' => 'approved']);
            $obligation = FinancialResolutionObligation::create([
                'chapter_id' => $this->chapterId, 'so_id' => $so->id, 'kind' => 'funded_so_cancellation',
                'amount_php' => '100.00', 'or_ids' => [], 'repf_id' => $repf->id, 'reason' => 'Canceled funded SO',
                'created_at' => now('UTC'),
            ]);
            $this->settleSupplierClosureFixture($actor, $url, $so, $obligation, $repf, $moneyFirst);
        }
    }

    private function settleSupplierClosureFixture(string $actor, string $url, SalesOrder $so, FinancialResolutionObligation $obligation, Repf $repf, bool $moneyFirst): void
    {
        $po = null;
        if (DB::getDriverName() === 'mysql' && getenv('MYSQL_ROOT_PASSWORD') && $moneyFirst) {
            $selectionId = (string) Str::uuid();
            $repf->update(['supplier_selection_json' => ['selections' => [$selectionId => ['id' => $selectionId]]]]);
            $po = PurchaseOrder::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $this->chapterId, 'prepared_by' => $actor, 'repf_id' => $repf->id,
                'status' => 'draft', 'supplier_selection_id' => $selectionId, 'supplier' => [],
                'delivery_location' => 'Stockroom', 'expected_delivery_date' => now('UTC')->toDateString(),
                'payment_and_delivery_terms' => 'On delivery', 'total_amount_php' => '100.00',
            ]);
            $obligation->update(['po_id' => $po->id]);
        }
        $input = [
            'kind' => 'funded_cancellation_commitment', 'adj_id' => null, 'quarantine_lot_id' => null,
            'obligation_id' => $obligation->id, 'repf_id' => $repf->id, 'po_id' => $po?->id, 'reason' => 'Confirm cancellation',
        ];
        if ($po !== null) {
            $results = $this->overlapSupplierWorkers('SELECT id FROM sales_orders WHERE id = ? FOR UPDATE', $so->id, [
                $this->supplierJob($actor, $url, $input, (string) Str::uuid()),
                $this->supplierJob($actor, $url, $input, (string) Str::uuid()),
            ]);
            $this->assertEqualsCanonicalizing([201, 409], array_column($results, 'status'), json_encode($results));
            $this->assertSame('supplier_followup_pending', collect($results)->firstWhere('status', 409)['body']['error']['code']);
            $id = collect($results)->firstWhere('status', 201)['body']['data']['id'];
        } else {
            $id = $this->asBrowserOfficer($actor, (string) Str::uuid())->postJson($url, $input)->assertCreated()->json('data.id');
        }
        $this->asBrowserOfficer($actor, (string) Str::uuid())->postJson("$url/$id/contact", [
            'expected_version' => 1, 'status' => 'supplier_contacted', 'notes' => 'Called supplier',
        ])->assertOk();
        [, , $proof] = $this->storeReadyPaperEvidence($this->chapterId, $actor, 'supplier_followup_evidence', $id);
        $resolve = [
            'expected_version' => 2, 'disposition' => 'po_canceled', 'rm_id' => null,
            'supplier_followup_evidence' => $proof, 'reason' => 'Supplier confirmed cancellation',
        ];
        $key = (string) Str::uuid();
        $this->asBrowserOfficer($actor, $key)->postJson("$url/$id/resolve", $resolve)
            ->assertConflict()->assertJsonPath('error.code', 'supplier_followup_pending');
        if ($po !== null) {
            $this->overlapReceivingCancellation($po, $actor, "$url/$id/resolve", $resolve);
        }
        $repf->update(['status' => 'canceled']);
        $this->finishSupplierClosureFixture($resolve, $actor, "$url/$id/resolve", $key, $so, $obligation, $moneyFirst, $po?->id);
    }

    private function finishSupplierClosureFixture(array $resolve, string $actor, string $url, string $key,
        SalesOrder $so, FinancialResolutionObligation $obligation, bool $moneyFirst, ?string $poId): void
    {
        $financial = DB::table('financial_resolutions')->where('obligation_id', $obligation->id);
        $financial->insert([
            'id' => (string) Str::uuid(), 'chapter_id' => $so->chapter_id, 'obligation_id' => $obligation->id,
            'status' => $moneyFirst ? 'executed' : 'approved_pending_execution',
            'source_kind' => 'financial_obligation', 'resolution_mode' => 'refund_disbursement',
            'so_id' => $so->id, 'amount_php' => $obligation->amount_php, 'reason' => 'Funded cancellation',
            'prepared_by' => $actor,
        ]);
        $this->assertTrue($so->refresh()->blocks_so_closure);
        if ($poId !== null) {
            $base = "/api/v1/chapters/{$this->chapterId}";
            $cancel = ['expected_version' => 1, 'expected_material_version' => 1, 'reason' => 'Supplier accepted cancellation'];
            $results = $this->overlapSupplierWorkers('SELECT id FROM repfs WHERE id = ? FOR UPDATE', $obligation->repf_id, [
                $this->supplierJob($actor, "$base/purchase-orders/$poId/cancel", $cancel, (string) Str::uuid()),
                $this->supplierJob($actor, $url, $resolve, $key),
            ], queueFirst: true);
            $this->assertSame(200, $results[0]['status'], json_encode($results[0]));
            if ($results[1]['status'] === 409) {
                $this->assertSame('supplier_followup_pending', $results[1]['body']['error']['code']);
                $this->asBrowserOfficer($actor, $key)->postJson($url, $resolve)->assertOk();
            } else {
                $this->assertSame(200, $results[1]['status'], json_encode($results[1]));
            }
        } elseif (DB::getDriverName() === 'mysql' && getenv('MYSQL_ROOT_PASSWORD')) {
            $results = $this->overlapSupplierWorkers('SELECT id FROM sales_orders WHERE id = ? FOR UPDATE', $so->id, [
                $this->supplierJob($actor, $url, $resolve, $key),
                $this->supplierJob($actor, $url, $resolve, $key),
            ]);
            $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
            $this->assertEqualsCanonicalizing(['false', 'true'], array_column($results, 'replayed'));
            $this->assertEquals($results[0]['body'], $results[1]['body']);
            $followupId = $results[0]['body']['data']['id'];
            $this->assertSame(1, SupplierFollowupHistory::where('followup_id', $followupId)
                ->where('action', 'resolveSupplierFollowup')->count());
            $this->assertSame(1, ActionReceipt::where('chapter_id', $this->chapterId)
                ->where('operation', 'resolveSupplierFollowup')->where('key', $key)->count());
            $this->assertSame(1, DomainNotificationOutbox::where('resource_id', $followupId)
                ->where('event_name', 'stage4.supplier-followup.changed.v1')->where('resource_version', 3)->count());
        } else {
            $this->asBrowserOfficer($actor, $key)->postJson($url, $resolve)->assertOk();
        }
        if (! $moneyFirst) {
            $this->assertTrue($obligation->refresh()->blocks_so_closure);
            $untracked = PurchaseOrder::create([
                'chapter_id' => $this->chapterId, 'prepared_by' => $actor, 'repf_id' => $obligation->repf_id,
                'status' => 'issued', 'supplier_selection_id' => (string) Str::uuid(), 'supplier' => [],
                'delivery_location' => 'Stockroom', 'expected_delivery_date' => now('UTC')->toDateString(),
                'payment_and_delivery_terms' => 'On delivery', 'total_amount_php' => '100.00',
            ]);
            DB::transaction(function () use ($so, $financial, $obligation, $actor, $untracked): void {
                $lockedSo = SalesOrder::whereKey($so->id)->lockForUpdate()->firstOrFail();
                $closure = app(SupplierObligationClosureCoordinator::class);
                $obligations = $closure->lockObligations($lockedSo);
                $locked = $obligations[$obligation->id];
                $closure->lockFinancialResolutions($lockedSo, $obligations);
                $financial->update(['status' => 'executed']);
                $settlements = $closure->lockFinancialResolutions($lockedSo, $obligations);
                $followups = SupplierFollowup::where('obligation_id', $locked->id)->orderBy('id')->lockForUpdate()->get();
                $sources = $closure->lockCommitments($lockedSo->chapter_id, $obligations, $followups, null);
                $closure->recalculate($lockedSo, $obligations, $settlements, $followups, $sources, $actor, now('UTC'));
                $this->assertTrue($locked->refresh()->blocks_so_closure);
                $this->assertTrue($lockedSo->refresh()->blocks_so_closure);
                $untracked->update(['status' => 'canceled']);
                $sources = $closure->lockCommitments($lockedSo->chapter_id, $obligations, $followups, null);
                $closure->recalculate($lockedSo, $obligations, $settlements, $followups, $sources, $actor, now('UTC'));
            });
        }
        $this->assertFalse($so->refresh()->blocks_so_closure);
        $this->assertSame('none', $so->financial_resolution_status);
        $this->assertSame('resolved', $obligation->refresh()->status);
        $this->assertFalse($obligation->blocks_so_closure);
        $this->assertSame($actor, $obligation->resolved_by);
        $snapshot = SalesOrderVersion::where('so_id', $so->id)->where('version', $so->version)->sole()->snapshot_json;
        $this->assertFalse($snapshot['blocks_so_closure']);
        $this->assertSame([], $snapshot['financial_resolution_obligations']);
        $path = "/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}";
        foreach ([$path, "$path/versions/{$so->version}"] as $read) {
            $this->asBrowserOfficer($actor)->get($read)->assertOk()
                ->assertJsonPath('data.blocks_so_closure', false)
                ->assertJsonPath('data.financial_resolution_obligations', []);
        }
    }

    private function overlapReceivingCancellation(PurchaseOrder $po, string $actor, string $url, array $resolve): void
    {
        $rm = ReceivingReport::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId, 'prepared_by' => $actor, 'status' => 'draft',
            'source_kind' => 'po', 'source_id' => $po->id, 'source_reference' => 'Test PO',
            'source_material_version' => 1, 'location_id' => $this->stockroomLocationId,
        ]);
        $cancel = ['expected_version' => 1, 'expected_material_version' => 1, 'reason' => 'Supplier did not deliver'];
        $replacement = array_replace($resolve, ['disposition' => 'supplier_replacement_received', 'rm_id' => $rm->id]);
        $base = "/api/v1/chapters/{$this->chapterId}";
        $results = $this->overlapSupplierWorkers('SELECT id FROM purchase_orders WHERE id = ? FOR UPDATE', $po->id, [
            $this->supplierJob($actor, "$base/receiving-reports/{$rm->id}/cancel", $cancel, (string) Str::uuid()),
            $this->supplierJob($actor, $url, $replacement, (string) Str::uuid()),
        ], queueFirst: true);
        $this->assertSame([200, 409], array_column($results, 'status'), json_encode($results));
        $this->assertSame('supplier_followup_pending', $results[1]['body']['error']['code']);
        $this->assertSame('canceled', $rm->refresh()->status);
    }

    private function supplierJob(string $actor, string $path, array $body, string $key): array
    {
        return $this->browserSessionFor($actor) + [
            'origin' => $this->browserOrigin, 'path' => $path, 'body' => $body, 'action_key' => $key,
            'evidence_root' => Storage::disk('evidence')->path(''),
        ];
    }

    private function overlapSupplierWorkers(string $lockSql, string $id, array $jobs, bool $queueFirst = false): array
    {
        $mysql = config('database.connections.mysql');
        $observer = new \PDO("mysql:host={$mysql['host']};port={$mysql['port']}", 'root', getenv('MYSQL_ROOT_PASSWORD'));
        $deadlocks = static fn () => $observer->query("SELECT count FROM information_schema.innodb_metrics WHERE name = 'lock_deadlocks'")->fetchColumn();
        $before = $deadlocks();
        $this->assertIsNumeric($before);
        [$results, $waiters] = $this->runOverlappingWorkers($lockSql, [$id], $jobs, $queueFirst);
        $this->assertSame(count($jobs), $waiters, json_encode($results));
        $this->assertSame($before, $deadlocks());

        return $results;
    }

    public function test_supplier_followup_resolved_receipt_requires_current_duties_and_evidence_read(): void
    {
        $path = base_path('../contracts/stage4/examples.yaml');
        if (! is_file($path)) {
            $this->assertNotSame('1', getenv('OPENAPI_REQUIRE_SPEC'), 'Locked Stage 4 examples are required.');
            $this->markTestSkipped('Stage 4 contract examples are unavailable.');
        }

        $actor = $this->seedOfficer($this->chapterId, ['PURCHASING', 'INVENTORY'], 'Purchaser with evidence access');
        $examples = Yaml::parseFile($path)['cases'];
        $body = collect($examples)->firstWhere('name', 'stage4-06-AC-20-supplier-resolved-readProcurementOperation')['response']['body'];
        $body['data']['chapter_id'] = $this->chapterId;
        $body['data']['actor_id'] = $actor;
        $body['data']['result']['chapter_id'] = $this->chapterId;
        $body['data']['result']['prepared_by'] = $actor;
        $operation = 'resolveSupplierFollowup';
        $key = $body['data']['action_key'];
        $receipt = ActionReceipt::create([
            'id' => $body['data']['operation_id'], 'chapter_id' => $this->chapterId, 'user_id' => $actor,
            'operation' => $operation, 'key' => $key, 'evidence_scope' => '',
            'fingerprint' => hash('sha256', 'resolution fixture'), 'status' => 200, 'result' => $body,
        ]);
        $base = "/api/v1/chapters/{$this->chapterId}/procurement-operations";
        $paths = ["$base/{$receipt->id}", "$base/by-key?operation_name=$operation&action_key=$key"];

        foreach ($paths as $index => $url) {
            $recovered = $this->asBrowserOfficer($actor)->get($url)
                ->assertOk()->assertHeader('Cache-Control', 'no-store')->assertExactJson($body);
            $this->assertSupplierContract($recovered, 'get', $index === 0 ? '/{operation_id}' : '/by-key', 'ProcurementOperationReceipt');
            $this->asBrowserOfficer($this->headId)->get($url)
                ->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');
        }
        DutyGrant::where('user_id', $actor)->where('duty_code', 'INVENTORY')->update(['status' => 'revoked']);
        foreach ($paths as $url) {
            $this->asBrowserOfficer($actor)->get($url)
                ->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');
        }
        DutyGrant::where('user_id', $actor)->where('duty_code', 'INVENTORY')->update(['status' => 'active']);
        DutyGrant::where('user_id', $actor)->where('duty_code', 'PURCHASING')->update(['status' => 'revoked']);
        $this->asBrowserOfficer($actor)->get($paths[0])
            ->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');
    }

    private function assertSupplierContract(TestResponse $response, string $method, string $suffix, string $recordSchema): void
    {
        $path = base_path('../contracts/stage4/openapi.yaml');
        if (! is_file($path)) {
            $this->assertNotSame('1', getenv('OPENAPI_REQUIRE_SPEC'), 'Locked Stage 4 OpenAPI is required.');

            return;
        }

        static $spec;
        $spec ??= Yaml::parseFile($path);
        $schemas = $spec['components']['schemas'];
        $receipt = $recordSchema === 'ProcurementOperationReceipt';
        $resource = $receipt ? 'procurement-operations' : 'supplier-followups';
        $status = $response->getStatusCode();
        $contract = $spec['paths']['/api/v1/chapters/{chapter_id}/'.$resource.$suffix][$method]['responses'][$status];
        $response->assertHeader('Cache-Control', 'no-store');
        if (isset($contract['headers']['X-Action-Replayed'])) {
            $response->assertHeader('X-Action-Replayed', 'false');
        }

        $resultRef = $contract['content']['application/json']['schema']['$ref'];
        $resultSchema = $schemas[basename($resultRef)];
        $this->assertEqualsCanonicalizing($resultSchema['required'], array_keys($response->json()));
        $data = $response->json('data');
        foreach (array_is_list($data) ? $data : [$data] as $row) {
            $this->assertEqualsCanonicalizing($schemas[$recordSchema]['required'], array_keys($row));
            if ($receipt) {
                $this->assertEqualsCanonicalizing($schemas['SupplierFollowup']['required'], array_keys($row['result']));
            }
        }
    }

    private function seedOfficer(string $chapterId, array $duties, string $name): string
    {
        $email = Str::slug($name).'-'.Str::random(6).'@ysp.invalid';
        $user = User::create([
            'id' => (string) Str::uuid(),
            'public_id' => $email,
            'name' => $name,
            'email' => $email,
            'password_hash' => hash('sha256', 'Password123!'),
            'status' => 'active',
            'version' => 1,
        ]);
        $user->mfaCredential()->create([
            'secret' => '',
            'encrypted_seed' => TOTP::generate()->getSecret(),
            'is_confirmed' => true,
        ]);
        ChapterMembership::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapterId,
            'user_id' => $user->id,
            'membership_status' => 'active',
            'version' => 1,
        ]);
        foreach ($duties as $duty) {
            DutyGrant::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'user_id' => $user->id,
                'duty_code' => $duty,
                'status' => 'active',
                'is_alternate' => false,
                'valid_from' => now('UTC')->subDay(),
                'valid_until' => null,
            ]);
        }

        return $user->id;
    }

    private function seedEffectivePolicies(): void
    {
        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'BoothReferenceSeriesPolicyValue', ['document_kind' => 'BOOTH', 'prefix' => 'CEBBOOTH', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue', ['document_kind' => 'IS_AR', 'prefix' => 'CEBISAR', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('reference_series', 'FINANCE', 'OrReferenceSeriesPolicyValue', ['document_kind' => 'OR', 'prefix' => 'CEBOR', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('booth_policy', 'FINANCE', 'BoothPolicyValue', [
            'max_float_php' => '5000.00', 'default_remittance_window_hours' => 24, 'allow_event_price_override' => true,
            'require_finance_approval_for_price_override' => true, 'allow_manual_or_booklets' => true, 'max_manual_or_booklet_size' => 100,
            'require_independent_closeout_review' => true,
        ]);
        $this->seedPolicy('payment_accounts', 'FINANCE', 'PaymentAccountsPolicyValue', ['accounts' => [[
            'payment_account_id' => $this->gcashAccountId, 'channel' => 'gcash', 'account_code' => 'GCASH-MAIN',
            'label' => 'YSP Cebu GCash', 'treasury_or_account_holder' => 'YSP Cebu', 'masked_account_number' => '0917****890', 'active' => true,
        ]]]);
        $this->seedPolicy('price', 'FINANCE', 'CataloguePricePolicyValue', ['currency' => 'PHP', 'amount' => '50.00'], $this->variantId);
        $this->seedAdjPolicies();
    }

    private function seedAdjPolicies(): void
    {
        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'AdjReferenceSeriesPolicyValue', ['document_kind' => 'ADJ', 'prefix' => 'CEBADJ', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('adj_operational_policy', 'CHAPTER_HEAD', 'AdjOperationalPolicyValue', [
            'return_window_days' => 14,
            'ordinary_claim_approving_duties' => ['INVENTORY', 'SALES_REVIEWER'],
            'variance_fallback_approving_duties' => ['INDEPENDENT_REVIEWER', 'BUDGET_APPROVER'],
            'require_inspection_before_claim_approval' => true,
            'require_recount_before_variance_approval' => true,
        ]);
    }

    private function seedPolicy(string $code, string $owner, string $schema, array $rules, ?string $subjectId = null): void
    {
        $id = (string) Str::uuid();
        PolicyRecord::create([
            'id' => $id,
            'aggregate_id' => $id,
            'chapter_id' => $this->chapterId,
            'policy_code' => $code,
            'policy_version' => 1,
            'rules_json' => $rules,
            'effective_from' => now('UTC')->subDay(),
            'effective_until' => null,
        ]);
        $officer = $owner === 'FINANCE' ? $this->financeId : $this->headId;
        AuditLog::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'user_id' => $officer,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy_record',
            'entity_id' => $id,
            'details' => [
                'version' => 1,
                'value_sha256' => CanonicalJson::sha256($rules),
                'ownership' => $owner === 'FINANCE' ? 'financial' : 'operational',
                'subject_id' => $subjectId,
                'value_schema_reference' => "#/components/schemas/{$schema}",
                'approvals' => [['authority' => $owner, 'user_id' => $officer]],
            ],
        ]);
    }

    private function assertLockedNullConflict(TestResponse $response, string $responseName, string $shape): void
    {
        $response->assertConflict()->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('failed_intent_committed', false)->assertJsonPath('current', null)
            ->assertJsonPath('setup_blockers', []);
        $path = base_path('../contracts/stage4/openapi.yaml');
        if (! is_file($path)) {
            $this->assertNotSame('1', getenv('OPENAPI_REQUIRE_SPEC'), 'Locked Stage 4 OpenAPI file is required.');

            return;
        }

        $components = Yaml::parseFile($path)['components'];
        $schema = $components['schemas'][$shape];
        $this->assertEqualsCanonicalizing($schema['required'], array_keys($response->json()));
        $this->assertEqualsCanonicalizing($schema['properties']['error']['required'], array_keys($response->json('error')));
        $this->assertTrue(Str::isUuid($response->json('request_id')));
        $codes = $components['schemas']['Stage4ConflictCode']['enum'];
        $this->assertContains($response->json('error.code'), $codes);
        if ($responseName !== $shape) {
            $locked = $components['responses'][$responseName];
            $enum = $locked['content']['application/json']['schema']['oneOf'][1]['allOf'][1]['properties']['error']['properties']['code']['enum'];
            $this->assertContains($response->json('error.code'), $enum);
        }
    }

    private function utc(CarbonImmutable $at): string
    {
        return $at->setTimezone('UTC')->format('Y-m-d\TH:i:s.u\Z');
    }
}
