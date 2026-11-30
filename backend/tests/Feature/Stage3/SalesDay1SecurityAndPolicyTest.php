<?php

namespace Tests\Feature\Stage3;

use App\Exceptions\ContractException;
use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\PolicyRecord;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Authority\SetupPolicy;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalesDay1SecurityAndPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_stage3_sales_action_duties_outbox_and_finance_schema_exist(): void
    {
        $expectedDuties = [
            'payment_accounts.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'DISPATCH', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
            'sales_invoices.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'DISPATCH', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
            'sales_invoices.manage' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'CHAPTER_HEAD'],
            'sales_invoices.adjust' => ['FINANCE', 'CHAPTER_HEAD'],
            'payments.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'DISPATCH', 'PURCHASING', 'BUDGET_APPROVER', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
            'payments.submit' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'CHAPTER_HEAD'],
            'payments.verify' => ['FINANCE'],
            'payments.allocate' => ['FINANCE'],
            'sales_orders.approve_backorder_cost' => ['FINANCE'],
            'sales_orders.resolve_backorder_cost' => ['SALES_REVIEWER', 'BUDGET_APPROVER', 'CHAPTER_HEAD'],
            'finance_operations.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
            'reports.finance.read' => ['FINANCE', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        ];

        foreach ($expectedDuties as $action => $duties) {
            $this->assertSame($duties, ChapterAuthority::dutiesForAction($action), "Duty mismatch on {$action}");
        }

        foreach ([
            'sales_invoices',
            'sales_invoice_lines',
            'sales_invoice_adjustments',
            'sales_invoice_histories',
            'payments',
            'payment_histories',
            'payment_credit_allocations',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing Stage 3 Sales table {$table}");
        }

        $chapterId = (string) Str::uuid();
        $resourceId = (string) Str::uuid();
        $outbox = $this->app->make(DomainNotificationOutboxService::class);

        DB::transaction(function () use ($outbox, $chapterId, $resourceId): void {
            $siIntent = $outbox->recordIntent('stage3.sales-invoice.changed.v1', $chapterId, $resourceId, 1, 1);
            $payIntent = $outbox->recordIntent('stage3.payment.changed.v1', $chapterId, (string) Str::uuid(), 1, 1);

            $this->assertSame('sales_invoice', $siIntent->payload_json['resource_kind']);
            $this->assertSame('payment', $payIntent->payload_json['resource_kind']);
            $this->assertCount(8, $siIntent->payload_json);
            $this->assertSame("private-stage1.chapter.{$chapterId}", $siIntent->channel_name);
        });
    }

    public function test_finance_policies_payment_accounts_si_and_or_enforce_strict_validation_and_setup_blockers(): void
    {
        $chapter = Chapter::create([
            'id' => (string) Str::uuid(),
            'code' => 'SYN-S3',
            'name' => 'Stage 3 Sales Chapter',
            'status' => 'live',
            'version' => 1,
        ]);
        $approver = User::create([
            'id' => (string) Str::uuid(),
            'public_id' => 'finance.s3@example.invalid',
            'name' => 'Efren Finance',
            'email' => 'finance.s3@example.invalid',
            'password_hash' => hash('sha256', 'Password123!'),
            'status' => 'active',
            'version' => 1,
        ]);
        ChapterMembership::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'user_id' => $approver->id,
            'membership_status' => 'active',
            'version' => 1,
        ]);

        $sequences = $this->app->make(ReferenceSequenceService::class);
        foreach (['SI', 'OR'] as $kind) {
            try {
                $sequences->nextReference($chapter->id, $kind);
                $this->fail("Expected 409 setup_blocked for missing {$kind} series.");
            } catch (ContractException $e) {
                $this->assertSame(409, $e->statusCode);
                $this->assertSame('setup_blocked', $e->errorCode);
                $this->assertSame('FINANCE', $e->extra['setup_blockers'][0]['approval_owner']);
                $this->assertSame('missing', $e->extra['setup_blockers'][0]['state']);
            }
        }

        $effectiveFrom = now('UTC')->addSecond()->format('Y-m-d\TH:i:s.u\Z');
        $users = collect([$approver->id => $approver]);

        DB::transaction(function () use ($chapter, $approver, $effectiveFrom, $users): void {
            $accountsPayload = [
                'chapter_id' => $chapter->id,
                'target_id' => (string) Str::uuid(),
                'expected_version' => 0,
                'input' => [
                    'setting_key' => 'payment_accounts',
                    'subject_id' => null,
                    'ownership' => 'financial',
                    'value_schema_reference' => '#/components/schemas/PaymentAccountsPolicyValue',
                    'value' => CanonicalJson::encode([
                        'accounts' => [
                            [
                                'payment_account_id' => (string) Str::uuid(),
                                'channel' => 'cash',
                                'account_code' => 'CASH-MAIN',
                                'label' => 'Chapter Cash Treasury',
                                'treasury_or_account_holder' => 'Cebu Chapter Treasury',
                                'masked_account_number' => null,
                                'active' => true,
                            ],
                            [
                                'payment_account_id' => (string) Str::uuid(),
                                'channel' => 'gcash',
                                'account_code' => 'GCASH-01',
                                'label' => 'Official Chapter GCash',
                                'treasury_or_account_holder' => 'YSP Cebu Chapter',
                                'masked_account_number' => '**** 4821',
                                'active' => true,
                            ],
                        ],
                    ]),
                    'effective_from' => $effectiveFrom,
                    'effective_until' => null,
                ],
            ];
            $recorded = SetupPolicy::record($accountsPayload, $users);
            PolicyRecord::whereKey($recorded['policy_record_id'])->update([
                'effective_from' => now('UTC')->subMinute(),
            ]);
            AuditLog::create([
                'chapter_id' => $chapter->id,
                'user_id' => $approver->id,
                'action' => 'controlled:recordPolicy',
                'entity_type' => 'policy',
                'entity_id' => $accountsPayload['target_id'],
                'details' => $recorded + [
                    'version' => 1,
                    'approvals' => [['authority' => 'FINANCE', 'approver_id' => $approver->id]],
                ],
            ]);

            foreach (['SI' => 'SiReferenceSeriesPolicyValue', 'OR' => 'OrReferenceSeriesPolicyValue'] as $kind => $schema) {
                $targetId = (string) Str::uuid();
                $seriesRecorded = SetupPolicy::record([
                    'chapter_id' => $chapter->id,
                    'target_id' => $targetId,
                    'expected_version' => 0,
                    'input' => [
                        'setting_key' => 'reference_series',
                        'subject_id' => null,
                        'ownership' => 'financial',
                        'value_schema_reference' => "#/components/schemas/{$schema}",
                        'value' => CanonicalJson::encode([
                            'document_kind' => $kind,
                            'prefix' => "CEB{$kind}",
                            'year_basis' => 'Asia/Manila',
                            'sequence_width' => 6,
                        ]),
                        'effective_from' => $effectiveFrom,
                        'effective_until' => null,
                    ],
                ], $users);
                PolicyRecord::whereKey($seriesRecorded['policy_record_id'])->update([
                    'effective_from' => now('UTC')->subMinute(),
                ]);
                AuditLog::create([
                    'chapter_id' => $chapter->id,
                    'user_id' => $approver->id,
                    'action' => 'controlled:recordPolicy',
                    'entity_type' => 'policy',
                    'entity_id' => $targetId,
                    'details' => $seriesRecorded + [
                        'version' => 1,
                        'approvals' => [['authority' => 'FINANCE', 'approver_id' => $approver->id]],
                    ],
                ]);
            }
        });

        $year = now('Asia/Manila')->year;
        $siRef = $sequences->nextReference($chapter->id, 'SI');
        $orRef = $sequences->nextReference($chapter->id, 'OR');
        $this->assertSame("CEBSI-{$year}-000001", $siRef['reference']);
        $this->assertSame("CEBOR-{$year}-000001", $orRef['reference']);
    }
}
