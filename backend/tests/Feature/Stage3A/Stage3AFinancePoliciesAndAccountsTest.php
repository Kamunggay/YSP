<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3A;

use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OTPHP\TOTP;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3AFinancePoliciesAndAccountsTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $origin = 'https://stage3a-policies.example.invalid';

    private string $chapterId;

    private string $salesOfficerId;

    private string $headId;

    private string $financeId;

    private string $reviewerId;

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
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3A-POL', 'name' => 'Cebu Chapter', 'status' => 'live', 'version' => 1]);

        $this->salesOfficerId = $this->createUser('sales.pol@ysp.invalid', 'Glenn Sales', ['SALES_OFFICER']);
        $this->headId = $this->createUser('head.pol@ysp.invalid', 'Carla Head', ['CHAPTER_HEAD']);
        $this->financeId = $this->createUser('fin.pol@ysp.invalid', 'Efren Finance', ['FINANCE']);
        $this->reviewerId = $this->createUser('rev.pol@ysp.invalid', 'Nadia Reviewer', ['INDEPENDENT_REVIEWER']);

        $this->operator = User::create([
            'id' => (string) Str::uuid(),
            'public_id' => 'op.pol@ysp.invalid',
            'name' => 'Setup Operator',
            'email' => 'op.pol@ysp.invalid',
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
    }

    /** @param list<string> $duties */
    private function createUser(string $email, string $name, array $duties): string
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

    private function runRecordPolicy(
        string $settingKey,
        string $ownership,
        string $schema,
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
            'reason' => 'Configure Stage 3A finance policy.',
            'input' => [
                'setting_key' => $settingKey,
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

    public function test_controlled_setup_enforces_finance_ownership_and_payment_accounts_candidates(): void
    {
        // CHAPTER_HEAD cannot approve SiReferenceSeriesPolicyValue, OrReferenceSeriesPolicyValue, or PaymentAccountsPolicyValue
        $headSi = $this->runRecordPolicy('reference_series', 'operational', 'SiReferenceSeriesPolicyValue', [
            'document_kind' => 'SI',
            'prefix' => 'CEBSI',
            'sequence_width' => 6,
            'year_basis' => 'Asia/Manila',
        ], $this->headId, 'CHAPTER_HEAD');
        $this->assertSame('approval_required', $headSi['code']);

        $headOr = $this->runRecordPolicy('reference_series', 'operational', 'OrReferenceSeriesPolicyValue', [
            'document_kind' => 'OR',
            'prefix' => 'CEBOR',
            'sequence_width' => 6,
            'year_basis' => 'Asia/Manila',
        ], $this->headId, 'CHAPTER_HEAD');
        $this->assertSame('approval_required', $headOr['code']);

        // Missing payment_accounts policy blocks listPaymentAccountCandidates with 409 SetupBlocked
        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("{$this->origin}/api/v1/chapters/{$this->chapterId}/candidates/payment-accounts")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'setup_blocked')
            ->assertJsonPath('error.blockers.0.setting_key', 'payment_accounts')
            ->assertJsonPath('error.blockers.0.approval_owner', 'FINANCE');

        // FINANCE-approved Si, Or, and PaymentAccounts policies commit cleanly
        $finSi = $this->runRecordPolicy('reference_series', 'financial', 'SiReferenceSeriesPolicyValue', [
            'document_kind' => 'SI',
            'prefix' => 'CEBSI',
            'sequence_width' => 6,
            'year_basis' => 'Asia/Manila',
        ], $this->financeId, 'FINANCE');
        $this->assertSame('committed', $finSi['outcome'], json_encode($finSi));

        $finOr = $this->runRecordPolicy('reference_series', 'financial', 'OrReferenceSeriesPolicyValue', [
            'document_kind' => 'OR',
            'prefix' => 'CEBOR',
            'sequence_width' => 6,
            'year_basis' => 'Asia/Manila',
        ], $this->financeId, 'FINANCE');
        $this->assertSame('committed', $finOr['outcome']);

        $cashId = (string) Str::uuid();
        $gcashId = (string) Str::uuid();
        $inactiveId = (string) Str::uuid();
        $finAccounts = $this->runRecordPolicy('payment_accounts', 'financial', 'PaymentAccountsPolicyValue', [
            'accounts' => [
                [
                    'payment_account_id' => $cashId,
                    'channel' => 'cash',
                    'account_code' => 'CEB_CASH_DESK',
                    'label' => 'Cebu Chapter Cash Desk',
                    'treasury_or_account_holder' => 'YSP Cebu Treasury',
                    'masked_account_number' => null,
                    'active' => true,
                ],
                [
                    'payment_account_id' => $gcashId,
                    'channel' => 'gcash',
                    'account_code' => 'CEB_GCASH_OFFICIAL',
                    'label' => 'Cebu Official GCash',
                    'treasury_or_account_holder' => 'YSP Cebu Treasury',
                    'masked_account_number' => '****-***-0188',
                    'active' => true,
                ],
                [
                    'payment_account_id' => $inactiveId,
                    'channel' => 'gcash',
                    'account_code' => 'OLD_GCASH',
                    'label' => 'Retired GCash',
                    'treasury_or_account_holder' => 'YSP Cebu Treasury',
                    'masked_account_number' => '****-***-9999',
                    'active' => false,
                ],
            ],
        ], $this->financeId, 'FINANCE');
        $this->assertSame('committed', $finAccounts['outcome']);
        $this->travel(2)->minutes();

        // List active payment account candidates, filter by channel, search q
        /** @var TestResponse $all */
        $all = $this->asBrowserOfficer($this->salesOfficerId)
            ->get("{$this->origin}/api/v1/chapters/{$this->chapterId}/candidates/payment-accounts")
            ->assertOk();
        $all->assertJsonCount(2, 'data');

        $this->asBrowserOfficer($this->reviewerId)
            ->get("{$this->origin}/api/v1/chapters/{$this->chapterId}/candidates/payment-accounts?channel=gcash&q=0188")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.payment_account_id', $gcashId)
            ->assertJsonPath('data.0.channel', 'gcash');

        // Authority check: CHAPTER_HEAD does not have evidence.read; FINANCE does
        $headAuth = ChapterAuthority::forChapter(User::findOrFail($this->headId), $this->chapterId);
        $finAuth = ChapterAuthority::forChapter(User::findOrFail($this->financeId), $this->chapterId);
        $this->assertFalse($headAuth->allows('evidence.read'));
        $this->assertTrue($finAuth->allows('evidence.read'));
        $this->assertTrue($finAuth->allows('evidence.prepare'));
    }

    public function test_forbidden_public_clock_participant_and_stage4_routes_are_not_registered(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())
            ->map(fn (LaravelRoute $route) => '/'.ltrim($route->uri(), '/'))
            ->all();

        $forbiddenFragments = [
            '/test-clock',
            '/set-clock',
            '/advance-clock',
            '/clock',
            '/process-deadlines',
            '/process-due-so-deadlines',
            '/verify-so-procurement-funding-gate',
            '/check-and-consume-release-coverage',
            '/financial-resolution-obligations',
            '/official-receipts',
        ];

        foreach ($forbiddenFragments as $fragment) {
            foreach ($uris as $uri) {
                $this->assertStringNotContainsString(
                    $fragment,
                    $uri,
                    "Forbidden route {$uri} matches banned fragment {$fragment}"
                );
            }
        }
    }
}
