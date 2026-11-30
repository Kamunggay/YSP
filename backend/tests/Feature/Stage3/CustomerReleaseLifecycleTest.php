<?php

namespace Tests\Feature\Stage3;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\CustomerRelease;
use App\Models\CustomerReleaseHistory;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PolicyRecord;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class CustomerReleaseLifecycleTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $dispatchId;

    private string $headId;

    private string $financeId;

    private SalesOrder $so;

    private string $soLineId;

    private string $reservationId;

    private string $lotId;

    private string $segmentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chapterId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-CR3', 'name' => 'Cebu Chapter', 'status' => 'live', 'version' => 1]);

        $this->dispatchId = $this->createOfficer('dispatch.cr3@example.invalid', 'Efren Dispatch', ['DISPATCH']);
        $this->headId = $this->createOfficer('head.cr3@example.invalid', 'Chapter Head', ['CHAPTER_HEAD']);
        $this->financeId = $this->createOfficer('finance.cr3@example.invalid', 'Efren Finance', ['FINANCE']);

        $buyer = Buyer::create([
            'chapter_id' => $this->chapterId,
            'name' => 'Cebu Youth Cooperative',
            'status' => 'active',
            'buyer_type' => 'external',
            'version' => 1,
            'material_version' => 1,
        ]);

        $this->so = SalesOrder::create([
            'chapter_id' => $this->chapterId,
            'so_number' => 'CEBSO-2026-000030',
            'so_reference' => 'CEBSO-2026-000030',
            'buyer_id' => $buyer->id,
            'order_date' => '2026-11-30',
            'target_delivery_date' => '2026-12-05',
            'status' => 'approved',
            'version' => 5,
            'material_version' => 5,
            'created_by' => $this->dispatchId,
        ]);

        $this->soLineId = SalesOrderLine::create([
            'so_id' => $this->so->id,
            'line_number' => 1,
            'variant_id' => (string) Str::uuid(),
            'unit_id' => (string) Str::uuid(),
            'quantity_scale' => 0,
            'ordered_quantity' => 5,
            'reserved_quantity' => 5,
            'available_quantity' => '5',
            'unit_price' => '250.00',
            'approved_unit_price_php' => '250.00',
            'effective_unit_price_php' => '250.00',
            'line_total' => '1250.00',
            'line_net_php' => '1250.00',
            'demand_state' => 'reserved_paid_protected',
        ])->id;

        $this->lotId = (string) Str::uuid();
        $this->segmentId = (string) Str::uuid();
        $this->reservationId = (string) Str::uuid();

        StockReservation::create([
            'id' => $this->reservationId,
            'chapter_id' => $this->chapterId,
            'source_type' => 'SO',
            'source_id' => $this->so->id,
            'source_line_id' => $this->soLineId,
            'lot_id' => $this->lotId,
            'location_id' => (string) Str::uuid(),
            'quantity' => 5,
            'active_quantity' => 5,
            'status' => 'ACTIVE',
            'state' => 'reserved_paid_protected',
        ]);
    }

    public function test_prepare_revise_invalidates_ack_and_cancel_enforces_coverage_dr_series_and_already_posted(): void
    {
        $prepareUrl = "/api/v1/chapters/{$this->chapterId}/sales-orders/{$this->so->id}/customer-releases";
        $body = [
            'expected_so_version' => 5,
            'expected_so_material_version' => 5,
            'recipient_name' => 'Mara Santos',
            'recipient_relationship' => 'authorized_representative',
            'recipient_id_presented' => 'PRC-2026-8812',
            'handed_over_at' => null,
            'acknowledged_at' => null,
            'recipient_accepts_partial' => true,
            'lines' => [[
                'so_line_id' => $this->soLineId,
                'reservation_id' => $this->reservationId,
                'release_quantity' => '3',
                'intervals' => [[
                    'lot_id' => $this->lotId,
                    'basis_segment_id' => $this->segmentId,
                    'offset_quantity' => '0',
                    'quantity' => '3',
                ]],
            ]],
            'notes' => 'Batch 1 pickup.',
        ];

        // 1. Seed verified OR credit first so missing DR policy check isolates setup_blocked, or test both:
        // Without credit allocation (even with SI only), preview fails 409 insufficient_release_coverage OR missing DR series -> test SI-only block!
        SalesInvoice::create([
            'chapter_id' => $this->chapterId,
            'so_id' => $this->so->id,
            'so_reference' => 'CEBSO-2026-000030',
            'si_reference' => 'CEBSI-2026-000001',
            'status' => 'issued',
            'version' => 1,
            'material_version' => 1,
            'buyer_snapshot' => ['buyer_id' => $this->so->buyer_id],
            'original_invoice_total_php' => '1250.00',
            'adjustments_total_php' => '0.00',
            'net_invoice_due_php' => '1250.00',
            'issued_by' => ['user_id' => $this->dispatchId, 'display_name' => 'Efren Dispatch'],
            'issued_at' => now('UTC'),
        ]);

        // SI-only must block with 409 insufficient_release_coverage without consuming coverage or DR sequence!
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson($prepareUrl, $body)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'insufficient_release_coverage')
            ->assertJsonPath('failed_intent_committed', false);

        // Seed verified OR + PAY-06 line allocation of PHP 1000.00.
        $payment = Payment::create([
            'chapter_id' => $this->chapterId,
            'so_id' => $this->so->id,
            'so_reference' => 'CEBSO-2026-000030',
            'buyer_snapshot' => ['buyer_id' => $this->so->buyer_id],
            'status' => 'verified',
            'version' => 2,
            'material_version' => 2,
            'channel' => 'gcash',
            'payment_account_id' => (string) Str::uuid(),
            'payment_account_snapshot' => ['payment_account_id' => (string) Str::uuid()],
            'amount_php' => '1000.00',
            'buyer_paid_at' => now('UTC'),
            'actual_received_at' => now('UTC'),
            'or_reference' => 'CEBOR-2026-000001',
            'grants_credit_authority' => true,
            'grants_funding_authority' => true,
            'grants_release_authority' => true,
            'allocated_total_php' => '1000.00',
            'unallocated_credit_php' => '0.00',
            'submitted_by' => ['user_id' => $this->dispatchId, 'display_name' => 'Efren Dispatch'],
            'submitted_at' => now('UTC'),
            'so_line_effects' => [],
        ]);
        PaymentCreditAllocation::create([
            'chapter_id' => $this->chapterId,
            'payment_id' => $payment->id,
            'or_reference' => 'CEBOR-2026-000001',
            'so_id' => $this->so->id,
            'so_line_id' => $this->soLineId,
            'purpose' => 'release_coverage',
            'amount_php' => '1000.00',
            'consumed_release_coverage_php' => '0.00',
            'unconsumed_release_coverage_php' => '1000.00',
            'allocated_by' => ['user_id' => $this->financeId, 'display_name' => 'Efren Finance'],
            'allocated_at' => now('UTC'),
        ]);

        // Missing CHAPTER_HEAD DR reference_series -> 409 setup_blocked, action key remains unconsumed.
        $prepareKey = (string) Str::uuid();
        $this->asBrowserOfficer($this->dispatchId, $prepareKey)
            ->postJson($prepareUrl, $body)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'setup_blocked')
            ->assertJsonPath('setup_blockers.0.approval_owner', 'CHAPTER_HEAD');

        $this->seedDrSeriesPolicy();

        // 2. Prepare succeeds (3 units * 250 = 750.00 <= 1000.00; zero consumption in preview!).
        $prepared = $this->asBrowserOfficer($this->dispatchId, $prepareKey)
            ->postJson($prepareUrl, $body)
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'false')
            ->assertJsonPath('data.status', 'prepared')
            ->assertJsonPath('data.total_merchandise_value_php', '750.00')
            ->assertJsonPath('data.total_consumed_coverage_php', '0.00')
            ->assertJsonPath('data.line_coverages.0.consumed_coverage_php', '0.00')
            ->assertJsonPath('data.snapshot.target.purpose', 'customer_dr_acknowledgment');

        $releaseId = $prepared->json('data.id');
        $drRef = $prepared->json('data.dr_reference');
        $this->assertSame($releaseId, $prepared->json('data.snapshot.target.record_id'));

        // Replay returns identical response with X-Action-Replayed: true.
        $this->asBrowserOfficer($this->dispatchId, $prepareKey)
            ->postJson($prepareUrl, $body)
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'true')
            ->assertJsonPath('data.dr_reference', $drRef);

        // 3. Revise acknowledged release -> preserves dr_reference, increments version/material_version, transitions acknowledged -> invalidated with acknowledgment: null.
        CustomerRelease::whereKey($releaseId)->update([
            'status' => 'acknowledged',
            'version' => 2,
            'acknowledgment' => ['acknowledgment_id' => (string) Str::uuid()],
        ]);

        $reviseUrl = "/api/v1/chapters/{$this->chapterId}/customer-releases/{$releaseId}";
        $reviseBody = [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'expected_so_version' => 5,
            'expected_so_material_version' => 5,
            'recipient_name' => 'Mara Santos',
            'recipient_relationship' => 'authorized_representative',
            'recipient_id_presented' => 'PRC-2026-8812',
            'handed_over_at' => null,
            'acknowledged_at' => null,
            'recipient_accepts_partial' => true,
            'lines' => [[
                'so_line_id' => $this->soLineId,
                'reservation_id' => $this->reservationId,
                'release_quantity' => '2',
                'intervals' => [[
                    'lot_id' => $this->lotId,
                    'basis_segment_id' => $this->segmentId,
                    'offset_quantity' => '0',
                    'quantity' => '2',
                ]],
            ]],
            'reason' => 'Buyer picks up 2 units in Batch 1 (ADD-AC-05 invalidation).',
            'notes' => 'Reduced quantity invalidates prior signature.',
        ];

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->putJson($reviseUrl, $reviseBody)
            ->assertOk()
            ->assertJsonPath('data.status', 'invalidated')
            ->assertJsonPath('data.dr_reference', $drRef)
            ->assertJsonPath('data.version', 3)
            ->assertJsonPath('data.material_version', 2)
            ->assertJsonPath('data.total_merchandise_value_php', '500.00')
            ->assertJsonPath('data.acknowledgment', null);

        // 4. Cancel pre-post release requires non-blank reason, rejects posted with 409 already_posted.
        $cancelUrl = "/api/v1/chapters/{$this->chapterId}/customer-releases/{$releaseId}/cancel";
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson($cancelUrl, ['expected_version' => 3, 'expected_material_version' => 2, 'reason' => '   '])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_input');

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson($cancelUrl, ['expected_version' => 3, 'expected_material_version' => 2, 'reason' => 'Buyer postponed pickup.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled');

        CustomerRelease::whereKey($releaseId)->update(['status' => 'posted', 'handover_fence' => 'committed']);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson($cancelUrl, ['expected_version' => 4, 'expected_material_version' => 2, 'reason' => 'Attempt post-commit cancel'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'already_posted');

        $this->assertSame(['prepared', 'acknowledgment_invalidated', 'canceled'], CustomerReleaseHistory::where('release_id', $releaseId)->orderBy('sequence_no')->pluck('action')->all());
        $this->assertSame(3, DomainNotificationOutbox::where('event_name', 'stage3.customer-release.changed.v1')->count());
    }

    private function createOfficer(string $email, string $name, array $duties): string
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
            'chapter_id' => $this->chapterId,
            'user_id' => $user->id,
            'membership_status' => 'active',
            'version' => 1,
        ]);
        foreach ($duties as $duty) {
            DutyGrant::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $this->chapterId,
                'user_id' => $user->id,
                'duty_code' => $duty,
                'status' => 'active',
                'valid_from' => now()->subDay(),
                'version' => 1,
            ]);
        }

        return $user->id;
    }

    private function seedDrSeriesPolicy(): void
    {
        $id = (string) Str::uuid();
        $value = [
            'document_kind' => 'DR',
            'prefix' => 'CEBDR',
            'year_basis' => 'Asia/Manila',
            'sequence_width' => 6,
        ];
        PolicyRecord::create([
            'id' => $id,
            'aggregate_id' => $id,
            'chapter_id' => $this->chapterId,
            'policy_code' => 'reference_series',
            'policy_version' => 1,
            'rules_json' => $value,
            'effective_from' => now()->subHour(),
            'effective_until' => null,
        ]);
        AuditLog::create([
            'chapter_id' => $this->chapterId,
            'user_id' => $this->headId,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy',
            'entity_id' => $id,
            'details' => [
                'version' => 1,
                'subject_id' => null,
                'value_schema_reference' => '#/components/schemas/DrReferenceSeriesPolicyValue',
                'value_sha256' => CanonicalJson::sha256($value),
                'approvals' => [['authority' => 'CHAPTER_HEAD', 'approver_id' => $this->headId]],
            ],
        ]);
    }
}
