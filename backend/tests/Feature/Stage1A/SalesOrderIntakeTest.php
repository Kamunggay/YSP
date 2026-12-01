<?php

namespace Tests\Feature\Stage1A;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\PolicyRecord;
use App\Models\User;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class SalesOrderIntakeTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $foreignChapterId;

    private string $officerId;

    private string $reviewerId;

    private string $headId;

    private string $financeId;

    private string $unitId;

    private string $itemId;

    private string $shirtVariantId;

    private string $capVariantId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chapterId = (string) Str::uuid();
        $this->foreignChapterId = (string) Str::uuid();
        $this->officerId = (string) Str::uuid();
        $this->reviewerId = (string) Str::uuid();
        $this->headId = (string) Str::uuid();
        $this->financeId = (string) Str::uuid();
        $this->unitId = (string) Str::uuid();
        $this->itemId = (string) Str::uuid();
        $this->shirtVariantId = (string) Str::uuid();
        $this->capVariantId = (string) Str::uuid();

        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-01', 'name' => 'Cebu Chapter', 'status' => 'live', 'version' => 1]);
        Chapter::create(['id' => $this->foreignChapterId, 'code' => 'MNL-01', 'name' => 'Manila Chapter', 'status' => 'live', 'version' => 1]);

        foreach ([
            $this->officerId => ['sales.officer@example.invalid', 'Sales Officer', ['SALES_OFFICER']],
            $this->reviewerId => ['sales.reviewer@example.invalid', 'Sales Reviewer', ['SALES_REVIEWER']],
            $this->headId => ['head@example.invalid', 'Chapter Head', ['CHAPTER_HEAD']],
            $this->financeId => ['finance@example.invalid', 'Finance Officer', ['FINANCE']],
        ] as $uid => [$email, $name, $duties]) {
            User::create([
                'id' => $uid,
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
                'user_id' => $uid,
                'membership_status' => 'active',
                'version' => 1,
            ]);
            foreach ($duties as $duty) {
                DutyGrant::create([
                    'id' => (string) Str::uuid(),
                    'chapter_id' => $this->chapterId,
                    'user_id' => $uid,
                    'duty_code' => $duty,
                    'status' => 'active',
                    'is_alternate' => false,
                    'valid_from' => now()->subDay(),
                    'version' => 1,
                ]);
            }
        }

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

        CatalogueItem::create([
            'id' => $this->itemId,
            'chapter_id' => $this->chapterId,
            'code' => 'ITEM-MERCH',
            'name' => 'YSP Merch',
            'unit_id' => $this->unitId,
            'state' => 'active',
            'material_version' => 1,
        ]);

        CatalogueVariant::create([
            'id' => $this->shirtVariantId,
            'chapter_id' => $this->chapterId,
            'item_id' => $this->itemId,
            'code' => 'VAR-SHIRT-M-BLU',
            'sku' => 'VAR-SHIRT-M-BLU',
            'name' => 'Shirt M Blue',
            'label' => 'Shirt M Blue',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);

        CatalogueVariant::create([
            'id' => $this->capVariantId,
            'chapter_id' => $this->chapterId,
            'item_id' => $this->itemId,
            'code' => 'VAR-CAP-BLK',
            'sku' => 'VAR-CAP-BLK',
            'name' => 'Cap Black',
            'label' => 'Cap Black',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);

        $this->seedSoPolicies();
    }

    private function seedSoPolicies(): void
    {
        $records = [
            ['reference_series', 'CHAPTER_HEAD', 'SoReferenceSeriesPolicyValue', null, [
                'document_kind' => 'SO', 'prefix' => 'CEBSO', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila',
            ], $this->headId],
            ['so_sales_policy', 'FINANCE', 'SoSalesPolicyValue', null, [
                'max_preparer_discount_percent' => '10.00',
                'max_reviewer_discount_percent' => '25.00',
                'require_reason_above_discount_percent' => '5.00',
                'allow_unapproved_price_override' => false,
                'require_independent_so_review' => true,
                'default_pickup_window_days' => 3,
                'allow_custom_pickup_deadline' => false,
            ], $this->financeId],
            ['quantity_scale', 'CHAPTER_HEAD', 'CatalogueQuantityPolicyValue', $this->shirtVariantId, ['unit_id' => $this->unitId, 'quantity_kind' => 'piece', 'quantity_scale' => 0], $this->headId],
            ['price', 'FINANCE', 'CataloguePricePolicyValue', $this->shirtVariantId, ['currency' => 'PHP', 'amount' => '250.00'], $this->financeId],
            ['quantity_scale', 'CHAPTER_HEAD', 'CatalogueQuantityPolicyValue', $this->capVariantId, ['unit_id' => $this->unitId, 'quantity_kind' => 'piece', 'quantity_scale' => 0], $this->headId],
            ['price', 'FINANCE', 'CataloguePricePolicyValue', $this->capVariantId, ['currency' => 'PHP', 'amount' => '120.00'], $this->financeId],
        ];

        foreach ($records as [$key, $owner, $schema, $subjectId, $value, $approverId]) {
            $id = (string) Str::uuid();
            PolicyRecord::create([
                'id' => $id,
                'aggregate_id' => $id,
                'chapter_id' => $this->chapterId,
                'policy_code' => $key,
                'policy_version' => 1,
                'rules_json' => $value,
                'effective_from' => now()->subDay(),
                'effective_until' => null,
            ]);
            AuditLog::create([
                'chapter_id' => $this->chapterId,
                'user_id' => $approverId,
                'action' => 'controlled:recordPolicy',
                'entity_type' => 'policy',
                'entity_id' => $id,
                'details' => [
                    'version' => 1,
                    'subject_id' => $subjectId,
                    'value_schema_reference' => '#/components/schemas/'.$schema,
                    'value_sha256' => CanonicalJson::sha256($value),
                    'approvals' => [['authority' => $owner, 'approver_id' => $approverId]],
                ],
            ]);
        }
    }

    private function createBuyer(string $name = 'John Doe', ?string $org = 'Cebu Youth Org'): array
    {
        return $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/buyers", [
                'buyer_type' => 'external',
                'display_name' => $name,
                'organization_name' => $org,
                'contact_person' => 'Jane Doe',
                'phone' => '+639123456789',
                'email' => 'john.doe@example.com',
                'address' => '123 Mango Ave, Cebu City',
                'member_reference' => null,
                'notes' => null,
            ])
            ->assertCreated()
            ->json('data');
    }

    public function test_can_create_and_list_buyers(): void
    {
        $buyer = $this->createBuyer();
        $this->assertSame('John Doe', $buyer['display_name']);
        $this->assertSame('Cebu Youth Org', $buyer['organization_name']);
        $this->assertSame('active', $buyer['status']);

        $this->asBrowserOfficer($this->officerId)
            ->get("/api/v1/chapters/{$this->chapterId}/buyers?q=Cebu")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $buyer['id']);
    }

    public function test_can_create_draft_sales_order_with_lines_and_cross_chapter_buyer_rejected(): void
    {
        $buyer = $this->createBuyer('St. Peter Parish', 'Parish Council');

        $soResp = $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders", [
                'buyer_id' => $buyer['id'],
                'buyer_material_version' => 1,
                'order_kind' => 'standard',
                'pickup_deadline_at' => null,
                'notes' => 'Standard 48-hour reservation payment terms.',
                'lines' => [
                    [
                        'variant_id' => $this->shirtVariantId,
                        'unit_id' => $this->unitId,
                        'ordered_quantity' => '10',
                        'discount_percent' => '0.00',
                        'discount_reason' => null,
                        'notes' => null,
                    ],
                    [
                        'variant_id' => $this->capVariantId,
                        'unit_id' => $this->unitId,
                        'ordered_quantity' => '5',
                        'discount_percent' => '0.00',
                        'discount_reason' => null,
                        'notes' => null,
                    ],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.price_policy_status', 'unpriced')
            ->assertJsonPath('data.so_reference', null)
            ->assertJsonPath('data.version', 1)
            ->assertJsonCount(2, 'data.lines');

        $this->assertSame($this->officerId, $soResp->json('data.prepared_by.user_id'));

        $foreignBuyer = Buyer::create([
            'chapter_id' => $this->foreignChapterId,
            'buyer_type' => 'external',
            'status' => 'active',
            'display_name' => 'Manila Youth Assembly',
            'name' => 'Manila Youth Assembly',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->officerId,
        ]);

        $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders", [
                'buyer_id' => $foreignBuyer->id,
                'buyer_material_version' => 1,
                'order_kind' => 'standard',
                'pickup_deadline_at' => null,
                'notes' => null,
                'lines' => [[
                    'variant_id' => $this->shirtVariantId,
                    'unit_id' => $this->unitId,
                    'ordered_quantity' => '2',
                    'discount_percent' => '0.00',
                    'discount_reason' => null,
                    'notes' => null,
                ]],
            ])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');
    }

    public function test_submit_self_review_denial_return_revise_approve_and_cancel_lifecycle(): void
    {
        $buyer = $this->createBuyer('Grace Foundation', null);

        $created = $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders", [
                'buyer_id' => $buyer['id'],
                'buyer_material_version' => 1,
                'order_kind' => 'standard',
                'pickup_deadline_at' => null,
                'notes' => null,
                'lines' => [[
                    'variant_id' => $this->shirtVariantId,
                    'unit_id' => $this->unitId,
                    'ordered_quantity' => '10',
                    'discount_percent' => '0.00',
                    'discount_reason' => null,
                    'notes' => null,
                ]],
            ])
            ->assertCreated()
            ->json('data');

        $soId = $created['id'];
        $submitted = $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/submit", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'notes' => 'Ready for review',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.price_policy_status', 'bound_from_stage1_price')
            ->assertJsonPath('data.net_total_php', '2500.00')
            ->json('data');

        $soRef = $submitted['so_reference'];
        $this->assertStringStartsWith('CEBSO-', $soRef);

        // Even if the preparer also holds SALES_REVIEWER, self-review is blocked (GOV-07)
        DutyGrant::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'user_id' => $this->officerId,
            'duty_code' => 'SALES_REVIEWER',
            'status' => 'active',
            'is_alternate' => false,
            'valid_from' => now()->subDay(),
            'version' => 1,
        ]);

        $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/review", [
                'expected_version' => $submitted['version'],
                'expected_material_version' => $submitted['material_version'],
                'decision' => 'approve',
                'reason' => null,
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'independence_required');

        // Independent reviewer returns for revision
        $returned = $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/review", [
                'expected_version' => $submitted['version'],
                'expected_material_version' => $submitted['material_version'],
                'decision' => 'return',
                'reason' => 'Confirm quantity before approval.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'returned_for_revision')
            ->json('data');

        // Revise back to draft & resubmit preserving SO reference
        $revised = $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/revise", [
                'expected_version' => $returned['version'],
                'expected_material_version' => $returned['material_version'],
                'reason' => 'Confirmed quantity.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->json('data');

        $resubmitted = $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/submit", [
                'expected_version' => $revised['version'],
                'expected_material_version' => $revised['material_version'],
                'notes' => 'Resubmitted',
            ])
            ->assertOk()
            ->assertJsonPath('data.so_reference', $soRef)
            ->json('data');

        $approved = $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/review", [
                'expected_version' => $resubmitted['version'],
                'expected_material_version' => $resubmitted['material_version'],
                'decision' => 'approve',
                'reason' => null,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->json('data');

        // Filter list by status and buyer
        $this->asBrowserOfficer($this->officerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders?status=approved&buyer_id={$buyer['id']}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $soId);

        // Cancel cascades line demand_state to canceled
        $canceled = $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/cancel", [
                'expected_version' => $approved['version'],
                'expected_material_version' => $approved['material_version'],
                'reason' => 'Buyer requested cancellation.',
                'cancel_line_ids' => null,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.lines.0.demand_state', 'canceled')
            ->json('data');

        // Invalid transition: cannot cancel an already canceled SO
        $this->asBrowserOfficer($this->officerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/cancel", [
                'expected_version' => $canceled['version'],
                'expected_material_version' => $canceled['material_version'],
                'reason' => 'Duplicate cancel',
                'cancel_line_ids' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'invalid_transition');
    }
}
