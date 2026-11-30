<?php

namespace Tests\Feature\Stage3;

use App\Exceptions\ContractException;
use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\EvidenceBlob;
use App\Models\EvidenceRecord;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PaymentHistory;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Services\Sales\ReleaseCoverageService;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class PaymentSubmissionAndRejectionTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $salesId;

    private string $financeId;

    private SalesOrder $so;

    private string $soLineAId;

    private string $soLineBId;

    private string $gcashAccountId;

    private string $cashAccountId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('evidence');

        $this->chapterId = (string) Str::uuid();
        Chapter::create([
            'id' => $this->chapterId,
            'code' => 'CEB-PAY',
            'name' => 'Cebu Chapter',
            'status' => 'live',
            'version' => 1,
        ]);

        $this->salesId = $this->createOfficer('sales.pay@example.invalid', 'Glenn Sales', ['SALES_OFFICER']);
        $this->financeId = $this->createOfficer('finance.pay@example.invalid', 'Efren Finance', ['FINANCE']);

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
            'so_number' => 'CEBSO-2026-000010',
            'so_reference' => 'CEBSO-2026-000010',
            'buyer_id' => $buyer->id,
            'order_kind' => 'immediate',
            'order_date' => '2026-11-30',
            'target_delivery_date' => '2026-12-05',
            'status' => 'approved',
            'buyer_acceptance_status' => 'ACCEPTED',
            'version' => 2,
            'material_version' => 2,
            'created_by' => $this->salesId,
        ]);

        $this->soLineAId = $this->createSoLine($this->so->id, 1, '1000.00');
        $this->soLineBId = $this->createSoLine($this->so->id, 2, '500.00');
        $this->cashAccountId = (string) Str::uuid();
        $this->gcashAccountId = (string) Str::uuid();
    }

    public function test_submit_reupload_evidence_and_reject_payment_without_granting_authority(): void
    {
        $url = "/api/v1/chapters/{$this->chapterId}/payments";
        $paidAt = '2026-11-30T04:00:00.000000Z';

        [$record, $blob] = $this->storeReadyPngEvidence(
            $this->salesId,
            'payment_submission_proof',
            $this->so->id,
        );

        $submitBody = [
            'so_id' => $this->so->id,
            'payment_account_id' => $this->gcashAccountId,
            'channel' => 'gcash',
            'amount_php' => '400.00',
            'channel_transaction_reference' => 'GCASH-CEB-20261130-001',
            'buyer_paid_at' => $paidAt,
            'direct_finance_cash_collection' => false,
            'evidence_id' => $record->id,
            'evidence_version_id' => $blob->version_id,
            'evidence_sha256' => $blob->sha256_hash,
            'notes' => 'GCash deposit screenshot.',
        ];

        // 1. Setup blocked before payment_accounts policy is recorded.
        $actionKey = (string) Str::uuid();
        $this->asBrowserOfficer($this->salesId, $actionKey)
            ->postJson($url, $submitBody)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'setup_blocked')
            ->assertJsonPath('failed_intent_committed', false);

        $this->seedPaymentAccountsPolicy();

        // 2. Submit pending_verification GCash payment with proof -> zero OR & zero authority.
        $created = $this->asBrowserOfficer($this->salesId, $actionKey)
            ->postJson($url, $submitBody)
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'false')
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.or_reference', null)
            ->assertJsonPath('data.grants_credit_authority', false)
            ->assertJsonPath('data.grants_funding_authority', false)
            ->assertJsonPath('data.grants_release_authority', false)
            ->assertJsonPath('data.allocated_total_php', '0.00')
            ->assertJsonPath('data.unallocated_credit_php', '0.00');

        $paymentId = $created->json('data.id');
        $this->assertNotNull($created->json('data.submission_evidence_binding.acknowledgment_id'));
        $this->assertDatabaseHas('domain_notification_outbox', [
            'event_name' => 'stage3.payment.changed.v1',
            'resource_id' => $paymentId,
        ]);

        // Replay returns cached submission; changed payload raises 409 action_key_conflict.
        $this->asBrowserOfficer($this->salesId, $actionKey)
            ->postJson($url, $submitBody)
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'true');

        $this->asBrowserOfficer($this->salesId, $actionKey)
            ->postJson($url, ['amount_php' => '450.00'] + $submitBody)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'action_key_conflict');

        // 3. Replacing blurry payment_submission_proof via /evidence/{id}/versions appends evidence_reuploaded without duplicate Payment.
        $this->sendRawMultipartPaper(
            "/api/v1/chapters/{$this->chapterId}/evidence/{$record->id}/versions",
            $this->salesId,
            (string) Str::uuid(),
            ['expected_version' => '1', 'reason' => 'Replaced blurry GCash screenshot via /evidence without creating duplicate payment.'],
            [['filename' => 'clear.png', 'media_type' => 'image/png', 'bytes' => $this->validPngBytes(2)]]
        )->assertCreated();

        $this->assertSame(1, Payment::count());
        $historyActions = PaymentHistory::where('payment_id', $paymentId)->orderBy('sequence_no')->pluck('action')->all();
        $this->assertSame(['submitted', 'evidence_reuploaded'], $historyActions);

        // 4. Reject payment (FINANCE only, non-blank reason, zero authority).
        $rejectUrl = "/api/v1/chapters/{$this->chapterId}/payments/{$paymentId}/reject";
        $this->asBrowserOfficer($this->salesId, (string) Str::uuid())
            ->postJson($rejectUrl, ['expected_version' => 1, 'expected_material_version' => 1, 'reason' => 'Not permitted'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'duty_denied');

        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson($rejectUrl, ['expected_version' => 1, 'expected_material_version' => 1, 'reason' => '   '])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_input');

        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson($rejectUrl, [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'reason' => 'Unverified screenshot reference did not clear chapter GCash statement.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.or_reference', null)
            ->assertJsonPath('data.grants_credit_authority', false);

        // 5. ReleaseCoverageService::preview enforces verified line-isolated credit (rejects unverified & cross-line credit).
        $coverage = $this->app->make(ReleaseCoverageService::class);
        $this->expectInsufficientCoverage($coverage, [['so_line_id' => $this->soLineAId, 'required_merchandise_value_php' => '500.00']]);

        // Seed a verified payment & allocate ONLY to Line B, then ensure Line A cannot draw from Line B.
        $verified = Payment::create([
            'chapter_id' => $this->chapterId,
            'so_id' => $this->so->id,
            'so_reference' => 'CEBSO-2026-000010',
            'buyer_snapshot' => ['buyer_id' => $this->so->buyer_id],
            'status' => 'verified',
            'version' => 2,
            'material_version' => 2,
            'channel' => 'cash',
            'payment_account_id' => $this->cashAccountId,
            'payment_account_snapshot' => ['payment_account_id' => $this->cashAccountId],
            'amount_php' => '500.00',
            'buyer_paid_at' => now('UTC'),
            'actual_received_at' => now('UTC'),
            'or_reference' => 'CEBOR-2026-000001',
            'grants_credit_authority' => true,
            'grants_funding_authority' => true,
            'grants_release_authority' => true,
            'allocated_total_php' => '500.00',
            'unallocated_credit_php' => '0.00',
            'submitted_by' => ['user_id' => $this->salesId, 'display_name' => 'Glenn Sales'],
            'submitted_at' => now('UTC'),
            'so_line_effects' => [],
        ]);
        PaymentCreditAllocation::create([
            'chapter_id' => $this->chapterId,
            'payment_id' => $verified->id,
            'or_reference' => 'CEBOR-2026-000001',
            'so_id' => $this->so->id,
            'so_line_id' => $this->soLineBId,
            'purpose' => 'release_coverage',
            'amount_php' => '500.00',
            'consumed_release_coverage_php' => '0.00',
            'unconsumed_release_coverage_php' => '500.00',
            'allocated_by' => ['user_id' => $this->financeId, 'display_name' => 'Efren Finance'],
            'allocated_at' => now('UTC'),
        ]);

        // Cross-line credit rejected for Line A.
        $this->expectInsufficientCoverage($coverage, [['so_line_id' => $this->soLineAId, 'required_merchandise_value_php' => '500.00']]);

        // Valid coverage on Line B succeeds with consumed_coverage_php = 0.00 (preview mode).
        $preview = $coverage->previewOrFail($this->chapterId, $this->so, [
            ['so_line_id' => $this->soLineBId, 'required_merchandise_value_php' => '500.00'],
        ]);
        $this->assertSame('0.00', $preview[0]['consumed_coverage_php']);
        $this->assertSame('500.00', $preview[0]['unconsumed_allocated_credit_php']);
        $this->assertGreaterThanOrEqual(3, DomainNotificationOutbox::where('event_name', 'stage3.payment.changed.v1')->count());
    }

    /** @param list<array{so_line_id: string, required_merchandise_value_php: string}> $items */
    private function expectInsufficientCoverage(ReleaseCoverageService $coverage, array $items): void
    {
        try {
            $coverage->previewOrFail($this->chapterId, $this->so, $items);
            $this->fail('Expected insufficient_release_coverage.');
        } catch (ContractException $e) {
            $this->assertSame(409, $e->statusCode);
            $this->assertSame('insufficient_release_coverage', $e->errorCode);
        }
    }

    private function createSoLine(string $soId, int $lineNumber, string $net): string
    {
        return SalesOrderLine::create([
            'so_id' => $soId,
            'line_number' => $lineNumber,
            'variant_id' => (string) Str::uuid(),
            'unit_id' => (string) Str::uuid(),
            'quantity_scale' => 0,
            'ordered_quantity' => 2,
            'reserved_quantity' => 2,
            'available_quantity' => '2',
            'unit_price' => '250.00',
            'approved_unit_price_php' => '250.00',
            'effective_unit_price_php' => '250.00',
            'line_total' => $net,
            'line_net_php' => $net,
            'demand_state' => 'split_available',
        ])->id;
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

    private function seedPaymentAccountsPolicy(): void
    {
        $id = (string) Str::uuid();
        $value = [
            'accounts' => [
                [
                    'payment_account_id' => $this->cashAccountId,
                    'channel' => 'cash',
                    'account_code' => 'CASH-01',
                    'label' => 'Cash Treasury',
                    'treasury_or_account_holder' => 'Cebu Treasury',
                    'masked_account_number' => null,
                    'active' => true,
                ],
                [
                    'payment_account_id' => $this->gcashAccountId,
                    'channel' => 'gcash',
                    'account_code' => 'GCASH-01',
                    'label' => 'Official GCash',
                    'treasury_or_account_holder' => 'YSP Cebu Chapter',
                    'masked_account_number' => '**** 4821',
                    'active' => true,
                ],
            ],
        ];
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
            'user_id' => $this->financeId,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy',
            'entity_id' => $id,
            'details' => [
                'version' => 1,
                'subject_id' => null,
                'value_schema_reference' => '#/components/schemas/PaymentAccountsPolicyValue',
                'value_sha256' => CanonicalJson::sha256($value),
                'approvals' => [['authority' => 'FINANCE', 'approver_id' => $this->financeId]],
            ],
        ]);
    }

    /** @return array{0: EvidenceRecord, 1: EvidenceBlob} */
    private function storeReadyPngEvidence(string $actorId, string $purpose, string $recordId): array
    {
        $bytes = $this->validPngBytes(1);
        $sha = hash('sha256', $bytes);
        $blobId = (string) Str::uuid();
        $versionId = (string) Str::uuid();
        $path = "uploads/{$actorId}/{$blobId}";
        Storage::disk('evidence')->put($path, $bytes);

        $record = EvidenceRecord::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'evidence_type' => 'paper',
            'purpose' => $purpose,
            'record_id' => $recordId,
            'technical_state' => 'ready',
            'created_by' => $actorId,
        ]);
        $blob = EvidenceBlob::create([
            'id' => $blobId,
            'evidence_id' => $record->id,
            'version_id' => $versionId,
            'version' => 1,
            'position' => 1,
            'sha256_hash' => $sha,
            'mime_type' => 'image/png',
            'file_size' => strlen($bytes),
            'payload_path' => $path,
            'created_by' => $actorId,
        ]);

        return [$record, $blob];
    }

    private function validPngBytes(int $shade): string
    {
        $img = imagecreatetruecolor(8, 8);
        $color = imagecolorallocate($img, $shade * 10, 20, 30);
        imagefilledrectangle($img, 0, 0, 7, 7, $color);
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }
}
