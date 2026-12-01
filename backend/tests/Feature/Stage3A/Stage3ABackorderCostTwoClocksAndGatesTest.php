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
use App\Models\DutyGrant;
use App\Models\InternalRf;
use App\Models\InternalRfLine;
use App\Models\InventoryLot;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Authority\ControlledSetup;
use App\Services\Sales\Participants\CheckAndConsumeReleaseCoverageParticipantInterface;
use App\Services\Sales\Participants\ProcessDueSoDeadlinesParticipantInterface;
use App\Services\Sales\Participants\ReserveSoStockParticipantInterface;
use App\Services\Sales\Participants\VerifySoProcurementFundingGateParticipantInterface;
use App\Services\Sales\ProcessDueSoDeadlinesService;
use App\Services\Shared\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3ABackorderCostTwoClocksAndGatesTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $origin = 'https://stage3a-clocks.example.invalid';

    private string $chapterId;

    private string $salesOfficerId;

    private string $salesReviewerId;

    private string $financeId;

    private string $headId;

    private string $unitId;

    private string $variantId;

    private string $locationId;

    private string $gcashAccountId;

    private User $operator;

    private string $operatorToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->browserOrigin = $this->origin;
        config(['app.url' => $this->origin, 'app.key' => 'base64:'.base64_encode(random_bytes(32)), 'hashing.bcrypt.rounds' => 4]);
        app('url')->useOrigin($this->origin);
        app('url')->forceScheme('https');

        $this->chapterId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3A-CLK', 'name' => 'Cebu Chapter', 'status' => 'live', 'version' => 1]);

        $this->salesOfficerId = $this->createUser('sales.clk@ysp.invalid', 'Glenn Sales', ['SALES_OFFICER']);
        $this->salesReviewerId = $this->createUser('rev.clk@ysp.invalid', 'Nadia Reviewer', ['SALES_REVIEWER']);
        $this->financeId = $this->createUser('fin.clk@ysp.invalid', 'Efren Finance', ['FINANCE']);
        $this->headId = $this->createUser('head.clk@ysp.invalid', 'Carla Head', ['CHAPTER_HEAD']);

        $this->operator = User::create([
            'id' => (string) Str::uuid(),
            'public_id' => 'op.clk@ysp.invalid',
            'name' => 'Setup Operator',
            'email' => 'op.clk@ysp.invalid',
            'password_hash' => Hash::make('CorrectHorseBattery!1'),
            'status' => 'active',
            'version' => 1,
        ]);
        $this->operator->mfaCredential()->create(['secret' => '', 'encrypted_seed' => TOTP::generate()->getSecret(), 'is_confirmed' => true]);
        DB::table('chapter_setup_entitlements')->insert([
            'user_id' => $this->operator->id,
            'chapter_id' => $this->chapterId,
            'procedure_id' => 'recordPolicy',
            'starts_at' => now(),
        ]);
        $this->operatorToken = $this->issueOperatorToken($this->operator);

        $this->unitId = (string) Str::uuid();
        CatalogueUnit::create(['id' => $this->unitId, 'chapter_id' => $this->chapterId, 'code' => 'PCS', 'name' => 'Pieces', 'quantity_kind' => 'piece', 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1]);
        $itemId = (string) Str::uuid();
        CatalogueItem::create(['id' => $itemId, 'chapter_id' => $this->chapterId, 'code' => 'ITEM-CLK', 'name' => 'Clock Kit', 'unit_id' => $this->unitId, 'state' => 'active', 'material_version' => 1]);
        $this->variantId = (string) Str::uuid();
        CatalogueVariant::create(['id' => $this->variantId, 'chapter_id' => $this->chapterId, 'item_id' => $itemId, 'code' => 'VAR-CLK', 'sku' => 'VAR-CLK', 'name' => 'Clock Kit', 'label' => 'Clock Kit', 'unit_id' => $this->unitId, 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1]);
        $this->locationId = (string) Str::uuid();
        CatalogueLocation::create(['id' => $this->locationId, 'chapter_id' => $this->chapterId, 'code' => 'LOC-CLK', 'name' => 'Clock Room', 'kind' => 'stockroom', 'state' => 'active', 'material_version' => 1]);
        $this->gcashAccountId = (string) Str::uuid();
    }

    private function createUser(string $email, string $name, array $duties): string
    {
        $id = (string) Str::uuid();
        $user = User::create(['id' => $id, 'public_id' => $email, 'name' => $name, 'email' => $email, 'password_hash' => hash('sha256', 'Password123!'), 'status' => 'active', 'version' => 1]);
        $user->mfaCredential()->create(['secret' => '', 'encrypted_seed' => TOTP::generate()->getSecret(), 'is_confirmed' => true]);
        ChapterMembership::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $id, 'membership_status' => 'active', 'version' => 1]);
        foreach ($duties as $duty) {
            DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $id, 'duty_code' => $duty, 'status' => 'active', 'is_alternate' => false, 'valid_from' => now()->subDay(), 'version' => 1]);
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
            server: ['HTTP_ORIGIN' => $this->origin, 'HTTP_X_ACTION_KEY' => (string) Str::uuid(), 'HTTP_X_XSRF_TOKEN' => $csrf->getCookie('XSRF-TOKEN', false)->getValue(), 'CONTENT_TYPE' => 'application/json'],
            content: json_encode(['login' => $operator->email, 'password' => 'CorrectHorseBattery!1'], JSON_THROW_ON_ERROR),
        )->assertOk();
        $seed = $operator->mfaCredential()->sole()->encrypted_seed;
        $full = $this->call(
            'POST',
            $this->origin.'/api/v1/auth/authenticator/challenge',
            cookies: ['ysp_session' => $signIn->getCookie('ysp_session', false)->getValue()],
            server: ['HTTP_ORIGIN' => $this->origin, 'HTTP_X_ACTION_KEY' => (string) Str::uuid(), 'HTTP_X_XSRF_TOKEN' => $signIn->getCookie('XSRF-TOKEN', false)->getValue(), 'CONTENT_TYPE' => 'application/json'],
            content: json_encode(['authenticator_code' => TOTP::createFromSecret($seed)->at(now()->timestamp)], JSON_THROW_ON_ERROR),
        )->assertOk();

        return $full->getCookie('ysp_session', false)->getValue();
    }

    private function recordPolicy(string $key, string $ownership, string $schema, ?string $subjectId, array $value, string $approverId, string $authority): string
    {
        $targetId = (string) Str::uuid();
        $intent = [
            'procedure_id' => 'recordPolicy',
            'action_key' => (string) Str::uuid(),
            'operator_id' => $this->operator->id,
            'chapter_id' => $this->chapterId,
            'target_id' => $targetId,
            'expected_version' => 0,
            'reason' => 'Seed policy.',
            'input' => [
                'setting_key' => $key,
                'subject_id' => $subjectId,
                'ownership' => $ownership,
                'value_schema_reference' => '#/components/schemas/'.$schema,
                'value' => CanonicalJson::encode($value),
                'effective_from' => now()->addMinute()->toISOString(),
                'effective_until' => null,
            ],
            'approvals' => [],
        ];
        $approval = ['id' => (string) Str::uuid(), 'approver_id' => $approverId, 'authority' => $authority, 'approved_at' => now()->toISOString(), 'evidence_reference' => 'decision:'.Str::uuid()];
        AuditLog::create([
            'id' => $approval['id'],
            'chapter_id' => $this->chapterId,
            'user_id' => $approverId,
            'action' => 'setup:approval',
            'entity_type' => 'recordPolicy',
            'entity_id' => $targetId,
            'details' => ['approval' => $approval, 'intent_sha256' => CanonicalJson::sha256(array_diff_key($intent, ['action_key' => true, 'approvals' => true]))],
        ]);
        $intent['approvals'] = [$approval];

        $result = app(ControlledSetup::class)->execute(
            'recordPolicy', json_decode(json_encode($intent, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR), $this->operatorToken,
        );
        $this->assertSame('committed', $result['outcome'], json_encode($result));

        return $targetId;
    }

    private function seedOrderLine(string $demandState, string $ordered = '3', string $shortage = '3', string $unitPrice = '250.00', string $soRef = 'CEBSO-2026-000050'): array
    {
        $buyer = Buyer::create([
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'status' => 'active',
            'display_name' => 'Cebu Coop',
            'name' => 'Cebu Coop',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->salesOfficerId,
            'updated_by' => $this->salesOfficerId,
        ]);

        $so = SalesOrder::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'buyer_id' => $buyer->id,
            'so_number' => $soRef,
            'so_reference' => $soRef,
            'buyer_snapshot' => [
                'buyer_id' => $buyer->id, 'buyer_material_version' => 1, 'buyer_type' => 'external',
                'display_name' => 'Cebu Coop', 'organization_name' => null, 'contact_person' => null,
                'phone' => null, 'email' => null, 'address' => null, 'member_reference' => null,
                'login_account_supported' => false,
            ],
            'order_kind' => 'normal',
            'status' => 'approved',
            'version' => 5,
            'material_version' => 5,
            'currency' => 'PHP',
            'gross_total_php' => '750.00',
            'discount_total_php' => '0.00',
            'net_total_php' => '750.00',
            'price_policy_status' => 'approved',
            'prepared_by' => $this->salesOfficerId,
            'acceptance_summary' => ['accepted_at' => now('UTC')->subHour()->toISOString()],
        ]);

        $line = SalesOrderLine::create([
            'id' => (string) Str::uuid(),
            'so_id' => $so->id,
            'line_number' => 1,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'ordered_quantity' => $ordered,
            'reserved_quantity' => '0',
            'shortage_quantity' => $shortage,
            'accepted_backorder_quantity' => $shortage,
            'fulfilled_quantity' => '0',
            'canceled_quantity' => '0',
            'demand_state' => $demandState,
            'approved_unit_price_php' => $unitPrice,
            'discount_percent' => '0.00',
            'effective_unit_price_php' => $unitPrice,
            'line_net_php' => '750.00',
        ]);

        return [$so, $line, $buyer];
    }

    public function test_backorder_cost_gate_within_price_and_rsv06_exceedance_resolutions(): void
    {
        $base = "{$this->origin}/api/v1/chapters/{$this->chapterId}";
        $revisedPricePolicyId = $this->recordPolicy('price', 'financial', 'CataloguePricePolicyValue', $this->variantId, [
            'currency' => 'PHP',
            'amount' => '350.00',
        ], $this->financeId, 'FINANCE');
        $this->travel(2)->minutes();

        // 1) Within agreed selling amount (450.00 <= 750.00) -> backorder_awaiting_deposit + 48h clock
        [$so1, $line1] = $this->seedOrderLine('backorder_pending_cost', '3', '3', '250.00', 'CEBSO-2026-000051');
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so1->id}/backorder-cost-approvals", [
                'expected_version' => 5,
                'expected_material_version' => 5,
                'so_line_id' => $line1->id,
                'estimated_procurement_cost_php' => '450.00',
                'cost_basis_notes' => 'Quote matches unit budget.',
                'supplier_quote_reference' => 'QUO-101',
            ])
            ->assertOk()
            ->assertJsonPath('data.to_demand_state', 'backorder_awaiting_deposit')
            ->assertJsonPath('data.cost_exceeds_agreed_selling_amount', false)
            ->assertJsonPath('data.deposit_request_permitted', true)
            ->assertJsonPath('data.repf_funding_gate_eligible', false);
        $this->assertTrue($line1->fresh()->rsv_04_funding_expires_at->equalTo(
            CarbonImmutable::parse($so1->acceptance_summary['accepted_at'])->addHours(48),
        ));

        [$expired, $expiredLine] = $this->seedOrderLine('backorder_pending_cost', '3', '3', '250.00', 'CEBSO-2026-000053');
        $expired->update(['acceptance_summary' => ['accepted_at' => now('UTC')->subHours(48)->toISOString()]]);
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$expired->id}/backorder-cost-approvals", [
                'expected_version' => 5,
                'expected_material_version' => 5,
                'so_line_id' => $expiredLine->id,
                'estimated_procurement_cost_php' => '450.00',
                'cost_basis_notes' => 'Approval arrived at the funding deadline.',
                'supplier_quote_reference' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'invalid_transition');
        $this->assertNull($expiredLine->fresh()->rsv_04_funding_expires_at);

        // 2) Cost exceedance (900.00 > 750.00) -> backorder_cost_review_required (RSV-06)
        [$so2, $line2] = $this->seedOrderLine('backorder_pending_cost', '3', '3', '250.00', 'CEBSO-2026-000052');
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so2->id}/backorder-cost-approvals", [
                'expected_version' => 5,
                'expected_material_version' => 5,
                'so_line_id' => $line2->id,
                'estimated_procurement_cost_php' => '900.00',
                'cost_basis_notes' => 'Supplier spike > agreed 750.00',
                'supplier_quote_reference' => 'QUO-102',
            ])
            ->assertOk()
            ->assertJsonPath('data.to_demand_state', 'backorder_cost_review_required')
            ->assertJsonPath('data.cost_exceeds_agreed_selling_amount', true)
            ->assertJsonPath('data.deposit_request_permitted', false)
            ->assertJsonPath('data.rsv_04_funding_expires_at', null);

        // GOV-07 self-resolution denied for SO preparer if granted SALES_REVIEWER
        DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $this->salesOfficerId, 'duty_code' => 'SALES_REVIEWER', 'status' => 'active', 'is_alternate' => false, 'valid_from' => now()->subDay(), 'version' => 1]);
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so2->id}/backorder-cost-reviews", [
                'expected_version' => 6,
                'expected_material_version' => 6,
                'so_line_id' => $line2->id,
                'decision' => 'cancel_backorder_line',
                'revised_unit_price_php' => null,
                'revised_price_policy_id' => null,
                'revised_price_policy_version' => null,
                'reason' => 'Self attempt',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'independence_required');

        // Revise terms requiring fresh buyer acceptance against Stage 1 price policy
        $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so2->id}/backorder-cost-reviews", [
                'expected_version' => 6,
                'expected_material_version' => 6,
                'so_line_id' => $line2->id,
                'decision' => 'revise_terms_require_fresh_buyer_acceptance',
                'revised_unit_price_php' => '350.00',
                'revised_price_policy_id' => $revisedPricePolicyId,
                'revised_price_policy_version' => 1,
                'reason' => 'Adopt updated PHP 350 price and re-confirm buyer acceptance.',
            ])
            ->assertOk()
            ->assertJsonPath('data.to_demand_state', 'backorder_awaiting_acceptance')
            ->assertJsonPath('data.revised_line_net_php', '1050.00')
            ->assertJsonPath('data.requires_fresh_buyer_acceptance', true);
    }

    public function test_funding_gate_and_release_coverage_participants_pay06_and_isolation(): void
    {
        $fundingGate = app(VerifySoProcurementFundingGateParticipantInterface::class);
        $releaseCoverage = app(CheckAndConsumeReleaseCoverageParticipantInterface::class);

        [$so, $line1] = $this->seedOrderLine('backorder_cost_review_required', '4', '4', '250.00', 'CEBSO-2026-000053');
        $line2 = SalesOrderLine::create([
            'id' => (string) Str::uuid(),
            'so_id' => $so->id,
            'line_number' => 2,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'ordered_quantity' => '2',
            'reserved_quantity' => '2',
            'shortage_quantity' => '0',
            'accepted_backorder_quantity' => '0',
            'fulfilled_quantity' => '0',
            'canceled_quantity' => '0',
            'demand_state' => 'reserved_paid_protected',
            'approved_unit_price_php' => '250.00',
            'discount_percent' => '0.00',
            'effective_unit_price_php' => '250.00',
            'line_net_php' => '500.00',
        ]);

        // Cost review required blocks RepF funding gate
        $resReviewReq = $fundingGate->verifySoProcurementFundingGate([
            'chapter_id' => $this->chapterId,
            'actor_id' => $this->financeId,
            'repf_id' => (string) Str::uuid(),
            'evaluated_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'lines' => [['so_id' => $so->id, 'so_line_id' => $line1->id, 'required_quantity' => '4', 'funding_designation_ids' => []]],
        ]);
        $this->assertSame('rejected', $resReviewReq['outcome']);
        $this->assertSame('backorder_cost_review_required', $resReviewReq['rejection_code']);

        // Invoice-only (no verified payment) rejects release coverage
        SalesInvoice::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $so->id,
            'so_reference' => $so->so_reference, 'si_reference' => 'CEBSI-2026-000053',
            'status' => 'issued', 'version' => 1, 'material_version' => 1, 'currency' => 'PHP',
            'buyer_snapshot' => $so->buyer_snapshot, 'original_invoice_total_php' => '1500.00',
            'adjustments_total_php' => '0.00', 'net_invoice_due_php' => '1500.00',
            'issued_by' => $this->financeId, 'issued_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Efren'],
            'issued_at' => now('UTC'),
        ]);
        $invOnly = $releaseCoverage->checkAndConsumeReleaseCoverage([
            'chapter_id' => $this->chapterId, 'actor_id' => $this->salesOfficerId, 'so_id' => $so->id,
            'customer_release_id' => (string) Str::uuid(), 'committed_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'items' => [['so_line_id' => $line1->id, 'release_quantity' => '4', 'required_merchandise_value_php' => '1000.00']],
        ]);
        $this->assertSame('invoice_only_no_coverage', $invOnly['rejection_code']);

        // Move line1 to backorder_awaiting_deposit + 400 approved cost, seed verified OR1 (400.00) + OR2 (600.00)
        $line1->update([
            'demand_state' => 'backorder_awaiting_deposit',
            'approved_procurement_cost_php' => '400.00',
            'rsv_04_funding_expires_at' => now('UTC')->addHours(48),
        ]);
        $pay1 = Payment::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $so->id, 'so_reference' => $so->so_reference,
            'buyer_snapshot' => $so->buyer_snapshot, 'status' => 'verified', 'version' => 2, 'material_version' => 2, 'currency' => 'PHP',
            'channel' => 'gcash', 'payment_account_id' => $this->gcashAccountId, 'payment_account_snapshot' => ['account_code' => 'GCASH'],
            'amount_php' => '400.00', 'channel_transaction_reference' => 'REF-P1', 'buyer_paid_at' => now('UTC'), 'actual_received_at' => now('UTC'),
            'or_reference' => 'CEBOR-2026-000051', 'grants_credit_authority' => true, 'grants_funding_authority' => true, 'grants_release_authority' => true,
            'allocated_total_php' => '400.00', 'unallocated_credit_php' => '0.00',
            'submitted_by' => $this->salesOfficerId, 'submitted_by_json' => ['user_id' => $this->salesOfficerId, 'display_name' => 'Glenn'], 'submitted_at' => now('UTC'),
            'verified_by' => $this->financeId, 'verified_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Efren'], 'verified_at' => now('UTC'),
        ]);
        $allocFunding = PaymentCreditAllocation::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'payment_id' => $pay1->id, 'or_reference' => 'CEBOR-2026-000051',
            'so_id' => $so->id, 'so_line_id' => $line1->id, 'purpose' => 'procurement_funding', 'amount_php' => '400.00',
            'consumed_release_coverage_php' => '0.00', 'unconsumed_release_coverage_php' => '400.00',
            'allocated_by' => $this->financeId, 'allocated_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Efren'], 'allocated_at' => now('UTC'),
        ]);
        $allocRelease = PaymentCreditAllocation::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'payment_id' => $pay1->id, 'or_reference' => 'CEBOR-2026-000051',
            'so_id' => $so->id, 'so_line_id' => $line1->id, 'purpose' => 'release_coverage', 'amount_php' => '600.00',
            'consumed_release_coverage_php' => '0.00', 'unconsumed_release_coverage_php' => '600.00',
            'allocated_by' => $this->financeId, 'allocated_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Efren'], 'allocated_at' => now('UTC'),
        ]);

        // Funding gate passes cleanly (counts_as_customer_line_credit: true, creates_second_payment: false)
        $gateReady = $fundingGate->verifySoProcurementFundingGate([
            'chapter_id' => $this->chapterId,
            'actor_id' => $this->financeId,
            'repf_id' => (string) Str::uuid(),
            'evaluated_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'lines' => [['so_id' => $so->id, 'so_line_id' => $line1->id, 'required_quantity' => '4', 'funding_designation_ids' => [$allocFunding->id]]],
        ]);
        $this->assertSame('ready', $gateReady['outcome']);
        $this->assertTrue($gateReady['verified_lines'][0]['counts_as_customer_line_credit']);
        $this->assertFalse($gateReady['verified_lines'][0]['creates_second_payment']);

        // Cross-line isolation: line2 cannot consume line1's 1000.00 credit
        $crossLine = $releaseCoverage->checkAndConsumeReleaseCoverage([
            'chapter_id' => $this->chapterId, 'actor_id' => $this->salesOfficerId, 'so_id' => $so->id,
            'customer_release_id' => (string) Str::uuid(), 'committed_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'items' => [['so_line_id' => $line2->id, 'release_quantity' => '2', 'required_merchandise_value_php' => '500.00']],
        ]);
        $this->assertSame('cross_line_credit_forbidden', $crossLine['rejection_code']);

        $coverageInput = [
            'chapter_id' => $this->chapterId, 'actor_id' => $this->salesOfficerId, 'so_id' => $so->id,
            'customer_release_id' => (string) Str::uuid(), 'committed_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'items' => array_fill(0, 2, ['so_line_id' => $line1->id, 'release_quantity' => '2', 'required_merchandise_value_php' => '500.00']),
        ];
        $this->assertSame('ready', $releaseCoverage->checkAndConsumeReleaseCoverage($coverageInput, consume: false)['outcome']);
        $this->assertSame('400.00', (string) $allocFunding->fresh()->unconsumed_release_coverage_php);
        $this->assertSame('600.00', (string) $allocRelease->fresh()->unconsumed_release_coverage_php);

        $overdraw = $coverageInput;
        $overdraw['items'][1]['required_merchandise_value_php'] = '500.01';
        $this->assertSame('insufficient_release_coverage', $releaseCoverage->checkAndConsumeReleaseCoverage($overdraw)['rejection_code']);
        $this->assertSame('400.00', (string) $allocFunding->fresh()->unconsumed_release_coverage_php);

        DB::beginTransaction();
        $this->assertSame('ready', $releaseCoverage->checkAndConsumeReleaseCoverage($coverageInput)['outcome']);
        DB::rollBack();
        $this->assertSame('400.00', (string) $allocFunding->fresh()->unconsumed_release_coverage_php);
        $this->assertSame('600.00', (string) $allocRelease->fresh()->unconsumed_release_coverage_php);

        $consumed = $releaseCoverage->checkAndConsumeReleaseCoverage($coverageInput);
        $this->assertSame('ready', $consumed['outcome']);
        $this->assertTrue($consumed['consumed_items'][0]['includes_procurement_funding_credit']);
        $this->assertFalse($consumed['consumed_items'][0]['double_charged']);
        $this->assertSame('0.00', $consumed['consumed_items'][0]['remaining_line_coverage_php']);
        $this->assertSame('0.00', (string) $allocFunding->fresh()->unconsumed_release_coverage_php);
        $this->assertSame('0.00', (string) $allocRelease->fresh()->unconsumed_release_coverage_php);
    }

    #[TestWith([0, '250.00', '2', '3', '100.00'])]
    #[TestWith([3, '250.01', '2.399', '2.601', '0.23'])]
    public function test_two_clocks_cli_partial_floor_protection_rsv04_lapse_si_adj_and_untouched_commitments(
        int $scale, string $price, string $protected, string $released, string $retained,
    ): void {
        $now = CarbonImmutable::parse('2026-12-01T04:15:00.000000Z');

        $lotA = InventoryLot::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'variant_id' => $this->variantId,
            'location_id' => $this->locationId, 'unit_id' => $this->unitId, 'lot_code' => 'LOT-A',
            'condition' => 'USABLE', 'custody' => 'STOCKROOM', 'immediately_allocatable' => true, 'received_at' => $now->subDays(2), 'quantity_on_hand' => '5', 'original_quantity' => '5',
        ]);

        $rfLot = InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $this->variantId, 'location_id' => $this->locationId,
            'unit_id' => $this->unitId, 'lot_code' => 'LOT-RF', 'condition' => 'usable', 'custody' => 'booth',
            'received_at' => $now->subDays(2), 'quantity_on_hand' => '4', 'original_quantity' => '4',
        ]);
        // Untouched RF reservation
        $rf = InternalRf::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'requesting_unit_id' => (string) Str::uuid(), 'requester_user_id' => $this->salesOfficerId, 'status' => 'approved', 'version' => 1]);
        $rfLine = InternalRfLine::create(['id' => (string) Str::uuid(), 'rf_id' => $rf->id, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'requested_quantity' => '4', 'approved_quantity' => '4']);
        StockReservation::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'source_type' => 'RF', 'source_id' => $rf->id, 'source_line_id' => $rfLine->id, 'rf_line_id' => $rfLine->id,
            'lot_id' => $rfLot->id, 'status' => 'ACTIVE', 'state' => 'active',
            'quantity' => '4', 'committed_quantity' => '4', 'active_quantity' => '4', 'fulfilled_quantity' => '0', 'released_quantity' => '0',
        ]);

        // SO A: reserved_unpaid (5 units @ 250 = 1250), verified allocated 600.00 + unverified pending 650.00
        // At exact now == rsv_01_expires_at: pending does NOT extend clock; floor(600/250) = 2 protected, 3 released, 100.00 retained, 0.00 forfeited!
        [$soA, $lineA] = $this->seedOrderLine('reserved_unpaid', '5', '0', $price, 'CEBSO-2026-000061');
        $lineA->update(['quantity_scale' => $scale, 'reserved_quantity' => '5', 'rsv_01_expires_at' => $now]);

        $priorProtected = null;
        if ($scale === 3) {
            $priorProtected = SoStockReservation::create([
                'chapter_id' => $this->chapterId, 'so_id' => $soA->id, 'so_line_id' => $lineA->id,
                'variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'quantity_scale' => $scale,
                'status' => 'reserved_paid_protected', 'quantity_reserved' => '1', 'quantity_active' => '1',
                'quantity_consumed' => '0', 'quantity_released' => '0', 'version' => 1,
            ]);
            SoReservationLotInterval::create([
                'chapter_id' => $this->chapterId, 'so_reservation_id' => $priorProtected->id,
                'so_id' => $soA->id, 'so_line_id' => $lineA->id, 'lot_id' => $lotA->id,
                'basis_segment_id' => $lotA->basis_segment_id ?? $lotA->id,
                'offset_quantity' => '0', 'quantity' => '1', 'consumed_quantity' => '0',
                'released_quantity' => '0', 'status' => 'active',
            ]);
            $secondDue = SoStockReservation::create([
                'chapter_id' => $this->chapterId, 'so_id' => $soA->id, 'so_line_id' => $lineA->id,
                'variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'quantity_scale' => $scale,
                'status' => 'reserved_unpaid', 'quantity_reserved' => '1', 'quantity_active' => '1',
                'quantity_consumed' => '0', 'quantity_released' => '0', 'rsv_01_expires_at' => $now,
                'version' => 1, 'created_at' => $now->subDays(2),
            ]);
            SoReservationLotInterval::create([
                'chapter_id' => $this->chapterId, 'so_reservation_id' => $secondDue->id,
                'so_id' => $soA->id, 'so_line_id' => $lineA->id, 'lot_id' => $lotA->id,
                'basis_segment_id' => $lotA->basis_segment_id ?? $lotA->id,
                'offset_quantity' => '1', 'quantity' => '1', 'consumed_quantity' => '0',
                'released_quantity' => '0', 'status' => 'active',
            ]);
        }
        $originalUnpaidQty = $scale === 3 ? '3' : '5';
        $resA = SoStockReservation::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $soA->id, 'so_line_id' => $lineA->id,
            'variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'quantity_scale' => $scale, 'status' => 'reserved_unpaid',
            'quantity_reserved' => $originalUnpaidQty, 'quantity_consumed' => '0', 'quantity_released' => '0', 'quantity_active' => $originalUnpaidQty,
            'rsv_01_expires_at' => $now, 'version' => 1, 'created_at' => $now->subDay(),
        ]);
        SoReservationLotInterval::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_reservation_id' => $resA->id,
            'so_id' => $soA->id, 'so_line_id' => $lineA->id, 'lot_id' => $lotA->id, 'basis_segment_id' => $lotA->basis_segment_id ?? $lotA->id,
            'offset_quantity' => $scale === 3 ? '2' : '0', 'quantity' => $originalUnpaidQty, 'consumed_quantity' => '0', 'released_quantity' => '0', 'status' => 'active',
        ]);

        $payA = Payment::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $soA->id, 'so_reference' => $soA->so_reference,
            'buyer_snapshot' => $soA->buyer_snapshot, 'status' => 'verified', 'version' => 2, 'material_version' => 2, 'currency' => 'PHP',
            'channel' => 'gcash', 'payment_account_id' => $this->gcashAccountId, 'payment_account_snapshot' => ['account_code' => 'GCASH'],
            'amount_php' => '600.00', 'channel_transaction_reference' => 'REF-A1', 'buyer_paid_at' => $now->subHour(), 'actual_received_at' => $now->subMinutes(30),
            'or_reference' => 'CEBOR-2026-000061', 'grants_credit_authority' => true, 'grants_funding_authority' => true, 'grants_release_authority' => true,
            'allocated_total_php' => '600.00', 'unallocated_credit_php' => '0.00',
            'submitted_by' => $this->salesOfficerId, 'submitted_by_json' => ['user_id' => $this->salesOfficerId, 'display_name' => 'Glenn'], 'submitted_at' => $now->subHour(),
            'verified_by' => $this->financeId, 'verified_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Efren'], 'verified_at' => $now->subMinutes(30),
        ]);
        PaymentCreditAllocation::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'payment_id' => $payA->id, 'or_reference' => 'CEBOR-2026-000061',
            'so_id' => $soA->id, 'so_line_id' => $lineA->id, 'purpose' => 'release_coverage', 'amount_php' => '600.00',
            'consumed_release_coverage_php' => '0.00', 'unconsumed_release_coverage_php' => '600.00',
            'allocated_by' => $this->financeId, 'allocated_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Efren'], 'allocated_at' => $now->subMinutes(20),
        ]);

        // Unverified pending payment does NOT extend RSV-01
        Payment::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $soA->id, 'so_reference' => $soA->so_reference,
            'buyer_snapshot' => $soA->buyer_snapshot, 'status' => 'pending_verification', 'version' => 1, 'material_version' => 1, 'currency' => 'PHP',
            'channel' => 'gcash', 'payment_account_id' => $this->gcashAccountId, 'payment_account_snapshot' => ['account_code' => 'GCASH'],
            'amount_php' => '650.00', 'channel_transaction_reference' => 'REF-PEND', 'buyer_paid_at' => $now->subMinutes(10),
            'submitted_by' => $this->salesOfficerId, 'submitted_by_json' => ['user_id' => $this->salesOfficerId, 'display_name' => 'Glenn'], 'submitted_at' => $now->subMinutes(10),
        ]);

        // SO B: backorder_awaiting_deposit (3 units @ 250, approved cost 450, partial deposit 200) -> expires & posts negative SI adj (-750.00) + Stage 4 obligation (200.00)
        [$soB, $lineB] = $this->seedOrderLine('backorder_awaiting_deposit', '3', '3', '250.00', 'CEBSO-2026-000062');
        $lineB->update(['approved_procurement_cost_php' => '450.00', 'rsv_04_funding_expires_at' => $now]);
        $siB = SalesInvoice::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $soB->id,
            'so_reference' => $soB->so_reference, 'si_reference' => 'CEBSI-2026-000062',
            'status' => 'issued', 'version' => 1, 'material_version' => 1, 'currency' => 'PHP',
            'buyer_snapshot' => $soB->buyer_snapshot, 'original_invoice_total_php' => '750.00',
            'adjustments_total_php' => '0.00', 'net_invoice_due_php' => '750.00',
            'issued_by' => $this->financeId, 'issued_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Efren'],
            'issued_at' => $now->subDays(2),
        ]);
        SalesInvoiceLine::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'si_id' => $siB->id, 'so_line_id' => $lineB->id,
            'line_number' => 1, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'quantity_scale' => 0,
            'ordered_quantity' => '3', 'available_quantity' => '0', 'backordered_quantity' => '3',
            'approved_unit_price_php' => '250.00', 'discount_percent' => '0.00', 'discount_amount_php' => '0.00',
            'effective_unit_price_php' => '250.00', 'line_gross_php' => '750.00', 'line_net_php' => '750.00',
        ]);
        $payB = Payment::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $soB->id, 'so_reference' => $soB->so_reference,
            'si_id' => $siB->id, 'buyer_snapshot' => $soB->buyer_snapshot, 'status' => 'verified', 'version' => 2, 'material_version' => 2, 'currency' => 'PHP',
            'channel' => 'gcash', 'payment_account_id' => $this->gcashAccountId, 'payment_account_snapshot' => ['account_code' => 'GCASH'],
            'amount_php' => '200.00', 'channel_transaction_reference' => 'REF-B1', 'buyer_paid_at' => $now->subDay(), 'actual_received_at' => $now->subDay(),
            'or_reference' => 'CEBOR-2026-000062', 'grants_credit_authority' => true, 'grants_funding_authority' => true, 'grants_release_authority' => true,
            'allocated_total_php' => '200.00', 'unallocated_credit_php' => '0.00',
            'submitted_by' => $this->salesOfficerId, 'submitted_by_json' => ['user_id' => $this->salesOfficerId, 'display_name' => 'Glenn'], 'submitted_at' => $now->subDay(),
            'verified_by' => $this->financeId, 'verified_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Efren'], 'verified_at' => $now->subDay(),
        ]);
        PaymentCreditAllocation::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'payment_id' => $payB->id, 'or_reference' => 'CEBOR-2026-000062',
            'so_id' => $soB->id, 'so_line_id' => $lineB->id, 'purpose' => 'procurement_funding', 'amount_php' => '200.00',
            'consumed_release_coverage_php' => '0.00', 'unconsumed_release_coverage_php' => '200.00',
            'allocated_by' => $this->financeId, 'allocated_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Efren'], 'allocated_at' => $now->subDay(),
        ]);

        $this->travelTo($now);
        $deadlines = app(ProcessDueSoDeadlinesParticipantInterface::class);
        $inline = $deadlines->processDueSoDeadlines([
            'chapter_id' => $this->chapterId, 'trigger_mode' => 'inline_commit_time_lock',
            'target_so_ids' => [$soA->id], 'candidate_commitments' => [], 'public_http_bypass_used' => false,
        ]);
        $this->assertSame('backorder_awaiting_deposit', $lineB->fresh()->demand_state);
        $this->assertSame('reserved_paid_protected', $resA->fresh()->status);
        $unpaid = SoStockReservation::where('so_line_id', $lineA->id)->where('status', 'payment_hold_reservation_expired')->sole();
        $this->assertSame('payment_hold_reservation_expired', $unpaid->status);
        $this->assertSame((float) $protected, (float) SoStockReservation::where('so_line_id', $lineA->id)
            ->where('status', 'reserved_paid_protected')->sum('quantity_active'));
        if ($priorProtected !== null) {
            $this->assertSame(1.0, (float) $priorProtected->fresh()->quantity_active);
        }
        $this->assertSame((float) $released, (float) $unpaid->quantity_released);
        $this->assertDatabaseHas('so_reservation_lot_intervals', [
            'so_reservation_id' => $unpaid->id, 'status' => 'expired', 'released_quantity' => $released,
        ]);

        [$reuseSo, $reuseLine] = $this->seedOrderLine('unsplit', $released, '0', $price, 'CEBSO-2026-000063');
        $reuseLine->update(['quantity_scale' => $scale]);
        $stock = app(ReserveSoStockParticipantInterface::class);
        $reuse = $stock->reserveSoStock([
            'chapter_id' => $this->chapterId, 'so_id' => $reuseSo->id, 'actor_id' => $this->salesOfficerId,
            'committed_at' => $now->toISOString(), 'candidate_lots' => [],
            'lines' => [[
                'so_line_id' => $reuseLine->id, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId,
                'quantity_scale' => $scale, 'requested_quantity' => $released, 'protection_mode' => 'unpaid_rsv01',
                'preferred_lot_ids' => [$lotA->id],
            ]],
        ]);
        $this->assertSame('ready', $reuse['outcome'], json_encode($reuse));
        $this->assertSame($released, $reuse['line_outcomes'][0]['reserved_quantity']);

        $latePayments = app(ProcessDueSoDeadlinesService::class);
        $soA->update(['order_kind' => 'preorder']);
        $late = $latePayments->routeLateVerifiedPayment($soA, $lineA->fresh(), $payA, '300.00', $now, User::findOrFail($this->financeId));
        $this->assertSame('routed_to_backorder_acceptance', $late['route_taken']);
        $this->assertSame('backorder_awaiting_acceptance', $lineA->fresh()->demand_state);
        $this->assertSame('payment_hold_reservation_expired', $unpaid->fresh()->status);

        InventoryLot::create([
            'chapter_id' => $this->chapterId, 'variant_id' => $this->variantId, 'location_id' => $this->locationId,
            'unit_id' => $this->unitId, 'lot_code' => 'LOT-RESTOCK', 'condition' => 'USABLE', 'custody' => 'STOCKROOM', 'immediately_allocatable' => true,
            'received_at' => $now, 'quantity_on_hand' => '2', 'original_quantity' => '2',
        ]);
        $lineA->update(['demand_state' => 'payment_hold_reservation_expired']);
        $late = $latePayments->routeLateVerifiedPayment($soA, $lineA->fresh(), $payA, '300.00', $now, User::findOrFail($this->financeId));
        $this->assertSame('new_reserved_paid_protected', $late['route_taken']);
        $this->assertSame('reserved_paid_protected', $lineA->fresh()->demand_state);
        $this->assertSame($unpaid->rsv_01_expires_at->toISOString(), $late['expired_at']);

        $cliTester = new CommandTester(Artisan::all()['sales-orders:process-due-deadlines']);
        $options = ['--chapter' => $this->chapterId, '--json' => true];
        if ($scale === 0) {
            $options['--evaluated-at'] = $now->format('Y-m-d\TH:i:s.u\Z');
        }
        $exit = $cliTester->execute($options);
        $this->assertSame(0, $exit);

        $out = json_decode(trim($cliTester->getDisplay(true)), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('now >= expires_at', $out['boundary_rule_applied']);
        $partial = collect($inline['rsv_01_outcomes'])->firstWhere('reservation_id', $resA->id);
        $this->assertSame('partial_floor_protected_and_unpaid_released', $partial['action']);
        $this->assertSame($released, $partial['released_unpaid_quantity']);
        $this->assertSame($retained, $partial['retained_fractional_credit_php']);
        $this->assertSame('0.00', $partial['credit_forfeited_php']);
        $this->assertTrue($partial['expiry_alert_active']);

        $this->assertSame('lapsed_with_partial_deposit_obligation', $out['rsv_04_outcomes'][0]['action']);
        $this->assertSame('backorder_unfunded_lapsed', $out['rsv_04_outcomes'][0]['to_demand_state']);
        $this->assertSame('backorder_unfunded_lapsed', $lineB->fresh()->demand_state);
        $gate = app(VerifySoProcurementFundingGateParticipantInterface::class);
        $this->assertSame('funding_clock_expired', $gate->verifySoProcurementFundingGate([
            'chapter_id' => $this->chapterId, 'actor_id' => $this->financeId,
            'repf_id' => (string) Str::uuid(), 'evaluated_at' => $now->toISOString(),
            'lines' => [['so_id' => $soB->id, 'so_line_id' => $lineB->id, 'required_quantity' => '3', 'funding_designation_ids' => []]],
        ])['rejection_code']);
        $this->assertTrue($out['rsv_04_outcomes'][0]['automatic_si_adjustment_posted']);
        $this->assertSame('-750.00', $out['rsv_04_outcomes'][0]['si_adjustment_amount_php']);
        $this->assertSame('partial_deposit_unfunded_lapse', $out['rsv_04_outcomes'][0]['stage4_obligation']['kind']);
        $this->assertSame('200.00', $out['rsv_04_outcomes'][0]['stage4_obligation']['amount_php']);
        $this->assertSame('0.00', $out['rsv_04_outcomes'][0]['credit_forfeited_php']);

        $rfOutcome = collect($out['untouched_commitments'])->firstWhere('commitment_kind', 'rf_reservation');
        $this->assertSame('0', $rfOutcome['released_quantity']);

        // SI B automatically adjusted in DB, and RF reservation completely untouched in DB
        $this->assertSame('adjusted', $siB->fresh()->status);
        $this->assertSame('0.00', (string) $siB->fresh()->net_invoice_due_php);
        $this->assertSame('4', (string) (int) StockReservation::where('source_id', $rf->id)->sole()->active_quantity);
        $this->assertDatabaseHas('financial_resolution_obligations', [
            'so_id' => $soB->id,
            'kind' => 'partial_deposit_unfunded_lapse',
        ]);
    }
}
