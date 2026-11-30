<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Notifications\NotificationSubjectRead;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OTPHP\TOTP;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3ASalesOrderLifecycleTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $origin = 'https://stage3.example.invalid';

    private string $chapterId;

    private string $salesOfficerId;

    private string $salesReviewerId;

    private string $purchasingId;

    private string $headId;

    private string $financeId;

    private string $unitId;

    private string $variantId;

    private User $operator;

    private string $operatorToken;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => $this->origin, 'app.key' => 'base64:'.base64_encode(random_bytes(32)), 'hashing.bcrypt.rounds' => 4]);

        $this->chapterId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3A-LIFE', 'name' => 'Cebu Chapter', 'status' => 'live', 'version' => 1]);

        $this->salesOfficerId = $this->createChapterUser('sales.officer@ysp.invalid', 'Sales Officer', ['SALES_OFFICER']);
        $this->salesReviewerId = $this->createChapterUser('sales.reviewer@ysp.invalid', 'Sales Reviewer', ['SALES_REVIEWER']);
        $this->purchasingId = $this->createChapterUser('purchasing@ysp.invalid', 'Purchasing Officer', ['PURCHASING']);
        $this->headId = $this->createChapterUser('head@ysp.invalid', 'Chapter Head', ['CHAPTER_HEAD']);
        $this->financeId = $this->createChapterUser('finance@ysp.invalid', 'Finance Officer', ['FINANCE']);

        // Controlled setup CLI operator
        $this->operator = User::create([
            'id' => (string) Str::uuid(),
            'public_id' => 'cli.operator@ysp.invalid',
            'name' => 'CLI Operator',
            'email' => 'cli.operator@ysp.invalid',
            'password_hash' => Hash::make('CorrectHorseBattery!1'),
            'status' => 'active',
            'version' => 1,
        ]);
        $this->operator->mfaCredential()->create([
            'secret' => '',
            'encrypted_seed' => TOTP::generate()->getSecret(),
            'is_confirmed' => true,
        ]);
        DB::table('chapter_setup_entitlements')->insert([
            'user_id' => $this->operator->id,
            'chapter_id' => $this->chapterId,
            'procedure_id' => 'recordPolicy',
            'starts_at' => now(),
        ]);
        $this->operatorToken = $this->issueOperatorToken($this->operator);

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
            'code' => 'ITEM-KIT',
            'name' => 'Starter Kit',
            'unit_id' => $this->unitId,
            'state' => 'active',
            'material_version' => 1,
        ]);

        $this->variantId = (string) Str::uuid();
        CatalogueVariant::create([
            'id' => $this->variantId,
            'chapter_id' => $this->chapterId,
            'item_id' => $itemId,
            'code' => 'VAR-KIT-01',
            'sku' => 'VAR-KIT-01',
            'name' => 'Starter Kit Standard',
            'label' => 'Starter Kit Standard',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);
    }

    /** @param list<string> $duties */
    private function createChapterUser(string $email, string $name, array $duties): string
    {
        $id = (string) Str::uuid();
        $user = User::create([
            'id' => $id,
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
                'version' => 1,
            ]);
        }

        return $id;
    }

    private function issueOperatorToken(User $operator): string
    {
        $csrf = $this->call('GET', $this->origin.'/api/v1/auth/csrf', server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'])->assertNoContent();
        $signIn = $this->authCall('sign-in', $csrf, ['login' => $operator->email, 'password' => 'CorrectHorseBattery!1'])->assertOk();
        $seed = $operator->mfaCredential()->sole()->encrypted_seed;
        $full = $this->authCall('authenticator/challenge', $signIn, [
            'authenticator_code' => TOTP::createFromSecret($seed)->at(now()->timestamp),
        ])->assertOk();

        return $full->getCookie('ysp_session', false)->getValue();
    }

    private function authCall(string $operation, TestResponse $browser, array $body): TestResponse
    {
        return $this->call(
            'POST',
            $this->origin.'/api/v1/auth/'.$operation,
            cookies: ['ysp_session' => $browser->getCookie('ysp_session', false)->getValue()],
            server: [
                'HTTP_ORIGIN' => $this->origin,
                'HTTP_X_ACTION_KEY' => (string) Str::uuid(),
                'HTTP_X_XSRF_TOKEN' => $browser->getCookie('XSRF-TOKEN', false)->getValue(),
                'CONTENT_TYPE' => 'application/json',
            ],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    private function runRecordPolicy(
        string $settingKey,
        string $ownership,
        string $schema,
        ?string $subjectId,
        array $value,
        string $approverId,
        string $authority,
    ): array {
        $targetId = (string) Str::uuid();
        $intent = [
            'procedure_id' => 'recordPolicy',
            'action_key' => (string) Str::uuid(),
            'operator_id' => $this->operator->id,
            'chapter_id' => $this->chapterId,
            'target_id' => $targetId,
            'expected_version' => 0,
            'reason' => 'Approved Stage 3 setup',
            'input' => [
                'setting_key' => $settingKey,
                'subject_id' => $subjectId,
                'ownership' => $ownership,
                'value_schema_reference' => '#/components/schemas/'.$schema,
                'value' => CanonicalJson::encode($value),
                'effective_from' => now()->addMinute()->toISOString(),
                'effective_until' => null,
            ],
            'approvals' => [],
        ];
        $approval = [
            'id' => (string) Str::uuid(),
            'approver_id' => $approverId,
            'authority' => $authority,
            'approved_at' => now()->toISOString(),
            'evidence_reference' => 'decision:'.Str::uuid(),
        ];
        AuditLog::create([
            'id' => $approval['id'],
            'chapter_id' => $this->chapterId,
            'user_id' => $approverId,
            'action' => 'setup:approval',
            'entity_type' => 'recordPolicy',
            'entity_id' => $targetId,
            'details' => [
                'approval' => $approval,
                'intent_sha256' => CanonicalJson::sha256(array_diff_key($intent, ['action_key' => true, 'approvals' => true])),
            ],
        ]);
        $intent['approvals'] = [$approval];

        $tester = new CommandTester(Artisan::all()['app:record-policy']);
        $tester->setInputs([$this->operatorToken]);
        $tester->execute(['--payload' => json_encode($intent, JSON_THROW_ON_ERROR)], ['interactive' => true]);
        $lines = explode("\n", trim($tester->getDisplay(true)));

        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $value */
    private function seedPolicyFixture(
        string $settingKey,
        string $ownership,
        string $schema,
        ?string $subjectId,
        array $value,
        string $approverId,
    ): array {
        $id = (string) Str::uuid();
        PolicyRecord::create([
            'id' => $id,
            'aggregate_id' => $id,
            'chapter_id' => $this->chapterId,
            'policy_code' => $settingKey,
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
                'approvals' => [['authority' => $ownership, 'approver_id' => $approverId]],
            ],
        ]);

        return ['target_id' => $id];
    }

    public function test_cli_setup_policy_validation_submit_blockers_discount_caps_revise_history_version_and_print(): void
    {
        // Seed contract-compatible Stage 3 policies (Leader 3 owns CLI recordPolicy schema additions) + reused Stage 1 policies via CLI
        $soSeries = $this->seedPolicyFixture('reference_series', 'CHAPTER_HEAD', 'SoReferenceSeriesPolicyValue', null, [
            'document_kind' => 'SO', 'prefix' => 'YSPSO', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila',
        ], $this->headId);

        $soPolicy = $this->seedPolicyFixture('so_sales_policy', 'FINANCE', 'SoSalesPolicyValue', null, [
            'max_preparer_discount_percent' => '5.00',
            'max_reviewer_discount_percent' => '15.00',
            'require_reason_above_discount_percent' => '2.00',
            'allow_unapproved_price_override' => false,
            'require_independent_so_review' => true,
            'default_pickup_window_days' => 3,
            'allow_custom_pickup_deadline' => false,
        ], $this->financeId);

        $qtyPol = $this->runRecordPolicy('quantity_scale', 'operational', 'CatalogueQuantityPolicyValue', $this->variantId, [
            'unit_id' => $this->unitId, 'quantity_kind' => 'piece', 'quantity_scale' => 0,
        ], $this->headId, 'CHAPTER_HEAD');
        $this->assertSame('committed', $qtyPol['outcome']);

        // Omit price policy first to test 409 setup_blocked on submit
        $this->travel(2)->minutes();

        $buyer = Buyer::create([
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'status' => 'active',
            'display_name' => 'St. Luke Parish <b>XSS</b>',
            'name' => 'St. Luke Parish <b>XSS</b>',
            'organization_name' => 'Parish Youth',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->salesOfficerId,
        ]);

        $draft = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders", [
                'buyer_id' => $buyer->id,
                'buyer_material_version' => 1,
                'order_kind' => 'preorder',
                'pickup_deadline_at' => null,
                'notes' => 'Initial draft',
                'lines' => [[
                    'variant_id' => $this->variantId,
                    'unit_id' => $this->unitId,
                    'ordered_quantity' => '4',
                    'discount_percent' => '10.00',
                    'discount_reason' => null,
                    'notes' => null,
                ]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.price_policy_status', 'unpriced')
            ->assertJsonPath('data.so_reference', null)
            ->json('data');

        $soId = $draft['id'];

        // Missing price policy -> 409 setup_blocked
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/submit", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'notes' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'setup_blocked');

        // Record variant price policy now -> next submit hits discount_policy_exceeded (10% > 5% preparer cap)
        $pricePol = $this->runRecordPolicy('price', 'financial', 'CataloguePricePolicyValue', $this->variantId, [
            'currency' => 'PHP', 'amount' => '100.00',
        ], $this->financeId, 'FINANCE');
        $this->assertSame('committed', $pricePol['outcome']);
        $this->travel(2)->minutes();

        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/submit", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'notes' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'discount_policy_exceeded');

        // Replace draft with 5% discount WITH missing reason (> 2% threshold) -> still discount_policy_exceeded
        $v2 = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->putJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'buyer_id' => $buyer->id,
                'buyer_material_version' => 1,
                'order_kind' => 'preorder',
                'pickup_deadline_at' => null,
                'notes' => 'Discount without reason',
                'lines' => [[
                    'variant_id' => $this->variantId,
                    'unit_id' => $this->unitId,
                    'ordered_quantity' => '4',
                    'discount_percent' => '5.00',
                    'discount_reason' => null,
                    'notes' => null,
                ]],
            ])
            ->assertOk()
            ->json('data');

        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/submit", [
                'expected_version' => $v2['version'],
                'expected_material_version' => $v2['material_version'],
                'notes' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'discount_policy_exceeded');

        // Provide discount reason -> submit binds price policy & totals & reference
        $v3 = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->putJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}", [
                'expected_version' => $v2['version'],
                'expected_material_version' => $v2['material_version'],
                'buyer_id' => $buyer->id,
                'buyer_material_version' => 1,
                'order_kind' => 'preorder',
                'pickup_deadline_at' => null,
                'notes' => 'Valid discount reason',
                'lines' => [[
                    'variant_id' => $this->variantId,
                    'unit_id' => $this->unitId,
                    'ordered_quantity' => '4',
                    'discount_percent' => '5.00',
                    'discount_reason' => 'Approved chapter bulk tier.',
                    'notes' => null,
                ]],
            ])
            ->assertOk()
            ->json('data');

        $submitUrl = "/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/submit";
        $submitInput = ['expected_version' => $v3['version'], 'expected_material_version' => $v3['material_version'], 'notes' => null];
        $snapshots = [];
        foreach (['action_receipts', 'sales_order_history', 'domain_notification_outbox', 'reference_sequences'] as $table) {
            $snapshots[$table] = DB::table($table)->count();
        }
        $salesGrant = DutyGrant::where('user_id', $this->salesOfficerId)->where('duty_code', 'SALES_OFFICER')->firstOrFail();
        foreach ([
            [$buyer, ['status' => 'archived'], ['status' => 'active'], 409, 'invalid_transition'],
            [$buyer, ['material_version' => 2], ['material_version' => 1], 409, 'material_version_conflict'],
            [CatalogueVariant::findOrFail($this->variantId), ['state' => 'retired'], ['state' => 'active'], 422, 'invalid_input'],
            [CatalogueUnit::findOrFail($this->unitId), ['state' => 'retired'], ['state' => 'active'], 422, 'invalid_input'],
            [$salesGrant, ['status' => 'revoked'], ['status' => 'active'], 403, 'duty_denied'],
        ] as [$record, $changed, $restored, $status, $error]) {
            $record->update($changed);
            $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
                ->postJson($submitUrl, $submitInput)->assertStatus($status)->assertJsonPath('error.code', $error);
            $record->update($restored);
            $unchanged = SalesOrder::findOrFail($soId);
            $this->assertSame('draft', $unchanged->status);
            $this->assertSame($v3['version'], $unchanged->version);
            $this->assertNull($unchanged->so_reference);
            foreach ($snapshots as $table => $count) {
                $this->assertDatabaseCount($table, $count);
            }
        }

        $submitted = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/submit", [
                'expected_version' => $v3['version'],
                'expected_material_version' => $v3['material_version'],
                'notes' => 'First submit',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_review')
            ->assertJsonPath('data.price_policy_status', 'bound_from_stage1_price')
            ->assertJsonPath('data.gross_total_php', '400.00')
            ->assertJsonPath('data.discount_total_php', '20.00')
            ->assertJsonPath('data.net_total_php', '380.00')
            ->assertJsonPath('data.so_sales_policy_id', $soPolicy['target_id'])
            ->assertJsonPath('data.lines.0.price_policy_id', $pricePol['target_id'])
            ->json('data');

        $soRef = $submitted['so_reference'];
        $this->assertStringStartsWith('YSPSO-', $soRef);
        $this->assertNotNull($submitted['pickup_deadline_at']);

        // Return -> revise -> resubmit (pickup_deadline_at already bound, allow_custom_pickup_deadline=false still works)
        $returned = $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/review", [
                'expected_version' => $submitted['version'],
                'expected_material_version' => $submitted['material_version'],
                'decision' => 'return',
                'reason' => 'Adjust note.',
            ])
            ->assertOk()
            ->json('data');

        $revised = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/revise", [
                'expected_version' => $returned['version'],
                'expected_material_version' => $returned['material_version'],
                'reason' => 'Reopening for edit.',
            ])
            ->assertOk()
            ->json('data');

        $resubmitted = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/submit", [
                'expected_version' => $revised['version'],
                'expected_material_version' => $revised['material_version'],
                'notes' => 'Resubmit note.',
            ])
            ->assertOk()
            ->assertJsonPath('data.so_reference', $soRef)
            ->json('data');

        $approved = $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/review", [
                'expected_version' => $resubmitted['version'],
                'expected_material_version' => $resubmitted['material_version'],
                'decision' => 'approve',
                'reason' => null,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->json('data');

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/financial-summary")
            ->assertOk()
            ->assertJsonPath('data.so_id', $soId)
            ->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('data.so_reference', $soRef)
            ->assertJsonPath('data.so_status', 'approved')
            ->assertJsonPath('data.currency', 'PHP')
            ->assertJsonPath('data.sales_invoice', null)
            ->assertJsonPath('data.total_verified_received_php', '0.00')
            ->assertJsonPath('data.verified_official_receipts', []);

        // History, immutable version snapshot, related, print HTML escaping + headers, outbox & NotificationSubjectRead
        $historyEntry = $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/history")
            ->assertOk()
            ->assertJsonPath('data.0.to_status', 'approved')
            ->json('data.0');
        $this->assertEqualsCanonicalizing([
            'id', 'version', 'material_version', 'action', 'from_status', 'to_status',
            'actor', 'reason', 'so_reference', 'occurred_at',
        ], array_keys($historyEntry));

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/versions/1")
            ->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.version', 1);

        $relatedEntry = $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/related")
            ->assertOk()
            ->assertJsonPath('data.0.kind', 'buyer')
            ->assertJsonPath('data.0.id', $buyer->id)
            ->json('data.0');
        $this->assertEqualsCanonicalizing([
            'kind', 'id', 'so_line_id', 'reference', 'material_version', 'state', 'linked_demand_canceled',
        ], array_keys($relatedEntry));
        $this->assertEqualsCanonicalizing([
            'id', 'chapter_id', 'so_reference', 'buyer_id', 'buyer_snapshot', 'order_kind', 'status',
            'version', 'material_version', 'pickup_deadline_at', 'currency', 'gross_total_php',
            'discount_total_php', 'net_total_php', 'price_policy_status', 'so_sales_policy_id',
            'so_sales_policy_version', 'prepared_by', 'reviewed_by', 'reviewed_at', 'review_decision',
            'review_reason', 'canceled_by', 'canceled_at', 'cancellation_reason', 'acceptance_summary',
            'lines', 'reservations', 'financial_resolution_status', 'blocks_so_closure',
            'financial_resolution_obligations', 'notes', 'created_at', 'updated_at',
        ], array_keys($approved));
        $this->assertEqualsCanonicalizing([
            'id', 'line_number', 'variant_id', 'unit_id', 'quantity_scale', 'ordered_quantity',
            'reserved_quantity', 'shortage_quantity', 'accepted_backorder_quantity', 'fulfilled_quantity',
            'canceled_quantity', 'demand_state', 'approved_unit_price_php', 'price_policy_id',
            'price_policy_version', 'discount_percent', 'discount_reason', 'effective_unit_price_php',
            'line_net_php', 'rsv_01_expires_at', 'rsv_04_funding_expires_at', 'notes',
        ], array_keys($approved['lines'][0]));

        $print = $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soId}/print")
            ->assertOk();
        $this->assertStringContainsString('text/html', (string) $print->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $print->headers->get('Cache-Control'));
        $this->assertNotEmpty($print->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $print->headers->get('X-Content-Type-Options'));
        $html = (string) $print->getContent();
        $this->assertStringContainsString('&lt;b&gt;XSS&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>XSS</b>', $html);

        $event = DomainNotificationOutbox::where('event_name', 'stage3.sales-order.changed.v1')
            ->where('resource_id', $soId)
            ->orderByDesc('resource_version')
            ->firstOrFail();
        $this->assertSame((int) $approved['version'], (int) $event->resource_version);
        $subjectRead = app(NotificationSubjectRead::class);
        $this->assertTrue($subjectRead->allows(User::findOrFail($this->purchasingId), $event));
    }
}
