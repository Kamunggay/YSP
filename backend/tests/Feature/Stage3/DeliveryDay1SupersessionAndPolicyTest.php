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
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeliveryDay1SupersessionAndPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_handover_placeholder_routes_are_superseded_and_delivery_duties_and_schema_exist(): void
    {
        $apiUris = collect(Route::getRoutes()->getRoutes())
            ->map(fn (LaravelRoute $route) => '/'.ltrim($route->uri(), '/'))
            ->all();

        foreach (['/handovers', '/operations/by-idempotency-key'] as $supersededFragment) {
            foreach ($apiUris as $uri) {
                $this->assertStringNotContainsString(
                    $supersededFragment,
                    $uri,
                    "Legacy placeholder route {$uri} violates x-stage3-supersession."
                );
            }
        }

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

        $expectedDuties = [
            'customer_releases.read' => ['SALES_OFFICER', 'SALES_REVIEWER', 'FINANCE', 'INVENTORY', 'DISPATCH', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
            'customer_releases.prepare' => ['DISPATCH', 'INVENTORY', 'CHAPTER_HEAD'],
            'customer_releases.acknowledge' => ['DISPATCH', 'CHAPTER_HEAD'],
            'customer_releases.post' => ['DISPATCH', 'INVENTORY', 'CHAPTER_HEAD'],
            'customer_releases.reconcile' => ['DISPATCH', 'INVENTORY', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
            'customer_release_operations.read' => ['DISPATCH', 'INVENTORY', 'INDEPENDENT_REVIEWER', 'CHAPTER_HEAD'],
        ];
        foreach ($expectedDuties as $action => $duties) {
            $this->assertSame($duties, ChapterAuthority::dutiesForAction($action));
        }

        foreach (['customer_releases', 'customer_release_histories', 'customer_release_movements', 'customer_release_reconciliations'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing Delivery table {$table}");
        }

        $outbox = $this->app->make(DomainNotificationOutboxService::class);
        DB::transaction(function () use ($outbox, $chapterId): void {
            $intent = $outbox->recordIntent('stage3.customer-release.changed.v1', $chapterId, (string) Str::uuid(), 1, 1);
            $this->assertSame('customer_release', $intent->payload_json['resource_kind']);
            $this->assertCount(8, $intent->payload_json);
        });
    }

    public function test_dr_reference_series_requires_chapter_head_policy_and_allocates_yearly_sequence(): void
    {
        $chapter = Chapter::create([
            'id' => (string) Str::uuid(),
            'code' => 'SYN-DR',
            'name' => 'Stage 3 Delivery Chapter',
            'status' => 'live',
            'version' => 1,
        ]);
        $head = User::create([
            'id' => (string) Str::uuid(),
            'public_id' => 'head.dr@example.invalid',
            'name' => 'Chapter Head',
            'email' => 'head.dr@example.invalid',
            'password_hash' => hash('sha256', 'Password123!'),
            'status' => 'active',
            'version' => 1,
        ]);
        ChapterMembership::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'user_id' => $head->id,
            'membership_status' => 'active',
            'version' => 1,
        ]);

        $sequences = $this->app->make(ReferenceSequenceService::class);
        try {
            $sequences->nextReference($chapter->id, 'DR');
            $this->fail('Expected 409 setup_blocked for missing DR series.');
        } catch (ContractException $e) {
            $this->assertSame(409, $e->statusCode);
            $this->assertSame('setup_blocked', $e->errorCode);
            $this->assertSame('CHAPTER_HEAD', $e->extra['setup_blockers'][0]['approval_owner']);
        }

        $targetId = (string) Str::uuid();
        $recorded = DB::transaction(fn () => SetupPolicy::record([
            'chapter_id' => $chapter->id,
            'target_id' => $targetId,
            'expected_version' => 0,
            'input' => [
                'setting_key' => 'reference_series',
                'subject_id' => null,
                'ownership' => 'operational',
                'value_schema_reference' => '#/components/schemas/DrReferenceSeriesPolicyValue',
                'value' => CanonicalJson::encode([
                    'document_kind' => 'DR',
                    'prefix' => 'CEBDR',
                    'year_basis' => 'Asia/Manila',
                    'sequence_width' => 6,
                ]),
                'effective_from' => now('UTC')->addSecond()->format('Y-m-d\TH:i:s.u\Z'),
                'effective_until' => null,
            ],
        ], collect([$head->id => $head])));

        PolicyRecord::whereKey($recorded['policy_record_id'])->update(['effective_from' => now('UTC')->subMinute()]);
        AuditLog::create([
            'chapter_id' => $chapter->id,
            'user_id' => $head->id,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy',
            'entity_id' => $targetId,
            'details' => $recorded + [
                'version' => 1,
                'approvals' => [['authority' => 'CHAPTER_HEAD', 'approver_id' => $head->id]],
            ],
        ]);

        $year = now('Asia/Manila')->year;
        $allocated = $sequences->nextReference($chapter->id, 'DR');
        $this->assertSame("CEBDR-{$year}-000001", $allocated['reference']);
    }
}
