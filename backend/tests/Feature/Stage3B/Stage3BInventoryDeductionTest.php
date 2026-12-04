<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3B;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\CustomerRelease;
use App\Models\CustomerReleaseMovement;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\InventoryLot;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Models\User;
use App\Services\Inventory\Participants\CustomerReleaseInventoryParticipant;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Sales\Participants\CheckAndConsumeReleaseCoverageParticipantInterface;
use App\Services\Sales\Participants\ConsumeSoReservationParticipantInterface;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Tests\TestCase;

class Stage3BInventoryDeductionTest extends TestCase
{
    use RefreshDatabase;

    private string $chapterId;

    private string $headId;

    private string $dispatchId;

    private string $financeId;

    private string $buyerId;

    private string $itemId;

    private string $variantId;

    private string $unitId;

    private string $locationId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chapterId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3B-INV', 'name' => 'Cebu', 'status' => 'live', 'version' => 1]);

        $this->headId = $this->createOfficer('head.inv@ysp.invalid', ['CHAPTER_HEAD']);
        $this->dispatchId = $this->createOfficer('dispatch.inv@ysp.invalid', ['DISPATCH']);
        $this->financeId = $this->createOfficer('finance.inv@ysp.invalid', ['FINANCE']);

        $this->buyerId = (string) Str::uuid();
        Buyer::create([
            'id' => $this->buyerId,
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'name' => 'Buyer One',
            'display_name' => 'Buyer One',
            'status' => 'active',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->dispatchId,
        ]);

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
            'code' => 'KIT',
            'name' => 'YSP Kit',
            'unit_id' => $this->unitId,
            'state' => 'active',
            'material_version' => 1,
        ]);
        $this->variantId = (string) Str::uuid();
        CatalogueVariant::create([
            'id' => $this->variantId,
            'chapter_id' => $this->chapterId,
            'item_id' => $this->itemId,
            'code' => 'KIT-STD',
            'sku' => 'KIT-STD',
            'name' => 'Standard',
            'label' => 'Standard',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);
        $this->locationId = (string) Str::uuid();
        CatalogueLocation::create([
            'id' => $this->locationId,
            'chapter_id' => $this->chapterId,
            'code' => 'STK-1',
            'name' => 'Stockroom 1',
            'kind' => 'stockroom',
            'state' => 'active',
            'material_version' => 1,
        ]);

        $this->seedRopPolicy('4');
    }

    public function test_partial_and_full_customer_release_deducts_lot_advances_so_refreshes_rop_and_co_emits_outbox(): void
    {
        $lot = $this->seedLot(5, 'LOT-SALE-01');
        ['so' => $so, 'line' => $line, 'reservation' => $res] = $this->seedOrderWithProtectedReservation($lot, '5', '100.00');
        $this->seedVerifiedAllocation($so->id, $line->id, '500.00');

        // Batch 1: deduct 2 of 5 (stock 5 -> 3, breaches ROP <= 4)
        $r1 = $this->seedAcknowledgedRelease($so, $line, $res, $lot, 'CEBDR-2026-000001', '0', '2', '200.00');
        $res1 = DB::transaction(fn () => $this->runSteps6To9($so, $line, $res, $lot, $r1, '0', '2', '200.00'));

        $this->assertSame('ready', $res1['outcome']);
        $this->assertSame('partially_fulfilled', $res1['posting']['so_status_after']);
        $this->assertSame(2, $res1['posting']['so_version_after']);
        $this->assertTrue($res1['posting']['rop_visibility_refreshed']);
        $this->assertTrue($res1['posting']['rop_snapshots'][0]['below_rop_after']);
        $this->assertSame('3', $res1['posting']['rop_snapshots'][0]['on_hand_after']);

        $lot->refresh();
        $line->refresh();
        $res->refresh();
        $this->assertSame('3.000000', (string) $lot->quantity_on_hand);
        $this->assertSame(2, (int) $lot->stock_version);
        $this->assertSame('2.000000', (string) $line->fulfilled_quantity);
        $this->assertSame('3.000000', (string) $res->quantity_active);

        // Batch 2: deduct remaining 3 (stock 3 -> 0, SO becomes fulfilled)
        $r2 = $this->seedAcknowledgedRelease($so->fresh(), $line, $res, $lot, 'CEBDR-2026-000002', '2', '3', '300.00');
        $res2 = DB::transaction(fn () => $this->runSteps6To9($so->fresh(), $line->fresh(), $res->fresh(), $lot, $r2, '2', '3', '300.00'));

        $this->assertSame('ready', $res2['outcome']);
        $this->assertSame('fulfilled', $res2['posting']['so_status_after']);
        $this->assertSame(2, CustomerReleaseMovement::count());
        $this->assertSame(2, DomainNotificationOutbox::where('event_name', 'stage1.stock-lot.changed.v1')->count());
        $this->assertSame(2, DomainNotificationOutbox::where('event_name', 'stage3.sales-order.changed.v1')->count());
        $this->assertSame(2, DomainNotificationOutbox::where('event_name', 'stage3.customer-release.changed.v1')->count());
    }

    public function test_rejects_distribution_only_and_uninterpreted_and_held_lots_with_stock_ineligible_or_stock_held(): void
    {
        // Distribution-only bounded lot -> stock_ineligible
        $restrictedLot = $this->seedLot(5, 'LOT-DIST-ONLY', 'bounded', [
            'state' => 'bounded',
            'allowed_uses' => ['internal_use'],
            'allowed_unit_ids' => [],
            'allowed_event_ids' => [],
            'valid_from' => null,
            'valid_until' => null,
        ]);
        ['so' => $so1, 'line' => $line1, 'reservation' => $res1] = $this->seedOrderWithProtectedReservation($restrictedLot, '2', '100.00');
        $rel1 = $this->seedAcknowledgedRelease($so1, $line1, $res1, $restrictedLot, 'CEBDR-2026-000010', '0', '2', '200.00');

        $out1 = DB::transaction(fn () => $this->callParticipant($so1, $line1, $res1, $restrictedLot, $rel1, '0', '2', '200.00'));
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'stock_ineligible'], $out1);

        SalesOrder::whereKey($so1->id)->increment('version');
        $stale = DB::transaction(fn () => $this->callParticipant($so1, $line1, $res1, $restrictedLot, $rel1, '0', '2', '200.00'));
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'version_conflict'], $stale);

        // Uninterpreted lot -> stock_ineligible
        $uninterpLot = $this->seedLot(5, 'LOT-UNINTERP', 'uninterpreted', null, false);
        ['so' => $so2, 'line' => $line2, 'reservation' => $res2] = $this->seedOrderWithProtectedReservation($uninterpLot, '2', '100.00');
        $rel2 = $this->seedAcknowledgedRelease($so2, $line2, $res2, $uninterpLot, 'CEBDR-2026-000011', '0', '2', '200.00');

        $out2 = DB::transaction(fn () => $this->callParticipant($so2, $line2, $res2, $uninterpLot, $rel2, '0', '2', '200.00'));
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'stock_ineligible'], $out2);

        // Overlapping StockHold -> stock_held
        $heldLot = $this->seedLot(5, 'LOT-HELD');
        ['so' => $so3, 'line' => $line3, 'reservation' => $res3] = $this->seedOrderWithProtectedReservation($heldLot, '2', '100.00');
        $rel3 = $this->seedAcknowledgedRelease($so3, $line3, $res3, $heldLot, 'CEBDR-2026-000012', '0', '2', '200.00');
        $hold = StockHold::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'reason_code' => 'damage_review',
            'reason' => 'Hold unit 0..2',
            'status' => 'active',
            'placed_by_user_id' => $this->dispatchId,
            'version' => 1,
        ]);
        StockHoldRange::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'hold_id' => $hold->id,
            'lot_id' => $heldLot->id,
            'basis_segment_id' => $heldLot->basis_segment_id,
            'offset_quantity' => '0',
            'quantity' => '2',
        ]);

        $out3 = DB::transaction(fn () => $this->callParticipant($so3, $line3, $res3, $heldLot, $rel3, '0', '2', '200.00'));
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'stock_held'], $out3);
        $this->assertSame(0, CustomerReleaseMovement::count());
        $this->assertSame(0, DomainNotificationOutbox::count());
    }

    /** @return array<string, mixed> */
    private function runSteps6To9(
        SalesOrder $so,
        SalesOrderLine $line,
        SoStockReservation $res,
        InventoryLot $lot,
        CustomerRelease $release,
        string $offset,
        string $qty,
        string $valuePhp,
    ): array {
        $nowStr = now('UTC')->format('Y-m-d\TH:i:s.u\Z');
        $cov = app(CheckAndConsumeReleaseCoverageParticipantInterface::class)->checkAndConsumeReleaseCoverage([
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'committed_at' => $nowStr,
            'items' => [['so_line_id' => $line->id, 'required_merchandise_value_php' => $valuePhp]],
        ], true);
        $this->assertSame('ready', $cov['outcome']);

        $resConsume = app(ConsumeSoReservationParticipantInterface::class)->consumeSoReservation([
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'committed_at' => $nowStr,
            'items' => [[
                'so_line_id' => $line->id,
                'reservation_id' => $res->id,
                'consume_quantity' => $qty,
                'intervals' => [[
                    'lot_id' => $lot->id,
                    'basis_segment_id' => $lot->basis_segment_id,
                    'offset_quantity' => $offset,
                    'quantity' => $qty,
                ]],
            ]],
        ]);
        $this->assertSame('ready', $resConsume['outcome']);

        return app(CustomerReleaseInventoryParticipant::class)->prepareCustomerReleaseInventory([
            'chapter_id' => $this->chapterId,
            'actor_id' => $this->dispatchId,
            'operation_id' => (string) Str::uuid(),
            'release' => [
                'id' => $release->id,
                'status' => $release->status,
                'handover_fence' => $release->handover_fence,
                'acknowledgment' => $release->acknowledgment_json,
            ],
            'commit_request' => [
                'expected_version' => $release->version,
                'expected_material_version' => $release->material_version,
                'expected_so_version' => $so->version,
                'expected_so_material_version' => $so->material_version,
                'acknowledgment_id' => $release->acknowledgment_id,
            ],
            'evidence_check' => [
                'outcome' => 'ready',
                'binding' => $release->acknowledgment_json['evidence_binding']['bytes'],
                'snapshot' => $release->snapshot_json,
                'acknowledgment_id' => $release->acknowledgment_id,
            ],
            'coverage_check' => $cov,
            'reservation_check' => $resConsume,
            'lines' => [[
                'so_line_id' => $line->id,
                'reservation_id' => $res->id,
                'variant_id' => $this->variantId,
                'unit_id' => $this->unitId,
                'location_id' => $this->locationId,
                'quantity' => $qty,
                'intervals' => [[
                    'lot_id' => $lot->id,
                    'basis_segment_id' => (string) $lot->basis_segment_id,
                    'offset_quantity' => $offset,
                    'quantity' => $qty,
                ]],
            ]],
        ]);
    }

    /** @return array<string, mixed> */
    private function callParticipant(
        SalesOrder $so,
        SalesOrderLine $line,
        SoStockReservation $res,
        InventoryLot $lot,
        CustomerRelease $release,
        string $offset,
        string $qty,
        string $valuePhp,
    ): array {
        return app(CustomerReleaseInventoryParticipant::class)->prepareCustomerReleaseInventory([
            'chapter_id' => $this->chapterId,
            'actor_id' => $this->dispatchId,
            'operation_id' => (string) Str::uuid(),
            'release' => [
                'id' => $release->id,
                'status' => $release->status,
                'handover_fence' => $release->handover_fence,
                'acknowledgment' => $release->acknowledgment_json,
            ],
            'commit_request' => [
                'expected_version' => $release->version,
                'expected_material_version' => $release->material_version,
                'expected_so_version' => $so->version,
                'expected_so_material_version' => $so->material_version,
                'acknowledgment_id' => $release->acknowledgment_id,
            ],
            'evidence_check' => [
                'outcome' => 'ready',
                'binding' => $release->acknowledgment_json['evidence_binding']['bytes'],
                'snapshot' => $release->snapshot_json,
                'acknowledgment_id' => $release->acknowledgment_id,
            ],
            'coverage_check' => ['outcome' => 'ready', 'consumed_items' => [['so_line_id' => $line->id, 'consumed_coverage_php' => $valuePhp, 'remaining_line_coverage_php' => '0.00']]],
            'reservation_check' => ['outcome' => 'ready', 'consumed_items' => [['so_line_id' => $line->id, 'line_demand_state_after' => 'reserved_paid_protected']]],
            'lines' => [[
                'so_line_id' => $line->id,
                'reservation_id' => $res->id,
                'variant_id' => $this->variantId,
                'unit_id' => $this->unitId,
                'location_id' => $this->locationId,
                'quantity' => $qty,
                'intervals' => [[
                    'lot_id' => $lot->id,
                    'basis_segment_id' => (string) $lot->basis_segment_id,
                    'offset_quantity' => $offset,
                    'quantity' => $qty,
                ]],
            ]],
        ]);
    }

    /** @param array<string, mixed>|null $restrictions */
    private function seedLot(
        int $qty,
        string $code,
        string $restrictionState = 'unrestricted',
        ?array $restrictions = null,
        bool $immediatelyAllocatable = true,
    ): InventoryLot {
        app(PhysicalPostingService::class)->createPosting(
            $this->chapterId,
            'IPC',
            (string) Str::uuid(),
            $this->dispatchId,
            [[
                'variant_id' => $this->variantId,
                'unit_id' => $this->unitId,
                'location_id' => $this->locationId,
                'condition' => 'USABLE',
                'custody' => 'STOCKROOM',
                'lot_code' => $code,
                'quantity' => $qty,
            ]]
        );
        $lot = InventoryLot::where('chapter_id', $this->chapterId)->where('lot_code', $code)->firstOrFail();
        $lot->update([
            'restriction_state' => $restrictionState,
            'restrictions_json' => $restrictions,
            'immediately_allocatable' => $immediatelyAllocatable,
        ]);

        return $lot->fresh();
    }

    /** @return array{so: SalesOrder, line: SalesOrderLine, reservation: SoStockReservation} */
    private function seedOrderWithProtectedReservation(InventoryLot $lot, string $qty, string $unitPrice): array
    {
        $ref = 'CEBSO-2026-'.random_int(100000, 999999);
        $so = SalesOrder::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'buyer_id' => $this->buyerId,
            'so_number' => $ref,
            'so_reference' => $ref,
            'buyer_snapshot' => ['buyer_id' => $this->buyerId, 'display_name' => 'Buyer One'],
            'status' => 'approved',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->dispatchId,
        ]);
        $line = SalesOrderLine::create([
            'id' => (string) Str::uuid(),
            'so_id' => $so->id,
            'line_number' => 1,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'ordered_quantity' => $qty,
            'canonical_ordered_quantity' => $qty,
            'reserved_quantity' => $qty,
            'canonical_reserved_quantity' => $qty,
            'demand_state' => 'reserved_paid_protected',
            'approved_unit_price_php' => $unitPrice,
            'effective_unit_price_php' => $unitPrice,
            'line_net_php' => '500.00',
        ]);
        $res = SoStockReservation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_line_id' => $line->id,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'status' => 'reserved_paid_protected',
            'quantity_reserved' => $qty,
            'quantity_consumed' => '0',
            'quantity_released' => '0',
            'quantity_active' => $qty,
            'version' => 1,
        ]);
        SoReservationLotInterval::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_reservation_id' => $res->id,
            'so_id' => $so->id,
            'so_line_id' => $line->id,
            'lot_id' => $lot->id,
            'basis_segment_id' => (string) $lot->basis_segment_id,
            'offset_quantity' => '0',
            'quantity' => $qty,
            'consumed_quantity' => '0',
            'released_quantity' => '0',
            'status' => 'active',
        ]);

        return ['so' => $so, 'line' => $line, 'reservation' => $res];
    }

    private function seedAcknowledgedRelease(
        SalesOrder $so,
        SalesOrderLine $line,
        SoStockReservation $res,
        InventoryLot $lot,
        string $drRef,
        string $offset,
        string $qty,
        string $valuePhp,
    ): CustomerRelease {
        $ackId = (string) Str::uuid();
        $releaseId = (string) Str::uuid();

        return CustomerRelease::create([
            'id' => $releaseId,
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_reference' => $so->so_reference,
            'dr_reference' => $drRef,
            'version' => 2,
            'material_version' => 1,
            'status' => 'acknowledged',
            'handover_fence' => 'none',
            'buyer_snapshot' => $so->buyer_snapshot,
            'dr_reference_policy_id' => (string) Str::uuid(),
            'dr_reference_policy_version' => 1,
            'issuing_officer_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'],
            'recipient_name' => 'Buyer One',
            'recipient_relationship' => 'buyer_self',
            'so_material_version' => 1,
            'material_json' => ['lines' => [['so_line_id' => $line->id, 'reservation_status' => 'reserved_paid_protected', 'release_quantity' => $qty, 'batch_line_merchandise_value_php' => $valuePhp]]],
            'snapshot_json' => ['target' => ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $releaseId], 'material_version' => 1, 'sha256' => str_repeat('a', 64)],
            'handed_over_at' => now('UTC'),
            'acknowledged_at' => now('UTC'),
            'acknowledgment_id' => $ackId,
            'acknowledgment_json' => [
                'acknowledgment_id' => $ackId,
                'handed_over_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
                'evidence_binding' => ['bytes' => [
                    'evidence_id' => (string) Str::uuid(),
                    'version_id' => (string) Str::uuid(),
                    'attachments' => [['attachment_id' => (string) Str::uuid(), 'sha256' => str_repeat('b', 64)]],
                ]],
            ],
            'line_coverages_json' => [[
                'so_line_id' => $line->id,
                'batch_line_merchandise_value_php' => $valuePhp,
                'unconsumed_allocated_credit_php' => $valuePhp,
                'consumed_coverage_php' => '0.00',
                'source_allocation_ids' => [(string) Str::uuid()],
                'includes_procurement_funding_credit' => false,
                'double_charged' => false,
                'cross_line_credit_used' => false,
                'invoice_or_unverified_only' => false,
            ]],
            'total_merchandise_value_php' => $valuePhp,
            'total_consumed_coverage_php' => '0.00',
            'created_by' => $this->dispatchId,
            'created_by_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'],
            'setup_blockers_json' => [],
        ]);
    }

    private function seedVerifiedAllocation(string $soId, string $soLineId, string $amountPhp): void
    {
        $pay = Payment::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $soId,
            'so_reference' => 'SO-REF',
            'buyer_snapshot' => ['buyer_id' => $this->buyerId, 'display_name' => 'Buyer One'],
            'payment_account_id' => (string) Str::uuid(),
            'payment_account_snapshot' => ['payment_account_id' => (string) Str::uuid(), 'channel' => 'cash', 'account_code' => 'CASH', 'label' => 'Cash'],
            'channel' => 'cash',
            'amount_php' => $amountPhp,
            'or_reference' => 'CEBOR-2026-000099',
            'allocated_total_php' => $amountPhp,
            'unallocated_credit_php' => '0.00',
            'status' => 'verified',
            'version' => 1,
            'material_version' => 1,
            'buyer_paid_at' => now('UTC'),
            'actual_received_at' => now('UTC'),
            'submitted_by' => $this->dispatchId,
            'submitted_by_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'],
            'submitted_at' => now('UTC'),
            'verified_by' => $this->financeId,
            'verified_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'verified_at' => now('UTC'),
        ]);
        PaymentCreditAllocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'payment_id' => $pay->id,
            'or_reference' => 'CEBOR-2026-000099',
            'so_id' => $soId,
            'so_line_id' => $soLineId,
            'purpose' => 'release_coverage',
            'amount_php' => $amountPhp,
            'consumed_release_coverage_php' => '0.00',
            'unconsumed_release_coverage_php' => $amountPhp,
            'allocated_by' => $this->financeId,
            'allocated_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'allocated_at' => now('UTC'),
        ]);
    }

    private function seedRopPolicy(string $qty): void
    {
        $policyId = (string) Str::uuid();
        $rules = ['unit_id' => $this->unitId, 'quantity' => $qty];
        PolicyRecord::create([
            'id' => $policyId,
            'aggregate_id' => $policyId,
            'chapter_id' => $this->chapterId,
            'policy_code' => 'rop',
            'policy_version' => 1,
            'effective_from' => now()->subMinute(),
            'effective_until' => null,
            'rules_json' => $rules,
        ]);
        AuditLog::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'user_id' => $this->headId,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy_record',
            'entity_id' => $policyId,
            'details' => [
                'version' => 1,
                'value_sha256' => CanonicalJson::sha256($rules),
                'ownership' => 'operational',
                'subject_id' => $this->itemId,
                'value_schema_reference' => '#/components/schemas/CatalogueThresholdPolicyValue',
                'approvals' => [['authority' => 'CHAPTER_HEAD', 'user_id' => $this->headId]],
            ],
        ]);
    }

    /** @param list<string> $duties */
    private function createOfficer(string $email, array $duties): string
    {
        $id = (string) Str::uuid();
        $user = User::create([
            'id' => $id,
            'public_id' => $email,
            'name' => $email,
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
            'chapter_id' => $this->chapterId,
            'user_id' => $id,
            'membership_status' => 'active',
            'version' => 1,
        ]);
        foreach ($duties as $duty) {
            DutyGrant::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $this->chapterId,
                'user_id' => $id,
                'duty_code' => $duty,
                'status' => 'active',
                'is_alternate' => false,
                'valid_from' => now()->subDay(),
                'valid_until' => null,
            ]);
        }

        return $id;
    }
}
