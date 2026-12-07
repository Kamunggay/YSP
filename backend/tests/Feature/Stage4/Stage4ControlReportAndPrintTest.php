<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4;

use App\Models\Adj;
use App\Models\AdjApproval;
use App\Models\AuditLog;
use App\Models\Booth;
use App\Models\BoothCount;
use App\Models\BoothCountLine;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\Donation;
use App\Models\DonationLine;
use App\Models\DonationRestrictionResolution;
use App\Models\DutyGrant;
use App\Models\InventoryLot;
use App\Models\OpeningCount;
use App\Models\OpeningCountLine;
use App\Models\PolicyRecord;
use App\Models\ReceivingHold;
use App\Models\ReceivingReport;
use App\Models\ReceivingReportLine;
use App\Models\Stage2RecordHistory;
use App\Models\SupplierFollowup;
use App\Models\User;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\PrintableHtmlResponse;
use App\Services\Stage4\DatabaseStage4HistoryDataSource;
use App\Services\Stage4\Stage4HistoryDataSourceInterface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage4ControlReportAndPrintTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    /** @var array<string, mixed>|null */
    private static ?array $stage4Schemas = null;

    public function test_live_stage4_control_report_matches_openapi_and_filters_stage2_and_stage4_consistently(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07T02:00:00Z'));

        $chapter = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'CTL-4B', 'name' => '<script>alert("xss")</script> Cebu Control', 'status' => 'live', 'version' => 1]);
        $foreignChapter = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'CTL-FOR', 'name' => 'Foreign', 'status' => 'live', 'version' => 1]);

        $unitKit = CatalogueUnit::create(['chapter_id' => $chapter->id, 'code' => 'KIT', 'name' => 'Kit', 'quantity_kind' => 'counted', 'quantity_scale' => 0]);
        $unitBox = CatalogueUnit::create(['chapter_id' => $chapter->id, 'code' => 'BOX', 'name' => 'Box', 'quantity_kind' => 'counted', 'quantity_scale' => 0]);
        $itemA = CatalogueItem::create(['chapter_id' => $chapter->id, 'unit_id' => $unitKit->id, 'code' => 'MED-KIT', 'name' => 'Medical Kit']);
        $itemB = CatalogueItem::create(['chapter_id' => $chapter->id, 'unit_id' => $unitBox->id, 'code' => 'FOOD-BOX', 'name' => 'Food Box']);
        $variantA = CatalogueVariant::create(['chapter_id' => $chapter->id, 'item_id' => $itemA->id, 'unit_id' => $unitKit->id, 'code' => 'MED-KIT-1', 'label' => 'Medical Kit 1', 'quantity_scale' => 0]);
        $variantB = CatalogueVariant::create(['chapter_id' => $chapter->id, 'item_id' => $itemB->id, 'unit_id' => $unitBox->id, 'code' => 'FOOD-BOX-1', 'label' => 'Food Box 1', 'quantity_scale' => 0]);

        $locStockroom = CatalogueLocation::create(['chapter_id' => $chapter->id, 'code' => 'STK-MAIN', 'name' => 'Main Stockroom', 'kind' => 'stockroom']);
        $locBooth = CatalogueLocation::create(['chapter_id' => $chapter->id, 'code' => 'BTH-MAIN', 'name' => 'Plaza Booth', 'kind' => 'booth']);
        $foreignLocation = CatalogueLocation::create(['chapter_id' => $foreignChapter->id, 'code' => 'FOR-STK', 'name' => 'Foreign Stockroom', 'kind' => 'stockroom']);

        $inventoryOfficer = $this->seedUser($chapter->id, 'ctl-inv@ysp.invalid', 'Inventory Officer', ['INVENTORY']);
        $headFinanceOfficer = $this->seedUser($chapter->id, 'ctl-overlap@ysp.invalid', 'Overlap Officer', ['CHAPTER_HEAD', 'FINANCE']);
        $coApprover = $this->seedUser($chapter->id, 'ctl-co@ysp.invalid', 'Independent Co-Approver', ['INDEPENDENT_REVIEWER']);
        $custodian = $this->seedUser($chapter->id, 'ctl-cust@ysp.invalid', 'Booth Custodian', ['BOOTH_CUSTODIAN']);
        $cashier = $this->seedUser($chapter->id, 'ctl-cash@ysp.invalid', 'Booth Cashier', ['BOOTH_CASHIER']);

        $this->seedAdjPolicy($chapter->id, $headFinanceOfficer->id);

        // Stage 2: Donation restriction (uninterpreted on itemA at locStockroom) + bounded resolution + overdue hold + audit history
        $daPolicyId = (string) Str::uuid();
        $unrestricted = [
            'state' => 'uninterpreted',
            'allowed_uses' => ['internal_use'],
            'event_ids' => [],
            'requesting_unit_ids' => [],
            'effective_from' => null,
            'effective_until' => null,
            'interpretation_id' => null,
            'source_condition_reference' => 'For medical outreach only',
        ];
        $bounded = [
            'state' => 'bounded',
            'allowed_uses' => ['internal_use', 'booth_custody'],
            'event_ids' => [],
            'requesting_unit_ids' => [],
            'effective_from' => null,
            'effective_until' => null,
            'interpretation_id' => (string) Str::uuid(),
            'source_condition_reference' => 'Bounded relief pack',
        ];

        $da = Donation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'status' => 'received',
            'reference' => 'CEB-DA-2026-0001',
            'prepared_by' => $inventoryOfficer->id,
            'donor_name' => 'Donor Alpha',
            'valuation_policy_id' => $daPolicyId,
            'valuation_policy_version' => 1,
            'valuation_policy' => ['mode' => 'declared'],
            'pledged_total_value_php' => '1500.00',
            'acknowledgment' => ['committed_at' => '2026-12-03T01:00:00.000000Z'],
            'created_at' => '2026-12-05T16:30:00.000000Z', // 2026-12-06 00:30 Asia/Manila
            'updated_at' => '2026-12-05T16:30:00.000000Z',
        ]);
        $daLineA = DonationLine::create([
            'id' => (string) Str::uuid(),
            'da_id' => $da->id,
            'line_number' => 1,
            'variant_id' => $variantA->id,
            'unit_id' => $unitKit->id,
            'quantity_scale' => 0,
            'pledged_quantity' => '10',
            'received_quantity' => '10',
            'closed_short_quantity' => '0',
            'outstanding_quantity' => '0',
            'unit_value_php' => '100.00',
            'pledged_value_php' => '1000.00',
            'valuation_kind' => 'declared',
            'valuation_basis' => 'Donor receipt',
            'initial_restrictions' => $unrestricted,
            'restrictions' => $unrestricted,
        ]);
        $daLineB = DonationLine::create([
            'id' => (string) Str::uuid(),
            'da_id' => $da->id,
            'line_number' => 2,
            'variant_id' => $variantB->id,
            'unit_id' => $unitBox->id,
            'quantity_scale' => 0,
            'pledged_quantity' => '5',
            'received_quantity' => '5',
            'closed_short_quantity' => '0',
            'outstanding_quantity' => '0',
            'unit_value_php' => '100.00',
            'pledged_value_php' => '500.00',
            'valuation_kind' => 'declared',
            'valuation_basis' => 'Donor receipt',
            'initial_restrictions' => $unrestricted,
            'restrictions' => $bounded,
        ]);
        $daRm = ReceivingReport::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'status' => 'posted',
            'rm_reference' => 'CEB-RM-2026-0001',
            'source_kind' => 'da',
            'source_id' => $da->id,
            'source_reference' => $da->reference,
            'source_material_version' => 1,
            'location_id' => $locStockroom->id,
            'prepared_by' => $inventoryOfficer->id,
            'posted_at' => '2026-12-05T17:00:00.000000Z',
        ]);
        ReceivingReportLine::create([
            'id' => (string) Str::uuid(),
            'rm_id' => $daRm->id,
            'source_line_id' => $daLineA->id,
            'line_number' => 1,
            'variant_id' => $variantA->id,
            'unit_id' => $unitKit->id,
            'quantity_scale' => 0,
            'delivered_quantity' => '10',
            'accepted_quantity' => '10',
            'accepted_value_php' => '1000.00',
        ]);
        DonationRestrictionResolution::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'da_id' => $da->id,
            'da_line_id' => $daLineB->id,
            'resolution_kind' => 'apply',
            'previous_restrictions' => $unrestricted,
            'restrictions' => $bounded,
            'updated_lot_ids' => [],
            'binding' => ['evidence_id' => (string) Str::uuid()],
            'snapshot' => ['sha256' => str_repeat('a', 64)],
            'actor_id' => $headFinanceOfficer->id,
            'reason' => 'Applied chapter head interpretation',
            'signed_at' => '2026-12-06T01:00:00.000000Z',
            'committed_at' => '2026-12-06T01:05:00.000000Z',
        ]);
        ReceivingHold::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'status' => 'held',
            'arrived_at' => '2026-12-05T18:00:00.000000Z',
            'holding_location_id' => $locStockroom->id,
            'carrier_or_sender_name' => 'Courier',
            'sender_kind' => 'carrier',
            'hold_reason' => 'Unmatched parcel',
            'items' => [['variant_id' => $variantB->id]],
            'recorded_by' => $inventoryOfficer->id,
        ]);
        Stage2RecordHistory::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'record_kind' => 'receiving_report',
            'record_id' => $daRm->id,
            'sequence_no' => 1,
            'version' => 1,
            'material_version' => 1,
            'is_version_snapshot' => true,
            'event_type' => 'postReceivingReport',
            'actor_user_id' => $inventoryOfficer->id,
            'reason' => 'Posted DA receipt',
            'snapshot_json' => ['status' => 'posted', 'rm_reference' => $daRm->rm_reference, 'location_id' => $locStockroom->id, 'lines' => [['variant_id' => $variantA->id]]],
            'recorded_at' => '2026-12-05T17:00:00.000000Z',
        ]);

        // Stage 4 PR #60 Booth + BoothCount + ADJ (GOV-06 overlap + co-approver) + Quarantine Lot + SupplierFollowup + Locked IPC
        $booth = Booth::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'event_id' => (string) Str::uuid(),
            'reference' => 'CEB-BTH-2026-0001',
            'name' => 'Control Booth',
            'location_id' => $locBooth->id,
            'status' => 'closing_in_progress',
            'version' => 3,
            'material_version' => 1,
            'prepared_by' => $custodian->id,
            'custodian_id' => $custodian->id,
            'cashier_id' => $cashier->id,
            'opens_at' => '2026-12-05T01:00:00.000000Z',
            'closes_at' => '2026-12-05T09:00:00.000000Z',
            'authorized_float_php' => '1000.00',
            'remittance_due_at' => '2026-12-05T12:00:00.000000Z',
            'prices_json' => [['variant_id' => $variantA->id, 'price_php' => '100.00']],
        ]);

        $boothCount = BoothCount::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'booth_id' => $booth->id,
            'counted_at' => '2026-12-06T02:00:00.000000Z',
            'recorded_by' => $coApprover->id,
            'version' => 1,
            'material_version' => 1,
            'lines_json' => [
                [
                    'variant_id' => $variantA->id,
                    'usable_quantity' => '8',
                    'damaged_quantity' => '1',
                    'unexplained_quantity' => '1',
                    'condition' => '<b>1 damaged</b> <script>bad()</script>',
                    'expected_quantity' => '10',
                    'damage_adj_id' => null,
                    'variance_adj_id' => null,
                ],
                [
                    'variant_id' => $variantB->id,
                    'usable_quantity' => '5',
                    'damaged_quantity' => '0',
                    'unexplained_quantity' => '0',
                    'condition' => 'All intact',
                    'expected_quantity' => '5',
                    'damage_adj_id' => null,
                    'variance_adj_id' => null,
                ],
            ],
            'evidence_json' => ['evidence_id' => (string) Str::uuid(), 'version_id' => (string) Str::uuid(), 'attachments' => []],
            'snapshot_json' => ['sha256' => str_repeat('b', 64)],
            'evidence_confirmation_id' => (string) Str::uuid(),
            'evidence_version_id' => (string) Str::uuid(),
        ]);
        $countLineA = BoothCountLine::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'booth_count_id' => $boothCount->id,
            'variant_id' => $variantA->id,
            'expected_quantity' => '10',
            'usable_quantity' => '8',
            'damaged_quantity' => '1',
            'unexplained_quantity' => '1',
            'condition' => '1 damaged',
        ]);

        $quarantineLot = InventoryLot::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'variant_id' => $variantA->id,
            'unit_id' => $unitKit->id,
            'location_id' => $locBooth->id,
            'condition' => 'DAMAGED',
            'custody' => 'BOOTH',
            'quantity_on_hand' => '1',
            'original_quantity' => '1',
        ]);

        $adjOpen = Adj::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'booth_id' => $booth->id,
            'booth_closing_count_id' => $boothCount->id,
            'adj_kind' => 'booth_count_variance',
            'reference_number' => 'CEB-ADJ-2026-0001',
            'status' => 'pending_second_approval',
            'version' => 4,
            'material_version' => 2,
            'prepared_by' => $custodian->id,
            'affected_custodian_user_ids_json' => [$custodian->id, $cashier->id],
            'source_json' => ['booth_id' => $booth->id, 'booth_closing_count_id' => $boothCount->id],
            'lines_json' => [[
                'source_line_id' => $countLineA->id,
                'variant_id' => $variantA->id,
                'stock_lot_id' => $quarantineLot->id,
                'expected_quantity' => '10',
                'counted_quantity' => '9',
            ]],
            'reason' => '<script>adj()</script> Variance at Plaza Booth',
            'recount_json' => ['actor' => ['user_id' => $coApprover->id, 'display_name' => 'Independent Co-Approver'], 'material_version' => 2],
            'movement_ids_json' => [],
            'followups_json' => ['replacement_pending' => false, 'quarantine_pending' => true, 'financial_pending' => false, 'supplier_pending' => true, '_damage_hold_id' => (string) Str::uuid()],
            'created_at' => '2026-12-06T02:30:00.000000Z',
            'updated_at' => '2026-12-06T03:00:00.000000Z',
        ]);

        // PR #60 adj_approvals uses actor_user_id: include prior material_version=1 + current material_version=2 GOV-06 overlap + independent co-approver
        AdjApproval::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'adj_id' => $adjOpen->id,
            'material_version' => 1,
            'slot' => 'chapter_head',
            'actor_user_id' => $headFinanceOfficer->id,
            'duty' => 'CHAPTER_HEAD',
            'reason' => 'Initial v1 head signoff',
            'approved_at' => '2026-12-06T02:35:00.000000Z',
        ]);
        AdjApproval::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'adj_id' => $adjOpen->id,
            'material_version' => 2,
            'slot' => 'chapter_head',
            'actor_user_id' => $headFinanceOfficer->id,
            'duty' => 'CHAPTER_HEAD',
            'reason' => 'Head slot on v2',
            'approved_at' => '2026-12-06T02:45:00.000000Z',
        ]);
        AdjApproval::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'adj_id' => $adjOpen->id,
            'material_version' => 2,
            'slot' => 'finance',
            'actor_user_id' => $headFinanceOfficer->id,
            'duty' => 'FINANCE',
            'reason' => 'Finance overlap slot on v2',
            'approved_at' => '2026-12-06T02:50:00.000000Z',
        ]);
        AdjApproval::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'adj_id' => $adjOpen->id,
            'material_version' => 2,
            'slot' => 'independent_co_approver',
            'actor_user_id' => $coApprover->id,
            'duty' => 'INDEPENDENT_REVIEWER',
            'reason' => 'Independent fallback co-approval',
            'approved_at' => '2026-12-06T02:55:00.000000Z',
        ]);

        // Resolved ADJ on variantB at stockroom (for status=resolved & item/location filtering)
        $adjResolved = Adj::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'booth_id' => null,
            'adj_kind' => 'stockroom_count_variance',
            'reference_number' => 'CEB-ADJ-2026-0002',
            'status' => 'resolved',
            'version' => 2,
            'material_version' => 1,
            'prepared_by' => $inventoryOfficer->id,
            'affected_custodian_user_ids_json' => [],
            'source_json' => ['ipc_id' => (string) Str::uuid()],
            'lines_json' => [[
                'source_line_id' => (string) Str::uuid(),
                'variant_id' => $variantB->id,
                'stock_lot_id' => null,
                'expected_quantity' => '5',
                'counted_quantity' => '5',
            ]],
            'reason' => 'Resolved stockroom variance',
            'movement_ids_json' => [],
            'followups_json' => ['replacement_pending' => false, 'quarantine_pending' => false, 'financial_pending' => false, 'supplier_pending' => false],
            'posted_at' => '2026-12-06T03:30:00.000000Z',
            'updated_at' => '2026-12-06T03:30:00.000000Z',
        ]);

        $followupOpen = SupplierFollowup::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'kind' => 'defective_return_claim',
            'adj_id' => $adjOpen->id,
            'quarantine_lot_id' => $quarantineLot->id,
            'status' => 'supplier_contacted',
            'reason' => 'Return damaged kit to supplier',
            'prepared_by' => $inventoryOfficer->id,
            'last_contact' => '<img src=x onerror=alert(1)> Called supplier hotline',
            'updated_at' => '2026-12-06T04:00:00.000000Z',
        ]);

        // Locked IPC with both variantA@locStockroom and variantB@locBooth
        $ipcLineA = (string) Str::uuid();
        $ipcLineB = (string) Str::uuid();
        $ipc = OpeningCount::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'ipc_number' => 'CEB-IPC-2026-0001',
            'status' => 'POSTED',
            'revision' => 2,
            'material_version' => 1,
            'created_by' => $inventoryOfficer->id,
            'authorized_head_by' => $headFinanceOfficer->id,
            'authorized_finance_by' => $headFinanceOfficer->id,
            'authorized_at' => '2026-12-05T17:15:00.000000Z', // 2026-12-06 01:15 Asia/Manila
            'material_json' => [
                'lines' => [
                    ['line_id' => $ipcLineA, 'variant_id' => $variantA->id, 'historical_variant_label' => 'Medical Kit 1', 'location_id' => $locStockroom->id, 'unit' => 'KIT'],
                    ['line_id' => $ipcLineB, 'variant_id' => $variantB->id, 'historical_variant_label' => 'Food Box 1', 'location_id' => $locBooth->id, 'unit' => 'BOX'],
                ],
            ],
            'counts_json' => [[
                'actor_id' => $custodian->id,
                'material_version' => 1,
                'counted_at' => '2026-12-05T17:10:00.000000Z',
                'completed' => true,
                'signed_at' => '2026-12-05T17:12:00.000000Z',
                'entries' => [
                    ['ipc_line_id' => $ipcLineA, 'quantity' => '10', 'condition' => 'usable', 'notes' => 'Counted OK'],
                    ['ipc_line_id' => $ipcLineB, 'quantity' => '5', 'condition' => 'usable', 'notes' => null],
                ],
            ]],
        ]);
        OpeningCountLine::create([
            'id' => $ipcLineA,
            'ipc_id' => $ipc->id,
            'variant_id' => $variantA->id,
            'unit_id' => $unitKit->id,
            'location_id' => $locStockroom->id,
            'lot_code' => 'IPC-KIT-1',
            'condition' => 'usable',
            'counted_quantity' => '10',
            'counter_user_id' => $custodian->id,
        ]);

        // Out-of-period data on 2026-12-05 Asia/Manila (must be excluded from 2026-12-06..2026-12-06)
        Adj::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'adj_kind' => 'stockroom_count_variance',
            'reference_number' => 'CEB-ADJ-2026-OLD',
            'status' => 'resolved',
            'version' => 1,
            'material_version' => 1,
            'prepared_by' => $inventoryOfficer->id,
            'affected_custodian_user_ids_json' => [],
            'source_json' => [],
            'lines_json' => [],
            'reason' => 'Yesterday Manila date',
            'movement_ids_json' => [],
            'followups_json' => [],
            'created_at' => '2026-12-05T15:59:59.000000Z', // 2026-12-05 23:59:59 Asia/Manila
            'updated_at' => '2026-12-05T15:59:59.000000Z',
        ]);

        $this->asBrowserOfficer($inventoryOfficer->id);
        $base = "/api/v1/chapters/{$chapter->id}/reports/control";
        $period = 'date_from=2026-12-06&date_to=2026-12-06';

        // 1. Full Stage 4 ControlReportResponse OpenAPI verification on live PR #60 rows
        $res = $this->get("$base?$period")->assertOk()->assertHeader('Cache-Control', 'no-store');
        $payload = $res->json();
        $this->assertControlReportMatchesOpenApi($payload);
        $this->assertSame('Asia/Manila', $payload['business_timezone']);
        $this->assertCount(2, $payload['adjs']);
        $this->assertCount(4, $payload['gov06_approvals']);
        $this->assertSame(
            ['chapter_head', 'chapter_head', 'finance', 'independent_co_approver'],
            array_column($payload['gov06_approvals'], 'slot'),
        );
        $this->assertSame($headFinanceOfficer->id, $payload['gov06_approvals'][1]['actor_id']);
        $this->assertSame($coApprover->id, $payload['gov06_approvals'][3]['actor_id']);
        $this->assertCount(1, $payload['physical_counts']);
        $this->assertCount(1, $payload['supplier_followups']);
        $this->assertSame($followupOpen->id, $payload['supplier_followups'][0]['id']);
        $this->assertCount(1, $payload['ipc_count_history']);
        $expectedUnits = [
            ['variant_id' => $variantA->id, 'unit' => 'KIT'],
            ['variant_id' => $variantB->id, 'unit' => 'BOX'],
        ];
        usort($expectedUnits, fn (array $a, array $b): int => strcmp($a['variant_id'], $b['variant_id']));
        $this->assertSame($expectedUnits, $payload['stock_units']);

        // 2. Filters apply consistently across Stage 2 & Stage 4 sections
        $byVariantA = $this->get("$base?$period&item_id={$itemA->id}&variant_id={$variantA->id}")->assertOk()->json();
        $this->assertControlReportMatchesOpenApi($byVariantA);
        $this->assertCount(1, $byVariantA['donation_restrictions']);
        $this->assertCount(0, $byVariantA['restriction_resolutions']);
        $this->assertCount(1, $byVariantA['adjs']);
        $this->assertSame($adjOpen->id, $byVariantA['adjs'][0]['id']);
        $this->assertCount(4, $byVariantA['gov06_approvals']);
        $this->assertCount(1, $byVariantA['physical_counts']);
        $this->assertCount(1, $byVariantA['physical_counts'][0]['lines']);
        $this->assertCount(1, $byVariantA['supplier_followups']);
        $this->assertCount(1, $byVariantA['ipc_count_history'][0]['lines']);
        $this->assertCount(1, $byVariantA['ipc_count_history'][0]['counts'][0]['entries']);

        $byBoothLoc = $this->get("$base?$period&location_id={$locBooth->id}")->assertOk()->json();
        $this->assertControlReportMatchesOpenApi($byBoothLoc);
        $this->assertCount(0, $byBoothLoc['donation_restrictions']);
        $this->assertCount(1, $byBoothLoc['adjs']);
        $this->assertSame($adjOpen->id, $byBoothLoc['adjs'][0]['id']);
        $this->assertCount(1, $byBoothLoc['physical_counts']);
        $this->assertCount(1, $byBoothLoc['supplier_followups']);
        $this->assertCount(1, $byBoothLoc['ipc_count_history'][0]['lines']);
        $this->assertSame($locBooth->id, $byBoothLoc['ipc_count_history'][0]['lines'][0]['location_id']);

        $byResolved = $this->get("$base?$period&status=resolved")->assertOk()->json();
        $this->assertControlReportMatchesOpenApi($byResolved);
        $this->assertCount(2, $byResolved['donation_restrictions']);
        $this->assertCount(1, $byResolved['restriction_resolutions']);
        $this->assertCount(1, $byResolved['adjs']);
        $this->assertSame($adjResolved->id, $byResolved['adjs'][0]['id']);
        $this->assertCount(0, $byResolved['physical_counts']);
        $this->assertCount(0, $byResolved['supplier_followups']);
        $this->assertCount(1, $byResolved['ipc_count_history']);

        $byHoldOpen = $this->get("$base?$period&status=hold_open")->assertOk()->json();
        $this->assertControlReportMatchesOpenApi($byHoldOpen);
        $this->assertCount(1, $byHoldOpen['overdue_exceptions']);
        $this->assertSame([$adjOpen->id], array_column($byHoldOpen['adjs'], 'id'));

        $byDiscrepancyOpen = $this->get("$base?$period&status=discrepancy_open")->assertOk()->json();
        $this->assertControlReportMatchesOpenApi($byDiscrepancyOpen);
        $this->assertSame([$adjOpen->id], array_column($byDiscrepancyOpen['adjs'], 'id'));
        $this->assertCount(1, $byDiscrepancyOpen['physical_counts']);
        $this->assertCount(1, $byDiscrepancyOpen['supplier_followups']);

        // 3. Selector validation & uniform 404
        $this->get("$base?$period&item_id={$itemA->id}&variant_id={$variantB->id}")
            ->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->get("$base?$period&item_id={$itemA->id}&item_id={$itemA->id}")
            ->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        foreach ([
            "item_id={$foreignLocation->id}",
            "variant_id={$foreignLocation->id}",
            "location_id={$foreignLocation->id}",
        ] as $foreignSelector) {
            $this->get("$base?$period&$foreignSelector")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        }

        // 4. Lockstep cursor pagination & snapshot staleness on Stage 4 mutation
        $page1 = $this->get("$base?$period&limit=1")->assertOk()
            ->assertJsonCount(1, 'adjs')
            ->assertJsonCount(1, 'gov06_approvals');
        $this->assertControlReportMatchesOpenApi($page1->json());
        $cursor = $page1->json('page.next_cursor');
        $this->assertIsString($cursor);
        $page2 = $this->get("$base?$period&limit=1&cursor=".rawurlencode($cursor))->assertOk()
            ->assertJsonCount(1, 'adjs')
            ->assertJsonCount(1, 'gov06_approvals');
        $this->assertControlReportMatchesOpenApi($page2->json());
        $this->assertNotSame($page1->json('adjs.0.id'), $page2->json('adjs.0.id'));

        $followupOpen->update(['last_contact' => 'Updated supplier note', 'version' => 2]);
        $this->get("$base?$period&limit=1&cursor=".rawurlencode($cursor))
            ->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');

        // 5. Printable HTML endpoint shares headers, escaping, labels, filters, and RPT-07 absence
        $print = $this->get("$base/print?$period&item_id={$itemA->id}&variant_id={$variantA->id}&status=discrepancy_open")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertHeader('Content-Security-Policy', PrintableHtmlResponse::PRINT_CSP)
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('text/html', (string) $print->headers->get('Content-Type'));
        $html = $print->getContent();
        $this->assertIsString($html);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', strtolower($html));
        $this->assertStringContainsString('Asia/Manila', $html);
        $this->assertStringContainsString('Philippine Peso (PHP)', $html);
        $this->assertStringContainsString('KIT', $html);
        $this->assertStringContainsString('Generated at', $html);
        $this->assertStringContainsString('independent_co_approver', $html);
        $this->assertStringContainsString('status=discrepancy_open', $html);
        $this->assertStringContainsString($variantA->id, $html);

        $this->get("$base/print?$period&limit=10")->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->get("$base/print?$period&format=pdf")->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->get("$base/print?$period&format=csv")->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $this->assertStringNotContainsString('reports/control.pdf', $uri);
            $this->assertStringNotContainsString('reports/control.csv', $uri);
        }
    }

    public function test_control_report_and_print_project_quarantine_dispositions_without_raw_urls_or_signature_images(): void
    {
        $chapter = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'CTL-DISP', 'name' => 'Disposition Chapter', 'status' => 'live', 'version' => 1]);
        $unit = CatalogueUnit::create(['chapter_id' => $chapter->id, 'code' => 'PCS', 'name' => 'Pieces', 'quantity_kind' => 'counted', 'quantity_scale' => 0]);
        $item = CatalogueItem::create(['chapter_id' => $chapter->id, 'unit_id' => $unit->id, 'code' => 'ITEM-D', 'name' => 'Item D']);
        $variant = CatalogueVariant::create(['chapter_id' => $chapter->id, 'item_id' => $item->id, 'unit_id' => $unit->id, 'code' => 'ITEM-D-1', 'label' => 'Item D1', 'quantity_scale' => 0]);
        $loc = CatalogueLocation::create(['chapter_id' => $chapter->id, 'code' => 'LOC-D', 'name' => 'Location D', 'kind' => 'stockroom']);
        $officer = $this->seedUser($chapter->id, 'ctl-disp@ysp.invalid', 'Disp Officer', ['INVENTORY', 'CHAPTER_HEAD']);
        $lot = InventoryLot::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'variant_id' => $variant->id,
            'unit_id' => $unit->id,
            'location_id' => $loc->id,
            'condition' => 'QUARANTINED',
            'custody' => 'STOCKROOM',
            'quantity_on_hand' => '2',
            'original_quantity' => '2',
        ]);

        $adjId = (string) Str::uuid();
        $dispEvidenceId = (string) Str::uuid();
        $fakeSource = new class($adjId, $officer->id, $lot->id, $dispEvidenceId) implements Stage4HistoryDataSourceInterface
        {
            public function __construct(
                private string $adjId,
                private string $officerId,
                private string $lotId,
                private string $dispEvidenceId,
            ) {}

            public function adjs(string $chapterId, bool $lock = false): array
            {
                $sha = str_repeat('e', 64);

                return [[
                    'id' => $this->adjId,
                    'adj_kind' => 'claim_defective_replacement',
                    'reference_number' => 'CEB-ADJ-2026-0099',
                    'status' => 'resolved',
                    'reason' => 'Quarantine return completed',
                    'prepared_by' => $this->officerId,
                    'affected_custodian_user_ids' => [],
                    'material_version' => 1,
                    'posted_at' => '2026-12-06T03:00:00.000000Z',
                    'updated_at' => '2026-12-06T04:00:00.000000Z',
                    'quarantine_dispositions' => [[
                        'id' => (string) Str::uuid(),
                        'stock_lot_id' => $this->lotId,
                        'quantity' => '2',
                        'disposition' => 'returned_to_supplier',
                        'reason' => 'Supplier accepted defective return',
                        'evidence' => [
                            'snapshot' => [
                                'target' => ['purpose' => 'adj_quarantine_disposition', 'record_id' => $this->adjId],
                                'material_version' => 1,
                                'sha256' => $sha,
                            ],
                            'bytes' => [
                                'evidence_id' => $this->dispEvidenceId,
                                'version_id' => (string) Str::uuid(),
                                'attachments' => [[
                                    'attachment_id' => (string) Str::uuid(),
                                    'sha256' => $sha,
                                ]],
                            ],
                        ],
                        'authorized_by' => ['user_id' => $this->officerId, 'display_name' => 'Disp Officer'],
                        'authorized_at' => '2026-12-06T04:00:00.000000Z',
                        'movement_id' => (string) Str::uuid(),
                    ]],
                ]];
            }

            public function adjHistories(string $chapterId, ?string $adjId = null, bool $lock = false): array
            {
                return [];
            }

            public function adjApprovals(string $chapterId, ?string $adjId = null, bool $lock = false): array
            {
                return [];
            }

            public function financialResolutions(string $chapterId, bool $lock = false): array
            {
                return [];
            }

            public function supplierFollowups(string $chapterId, bool $lock = false): array
            {
                return [];
            }

            public function boothCounts(string $chapterId, bool $lock = false): array
            {
                return [[
                    'id' => (string) Str::uuid(),
                    'booth_id' => (string) Str::uuid(),
                    'created_at' => '2026-12-06T03:30:00.000000Z',
                    'recorded_by' => $this->officerId,
                    'lines' => [[
                        'variant_id' => '00000000-0000-4000-8000-000000000001',
                        'usable_quantity' => '1',
                        'damaged_quantity' => '0',
                        'unexplained_quantity' => '0',
                        'condition' => 'Intact',
                        'expected_quantity' => '1',
                        'damage_adj_id' => null,
                        'variance_adj_id' => null,
                    ]],
                ]];
            }
        };

        $this->instance(Stage4HistoryDataSourceInterface::class, $fakeSource);
        $this->asBrowserOfficer($officer->id);
        $base = "/api/v1/chapters/{$chapter->id}/reports/control";
        $period = 'date_from=2026-12-06&date_to=2026-12-06';

        $json = $this->get("$base?$period")->assertOk()->json();
        $this->assertControlReportMatchesOpenApi($json);
        $this->assertCount(1, $json['adjs']);
        $this->assertCount(1, $json['adjs'][0]['quarantine_dispositions']);
        $this->assertSame('returned_to_supplier', $json['adjs'][0]['quarantine_dispositions'][0]['disposition']);
        $this->assertSame('2026-12-06T03:30:00.000000Z', $json['physical_counts'][0]['counted_at']);

        $html = $this->get("$base/print?$period")->assertOk()->getContent();
        $this->assertIsString($html);
        $this->assertStringContainsString('returned_to_supplier', $html);
        $this->assertStringContainsString("Evidence {$dispEvidenceId}", $html);
        $this->assertStringNotContainsString('<img', strtolower($html));

        $sanitized = PrintableHtmlResponse::report(
            $json['metadata'],
            [
                'adjs' => [[
                    'id' => $adjId,
                    'evidence_url' => 'https://private-evidence.example.invalid/raw-signature.png',
                    'signature_image' => 'data:image/png;base64,iVBORw0KGgo=',
                ]],
            ],
            $json['totals'],
            ['business_timezone' => 'Asia/Manila', 'stock_units' => $json['stock_units']],
        )->getContent();
        $this->assertIsString($sanitized);
        $this->assertStringNotContainsString('https://private-evidence.example.invalid', $sanitized);
        $this->assertStringNotContainsString('data:image/png', $sanitized);
        $this->assertStringNotContainsString('<img', strtolower($sanitized));
    }

    public function test_database_stage4_history_source_reconciles_pr60_actor_user_id_and_booth_count_timestamps(): void
    {
        $chapterId = (string) Str::uuid();
        $booth = Booth::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapterId,
            'event_id' => (string) Str::uuid(),
            'reference' => 'CEB-BTH-DS-1',
            'name' => 'Data Source Booth',
            'location_id' => (string) Str::uuid(),
            'status' => 'closed',
            'version' => 1,
            'material_version' => 1,
            'prepared_by' => (string) Str::uuid(),
            'custodian_id' => (string) Str::uuid(),
            'cashier_id' => (string) Str::uuid(),
            'opens_at' => '2026-12-06T01:00:00.000000Z',
            'closes_at' => '2026-12-06T02:00:00.000000Z',
            'authorized_float_php' => '0.00',
            'remittance_due_at' => '2026-12-06T03:00:00.000000Z',
            'prices_json' => [],
        ]);
        $actorId = (string) Str::uuid();
        $adj = Adj::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapterId,
            'booth_id' => $booth->id,
            'adj_kind' => 'booth_damage',
            'status' => 'pending_approval',
            'version' => 1,
            'material_version' => 1,
            'prepared_by' => (string) Str::uuid(),
            'affected_custodian_user_ids_json' => [],
            'source_json' => [],
            'lines_json' => [],
            'reason' => 'Damage',
            'movement_ids_json' => [],
            'followups_json' => [],
        ]);
        AdjApproval::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapterId,
            'adj_id' => $adj->id,
            'material_version' => 1,
            'slot' => 'chapter_head',
            'actor_user_id' => $actorId,
            'duty' => 'CHAPTER_HEAD',
            'reason' => 'OK',
            'approved_at' => '2026-12-06T02:00:00.000000Z',
        ]);
        BoothCount::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapterId,
            'booth_id' => $booth->id,
            'counted_at' => '2026-12-06T01:30:00.000000Z',
            'recorded_by' => $actorId,
            'version' => 1,
            'material_version' => 1,
            'lines_json' => [],
            'evidence_json' => [],
            'snapshot_json' => [],
            'evidence_confirmation_id' => (string) Str::uuid(),
            'evidence_version_id' => (string) Str::uuid(),
        ]);

        $ds = app(DatabaseStage4HistoryDataSource::class);
        $approvals = $ds->adjApprovals($chapterId);
        $counts = $ds->boothCounts($chapterId);

        $this->assertSame($actorId, $approvals[0]['actor_id']);
        $this->assertSame($actorId, $approvals[0]['actor_user_id']);
        $this->assertNotEmpty($counts[0]['counted_at']);
    }

    /** @param list<string> $duties */
    private function seedUser(string $chapterId, string $email, string $name, array $duties): User
    {
        $user = User::create([
            'id' => (string) Str::uuid(),
            'public_id' => $email,
            'name' => $name,
            'email' => $email,
            'password_hash' => hash('sha256', 'Password123!'),
            'status' => 'active',
            'version' => 1,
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
                'valid_from' => now('UTC')->subDay(),
                'version' => 1,
            ]);
        }

        return $user;
    }

    private function seedAdjPolicy(string $chapterId, string $headId): void
    {
        $id = (string) Str::uuid();
        $rules = [
            'return_window_days' => 14,
            'ordinary_claim_approving_duties' => ['INVENTORY', 'SALES_REVIEWER'],
            'variance_fallback_approving_duties' => ['INDEPENDENT_REVIEWER', 'BUDGET_APPROVER'],
            'require_inspection_before_claim_approval' => true,
            'require_recount_before_variance_approval' => true,
        ];
        PolicyRecord::create([
            'id' => $id,
            'aggregate_id' => $id,
            'chapter_id' => $chapterId,
            'policy_code' => 'adj_operational_policy',
            'policy_version' => 1,
            'rules_json' => $rules,
            'effective_from' => now('UTC')->subDay(),
        ]);
        AuditLog::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapterId,
            'user_id' => $headId,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy',
            'entity_id' => $id,
            'details' => [
                'version' => 1,
                'value_sha256' => CanonicalJson::sha256($rules),
                'value_schema_reference' => '#/components/schemas/AdjOperationalPolicyValue',
                'approvals' => [['authority' => 'CHAPTER_HEAD', 'user_id' => $headId]],
            ],
        ]);
    }

    private function assertControlReportMatchesOpenApi(mixed $payload): void
    {
        $path = base_path('../contracts/stage4/openapi.yaml');
        if (! is_file($path)) {
            $this->assertNotSame('1', getenv('OPENAPI_REQUIRE_SPEC'), 'Locked Stage 4 OpenAPI file is required.');

            return;
        }
        if (self::$stage4Schemas === null) {
            $parsed = Yaml::parseFile($path);
            self::$stage4Schemas = $parsed['components']['schemas'] ?? [];
        }

        $errors = $this->validateSchemaNode($payload, ['$ref' => '#/components/schemas/ControlReportResponse'], 'ControlReportResponse');
        $this->assertSame([], $errors, "OpenAPI ControlReportResponse violations:\n".implode("\n", $errors));
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function validateSchemaNode(mixed $value, array $schema, string $path): array
    {
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $refName = str_replace('#/components/schemas/', '', $schema['$ref']);
            $target = self::$stage4Schemas[$refName] ?? null;
            if (! is_array($target)) {
                return ["{$path}: unresolved ref {$schema['$ref']}"];
            }

            return $this->validateSchemaNode($value, $target, $path);
        }

        $errors = [];
        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            $mergedProps = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            $mergedRequired = is_array($schema['required'] ?? null) ? $schema['required'] : [];
            $additional = $schema['additionalProperties'] ?? true;
            foreach ($schema['allOf'] as $idx => $sub) {
                $resolved = isset($sub['$ref']) ? (self::$stage4Schemas[str_replace('#/components/schemas/', '', $sub['$ref'])] ?? $sub) : $sub;
                if (is_array($resolved['properties'] ?? null)) {
                    $mergedProps = array_replace_recursive($mergedProps, $resolved['properties']);
                }
                if (is_array($resolved['required'] ?? null)) {
                    $mergedRequired = array_values(array_unique([...$mergedRequired, ...$resolved['required']]));
                }
                if (array_key_exists('additionalProperties', $resolved)) {
                    $additional = $resolved['additionalProperties'];
                }
                $errors = array_merge($errors, $this->validateSchemaNode($value, $sub, "{$path}.allOf[{$idx}]"));
            }
            if ($additional === false && is_array($value)) {
                foreach (array_keys($value) as $k) {
                    if (! array_key_exists((string) $k, $mergedProps)) {
                        $errors[] = "{$path}: forbidden additional property '{$k}'";
                    }
                }
            }
            if (is_array($value)) {
                foreach ($mergedRequired as $reqKey) {
                    if (! array_key_exists($reqKey, $value)) {
                        $errors[] = "{$path}: missing required key '{$reqKey}'";
                    }
                }
            }

            return $errors;
        }
        if (isset($schema['anyOf']) && is_array($schema['anyOf'])) {
            $matched = false;
            foreach ($schema['anyOf'] as $sub) {
                if ($this->validateSchemaNode($value, $sub, $path) === []) {
                    $matched = true;

                    break;
                }
            }
            if (! $matched) {
                $errors[] = "{$path}: failed anyOf";
            }
        }
        if (isset($schema['oneOf']) && is_array($schema['oneOf'])) {
            $matches = 0;
            foreach ($schema['oneOf'] as $sub) {
                if ($this->validateSchemaNode($value, $sub, $path) === []) {
                    $matches++;
                }
            }
            if ($matches !== 1) {
                $errors[] = "{$path}: expected exactly 1 oneOf match, got {$matches}";
            }
        }
        if (isset($schema['not']) && is_array($schema['not'])) {
            if ($this->validateSchemaNode($value, $schema['not'], $path) === []) {
                $errors[] = "{$path}: matched forbidden 'not' subschema";
            }
        }
        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = "{$path}: expected const ".json_encode($schema['const']).', got '.json_encode($value);
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $errors[] = "{$path}: value ".json_encode($value).' not in enum';
        }
        if (isset($schema['type'])) {
            $typeOk = match ($schema['type']) {
                'null' => $value === null,
                'boolean' => is_bool($value),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'string' => is_string($value),
                'array' => is_array($value) && ($value === [] || array_is_list($value)),
                'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
                default => true,
            };
            if (! $typeOk) {
                return ["{$path}: expected {$schema['type']}, got ".get_debug_type($value)];
            }
        }
        if (is_string($value)) {
            if (isset($schema['minLength']) && mb_strlen($value) < $schema['minLength']) {
                $errors[] = "{$path}: length < {$schema['minLength']}";
            }
            if (isset($schema['maxLength']) && mb_strlen($value) > $schema['maxLength']) {
                $errors[] = "{$path}: length > {$schema['maxLength']}";
            }
            if (isset($schema['pattern']) && preg_match('/'.str_replace('/', '\/', (string) $schema['pattern']).'/u', $value) !== 1) {
                $errors[] = "{$path}: '{$value}' failed pattern {$schema['pattern']}";
            }
        }
        if (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = "{$path}: {$value} < {$schema['minimum']}";
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = "{$path}: {$value} > {$schema['maximum']}";
            }
        }
        if (is_array($value) && ($schema['type'] ?? null) === 'array') {
            if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
                $errors[] = "{$path}: count < {$schema['minItems']}";
            }
            if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                $errors[] = "{$path}: count > {$schema['maxItems']}";
            }
            if (isset($schema['items']) && is_array($schema['items'])) {
                foreach ($value as $idx => $item) {
                    $errors = array_merge($errors, $this->validateSchemaNode($item, $schema['items'], "{$path}[{$idx}]"));
                }
            }
        }
        if (is_array($value) && (($schema['type'] ?? null) === 'object' || isset($schema['properties']) || isset($schema['required']))) {
            $props = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            foreach ($schema['required'] ?? [] as $reqKey) {
                if (! array_key_exists($reqKey, $value)) {
                    $errors[] = "{$path}: missing required key '{$reqKey}'";
                }
            }
            if (($schema['additionalProperties'] ?? true) === false) {
                foreach (array_keys($value) as $k) {
                    if (! array_key_exists((string) $k, $props)) {
                        $errors[] = "{$path}: forbidden additional property '{$k}'";
                    }
                }
            }
            foreach ($props as $propKey => $propSchema) {
                if (array_key_exists($propKey, $value) && is_array($propSchema)) {
                    $errors = array_merge($errors, $this->validateSchemaNode($value[$propKey], $propSchema, "{$path}.{$propKey}"));
                }
            }
        }

        return $errors;
    }
}
