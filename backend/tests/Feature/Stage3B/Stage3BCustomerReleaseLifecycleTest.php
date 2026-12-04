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
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\InventoryLot;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PolicyRecord;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3BCustomerReleaseLifecycleTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $headId;

    private string $dispatchId;

    private string $financeId;

    private string $buyerId;

    private string $variantId;

    private string $unitId;

    private string $locationId;

    private string $lotId;

    private string $basisSegmentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chapterId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3B-CR', 'name' => 'Cebu Chapter', 'status' => 'live', 'version' => 1]);

        $this->headId = $this->createOfficer('head.cr@ysp.invalid', ['CHAPTER_HEAD']);
        $this->dispatchId = $this->createOfficer('dispatch.cr@ysp.invalid', ['DISPATCH']);
        $this->financeId = $this->createOfficer('finance.cr@ysp.invalid', ['FINANCE']);

        $this->buyerId = (string) Str::uuid();
        Buyer::create([
            'id' => $this->buyerId,
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'name' => 'Cebu Cooperative',
            'display_name' => 'Cebu Cooperative',
            'organization_name' => 'Cebu Cooperative',
            'contact_person' => 'Ana Cruz',
            'phone' => '+63-917-555-0111',
            'email' => 'ana@coop.invalid',
            'address' => 'Cebu City',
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
        $itemId = (string) Str::uuid();
        CatalogueItem::create([
            'id' => $itemId,
            'chapter_id' => $this->chapterId,
            'code' => 'SHIRT',
            'name' => 'YSP Shirt',
            'unit_id' => $this->unitId,
            'state' => 'active',
            'material_version' => 1,
        ]);
        $this->variantId = (string) Str::uuid();
        CatalogueVariant::create([
            'id' => $this->variantId,
            'chapter_id' => $this->chapterId,
            'item_id' => $itemId,
            'code' => 'SHIRT-M',
            'sku' => 'SHIRT-M',
            'name' => 'Medium',
            'label' => 'Medium',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);
        $this->locationId = (string) Str::uuid();
        CatalogueLocation::create([
            'id' => $this->locationId,
            'chapter_id' => $this->chapterId,
            'code' => 'STK-A',
            'name' => 'Main Stockroom',
            'kind' => 'stockroom',
            'state' => 'active',
            'material_version' => 1,
        ]);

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
                'lot_code' => 'LOT-001',
                'quantity' => 10,
            ]]
        );
        $lot = InventoryLot::where('chapter_id', $this->chapterId)->where('lot_code', 'LOT-001')->firstOrFail();
        $this->lotId = $lot->id;
        $this->basisSegmentId = (string) $lot->basis_segment_id;
    }

    public function test_prepare_blocks_missing_dr_series_and_si_only_or_unverified_or_under_covered_batches(): void
    {
        ['so' => $so, 'line' => $soLine, 'reservation' => $res] = $this->seedProtectedSo('CEBSO-2026-000101', '5', '100.00');
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";

        $payload = $this->preparePayload($soLine->id, $res->id, '2');

        // 1) Missing DR reference_series policy -> 409 setup_blocked
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $payload)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'setup_blocked')
            ->assertJsonPath('failed_intent_committed', false);

        $this->seedDrSeriesPolicy();

        // 2) SI-only (no verified payment) -> 409 insufficient_release_coverage
        SalesInvoice::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_reference' => $so->so_reference,
            'si_reference' => 'CEBSI-2026-000001',
            'status' => 'issued',
            'version' => 1,
            'material_version' => 1,
            'currency' => 'PHP',
            'buyer_snapshot' => $so->buyer_snapshot,
            'original_invoice_total_php' => '500.00',
            'adjustments_total_php' => '0.00',
            'net_invoice_due_php' => '500.00',
            'is_proof_of_payment' => false,
            'authorizes_release' => false,
            'issued_by' => $this->financeId,
            'issued_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'issued_at' => now('UTC'),
        ]);

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $payload)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'insufficient_release_coverage');

        // 3) Pending unverified payment screenshot -> still 409 insufficient_release_coverage
        $pendingPay = Payment::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_reference' => $so->so_reference,
            'buyer_snapshot' => $so->buyer_snapshot,
            'payment_account_id' => (string) Str::uuid(),
            'payment_account_snapshot' => ['payment_account_id' => (string) Str::uuid(), 'channel' => 'gcash', 'account_code' => 'GCASH-01', 'label' => 'GCash'],
            'channel' => 'gcash',
            'channel_transaction_reference' => 'GCASH-PEND-1',
            'amount_php' => '500.00',
            'allocated_total_php' => '0.00',
            'unallocated_credit_php' => '0.00',
            'status' => 'pending_verification',
            'version' => 1,
            'material_version' => 1,
            'buyer_paid_at' => now('UTC'),
            'actual_received_at' => now('UTC'),
            'submitted_by' => $this->dispatchId,
            'submitted_by_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'],
            'submitted_at' => now('UTC'),
        ]);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $payload)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'insufficient_release_coverage');

        // 4) Under-covered verified OR (PHP 150.00 < PHP 200.00 batch value) -> 409 insufficient_release_coverage
        $pendingPay->update([
            'status' => 'verified',
            'or_reference' => 'CEBOR-2026-000001',
            'allocated_total_php' => '150.00',
            'unallocated_credit_php' => '350.00',
        ]);
        PaymentCreditAllocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'payment_id' => $pendingPay->id,
            'or_reference' => 'CEBOR-2026-000001',
            'so_id' => $so->id,
            'so_line_id' => $soLine->id,
            'purpose' => 'release_coverage',
            'amount_php' => '150.00',
            'consumed_release_coverage_php' => '0.00',
            'unconsumed_release_coverage_php' => '150.00',
            'allocated_by' => $this->financeId,
            'allocated_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'allocated_at' => now('UTC'),
        ]);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $payload)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'insufficient_release_coverage');

        $this->assertSame(0, CustomerRelease::count());
        $this->assertSame(0, DomainNotificationOutbox::where('event_name', 'stage3.customer-release.changed.v1')->count());
    }

    public function test_prepare_list_read_revise_cancel_and_idempotency(): void
    {
        $this->seedDrSeriesPolicy();
        ['so' => $so, 'line' => $soLine, 'reservation' => $res] = $this->seedProtectedSo('CEBSO-2026-000102', '5', '100.00');
        $this->seedVerifiedAllocation($so->id, $soLine->id, '500.00');
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";

        $prepKey = (string) Str::uuid();
        $payload = $this->preparePayload($soLine->id, $res->id, '2');

        $created = $this->asBrowserOfficer($this->dispatchId, $prepKey)
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $payload)
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'false')
            ->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('data.status', 'prepared')
            ->assertJsonPath('data.total_merchandise_value_php', '200.00')
            ->assertJsonPath('data.total_consumed_coverage_php', '0.00')
            ->assertJsonPath('data.line_coverages.0.consumed_coverage_php', '0.00')
            ->assertJsonPath('data.snapshot.target.purpose', 'customer_dr_acknowledgment');

        $releaseId = $created->json('data.id');
        $drRef = $created->json('data.dr_reference');

        // Idempotent replay & action_key_conflict
        $this->asBrowserOfficer($this->dispatchId, $prepKey)
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $payload)
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'true')
            ->assertJsonPath('data.id', $releaseId);

        $this->asBrowserOfficer($this->dispatchId, $prepKey)
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($soLine->id, $res->id, '3'))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'action_key_conflict');

        // List + filter + read
        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/sales-orders/{$so->id}/customer-releases?status=prepared&eligible_for=revise&q={$drRef}")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $releaseId);

        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/sales-orders/{$so->id}/customer-releases?status=bogus")
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'invalid_selector');

        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-releases/{$releaseId}")
            ->assertOk()
            ->assertJsonPath('data.dr_reference', $drRef);

        // Simulate acknowledged state prior to revise -> must transition acknowledged -> invalidated & clear acknowledgment
        $model = CustomerRelease::findOrFail($releaseId);
        $model->update([
            'status' => 'acknowledged',
            'acknowledgment_id' => (string) Str::uuid(),
            'acknowledgment_json' => ['acknowledgment_id' => (string) Str::uuid()],
        ]);

        $revisePayload = [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'reason' => 'Adjust release quantity from 2 to 3',
        ] + $this->preparePayload($soLine->id, $res->id, '3');

        $revised = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->putJson("{$base}/customer-releases/{$releaseId}", $revisePayload)
            ->assertOk()
            ->assertJsonPath('data.status', 'invalidated')
            ->assertJsonPath('data.dr_reference', $drRef)
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.material_version', 2)
            ->assertJsonPath('data.acknowledgment', null)
            ->assertJsonPath('data.total_merchandise_value_php', '300.00');

        // Cancel pre-post release
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$releaseId}/cancel", [
                'expected_version' => (int) $revised->json('data.version'),
                'expected_material_version' => (int) $revised->json('data.material_version'),
                'reason' => 'Buyer requested cancel before handover',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.version', 3);

        // Posted release rejects revise/cancel with 409 already_posted
        CustomerRelease::whereKey($releaseId)->update(['status' => 'posted', 'handover_fence' => 'committed']);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$releaseId}/cancel", [
                'expected_version' => 3,
                'expected_material_version' => 2,
                'reason' => 'Cannot cancel posted release',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'already_posted');

        $this->assertSame(3, DomainNotificationOutbox::where('event_name', 'stage3.customer-release.changed.v1')->count());
    }

    /** @return array<string, mixed> */
    private function preparePayload(string $soLineId, string $resId, string $qty): array
    {
        return [
            'expected_so_version' => 1,
            'expected_so_material_version' => 1,
            'recipient_name' => 'Ana Cruz',
            'recipient_relationship' => 'buyer_self',
            'recipient_id_presented' => 'PRC-9988',
            'handed_over_at' => '2026-12-04T01:00:00.000000Z',
            'acknowledged_at' => null,
            'recipient_accepts_partial' => true,
            'lines' => [[
                'so_line_id' => $soLineId,
                'reservation_id' => $resId,
                'release_quantity' => $qty,
                'intervals' => [[
                    'lot_id' => $this->lotId,
                    'basis_segment_id' => $this->basisSegmentId,
                    'offset_quantity' => '0',
                    'quantity' => $qty,
                ]],
            ]],
            'notes' => 'Batch release',
        ];
    }

    private function seedDrSeriesPolicy(): void
    {
        $policyId = (string) Str::uuid();
        $rules = ['document_kind' => 'DR', 'prefix' => 'CEBDR', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6];
        PolicyRecord::create([
            'id' => $policyId,
            'aggregate_id' => $policyId,
            'chapter_id' => $this->chapterId,
            'policy_code' => 'reference_series',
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
                'subject_id' => null,
                'value_schema_reference' => '#/components/schemas/DrReferenceSeriesPolicyValue',
                'approvals' => [['authority' => 'CHAPTER_HEAD', 'user_id' => $this->headId]],
            ],
        ]);
    }

    /** @return array{so: SalesOrder, line: SalesOrderLine, reservation: SoStockReservation} */
    private function seedProtectedSo(string $soRef, string $qty, string $unitPrice): array
    {
        $so = SalesOrder::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'buyer_id' => $this->buyerId,
            'so_number' => $soRef,
            'so_reference' => $soRef,
            'buyer_snapshot' => [
                'buyer_id' => $this->buyerId,
                'buyer_material_version' => 1,
                'buyer_type' => 'external',
                'display_name' => 'Cebu Cooperative',
                'organization_name' => 'Cebu Cooperative',
                'contact_person' => 'Ana Cruz',
                'phone' => '+63-917-555-0111',
                'email' => 'ana@coop.invalid',
                'address' => 'Cebu City',
                'member_reference' => null,
                'login_account_supported' => false,
            ],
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
            'lot_id' => $this->lotId,
            'basis_segment_id' => $this->basisSegmentId,
            'offset_quantity' => '0',
            'quantity' => $qty,
            'consumed_quantity' => '0',
            'released_quantity' => '0',
            'status' => 'active',
        ]);

        return ['so' => $so, 'line' => $line, 'reservation' => $res];
    }

    private function seedVerifiedAllocation(string $soId, string $soLineId, string $amountPhp): void
    {
        $pay = Payment::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $soId,
            'so_reference' => 'CEBSO-2026-000102',
            'buyer_snapshot' => ['buyer_id' => $this->buyerId, 'display_name' => 'Cebu Cooperative'],
            'payment_account_id' => (string) Str::uuid(),
            'payment_account_snapshot' => ['payment_account_id' => (string) Str::uuid(), 'channel' => 'cash', 'account_code' => 'CASH-01', 'label' => 'Cash'],
            'channel' => 'cash',
            'amount_php' => $amountPhp,
            'or_reference' => 'CEBOR-2026-000010',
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
            'or_reference' => 'CEBOR-2026-000010',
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
