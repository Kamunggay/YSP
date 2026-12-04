<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3B;

use App\Exceptions\ContractException;
use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\CustomerRelease;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\EvidenceRecord;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Authority\ChapterAuthority;
use App\Services\Authority\SetupPolicy;
use App\Services\Evidence\StageTwoEvidenceTarget;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Notifications\NotificationSubjectRead;
use App\Services\Shared\CanonicalJson;
use App\Services\Shared\ReferenceSequenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Tests\TestCase;

class Stage3BDeliveryFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_handover_routes_superseded_and_stage1_actual_issues_intact(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())
            ->map(fn (LaravelRoute $route) => '/'.ltrim($route->uri(), '/'))
            ->all();

        foreach (['/handovers', '/operations/by-idempotency-key'] as $superseded) {
            foreach ($uris as $uri) {
                $this->assertStringNotContainsString($superseded, $uri);
            }
        }

        $this->assertContains('/api/v1/chapters/{chapter_id}/internal-rfs/{rf_id}/actual-issues', $uris);

        $chapterId = (string) Str::uuid();
        foreach ([
            ['GET', '/api/v1/handovers'],
            ['POST', '/api/v1/handovers'],
            ['GET', "/api/v1/handovers/{$chapterId}"],
            ['GET', '/api/v1/operations/by-idempotency-key/test-key'],
            ['GET', "/api/v1/chapters/{$chapterId}/handovers"],
            ['POST', "/api/v1/chapters/{$chapterId}/handovers"],
            ['GET', "/api/v1/chapters/{$chapterId}/handovers/{$chapterId}"],
            ['GET', "/api/v1/chapters/{$chapterId}/operations/by-idempotency-key/test-key"],
        ] as [$method, $path]) {
            $this->json($method, $path)->assertNotFound();
        }
    }

    public function test_customer_release_duties_dr_series_evidence_target_outbox_and_schema_exist(): void
    {
        $this->assertSame(
            ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'INVENTORY', 'DISPATCH', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
            ChapterAuthority::dutiesForAction('customer_releases.read')
        );
        $this->assertSame(['DISPATCH', 'INVENTORY', 'CHAPTER_HEAD'], ChapterAuthority::dutiesForAction('customer_releases.prepare'));
        $this->assertSame(['DISPATCH', 'CHAPTER_HEAD'], ChapterAuthority::dutiesForAction('customer_releases.acknowledge'));
        $this->assertSame(['DISPATCH', 'INVENTORY', 'CHAPTER_HEAD'], ChapterAuthority::dutiesForAction('customer_releases.post'));
        $this->assertSame(['DISPATCH', 'INVENTORY', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'], ChapterAuthority::dutiesForAction('customer_releases.reconcile'));
        $this->assertSame(['DISPATCH', 'INVENTORY', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'], ChapterAuthority::dutiesForAction('customer_release_operations.read'));

        $this->assertSame('DrReferenceSeriesPolicyValue', ReferenceSequenceService::NUMBERED_SERIES_SCHEMAS['DR'] ?? null);
        $this->assertFalse(SetupPolicy::isFinancial('reference_series', '#/components/schemas/DrReferenceSeriesPolicyValue'));
        $this->assertTrue(StageTwoEvidenceTarget::supports('customer_dr_acknowledgment'));

        foreach (['customer_releases', 'customer_release_histories', 'customer_release_movements', 'customer_release_reconciliations'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing {$table}");
        }

        $chapterId = (string) Str::uuid();
        Chapter::create(['id' => $chapterId, 'code' => 'CEB-3B', 'name' => 'Cebu', 'status' => 'live', 'version' => 1]);
        $headId = $this->createOfficer($chapterId, 'head.3b@ysp.invalid', ['CHAPTER_HEAD']);
        $dispatchId = $this->createOfficer($chapterId, 'dispatch.3b@ysp.invalid', ['DISPATCH']);

        // Missing DR reference_series blocks with 409 setup_blocked
        try {
            app(ReferenceSequenceService::class)->nextReference($chapterId, 'DR');
            $this->fail('Expected setup_blocked when DR reference_series is missing.');
        } catch (ContractException $e) {
            $this->assertSame(409, $e->statusCode);
            $this->assertSame('setup_blocked', $e->errorCode);
        }

        // Approved CHAPTER_HEAD DR series issues once-only yearly Asia/Manila reference
        $policyId = (string) Str::uuid();
        $drRules = ['document_kind' => 'DR', 'prefix' => 'CEBDR', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6];
        PolicyRecord::create([
            'id' => $policyId,
            'aggregate_id' => $policyId,
            'chapter_id' => $chapterId,
            'policy_code' => 'reference_series',
            'policy_version' => 1,
            'effective_from' => now()->subMinute(),
            'effective_until' => null,
            'rules_json' => $drRules,
        ]);
        AuditLog::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapterId,
            'user_id' => $headId,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy_record',
            'entity_id' => $policyId,
            'details' => [
                'version' => 1,
                'value_sha256' => CanonicalJson::sha256($drRules),
                'ownership' => 'operational',
                'subject_id' => null,
                'value_schema_reference' => '#/components/schemas/DrReferenceSeriesPolicyValue',
                'approvals' => [['authority' => 'CHAPTER_HEAD', 'user_id' => $headId]],
            ],
        ]);
        $ref = app(ReferenceSequenceService::class)->nextReference($chapterId, 'DR');
        $this->assertStringStartsWith('CEBDR-'.now('Asia/Manila')->year.'-000001', $ref['reference']);

        // Outbox accepts stage3.customer-release.changed.v1 inside transaction; audience maps customer_releases.read
        $releaseId = (string) Str::uuid();
        $outbox = DB::transaction(fn () => app(DomainNotificationOutboxService::class)->recordIntent(
            'stage3.customer-release.changed.v1',
            $chapterId,
            $releaseId,
            1,
            1
        ));
        $this->assertSame('customer_release', $outbox->payload_json['resource_kind']);
        $this->assertSame("private-stage1.chapter.{$chapterId}", $outbox->channel_name);
        $this->assertFalse(app(NotificationSubjectRead::class)->allows(User::findOrFail($dispatchId), new DomainNotificationOutbox([
            'event_name' => 'stage3.customer-release.changed.v1',
            'chapter_id' => $chapterId,
            'resource_id' => $releaseId,
        ])));

        // StageTwoEvidenceTarget authorizes customer_dr_acknowledgment for prepared customer_releases
        $buyerId = (string) Str::uuid();
        Buyer::create([
            'id' => $buyerId,
            'chapter_id' => $chapterId,
            'buyer_type' => 'external',
            'name' => 'Maria Buyer',
            'display_name' => 'Maria Buyer',
            'organization_name' => 'YSP Test',
            'contact_person' => 'Maria Buyer',
            'phone' => '+63-917-555-0100',
            'email' => 'maria@ysp.invalid',
            'address' => 'Cebu',
            'status' => 'active',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $dispatchId,
        ]);
        $soId = (string) Str::uuid();
        SalesOrder::create([
            'id' => $soId,
            'chapter_id' => $chapterId,
            'buyer_id' => $buyerId,
            'so_number' => 'CEBSO-2026-000001',
            'so_reference' => 'CEBSO-2026-000001',
            'status' => 'approved',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $dispatchId,
        ]);
        CustomerRelease::create([
            'id' => $releaseId,
            'chapter_id' => $chapterId,
            'so_id' => $soId,
            'so_reference' => 'CEBSO-2026-000001',
            'dr_reference' => $ref['reference'],
            'status' => 'prepared',
            'handover_fence' => 'none',
            'buyer_snapshot' => ['buyer_id' => (string) Str::uuid()],
            'dr_reference_policy_id' => (string) Str::uuid(),
            'dr_reference_policy_version' => 1,
            'issuing_officer_json' => ['user_id' => $dispatchId],
            'recipient_name' => 'Maria Buyer',
            'recipient_relationship' => 'buyer_self',
            'so_material_version' => 1,
            'material_json' => ['lines' => []],
            'snapshot_json' => ['sha256' => str_repeat('a', 64)],
            'line_coverages_json' => [],
            'total_merchandise_value_php' => '100.00',
            'total_consumed_coverage_php' => '0.00',
            'created_by' => $dispatchId,
            'created_by_json' => ['user_id' => $dispatchId],
            'setup_blockers_json' => [],
        ]);
        $authority = ChapterAuthority::forChapter(User::findOrFail($dispatchId), $chapterId);
        $this->assertTrue(StageTwoEvidenceTarget::authorize($authority, 'customer_dr_acknowledgment', $releaseId, true, new EvidenceRecord));
    }

    /** @param list<string> $duties */
    private function createOfficer(string $chapterId, string $email, array $duties): string
    {
        $id = (string) Str::uuid();
        $user = User::create([
            'id' => $id,
            'public_id' => $email,
            'name' => $email,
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
            'chapter_id' => $chapterId,
            'user_id' => $id,
            'membership_status' => 'active',
            'version' => 1,
        ]);
        foreach ($duties as $duty) {
            DutyGrant::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'user_id' => $id,
                'duty_code' => $duty,
                'status' => 'active',
                'is_alternate' => false,
                'valid_from' => now()->subDay(),
                'valid_until' => null,
            ]);
        }

        return $id;
    }
}
