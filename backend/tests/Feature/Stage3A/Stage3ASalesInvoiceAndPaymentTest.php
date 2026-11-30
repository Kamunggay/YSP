<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3A;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Services\Notifications\NotificationSubjectRead;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3ASalesInvoiceAndPaymentTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $origin = 'https://stage3a-pay.example.invalid';

    private string $chapterId;

    private string $secondChapterId;

    private string $salesOfficerId;

    private string $headId;

    private string $financeId;

    private string $financeSecondId;

    private string $dispatchId;

    private string $reviewerId;

    private string $cashAccountId;

    private string $gcashAccountId;

    private string $unitId;

    private string $variantId;

    private User $operator;

    private string $operatorToken;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('evidence');
        $this->browserOrigin = $this->origin;
        config(['app.url' => $this->origin, 'app.key' => 'base64:'.base64_encode(random_bytes(32)), 'hashing.bcrypt.rounds' => 4]);
        app('url')->useOrigin($this->origin);
        app('url')->forceScheme('https');

        $this->chapterId = (string) Str::uuid();
        $this->secondChapterId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3A-PAY', 'name' => 'Cebu Chapter', 'status' => 'live', 'version' => 1]);
        Chapter::create(['id' => $this->secondChapterId, 'code' => 'DVO-3A-PAY', 'name' => 'Davao Chapter', 'status' => 'live', 'version' => 1]);

        $this->salesOfficerId = $this->createUser($this->chapterId, 'sales.pay@ysp.invalid', 'Glenn Sales', ['SALES_OFFICER']);
        $this->headId = $this->createUser($this->chapterId, 'head.pay@ysp.invalid', 'Carla Head', ['CHAPTER_HEAD']);
        $this->financeId = $this->createUser($this->chapterId, 'fin1.pay@ysp.invalid', 'Efren Finance', ['FINANCE']);
        $this->financeSecondId = $this->createUser($this->chapterId, 'fin2.pay@ysp.invalid', 'Liza Finance', ['FINANCE']);
        $this->dispatchId = $this->createUser($this->chapterId, 'disp.pay@ysp.invalid', 'Diego Dispatch', ['DISPATCH']);
        $this->reviewerId = $this->createUser($this->chapterId, 'rev.pay@ysp.invalid', 'Nadia Reviewer', ['INDEPENDENT_REVIEWER']);

        // Grant financeSecondId and salesOfficerId access to secondChapterId to test cross-chapter duplicate OR ref
        ChapterMembership::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->secondChapterId, 'user_id' => $this->financeSecondId, 'membership_status' => 'active', 'version' => 1]);
        DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->secondChapterId, 'user_id' => $this->financeSecondId, 'duty_code' => 'FINANCE', 'status' => 'active', 'is_alternate' => false, 'valid_from' => now()->subDay(), 'version' => 1]);
        ChapterMembership::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->secondChapterId, 'user_id' => $this->salesOfficerId, 'membership_status' => 'active', 'version' => 1]);
        DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->secondChapterId, 'user_id' => $this->salesOfficerId, 'duty_code' => 'SALES_OFFICER', 'status' => 'active', 'is_alternate' => false, 'valid_from' => now()->subDay(), 'version' => 1]);

        $this->operator = User::create([
            'id' => (string) Str::uuid(),
            'public_id' => 'op.pay@ysp.invalid',
            'name' => 'Setup Operator',
            'email' => 'op.pay@ysp.invalid',
            'password_hash' => Hash::make('CorrectHorseBattery!1'),
            'status' => 'active',
            'version' => 1,
        ]);
        $this->operator->mfaCredential()->create([
            'secret' => '',
            'encrypted_seed' => TOTP::generate()->getSecret(),
            'is_confirmed' => true,
        ]);
        foreach ([$this->chapterId, $this->secondChapterId] as $ch) {
            DB::table('chapter_setup_entitlements')->insert([
                'user_id' => $this->operator->id,
                'chapter_id' => $ch,
                'procedure_id' => 'recordPolicy',
                'starts_at' => now(),
            ]);
        }
        $this->operatorToken = $this->issueOperatorToken($this->operator);

        $this->unitId = (string) Str::uuid();
        CatalogueUnit::create(['id' => $this->unitId, 'chapter_id' => $this->chapterId, 'code' => 'PCS', 'name' => 'Pieces', 'quantity_kind' => 'piece', 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1]);
        $itemId = (string) Str::uuid();
        CatalogueItem::create(['id' => $itemId, 'chapter_id' => $this->chapterId, 'code' => 'ITEM-P', 'name' => 'Kit', 'unit_id' => $this->unitId, 'state' => 'active', 'material_version' => 1]);
        $this->variantId = (string) Str::uuid();
        CatalogueVariant::create(['id' => $this->variantId, 'chapter_id' => $this->chapterId, 'item_id' => $itemId, 'code' => 'VAR-P', 'sku' => 'VAR-P', 'name' => 'Kit 01', 'label' => 'Kit 01', 'unit_id' => $this->unitId, 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1]);
        CatalogueLocation::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'LOC-P', 'name' => 'Main Room', 'kind' => 'stockroom', 'state' => 'active', 'material_version' => 1]);

        $this->cashAccountId = (string) Str::uuid();
        $this->gcashAccountId = (string) Str::uuid();
        $this->seedPoliciesFor($this->chapterId, 'CEB', $this->financeId);
        $this->seedPoliciesFor($this->secondChapterId, 'DVO', $this->financeSecondId);
        $this->travel(2)->minutes();
    }

    private function createUser(string $chapterId, string $email, string $name, array $duties): string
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
        ChapterMembership::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapterId, 'user_id' => $id, 'membership_status' => 'active', 'version' => 1]);
        foreach ($duties as $duty) {
            DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapterId, 'user_id' => $id, 'duty_code' => $duty, 'status' => 'active', 'is_alternate' => false, 'valid_from' => now()->subDay(), 'version' => 1]);
        }

        return $id;
    }

    private function issueOperatorToken(User $operator): string
    {
        $csrf = $this->call('GET', $this->origin.'/api/v1/auth/csrf', server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'])->assertNoContent();
        $signIn = $this->call(
            'POST',
            $this->origin.'/api/v1/auth/sign-in',
            cookies: ['ysp_session' => $csrf->getCookie('ysp_session', false)->getValue()],
            server: [
                'HTTP_ORIGIN' => $this->origin,
                'HTTP_X_ACTION_KEY' => (string) Str::uuid(),
                'HTTP_X_XSRF_TOKEN' => $csrf->getCookie('XSRF-TOKEN', false)->getValue(),
                'CONTENT_TYPE' => 'application/json',
            ],
            content: json_encode(['login' => $operator->email, 'password' => 'CorrectHorseBattery!1'], JSON_THROW_ON_ERROR),
        )->assertOk();
        $seed = $operator->mfaCredential()->sole()->encrypted_seed;
        $full = $this->call(
            'POST',
            $this->origin.'/api/v1/auth/authenticator/challenge',
            cookies: ['ysp_session' => $signIn->getCookie('ysp_session', false)->getValue()],
            server: [
                'HTTP_ORIGIN' => $this->origin,
                'HTTP_X_ACTION_KEY' => (string) Str::uuid(),
                'HTTP_X_XSRF_TOKEN' => $signIn->getCookie('XSRF-TOKEN', false)->getValue(),
                'CONTENT_TYPE' => 'application/json',
            ],
            content: json_encode(['authenticator_code' => TOTP::createFromSecret($seed)->at(now()->timestamp)], JSON_THROW_ON_ERROR),
        )->assertOk();

        return $full->getCookie('ysp_session', false)->getValue();
    }

    private function seedPoliciesFor(string $chapterId, string $prefix, string $finId): void
    {
        $this->recordPolicy($chapterId, 'reference_series', 'financial', 'SiReferenceSeriesPolicyValue', ['document_kind' => 'SI', 'prefix' => "{$prefix}SI", 'sequence_width' => 6, 'year_basis' => 'Asia/Manila'], $finId);
        $this->recordPolicy($chapterId, 'reference_series', 'financial', 'OrReferenceSeriesPolicyValue', ['document_kind' => 'OR', 'prefix' => "{$prefix}OR", 'sequence_width' => 6, 'year_basis' => 'Asia/Manila'], $finId);
        $this->recordPolicy($chapterId, 'payment_accounts', 'financial', 'PaymentAccountsPolicyValue', [
            'accounts' => [
                [
                    'payment_account_id' => $this->cashAccountId,
                    'channel' => 'cash',
                    'account_code' => 'CASH_DESK',
                    'label' => 'Official Cash Desk',
                    'treasury_or_account_holder' => 'YSP Treasury',
                    'masked_account_number' => null,
                    'active' => true,
                ],
                [
                    'payment_account_id' => $this->gcashAccountId,
                    'channel' => 'gcash',
                    'account_code' => 'GCASH_OFFICIAL',
                    'label' => 'Official GCash',
                    'treasury_or_account_holder' => 'YSP Treasury',
                    'masked_account_number' => '****-***-0188',
                    'active' => true,
                ],
            ],
        ], $finId);
    }

    private function recordPolicy(string $chapterId, string $key, string $ownership, string $schema, array $value, string $approverId): void
    {
        $targetId = (string) Str::uuid();
        $intent = [
            'procedure_id' => 'recordPolicy',
            'action_key' => (string) Str::uuid(),
            'operator_id' => $this->operator->id,
            'chapter_id' => $chapterId,
            'target_id' => $targetId,
            'expected_version' => 0,
            'reason' => 'Seed finance policy.',
            'input' => [
                'setting_key' => $key,
                'subject_id' => null,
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
            'authority' => 'FINANCE',
            'approved_at' => now()->toISOString(),
            'evidence_reference' => 'decision:'.Str::uuid(),
        ];
        AuditLog::create([
            'id' => $approval['id'],
            'chapter_id' => $chapterId,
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

        $result = app(\App\Services\Authority\ControlledSetup::class)->execute(
            'recordPolicy', json_decode(json_encode($intent, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR), $this->operatorToken,
        );
        $this->assertSame('committed', $result['outcome'], json_encode($result));
    }

    /** @return array{so: SalesOrder, line: SalesOrderLine} */
    private function seedApprovedSo(string $chapterId, string $ref, string $qty = '4', string $shortage = '3'): array
    {
        $buyer = Buyer::create([
            'chapter_id' => $chapterId,
            'buyer_type' => 'external',
            'status' => 'active',
            'display_name' => 'Cebu Youth Coop <script>alert(1)</script>',
            'name' => 'Cebu Youth Coop <script>alert(1)</script>',
            'organization_name' => 'Cebu Youth Coop Inc.',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->salesOfficerId,
            'updated_by' => $this->salesOfficerId,
        ]);

        $so = SalesOrder::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapterId,
            'buyer_id' => $buyer->id,
            'so_number' => $ref,
            'so_reference' => $ref,
            'buyer_snapshot' => [
                'buyer_id' => $buyer->id,
                'buyer_material_version' => 1,
                'buyer_type' => 'external',
                'display_name' => $buyer->display_name,
                'organization_name' => $buyer->organization_name,
                'contact_person' => 'Mara Santos',
                'phone' => '+63-917-555-0142',
                'email' => 'orders@cebuyouth.invalid',
                'address' => '12 Osmena Blvd',
                'member_reference' => null,
                'login_account_supported' => false,
            ],
            'order_kind' => 'normal',
            'status' => 'approved',
            'version' => 3,
            'material_version' => 3,
            'currency' => 'PHP',
            'gross_total_php' => '1000.00',
            'discount_total_php' => '0.00',
            'net_total_php' => '1000.00',
            'price_policy_status' => 'approved',
            'prepared_by' => $this->salesOfficerId,
        ]);

        $line = SalesOrderLine::create([
            'id' => (string) Str::uuid(),
            'so_id' => $so->id,
            'line_number' => 1,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'ordered_quantity' => $qty,
            'reserved_quantity' => '1',
            'shortage_quantity' => $shortage,
            'accepted_backorder_quantity' => $shortage,
            'fulfilled_quantity' => '0',
            'canceled_quantity' => '0',
            'demand_state' => 'backorder_awaiting_deposit',
            'approved_unit_price_php' => '250.00',
            'discount_percent' => '0.00',
            'effective_unit_price_php' => '250.00',
            'line_net_php' => '1000.00',
            'approved_procurement_cost_php' => '400.00',
            'rsv_04_funding_expires_at' => now('UTC')->addHours(48),
        ]);

        return ['so' => $so, 'line' => $line];
    }

    /** @return array{evidence_id: string, version_id: string, sha256: string} */
    private function uploadEvidence(string $chapterId, string $actorId, string $purpose, string $recordId, string $label): array
    {
        $pdf = $this->validPaperPdf($label);
        $res = $this->sendRawMultipartPaper(
            "{$this->origin}/api/v1/chapters/{$chapterId}/evidence",
            $actorId,
            (string) Str::uuid(),
            ['purpose' => $purpose, 'record_id' => $recordId],
            [['filename' => 'proof.pdf', 'media_type' => 'application/pdf', 'bytes' => $pdf]],
        )->assertCreated()->json('data');

        return [
            'evidence_id' => $res['evidence_id'],
            'version_id' => $res['version_id'],
            'sha256' => hash('sha256', $pdf),
        ];
    }

    public function test_sales_invoice_once_only_adjustments_history_print_and_notifications(): void
    {
        ['so' => $so, 'line' => $soLine] = $this->seedApprovedSo($this->chapterId, 'CEBSO-2026-000010');
        $base = "{$this->origin}/api/v1/chapters/{$this->chapterId}";

        $issueKey = (string) Str::uuid();
        $issued = $this->asBrowserOfficer($this->financeId, $issueKey)
            ->postJson("{$base}/sales-orders/{$so->id}/sales-invoices", [
                'expected_so_version' => 3,
                'expected_so_material_version' => 3,
                'notes' => 'Full order SI',
            ])
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'false')
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.original_invoice_total_php', '1000.00')
            ->assertJsonPath('data.adjustments_total_php', '0.00')
            ->assertJsonPath('data.net_invoice_due_php', '1000.00')
            ->assertJsonPath('data.is_proof_of_payment', false)
            ->assertJsonPath('data.authorizes_release', false)
            ->json('data');

        // Idempotent replay with identical key returns 201 + X-Action-Replayed: true
        $this->asBrowserOfficer($this->financeId, $issueKey)
            ->postJson("{$base}/sales-orders/{$so->id}/sales-invoices", [
                'expected_so_version' => 3,
                'expected_so_material_version' => 3,
                'notes' => 'Full order SI',
            ])
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'true')
            ->assertJsonPath('data.si_reference', $issued['si_reference']);

        // Second key cannot issue a second SI on the same SO (SI-01 once-only)
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/sales-invoices", [
                'expected_so_version' => 3,
                'expected_so_material_version' => 3,
                'notes' => 'Duplicate attempt',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'invalid_transition')
            ->assertJsonPath('current.id', $issued['id']);

        // Negative SI adjustment
        $siLineId = $issued['lines'][0]['id'];
        $adjusted = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/sales-invoices/{$issued['id']}/adjustments", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'kind' => 'partial_cancellation',
                'reason' => 'Cancel 1 backorder unit before fulfillment.',
                'lines' => [[
                    'si_line_id' => $siLineId,
                    'quantity_reduced' => '1',
                    'adjustment_amount_php' => '-250.00',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'adjusted')
            ->assertJsonPath('data.adjustments_total_php', '-250.00')
            ->assertJsonPath('data.net_invoice_due_php', '750.00')
            ->assertJsonPath('data.version', 2)
            ->json('data');

        $this->assertCount(1, $adjusted['adjustments']);
        $this->assertSame(true, $adjusted['adjustments'][0]['immutable']);

        // History, list with filters, related, print HTML XSS escaping, notifications
        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/sales-invoices/{$issued['id']}/history")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.action', 'adjustment_recorded');

        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/sales-invoices?status=adjusted&eligible_for=adjust&q=CEBSI")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/sales-invoices/{$issued['id']}/related")
            ->assertOk()
            ->assertJsonPath('data.0.kind', 'sales_order');

        $print = $this->asBrowserOfficer($this->salesOfficerId)
            ->get("{$base}/sales-invoices/{$issued['id']}/print")
            ->assertOk();
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', (string) $print->getContent());
        $this->assertStringNotContainsString('<script>alert(1)</script>', (string) $print->getContent());

        // Recover via finance-operations/by-key
        $op = $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/finance-operations/by-key?operation_name=issueSalesInvoice&action_key={$issueKey}")
            ->assertOk()
            ->assertJsonPath('data.resource_kind', 'sales_invoice')
            ->json('data');
        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/finance-operations/{$op['operation_id']}")
            ->assertOk()
            ->assertJsonPath('data.operation_id', $op['operation_id']);

        $event = DomainNotificationOutbox::where('event_name', 'stage3.sales-invoice.changed.v1')
            ->where('resource_id', $issued['id'])
            ->orderByDesc('resource_version')
            ->firstOrFail();
        $this->assertTrue(app(NotificationSubjectRead::class)->allows(User::findOrFail($this->dispatchId), $event));
    }

    public function test_verification_rejects_amount_mismatch_without_finance_writes(): void
    {
        $base = "{$this->origin}/api/v1/chapters/{$this->chapterId}";
        ['so' => $so] = $this->seedApprovedSo($this->chapterId, 'CEBSO-2026-000010');

        $directCash = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/payments", [
                'so_id' => $so->id,
                'payment_account_id' => $this->cashAccountId,
                'channel' => 'cash',
                'amount_php' => '150.00',
                'channel_transaction_reference' => null,
                'buyer_paid_at' => '2026-11-29T04:27:00.000000Z',
                'direct_finance_cash_collection' => true,
                'evidence_id' => null,
                'evidence_version_id' => null,
                'evidence_sha256' => null,
                'notes' => 'Cash received at counter',
            ])->assertCreated()->json('data');

        $verification = [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'payment_account_id' => $this->cashAccountId,
            'channel' => 'cash',
            'verified_amount_php' => '150.00',
            'channel_transaction_reference' => null,
            'actual_received_at' => '2026-11-29T04:27:30.000000Z',
            'direct_finance_cash_self_verification' => true,
            'evidence_id' => null,
            'evidence_version_id' => null,
            'evidence_sha256' => null,
            'verification_notes' => 'Direct cash verified with GOV-07 flag',
        ];

        $beforeMismatch = [];
        foreach (['payment_histories', 'payment_credit_allocations', 'verified_payment_references', 'reference_sequences', 'domain_notification_outbox'] as $table) {
            $beforeMismatch[$table] = DB::table($table)->count();
        }
        $url = "{$base}/payments/{$directCash['id']}/verify";
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson($url, array_replace($verification, ['verified_amount_php' => '149.99']))
            ->assertUnprocessable();
        $this->assertDatabaseHas('payments', [
            'id' => $directCash['id'], 'status' => 'pending_verification', 'version' => 1,
            'amount_php' => '150.00', 'or_reference' => null,
        ]);
        foreach ($beforeMismatch as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }

        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson($url, $verification)
            ->assertOk()
            ->assertJsonPath('data.status', 'verified')
            ->assertJsonPath('data.amount_php', '150.00');
    }

    public function test_payment_lifecycle_pay07_reupload_gov07_cross_chapter_dup_allocation_summary_and_report(): void
    {
        ['so' => $so, 'line' => $soLine] = $this->seedApprovedSo($this->chapterId, 'CEBSO-2026-000011');
        ['so' => $soOther] = $this->seedApprovedSo($this->secondChapterId, 'DVOSO-2026-000001');
        $base = "{$this->origin}/api/v1/chapters/{$this->chapterId}";
        $base2 = "{$this->origin}/api/v1/chapters/{$this->secondChapterId}";

        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/sales-invoices", [
                'expected_so_version' => 3,
                'expected_so_material_version' => 3,
                'notes' => 'SI before payment',
            ])->assertCreated();

        // 1) Sales Officer uploads payment_submission_proof and records pending GCash submission
        $subPaper = $this->uploadEvidence($this->chapterId, $this->salesOfficerId, 'payment_submission_proof', $so->id, 'GCash slip v1');
        $submitKey = (string) Str::uuid();
        $submitted = $this->asBrowserOfficer($this->salesOfficerId, $submitKey)
            ->postJson("{$base}/payments", [
                'so_id' => $so->id,
                'payment_account_id' => $this->gcashAccountId,
                'channel' => 'gcash',
                'amount_php' => '400.00',
                'channel_transaction_reference' => 'GCASH-SHARED-REF-001',
                'buyer_paid_at' => '2026-11-29T04:24:00.000000Z',
                'direct_finance_cash_collection' => false,
                'evidence_id' => $subPaper['evidence_id'],
                'evidence_version_id' => $subPaper['version_id'],
                'evidence_sha256' => $subPaper['sha256'],
                'notes' => 'Deposit screenshot',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.grants_credit_authority', false)
            ->assertJsonPath('data.grants_funding_authority', false)
            ->assertJsonPath('data.grants_release_authority', false)
            ->json('data');

        $payId = $submitted['id'];
        $this->assertNotNull($submitted['submission_evidence_binding']);

        // CHAPTER_HEAD lacks evidence.read -> redacted to null on read AND finance-operations
        $this->asBrowserOfficer($this->headId)
            ->get("{$base}/payments/{$payId}")
            ->assertOk()
            ->assertJsonPath('data.submission_evidence_binding', null);
        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("{$base}/finance-operations/by-key?operation_name=recordPaymentSubmission&action_key={$submitKey}")
            ->assertOk()
            ->assertJsonPath('data.result.id', $payId);

        // 2) PAY-07: replace payment_submission_proof via POST /evidence/{id}/versions -> version/material_version stay 1
        $newPdf = $this->validPaperPdf('GCash slip v2 clearer');
        $this->sendRawMultipartPaper(
            "{$base}/evidence/{$subPaper['evidence_id']}/versions",
            $this->salesOfficerId,
            (string) Str::uuid(),
            ['expected_version' => '1', 'reason' => 'Reupload clearer screenshot'],
            [['filename' => 'proof-v2.pdf', 'media_type' => 'application/pdf', 'bytes' => $newPdf]],
        )->assertCreated();

        $afterReupload = $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/payments/{$payId}")
            ->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.material_version', 1)
            ->json('data');
        $this->assertSame(hash('sha256', $newPdf), $afterReupload['submission_evidence_binding']['bytes']['attachments'][0]['sha256']);

        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/payments/{$payId}/history")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.action', 'evidence_reuploaded')
            ->assertJsonPath('data.0.version', 1);

        // 3) GOV-07 self-verification: Finance officer who submitted GCash cannot verify own GCash (403 independence_required)
        $selfSubPaper = $this->uploadEvidence($this->chapterId, $this->financeId, 'payment_submission_proof', $so->id, 'Fin own gcash');
        $selfGcash = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/payments", [
                'so_id' => $so->id,
                'payment_account_id' => $this->gcashAccountId,
                'channel' => 'gcash',
                'amount_php' => '100.00',
                'channel_transaction_reference' => 'GCASH-SELF-999',
                'buyer_paid_at' => '2026-11-29T04:25:00.000000Z',
                'direct_finance_cash_collection' => false,
                'evidence_id' => $selfSubPaper['evidence_id'],
                'evidence_version_id' => $selfSubPaper['version_id'],
                'evidence_sha256' => $selfSubPaper['sha256'],
                'notes' => null,
            ])->assertCreated()->json('data');

        $selfVerPaper = $this->uploadEvidence($this->chapterId, $this->financeId, 'payment_verification_proof', $selfGcash['id'], 'Self verify');
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/payments/{$selfGcash['id']}/verify", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'payment_account_id' => $this->gcashAccountId,
                'channel' => 'gcash',
                'verified_amount_php' => '100.00',
                'channel_transaction_reference' => 'GCASH-SELF-999',
                'actual_received_at' => '2026-11-29T04:26:00.000000Z',
                'direct_finance_cash_self_verification' => false,
                'evidence_id' => $selfVerPaper['evidence_id'],
                'evidence_version_id' => $selfVerPaper['version_id'],
                'evidence_sha256' => $selfVerPaper['sha256'],
                'verification_notes' => 'Self attempt',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'independence_required');

        // Reject $selfGcash cleanly
        $this->asBrowserOfficer($this->financeSecondId, (string) Str::uuid())
            ->postJson("{$base}/payments/{$selfGcash['id']}/reject", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'reason' => 'Submitted by same finance officer; reject duplicate attempt.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.grants_credit_authority', false);

        // 4) Direct Finance cash collection self-verification sets independent_reconciliation_required: true
        $directCash = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/payments", [
                'so_id' => $so->id,
                'payment_account_id' => $this->cashAccountId,
                'channel' => 'cash',
                'amount_php' => '150.00',
                'channel_transaction_reference' => null,
                'buyer_paid_at' => '2026-11-29T04:27:00.000000Z',
                'direct_finance_cash_collection' => true,
                'evidence_id' => null,
                'evidence_version_id' => null,
                'evidence_sha256' => null,
                'notes' => 'Cash received at counter',
            ])->assertCreated()->json('data');

        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/payments/{$directCash['id']}/verify", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'payment_account_id' => $this->cashAccountId,
                'channel' => 'cash',
                'verified_amount_php' => '150.00',
                'channel_transaction_reference' => null,
                'actual_received_at' => '2026-11-29T04:27:30.000000Z',
                'direct_finance_cash_self_verification' => true,
                'evidence_id' => null,
                'evidence_version_id' => null,
                'evidence_sha256' => null,
                'verification_notes' => 'Direct cash verified with GOV-07 flag',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'verified')
            ->assertJsonPath('data.independent_reconciliation_required', true);

        // 5) Verify GCash submission $payId & allocate to procurement_funding
        $verPaper = $this->uploadEvidence($this->chapterId, $this->financeId, 'payment_verification_proof', $payId, 'Bank match');
        $verified = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/payments/{$payId}/verify", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'payment_account_id' => $this->gcashAccountId,
                'channel' => 'gcash',
                'verified_amount_php' => '400.00',
                'channel_transaction_reference' => 'GCASH-SHARED-REF-001',
                'actual_received_at' => '2026-11-29T04:25:00.000000Z',
                'direct_finance_cash_self_verification' => false,
                'evidence_id' => $verPaper['evidence_id'],
                'evidence_version_id' => $verPaper['version_id'],
                'evidence_sha256' => $verPaper['sha256'],
                'verification_notes' => 'GCash matched and OR issued.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'verified')
            ->assertJsonPath('data.grants_credit_authority', true)
            ->assertJsonPath('data.grants_funding_authority', true)
            ->assertJsonPath('data.grants_release_authority', true)
            ->assertJsonPath('data.unallocated_credit_php', '400.00')
            ->json('data');

        // Global cross-chapter duplicate check: Chapter 2 tries verifying same (gcashAccountId, GCASH-SHARED-REF-001)
        $otherSub = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("{$base2}/payments", [
                'so_id' => $soOther->id,
                'payment_account_id' => $this->gcashAccountId,
                'channel' => 'gcash',
                'amount_php' => '400.00',
                'channel_transaction_reference' => 'GCASH-SHARED-REF-001',
                'buyer_paid_at' => '2026-11-29T04:30:00.000000Z',
                'direct_finance_cash_collection' => false,
                'evidence_id' => null,
                'evidence_version_id' => null,
                'evidence_sha256' => null,
                'notes' => null,
            ])->assertCreated()->json('data');
        $otherVerPaper = $this->uploadEvidence($this->secondChapterId, $this->financeSecondId, 'payment_verification_proof', $otherSub['id'], 'Dup attempt');
        $this->asBrowserOfficer($this->financeSecondId, (string) Str::uuid())
            ->postJson("{$base2}/payments/{$otherSub['id']}/verify", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'payment_account_id' => $this->gcashAccountId,
                'channel' => 'gcash',
                'verified_amount_php' => '400.00',
                'channel_transaction_reference' => 'GCASH-SHARED-REF-001',
                'actual_received_at' => '2026-11-29T04:31:00.000000Z',
                'direct_finance_cash_self_verification' => false,
                'evidence_id' => $otherVerPaper['evidence_id'],
                'evidence_version_id' => $otherVerPaper['version_id'],
                'evidence_sha256' => $otherVerPaper['sha256'],
                'verification_notes' => 'Dup',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'duplicate_payment_reference')
            ->assertJsonPath('current', null);

        // Allocate exceeding credit rejected (409 allocation_exceeds_credit)
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/payments/{$payId}/allocations", [
                'expected_version' => 2,
                'expected_material_version' => 2,
                'so_id' => $so->id,
                'allocations' => [[
                    'so_line_id' => $soLine->id,
                    'purpose' => 'procurement_funding',
                    'amount_php' => '400.01',
                    'notes' => null,
                ]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'allocation_exceeds_credit');

        // Allocate exact 400.00 -> transitions line backorder_awaiting_deposit -> backorder_funded
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/payments/{$payId}/allocations", [
                'expected_version' => 2,
                'expected_material_version' => 2,
                'so_id' => $so->id,
                'allocations' => [[
                    'so_line_id' => $soLine->id,
                    'purpose' => 'procurement_funding',
                    'amount_php' => '400.00',
                    'notes' => 'Backorder procurement funding',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('data.allocated_total_php', '400.00')
            ->assertJsonPath('data.unallocated_credit_php', '0.00')
            ->assertJsonPath('data.so_line_effects.0.from_demand_state', 'backorder_awaiting_deposit')
            ->assertJsonPath('data.so_line_effects.0.to_demand_state', 'backorder_funded');

        // 6) SO Financial Summary (PAY-06 single-count credit + line isolation)
        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/sales-orders/{$so->id}/financial-summary")
            ->assertOk()
            ->assertJsonPath('data.net_invoice_due_php', '1000.00')
            ->assertJsonPath('data.total_verified_received_php', '550.00')
            ->assertJsonPath('data.total_allocated_credit_php', '400.00')
            ->assertJsonPath('data.total_unallocated_credit_php', '150.00')
            ->assertJsonPath('data.total_procurement_funding_designated_php', '400.00')
            ->assertJsonPath('data.total_release_coverage_available_php', '400.00')
            ->assertJsonPath('data.remaining_balance_due_php', '450.00')
            ->assertJsonPath('data.lines.0.isolated_to_line', true);

        // 7) Finance Report JSON (top-level FinanceReport, not wrapped in data) & Print HTML
        $todayManila = now('Asia/Manila')->format('Y-m-d');
        $report = $this->asBrowserOfficer($this->reviewerId)
            ->get("{$base}/reports/finance?date_from={$todayManila}&date_to={$todayManila}")
            ->assertOk()
            ->assertJsonPath('booth_reconciliation_deferred_to_stage4', true)
            ->assertJsonPath('currency', 'PHP')
            ->json();
        $this->assertArrayHasKey('orders', $report);
        $this->assertArrayHasKey('collections_by_channel', $report);
        $this->assertArrayHasKey('collections_by_payment_account', $report);
        $this->assertArrayNotHasKey('data', $report);

        $this->asBrowserOfficer($this->reviewerId)
            ->get("{$base}/reports/finance/print?date_from={$todayManila}&date_to={$todayManila}")
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8');

        $payPrint = $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/payments/{$payId}/print")
            ->assertOk();
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', (string) $payPrint->getContent());
    }
}
