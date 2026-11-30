<?php

namespace Tests\Feature\Stage3;

use App\Models\AuditLog;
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

class PaymentAccountCandidatesTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $salesOfficerId;

    private string $purchasingOfficerId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chapterId = (string) Str::uuid();
        Chapter::create([
            'id' => $this->chapterId,
            'code' => 'CEB-PAC',
            'name' => 'Cebu Chapter',
            'status' => 'live',
            'version' => 1,
        ]);

        $this->salesOfficerId = $this->createOfficer('sales.pac@example.invalid', 'Glenn Sales', ['SALES_OFFICER']);
        $this->purchasingOfficerId = $this->createOfficer('purchasing.pac@example.invalid', 'Purchasing Officer', ['PURCHASING']);
    }

    public function test_returns_setup_blocked_when_payment_accounts_policy_missing_then_filters_sorts_and_paginates(): void
    {
        $url = "/api/v1/chapters/{$this->chapterId}/candidates/payment-accounts";

        $this->asBrowserOfficer($this->purchasingOfficerId)
            ->get($url)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'duty_denied');

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get($url)
            ->assertStatus(409)
            ->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('error.code', 'setup_blocked')
            ->assertJsonPath('error.blockers.0.setting_key', 'payment_accounts')
            ->assertJsonPath('error.blockers.0.approval_owner', 'FINANCE')
            ->assertJsonPath('error.blockers.0.state', 'missing');

        $cashId = (string) Str::uuid();
        $gcashBId = (string) Str::uuid();
        $gcashAId = (string) Str::uuid();
        $inactiveId = (string) Str::uuid();

        $policyId = $this->seedPaymentAccountsPolicy([
            ['payment_account_id' => $gcashBId, 'channel' => 'gcash', 'account_code' => 'GCASH-02', 'label' => 'Backup GCash', 'treasury_or_account_holder' => 'YSP Cebu', 'masked_account_number' => '**** 9901', 'active' => true],
            ['payment_account_id' => $inactiveId, 'channel' => 'gcash', 'account_code' => 'GCASH-OLD', 'label' => 'Retired GCash', 'treasury_or_account_holder' => 'YSP Cebu', 'masked_account_number' => '**** 0000', 'active' => false],
            ['payment_account_id' => $cashId, 'channel' => 'cash', 'account_code' => 'CASH-01', 'label' => 'Cash Treasury', 'treasury_or_account_holder' => 'Cebu Treasury', 'masked_account_number' => null, 'active' => true],
            ['payment_account_id' => $gcashAId, 'channel' => 'gcash', 'account_code' => 'GCASH-01', 'label' => 'Primary GCash', 'treasury_or_account_holder' => 'YSP Cebu', 'masked_account_number' => '**** 4821', 'active' => true],
        ]);

        // Deterministic sort: account_code asc (CASH-01, GCASH-01, GCASH-02); inactive omitted.
        $page1 = $this->asBrowserOfficer($this->salesOfficerId)
            ->get("{$url}?limit=2")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertJsonCount(2, 'data');

        $this->assertSame(['CASH-01', 'GCASH-01'], array_column($page1->json('data'), 'account_code'));
        $cursor = $page1->json('page.next_cursor');
        $this->assertNotNull($cursor);

        $page2 = $this->asBrowserOfficer($this->salesOfficerId)
            ->get($url.'?limit=2&cursor='.urlencode($cursor))
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertSame('GCASH-02', $page2->json('data.0.account_code'));
        $this->assertNull($page2->json('page.next_cursor'));

        // Channel + q search filtering and invalid selector rejection.
        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("{$url}?channel=gcash&q=Primary")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.payment_account_id', $gcashAId);

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("{$url}?channel=bank")
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'invalid_selector');

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("{$url}?bogus=1")
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'invalid_selector');

        // Snapshot mutation invalidates cursor (409 snapshot_stale).
        PolicyRecord::whereKey($policyId)->increment('policy_version');
        $audit = AuditLog::where('chapter_id', $this->chapterId)->where('entity_id', $policyId)->firstOrFail();
        $audit->update(['details' => array_replace($audit->details, ['version' => 2])]);
        $this->asBrowserOfficer($this->salesOfficerId)
            ->get($url.'?limit=2&cursor='.urlencode($cursor))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'snapshot_stale');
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

    /** @param list<array<string, mixed>> $accounts */
    private function seedPaymentAccountsPolicy(array $accounts): string
    {
        $id = (string) Str::uuid();
        $value = ['accounts' => $accounts];
        PolicyRecord::create([
            'id' => $id,
            'aggregate_id' => $id,
            'chapter_id' => $this->chapterId,
            'policy_code' => 'payment_accounts',
            'policy_version' => 1,
            'rules_json' => $value,
            'effective_from' => now()->subHour(),
            'effective_until' => null,
        ]);
        AuditLog::create([
            'chapter_id' => $this->chapterId,
            'user_id' => $this->salesOfficerId,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy',
            'entity_id' => $id,
            'details' => [
                'version' => 1,
                'subject_id' => null,
                'value_schema_reference' => '#/components/schemas/PaymentAccountsPolicyValue',
                'value_sha256' => CanonicalJson::sha256($value),
                'approvals' => [['authority' => 'FINANCE', 'approver_id' => $this->salesOfficerId]],
            ],
        ]);

        return $id;
    }
}
