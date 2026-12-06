<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4B;

use App\Models\Adj;
use App\Models\AuditLog;
use App\Models\Booth;
use App\Models\BoothCount;
use App\Models\BoothReturn;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\EvidenceBlob;
use App\Models\EvidenceRecord;
use App\Models\InventoryLot;
use App\Models\InventoryPosting;
use App\Models\InternalRf;
use App\Models\InternalRfVersion;
use App\Models\DomainNotificationOutbox;
use App\Models\PolicyRecord;
use App\Models\User;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\Feature\Concerns\RunsOverlappingMysqlWorkers;
use Tests\TestCase;

final class Stage4BBoothCloseoutMysqlConcurrencyTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use DatabaseTruncation;
    use RunsOverlappingMysqlWorkers;

    private string $chapterId;

    private string $eventId;

    private string $unitId;

    private string $variantId;

    private string $stockroomLocationId;

    private string $boothLocationId;

    private string $custodianId;

    private string $cashierId;

    private string $headId;

    private string $financeId;

    private string $inventoryId;

    private string $dispatchId;

    private string $reviewerId;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires independent MySQL InnoDB transactions.');
        }

        Storage::fake('evidence');
        $this->browserOrigin = 'https://stage4b-concurrency.example.invalid';
        config(['app.url' => $this->browserOrigin]);
        app('url')->useOrigin($this->browserOrigin);
        app('url')->forceScheme('https');

        $chapter = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'CEB', 'name' => 'YSP Cebu', 'status' => 'active']);
        $this->chapterId = $chapter->id;
        $this->eventId = (string) Str::uuid();
        DB::table('chapter_events')->insert([
            'id' => $this->eventId, 'chapter_id' => $this->chapterId, 'code' => 'EVT-4BC', 'name' => 'Concurrency Fair',
            'status' => 'active', 'starts_at' => now('UTC')->subDays(2), 'ends_at' => now('UTC')->addDays(2),
        ]);

        $this->unitId = CatalogueUnit::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'PCS', 'name' => 'Piece', 'quantity_kind' => 'piece', 'quantity_scale' => 0, 'state' => 'active'])->id;
        $item = CatalogueItem::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'SHIRT', 'name' => 'Shirt', 'unit_id' => $this->unitId, 'state' => 'active']);
        $this->variantId = CatalogueVariant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'item_id' => $item->id, 'unit_id' => $this->unitId, 'sku' => 'SHIRT-C', 'label' => 'Shirt', 'quantity_scale' => 0, 'state' => 'active'])->id;
        $this->stockroomLocationId = CatalogueLocation::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'MAIN', 'name' => 'Main', 'kind' => 'stockroom', 'is_active' => true, 'state' => 'active'])->id;
        $this->boothLocationId = CatalogueLocation::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'BTH-C', 'name' => 'Booth C', 'kind' => 'booth', 'is_active' => true, 'state' => 'active'])->id;

        $this->custodianId = $this->seedOfficer(['BOOTH_CUSTODIAN'], 'Custodian');
        $this->cashierId = $this->seedOfficer(['BOOTH_CASHIER'], 'Cashier');
        $this->headId = $this->seedOfficer(['CHAPTER_HEAD'], 'Head');
        $this->financeId = $this->seedOfficer(['FINANCE'], 'Finance');
        $this->inventoryId = $this->seedOfficer(['INVENTORY'], 'Inventory');
        $this->dispatchId = $this->seedOfficer(['DISPATCH'], 'Dispatch');
        $this->reviewerId = $this->seedOfficer(['INDEPENDENT_REVIEWER'], 'Reviewer');

        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'BoothReferenceSeriesPolicyValue', ['document_kind' => 'BOOTH', 'prefix' => 'CEBBTH', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue', ['document_kind' => 'IS_AR', 'prefix' => 'CEBISAR', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'AdjReferenceSeriesPolicyValue', ['document_kind' => 'ADJ', 'prefix' => 'CEBADJ', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('booth_policy', 'FINANCE', 'BoothPolicyValue', [
            'max_float_php' => '5000.00', 'default_remittance_window_hours' => 24, 'allow_event_price_override' => true,
            'require_finance_approval_for_price_override' => true, 'allow_manual_or_booklets' => true, 'max_manual_or_booklet_size' => 100, 'require_independent_closeout_review' => true,
        ]);
        $this->seedPolicy('adj_operational_policy', 'CHAPTER_HEAD', 'AdjOperationalPolicyValue', [
            'return_window_days' => 14, 'ordinary_claim_approving_duties' => ['INVENTORY'], 'variance_fallback_approving_duties' => ['INDEPENDENT_REVIEWER'],
            'require_inspection_before_claim_approval' => true, 'require_recount_before_variance_approval' => true,
        ]);
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql' && isset($this->chapterId)) {
            $this->truncateTablesForAllConnections();
        }
        parent::tearDown();
    }

    public function test_concurrent_prepare_and_post_booth_return_races(): void
    {
        ['booth' => $booth, 'lot' => $lot, 'count' => $count] = $this->seedCountedBooth('10', '10', '0');
        $base = "/api/v1/chapters/{$this->chapterId}";

        $prepPayload = [
            'expected_booth_version' => (int) $booth->version,
            'count_id' => $count->id,
            'stockroom_receiver_id' => $this->dispatchId,
            'lines' => [[
                'variant_id' => $this->variantId, 'lot_id' => $lot->id, 'quantity' => '10',
                'ranges' => [['stock_lot_id' => $lot->id, 'basis_segment_id' => $lot->basis_segment_id, 'offset_quantity' => '0', 'quantity' => '10']],
            ]],
        ];

        $results = $this->race($booth, [
            $this->job($this->inventoryId, "{$base}/booths/{$booth->id}/returns", $prepPayload),
            $this->job($this->dispatchId, "{$base}/booths/{$booth->id}/returns", $prepPayload),
        ]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([201, 409], $statuses, json_encode($results));

        $ret = BoothReturn::where('booth_id', $booth->id)->where('status', 'prepared')->firstOrFail();
        $ev = $this->storeReadyPng('booth_return_acknowledgment', $ret->id);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth->id}/returns/{$ret->id}/acknowledgments", [
                'expected_version' => 1, 'mode' => 'canvas_signature', 'recipient_id' => $this->dispatchId,
                'acknowledged_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'), 'snapshot' => $ret->snapshot_json, 'bytes' => $ev,
            ])->assertOk();

        $postResults = $this->race($booth, [
            $this->job($this->inventoryId, "{$base}/booths/{$booth->id}/returns/{$ret->id}/post", ['expected_version' => 2]),
            $this->job($this->dispatchId, "{$base}/booths/{$booth->id}/returns/{$ret->id}/post", ['expected_version' => 2]),
        ]);
        $postStatuses = array_column($postResults, 'status');
        sort($postStatuses);
        $this->assertSame([200, 409], $postStatuses, json_encode($postResults));
        $this->assertSame('10', (string) (int) InventoryLot::where('chapter_id', $this->chapterId)->where('custody', 'STOCKROOM')->sum('quantity_on_hand'));
    }

    public function test_concurrent_close_booth_vs_post_adj_and_approve_adj_races(): void
    {
        ['booth' => $booth, 'adj' => $adj] = $this->seedCountedBooth('10', '0', '10');
        $base = "/api/v1/chapters/{$this->chapterId}";

        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())->postJson("{$base}/adjs/{$adj->id}/submit", ['expected_version' => 1])->assertOk();
        $lines = [['source_line_id' => $adj->lines_json[0]['source_line_id'], 'recounted_quantity' => '0']];
        $ev = $this->storeReadyPng('adj_variance_count_sheet', $adj->id);
        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$adj->id}/recount", [
                'expected_version' => 2, 'lines' => $lines,
                'evidence' => ['snapshot' => ['target' => ['purpose' => 'adj_variance_count_sheet', 'record_id' => $adj->id], 'material_version' => 1, 'sha256' => CanonicalJson::sha256(['adj_id' => $adj->id, 'material_version' => 1, 'lines' => $lines])], 'bytes' => $ev],
            ])->assertOk();

        // Concurrent approveAdj for the same slot: exactly one wins.
        $slotResults = $this->race($booth, [
            $this->job($this->headId, "{$base}/adjs/{$adj->id}/approvals", ['expected_version' => 3, 'slot' => 'chapter_head', 'reason' => 'Race A']),
            $this->job($this->headId, "{$base}/adjs/{$adj->id}/approvals", ['expected_version' => 3, 'slot' => 'chapter_head', 'reason' => 'Race B']),
        ]);
        $slotStatuses = array_column($slotResults, 'status');
        sort($slotStatuses);
        $this->assertSame([200, 409], $slotStatuses, json_encode($slotResults));

        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$adj->id}/approvals", ['expected_version' => 4, 'slot' => 'finance', 'reason' => 'Finance'])
            ->assertOk();

        // Concurrent postAdj vs closeBooth under Booth -> Adj lock ordering: zero deadlocks.
        $boothVer = (int) Booth::findOrFail($booth->id)->version;
        $raceResults = $this->race($booth, [
            $this->job($this->dispatchId, "{$base}/adjs/{$adj->id}/post", ['expected_version' => 5]),
            $this->job($this->headId, "{$base}/booths/{$booth->id}/close", ['expected_version' => $boothVer]),
        ]);
        $this->assertSame([200, 409], array_column($raceResults, 'status'), json_encode($raceResults));
        $this->assertSame('resolved', $adj->fresh()->status);
        $this->assertSame(1, InventoryPosting::count());

        $this->assertCloseRace($booth->fresh(), $base);
    }

    public function test_concurrent_post_adj_commits_one_inventory_posting(): void
    {
        ['booth' => $booth, 'adj' => $adj] = $this->seedCountedBooth('10', '0', '10');
        $base = "/api/v1/chapters/{$this->chapterId}";
        $adj->update(['reference_number' => 'CEBADJ-2026-000001', 'status' => 'approved', 'recount_json' => ['lines' => []]]);
        foreach (['chapter_head' => $this->headId, 'finance' => $this->financeId] as $slot => $actor) {
            $adj->approvals()->create([
                'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'actor_user_id' => $actor,
                'duty' => strtoupper($slot), 'slot' => $slot, 'material_version' => 1, 'approved_at' => now('UTC'), 'reason' => 'Approved count',
            ]);
        }
        $results = $this->race($booth, [
            $this->job($this->dispatchId, "{$base}/adjs/{$adj->id}/post", ['expected_version' => 1]),
            $this->job($this->inventoryId, "{$base}/adjs/{$adj->id}/post", ['expected_version' => 1]),
        ]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 409], $statuses, json_encode($results));
        $this->assertSame('resolved', $adj->fresh()->status);
        $this->assertSame(1, InventoryPosting::count());
    }

    private function assertCloseRace(Booth $booth, string $base): void
    {
        $rf = InternalRf::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'booth_id' => $booth->id,
            'purpose' => 'booth_checkout', 'status' => 'approved', 'fulfillment_status' => 'open',
            'requester_user_id' => $this->dispatchId, 'version' => 1, 'material_version' => 1, 'progress_version' => 1,
        ]);
        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth->id}/closeout-review", [
                'expected_booth_version' => (int) $booth->version, 'actual_counted_cash_php' => '0.00',
            ])->assertCreated();
        $outboxBefore = DomainNotificationOutbox::count();
        $close = $this->race($booth, [
            $this->job($this->headId, "{$base}/booths/{$booth->id}/close", ['expected_version' => (int) $booth->version]),
            $this->job($this->headId, "{$base}/booths/{$booth->id}/close", ['expected_version' => (int) $booth->version]),
        ]);
        $statuses = array_column($close, 'status');
        sort($statuses);
        $this->assertSame([200, 409], $statuses, json_encode($close));
        $this->assertSame('closed', $booth->fresh()->status);
        $this->assertSame($booth->version + 1, $booth->fresh()->version);
        $this->assertNotNull($rf->fresh()->closed_at);
        $this->assertSame(1, InternalRfVersion::where('rf_id', $rf->id)->where('event_type', 'booth_closed')->count());
        $this->assertSame($outboxBefore + 2, DomainNotificationOutbox::count());

    }

    /** @return array{booth: Booth, lot: InventoryLot, count: BoothCount, adj: ?Adj} */
    private function seedCountedBooth(string $qty, string $usable, string $unexplained): array
    {
        $booth = Booth::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'event_id' => $this->eventId, 'reference' => 'CEBBTH-2026-000001',
            'name' => 'Concurrency Booth', 'location_id' => $this->boothLocationId, 'status' => 'checked_out', 'version' => 5, 'material_version' => 1,
            'prepared_by' => $this->custodianId, 'custodian_id' => $this->custodianId, 'cashier_id' => $this->cashierId,
            'opens_at' => now('UTC')->subHour(), 'closes_at' => now('UTC')->addHour(), 'authorized_float_php' => '0.00',
            'remittance_due_at' => now('UTC')->addHours(2), 'prices_json' => [['variant_id' => $this->variantId, 'source' => 'catalogue_price', 'price_php' => '50.00']],
        ]);
        $lot = InventoryLot::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId,
            'location_id' => $this->boothLocationId, 'lot_code' => 'BTH-C', 'condition' => 'USABLE', 'custody' => 'BOOTH',
            'custodian_user_id' => $this->custodianId, 'quantity_on_hand' => $qty, 'original_quantity' => $qty, 'quantity_scale' => 0, 'stock_version' => 1, 'material_version' => 1,
        ]);
        $lot->basis_segment_id = $lot->id;
        $lot->save();

        $base = "/api/v1/chapters/{$this->chapterId}";
        $ev = $this->storeReadyPng('booth_count_sheet', $booth->id);
        $countRes = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth->id}/counts", [
                'expected_booth_version' => 5, 'counted_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
                'lines' => [['variant_id' => $this->variantId, 'usable_quantity' => $usable, 'damaged_quantity' => '0', 'unexplained_quantity' => $unexplained, 'condition' => 'Verified']],
                'evidence' => $ev,
            ])->assertCreated();
        $count = BoothCount::findOrFail($countRes->json('data.id'));
        $adjId = $countRes->json('data.lines.0.variance_adj_id');

        return ['booth' => $booth->fresh(), 'lot' => $lot, 'count' => $count, 'adj' => $adjId ? Adj::findOrFail($adjId) : null];
    }

    private function race(Booth $booth, array $jobs): array
    {
        $deadlocks = DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value;
        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM booths WHERE id = ? FOR UPDATE', [$booth->id], $jobs,
        );
        $this->assertSame(count($jobs), $waiters, json_encode($results));
        $this->assertSame($deadlocks, DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->Value);

        return $results;
    }

    private function job(string $actorId, string $path, array $body): array
    {
        return $this->browserSessionFor($actorId) + [
            'origin' => $this->browserOrigin,
            'path' => $path,
            'body' => $body,
            'action_key' => (string) Str::uuid(),
            'evidence_root' => Storage::disk('evidence')->path(''),
        ];
    }

    private function seedOfficer(array $duties, string $name): string
    {
        $email = Str::slug($name).'-'.Str::random(6).'@ysp.invalid';
        $user = User::create([
            'id' => (string) Str::uuid(), 'public_id' => $email, 'name' => $name, 'email' => $email,
            'password_hash' => hash('sha256', 'Password123!'), 'status' => 'active', 'version' => 1,
        ]);
        $user->mfaCredential()->create(['secret' => '', 'encrypted_seed' => TOTP::generate()->getSecret(), 'is_confirmed' => true]);
        ChapterMembership::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $user->id, 'membership_status' => 'active', 'version' => 1]);
        foreach ($duties as $duty) {
            DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $user->id, 'duty_code' => $duty, 'status' => 'active', 'is_alternate' => false, 'valid_from' => now('UTC')->subDay(), 'valid_until' => null]);
        }

        return $user->id;
    }

    private function seedPolicy(string $code, string $owner, string $schema, array $rules): void
    {
        $id = (string) Str::uuid();
        PolicyRecord::create(['id' => $id, 'aggregate_id' => $id, 'chapter_id' => $this->chapterId, 'policy_code' => $code, 'policy_version' => 1, 'rules_json' => $rules, 'effective_from' => now('UTC')->subDay(), 'effective_until' => null]);
        $officer = $owner === 'FINANCE' ? $this->financeId : $this->headId;
        AuditLog::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $officer,
            'action' => 'controlled:recordPolicy', 'entity_type' => 'policy_record', 'entity_id' => $id,
            'details' => ['version' => 1, 'value_sha256' => CanonicalJson::sha256($rules), 'ownership' => $owner === 'FINANCE' ? 'financial' : 'operational', 'subject_id' => null, 'value_schema_reference' => "#/components/schemas/{$schema}", 'approvals' => [['authority' => $owner, 'user_id' => $officer]]],
        ]);
    }

    private function storeReadyPng(string $purpose, string $recordId): array
    {
        $img = imagecreatetruecolor(64, 32);
        imageline($img, 4, 18, 50, 8, 0xFFFFFF);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);
        $sha = hash('sha256', $bytes);
        $evId = (string) Str::uuid();
        $verId = (string) Str::uuid();
        $blobId = (string) Str::uuid();
        $path = "uploads/{$this->reviewerId}/{$blobId}.png";
        Storage::disk('evidence')->put($path, $bytes);
        EvidenceRecord::create(['id' => $evId, 'chapter_id' => $this->chapterId, 'evidence_type' => 'paper', 'purpose' => $purpose, 'record_id' => $recordId, 'technical_state' => 'ready', 'created_by' => $this->reviewerId]);
        EvidenceBlob::create(['id' => $blobId, 'evidence_id' => $evId, 'version_id' => $verId, 'version' => 1, 'position' => 1, 'sha256_hash' => $sha, 'mime_type' => 'image/png', 'file_size' => strlen($bytes), 'payload_path' => $path, 'created_by' => $this->reviewerId]);

        return ['evidence_id' => $evId, 'version_id' => $verId, 'attachments' => [['attachment_id' => $blobId, 'sha256' => $sha]]];
    }
}
