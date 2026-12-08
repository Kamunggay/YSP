<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3B;

use App\Http\Middleware\EnforceStageOneAction;
use App\Models\ActionReceipt;
use App\Models\ChapterMembership;
use App\Models\CustomerRelease;
use App\Models\CustomerReleaseHistory;
use App\Models\CustomerReleaseMovement;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\EvidenceBlob;
use App\Models\InventoryLot;
use App\Models\SoStockReservation;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Services\Inventory\Participants\CustomerReleaseInventoryParticipant;
use App\Services\Shared\CanonicalJson;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3BCustomerReleasePostingTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use CustomerReleaseFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedCustomerReleaseFixtures();
    }

    public function test_dual_mode_acknowledgment_post_revision_mismatch_and_atomic_nine_step_post(): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $res] = $this->seedProtectedSo('CEBSO-2026-000201', '5', '100.00');
        $line->update(['demand_state' => 'backorder_replenished_protected']);
        $res->update(['status' => 'backorder_replenished_protected']);
        $funding = $this->seedVerifiedAllocation($so->id, $line->id, '150.00');
        $funding->update(['purpose' => 'procurement_funding', 'allocated_at' => now()->subMinute()]);
        $alloc = $this->seedVerifiedAllocation($so->id, $line->id, '350.00');
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";

        // Prepare Batch 1 (2 units = PHP 200.00)
        $prep1 = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $res->id, '0', '2'))
            ->assertCreated();
        $rel1Id = $prep1->json('data.id');
        $snap1 = $prep1->json('data.snapshot');
        $claimUrl = "{$base}/candidates/evidence?purpose=adj_claim_evidence&record_id={$alloc->payment_id}";
        $this->asBrowserOfficer($this->dispatchId)->get($claimUrl)
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');

        $pngBytes = $this->validPngBytes();
        $pngUpload = $this->uploadEvidence($rel1Id, 'sig.png', 'image/png', $pngBytes);

        // Reject zero-stroke / invalid canvas_signature with 422 invalid_input
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$rel1Id}/acknowledgments", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'expected_snapshot' => $snap1,
                'evidence' => $pngUpload,
                'capture_mode' => 'canvas_signature',
                'attachment_media_type' => 'image/png',
                'canvas_stroke_metadata' => [
                    'stroke_count' => 0,
                    'point_count' => 1,
                    'canvas_width_px' => 300,
                    'canvas_height_px' => 120,
                    'captured_duration_ms' => 500,
                    'ink_coverage_ratio' => 0,
                ],
                'handed_over_at' => '2026-12-04T02:00:00.000000Z',
                'acknowledged_at' => '2026-12-04T02:01:00.000000Z',
                'matches_recipient_proof' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_input');

        $validStrokes = [
            'stroke_count' => 3,
            'point_count' => 42,
            'canvas_width_px' => 64,
            'canvas_height_px' => 32,
            'captured_duration_ms' => 1200,
            'ink_coverage_ratio' => 0.15,
        ];
        $canvas = [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'expected_snapshot' => $snap1,
            'evidence' => $pngUpload,
            'capture_mode' => 'canvas_signature',
            'attachment_media_type' => 'image/png',
            'canvas_stroke_metadata' => $validStrokes,
            'handed_over_at' => '2026-12-04T02:00:00.123456Z',
            'acknowledged_at' => '2026-12-04T02:01:00.654321Z',
            'matches_recipient_proof' => true,
        ];
        $this->sendRawMultipartPaper(
            "/api/v1/chapters/{$this->chapterId}/evidence/{$pngUpload['evidence_id']}/versions",
            $this->dispatchId,
            (string) Str::uuid(),
            ['expected_version' => '1', 'reason' => 'Capture a clearer signature'],
            [['filename' => 'replacement.png', 'media_type' => 'image/png', 'bytes' => $pngBytes]],
        )->assertCreated();

        $blank = $this->uploadEvidence($rel1Id, 'blank.png', 'image/png', $this->validPngBytes(false));
        $differentParent = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $res->id, '2', '1'))
            ->assertCreated();
        $wrong = $this->uploadEvidence($differentParent->json('data.id'), 'wrong.png', 'image/png', $pngBytes);
        $ink = $this->uploadEvidence($rel1Id, 'ink.png', 'image/png', $pngBytes);
        $candidateUrl = "{$base}/candidates/evidence?purpose=customer_dr_acknowledgment&record_id={$rel1Id}";
        $missing = $this->uploadEvidence($rel1Id, 'missing.png', 'image/png', $pngBytes);
        Storage::disk('evidence')->delete(EvidenceBlob::findOrFail($missing['attachments'][0]['attachment_id'])->payload_path);
        $paper = ['filename' => 'paper.jpg', 'media_type' => 'image/jpeg', 'bytes' => $this->validJpegBytes()];
        foreach ([
            [$paper, ['filename' => 'signature.png', 'media_type' => 'image/png', 'bytes' => $pngBytes]],
            array_fill(0, 21, $paper),
        ] as $attachments) {
            $this->sendRawMultipartPaper(
                "/api/v1/chapters/{$this->chapterId}/evidence",
                $this->dispatchId,
                (string) Str::uuid(),
                ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $rel1Id],
                $attachments,
            )->assertCreated();
        }
        $candidates = $this->asBrowserOfficer($this->dispatchId)->get($candidateUrl)
            ->assertOk()->assertHeader('Cache-Control', 'no-store')->assertJsonCount(3, 'data')->json('data');
        $this->assertEqualsCanonicalizing(
            [$pngUpload['evidence_id'], $blank['evidence_id'], $ink['evidence_id']],
            array_column($candidates, 'evidence_id'),
        );
        $replaced = collect($candidates)->firstWhere('evidence_id', $pngUpload['evidence_id']);
        $this->assertSame(2, $replaced['version']);
        $this->assertNotSame($pngUpload['version_id'], $replaced['version_id']);

        $reader = $this->createOfficer('evidence-reader@ysp.invalid', ['INVENTORY', 'RECEIVING']);
        $firstPage = $this->asBrowserOfficer($reader)->get($candidateUrl.'&limit=1')
            ->assertOk()->assertJsonCount(1, 'data');
        $cursor = $firstPage->json('page.next_cursor');
        $this->assertIsString($cursor);
        $nextPage = $candidateUrl.'&limit=1&cursor='.urlencode($cursor);
        $this->asBrowserOfficer($reader)->get($nextPage)->assertOk()->assertJsonCount(1, 'data');
        DutyGrant::where('chapter_id', $this->chapterId)->where('user_id', $reader)
            ->where('duty_code', 'INVENTORY')->update(['status' => 'revoked']);
        $this->asBrowserOfficer($reader)->get($nextPage)
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');

        $selection = $this->asBrowserOfficer($this->dispatchId)
            ->get($candidateUrl.'&q='.$ink['evidence_id'])->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['purpose' => 'customer_dr_acknowledgment', 'record_id' => $rel1Id], $selection['target']);
        $ink = [
            'evidence_id' => $selection['evidence_id'],
            'version_id' => $selection['version_id'],
            'attachments' => array_map(fn (array $attachment) => array_intersect_key(
                $attachment,
                ['attachment_id' => true, 'sha256' => true],
            ), $selection['attachments']),
        ];
        $changedBytes = $ink;
        $changedBytes['attachments'][0]['sha256'] = str_repeat('0', 64);
        foreach ([
            ['evidence' => $blank],
            ['evidence' => $wrong],
            ['evidence' => $pngUpload],
            ['evidence' => $changedBytes],
            ['evidence' => $ink, 'capture_mode' => 'signed_paper_scan', 'attachment_media_type' => 'image/jpeg', 'canvas_stroke_metadata' => null],
        ] as $changes) {
            $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
                ->postJson("{$base}/customer-releases/{$rel1Id}/acknowledgments", $changes + $canvas)
                ->assertConflict()
                ->assertJsonPath('error.code', 'evidence_mismatch')
                ->assertJsonPath('current.version', 1)
                ->assertJsonPath('current.acknowledgment', null)
                ->assertJsonPath('failed_intent_committed', false);
        }

        // Method A (canvas_signature PNG) succeeds
        $ack1 = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$rel1Id}/acknowledgments", ['evidence' => $ink, 'canvas_stroke_metadata' => null] + $canvas)
            ->assertOk()
            ->assertJsonPath('data.status', 'acknowledged')
            ->assertHeader('X-Action-Replayed', 'false')
            ->assertJsonPath('data.acknowledgment.capture_mode', 'canvas_signature')
            ->assertJsonPath('data.acknowledgment.evidence_binding.bytes.version_id', $ink['version_id'])
            ->assertJsonPath('data.acknowledgment.evidence_binding.snapshot.sha256', $snap1['sha256'])
            ->assertJsonPath('data.acknowledgment.handed_over_at', $canvas['handed_over_at'])
            ->assertJsonPath('data.acknowledgment.acknowledged_at', $canvas['acknowledged_at']);

        $refreshed = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$rel1Id}/acknowledgments", [
                'expected_version' => 2,
                'evidence' => $ink,
            ] + $canvas)
            ->assertOk()
            ->assertJsonPath('data.acknowledgment.canvas_stroke_metadata.stroke_count', 3)
            ->assertJsonPath('data.version', 3);
        $ack1Id = $refreshed->json('data.acknowledgment.acknowledgment_id');

        $blob = EvidenceBlob::findOrFail($ink['attachments'][0]['attachment_id']);
        $post = [
            'expected_version' => 3,
            'expected_material_version' => 1,
            'expected_so_version' => 1,
            'expected_so_material_version' => 1,
            'acknowledgment_id' => $ack1Id,
        ];
        foreach ([false, true] as $missing) {
            if ($missing) {
                Storage::disk('evidence')->delete($blob->payload_path);
            } else {
                Storage::disk('evidence')->put($blob->payload_path, $this->validPngBytes(false));
            }
            $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
                ->postJson("{$base}/customer-releases/{$rel1Id}/post", $post)
                ->assertConflict()
                ->assertJsonPath('error.code', 'evidence_mismatch')
                ->assertJsonPath('current.version', 3);
        }
        Storage::disk('evidence')->put($blob->payload_path, $pngBytes);

        $so->update(['material_version' => 2]);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$rel1Id}/post", [
                'expected_version' => 3,
                'expected_material_version' => 1,
                'expected_so_version' => 1,
                'expected_so_material_version' => 2,
                'acknowledgment_id' => $ack1Id,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'so_version_conflict')
            ->assertJsonPath('current.status', 'acknowledged')
            ->assertJsonPath('failed_intent_committed', false);
        $so->update(['material_version' => 1]);

        // Post Batch 1 atomically (9-step sequence)
        $uri1 = "{$base}/customer-releases/{$rel1Id}/post";
        $key = (string) Str::uuid();
        $postPayload = [
            'expected_version' => 3,
            'expected_material_version' => 1,
            'expected_so_version' => 1,
            'expected_so_material_version' => 1,
            'acknowledgment_id' => $ack1Id,
        ];
        $posted1 = $this->asBrowserOfficer($this->dispatchId, $key)
            ->postJson($uri1, $postPayload)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.handover_fence', 'committed')
            ->assertJsonPath('data.total_consumed_coverage_php', '200.00')
            ->assertJsonPath('data.line_coverages.0.includes_procurement_funding_credit', true)
            ->assertJsonPath('data.line_coverages.0.source_allocation_ids', [$funding->id, $alloc->id])
            ->assertJsonPath('data.posting.so_status_after', 'partially_fulfilled')
            ->assertJsonPath('data.posting.so_version_after', 2)
            ->assertJsonPath('data.posting.rop_visibility_refreshed', true);

        $this->asBrowserOfficer($this->dispatchId)->get($candidateUrl)
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->asBrowserOfficer($this->dispatchId)->get($claimUrl)->assertOk()->assertJsonPath('data', []);

        $receipt = $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-release-operations/by-key?operation_name=postCustomerRelease&action_key={$key}")
            ->assertOk()->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('data.operation_name', 'postCustomerRelease');
        $this->assertSame(CanonicalJson::encode($posted1->json('data')), CanonicalJson::encode($receipt->json('data.result')));
        $this->assertSame(1, CustomerReleaseMovement::count());

        $replayed = $this->asBrowserOfficer($this->dispatchId, $key)->postJson($uri1, $postPayload)
            ->assertOk()->assertHeader('X-Action-Replayed', 'true');
        $this->assertSame(CanonicalJson::encode($posted1->json()), CanonicalJson::encode($replayed->json()));
        $this->asBrowserOfficer($this->dispatchId, $key)
            ->postJson($uri1, array_replace($postPayload, ['expected_version' => 4]))
            ->assertConflict()->assertJsonPath('error.code', 'action_key_conflict');
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($uri1, $postPayload)
            ->assertConflict()->assertJsonPath('error.code', 'already_posted');
        $this->assertSame('3.000000', $res->fresh()->quantity_active);
        $this->assertSame('backorder_replenished_protected', $res->fresh()->status);

        $this->assertSame('150.00', $funding->fresh()->consumed_release_coverage_php);
        $this->assertSame('0.00', $funding->fresh()->unconsumed_release_coverage_php);
        $this->assertSame('50.00', (string) $alloc->fresh()->consumed_release_coverage_php);
        $this->assertSame('300.00', (string) $alloc->fresh()->unconsumed_release_coverage_php);
        $this->assertSame('3.000000', (string) InventoryLot::findOrFail($this->lotId)->quantity_on_hand);
        $this->assertSame(1, CustomerReleaseMovement::count());
        $this->assertSame(1, DomainNotificationOutbox::where('event_name', 'stage1.stock-lot.changed.v1')->count());
        $this->assertSame(1, DomainNotificationOutbox::where('event_name', 'stage3.sales-order.changed.v1')->count());

        // Prepare Batch 2 (2 units -> Method B signed_paper_scan -> revise to 3 units -> stale snapshot 409 evidence_mismatch -> re-ack -> post)
        $prep2 = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $res->id, '2', '2', 2))
            ->assertCreated();
        $rel2Id = $prep2->json('data.id');
        $snap2v1 = $prep2->json('data.snapshot');

        $jpgUpload = $this->uploadEvidence($rel2Id, 'scan.jpg', 'image/jpeg', $this->validJpegBytes());
        $ack2v1 = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$rel2Id}/acknowledgments", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'expected_snapshot' => $snap2v1,
                'evidence' => $jpgUpload,
                'capture_mode' => 'signed_paper_scan',
                'attachment_media_type' => 'image/jpeg',
                'canvas_stroke_metadata' => null,
                'handed_over_at' => '2026-12-04T03:00:00.000000Z',
                'acknowledged_at' => '2026-12-04T03:01:00.000000Z',
                'matches_recipient_proof' => true,
            ])
            ->assertOk()
            ->assertHeader('X-Action-Replayed', 'false')
            ->assertJsonPath('data.acknowledgment.capture_mode', 'signed_paper_scan');

        // Revise Batch 2 from 2 to 3 units -> invalidates prior signed_paper_scan
        $rev2 = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->putJson("{$base}/customer-releases/{$rel2Id}", [
                'expected_version' => 2,
                'expected_material_version' => 1,
                'reason' => 'Deliver remaining 3 units together',
            ] + $this->preparePayload($line->id, $res->id, '2', '3', 2))
            ->assertOk()
            ->assertJsonPath('data.status', 'invalidated')
            ->assertJsonPath('data.acknowledgment', null);

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$rel2Id}/post", [
                'expected_version' => 3,
                'expected_material_version' => 2,
                'expected_so_version' => 2,
                'expected_so_material_version' => 1,
                'acknowledgment_id' => $ack2v1->json('data.acknowledgment.acknowledgment_id'),
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'acknowledgment_missing')
            ->assertJsonPath('current.status', 'invalidated');

        // Trying to match stale snapshot returns 409 evidence_mismatch
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$rel2Id}/acknowledgments", [
                'expected_version' => 3,
                'expected_material_version' => 2,
                'expected_snapshot' => $snap2v1,
                'evidence' => $jpgUpload,
                'capture_mode' => 'signed_paper_scan',
                'attachment_media_type' => 'image/jpeg',
                'canvas_stroke_metadata' => null,
                'handed_over_at' => '2026-12-04T03:00:00.000000Z',
                'acknowledged_at' => '2026-12-04T03:01:00.000000Z',
                'matches_recipient_proof' => true,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'evidence_mismatch');

        // Upload fresh scan against v2 snapshot -> match -> post completes SO to fulfilled
        $jpg2 = $this->uploadEvidence($rel2Id, 'scan-v2.jpg', 'image/jpeg', $this->validJpegBytes());
        $ack2v2 = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$rel2Id}/acknowledgments", [
                'expected_version' => 3,
                'expected_material_version' => 2,
                'expected_snapshot' => $rev2->json('data.snapshot'),
                'evidence' => $jpg2,
                'capture_mode' => 'signed_paper_scan',
                'attachment_media_type' => 'image/jpeg',
                'canvas_stroke_metadata' => null,
                'handed_over_at' => '2026-12-04T03:05:00.000000Z',
                'acknowledged_at' => '2026-12-04T03:06:00.000000Z',
                'matches_recipient_proof' => true,
            ])
            ->assertOk();

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$rel2Id}/post", [
                'expected_version' => 4,
                'expected_material_version' => 2,
                'expected_so_version' => 2,
                'expected_so_material_version' => 1,
                'acknowledgment_id' => $ack2v2->json('data.acknowledgment.acknowledgment_id'),
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.posting.so_status_after', 'fulfilled')
            ->assertJsonPath('data.line_coverages.0.includes_procurement_funding_credit', false)
            ->assertJsonPath('data.line_coverages.0.source_allocation_ids', [$alloc->id]);

        $this->assertSame('0.000000', (string) InventoryLot::findOrFail($this->lotId)->quantity_on_hand);
        $this->assertSame('150.00', $funding->fresh()->consumed_release_coverage_php);
        $this->assertSame('350.00', (string) $alloc->fresh()->consumed_release_coverage_php);
        $this->assertSame('0.00', (string) $alloc->fresh()->unconsumed_release_coverage_php);
    }

    public function test_post_rolls_back_atomically_when_hold_is_placed_leaving_coverage_and_lot_untouched(): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $res] = $this->seedProtectedSo('CEBSO-2026-000202', '2', '100.00');
        $alloc = $this->seedVerifiedAllocation($so->id, $line->id, '200.00');
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";

        $prep = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $res->id, '0', '2'))
            ->assertCreated();
        $relId = $prep->json('data.id');
        $upload = $this->uploadEvidence($relId, 'sig.png', 'image/png', $this->validPngBytes());
        $ack = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$relId}/acknowledgments", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'expected_snapshot' => $prep->json('data.snapshot'),
                'evidence' => $upload,
                'capture_mode' => 'canvas_signature',
                'attachment_media_type' => 'image/png',
                'canvas_stroke_metadata' => [
                    'stroke_count' => 2,
                    'point_count' => 20,
                    'canvas_width_px' => 200,
                    'canvas_height_px' => 100,
                    'captured_duration_ms' => 400,
                    'ink_coverage_ratio' => 0.1,
                ],
                'handed_over_at' => '2026-12-04T02:00:00.000000Z',
                'acknowledged_at' => '2026-12-04T02:01:00.000000Z',
                'matches_recipient_proof' => true,
            ])
            ->assertOk();

        // Place active StockHold on [0, 2) -> post must fail and roll back Steps 6 & 7 cleanly
        $hold = StockHold::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'reason_code' => 'damage_review',
            'reason' => 'Hold unit 0..2',
            'status' => 'active',
            'placed_by_user_id' => $this->dispatchId,
            'version' => 1,
        ]);
        StockHoldRange::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'hold_id' => $hold->id,
            'lot_id' => $this->lotId,
            'basis_segment_id' => $this->basisSegmentId,
            'offset_quantity' => '0',
            'quantity' => '2',
        ]);

        $outboxBefore = DomainNotificationOutbox::count();
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$relId}/post", [
                'expected_version' => 2,
                'expected_material_version' => 1,
                'expected_so_version' => 1,
                'expected_so_material_version' => 1,
                'acknowledgment_id' => $ack->json('data.acknowledgment.acknowledgment_id'),
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'reservation_conflict')
            ->assertJsonPath('failed_intent_committed', false);

        // Verify zero partial mutations committed
        $this->assertSame('0.00', (string) $alloc->fresh()->consumed_release_coverage_php);
        $this->assertSame('2.000000', (string) $res->fresh()->quantity_active);
        $this->assertSame('5.000000', (string) InventoryLot::findOrFail($this->lotId)->quantity_on_hand);
        $this->assertSame($outboxBefore, DomainNotificationOutbox::count());
    }

    #[DataProvider('orderOutcomes')]
    public function test_release_requires_current_approved_so(bool $cancel): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $reservation] = $this->seedProtectedSo('CEBSO-2026-000208', '2', '100.00');
        $credit = $this->seedVerifiedAllocation($so->id, $line->id, '200.00');
        [$release, $post] = $this->signedRelease($so->id, $line->id, $reservation->id);
        $sales = $this->createOfficer('sales.post@ysp.invalid', ['SALES_OFFICER']);
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";
        $order = "{$base}/sales-orders/{$so->id}";
        $so->update(['status' => 'pending_review']);
        $transition = function (string $action, string $actor, array $payload) use ($so, $order) {
            $so->refresh();

            return $this->asBrowserOfficer($actor, (string) Str::uuid())
                ->postJson("{$order}/{$action}", $payload + [
                    'expected_version' => $so->version, 'expected_material_version' => $so->material_version,
                ])->assertOk();
        };
        $transition('review', $this->financeId, ['decision' => 'return', 'reason' => 'Confirm the approved terms.'])
            ->assertJsonPath('data.status', 'returned_for_revision');
        if ($cancel) {
            $transition('cancel', $sales, ['reason' => 'Buyer withdrew after return.', 'cancel_line_ids' => null])
                ->assertJsonPath('data.status', 'canceled');
        }
        $so->refresh();
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$release}/post", array_replace($post, [
                'expected_so_version' => $so->version, 'expected_so_material_version' => $so->material_version,
            ]))->assertConflict()->assertJsonPath('error.code', 'so_version_conflict');

        $prepare = function () use ($so, $order, $line, $reservation) {
            $so->refresh();
            $input = $this->preparePayload($line->id, $reservation->id, '0', '2', $so->version);
            $input['expected_so_material_version'] = $so->material_version;

            return $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
                ->postJson("{$order}/customer-releases", $input);
        };
        $prepare()->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $this->assertSame('200.00', $credit->fresh()->unconsumed_release_coverage_php);
        $this->assertSame('2.000000', $reservation->fresh()->quantity_active);
        $this->assertDatabaseCount('customer_release_movements', 0);
        if ($cancel) {
            $this->assertDatabaseHas('financial_resolution_obligations', ['so_id' => $so->id, 'amount_php' => '200.00']);
            $this->assertDatabaseCount('customer_releases', 1);

            return;
        }

        $this->seedApprovedPolicy('reference_series', 'SoReferenceSeriesPolicyValue', [
            'document_kind' => 'SO', 'prefix' => 'CEBSO', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila',
        ]);
        $this->seedApprovedPolicy('so_sales_policy', 'SoSalesPolicyValue', [
            'max_preparer_discount_percent' => '10.00', 'max_reviewer_discount_percent' => '25.00',
            'require_reason_above_discount_percent' => '5.00', 'allow_unapproved_price_override' => false,
            'require_independent_so_review' => true, 'default_pickup_window_days' => 3, 'allow_custom_pickup_deadline' => false,
        ], finance: true);
        $this->seedApprovedPolicy('quantity_scale', 'CatalogueQuantityPolicyValue', [
            'unit_id' => $this->unitId, 'quantity_kind' => 'piece', 'quantity_scale' => 0,
        ], $this->variantId);
        $this->seedApprovedPolicy('price', 'CataloguePricePolicyValue', ['currency' => 'PHP', 'amount' => '100.00'], $this->variantId, finance: true);
        $transition('revise', $sales, ['reason' => 'Confirmed the approved terms.'])->assertJsonPath('data.status', 'draft');
        $transition('submit', $sales, ['notes' => 'Ready for independent review.'])->assertJsonPath('data.status', 'pending_review');
        $transition('review', $this->financeId, ['decision' => 'approve', 'reason' => null])->assertJsonPath('data.status', 'approved');
        $prepare()->assertCreated()->assertJsonPath('data.material.lines.0.reservation_id', $reservation->id);
    }

    public static function orderOutcomes(): array
    {
        return ['reapproved' => [false], 'canceled' => [true]];
    }

    public function test_coverage_must_be_current_and_allocated_to_the_signed_line(): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $reservation] = $this->seedProtectedSo('CEBSO-2026-000207', '2', '100.00');
        $otherLine = $line->replicate();
        $otherLine->fill(['line_number' => 2, 'demand_state' => 'reserved_unpaid'])->save();
        $otherCredit = $this->seedVerifiedAllocation($so->id, $otherLine->id, '200.00');
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";

        $sales = $this->createOfficer('screenshot-only@ysp.invalid', ['SALES_OFFICER']);
        $account = (string) Str::uuid();
        $this->seedApprovedPolicy('payment_accounts', 'PaymentAccountsPolicyValue', [
            'accounts' => [[
                'payment_account_id' => $account, 'channel' => 'gcash', 'account_code' => 'GCASH',
                'label' => 'GCash', 'treasury_or_account_holder' => 'Treasury',
                'masked_account_number' => '****-1234', 'active' => true,
            ]],
        ], finance: true);
        $screenshot = $this->validPngBytes();
        $proof = $this->sendRawMultipartPaper(
            "{$base}/evidence",
            $sales,
            (string) Str::uuid(),
            ['purpose' => 'payment_submission_proof', 'record_id' => $so->id],
            [['filename' => 'payment.png', 'media_type' => 'image/png', 'bytes' => $screenshot]],
        )->assertCreated()->json('data');
        $this->asBrowserOfficer($sales, (string) Str::uuid())->postJson("{$base}/payments", [
            'so_id' => $so->id, 'payment_account_id' => $account, 'channel' => 'gcash',
            'amount_php' => '200.00', 'channel_transaction_reference' => 'GCASH-PENDING',
            'buyer_paid_at' => now('UTC')->subMinute()->toISOString(),
            'direct_finance_cash_collection' => false,
            'evidence_id' => $proof['evidence_id'], 'evidence_version_id' => $proof['version_id'],
            'evidence_sha256' => hash('sha256', $screenshot), 'notes' => null,
        ])->assertCreated()->assertJsonPath('data.status', 'pending_verification');

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $reservation->id, '0', '2'))
            ->assertConflict()->assertJsonPath('error.code', 'insufficient_release_coverage');
        $this->assertDatabaseCount('customer_releases', 0);

        $credit = $this->seedVerifiedAllocation($so->id, $line->id, '200.00');
        [$release, $payload] = $this->signedRelease($so->id, $line->id, $reservation->id);
        $this->assertSame('0.00', $credit->fresh()->consumed_release_coverage_php);
        $payment = $credit->payment;
        $orReference = $payment->or_reference;
        $payment->update(['or_reference' => null]);
        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/candidates/evidence?purpose=customer_dr_acknowledgment&record_id={$release}")
            ->assertOk()->assertJsonCount(1, 'data');
        $receipts = ActionReceipt::count();
        $notices = DomainNotificationOutbox::count();
        $post = fn () => $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$release}/post", $payload);
        $post()->assertConflict()->assertJsonPath('error.code', 'insufficient_release_coverage');
        $payment->update(['or_reference' => $orReference]);
        $credit->update(['unconsumed_release_coverage_php' => '100.00']);

        $post()->assertConflict()->assertJsonPath('error.code', 'insufficient_release_coverage')
            ->assertJsonPath('failed_intent_committed', false);
        $this->assertSame('0.00', $credit->fresh()->consumed_release_coverage_php);
        $this->assertSame('100.00', $credit->fresh()->unconsumed_release_coverage_php);
        $this->assertSame('200.00', $otherCredit->fresh()->unconsumed_release_coverage_php);
        $this->assertSame('2.000000', $reservation->fresh()->quantity_active);
        $this->assertSame('0.000000', $line->fresh()->fulfilled_quantity);
        $this->assertSame('acknowledged', CustomerRelease::findOrFail($release)->status);
        $this->assertSame($receipts, ActionReceipt::count());
        $this->assertSame($notices, DomainNotificationOutbox::count());
        $this->assertDatabaseCount('customer_release_movements', 0);
    }

    public function test_late_credit_posts_only_from_the_replacement_protected_interval(): void
    {
        ['reservation' => $other] = $this->seedProtectedSo('CEBSO-2026-000209', '2', '100.00');
        ['so' => $so, 'line' => $line, 'reservation' => $expired] = $this->seedProtectedSo('CEBSO-2026-000210', '2', '100.00');
        ['reservation' => $unpaid] = $this->seedProtectedSo('CEBSO-2026-000211', '1', '100.00');
        $unpaid->update(['status' => 'reserved_unpaid']);
        $unpaid->intervals()->update(['offset_quantity' => '4']);
        $expired->update(['status' => 'payment_hold_reservation_expired', 'quantity_active' => '0', 'quantity_released' => '2']);
        $expired->intervals()->update(['status' => 'released', 'released_quantity' => '2']);
        $line->update(['reserved_quantity' => '0', 'canonical_reserved_quantity' => '0', 'demand_state' => 'payment_hold_reservation_expired']);

        $allocation = $this->seedVerifiedAllocation($so->id, $line->id, '200.00');
        $payment = $allocation->payment;
        $allocation->delete();
        $payment->update(['allocated_total_php' => '0.00', 'unallocated_credit_php' => '200.00']);
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/payments/{$payment->id}/allocations", [
                'expected_version' => 1, 'expected_material_version' => 1, 'so_id' => $so->id,
                'allocations' => [['so_line_id' => $line->id, 'purpose' => 'release_coverage', 'amount_php' => '200.00', 'notes' => null]],
            ])->assertOk();
        $replacement = SoStockReservation::where('so_line_id', $line->id)->where('status', 'reserved_paid_protected')->sole();
        $this->assertSame('2.000000', $replacement->intervals()->sole()->offset_quantity);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $expired->id, '0', '2'))
            ->assertConflict()->assertJsonPath('error.code', 'reservation_conflict');

        [$release, $payload] = $this->signedRelease($so->id, $line->id, $replacement->id, offset: '2');
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/customer-releases/{$release}/post", $payload)
            ->assertOk()->assertJsonPath('data.total_consumed_coverage_php', '200.00');
        $this->assertSame('2.000000', $other->fresh()->quantity_active);
        $this->assertSame('1.000000', $unpaid->fresh()->quantity_active);
        $this->assertSame('reserved_unpaid', $unpaid->fresh()->status);
        $this->assertSame('3.000000', InventoryLot::findOrFail($this->lotId)->quantity_on_hand);
    }

    public function test_late_inventory_failure_rolls_back_every_posting_effect(): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $reservation] = $this->seedProtectedSo('CEBSO-2026-000204', '2', '100.00');
        $allocation = $this->seedVerifiedAllocation($so->id, $line->id, '200.00');
        [$id, $payload] = $this->signedRelease($so->id, $line->id, $reservation->id);
        $inventory = app(CustomerReleaseInventoryParticipant::class);
        $outbox = DomainNotificationOutbox::count();
        $history = CustomerReleaseHistory::count();
        $receipts = ActionReceipt::count();
        $this->mock(CustomerReleaseInventoryParticipant::class)
            ->shouldReceive('prepareCustomerReleaseInventory')->once()
            ->andReturnUsing(function ($input, $at) use ($inventory): array {
                $this->assertSame('ready', $inventory->prepareCustomerReleaseInventory($input, $at)['outcome']);
                $this->assertDatabaseCount('customer_release_movements', 1);

                return ['outcome' => 'rejected', 'reason' => 'stock_ineligible'];
            });

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}/customer-releases/{$id}/post", $payload)
            ->assertConflict()->assertJsonPath('error.code', 'reservation_conflict')
            ->assertJsonPath('failed_intent_committed', false);

        $this->assertSame('0.00', $allocation->fresh()->consumed_release_coverage_php);
        $this->assertSame('2.000000', $reservation->fresh()->quantity_active);
        $this->assertSame('0.000000', $line->fresh()->fulfilled_quantity);
        $this->assertSame(1, $so->fresh()->version);
        $this->assertSame('5.000000', InventoryLot::findOrFail($this->lotId)->quantity_on_hand);
        $this->assertSame('acknowledged', CustomerRelease::findOrFail($id)->status);
        $this->assertSame($history, CustomerReleaseHistory::count());
        $this->assertSame($receipts, ActionReceipt::count());
        $this->assertSame($outbox, DomainNotificationOutbox::count());
        $this->assertDatabaseCount('customer_release_movements', 0);
    }

    #[DataProvider('revocations')]
    public function test_post_rechecks_authority_before_writes_or_replay(bool $membership, bool $replay): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $reservation] = $this->seedProtectedSo('CEBSO-2026-000205', '2', '100.00');
        $this->seedVerifiedAllocation($so->id, $line->id, '200.00');
        [$id, $payload] = $this->signedRelease($so->id, $line->id, $reservation->id);
        $uri = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}/customer-releases/{$id}/post";
        $key = (string) Str::uuid();
        if ($replay) {
            $this->asBrowserOfficer($this->dispatchId, $key)->postJson($uri, $payload)->assertOk();
        }

        $outbox = DomainNotificationOutbox::count();
        $receipts = ActionReceipt::count();
        $this->app->instance(EnforceStageOneAction::class, new class($membership, $this->dispatchId, $this->chapterId) extends EnforceStageOneAction
        {
            public function __construct(private bool $membership, private string $actor, private string $chapter) {}

            public function handle(Request $request, Closure $next, string ...$actions): Response
            {
                return parent::handle($request, function (Request $request) use ($next) {
                    $query = $this->membership ? ChapterMembership::query() : DutyGrant::query();
                    $query->where('chapter_id', $this->chapter)->where('user_id', $this->actor)->update([$this->membership ? 'membership_status' : 'status' => 'revoked']);

                    return $next($request);
                }, ...$actions);
            }
        });

        $this->asBrowserOfficer($this->dispatchId, $key)->postJson($uri, $payload)
            ->assertStatus($membership ? 404 : 403)->assertHeaderMissing('X-Action-Replayed');
        $this->assertSame($outbox, DomainNotificationOutbox::count());
        $this->assertSame($receipts, ActionReceipt::count());
        $this->assertDatabaseCount('customer_release_movements', $replay ? 1 : 0);
    }

    public static function revocations(): array
    {
        return [[true, false], [false, false], [true, true], [false, true]];
    }

    public function test_prepare_rejects_inexact_overlapping_and_ineligible_stock(): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $res] = $this->seedProtectedSo('CEBSO-2026-000203', '2', '100.00');
        $this->seedVerifiedAllocation($so->id, $line->id, '200.00');
        $uri = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/customer-releases";

        $overlapping = $this->preparePayload($line->id, $res->id, '0', '2');
        $overlapping['lines'][0]['intervals'][0]['quantity'] = '1';
        $overlapping['lines'][0]['intervals'][] = $overlapping['lines'][0]['intervals'][0];

        foreach ([$this->preparePayload($line->id, $res->id, '0.1', '1'), $overlapping] as $payload) {
            $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($uri, $payload)
                ->assertConflict()
                ->assertHeader('Cache-Control', 'no-store')
                ->assertJsonPath('error.code', 'reservation_conflict')
                ->assertJsonPath('failed_intent_committed', false)
                ->assertJsonPath('current', null)
                ->assertJsonPath('setup_blockers', []);
        }

        InventoryLot::findOrFail($this->lotId)->update(['immediately_allocatable' => false]);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson($uri, $this->preparePayload($line->id, $res->id, '0', '1'))
            ->assertConflict()->assertJsonPath('error.code', 'reservation_conflict');
        $this->assertDatabaseCount('customer_releases', 0);
    }

    public function test_single_dr_combines_multiple_verified_payment_reservations_on_same_so_line_and_blocks_uncovered_or_over_release(): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $res1] = $this->seedProtectedSo('CEBSO-2026-000299', '1', '25.00');
        $line->update([
            'ordered_quantity' => '4',
            'canonical_ordered_quantity' => '4',
            'reserved_quantity' => '2',
            'canonical_reserved_quantity' => '2',
            'line_net_php' => '100.00',
        ]);
        $res2 = SoStockReservation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_line_id' => $line->id,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'status' => 'reserved_paid_protected',
            'quantity_reserved' => '1',
            'quantity_consumed' => '0',
            'quantity_released' => '0',
            'quantity_active' => '1',
            'version' => 1,
        ]);
        \App\Models\SoReservationLotInterval::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_reservation_id' => $res2->id,
            'so_id' => $so->id,
            'so_line_id' => $line->id,
            'lot_id' => $this->lotId,
            'basis_segment_id' => $this->basisSegmentId,
            'offset_quantity' => '1',
            'quantity' => '1',
            'consumed_quantity' => '0',
            'released_quantity' => '0',
            'status' => 'active',
        ]);

        // Invoice alone gives zero release coverage; combined 2-kit DR is blocked.
        \App\Models\SalesInvoice::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_reference' => $so->so_reference,
            'si_reference' => 'CEBSI-2026-000299',
            'status' => 'issued',
            'version' => 1,
            'material_version' => 1,
            'currency' => 'PHP',
            'buyer_snapshot' => $so->buyer_snapshot,
            'original_invoice_total_php' => '100.00',
            'adjustments_total_php' => '0.00',
            'net_invoice_due_php' => '100.00',
            'is_proof_of_payment' => false,
            'authorizes_release' => false,
            'issued_by' => $this->dispatchId,
            'issued_by_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'],
            'issued_at' => now('UTC'),
        ]);

        $uri = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/customer-releases";
        $combinedPayload = [
            'expected_so_version' => 1,
            'expected_so_material_version' => 1,
            'recipient_name' => 'Buyer Post',
            'recipient_relationship' => 'buyer_self',
            'recipient_id_presented' => null,
            'handed_over_at' => '2026-12-04T02:00:00.000000Z',
            'acknowledged_at' => null,
            'recipient_accepts_partial' => true,
            'lines' => [
                [
                    'so_line_id' => $line->id,
                    'reservation_id' => $res1->id,
                    'release_quantity' => '1',
                    'intervals' => [['lot_id' => $this->lotId, 'basis_segment_id' => $this->basisSegmentId, 'offset_quantity' => '0', 'quantity' => '1']],
                ],
                [
                    'so_line_id' => $line->id,
                    'reservation_id' => $res2->id,
                    'release_quantity' => '1',
                    'intervals' => [['lot_id' => $this->lotId, 'basis_segment_id' => $this->basisSegmentId, 'offset_quantity' => '1', 'quantity' => '1']],
                ],
            ],
            'notes' => 'Combined two-OR release',
        ];

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson($uri, $combinedPayload)
            ->assertConflict()
            ->assertJsonPath('error.code', 'insufficient_release_coverage');

        // First PHP 25 OR covers only 1 kit; 2-kit combined DR still blocked until second PHP 25 OR allocates.
        $alloc1 = $this->seedVerifiedAllocation($so->id, $line->id, '25.00');
        $alloc1->update(['allocated_at' => now('UTC')->subMinutes(5)]);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson($uri, $combinedPayload)
            ->assertConflict()
            ->assertJsonPath('error.code', 'insufficient_release_coverage');

        $alloc2 = $this->seedVerifiedAllocation($so->id, $line->id, '25.00');
        $alloc2->update(['allocated_at' => now('UTC')->subMinute()]);

        // Duplicate reservation_id and over-releasing a single reservation remain rejected.
        $dupRes = $combinedPayload;
        $dupRes['lines'][1]['reservation_id'] = $res1->id;
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson($uri, $dupRes)
            ->assertConflict()
            ->assertJsonPath('error.code', 'reservation_conflict');

        $overRes = $this->preparePayload($line->id, $res1->id, '0', '2');
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson($uri, $overRes)
            ->assertConflict()
            ->assertJsonPath('error.code', 'reservation_conflict');

        // Prepare, acknowledge, and post the single combined 2-kit DR.
        $prepared = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson($uri, $combinedPayload)
            ->assertCreated();
        $releaseId = $prepared->json('data.id');
        $prepared->assertJsonPath('data.total_merchandise_value_php', '50.00')
            ->assertJsonCount(2, 'data.material.lines')
            ->assertJsonCount(1, 'data.line_coverages')
            ->assertJsonPath('data.line_coverages.0.batch_line_merchandise_value_php', '50.00')
            ->assertJsonPath('data.line_coverages.0.unconsumed_allocated_credit_php', '50.00');

        $evidence = $this->uploadEvidence($releaseId, 'sig.png', 'image/png', $this->validPngBytes());
        $ack = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}/customer-releases/{$releaseId}/acknowledgments", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'expected_snapshot' => $prepared->json('data.snapshot'),
                'evidence' => $evidence,
                'capture_mode' => 'canvas_signature',
                'attachment_media_type' => 'image/png',
                'canvas_stroke_metadata' => null,
                'handed_over_at' => '2026-12-04T02:00:00.000000Z',
                'acknowledged_at' => '2026-12-04T02:01:00.000000Z',
                'matches_recipient_proof' => true,
            ])->assertOk();

        $posted = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}/customer-releases/{$releaseId}/post", [
                'expected_version' => 2,
                'expected_material_version' => 1,
                'expected_so_version' => 1,
                'expected_so_material_version' => 1,
                'acknowledgment_id' => $ack->json('data.acknowledgment.acknowledgment_id'),
            ])->assertOk();

        $posted->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.total_consumed_coverage_php', '50.00')
            ->assertJsonPath('data.posting.so_status_after', 'partially_fulfilled')
            ->assertJsonCount(2, 'data.posting.movements')
            ->assertJsonCount(2, 'data.posting.line_outcomes')
            ->assertJsonPath('data.posting.line_outcomes.0.consumed_coverage_php', '25.00')
            ->assertJsonPath('data.posting.line_outcomes.1.consumed_coverage_php', '25.00')
            ->assertJsonPath('data.posting.line_outcomes.1.so_line_fulfilled_quantity_after', '2')
            ->assertJsonPath('data.posting.line_outcomes.1.so_line_remaining_quantity_after', '2');

        $this->assertSame('25.00', $alloc1->fresh()->consumed_release_coverage_php);
        $this->assertSame('0.00', $alloc1->fresh()->unconsumed_release_coverage_php);
        $this->assertSame('25.00', $alloc2->fresh()->consumed_release_coverage_php);
        $this->assertSame('0.00', $alloc2->fresh()->unconsumed_release_coverage_php);
        $this->assertSame('consumed', $res1->fresh()->status);
        $this->assertSame('consumed', $res2->fresh()->status);
        $this->assertSame('2.000000', $line->fresh()->fulfilled_quantity);
        $this->assertSame('0.000000', $line->fresh()->reserved_quantity);
        $this->assertSame('3.000000', InventoryLot::findOrFail($this->lotId)->quantity_on_hand);
        $this->assertDatabaseCount('customer_release_movements', 2);

        $related = $this->asBrowserOfficer($this->dispatchId)
            ->get("{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}/customer-releases/{$releaseId}/related")
            ->assertOk()->json('data');
        $paymentIds = array_values(array_map(
            static fn (array $r): string => $r['id'],
            array_filter($related, static fn (array $r): bool => $r['kind'] === 'payment'),
        ));
        $this->assertCount(2, $paymentIds);
    }
}
