<?php

namespace Tests\Feature\Stage3;

use App\Models\Buyer;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\CustomerRelease;
use App\Models\DutyGrant;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class CustomerReleaseReadTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $otherChapterId;

    private string $dispatchId;

    private string $receivingOnlyId;

    private SalesOrder $so;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chapterId = (string) Str::uuid();
        $this->otherChapterId = (string) Str::uuid();
        foreach ([[$this->chapterId, 'CEB-CR'], [$this->otherChapterId, 'DVO-CR']] as [$cid, $code]) {
            Chapter::create(['id' => $cid, 'code' => $code, 'name' => $code, 'status' => 'live', 'version' => 1]);
        }

        $this->dispatchId = $this->createOfficer($this->chapterId, 'dispatch.cr@example.invalid', 'Efren Dispatch', ['DISPATCH']);
        $this->receivingOnlyId = $this->createOfficer($this->chapterId, 'recv.cr@example.invalid', 'Receiving Only', ['RECEIVING']);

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
            'so_number' => 'CEBSO-2026-000020',
            'so_reference' => 'CEBSO-2026-000020',
            'buyer_id' => $buyer->id,
            'order_date' => '2026-11-30',
            'target_delivery_date' => '2026-12-05',
            'status' => 'approved',
            'version' => 2,
            'material_version' => 2,
            'created_by' => $this->dispatchId,
        ]);
    }

    public function test_list_and_read_customer_releases_enforce_duties_filters_pagination_and_anti_enumeration(): void
    {
        $r1 = $this->seedRelease('CEBDR-2026-000001', 'prepared', 'none', 'Mara Santos');
        $r2 = $this->seedRelease('CEBDR-2026-000002', 'acknowledged', 'none', 'Jose Reyes');
        $r3 = $this->seedRelease('CEBDR-2026-000003', 'posted', 'committed', 'Ana Cruz');

        $listUrl = "/api/v1/chapters/{$this->chapterId}/sales-orders/{$this->so->id}/customer-releases";

        $this->asBrowserOfficer($this->receivingOnlyId)
            ->get($listUrl)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'duty_denied');

        $page1 = $this->asBrowserOfficer($this->dispatchId)
            ->get("{$listUrl}?limit=2")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertJsonCount(2, 'data');

        $cursor = $page1->json('page.next_cursor');
        $this->assertNotNull($cursor);

        $this->asBrowserOfficer($this->dispatchId)
            ->get($listUrl.'?limit=2&cursor='.urlencode($cursor))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$listUrl}?eligible_for=post")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $r2->id);

        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$listUrl}?q=Ana&status=posted&eligible_for=print")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $r3->id);

        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$listUrl}?status=bogus")
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'invalid_selector');

        $this->asBrowserOfficer($this->dispatchId)
            ->get("/api/v1/chapters/{$this->chapterId}/customer-releases/{$r1->id}")
            ->assertOk()
            ->assertJsonPath('data.dr_reference', 'CEBDR-2026-000001')
            ->assertJsonPath('data.total_consumed_coverage_php', '0.00')
            ->assertJsonPath('data.handover_fence', 'none')
            ->assertJsonStructure([
                'data' => [
                    'material', 'snapshot', 'line_coverages', 'acknowledgment',
                    'posting', 'reconciliation', 'handover_fence', 'setup_blockers',
                ],
            ]);

        // Cross-chapter access rejected with uniform 404 anti-enumeration.
        $this->asBrowserOfficer($this->dispatchId)
            ->get("/api/v1/chapters/{$this->otherChapterId}/customer-releases/{$r1->id}")
            ->assertNotFound();

        // Snapshot mutation invalidates pagination cursor -> 409 snapshot_stale.
        CustomerRelease::whereKey($r1->id)->update(['notes' => 'Updated note']);
        $this->asBrowserOfficer($this->dispatchId)
            ->get($listUrl.'?limit=2&cursor='.urlencode($cursor))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'snapshot_stale');
    }

    private function seedRelease(string $drRef, string $status, string $fence, string $recipient): CustomerRelease
    {
        $id = (string) Str::uuid();
        $material = [
            'chapter_id' => $this->chapterId,
            'release_id' => $id,
            'dr_reference' => $drRef,
            'dr_reference_policy_id' => (string) Str::uuid(),
            'dr_reference_policy_version' => 1,
            'so_id' => $this->so->id,
            'so_reference' => 'CEBSO-2026-000020',
            'so_material_version' => 2,
            'buyer_snapshot' => ['buyer_id' => $this->so->buyer_id],
            'issuing_officer' => ['user_id' => $this->dispatchId, 'display_name' => 'Efren Dispatch'],
            'recipient_name' => $recipient,
            'recipient_relationship' => 'buyer_self',
            'recipient_id_presented' => null,
            'lines' => [],
            'total_merchandise_value_php' => '500.00',
            'recipient_accepts_partial' => false,
        ];

        return CustomerRelease::create([
            'id' => $id,
            'chapter_id' => $this->chapterId,
            'so_id' => $this->so->id,
            'so_reference' => 'CEBSO-2026-000020',
            'dr_reference' => $drRef,
            'version' => 1,
            'material_version' => 1,
            'status' => $status,
            'handover_fence' => $fence,
            'buyer_snapshot' => ['buyer_id' => $this->so->buyer_id],
            'dr_reference_policy_id' => $material['dr_reference_policy_id'],
            'dr_reference_policy_version' => 1,
            'issuing_officer' => $material['issuing_officer'],
            'recipient_name' => $recipient,
            'recipient_relationship' => 'buyer_self',
            'recipient_accepts_partial' => false,
            'so_material_version' => 2,
            'material' => $material,
            'snapshot' => [
                'target' => ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $id],
                'material_version' => 1,
                'sha256' => CanonicalJson::sha256($material),
            ],
            'line_coverages' => [],
            'total_merchandise_value_php' => '500.00',
            'total_consumed_coverage_php' => $status === 'posted' ? '500.00' : '0.00',
            'created_by' => $material['issuing_officer'],
            'setup_blockers' => [],
        ]);
    }

    private function createOfficer(string $chapterId, string $email, string $name, array $duties): string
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
            'chapter_id' => $chapterId,
            'user_id' => $user->id,
            'membership_status' => 'active',
            'version' => 1,
        ]);
        foreach ($duties as $duty) {
            DutyGrant::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapterId,
                'user_id' => $user->id,
                'duty_code' => $duty,
                'status' => 'active',
                'valid_from' => now()->subDay(),
                'version' => 1,
            ]);
        }

        return $user->id;
    }
}
