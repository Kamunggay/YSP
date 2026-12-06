<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4A;

use App\Models\ActionReceipt;
use App\Models\AuditLog;
use App\Models\Booth;
use App\Models\BoothCheckout;
use App\Models\BoothHistory;
use App\Models\BoothManualOrBook;
use App\Models\BoothManualOrSlip;
use App\Models\BoothSale;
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
use App\Models\Payment;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Models\VerifiedPaymentReference;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\Feature\Concerns\RunsOverlappingMysqlWorkers;
use Tests\TestCase;

final class Stage4ABoothMysqlConcurrencyTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use DatabaseTruncation;
    use RunsOverlappingMysqlWorkers;

    private string $chapterId;

    private string $eventId;

    private string $unitId;

    private string $variantId;

    private string $stockroomLocationId;

    private string $boothLocationId;

    private string $otherBoothLocationId;

    private string $custodianId;

    private string $cashierId;

    private string $headId;

    private string $financeId;

    private string $inventoryId;

    private string $salesId;

    private string $cashAccountId;

    private string $gcashAccountId;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires independent MySQL InnoDB transactions.');
        }

        Storage::fake('evidence');
        $this->browserOrigin = 'https://stage4a-concurrency.example.invalid';
        config(['app.url' => $this->browserOrigin]);
        app('url')->useOrigin($this->browserOrigin);
        app('url')->forceScheme('https');

        $chapter = Chapter::create([
            'id' => (string) Str::uuid(),
            'code' => 'CEB',
            'name' => 'YSP Cebu',
            'status' => 'active',
        ]);
        $this->chapterId = $chapter->id;

        $this->eventId = (string) Str::uuid();
        DB::table('chapter_events')->insert([
            'id' => $this->eventId,
            'chapter_id' => $this->chapterId,
            'code' => 'EVT-FAIR',
            'name' => 'December service fair',
            'status' => 'active',
            'starts_at' => now('UTC')->subDays(2),
            'ends_at' => now('UTC')->addDays(2),
        ]);

        $this->unitId = CatalogueUnit::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'PCS',
            'name' => 'Pieces',
            'quantity_kind' => 'piece',
            'quantity_scale' => 0,
            'state' => 'active',
        ])->id;

        $item = CatalogueItem::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'SHIRT',
            'name' => 'YSP Shirt',
            'unit_id' => $this->unitId,
            'state' => 'active',
        ]);
        $this->variantId = CatalogueVariant::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'item_id' => $item->id,
            'sku' => 'SHIRT-M',
            'label' => 'Shirt Medium',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
        ])->id;

        $this->stockroomLocationId = CatalogueLocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'STK-MAIN',
            'name' => 'Main Stockroom',
            'kind' => 'stockroom',
            'is_active' => true,
            'state' => 'active',
        ])->id;
        $this->boothLocationId = CatalogueLocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'BTH-LOC-1',
            'name' => 'Fair Booth 1',
            'kind' => 'booth',
            'is_active' => true,
            'state' => 'active',
        ])->id;
        $this->otherBoothLocationId = CatalogueLocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'BTH-LOC-2',
            'name' => 'Fair Booth 2',
            'kind' => 'booth',
            'is_active' => true,
            'state' => 'active',
        ])->id;

        $this->custodianId = $this->seedOfficer($this->chapterId, ['BOOTH_CUSTODIAN'], 'Custodian');
        $this->cashierId = $this->seedOfficer($this->chapterId, ['BOOTH_CASHIER'], 'Cashier');
        $this->headId = $this->seedOfficer($this->chapterId, ['CHAPTER_HEAD'], 'Chapter Head');
        $this->financeId = $this->seedOfficer($this->chapterId, ['FINANCE'], 'Finance Officer');
        $this->inventoryId = $this->seedOfficer($this->chapterId, ['INVENTORY'], 'Inventory Officer');
        $this->salesId = $this->seedOfficer($this->chapterId, ['SALES_OFFICER'], 'Sales Officer');

        $this->cashAccountId = (string) Str::uuid();
        $this->gcashAccountId = (string) Str::uuid();
        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'BoothReferenceSeriesPolicyValue', [
            'document_kind' => 'BOOTH',
            'prefix' => 'CEBBTH',
            'year_basis' => 'Asia/Manila',
            'sequence_width' => 6,
        ]);
        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue', [
            'document_kind' => 'IS_AR',
            'prefix' => 'CEBISAR',
            'year_basis' => 'Asia/Manila',
            'sequence_width' => 6,
        ]);
        $this->seedPolicy('reference_series', 'FINANCE', 'OrReferenceSeriesPolicyValue', [
            'document_kind' => 'OR',
            'prefix' => 'CEBOR',
            'year_basis' => 'Asia/Manila',
            'sequence_width' => 6,
        ]);
        $this->seedPolicy('booth_policy', 'FINANCE', 'BoothPolicyValue', [
            'max_float_php' => '5000.00',
            'default_remittance_window_hours' => 24,
            'allow_event_price_override' => true,
            'require_finance_approval_for_price_override' => true,
            'allow_manual_or_booklets' => true,
            'max_manual_or_booklet_size' => 100,
            'require_independent_closeout_review' => true,
        ]);
        $this->seedPolicy('payment_accounts', 'FINANCE', 'PaymentAccountsPolicyValue', [
            'accounts' => [
                [
                    'payment_account_id' => $this->cashAccountId,
                    'channel' => 'cash',
                    'account_code' => 'CASH',
                    'label' => 'Cash',
                    'treasury_or_account_holder' => 'YSP Cebu',
                    'masked_account_number' => null,
                    'active' => true,
                ],
                [
                    'payment_account_id' => $this->gcashAccountId,
                    'channel' => 'gcash',
                    'account_code' => 'GCASH-MAIN',
                    'label' => 'YSP Cebu GCash',
                    'treasury_or_account_holder' => 'YSP Cebu',
                    'masked_account_number' => '****-0188',
                    'active' => true,
                ],
            ],
        ]);
        $this->seedPolicy('price', 'FINANCE', 'CataloguePricePolicyValue', [
            'currency' => 'PHP',
            'amount' => '50.00',
        ], $this->variantId);
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql' && isset($this->chapterId)) {
            $this->truncateTablesForAllConnections();
        }

        parent::tearDown();
    }

    public function test_booth_custody_depletion_race_commits_single_sale_and_rejects_oversale(): void
    {
        ['booth' => $booth, 'lot' => $lot] = $this->seedCheckedOutBooth($this->boothLocationId, '2', 'CEBBTH-2026-000001');
        $outboxBefore = DomainNotificationOutbox::count();
        $nowIso = $this->utc(CarbonImmutable::now('UTC'));

        $payload = [
            'lines' => [['variant_id' => $this->variantId, 'quantity' => '2']],
            'payment' => [
                'channel' => 'cash',
                'amount_php' => '100.00',
                'payer_name' => 'Booth Buyer',
                'received_at' => $nowIso,
                'payment_account_id' => null,
                'channel_transaction_reference' => null,
            ],
        ];
        $path = "/api/v1/chapters/{$this->chapterId}/booths/{$booth->id}/sales";

        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM booths WHERE id = ? FOR UPDATE',
            [$booth->id],
            [
                $this->job($this->cashierId, $path, $payload),
                $this->job($this->cashierId, $path, $payload),
            ],
        );

        ['winner' => $winner] = $this->assertSingleWinnerAndConflict($results, $waiters, 201, 'insufficient_booth_stock');
        $this->assertTrue($winner['body']['data']['electronic_or_issued'] ?? false);
        $this->assertStringStartsWith('CEBOR-', (string) ($winner['body']['data']['receipt_reference'] ?? ''));

        $this->assertSame('0.000000', $lot->fresh()->quantity_on_hand);
        $this->assertSame(1, BoothSale::where('booth_id', $booth->id)->count());
        $this->assertSame(5, (int) $booth->fresh()->version);
        $this->assertSame('trading', $booth->fresh()->status);
        $this->assertSame(1, ActionReceipt::where('operation', 'recordBoothLiveSale')->count());
        $this->assertSame($outboxBefore + 3, DomainNotificationOutbox::count());
    }

    public function test_manual_or_slip_claim_and_void_races_reject_duplicate_manual_or_reference(): void
    {
        ['booth' => $booth, 'lot' => $lot] = $this->seedCheckedOutBooth($this->boothLocationId, '10', 'CEBBTH-2026-000002');
        $book = BoothManualOrBook::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'booth_id' => $booth->id,
            'series_prefix' => 'MAN',
            'start_number' => 101,
            'end_number' => 110,
            'issued_to_user_id' => $this->cashierId,
            'allocated_by' => $this->financeId,
            'allocated_at' => now('UTC')->subHours(2),
            'status' => 'open',
            'version' => 1,
            'material_version' => 1,
        ]);

        [, , $ev1] = $this->storeReadyPaperEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $book->id, 'Slip 101 A');
        [, , $ev2] = $this->storeReadyPaperEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $book->id, 'Slip 101 B');
        [, , $ev3] = $this->storeReadyPaperEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $book->id, 'Slip 102 Void');
        [, , $ev4] = $this->storeReadyPaperEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $book->id, 'Slip 102 Sale');

        $soldAt = $this->utc(CarbonImmutable::now('UTC')->subHour());
        $manualSalePayload = fn (int $slipNumber, array $evidence): array => [
            'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
            'payment' => [
                'channel' => 'cash',
                'amount_php' => '50.00',
                'payer_name' => 'Manual Buyer',
                'received_at' => $soldAt,
                'payment_account_id' => null,
                'channel_transaction_reference' => null,
            ],
            'manual_or_book_id' => $book->id,
            'manual_or_number' => $slipNumber,
            'original_sold_at' => $soldAt,
            'evidence' => $evidence,
        ];

        $manualSalePath = "/api/v1/chapters/{$this->chapterId}/booths/{$booth->id}/manual-sales";
        $outboxBefore = DomainNotificationOutbox::count();

        // Sub-race A: two overlapping recordBoothManualSale requests claiming slip 101
        [$saleResults, $saleWaiters] = $this->runOverlappingWorkers(
            'SELECT id FROM booths WHERE id = ? FOR UPDATE',
            [$booth->id],
            [
                $this->job($this->cashierId, $manualSalePath, $manualSalePayload(101, $ev1)),
                $this->job($this->cashierId, $manualSalePath, $manualSalePayload(101, $ev2)),
            ],
        );

        $this->assertSingleWinnerAndConflict($saleResults, $saleWaiters, 201, 'duplicate_manual_or_reference');

        $this->assertSame(1, BoothSale::where('booth_id', $booth->id)->where('manual_or_number', 101)->count());
        $this->assertSame('used', BoothManualOrSlip::where('manual_or_book_id', $book->id)->where('manual_or_number', 101)->sole()->slip_status);
        $this->assertSame('9.000000', $lot->fresh()->quantity_on_hand);
        $this->assertSame(2, (int) $book->fresh()->version);
        $this->assertSame(1, ActionReceipt::where('operation', 'recordBoothManualSale')->count());
        $this->assertSame($outboxBefore + 3, DomainNotificationOutbox::count());

        // Sub-race B: voidBoothManualOrReceipt vs recordBoothManualSale competing for slip 102
        $outboxBeforeVoid = DomainNotificationOutbox::count();
        $voidPath = "/api/v1/chapters/{$this->chapterId}/booths/{$booth->id}/manual-or-books/{$book->id}/void-receipt";
        [$voidResults, $voidWaiters] = $this->runOverlappingWorkers(
            'SELECT id FROM booths WHERE id = ? FOR UPDATE',
            [$booth->id],
            [
                $this->job($this->financeId, $voidPath, [
                    'expected_version' => (int) $book->fresh()->version,
                    'manual_or_number' => 102,
                    'reason' => 'Torn manual OR slip',
                    'evidence' => $ev3,
                ]),
                $this->job($this->cashierId, $manualSalePath, $manualSalePayload(102, $ev4)),
            ],
            waitForFirstWorker: true,
        );

        $this->assertSame(2, $voidWaiters, json_encode($voidResults));
        $this->assertSame([200, 409], array_column($voidResults, 'status'), json_encode($voidResults));
        $this->assertConflictEnvelope($voidResults[1]['body'], 'duplicate_manual_or_reference');

        $this->assertSame('voided', BoothManualOrSlip::where('manual_or_book_id', $book->id)->where('manual_or_number', 102)->sole()->slip_status);
        $this->assertSame(0, BoothSale::where('booth_id', $booth->id)->where('manual_or_number', 102)->count());
        $this->assertSame(1, BoothSale::where('booth_id', $booth->id)->count());
        $this->assertSame(3, (int) $book->fresh()->version);
        $this->assertSame('9.000000', $lot->fresh()->quantity_on_hand);
        $this->assertSame(1, ActionReceipt::where('operation', 'voidBoothManualOrReceipt')->count());
        $this->assertSame(1, ActionReceipt::where('operation', 'recordBoothManualSale')->count());
        $this->assertSame($outboxBeforeVoid + 1, DomainNotificationOutbox::count());
    }

    public function test_manual_or_booklet_overlap_race_across_booths_rejects_overlap(): void
    {
        ['booth' => $booth1] = $this->seedCheckedOutBooth($this->boothLocationId, '5', 'CEBBTH-2026-000003');
        ['booth' => $booth2] = $this->seedCheckedOutBooth($this->otherBoothLocationId, '5', 'CEBBTH-2026-000004');

        DB::table('booth_manual_or_series')->insert([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'series_prefix' => 'RACE-MAN',
        ]);
        $outboxBefore = DomainNotificationOutbox::count();

        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM booth_manual_or_series WHERE chapter_id = ? AND series_prefix = ? FOR UPDATE',
            [$this->chapterId, 'RACE-MAN'],
            [
                $this->job($this->financeId, "/api/v1/chapters/{$this->chapterId}/booths/{$booth1->id}/manual-or-books", [
                    'series_prefix' => 'RACE-MAN',
                    'start_number' => 101,
                    'end_number' => 150,
                    'issued_to_user_id' => $this->cashierId,
                ]),
                $this->job($this->financeId, "/api/v1/chapters/{$this->chapterId}/booths/{$booth2->id}/manual-or-books", [
                    'series_prefix' => 'RACE-MAN',
                    'start_number' => 140,
                    'end_number' => 180,
                    'issued_to_user_id' => $this->custodianId,
                ]),
            ],
        );

        $this->assertSingleWinnerAndConflict($results, $waiters, 201, 'manual_or_range_overlap');

        $this->assertSame(1, BoothManualOrBook::where('chapter_id', $this->chapterId)->where('series_prefix', 'RACE-MAN')->count());
        $this->assertSame(1, ActionReceipt::where('operation', 'allocateBoothManualOrBook')->count());
        $this->assertSame($outboxBefore + 1, DomainNotificationOutbox::count());
    }

    public function test_payment_reference_uniqueness_race_across_booth_sales_and_stage3_payment_verify(): void
    {
        ['booth' => $booth1, 'lot' => $lot1] = $this->seedCheckedOutBooth($this->boothLocationId, '5', 'CEBBTH-2026-000005');
        ['booth' => $booth2, 'lot' => $lot2] = $this->seedCheckedOutBooth($this->otherBoothLocationId, '5', 'CEBBTH-2026-000006');
        $nowIso = $this->utc(CarbonImmutable::now('UTC'));

        $gcashSale = fn (string $ref): array => [
            'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
            'payment' => [
                'channel' => 'gcash',
                'amount_php' => '50.00',
                'payer_name' => 'GCash Buyer',
                'received_at' => $nowIso,
                'payment_account_id' => $this->gcashAccountId,
                'channel_transaction_reference' => $ref,
            ],
        ];

        // Sub-race A: two overlapping GCash booth sales with differently cased/padded reference
        $outboxBeforeA = DomainNotificationOutbox::count();
        [$resultsA, $waitersA] = $this->runOverlappingWorkers(
            'SELECT id FROM policy_records WHERE chapter_id = ? FOR UPDATE',
            [$this->chapterId],
            [
                $this->job($this->cashierId, "/api/v1/chapters/{$this->chapterId}/booths/{$booth1->id}/sales", $gcashSale('gcash-booth-001')),
                $this->job($this->cashierId, "/api/v1/chapters/{$this->chapterId}/booths/{$booth2->id}/sales", $gcashSale('  GCASH-BOOTH-001  ')),
            ],
        );

        ['winner' => $winnerA] = $this->assertSingleWinnerAndConflict($resultsA, $waitersA, 201, 'duplicate_payment_reference');
        $this->assertStringStartsWith('CEBOR-', (string) ($winnerA['body']['data']['receipt_reference'] ?? ''));

        $this->assertSame(1, VerifiedPaymentReference::where('payment_account_id', $this->gcashAccountId)->where('channel_transaction_reference', 'GCASH-BOOTH-001')->count());
        $this->assertSame(1, BoothSale::count());
        $this->assertSame(1, ActionReceipt::where('operation', 'recordBoothLiveSale')->count());
        $remaining = BcMath::add($lot1->fresh()->quantity_on_hand, $lot2->fresh()->quantity_on_hand, 6);
        $this->assertSame('9.000000', $remaining);
        $this->assertSame($outboxBeforeA + 3, DomainNotificationOutbox::count());

        // Sub-race B: cross-workflow race between GCash booth sale and Stage 3 verifyPaymentAndIssueOr
        $buyer = Buyer::create([
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'status' => 'active',
            'display_name' => 'Cross Workflow Buyer',
            'name' => 'Cross Workflow Buyer',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->salesId,
            'updated_by' => $this->salesId,
        ]);
        $so = SalesOrder::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'buyer_id' => $buyer->id,
            'so_number' => 'CEBSO-2026-000001',
            'so_reference' => 'CEBSO-2026-000001',
            'buyer_snapshot' => [
                'buyer_id' => $buyer->id,
                'buyer_material_version' => 1,
                'buyer_type' => 'external',
                'display_name' => $buyer->display_name,
                'organization_name' => null,
                'contact_person' => null,
                'phone' => null,
                'email' => null,
                'address' => null,
                'member_reference' => null,
                'login_account_supported' => false,
            ],
            'order_kind' => 'normal',
            'status' => 'approved',
            'version' => 1,
            'material_version' => 1,
            'currency' => 'PHP',
            'gross_total_php' => '500.00',
            'discount_total_php' => '0.00',
            'net_total_php' => '500.00',
            'price_policy_status' => 'approved',
            'prepared_by' => $this->salesId,
        ]);
        SalesOrderLine::create([
            'id' => (string) Str::uuid(),
            'so_id' => $so->id,
            'line_number' => 1,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'ordered_quantity' => '10',
            'reserved_quantity' => '0',
            'shortage_quantity' => '10',
            'accepted_backorder_quantity' => '0',
            'fulfilled_quantity' => '0',
            'canceled_quantity' => '0',
            'demand_state' => 'backorder_awaiting_deposit',
            'approved_unit_price_php' => '50.00',
            'discount_percent' => '0.00',
            'effective_unit_price_php' => '50.00',
            'line_net_php' => '500.00',
        ]);
        $payment = Payment::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_reference' => $so->so_reference,
            'buyer_snapshot' => $so->buyer_snapshot,
            'status' => 'pending_verification',
            'version' => 1,
            'material_version' => 1,
            'currency' => 'PHP',
            'channel' => 'gcash',
            'payment_account_id' => $this->gcashAccountId,
            'payment_account_snapshot' => ['account_code' => 'GCASH-MAIN'],
            'amount_php' => '500.00',
            'channel_transaction_reference' => 'GCASH-XFLOW-001',
            'buyer_paid_at' => now('UTC'),
            'submitted_by' => $this->salesId,
            'submitted_by_json' => ['user_id' => $this->salesId, 'display_name' => 'Sales Officer'],
            'submitted_at' => now('UTC'),
        ]);

        $salesBeforeB = BoothSale::count();
        $receiptsBeforeB = ActionReceipt::where('operation', 'recordBoothLiveSale')->count();
        $qtyBeforeB = $lot1->fresh()->quantity_on_hand;
        $outboxBeforeB = DomainNotificationOutbox::count();

        [$resultsB, $waitersB] = $this->runOverlappingWorkers(
            'SELECT id FROM policy_records WHERE chapter_id = ? FOR UPDATE',
            [$this->chapterId],
            [
                $this->job($this->cashierId, "/api/v1/chapters/{$this->chapterId}/booths/{$booth1->id}/sales", $gcashSale('  gcash-xflow-001  ')),
                $this->job($this->financeId, "/api/v1/chapters/{$this->chapterId}/payments/{$payment->id}/verify", [
                    'expected_version' => 1,
                    'expected_material_version' => 1,
                    'payment_account_id' => $this->gcashAccountId,
                    'channel' => 'gcash',
                    'verified_amount_php' => '500.00',
                    'channel_transaction_reference' => 'GCASH-XFLOW-001',
                    'actual_received_at' => $nowIso,
                    'direct_finance_cash_self_verification' => false,
                    'evidence_id' => null,
                    'evidence_version_id' => null,
                    'evidence_sha256' => null,
                    'verification_notes' => 'Cross-workflow GCash race',
                ]),
            ],
        );

        $this->assertSame(2, $waitersB, json_encode($resultsB));
        $statusesB = [$resultsB[0]['status'], $resultsB[1]['status']];
        $boothWon = $statusesB === [201, 409];
        $paymentWon = $statusesB === [409, 200];
        $this->assertTrue($boothWon || $paymentWon, json_encode($resultsB));

        $loserB = $boothWon ? $resultsB[1] : $resultsB[0];
        $this->assertConflictEnvelope($loserB['body'], 'duplicate_payment_reference');
        $this->assertSame(1, VerifiedPaymentReference::where('payment_account_id', $this->gcashAccountId)->where('channel_transaction_reference', 'GCASH-XFLOW-001')->count());

        if ($boothWon) {
            $this->assertSame($salesBeforeB + 1, BoothSale::count());
            $this->assertSame(BcMath::sub($qtyBeforeB, '1', 6), $lot1->fresh()->quantity_on_hand);
            $this->assertStringStartsWith('CEBOR-', (string) ($resultsB[0]['body']['data']['receipt_reference'] ?? ''));
            $this->assertSame($receiptsBeforeB + 1, ActionReceipt::where('operation', 'recordBoothLiveSale')->count());
            $this->assertSame(0, ActionReceipt::where('operation', 'verifyPaymentAndIssueOr')->count());
            $this->assertSame('pending_verification', $payment->fresh()->status);
            $this->assertNull($payment->fresh()->or_reference);
            $this->assertSame(1, (int) $payment->fresh()->version);
            $this->assertSame($outboxBeforeB + 3, DomainNotificationOutbox::count());
        } else {
            $this->assertSame($salesBeforeB, BoothSale::count());
            $this->assertSame($qtyBeforeB, $lot1->fresh()->quantity_on_hand);
            $this->assertSame($receiptsBeforeB, ActionReceipt::where('operation', 'recordBoothLiveSale')->count());
            $this->assertSame(1, ActionReceipt::where('operation', 'verifyPaymentAndIssueOr')->count());
            $this->assertSame('verified', $payment->fresh()->status);
            $this->assertStringStartsWith('CEBOR-', (string) $payment->fresh()->or_reference);
            $this->assertSame(2, (int) $payment->fresh()->version);
            $this->assertSame($outboxBeforeB + 1, DomainNotificationOutbox::count());
        }
    }

    public function test_concurrent_same_action_key_retry_replays_cleanly_without_version_conflict(): void
    {
        $opensAt = CarbonImmutable::now('UTC')->subHours(8);
        $closesAt = CarbonImmutable::now('UTC')->addHours(4);
        $booth = Booth::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'event_id' => $this->eventId,
            'reference' => null,
            'name' => 'Retry Race Booth',
            'location_id' => $this->boothLocationId,
            'status' => 'draft',
            'version' => 1,
            'material_version' => 1,
            'prepared_by' => $this->custodianId,
            'custodian_id' => $this->custodianId,
            'cashier_id' => $this->cashierId,
            'opens_at' => $opensAt,
            'closes_at' => $closesAt,
            'authorized_float_php' => '2000.00',
            'remittance_due_at' => $closesAt->addHours(3),
            'prices_json' => [[
                'variant_id' => $this->variantId,
                'price_php' => '50.00',
                'source' => 'catalogue_price',
                'approval_reference' => 'PRICE-001',
            ]],
        ]);

        $outboxBefore = DomainNotificationOutbox::count();
        $historyBefore = BoothHistory::count();
        $sharedKey = (string) Str::uuid();
        $path = "/api/v1/chapters/{$this->chapterId}/booths/{$booth->id}/submit";

        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM booths WHERE id = ? FOR UPDATE',
            [$booth->id],
            [
                $this->job($this->custodianId, $path, ['expected_version' => 1], $sharedKey),
                $this->job($this->custodianId, $path, ['expected_version' => 1], $sharedKey),
            ],
        );

        $this->assertSame(2, $waiters, json_encode($results));
        $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
        $this->assertSame(['false', 'true'], collect($results)->pluck('replayed')->sort()->values()->all());
        $this->assertSame(CanonicalJson::encode($results[0]['body']), CanonicalJson::encode($results[1]['body']));

        $freshBooth = $booth->fresh();
        $this->assertSame('pending_approval', $freshBooth->status);
        $this->assertSame(2, (int) $freshBooth->version);
        $this->assertNotNull($freshBooth->reference);
        $this->assertSame(1, ActionReceipt::where('operation', 'submitBooth')->count());
        $this->assertSame($historyBefore + 1, BoothHistory::count());
        $this->assertSame($outboxBefore + 1, DomainNotificationOutbox::count());
    }

    /** @return array{booth: Booth, lot: InventoryLot} */
    private function seedCheckedOutBooth(string $locationId, string $qty, string $reference): array
    {
        $opensAt = CarbonImmutable::now('UTC')->subHours(8);
        $closesAt = CarbonImmutable::now('UTC')->addHours(4);
        $approvedAt = $this->utc(CarbonImmutable::now('UTC')->subDay());

        $booth = Booth::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'event_id' => $this->eventId,
            'reference' => $reference,
            'name' => 'Concurrency Fair Booth',
            'location_id' => $locationId,
            'status' => 'checked_out',
            'version' => 4,
            'material_version' => 1,
            'prepared_by' => $this->custodianId,
            'custodian_id' => $this->custodianId,
            'cashier_id' => $this->cashierId,
            'opens_at' => $opensAt,
            'closes_at' => $closesAt,
            'authorized_float_php' => '2000.00',
            'remittance_due_at' => $closesAt->addHours(3),
            'prices_json' => [[
                'variant_id' => $this->variantId,
                'price_php' => '50.00',
                'source' => 'catalogue_price',
                'approval_reference' => 'PRICE-001',
            ]],
            'operational_approval_json' => [
                'actor_id' => $this->headId,
                'approved_at' => $approvedAt,
                'material_version' => 1,
            ],
            'financial_approval_json' => [
                'actor_id' => $this->financeId,
                'approved_at' => $approvedAt,
                'material_version' => 1,
            ],
        ]);

        BoothCheckout::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'booth_id' => $booth->id,
            'rf_id' => (string) Str::uuid(),
            'reference' => 'CEBISAR-'.Str::random(6),
            'status' => 'posted',
            'version' => 3,
            'material_version' => 1,
            'prepared_by' => $this->inventoryId,
            'custodian_id' => $this->custodianId,
            'material_json' => ['lines' => []],
            'snapshot_json' => ['booth_id' => $booth->id],
            'snapshot_sha256' => hash('sha256', $booth->id),
            'posted_at' => now('UTC')->subHours(2),
            'posted_by' => $this->inventoryId,
        ]);

        $lot = InventoryLot::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'location_id' => $locationId,
            'lot_code' => 'BTH-LOT-'.Str::random(6),
            'condition' => 'USABLE',
            'custody' => 'BOOTH',
            'quantity_on_hand' => $qty,
            'original_quantity' => $qty,
            'quantity_scale' => 0,
            'stock_version' => 1,
            'material_version' => 1,
            'immediately_allocatable' => true,
            'restriction_state' => 'unrestricted',
        ]);
        $lot->update([
            'basis_segment_id' => $lot->id,
            'segments' => [['basis_segment_id' => $lot->id, 'offset_quantity' => '0', 'quantity' => $qty]],
        ]);

        return ['booth' => $booth, 'lot' => $lot];
    }

    /** @return array{winner: array<string, mixed>, loser: array<string, mixed>} */
    private function assertSingleWinnerAndConflict(array $results, int $waiters, int $winnerStatus, string $expectedConflictCode): array
    {
        $this->assertSame(2, $waiters, json_encode($results));
        $statuses = array_column($results, 'status');
        sort($statuses);
        $expected = [$winnerStatus, 409];
        sort($expected);
        $this->assertSame($expected, $statuses, json_encode($results));

        $winner = collect($results)->firstWhere('status', $winnerStatus);
        $loser = collect($results)->firstWhere('status', 409);
        $this->assertIsArray($winner);
        $this->assertIsArray($loser);
        $this->assertConflictEnvelope($loser['body'], $expectedConflictCode);

        return ['winner' => $winner, 'loser' => $loser];
    }

    private function assertConflictEnvelope(array $body, string $expectedCode): void
    {
        $encoded = json_encode($body);
        $keys = array_keys($body);
        sort($keys);
        $this->assertSame(['current', 'error', 'failed_intent_committed', 'request_id', 'setup_blockers'], $keys, $encoded);
        $this->assertTrue(Str::isUuid((string) ($body['request_id'] ?? '')), $encoded);
        $this->assertIsArray($body['error'] ?? null, $encoded);
        $errorKeys = array_keys($body['error']);
        sort($errorKeys);
        $this->assertSame(['code', 'message'], $errorKeys, $encoded);
        $this->assertSame($expectedCode, $body['error']['code'] ?? null, $encoded);
        $this->assertNotSame('', trim((string) ($body['error']['message'] ?? '')), $encoded);
        $this->assertFalse($body['failed_intent_committed'] ?? true, $encoded);
        $this->assertNull($body['current'], $encoded);
        $this->assertSame([], $body['setup_blockers'], $encoded);
    }

    /** @return array<string, mixed> */
    private function job(string $actorId, string $path, array $body, ?string $actionKey = null): array
    {
        return $this->browserSessionFor($actorId) + [
            'origin' => $this->browserOrigin,
            'path' => $path,
            'body' => $body,
            'action_key' => $actionKey ?? (string) Str::uuid(),
            'evidence_root' => Storage::disk('evidence')->path(''),
        ];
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
                'valid_from' => now('UTC')->subDays(2),
                'valid_until' => null,
            ]);
        }

        return $user->id;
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
            'entity_type' => 'policy',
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

    private function utc(CarbonImmutable $instant): string
    {
        return $instant->setTimezone('UTC')->format('Y-m-d\TH:i:s.u\Z');
    }
}
