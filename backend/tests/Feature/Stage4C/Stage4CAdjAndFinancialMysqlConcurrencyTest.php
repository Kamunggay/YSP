<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4C;

use App\Models\Adj;
use App\Models\AdjReplacementHandover;
use App\Models\AuditLog;
use App\Models\Booth;
use App\Models\BoothRemittance;
use App\Models\BoothSale;
use App\Models\BoothSaleLine;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\EvidenceBlob;
use App\Models\EvidenceRecord;
use App\Models\FinancialResolution;
use App\Models\FinancialResolutionObligation;
use App\Models\InventoryLot;
use App\Models\Payment;
use App\Models\PaymentRefundAdjustment;
use App\Models\PolicyRecord;
use App\Models\ReferenceSequence;
use App\Models\Repf;
use App\Models\SalesOrder;
use App\Models\SupplierFollowupHistory;
use App\Models\User;
use App\Services\Sales\BoothReconciliationReadService;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\Feature\Concerns\RunsOverlappingMysqlWorkers;
use Tests\TestCase;

final class Stage4CAdjAndFinancialMysqlConcurrencyTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use DatabaseTruncation {
        truncateDatabaseTables as private truncateDatabaseTablesOnMysql;
    }
    use RunsOverlappingMysqlWorkers;

    protected function truncateDatabaseTables(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->truncateDatabaseTablesOnMysql();
        }
    }

    private string $chapterId;

    private string $eventId;

    private string $unitId;

    private string $variantId;

    private string $stockroomLocationId;

    private string $boothLocationId;

    private string $salesOfficerId;

    private string $salesReviewerId;

    private string $inventoryId;

    private string $dispatchId;

    private string $financeId;

    private string $secondFinanceId;

    private string $headId;

    private string $custodianId;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires independent MySQL InnoDB transactions.');
        }

        Storage::fake('evidence');
        $this->browserOrigin = 'https://stage4c-concurrency.example.invalid';
        config(['app.url' => $this->browserOrigin]);
        app('url')->useOrigin($this->browserOrigin);
        app('url')->forceScheme('https');

        $this->chapterId = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'CEB', 'name' => 'YSP Cebu', 'status' => 'active'])->id;
        $this->eventId = (string) Str::uuid();
        DB::table('chapter_events')->insert([
            'id' => $this->eventId, 'chapter_id' => $this->chapterId, 'code' => 'EVT-4CC', 'name' => 'Concurrency Fair',
            'status' => 'active', 'starts_at' => now('UTC')->subDays(2), 'ends_at' => now('UTC')->addDays(2),
        ]);

        $this->unitId = CatalogueUnit::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'PCS', 'name' => 'Piece', 'quantity_kind' => 'piece', 'quantity_scale' => 0, 'state' => 'active'])->id;
        $item = CatalogueItem::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'SHIRT', 'name' => 'Shirt', 'unit_id' => $this->unitId, 'state' => 'active']);
        $this->variantId = CatalogueVariant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'item_id' => $item->id, 'unit_id' => $this->unitId, 'code' => 'SHIRT-C', 'sku' => 'SHIRT-C', 'label' => 'Shirt', 'name' => 'Shirt', 'quantity_scale' => 0, 'state' => 'active'])->id;
        $this->stockroomLocationId = CatalogueLocation::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'MAIN', 'name' => 'Main', 'kind' => 'stockroom', 'is_active' => true, 'state' => 'active'])->id;
        $this->boothLocationId = CatalogueLocation::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'BTH-C', 'name' => 'Booth C', 'kind' => 'booth', 'is_active' => true, 'state' => 'active'])->id;

        $this->salesOfficerId = $this->seedOfficer(['SALES_OFFICER'], 'Sales');
        $this->salesReviewerId = $this->seedOfficer(['SALES_REVIEWER'], 'SalesRev');
        $this->inventoryId = $this->seedOfficer(['INVENTORY'], 'Inv');
        $this->dispatchId = $this->seedOfficer(['DISPATCH'], 'Dispatch');
        $this->financeId = $this->seedOfficer(['FINANCE'], 'Finance');
        $this->secondFinanceId = $this->seedOfficer(['FINANCE'], 'Finance2');
        $this->headId = $this->seedOfficer(['CHAPTER_HEAD'], 'Head');
        $this->custodianId = $this->seedOfficer(['BOOTH_CUSTODIAN'], 'Custodian');

        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'AdjReferenceSeriesPolicyValue', ['document_kind' => 'ADJ', 'prefix' => 'CEBADJ', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('reference_series', 'FINANCE', 'RfndReferenceSeriesPolicyValue', ['document_kind' => 'RFND', 'prefix' => 'CEBRFND', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('booth_policy', 'FINANCE', 'BoothPolicyValue', [
            'max_float_php' => '5000.00', 'default_remittance_window_hours' => 24, 'allow_event_price_override' => true,
            'require_finance_approval_for_price_override' => true, 'allow_manual_or_booklets' => true, 'max_manual_or_booklet_size' => 100, 'require_independent_closeout_review' => true,
        ]);
        $this->seedPolicy('adj_operational_policy', 'CHAPTER_HEAD', 'AdjOperationalPolicyValue', [
            'return_window_days' => 14, 'ordinary_claim_approving_duties' => ['INVENTORY', 'SALES_REVIEWER'],
            'variance_fallback_approving_duties' => ['INDEPENDENT_REVIEWER', 'BUDGET_APPROVER'],
            'require_inspection_before_claim_approval' => true, 'require_recount_before_variance_approval' => true,
        ]);
        $this->seedPolicy('adj_financial_policy', 'FINANCE', 'AdjFinancialPolicyValue', [
            'allow_booth_cash_refunds' => true, 'max_booth_cash_refund_php' => '1000.00',
            'require_separate_refund_execution' => true, 'require_refund_execution_proof' => true,
            'allowed_refund_disbursement_sources' => ['chapter_treasury', 'booth_cash'],
        ]);
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql' && isset($this->chapterId)) {
            $this->truncateTablesForAllConnections();
        }
        parent::tearDown();
    }

    public function test_concurrent_claims_for_last_unit_allow_exactly_one_winner(): void
    {
        $booth = Booth::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'event_id' => $this->eventId,
            'reference' => 'CEBBTH-RACE1', 'name' => 'Booth Race', 'location_id' => $this->boothLocationId,
            'status' => 'trading', 'version' => 1, 'material_version' => 1, 'prepared_by' => $this->custodianId,
            'custodian_id' => $this->custodianId, 'cashier_id' => $this->salesOfficerId,
            'opens_at' => now('UTC')->subHour(), 'closes_at' => now('UTC')->addHours(4),
            'authorized_float_php' => '500.00', 'remittance_due_at' => now('UTC')->addHours(5), 'prices_json' => [],
        ]);
        $sale = BoothSale::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'booth_id' => $booth->id, 'event_id' => $this->eventId,
            'entry_mode' => 'live', 'recorded_by' => $this->salesOfficerId, 'original_sold_at' => now('UTC')->subMinutes(30), 'entered_at' => now('UTC'),
            'receipt_reference' => 'CEBOR-RACE1', 'electronic_or_issued' => true,
            'payment_json' => ['channel' => 'cash', 'amount_php' => '50.00', 'verified' => true], 'total_php' => '50.00',
            'inventory_posting_id' => (string) Str::uuid(),
        ]);
        $line = BoothSaleLine::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'booth_sale_id' => $sale->id,
            'variant_id' => $this->variantId, 'quantity' => '1', 'quantity_scale' => 0, 'unit_price_php' => '50.00', 'line_total_php' => '50.00',
        ]);
        $ev = $this->storePngEvidence($this->chapterId, $this->salesOfficerId, 'adj_claim_evidence', $sale->id);

        $path = "/api/v1/chapters/{$this->chapterId}/adjs";
        $claim = [
            'adj_kind' => 'claim_even_exchange',
            'source' => ['source_track' => 'track2', 'booth_id' => $booth->id, 'booth_sale_id' => $sale->id],
            'reason' => 'Last unit',
            'lines' => [['source_line_id' => $line->id, 'claimed_quantity' => '1']],
            'claim_evidence' => $ev,
        ];
        $race = fn (array $jobs) => $this->race('booths', $booth->id, $jobs);
        $create = fn () => $this->job($this->salesOfficerId, $path, $claim);
        $results = $race([$create(), $create()]);
        $this->assertSame([201, 409], collect($results)->pluck('status')->sort()->values()->all(), json_encode($results));
        $this->assertSame('claim_quantity_exceeds_original', collect($results)->firstWhere('status', 409)['body']['error']['code']);

        $draft = Adj::where('chapter_id', $this->chapterId)->sole();
        $submit = fn (Adj $adj) => $this->job($this->salesOfficerId, "{$path}/{$adj->id}/submit", ['expected_version' => 1]);

        // Seed a legacy overbooked draft. The locked contract counts both drafts against the cap.
        $competing = $draft->replicate();
        $competing->save();
        $results = $race([$submit($draft), $submit($competing)]);
        foreach ($results as $result) {
            $this->assertSame(409, $result['status'], json_encode($result));
            $this->assertSame('claim_quantity_exceeds_original', $result['body']['error']['code']);
        }
        $this->assertSame(['draft', 'draft'], Adj::pluck('status')->all());
        $this->assertSame(0, ReferenceSequence::where('document_kind', 'ADJ')->count());

        $competing->update(['status' => 'canceled']);
        [$submitted, $rejected] = $race([$submit($draft), $create()]);
        $this->assertSame(200, $submitted['status'], json_encode($submitted));
        $this->assertSame(409, $rejected['status'], json_encode($rejected));
        $this->assertSame('claim_quantity_exceeds_original', $rejected['body']['error']['code']);
        $this->assertSame('pending_inspection', $draft->fresh()->status);
        $this->assertSame(1, Adj::whereNotNull('reference_number')->count());
    }

    public function test_concurrent_refund_execution_spends_same_booth_cash_once(): void
    {
        [$booth, $resolution] = $this->seedBoothRefund();
        $execute = $this->refundJob($resolution);
        $otherExecute = $this->job($this->secondFinanceId, $execute['path'], $execute['body']);

        $results = $this->race('booths', $booth->id, [$execute, $otherExecute]);
        $this->assertSame([200, 409], collect($results)->pluck('status')->sort()->values()->all(), json_encode($results));
        $this->assertSame('executed', $resolution->fresh()->status);
        $adjustment = PaymentRefundAdjustment::where('financial_resolution_id', $resolution->id)->sole();
        $this->assertSame('500.00', $adjustment->adjusted_amount_php);
        $this->assertRfndCount(1);
    }

    public function test_concurrent_post_replacement_handover_deducts_stock_once(): void
    {
        $lotId = (string) Str::uuid();
        $lot = InventoryLot::create([
            'id' => $lotId, 'chapter_id' => $this->chapterId, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId,
            'location_id' => $this->stockroomLocationId, 'condition' => 'USABLE', 'custody' => 'STOCKROOM',
            'lot_code' => 'LOT-REP-RACE', 'basis_segment_id' => $lotId, 'quantity_on_hand' => '1', 'original_quantity' => '1',
            'unit_cost_php' => '50.00', 'restriction_state' => 'unrestricted', 'immediately_allocatable' => true,
            'stock_version' => 1, 'material_version' => 1,
        ]);
        $recipientId = (string) Str::uuid();
        [$booth, $sale] = $this->seedBoothCashSale($recipientId);
        $srcLineId = (string) Str::uuid();
        $adj = Adj::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'adj_kind' => 'claim_even_exchange',
            'source_track' => 'track2', 'source_record_id' => $sale->id, 'booth_id' => $booth->id,
            'reference_number' => 'CEBADJ-2026-000011', 'status' => 'posted_pending_followup', 'version' => 6, 'material_version' => 1,
            'prepared_by' => $this->salesOfficerId, 'affected_custodian_user_ids_json' => [],
            'source_json' => ['source_track' => 'track2', 'booth_id' => $booth->id, 'booth_sale_id' => $sale->id],
            'lines_json' => [['source_line_id' => $srcLineId, 'claimed_quantity' => '1']],
            'reason' => 'Handover race', 'movement_ids_json' => [],
            'followups_json' => ['replacement_pending' => true, 'quarantine_pending' => false, 'financial_pending' => false, 'supplier_pending' => false],
            'replacement_entitlement_json' => [['source_line_id' => $srcLineId, 'variant_id' => $this->variantId, 'quantity' => '1', 'unit_value_php' => '50.00']],
        ]);
        $handoverId = (string) Str::uuid();
        $ackId = (string) Str::uuid();
        $material = ['adj_id' => $adj->id, 'adj_reference' => $adj->reference_number, 'recipient_id' => $recipientId, 'adj_material_version' => 1, 'lines' => [['source_line_id' => $srcLineId, 'variant_id' => $this->variantId, 'stock_lot_id' => $lot->id, 'basis_segment_id' => $lot->basis_segment_id, 'offset_quantity' => '0', 'quantity' => '1', 'unit_value_php' => '50.00']]];
        $snapshot = ['target' => ['purpose' => 'adj_replacement_acknowledgment', 'record_id' => $handoverId], 'material_version' => 1, 'sha256' => CanonicalJson::sha256($material)];
        $bytes = $this->storePngEvidence($this->chapterId, $this->dispatchId, 'adj_replacement_acknowledgment', $handoverId);
        AdjReplacementHandover::create([
            'id' => $handoverId, 'chapter_id' => $this->chapterId, 'adj_id' => $adj->id, 'status' => 'matched',
            'material_json' => $material, 'snapshot_json' => $snapshot, 'mode' => 'canvas_signature',
            'acknowledgment_json' => ['acknowledgment_id' => $ackId, 'matched_by' => $this->dispatchId, 'matched_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'), 'recipient_id' => $material['recipient_id'], 'acknowledged_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'), 'snapshot' => $snapshot, 'bytes' => $bytes],
            'evidence_version_id' => $bytes['version_id'], 'movement_ids_json' => [],
        ]);
        $body = ['expected_version' => 6, 'handover_id' => $handoverId, 'acknowledgment_id' => $ackId];

        $results = $this->race(
            'booths',
            $booth->id,
            [
                $this->job($this->dispatchId, "/api/v1/chapters/{$this->chapterId}/adjs/{$adj->id}/replacement-handover/post", $body),
                $this->job($this->inventoryId, "/api/v1/chapters/{$this->chapterId}/adjs/{$adj->id}/replacement-handover/post", $body),
            ],
        );
        $statuses = collect($results)->pluck('status')->sort()->values()->all();
        $this->assertSame([200, 409], $statuses, json_encode($results));
        $this->assertSame('0.000000', (string) $lot->fresh()->quantity_on_hand);
    }

    public function test_booth_cash_refund_vs_close_booth_has_zero_deadlocks(): void
    {
        [$booth, $resolution] = $this->seedBoothRefund();
        [$refund, $close] = $this->race('booths', $booth->id, [
            $this->refundJob($resolution),
            $this->job($this->headId, "/api/v1/chapters/{$this->chapterId}/booths/{$booth->id}/close", ['expected_version' => 1]),
        ]);

        $this->assertSame(200, $refund['status'], json_encode($refund));
        $this->assertSame(409, $close['status'], json_encode($close));
        $this->assertContains($close['body']['error']['code'], ['booth_closure_blocked', 'version_conflict']);
        $this->assertSame('closing_in_progress', $booth->fresh()->status);
        $this->assertSame(2, (int) $booth->fresh()->version);
        $this->assertSame('executed', $resolution->fresh()->status);
        $cash = $this->cashReconciliation($booth);
        $this->assertSame('500.00', $cash['executed_booth_cash_refunds_php']);
        $this->assertSame('0.00', $cash['sales_cash_still_due_php']);
        $this->assertRfndCount(1);
    }

    public function test_booth_cash_refund_and_remittance_cannot_spend_the_same_cash(): void
    {
        [$booth, $resolution] = $this->seedBoothRefund();
        $remittance = $this->job($this->secondFinanceId, "/api/v1/chapters/{$this->chapterId}/booths/{$booth->id}/remittances", [
            'expected_booth_version' => 1, 'channel' => 'cash', 'amount_php' => '500.00',
            'transfer_reference' => 'DEPOSIT-RACE', 'verified_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'evidence' => $this->storePngEvidence($this->chapterId, $this->secondFinanceId, 'booth_remittance_proof', $booth->id),
        ]);

        [$refund, $deposit] = $this->race('booths', $booth->id, [$this->refundJob($resolution), $remittance]);

        $refunded = $refund['status'] === 200;
        $this->assertSame($refunded ? [200, 409] : [409, 201], [$refund['status'], $deposit['status']], json_encode([$refund, $deposit]));
        $this->assertSame($refunded ? 'version_conflict' : 'invalid_transition', ($refunded ? $deposit : $refund)['body']['error']['code']);
        $this->assertSame($refunded ? 'executed' : 'approved_pending_execution', $resolution->fresh()->status);
        $this->assertSame('closing_in_progress', $booth->fresh()->status);
        $remittances = BoothRemittance::where('booth_id', $booth->id)->get();
        $this->assertSame($refunded ? [] : ['verified'], $remittances->pluck('status')->all());
        $cash = $this->cashReconciliation($booth);
        $this->assertSame($refunded ? '500.00' : '0.00', $cash['executed_booth_cash_refunds_php']);
        $this->assertSame($refunded ? '0.00' : '500.00', $cash['prior_verified_sales_remittances_php']);
        $this->assertSame('0.00', $cash['sales_cash_still_due_php']);
        $this->assertRfndCount((int) $refunded);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_concurrent_obligation_refunds_adjust_track1_credit_once(bool $raceSupplier): void
    {
        $buyer = Buyer::create(['chapter_id' => $this->chapterId, 'buyer_type' => 'member', 'name' => 'Buyer', 'display_name' => 'Buyer', 'status' => 'active']);
        $so = SalesOrder::create([
            'chapter_id' => $this->chapterId, 'buyer_id' => $buyer->id, 'so_reference' => 'CEBSO-RACE',
            'so_number' => 'CEBSO-RACE', 'buyer_snapshot' => ['buyer_id' => $buyer->id, 'display_name' => 'Buyer'],
            'status' => 'canceled', 'prepared_by' => $this->salesOfficerId, 'blocks_so_closure' => true,
            'financial_resolution_status' => 'pending_stage4_resolution',
        ]);
        $payment = Payment::create([
            'chapter_id' => $this->chapterId, 'so_id' => $so->id, 'so_reference' => $so->so_reference,
            'buyer_snapshot' => $so->buyer_snapshot, 'status' => 'verified', 'currency' => 'PHP', 'channel' => 'cash',
            'payment_account_id' => (string) Str::uuid(), 'payment_account_snapshot' => ['channel' => 'cash'],
            'amount_php' => '100.00', 'allocated_total_php' => '0.00', 'unallocated_credit_php' => '100.00',
            'buyer_paid_at' => now('UTC'), 'actual_received_at' => now('UTC'), 'or_reference' => 'CEBOR-TRACK1',
            'submitted_by' => $this->salesOfficerId, 'submitted_by_json' => ['user_id' => $this->salesOfficerId],
            'submitted_at' => now('UTC'), 'verified_by' => $this->financeId, 'verified_by_json' => ['user_id' => $this->financeId],
            'verified_at' => now('UTC'),
        ]);
        $obligation = FinancialResolutionObligation::create([
            'chapter_id' => $this->chapterId, 'so_id' => $so->id, 'kind' => 'funded_so_cancellation',
            'amount_php' => '100.00', 'or_ids' => [$payment->id], 'status' => 'pending_stage4_resolution',
            'blocks_so_closure' => true, 'reason' => 'Funded cancellation', 'created_at' => now('UTC'),
        ]);
        $approved = [
            'chapter_id' => $this->chapterId, 'source_kind' => 'financial_obligation',
            'obligation_id' => $obligation->id, 'so_id' => $so->id, 'resolution_mode' => 'refund_disbursement',
            'amount_php' => '100.00', 'status' => 'approved_pending_execution', 'version' => 2, 'material_version' => 1,
            'reason' => 'Buyer refund', 'prepared_by' => $this->financeId, 'approved_by' => $this->secondFinanceId, 'approved_at' => now('UTC'),
        ];
        $first = FinancialResolution::create($approved);
        $refund = $this->refundJob($first);
        if ($raceSupplier) {
            $resolve = $this->supplierResolveJob($obligation);
            $results = $this->race('sales_orders', $so->id, [$refund, $resolve]);
            $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
            $followupId = $results[1]['body']['data']['id'];
            $this->assertSame(1, SupplierFollowupHistory::where('followup_id', $followupId)->where('action', 'resolveSupplierFollowup')->count());
            $this->assertSame(1, $first->histories()->where('action', 'executeFinancialResolution')->count());
            foreach ([$first->id => 'stage4.financial-resolution.changed.v1', $followupId => 'stage4.supplier-followup.changed.v1', $so->id => 'stage3.sales-order.changed.v1'] as $id => $event) {
                $version = $id === $so->id ? $so->fresh()->version : 3;
                $this->assertSame(1, DomainNotificationOutbox::where('resource_id', $id)
                    ->where('event_name', $event)->where('resource_version', $version)->count());
            }
        } else {
            // Distinct resolutions force the shared credit check even with stale approvals.
            $second = FinancialResolution::create($approved);
            $results = $this->race('sales_orders', $so->id, [$refund, $this->refundJob($second)]);
            $this->assertSame([200, 409], collect($results)->pluck('status')->sort()->values()->all(), json_encode($results));
            $this->assertContains(collect($results)->firstWhere('status', 409)['body']['error']['code'], ['refund_exceeds_unconsumed_credit', 'invalid_transition']);
        }

        $this->assertSame('resolved', $obligation->fresh()->status);
        $this->assertFalse($so->fresh()->blocks_so_closure);
        $winner = FinancialResolution::where('obligation_id', $obligation->id)->where('status', 'executed')->sole();
        $adjustment = PaymentRefundAdjustment::where('payment_id', $payment->id)->sole();
        $this->assertSame($winner->id, $adjustment->financial_resolution_id);
        $this->assertSame('100.00', $adjustment->adjusted_amount_php);
        $this->assertSame('0.00', $payment->fresh()->availableUnallocatedCredit());
        $this->assertSame('100.00', $payment->fresh()->unallocated_credit_php);
        $this->assertRfndCount(1);
    }

    private function supplierResolveJob(FinancialResolutionObligation $obligation): array
    {
        $repf = Repf::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'status' => 'draft',
            'prepared_by' => $this->headId,
        ]);
        $obligation->update(['repf_id' => $repf->id]);
        $url = "/api/v1/chapters/{$this->chapterId}/supplier-followups";
        $id = $this->asBrowserOfficer($this->headId, (string) Str::uuid())->postJson($url, [
            'kind' => 'funded_cancellation_commitment', 'obligation_id' => $obligation->id,
            'adj_id' => null, 'quarantine_lot_id' => null, 'repf_id' => $repf->id,
            'po_id' => null, 'reason' => 'Confirm cancellation',
        ])->assertCreated()->json('data.id');
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())->postJson("{$url}/{$id}/contact", [
            'expected_version' => 1, 'status' => 'supplier_contacted', 'notes' => 'Called supplier',
        ])->assertOk();
        $repf->update(['status' => 'canceled']);

        return $this->job($this->headId, "{$url}/{$id}/resolve", [
            'expected_version' => 2, 'disposition' => 'po_canceled', 'rm_id' => null,
            'supplier_followup_evidence' => $this->storePngEvidence($this->chapterId, $this->headId, 'supplier_followup_evidence', $id),
            'reason' => 'Supplier confirmed cancellation',
        ]);
    }

    private function seedBoothRefund(): array
    {
        [$booth, $sale] = $this->seedBoothCashSale();
        $adj = Adj::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'booth_id' => $booth->id,
            'source_track' => 'track2', 'source_record_id' => $sale->id, 'adj_kind' => 'claim_return_refund',
            'reference_number' => 'CEBADJ-2026-000010', 'status' => 'posted_pending_followup', 'version' => 5, 'material_version' => 1,
            'prepared_by' => $this->salesOfficerId, 'affected_custodian_user_ids_json' => [],
            'source_json' => ['source_track' => 'track2', 'booth_id' => $booth->id, 'booth_sale_id' => $sale->id],
            'lines_json' => [], 'reason' => 'Refund race', 'movement_ids_json' => [],
            'followups_json' => ['replacement_pending' => false, 'quarantine_pending' => false, 'financial_pending' => true, 'supplier_pending' => false],
            'refundable_php' => '500.00',
        ]);
        $res = FinancialResolution::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'version' => 2, 'material_version' => 1,
            'source_kind' => 'adj', 'adj_id' => $adj->id, 'booth_id' => $booth->id, 'resolution_mode' => 'refund_disbursement',
            'amount_php' => '500.00', 'reason' => 'Refund 500', 'status' => 'approved_pending_execution',
            'prepared_by' => $this->financeId, 'approved_by' => $this->secondFinanceId, 'approved_at' => now('UTC'),
        ]);

        return [$booth, $res];
    }

    private function seedBoothCashSale(?string $recipientId = null): array
    {
        $booth = Booth::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'event_id' => $this->eventId,
            'reference' => 'CEBBTH-REFUND', 'name' => 'Booth Cash Race', 'location_id' => $this->boothLocationId,
            'status' => 'closing_in_progress', 'version' => 1, 'material_version' => 1, 'prepared_by' => $this->custodianId,
            'custodian_id' => $this->custodianId, 'cashier_id' => $this->salesOfficerId,
            'opens_at' => now('UTC')->subHour(), 'closes_at' => now('UTC')->addHours(4),
            'authorized_float_php' => '0.00', 'remittance_due_at' => now('UTC')->addHours(5), 'prices_json' => [],
        ]);
        $sale = BoothSale::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'booth_id' => $booth->id, 'event_id' => $this->eventId,
            'entry_mode' => 'live', 'recorded_by' => $this->salesOfficerId, 'original_sold_at' => now('UTC')->subMinutes(30), 'entered_at' => now('UTC'),
            'receipt_reference' => 'CEBOR-REFUND', 'electronic_or_issued' => true,
            'payment_json' => ['channel' => 'cash', 'amount_php' => '500.00', 'verified' => true, 'buyer_id' => $recipientId], 'total_php' => '500.00',
            'inventory_posting_id' => (string) Str::uuid(),
        ]);

        return [$booth, $sale];
    }

    private function refundJob(FinancialResolution $resolution): array
    {
        return $this->job($this->financeId, "/api/v1/chapters/{$this->chapterId}/financial-resolutions/{$resolution->id}/execute", [
            'expected_version' => 2,
            'disbursement_source' => $resolution->booth_id === null ? 'chapter_treasury' : 'booth_cash',
            'disbursement_channel' => 'cash', 'booth_id' => $resolution->booth_id,
            'disbursed_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'refund_execution_proof' => $this->storePngEvidence($this->chapterId, $this->financeId, 'refund_execution_proof', $resolution->id),
        ]);
    }

    private function cashReconciliation(Booth $booth): array
    {
        return app(BoothReconciliationReadService::class)->projectBooth($booth->fresh())['cash_reconciliation'];
    }

    private function assertRfndCount(int $count): void
    {
        $this->assertSame($count, FinancialResolution::where('chapter_id', $this->chapterId)->whereNotNull('refund_reference')->count());
        $this->assertSame($count, (int) ReferenceSequence::where('chapter_id', $this->chapterId)->where('document_kind', 'RFND')->value('last_sequence'));
    }

    private function race(string $table, string $id, array $jobs): array
    {
        $config = config('database.connections.mysql');
        if ($password = getenv('MYSQL_ROOT_PASSWORD')) {
            $config = array_replace($config, ['username' => 'root', 'password' => $password]);
        }
        $observer = DB::connectUsing('stage4c_lock_observer', $config, force: true);
        $deadlocks = function () use ($observer): int {
            $metric = $observer->selectOne("SELECT COUNT AS deadlocks, STATUS AS monitor_status FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks'");
            $this->assertSame('enabled', $metric->monitor_status);

            return (int) $metric->deadlocks;
        };
        $before = $deadlocks();
        [$results, $waiters] = $this->runOverlappingWorkers("SELECT id FROM {$table} WHERE id = ? FOR UPDATE", [$id], $jobs);
        $this->assertSame(count($jobs), $waiters, json_encode($results));
        $this->assertSame($before, $deadlocks(), json_encode($results));

        return $results;
    }

    private function job(string $actorId, string $path, array $body): array
    {
        return $this->browserSessionFor($actorId) + [
            'origin' => $this->browserOrigin,
            'path' => $path,
            'body' => $body,
            'action_key' => (string) Str::uuid(),
            'evidence_root' => Storage::disk('evidence')->path(''),
        ];
    }

    private function seedOfficer(array $duties, string $name): string
    {
        $email = strtolower($name).Str::random(4).'@ysp.invalid';
        $user = User::create(['id' => (string) Str::uuid(), 'public_id' => $email, 'name' => $name, 'email' => $email, 'password_hash' => hash('sha256', 'Password123!'), 'status' => 'active', 'version' => 1]);
        $user->mfaCredential()->create(['secret' => '', 'encrypted_seed' => TOTP::generate()->getSecret(), 'is_confirmed' => true]);
        ChapterMembership::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $user->id, 'membership_status' => 'active', 'version' => 1]);
        foreach ($duties as $d) {
            DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $user->id, 'duty_code' => $d, 'status' => 'active', 'is_alternate' => false, 'valid_from' => now('UTC')->subDay()]);
        }

        return $user->id;
    }

    private function seedPolicy(string $code, string $owner, string $schema, array $rules): void
    {
        $id = (string) Str::uuid();
        PolicyRecord::create(['id' => $id, 'aggregate_id' => $id, 'chapter_id' => $this->chapterId, 'policy_code' => $code, 'policy_version' => 1, 'rules_json' => $rules, 'effective_from' => now('UTC')->subDay()]);
        $officer = $owner === 'FINANCE' ? $this->financeId : $this->headId;
        AuditLog::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $officer, 'action' => 'controlled:recordPolicy', 'entity_type' => 'policy_record', 'entity_id' => $id, 'details' => ['version' => 1, 'value_sha256' => CanonicalJson::sha256($rules), 'ownership' => $owner === 'FINANCE' ? 'financial' : 'operational', 'subject_id' => null, 'value_schema_reference' => "#/components/schemas/{$schema}", 'approvals' => [['authority' => $owner, 'user_id' => $officer]]]]);
    }

    private function storePngEvidence(string $chapterId, string $actorId, string $purpose, string $recordId): array
    {
        $img = imagecreatetruecolor(64, 32);
        imageline($img, 4, 18, 50, 8, 0xFFFFFF);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);
        $sha = hash('sha256', $bytes);
        $evId = (string) Str::uuid();
        $verId = (string) Str::uuid();
        $blobId = (string) Str::uuid();
        $path = "uploads/{$actorId}/{$blobId}.png";
        Storage::disk('evidence')->put($path, $bytes);
        EvidenceRecord::create(['id' => $evId, 'chapter_id' => $chapterId, 'evidence_type' => 'paper', 'purpose' => $purpose, 'record_id' => $recordId, 'technical_state' => 'ready', 'created_by' => $actorId]);
        EvidenceBlob::create(['id' => $blobId, 'evidence_id' => $evId, 'version_id' => $verId, 'version' => 1, 'position' => 1, 'sha256_hash' => $sha, 'mime_type' => 'image/png', 'file_size' => strlen($bytes), 'payload_path' => $path, 'created_by' => $actorId]);

        return ['evidence_id' => $evId, 'version_id' => $verId, 'attachments' => [['attachment_id' => $blobId, 'sha256' => $sha]]];
    }
}
