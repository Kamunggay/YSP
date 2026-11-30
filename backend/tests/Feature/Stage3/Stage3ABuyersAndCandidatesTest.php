<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3;

use App\Models\Buyer;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\User;
use App\Services\Notifications\NotificationSubjectRead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3ABuyersAndCandidatesTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $foreignChapterId;

    private string $salesOfficerId;

    private string $salesReviewerId;

    private string $inventoryId;

    private string $financeId;

    private string $chapterHeadId;

    private string $purchasingId;

    private string $receivingId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chapterId = (string) Str::uuid();
        $this->foreignChapterId = (string) Str::uuid();

        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3A-BUYER', 'name' => 'Cebu Chapter', 'status' => 'live', 'version' => 1]);
        Chapter::create(['id' => $this->foreignChapterId, 'code' => 'DVO-3A-BUYER', 'name' => 'Davao Chapter', 'status' => 'live', 'version' => 1]);

        $this->salesOfficerId = $this->createChapterUser('sales.officer@ysp.invalid', 'Sales Officer', ['SALES_OFFICER']);
        $this->salesReviewerId = $this->createChapterUser('sales.reviewer@ysp.invalid', 'Sales Reviewer', ['SALES_REVIEWER']);
        $this->inventoryId = $this->createChapterUser('inventory@ysp.invalid', 'Inventory Officer', ['INVENTORY']);
        $this->financeId = $this->createChapterUser('finance@ysp.invalid', 'Finance Officer', ['FINANCE']);
        $this->chapterHeadId = $this->createChapterUser('head@ysp.invalid', 'Chapter Head', ['CHAPTER_HEAD']);
        $this->purchasingId = $this->createChapterUser('purchasing@ysp.invalid', 'Purchasing Officer', ['PURCHASING']);
        $this->receivingId = $this->createChapterUser('receiving@ysp.invalid', 'Receiving Officer', ['RECEIVING']);
    }

    /** @param list<string> $duties */
    private function createChapterUser(string $email, string $name, array $duties): string
    {
        $id = (string) Str::uuid();
        User::create([
            'id' => $id,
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

    public function test_buyer_crud_archive_optimistic_locking_idempotency_and_outbox(): void
    {
        $createKey = (string) Str::uuid();
        $payload = [
            'buyer_type' => 'member',
            'display_name' => 'Ana Santos',
            'organization_name' => 'YSP Cebu Core',
            'contact_person' => 'Ana Santos',
            'phone' => '+639171112233',
            'email' => 'ana.santos@ysp.invalid',
            'address' => '101 Fuente Osmena, Cebu',
            'member_reference' => 'MEM-CEB-001',
            'notes' => 'Chapter volunteer.',
        ];

        $created = $this->asBrowserOfficer($this->salesOfficerId, $createKey)
            ->postJson("/api/v1/chapters/{$this->chapterId}/buyers", $payload)
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'false')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.buyer_type', 'member')
            ->assertJsonPath('data.login_account_supported', false)
            ->assertJsonPath('data.snapshot_on_downstream_records', true)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.material_version', 1)
            ->json('data');

        $buyerId = $created['id'];
        $this->assertEqualsCanonicalizing([
            'id', 'chapter_id', 'status', 'buyer_type', 'display_name', 'organization_name',
            'contact_person', 'phone', 'email', 'address', 'member_reference', 'notes',
            'login_account_supported', 'snapshot_on_downstream_records', 'version',
            'material_version', 'created_by', 'updated_by', 'created_at', 'updated_at',
        ], array_keys($created));

        // Exact X-Action-Key replay returns identical response with X-Action-Replayed: true
        $this->asBrowserOfficer($this->salesOfficerId, $createKey)
            ->postJson("/api/v1/chapters/{$this->chapterId}/buyers", $payload)
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'true')
            ->assertJsonPath('data.id', $buyerId);

        // Same X-Action-Key with altered payload triggers 409 action_key_conflict
        $this->asBrowserOfficer($this->salesOfficerId, $createKey)
            ->postJson("/api/v1/chapters/{$this->chapterId}/buyers", array_replace($payload, ['display_name' => 'Changed Name']))
            ->assertConflict()
            ->assertJsonPath('error.code', 'action_key_conflict');

        // Recover operation by action key and by operation_id
        $recovered = $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-operations/by-key?operation_name=createBuyer&action_key={$createKey}")
            ->assertOk()
            ->assertJsonPath('data.operation_name', 'createBuyer')
            ->assertJsonPath('data.resource_id', $buyerId)
            ->json('data');
        $this->assertEqualsCanonicalizing([
            'operation_id', 'chapter_id', 'actor_id', 'operation_name', 'action_key',
            'resource_kind', 'resource_id', 'committed_version', 'committed_material_version',
            'status_code', 'committed_at', 'outcome', 'result',
        ], array_keys($recovered));

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-operations/{$recovered['operation_id']}")
            ->assertOk()
            ->assertJsonPath('data.result.id', $buyerId);

        // Update buyer & verify version increment + optimistic locking
        $replaceKey = (string) Str::uuid();
        $updated = $this->asBrowserOfficer($this->salesReviewerId, $replaceKey)
            ->putJson("/api/v1/chapters/{$this->chapterId}/buyers/{$buyerId}", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'status' => 'active',
                'buyer_type' => 'member',
                'display_name' => 'Ana Maria Santos',
                'organization_name' => 'YSP Cebu Core',
                'contact_person' => 'Ana Santos',
                'phone' => '+639171112233',
                'email' => 'ana.santos@ysp.invalid',
                'address' => '102 Fuente Osmena, Cebu',
                'member_reference' => 'MEM-CEB-001',
                'notes' => 'Updated address.',
            ])
            ->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.material_version', 2)
            ->assertJsonPath('data.display_name', 'Ana Maria Santos')
            ->json('data');

        // Stale version rejected cleanly
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->putJson("/api/v1/chapters/{$this->chapterId}/buyers/{$buyerId}", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'status' => 'archived',
                'buyer_type' => 'member',
                'display_name' => 'Ana Maria Santos',
                'organization_name' => null,
                'contact_person' => null,
                'phone' => null,
                'email' => null,
                'address' => null,
                'member_reference' => 'MEM-CEB-001',
                'notes' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'version_conflict');

        // Deactivate buyer via status=archived (no separate /deactivate route exists)
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->putJson("/api/v1/chapters/{$this->chapterId}/buyers/{$buyerId}", [
                'expected_version' => $updated['version'],
                'expected_material_version' => $updated['material_version'],
                'status' => 'archived',
                'buyer_type' => 'member',
                'display_name' => 'Ana Maria Santos',
                'organization_name' => 'YSP Cebu Core',
                'contact_person' => 'Ana Santos',
                'phone' => '+639171112233',
                'email' => 'ana.santos@ysp.invalid',
                'address' => '102 Fuente Osmena, Cebu',
                'member_reference' => 'MEM-CEB-001',
                'notes' => 'Archived.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'archived')
            ->assertJsonPath('data.version', 3);

        // Outbox & NotificationSubjectRead verification for stage3.buyer.changed.v1
        $outbox = DomainNotificationOutbox::where('event_name', 'stage3.buyer.changed.v1')
            ->where('resource_id', $buyerId)
            ->orderBy('resource_version')
            ->get();
        $this->assertCount(3, $outbox);

        $subjectRead = app(NotificationSubjectRead::class);
        $this->assertTrue($subjectRead->allows(User::findOrFail($this->salesOfficerId), $outbox->last()));
        $this->assertTrue($subjectRead->allows(User::findOrFail($this->financeId), $outbox->last()));
        $this->assertFalse($subjectRead->allows(User::findOrFail($this->purchasingId), $outbox->last()));
        $this->assertFalse($subjectRead->allows(User::findOrFail($this->receivingId), $outbox->last()));
    }

    public function test_buyer_candidate_picker_pagination_filters_stale_cursor_and_duties(): void
    {
        foreach ([
            ['external', 'active', 'Alpha Parish', null],
            ['member', 'active', 'Beta Volunteer', 'MEM-002'],
            ['member', 'active', 'Gamma Leader', 'MEM-003'],
            ['external', 'archived', 'Archived Org', null],
        ] as [$type, $status, $name, $ref]) {
            Buyer::create([
                'chapter_id' => $this->chapterId,
                'buyer_type' => $type,
                'status' => $status,
                'display_name' => $name,
                'name' => $name,
                'organization_name' => $name.' Org',
                'member_reference' => $ref,
                'version' => 1,
                'material_version' => 1,
                'created_by' => $this->salesOfficerId,
            ]);
        }

        // Candidate list excludes archived buyers -> 3 active
        $page1 = $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/candidates/buyers?limit=2")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->json();
        $this->assertEqualsCanonicalizing([
            'buyer_id', 'chapter_id', 'buyer_type', 'display_name', 'organization_name',
            'contact_person', 'phone', 'email', 'member_reference', 'material_version',
            'login_account_supported',
        ], array_keys($page1['data'][0]));
        $cursor = $page1['page']['next_cursor'];
        $this->assertNotNull($cursor);

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/candidates/buyers?limit=2&cursor=".urlencode($cursor))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.display_name', 'Gamma Leader');

        // Filter by buyer_type & search q
        $this->asBrowserOfficer($this->inventoryId)
            ->get("/api/v1/chapters/{$this->chapterId}/candidates/buyers?buyer_type=member&q=MEM-002")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.display_name', 'Beta Volunteer');

        // Mutating a buyer invalidates existing page cursor -> 409 snapshot_stale
        $alpha = Buyer::where('chapter_id', $this->chapterId)->where('display_name', 'Alpha Parish')->firstOrFail();
        $alpha->update(['display_name' => 'Alpha Revised Parish', 'name' => 'Alpha Revised Parish', 'version' => 2, 'material_version' => 2]);

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/candidates/buyers?limit=2&cursor=".urlencode($cursor))
            ->assertConflict()
            ->assertJsonPath('error.code', 'snapshot_stale');

        // Duty matrix & cross-chapter isolation
        $this->asBrowserOfficer($this->chapterHeadId)->get("/api/v1/chapters/{$this->chapterId}/buyers")->assertOk();
        $this->asBrowserOfficer($this->financeId)->get("/api/v1/chapters/{$this->chapterId}/buyers")->assertOk();
        $this->asBrowserOfficer($this->purchasingId)->get("/api/v1/chapters/{$this->chapterId}/buyers")->assertForbidden();
        $this->asBrowserOfficer($this->receivingId)->get("/api/v1/chapters/{$this->chapterId}/buyers")->assertForbidden();

        // Unknown sales-operation returns 404 operation_not_found
        $unknownKey = (string) Str::uuid();
        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-operations/by-key?operation_name=createBuyer&action_key={$unknownKey}")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'operation_not_found');

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->foreignChapterId}/buyers/{$alpha->id}")
            ->assertNotFound();
    }
}
