<?php

namespace Tests\Feature\Stage3;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class SalesInvoiceTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $salesId;

    private string $financeId;

    private string $soId;

    private string $soLineId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chapterId = (string) Str::uuid();
        Chapter::create([
            'id' => $this->chapterId,
            'code' => 'CEB-SI',
            'name' => 'Cebu Chapter',
            'status' => 'live',
            'version' => 1,
        ]);

        $this->salesId = $this->createOfficer('sales.si@example.invalid', 'Glenn Sales', ['SALES_OFFICER']);
        $this->financeId = $this->createOfficer('finance.si@example.invalid', 'Efren Finance', ['FINANCE']);

        $buyer = Buyer::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'name' => 'Cebu Youth Cooperative',
            'organization_name' => 'Cebu Youth Cooperative Inc.',
            'status' => 'active',
            'buyer_type' => 'external',
            'version' => 1,
            'material_version' => 1,
        ]);

        $so = SalesOrder::create([
            'chapter_id' => $this->chapterId,
            'so_number' => 'CEBSO-2026-000001',
            'so_reference' => 'CEBSO-2026-000001',
            'buyer_id' => $buyer->id,
            'order_kind' => 'mixed',
            'order_date' => '2026-11-30',
            'target_delivery_date' => '2026-12-05',
            'status' => 'approved',
            'buyer_acceptance_status' => 'ACCEPTED',
            'version' => 3,
            'material_version' => 2,
            'created_by' => $this->salesId,
            'approved_by' => $this->financeId,
        ]);
        $this->soId = $so->id;

        $soLine = SalesOrderLine::create([
            'so_id' => $so->id,
            'line_number' => 1,
            'variant_id' => (string) Str::uuid(),
            'unit_id' => (string) Str::uuid(),
            'quantity_scale' => 0,
            'ordered_quantity' => 8,
            'reserved_quantity' => 5,
            'available_quantity' => '5',
            'backordered_quantity' => 3,
            'shortage_quantity' => '3',
            'accepted_backorder_quantity' => '3',
            'unit_price' => '250.00',
            'approved_unit_price_php' => '250.00',
            'discount_percent' => '0.00',
            'discount_amount_php' => '0.00',
            'effective_unit_price_php' => '250.00',
            'line_gross_php' => '2000.00',
            'line_total' => '2000.00',
            'line_net_php' => '2000.00',
            'demand_state' => 'backorder_accepted',
            'material_version' => 2,
        ]);
        $this->soLineId = $soLine->id;
    }

    public function test_issue_adjust_list_read_history_related_and_print_sales_invoice(): void
    {
        $issueUrl = "/api/v1/chapters/{$this->chapterId}/sales-orders/{$this->soId}/sales-invoices";
        $actionKey = (string) Str::uuid();
        $issueBody = [
            'expected_so_version' => 3,
            'expected_so_material_version' => 2,
            'notes' => 'Full-order SI separating 5 available and 3 backordered units.',
        ];

        // 1. Missing FINANCE SI reference_series blocks issue with 409 setup_blocked and leaves action key unconsumed.
        $this->asBrowserOfficer($this->salesId, $actionKey)
            ->postJson($issueUrl, $issueBody)
            ->assertStatus(409)
            ->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('error.code', 'setup_blocked')
            ->assertJsonPath('failed_intent_committed', false)
            ->assertJsonPath('setup_blockers.0.approval_owner', 'FINANCE');

        $this->seedSiSeriesPolicy();

        // 2. Issuing with same key after policy setup commits cleanly.
        $created = $this->asBrowserOfficer($this->salesId, $actionKey)
            ->postJson($issueUrl, $issueBody)
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'false')
            ->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('data.original_invoice_total_php', '2000.00')
            ->assertJsonPath('data.adjustments_total_php', '0.00')
            ->assertJsonPath('data.net_invoice_due_php', '2000.00')
            ->assertJsonPath('data.is_proof_of_payment', false)
            ->assertJsonPath('data.authorizes_release', false)
            ->assertJsonPath('data.lines.0.available_quantity', '5')
            ->assertJsonPath('data.lines.0.backordered_quantity', '3');

        $siId = $created->json('data.id');
        $siLineId = $created->json('data.lines.0.id');
        $this->assertDatabaseHas('domain_notification_outbox', [
            'chapter_id' => $this->chapterId,
            'event_name' => 'stage3.sales-invoice.changed.v1',
            'resource_id' => $siId,
        ]);

        // Replay returns exact payload with X-Action-Replayed: true; altered body triggers 409 action_key_conflict.
        $this->asBrowserOfficer($this->salesId, $actionKey)
            ->postJson($issueUrl, $issueBody)
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'true')
            ->assertJsonPath('data.id', $siId);

        $this->asBrowserOfficer($this->salesId, $actionKey)
            ->postJson($issueUrl, ['notes' => 'Altered'] + $issueBody)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'action_key_conflict');

        // 3. Sales Officer cannot adjust SI (FINANCE|CHAPTER_HEAD only); blank reason -> 422; Finance adjustment succeeds.
        $adjustUrl = "/api/v1/chapters/{$this->chapterId}/sales-invoices/{$siId}/adjustments";
        $adjustBody = [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'kind' => 'unfunded_backorder_lapse',
            'reason' => 'Unfunded 3-unit backorder lapsed after 48-hour RSV-04 deadline.',
            'lines' => [[
                'si_line_id' => $siLineId,
                'quantity_reduced' => '3',
                'adjustment_amount_php' => '-750.00',
            ]],
        ];

        $this->asBrowserOfficer($this->salesId, (string) Str::uuid())
            ->postJson($adjustUrl, $adjustBody)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'duty_denied');

        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson($adjustUrl, ['reason' => '   '] + $adjustBody)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_input');

        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson($adjustUrl, $adjustBody)
            ->assertOk()
            ->assertJsonPath('data.status', 'adjusted')
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.material_version', 2)
            ->assertJsonPath('data.original_invoice_total_php', '2000.00')
            ->assertJsonPath('data.adjustments_total_php', '-750.00')
            ->assertJsonPath('data.net_invoice_due_php', '1250.00')
            ->assertJsonPath('data.adjustments.0.immutable', true);

        $this->assertSame(2, DomainNotificationOutbox::where('event_name', 'stage3.sales-invoice.changed.v1')->count());

        // 4. Read, List, History, Related, Print.
        $this->asBrowserOfficer($this->salesId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-invoices?status=adjusted&eligible_for=payment&so_id={$this->soId}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $siId);

        $this->asBrowserOfficer($this->salesId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-invoices/{$siId}")
            ->assertOk()
            ->assertJsonPath('data.net_invoice_due_php', '1250.00');

        $history = $this->asBrowserOfficer($this->salesId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-invoices/{$siId}/history")
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $this->assertSame(['adjustment_recorded', 'issued'], array_column($history->json('data'), 'action'));

        $this->asBrowserOfficer($this->salesId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-invoices/{$siId}/related")
            ->assertOk()
            ->assertJsonPath('data.0.kind', 'sales_order')
            ->assertJsonPath('data.0.id', $this->soId);

        $this->asBrowserOfficer($this->salesId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-invoices/{$siId}/print")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('is_proof_of_payment=false, authorizes_release=false');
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

    private function seedSiSeriesPolicy(): void
    {
        $id = (string) Str::uuid();
        $value = [
            'document_kind' => 'SI',
            'prefix' => 'CEBSI',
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
            'user_id' => $this->financeId,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy',
            'entity_id' => $id,
            'details' => [
                'version' => 1,
                'subject_id' => null,
                'value_schema_reference' => '#/components/schemas/SiReferenceSeriesPolicyValue',
                'value_sha256' => CanonicalJson::sha256($value),
                'approvals' => [['authority' => 'FINANCE', 'approver_id' => $this->financeId]],
            ],
        ]);
    }
}
