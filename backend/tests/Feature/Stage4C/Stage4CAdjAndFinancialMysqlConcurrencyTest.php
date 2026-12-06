<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4C;

use App\Models\Adj;
use App\Models\AdjReplacementHandover;
use App\Models\AuditLog;
use App\Models\Booth;
use App\Models\BoothSale;
use App\Models\BoothSaleLine;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\EvidenceBlob;
use App\Models\EvidenceRecord;
use App\Models\FinancialResolution;
use App\Models\InventoryLot;
use App\Models\PolicyRecord;
use App\Models\User;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OTPHP\TOTP;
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

        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM booth_sales WHERE id = ? FOR UPDATE',
            [$sale->id],
            [
                $this->job($this->salesOfficerId, "/api/v1/chapters/{$this->chapterId}/adjs", ['adj_kind' => 'claim_even_exchange', 'source' => ['source_track' => 'track2', 'booth_id' => $booth->id, 'booth_sale_id' => $sale->id], 'reason' => 'Race A', 'lines' => [['source_line_id' => $line->id, 'claimed_quantity' => '1']], 'claim_evidence' => $ev]),
                $this->job($this->salesOfficerId, "/api/v1/chapters/{$this->chapterId}/adjs", ['adj_kind' => 'claim_even_exchange', 'source' => ['source_track' => 'track2', 'booth_id' => $booth->id, 'booth_sale_id' => $sale->id], 'reason' => 'Race B', 'lines' => [['source_line_id' => $line->id, 'claimed_quantity' => '1']], 'claim_evidence' => $ev]),
            ],
        );
        $this->assertSame(2, $waiters, json_encode($results));

        $statuses = collect($results)->pluck('status')->sort()->values()->all();
        $this->assertSame([201, 409], $statuses);
        $this->assertSame(1, Adj::where('chapter_id', $this->chapterId)->count());
    }

    public function test_concurrent_refund_execution_races_against_same_booth_cash_and_close_booth(): void
    {
        $booth = Booth::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'event_id' => $this->eventId,
            'reference' => 'CEBBTH-RACE2', 'name' => 'Booth Cash Race', 'location_id' => $this->boothLocationId,
            'status' => 'closing_in_progress', 'version' => 1, 'material_version' => 1, 'prepared_by' => $this->custodianId,
            'custodian_id' => $this->custodianId, 'cashier_id' => $this->salesOfficerId,
            'opens_at' => now('UTC')->subHour(), 'closes_at' => now('UTC')->addHours(4),
            'authorized_float_php' => '0.00', 'remittance_due_at' => now('UTC')->addHours(5), 'prices_json' => [],
        ]);
        $sale = BoothSale::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'booth_id' => $booth->id, 'event_id' => $this->eventId,
            'entry_mode' => 'live', 'recorded_by' => $this->salesOfficerId, 'original_sold_at' => now('UTC')->subMinutes(30), 'entered_at' => now('UTC'),
            'receipt_reference' => 'CEBOR-RACE2', 'electronic_or_issued' => true,
            'payment_json' => ['channel' => 'cash', 'amount_php' => '500.00', 'verified' => true], 'total_php' => '500.00',
            'inventory_posting_id' => (string) Str::uuid(),
        ]);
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
        $proof = $this->storePngEvidence($this->chapterId, $this->financeId, 'refund_execution_proof', $res->id);
        $body = ['expected_version' => 2, 'disbursement_source' => 'booth_cash', 'disbursement_channel' => 'cash', 'booth_id' => $booth->id, 'disbursed_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'), 'refund_execution_proof' => $proof];

        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM booths WHERE id = ? FOR UPDATE',
            [$booth->id],
            [
                $this->job($this->financeId, "/api/v1/chapters/{$this->chapterId}/financial-resolutions/{$res->id}/execute", $body),
                $this->job($this->secondFinanceId, "/api/v1/chapters/{$this->chapterId}/financial-resolutions/{$res->id}/execute", $body),
            ],
        );
        $this->assertSame(2, $waiters, json_encode($results));

        $statuses = collect($results)->pluck('status')->sort()->values()->all();
        $this->assertSame([200, 409], $statuses);
        $this->assertSame('executed', $res->fresh()->status);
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
        $srcLineId = (string) Str::uuid();
        $adj = Adj::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'adj_kind' => 'claim_even_exchange',
            'reference_number' => 'CEBADJ-2026-000011', 'status' => 'posted_pending_followup', 'version' => 6, 'material_version' => 1,
            'prepared_by' => $this->salesOfficerId, 'affected_custodian_user_ids_json' => [],
            'source_json' => ['source_track' => 'track2', 'booth_id' => (string) Str::uuid(), 'booth_sale_id' => (string) Str::uuid()],
            'lines_json' => [['source_line_id' => $srcLineId, 'claimed_quantity' => '1']],
            'reason' => 'Handover race', 'movement_ids_json' => [],
            'followups_json' => ['replacement_pending' => true, 'quarantine_pending' => false, 'financial_pending' => false, 'supplier_pending' => false],
            'replacement_entitlement_json' => [['source_line_id' => $srcLineId, 'variant_id' => $this->variantId, 'quantity' => '1', 'unit_value_php' => '50.00']],
        ]);
        $handoverId = (string) Str::uuid();
        $ackId = (string) Str::uuid();
        $material = ['adj_id' => $adj->id, 'adj_reference' => $adj->reference_number, 'recipient_id' => (string) Str::uuid(), 'adj_material_version' => 1, 'lines' => [['source_line_id' => $srcLineId, 'variant_id' => $this->variantId, 'stock_lot_id' => $lot->id, 'basis_segment_id' => $lot->basis_segment_id, 'offset_quantity' => '0', 'quantity' => '1', 'unit_value_php' => '50.00']]];
        $snapshot = ['target' => ['purpose' => 'adj_replacement_acknowledgment', 'record_id' => $handoverId], 'material_version' => 1, 'sha256' => CanonicalJson::sha256($material)];
        $bytes = $this->storePngEvidence($this->chapterId, $this->dispatchId, 'adj_replacement_acknowledgment', $handoverId);
        AdjReplacementHandover::create([
            'id' => $handoverId, 'chapter_id' => $this->chapterId, 'adj_id' => $adj->id, 'status' => 'matched',
            'material_json' => $material, 'snapshot_json' => $snapshot, 'mode' => 'canvas_signature',
            'acknowledgment_json' => ['acknowledgment_id' => $ackId, 'matched_by' => $this->dispatchId, 'matched_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'), 'recipient_id' => $material['recipient_id'], 'acknowledged_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'), 'snapshot' => $snapshot, 'bytes' => $bytes],
            'evidence_version_id' => $bytes['version_id'], 'movement_ids_json' => [],
        ]);
        $body = ['expected_version' => 6, 'handover_id' => $handoverId, 'acknowledgment_id' => $ackId];

        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM adjs WHERE id = ? FOR UPDATE',
            [$adj->id],
            [
                $this->job($this->dispatchId, "/api/v1/chapters/{$this->chapterId}/adjs/{$adj->id}/replacement-handover/post", $body),
                $this->job($this->inventoryId, "/api/v1/chapters/{$this->chapterId}/adjs/{$adj->id}/replacement-handover/post", $body),
            ],
        );
        $this->assertSame(2, $waiters, json_encode($results));

        $statuses = collect($results)->pluck('status')->sort()->values()->all();
        $this->assertSame([200, 409], $statuses);
        $this->assertSame('0.000000', (string) $lot->fresh()->quantity_on_hand);
    }

    public function test_booth_cash_refund_vs_close_booth_has_zero_deadlocks(): void
    {
        $booth = Booth::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'event_id' => $this->eventId,
            'reference' => 'CEBBTH-RACE3', 'name' => 'Booth Close Race', 'location_id' => $this->boothLocationId,
            'status' => 'closing_in_progress', 'version' => 1, 'material_version' => 1, 'prepared_by' => $this->custodianId,
            'custodian_id' => $this->custodianId, 'cashier_id' => $this->salesOfficerId,
            'opens_at' => now('UTC')->subHour(), 'closes_at' => now('UTC')->addHours(4),
            'authorized_float_php' => '0.00', 'remittance_due_at' => now('UTC')->addHours(5), 'prices_json' => [],
        ]);
        $sale = BoothSale::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'booth_id' => $booth->id, 'event_id' => $this->eventId,
            'entry_mode' => 'live', 'recorded_by' => $this->salesOfficerId, 'original_sold_at' => now('UTC')->subMinutes(30), 'entered_at' => now('UTC'),
            'receipt_reference' => 'CEBOR-RACE3', 'electronic_or_issued' => true,
            'payment_json' => ['channel' => 'cash', 'amount_php' => '500.00', 'verified' => true], 'total_php' => '500.00',
            'inventory_posting_id' => (string) Str::uuid(),
        ]);
        $adj = Adj::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'booth_id' => $booth->id,
            'source_track' => 'track2', 'source_record_id' => $sale->id, 'adj_kind' => 'claim_return_refund',
            'reference_number' => 'CEBADJ-2026-000012', 'status' => 'posted_pending_followup', 'version' => 5, 'material_version' => 1,
            'prepared_by' => $this->salesOfficerId, 'affected_custodian_user_ids_json' => [],
            'source_json' => ['source_track' => 'track2', 'booth_id' => $booth->id, 'booth_sale_id' => $sale->id],
            'lines_json' => [], 'reason' => 'Refund vs close', 'movement_ids_json' => [],
            'followups_json' => ['replacement_pending' => false, 'quarantine_pending' => false, 'financial_pending' => true, 'supplier_pending' => false],
            'refundable_php' => '500.00',
        ]);
        $res = FinancialResolution::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'version' => 2, 'material_version' => 1,
            'source_kind' => 'adj', 'adj_id' => $adj->id, 'booth_id' => $booth->id, 'resolution_mode' => 'refund_disbursement',
            'amount_php' => '500.00', 'reason' => 'Refund 500', 'status' => 'approved_pending_execution',
            'prepared_by' => $this->financeId, 'approved_by' => $this->secondFinanceId, 'approved_at' => now('UTC'),
        ]);
        $proof = $this->storePngEvidence($this->chapterId, $this->financeId, 'refund_execution_proof', $res->id);

        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM booths WHERE id = ? FOR UPDATE',
            [$booth->id],
            [
                $this->job($this->financeId, "/api/v1/chapters/{$this->chapterId}/financial-resolutions/{$res->id}/execute", ['expected_version' => 2, 'disbursement_source' => 'booth_cash', 'disbursement_channel' => 'cash', 'booth_id' => $booth->id, 'disbursed_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'), 'refund_execution_proof' => $proof]),
                $this->job($this->headId, "/api/v1/chapters/{$this->chapterId}/booths/{$booth->id}/close", ['expected_version' => 1]),
            ],
        );
        $this->assertSame(2, $waiters, json_encode($results));

        foreach ($results as $r) {
            $this->assertNotSame(500, $r['status']);
        }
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
