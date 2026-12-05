<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4;

use App\Models\Booth;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\FinancialResolutionObligation;
use App\Models\InternalRf;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\InventoryPosting;
use App\Models\OpeningCount;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Inventory\AdjAndFinanceHistoryReadService;
use App\Services\Inventory\BoothCustodyQueryService;
use App\Services\Receiving\ControlReport;
use App\Services\Sales\BoothReconciliationReadService;
use App\Services\Sales\FinanceReportService;
use App\Services\Shared\CanonicalJson;
use App\Services\Stage4\BoothReconciliationDataSourceInterface;
use App\Services\Stage4\Stage4HistoryDataSourceInterface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage4ASharedReadProjectionsTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $eventId;

    private string $stockroomLocId;

    private string $boothLocId;

    private string $unitId;

    private string $variantId;

    private string $custodianId;

    private string $cashierId;

    private string $financeId;

    private string $headId;

    private string $reviewerId;

    private string $requesterId;

    private Booth $booth;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chapterId = (string) Str::uuid();
        $this->eventId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-4A-RPT', 'name' => 'Cebu Chapter Reports', 'status' => 'live', 'version' => 1]);

        $this->stockroomLocId = CatalogueLocation::create(['chapter_id' => $this->chapterId, 'code' => 'STK-RPT', 'name' => 'Stockroom', 'kind' => 'stockroom'])->id;
        $this->boothLocId = CatalogueLocation::create(['chapter_id' => $this->chapterId, 'code' => 'BTH-RPT', 'name' => 'Booth', 'kind' => 'booth'])->id;
        $this->unitId = CatalogueUnit::create(['chapter_id' => $this->chapterId, 'code' => 'KIT', 'name' => 'Kit', 'quantity_kind' => 'kit', 'quantity_scale' => 0])->id;
        $item = CatalogueItem::create(['chapter_id' => $this->chapterId, 'code' => 'KIT', 'name' => 'Event Kit', 'unit_id' => $this->unitId]);
        $this->variantId = CatalogueVariant::create([
            'chapter_id' => $this->chapterId, 'item_id' => $item->id, 'unit_id' => $this->unitId,
            'code' => 'KIT-01', 'sku' => 'KIT-01', 'label' => 'Event Kit', 'name' => 'Event Kit', 'quantity_scale' => 0,
        ])->id;

        $this->custodianId = $this->seedUser('custodian@ysp.invalid', ['BOOTH_CUSTODIAN', 'INVENTORY']);
        $this->cashierId = $this->seedUser('cashier@ysp.invalid', ['BOOTH_CASHIER']);
        $this->financeId = $this->seedUser('finance@ysp.invalid', ['FINANCE']);
        $this->headId = $this->seedUser('head@ysp.invalid', ['CHAPTER_HEAD']);
        $this->reviewerId = $this->seedUser('reviewer@ysp.invalid', ['INDEPENDENT_REVIEWER']);
        $this->requesterId = $this->seedUser('requester@ysp.invalid', ['COMMITTEE_REQUESTER']);

        $this->booth = Booth::create([
            'chapter_id' => $this->chapterId,
            'event_id' => $this->eventId,
            'reference' => 'CEB-BOOTH-2026-000010',
            'name' => 'Close-Out Booth',
            'location_id' => $this->boothLocId,
            'status' => 'closing_in_progress',
            'version' => 14,
            'material_version' => 1,
            'prepared_by' => $this->custodianId,
            'custodian_id' => $this->custodianId,
            'cashier_id' => $this->cashierId,
            'opens_at' => '2026-12-05T01:00:00.000000Z',
            'closes_at' => '2026-12-05T09:00:00.000000Z',
            'authorized_float_php' => '2000.00',
            'remittance_due_at' => '2026-12-05T12:00:00.000000Z',
            'prices_json' => [['variant_id' => $this->variantId, 'price_php' => '150.00', 'source' => 'catalogue_price', 'approval_reference' => 'PRICE-1']],
            'operational_approval_json' => ['actor_id' => $this->headId, 'approved_at' => '2026-12-05T00:00:00.000000Z', 'material_version' => 1],
            'financial_approval_json' => ['actor_id' => $this->financeId, 'approved_at' => '2026-12-05T00:00:00.000000Z', 'material_version' => 1],
        ]);
    }

    public function test_closeout_reconciliation_ac06_ac18_and_add_ac10_preserve_distinct_balances_and_blockers(): void
    {
        // AC-06 custody: stockroom gets signed return of 60, while 5 damaged + 5 unexplained stay in booth custody
        $stockLot = InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId,
            'location_id' => $this->stockroomLocId, 'lot_code' => 'STK-RET-60',
            'condition' => 'USABLE', 'custody' => 'STOCKROOM', 'quantity_on_hand' => '460', 'original_quantity' => '500',
        ]);
        InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId,
            'location_id' => $this->boothLocId, 'lot_code' => 'BTH-DMG-5',
            'condition' => 'DAMAGED', 'custody' => 'BOOTH', 'quantity_on_hand' => '5', 'original_quantity' => '5',
        ]);
        $retPosting = InventoryPosting::create([
            'chapter_id' => $this->chapterId, 'posting_reference' => 'ISAR-AC06-RET',
            'source_type' => 'BOOTH_RETURN', 'source_id' => $this->booth->id, 'actor_id' => $this->custodianId,
        ]);
        InventoryMovement::create([
            'posting_id' => $retPosting->id, 'chapter_id' => $this->chapterId, 'variant_id' => $this->variantId,
            'unit_id' => $this->unitId, 'location_id' => $this->stockroomLocId, 'condition' => 'USABLE',
            'quantity' => '60', 'balance_after' => '460',
        ]);

        // Pre-checkout stockroom remains distinct from booth custody even while damage & cash discrepancies block closure
        $bookId = (string) Str::uuid();
        $damageAdjId = (string) Str::uuid();
        $varianceAdjId = (string) Str::uuid();
        $accountId = (string) Str::uuid();

        $fakeSource = new class($this->booth, $this->variantId, $this->cashierId, $this->financeId, $this->reviewerId, $bookId, $damageAdjId, $varianceAdjId, $accountId) implements BoothReconciliationDataSourceInterface
        {
            public function __construct(
                private Booth $booth,
                private string $variantId,
                private string $cashierId,
                private string $financeId,
                private string $reviewerId,
                private string $bookId,
                private string $damageAdjId,
                private string $varianceAdjId,
                private string $accountId,
            ) {}

            public function booths(string $chapterId, ?string $boothId = null, ?string $eventId = null, bool $lock = false): array
            {
                return [$this->booth];
            }

            public function checkouts(string $chapterId, string $boothId, bool $lock = false): array
            {
                return [[
                    'id' => (string) Str::uuid(),
                    'status' => 'posted',
                    'posted_at' => '2026-12-05T01:30:00.000000Z',
                    'lines' => [['variant_id' => $this->variantId, 'quantity' => '100']],
                ]];
            }

            public function sales(string $chapterId, string $boothId, bool $lock = false): array
            {
                // ADD-AC-10 + AC-18: PHP 4500 cash (3000 live + 1500 manual outage with separate original_sold_at vs entered_at) + PHP 3000 GCash
                return [
                    [
                        'id' => (string) Str::uuid(),
                        'entry_mode' => 'live',
                        'receipt_reference' => 'OR-2026-000001',
                        'electronic_or_issued' => true,
                        'original_sold_at' => '2026-12-05T03:00:00.000000Z',
                        'entered_at' => '2026-12-05T03:00:00.000000Z',
                        'recorded_by' => $this->cashierId,
                        'total_php' => '3000.00',
                        'payment' => [
                            'channel' => 'cash',
                            'amount_php' => '3000.00',
                            'payment_account_id' => null,
                            'channel_transaction_reference' => null,
                            'payer_name' => 'Walk-in Buyer A',
                            'received_at' => '2026-12-05T03:00:00.000000Z',
                            'verified_by' => $this->cashierId,
                            'verified_at' => '2026-12-05T03:00:00.000000Z',
                        ],
                        'lines' => [['variant_id' => $this->variantId, 'quantity' => '20', 'quantity_scale' => 0, 'unit_price_php' => '150.00', 'line_total_php' => '3000.00']],
                    ],
                    [
                        'id' => (string) Str::uuid(),
                        'entry_mode' => 'manual_outage',
                        'receipt_reference' => 'MAN-101',
                        'electronic_or_issued' => false,
                        'manual_or_book_id' => $this->bookId,
                        'manual_or_number' => 101,
                        'original_sold_at' => '2026-12-05T04:15:00.000000Z',
                        'entered_at' => '2026-12-05T06:45:00.000000Z',
                        'recorded_by' => $this->cashierId,
                        'total_php' => '1500.00',
                        'payment' => [
                            'channel' => 'cash',
                            'amount_php' => '1500.00',
                            'payment_account_id' => null,
                            'channel_transaction_reference' => null,
                            'payer_name' => 'Outage Buyer B',
                            'received_at' => '2026-12-05T04:15:00.000000Z',
                            'verified_by' => $this->cashierId,
                            'verified_at' => '2026-12-05T06:45:00.000000Z',
                        ],
                        'lines' => [['variant_id' => $this->variantId, 'quantity' => '10', 'quantity_scale' => 0, 'unit_price_php' => '150.00', 'line_total_php' => '1500.00']],
                    ],
                    [
                        'id' => (string) Str::uuid(),
                        'entry_mode' => 'live',
                        'receipt_reference' => 'OR-2026-000002',
                        'electronic_or_issued' => true,
                        'original_sold_at' => '2026-12-05T05:00:00.000000Z',
                        'entered_at' => '2026-12-05T05:00:00.000000Z',
                        'recorded_by' => $this->cashierId,
                        'total_php' => '3000.00',
                        'payment' => [
                            'channel' => 'gcash',
                            'amount_php' => '3000.00',
                            'payment_account_id' => $this->accountId,
                            'channel_transaction_reference' => 'GCASH-BOOTH-001',
                            'payer_name' => 'GCash Buyer C',
                            'received_at' => '2026-12-05T05:00:00.000000Z',
                            'verified_by' => $this->cashierId,
                            'verified_at' => '2026-12-05T05:00:00.000000Z',
                        ],
                        'lines' => [['variant_id' => $this->variantId, 'quantity' => '20', 'quantity_scale' => 0, 'unit_price_php' => '150.00', 'line_total_php' => '3000.00']],
                    ],
                ];
            }

            public function manualOrBooks(string $chapterId, string $boothId, bool $lock = false): array
            {
                // AC-18: 101 used, 102 voided, 103 missing, 104-105 returned unused
                return [[
                    'id' => $this->bookId,
                    'series_prefix' => 'MAN',
                    'start_number' => 101,
                    'end_number' => 105,
                    'voided_receipts' => [['manual_or_number' => 102, 'reason' => 'Spoiled carbon']],
                    'resolved_exceptions' => [],
                    'reconciliation' => [
                        'tail' => ['all_used' => false, 'first_unused_number' => 104],
                        'reconciled_by' => $this->reviewerId,
                        'reconciled_at' => '2026-12-05T08:00:00.000000Z',
                    ],
                ]];
            }

            public function counts(string $chapterId, string $boothId, bool $lock = false): array
            {
                return [[
                    'id' => (string) Str::uuid(),
                    'booth_id' => $boothId,
                    'counted_at' => '2026-12-05T07:30:00.000000Z',
                    'recorded_by' => $this->reviewerId,
                    'lines' => [['variant_id' => $this->variantId, 'usable_quantity' => '60', 'damaged_quantity' => '5', 'unexplained_quantity' => '5', 'expected_quantity' => '70']],
                ]];
            }

            public function returns(string $chapterId, string $boothId, bool $lock = false): array
            {
                return [[
                    'id' => (string) Str::uuid(),
                    'status' => 'posted',
                    'posted_at' => '2026-12-05T08:00:00.000000Z',
                    'lines' => [['variant_id' => $this->variantId, 'quantity' => '60']],
                ]];
            }

            public function floatMovements(string $chapterId, string $boothId, bool $lock = false): array
            {
                return [
                    ['id' => (string) Str::uuid(), 'direction' => 'issue', 'amount_php' => '2000.00', 'transferred_at' => '2026-12-05T01:00:00.000000Z'],
                    ['id' => (string) Str::uuid(), 'direction' => 'return', 'amount_php' => '2000.00', 'transferred_at' => '2026-12-05T08:10:00.000000Z'],
                ];
            }

            public function remittances(string $chapterId, string $boothId, bool $lock = false): array
            {
                return [
                    ['id' => (string) Str::uuid(), 'status' => 'verified', 'channel' => 'cash', 'amount_php' => '1000.00', 'verified_at' => '2026-12-05T08:15:00.000000Z', 'verified_by' => $this->financeId],
                    ['id' => (string) Str::uuid(), 'status' => 'pending_verification', 'channel' => 'cash', 'amount_php' => '999.00', 'verified_at' => '2026-12-05T08:16:00.000000Z', 'verified_by' => $this->financeId],
                    ['id' => (string) Str::uuid(), 'status' => 'verified', 'channel' => 'gcash', 'amount_php' => '3000.00', 'verified_at' => '2026-12-05T08:20:00.000000Z', 'verified_by' => $this->financeId],
                ];
            }

            public function latestCloseoutReview(string $chapterId, string $boothId, bool $lock = false): ?array
            {
                return [
                    'id' => (string) Str::uuid(),
                    'reviewed_by' => $this->reviewerId,
                    'reviewed_at' => '2026-12-05T08:30:00.000000Z',
                    'reviewed_booth_version' => 14,
                    'actual_counted_cash_php' => '3000.00',
                ];
            }

            public function openBoothAdjs(string $chapterId, string $boothId, bool $lock = false): array
            {
                return [
                    ['id' => $this->damageAdjId, 'adj_kind' => 'booth_damage', 'status' => 'pending_approval'],
                    ['id' => $this->varianceAdjId, 'adj_kind' => 'booth_count_variance', 'status' => 'pending_approval'],
                ];
            }

            public function boothFinancialResolutions(string $chapterId, string $boothId, bool $lock = false): array
            {
                // ADD-AC-10: Executed PHP 500 booth_cash refund reduces due cash; approved_pending_execution PHP 200 does NOT!
                return [
                    [
                        'id' => (string) Str::uuid(),
                        'status' => 'executed',
                        'resolution_mode' => 'refund_disbursement',
                        'disbursement_source' => 'booth_cash',
                        'amount_php' => '500.00',
                        'executed_at' => '2026-12-05T08:05:00.000000Z',
                    ],
                    [
                        'id' => (string) Str::uuid(),
                        'status' => 'approved_pending_execution',
                        'resolution_mode' => 'refund_disbursement',
                        'disbursement_source' => 'booth_cash',
                        'amount_php' => '200.00',
                        'executed_at' => null,
                    ],
                ];
            }
        };

        /** @var BoothReconciliationReadService $reconcile */
        $reconcile = app(BoothReconciliationReadService::class);
        $projected = $reconcile->projectBooth(
            $this->booth,
            CarbonImmutable::parse('2026-12-05', 'Asia/Manila')->startOfDay()->utc(),
            CarbonImmutable::parse('2026-12-05', 'Asia/Manila')->addDay()->startOfDay()->utc(),
            source: $fakeSource,
        );

        // Live + Manual sales remain separated with original vs entered time & electronic OR flag
        $this->assertSame('6000.00', $projected['sales_totals']['live_sales_php']);
        $this->assertSame('1500.00', $projected['sales_totals']['manual_sales_php']);
        $this->assertSame('7500.00', $projected['sales_totals']['gross_sales_php']);
        $manualSale = collect($projected['sales'])->firstWhere('entry_mode', 'manual_outage');
        $this->assertFalse($manualSale['electronic_or_issued']);
        $this->assertSame('2026-12-05T04:15:00.000000Z', $manualSale['original_sold_at']);
        $this->assertSame('2026-12-05T06:45:00.000000Z', $manualSale['entered_at']);

        // Missing manual OR 103 caught below tail 104
        $this->assertSame([103], $projected['manual_or_books'][0]['missing_numbers']);

        // Float movements recognize zero sales revenue
        foreach ($projected['float_movements'] as $fl) {
            $this->assertSame('0.00', $fl['revenue_recognized_php']);
        }

        // ADD-AC-10 exact cash & GCash reconciliation
        $cash = $projected['cash_reconciliation'];
        $this->assertSame('2000.00', $cash['float_issued_php']);
        $this->assertSame('2000.00', $cash['prior_verified_float_returns_php']);
        $this->assertSame('0.00', $cash['float_still_due_php']);
        $this->assertSame('4500.00', $cash['verified_cash_sales_php']);
        $this->assertSame('500.00', $cash['executed_booth_cash_refunds_php']);
        $this->assertSame('1000.00', $cash['prior_verified_sales_remittances_php']);
        $this->assertSame('3000.00', $cash['sales_cash_still_due_php']);
        $this->assertSame('3000.00', $cash['gcash_expected_total_php']);
        $this->assertSame('3000.00', $cash['gcash_verified_total_php']);
        $this->assertSame('0.00', $cash['gcash_difference_php']);

        // Verified return of 60 appears alongside remaining custody / ADJ / missing-OR / cash blockers
        $this->assertCount(1, $projected['verified_returns']);
        $this->assertSame('60', $projected['verified_returns'][0]['lines'][0]['quantity']);
        $this->assertFalse($projected['closure_ready']);
        $blockerCodes = array_column($projected['closure_blockers'], 'code');
        $this->assertContains('remaining_custody', $blockerCodes);
        $this->assertContains('manual_or_missing_numbers', $blockerCodes);
        $this->assertContains('unresolved_damage_adj', $blockerCodes);
        $this->assertContains('unresolved_count_variance_adj', $blockerCodes);
        $this->assertContains('cash_unreconciled', $blockerCodes);

        // FinanceReportService::buildStage4Report consumes exact same booth totals & executed refunds
        $req = Request::create(
            "/api/v1/chapters/{$this->chapterId}/reports/finance?date_from=2026-12-05&date_to=2026-12-05",
            'GET',
        );
        $chapter = Chapter::findOrFail($this->chapterId);
        $membership = ChapterMembership::where('chapter_id', $this->chapterId)->where('user_id', $this->financeId)->firstOrFail();
        $req->setUserResolver(fn () => User::findOrFail($this->financeId));
        $req->attributes->set(ChapterAuthority::class, ChapterAuthority::fromMembership($membership, $chapter));

        $finStage4 = app(FinanceReportService::class)->buildStage4Report($req, $fakeSource);
        $this->assertFalse($finStage4['booth_reconciliation_deferred_to_stage4']);
        $this->assertSame('Asia/Manila', $finStage4['business_timezone']);
        $this->assertSame('7500.00', $finStage4['booth_sales_totals']['gross_sales_php']);
        $this->assertSame('500.00', $finStage4['booth_executed_refunds_php']);
        $this->assertSame('1000.00', $finStage4['booth_verified_cash_remittances_php']);
        $this->assertSame('3000.00', $finStage4['booth_verified_gcash_remittances_php']);
    }

    public function test_adj_track1_vs_track2_gov06_slots_obligations_and_related_record_visibility(): void
    {
        // Real Stage 3 SO + Obligation (AC-20) and locked Stage 1 IPC
        $buyer = Buyer::create([
            'chapter_id' => $this->chapterId, 'buyer_type' => 'member', 'name' => 'Buyer AC20',
            'display_name' => 'Buyer AC20', 'status' => 'active', 'version' => 1, 'material_version' => 1,
        ]);
        $so = SalesOrder::create([
            'chapter_id' => $this->chapterId, 'so_reference' => 'CEB-SO-2026-0001',
            'buyer_id' => $buyer->id, 'buyer_snapshot' => ['id' => $buyer->id, 'display_name' => 'Buyer AC20'],
            'status' => 'canceled',
            'version' => 2, 'material_version' => 1, 'prepared_by' => $this->headId,
        ]);
        $obStillOpen = FinancialResolutionObligation::create([
            'chapter_id' => $this->chapterId, 'so_id' => $so->id, 'kind' => 'funded_so_cancellation',
            'amount_php' => '1500.00', 'or_ids' => [], 'status' => 'pending_stage4_resolution',
            'blocks_so_closure' => true, 'reason' => 'AC-20 funded cancellation test',
            'created_at' => '2026-12-05T05:00:00.000000Z',
        ]);
        $obSettled = FinancialResolutionObligation::create([
            'chapter_id' => $this->chapterId, 'so_id' => $so->id, 'kind' => 'excess_credit_balance',
            'amount_php' => '250.00', 'or_ids' => [], 'status' => 'pending_stage4_resolution',
            'blocks_so_closure' => true, 'reason' => 'AC-20 excess credit test',
            'created_at' => '2026-12-05T05:10:00.000000Z',
        ]);
        OpeningCount::create([
            'chapter_id' => $this->chapterId, 'ipc_number' => 'CEB-IPC-2026-0001',
            'status' => 'POSTED', 'revision' => 1, 'material_version' => 1, 'created_by' => $this->custodianId,
            'authorized_head_by' => $this->headId, 'authorized_finance_by' => $this->financeId,
            'authorized_at' => '2026-12-05T01:00:00',
            'material_json' => ['lines' => [['id' => (string) Str::uuid(), 'variant_id' => $this->variantId, 'historical_variant_label' => 'Event Kit', 'location_id' => $this->stockroomLocId, 'unit' => 'KIT']]],
        ]);

        // Also seed a user holding BOTH CHAPTER_HEAD and FINANCE to verify GOV-06 overlap fallback!
        $overlapActorId = $this->seedUser('overlap@ysp.invalid', ['CHAPTER_HEAD', 'FINANCE']);
        $chapter = Chapter::findOrFail($this->chapterId);

        $track1AdjId = (string) Str::uuid();
        $track2AdjId = (string) Str::uuid();
        $varAdjId = (string) Str::uuid();

        $fakeHistory = new class($track1AdjId, $track2AdjId, $varAdjId, $this->custodianId, $this->cashierId, $this->headId, $overlapActorId, $this->reviewerId, $this->booth->id, $obStillOpen->id, $obSettled->id, $so->id) implements Stage4HistoryDataSourceInterface
        {
            public function __construct(
                private string $track1AdjId,
                private string $track2AdjId,
                private string $varAdjId,
                private string $custodianId,
                private string $cashierId,
                private string $headId,
                private string $overlapActorId,
                private string $reviewerId,
                private string $boothId,
                private string $obOpenId,
                private string $obSettledId,
                private string $soId,
            ) {}

            public function adjs(string $chapterId, bool $lock = false): array
            {
                return [
                    [
                        'id' => $this->track1AdjId,
                        'adj_kind' => 'claim_defective_replacement',
                        'reference_number' => 'CEB-ADJ-2026-0001',
                        'status' => 'posted_pending_followup',
                        'source' => [
                            'source_track' => 'track1',
                            'official_receipt_id' => (string) Str::uuid(),
                            'customer_dr_id' => (string) Str::uuid(),
                            'signed_customer_dr_evidence_id' => (string) Str::uuid(),
                        ],
                        'reason' => 'Track 1 defective seam',
                        'prepared_by' => ['user_id' => $this->custodianId],
                        'affected_custodian_user_ids' => [],
                        'material_version' => 1,
                        'posted_at' => '2026-12-05T06:00:00.000000Z',
                        'updated_at' => '2026-12-05T06:00:00.000000Z',
                        'quarantine_dispositions' => [['id' => (string) Str::uuid(), 'quantity' => '2', 'disposition' => 'supplier_return']],
                    ],
                    [
                        'id' => $this->track2AdjId,
                        'adj_kind' => 'claim_even_exchange',
                        'reference_number' => 'CEB-ADJ-2026-0002',
                        'status' => 'posted',
                        'source' => [
                            'source_track' => 'track2',
                            'booth_id' => $this->boothId,
                            'booth_sale_id' => (string) Str::uuid(),
                        ],
                        'reason' => 'Track 2 booth OR exchange',
                        'prepared_by' => ['user_id' => $this->cashierId],
                        'affected_custodian_user_ids' => [$this->custodianId],
                        'material_version' => 1,
                        'posted_at' => '2026-12-05T06:30:00.000000Z',
                        'updated_at' => '2026-12-05T06:30:00.000000Z',
                        'quarantine_dispositions' => [],
                    ],
                    [
                        'id' => $this->varAdjId,
                        'adj_kind' => 'booth_count_variance',
                        'reference_number' => 'CEB-ADJ-2026-0003',
                        'status' => 'pending_approval',
                        'source' => ['booth_id' => $this->boothId, 'count_id' => (string) Str::uuid()],
                        'reason' => 'Unexplained booth shortage',
                        'prepared_by' => ['user_id' => $this->reviewerId],
                        'affected_custodian_user_ids' => [$this->custodianId, $this->cashierId],
                        'material_version' => 2,
                        'recount' => ['id' => (string) Str::uuid()],
                        'updated_at' => '2026-12-05T08:00:00.000000Z',
                        'quarantine_dispositions' => [],
                    ],
                ];
            }

            public function adjHistories(string $chapterId, ?string $adjId = null, bool $lock = false): array
            {
                return [
                    [
                        'id' => (string) Str::uuid(),
                        'adj_id' => $this->track1AdjId,
                        'operation_name' => 'recordAdjInspection',
                        'actor_id' => $this->custodianId,
                        'occurred_at' => '2026-12-05T05:30:00.000000Z',
                        'reason' => 'Verified defective zipper',
                        'version' => 2,
                        'material_version' => 1,
                        'status' => 'inspected',
                    ],
                    [
                        'id' => (string) Str::uuid(),
                        'adj_id' => $this->track1AdjId,
                        'operation_name' => 'postAdjQuarantineDisposition',
                        'actor_id' => $this->headId,
                        'occurred_at' => '2026-12-05T06:10:00.000000Z',
                        'reason' => 'Approved return to supplier',
                        'version' => 4,
                        'material_version' => 1,
                        'status' => 'posted_pending_followup',
                    ],
                ];
            }

            public function adjApprovals(string $chapterId, ?string $adjId = null, bool $lock = false): array
            {
                return [
                    ['adj_id' => $this->varAdjId, 'material_version' => 2, 'slot' => 'chapter_head', 'actor_id' => $this->overlapActorId, 'approved_at' => '2026-12-05T08:05:00.000000Z'],
                    ['adj_id' => $this->varAdjId, 'material_version' => 2, 'slot' => 'finance', 'actor_id' => $this->overlapActorId, 'approved_at' => '2026-12-05T08:06:00.000000Z'],
                ];
            }

            public function financialResolutions(string $chapterId, bool $lock = false): array
            {
                return [
                    [
                        'id' => (string) Str::uuid(),
                        'source_kind' => 'financial_obligation',
                        'obligation_id' => $this->obOpenId,
                        'so_id' => $this->soId,
                        'resolution_mode' => 'refund_disbursement',
                        'status' => 'executed',
                        'amount_php' => '1500.00',
                        'approved_at' => '2026-12-05T05:20:00.000000Z',
                        'executed_at' => '2026-12-05T05:25:00.000000Z',
                    ],
                    [
                        'id' => (string) Str::uuid(),
                        'source_kind' => 'financial_obligation',
                        'obligation_id' => $this->obSettledId,
                        'so_id' => $this->soId,
                        'resolution_mode' => 'credit_reapplication',
                        'status' => 'executed',
                        'amount_php' => '250.00',
                        'approved_at' => '2026-12-05T05:20:00.000000Z',
                        'executed_at' => '2026-12-05T05:30:00.000000Z',
                    ],
                    // Later rejected retry must NOT shadow the executed resolution on $obSettledId
                    [
                        'id' => (string) Str::uuid(),
                        'source_kind' => 'financial_obligation',
                        'obligation_id' => $this->obSettledId,
                        'so_id' => $this->soId,
                        'resolution_mode' => 'refund_disbursement',
                        'status' => 'rejected',
                        'amount_php' => '250.00',
                        'approved_at' => null,
                        'executed_at' => null,
                    ],
                ];
            }

            public function supplierFollowups(string $chapterId, bool $lock = false): array
            {
                return [
                    [
                        'id' => (string) Str::uuid(),
                        'kind' => 'funded_cancellation_commitment',
                        'adj_id' => null,
                        'obligation_id' => $this->obOpenId,
                        'repf_id' => null,
                        'po_id' => (string) Str::uuid(),
                        'status' => 'supplier_contacted',
                        'prepared_by' => $this->headId,
                        'updated_at' => '2026-12-05T07:00:00.000000Z',
                        'last_contact' => 'Awaiting PO cancellation confirmation',
                        'resolution' => null,
                    ],
                    [
                        'id' => (string) Str::uuid(),
                        'kind' => 'funded_cancellation_commitment',
                        'adj_id' => null,
                        'obligation_id' => $this->obSettledId,
                        'repf_id' => null,
                        'po_id' => (string) Str::uuid(),
                        'status' => 'resolved',
                        'prepared_by' => $this->headId,
                        'updated_at' => '2026-12-05T07:05:00.000000Z',
                        'last_contact' => 'Credit memo confirmed',
                        'resolution' => ['disposition' => 'supplier_credit_received'],
                    ],
                ];
            }

            public function boothCounts(string $chapterId, bool $lock = false): array
            {
                return [[
                    'id' => (string) Str::uuid(),
                    'booth_id' => $this->boothId,
                    'counted_at' => '2026-12-05T07:30:00.000000Z',
                    'recorded_by' => $this->reviewerId,
                    'lines' => [],
                ]];
            }
        };

        /** @var AdjAndFinanceHistoryReadService $read */
        $read = app(AdjAndFinanceHistoryReadService::class);

        // 1. Track 1 vs Track 2 remain distinct and Stage 4 Control additions capture GOV-06 + IPC + history
        $controlAdditions = app(ControlReport::class)->buildStage4Additions(
            $this->chapterId,
            ['date_from' => '2026-12-05', 'date_to' => '2026-12-05'],
            CarbonImmutable::parse('2026-12-05T09:00:00Z'),
            $fakeHistory,
        );
        $this->assertCount(3, $controlAdditions['adjs']);
        $this->assertSame('track1', $controlAdditions['adjs'][0]['source']['source_track']);
        $this->assertArrayHasKey('signed_customer_dr_evidence_id', $controlAdditions['adjs'][0]['source']);
        $this->assertSame('track2', $controlAdditions['adjs'][1]['source']['source_track']);
        $this->assertArrayHasKey('booth_sale_id', $controlAdditions['adjs'][1]['source']);
        $this->assertCount(2, $controlAdditions['gov06_approvals']);
        $this->assertCount(1, $controlAdditions['ipc_count_history']);
        $this->assertCount(2, $read->projectAdjHistory($this->chapterId, $track1AdjId, $fakeHistory));

        // 2. GOV-06 overlap triggers independent_co_approver slot while excluding preparer & custodians
        $varAdj = $controlAdditions['adjs'][2];
        $custodianAuth = ChapterAuthority::fromMembership(
            ChapterMembership::where('chapter_id', $this->chapterId)->where('user_id', $this->custodianId)->firstOrFail(),
            $chapter,
        );
        $routeCustodian = $read->projectApprovalRoute($custodianAuth, $varAdj, $controlAdditions['gov06_approvals']);
        $this->assertTrue($routeCustodian['requires_independent_co_approver']);
        $this->assertSame(['independent_co_approver'], $routeCustodian['remaining_slots']);
        $this->assertContains('independence_required', $routeCustodian['blockers']);
        $this->assertSame([], $routeCustodian['eligible_slots_for_actor']);

        // Overlap actor cannot also take the independent_co_approver fallback slot; separate actor holding FINANCE/HEAD can ONLY if allowed fallback duty
        $reviewerFallbackAuth = ChapterAuthority::fromMembership(
            ChapterMembership::where('chapter_id', $this->chapterId)->where('user_id', $this->headId)->firstOrFail(),
            $chapter,
        );
        $routeFallback = $read->projectApprovalRoute($reviewerFallbackAuth, $varAdj, $controlAdditions['gov06_approvals'], [
            'variance_fallback_approving_duties' => ['CHAPTER_HEAD', 'INDEPENDENT_REVIEWER'],
        ]);
        $this->assertSame(['independent_co_approver'], $routeFallback['eligible_slots_for_actor']);

        // 3. AC-20 obligation settlement: open supplier follow-up still blocks SO closure even after money executed!
        $settlements = $read->projectFinancialResolutionsAndObligations($this->chapterId, source: $fakeHistory);
        $obligations = collect($settlements['financial_obligations'])->keyBy('obligation_id');
        $this->assertSame('pending_stage4_resolution', $obligations->get($obStillOpen->id)['status']);
        $this->assertTrue($obligations->get($obStillOpen->id)['blocks_so_closure']);
        $this->assertSame('resolved', $obligations->get($obSettled->id)['status']);
        $this->assertFalse($obligations->get($obSettled->id)['blocks_so_closure']);

        // 4. Related records filtering hides unauthorized SO / foreign RF from Cashier who lacks sales_orders.read & rf.read
        $privateRf = InternalRf::create([
            'chapter_id' => $this->chapterId, 'requester_user_id' => $this->requesterId,
            'purpose' => 'INTERNAL_USE', 'status' => 'draft', 'fulfillment_status' => 'not_approved',
        ]);
        $cashierAuth = ChapterAuthority::fromMembership(
            ChapterMembership::where('chapter_id', $this->chapterId)->where('user_id', $this->cashierId)->firstOrFail(),
            $chapter,
        );
        $visibleToCashier = $read->filterAuthorizedRelatedRecords($cashierAuth, [
            ['kind' => 'booth', 'id' => $this->booth->id, 'reference' => $this->booth->reference],
            ['kind' => 'sales_order', 'id' => $so->id, 'reference' => $so->so_reference],
            ['kind' => 'internal_rf', 'id' => $privateRf->id, 'reference' => null],
        ]);
        $this->assertCount(1, $visibleToCashier);
        $this->assertSame('booth', $visibleToCashier[0]['kind']);
    }

    /** @param list<string> $duties */
    private function seedUser(string $email, array $duties): string
    {
        $id = (string) Str::uuid();
        User::create([
            'id' => $id, 'public_id' => $email, 'name' => ucfirst(strtok($email, '@')),
            'email' => $email, 'password_hash' => hash('sha256', 'Password123!'), 'status' => 'active', 'version' => 1,
        ]);
        ChapterMembership::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $id, 'membership_status' => 'active', 'version' => 1,
        ]);
        foreach ($duties as $duty) {
            DutyGrant::create([
                'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $id,
                'duty_code' => $duty, 'status' => 'active', 'valid_from' => now()->subDay(), 'version' => 1,
            ]);
        }

        return $id;
    }
}
