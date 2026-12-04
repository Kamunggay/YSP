<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3B;

use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\CustomerReleaseMovement;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\EvidenceBlob;
use App\Models\InventoryLot;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3BCustomerReleasePostingTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $headId;

    private string $dispatchId;

    private string $financeId;

    private string $buyerId;

    private string $itemId;

    private string $variantId;

    private string $unitId;

    private string $locationId;

    private string $lotId;

    private string $basisSegmentId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('evidence');

        $this->chapterId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3B-POST', 'name' => 'Cebu', 'status' => 'live', 'version' => 1]);
        $this->headId = $this->createOfficer('head.post@ysp.invalid', ['CHAPTER_HEAD']);
        $this->dispatchId = $this->createOfficer('dispatch.post@ysp.invalid', ['DISPATCH']);
        $this->financeId = $this->createOfficer('finance.post@ysp.invalid', ['FINANCE']);

        $this->buyerId = (string) Str::uuid();
        Buyer::create([
            'id' => $this->buyerId,
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'name' => 'Buyer Post',
            'display_name' => 'Buyer Post',
            'organization_name' => 'Buyer Post Coop',
            'contact_person' => 'Buyer Post',
            'phone' => '+63-917-555-0122',
            'email' => 'post@coop.invalid',
            'address' => 'Cebu',
            'status' => 'active',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->dispatchId,
        ]);

        $this->unitId = (string) Str::uuid();
        CatalogueUnit::create([
            'id' => $this->unitId,
            'chapter_id' => $this->chapterId,
            'code' => 'PCS',
            'name' => 'Pieces',
            'quantity_kind' => 'piece',
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);
        $this->itemId = (string) Str::uuid();
        CatalogueItem::create([
            'id' => $this->itemId,
            'chapter_id' => $this->chapterId,
            'code' => 'SHIRT',
            'name' => 'Shirt',
            'unit_id' => $this->unitId,
            'state' => 'active',
            'material_version' => 1,
        ]);
        $this->variantId = (string) Str::uuid();
        CatalogueVariant::create([
            'id' => $this->variantId,
            'chapter_id' => $this->chapterId,
            'item_id' => $this->itemId,
            'code' => 'SHIRT-L',
            'sku' => 'SHIRT-L',
            'name' => 'Large',
            'label' => 'Large',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
            'material_version' => 1,
        ]);
        $this->locationId = (string) Str::uuid();
        CatalogueLocation::create([
            'id' => $this->locationId,
            'chapter_id' => $this->chapterId,
            'code' => 'STK-A',
            'name' => 'Main Stockroom',
            'kind' => 'stockroom',
            'state' => 'active',
            'material_version' => 1,
        ]);

        app(PhysicalPostingService::class)->createPosting(
            $this->chapterId,
            'IPC',
            (string) Str::uuid(),
            $this->dispatchId,
            [[
                'variant_id' => $this->variantId,
                'unit_id' => $this->unitId,
                'location_id' => $this->locationId,
                'condition' => 'USABLE',
                'custody' => 'STOCKROOM',
                'lot_code' => 'LOT-POST-1',
                'quantity' => 5,
            ]]
        );
        $lot = InventoryLot::where('chapter_id', $this->chapterId)->where('lot_code', 'LOT-POST-1')->firstOrFail();
        $this->lotId = $lot->id;
        $this->basisSegmentId = (string) $lot->basis_segment_id;

        $this->seedDrSeriesPolicy();
    }

    public function test_dual_mode_acknowledgment_post_revision_mismatch_and_atomic_nine_step_post(): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $res] = $this->seedProtectedSo('CEBSO-2026-000201', '5', '100.00');
        $alloc = $this->seedVerifiedAllocation($so->id, $line->id, '500.00');
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";

        // Prepare Batch 1 (2 units = PHP 200.00)
        $prep1 = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $res->id, '0', '2'))
            ->assertCreated();
        $rel1Id = $prep1->json('data.id');
        $snap1 = $prep1->json('data.snapshot');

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
        $posted1 = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$rel1Id}/post", [
                'expected_version' => 3,
                'expected_material_version' => 1,
                'expected_so_version' => 1,
                'expected_so_material_version' => 1,
                'acknowledgment_id' => $ack1Id,
            ])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.handover_fence', 'committed')
            ->assertJsonPath('data.total_consumed_coverage_php', '200.00')
            ->assertJsonPath('data.posting.so_status_after', 'partially_fulfilled')
            ->assertJsonPath('data.posting.so_version_after', 2)
            ->assertJsonPath('data.posting.rop_visibility_refreshed', true);

        $this->assertSame('200.00', (string) $alloc->fresh()->consumed_release_coverage_php);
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
            ->assertJsonPath('data.posting.so_status_after', 'fulfilled');

        $this->assertSame('0.000000', (string) InventoryLot::findOrFail($this->lotId)->quantity_on_hand);
        $this->assertSame('500.00', (string) $alloc->fresh()->consumed_release_coverage_php);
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

    /** @return array<string, mixed> */
    private function uploadEvidence(string $releaseId, string $filename, string $mediaType, string $bytes): array
    {
        $res = $this->sendRawMultipartPaper(
            "/api/v1/chapters/{$this->chapterId}/evidence",
            $this->dispatchId,
            (string) Str::uuid(),
            ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $releaseId],
            [['filename' => $filename, 'media_type' => $mediaType, 'bytes' => $bytes]],
        )->assertCreated()->json('data');

        return [
            'evidence_id' => $res['evidence_id'],
            'version_id' => $res['version_id'],
            'attachments' => [[
                'attachment_id' => $res['attachments'][0]['attachment_id'],
                'sha256' => $res['attachments'][0]['sha256'],
            ]],
        ];
    }

    private function validPngBytes(bool $painted = true): string
    {
        $img = imagecreatetruecolor(64, 32);
        if ($painted) {
            imageline($img, 4, 18, 50, 8, 0xFFFFFF);
        }
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    private function validJpegBytes(): string
    {
        $img = imagecreatetruecolor(64, 32);
        ob_start();
        imagejpeg($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    /** @return array<string, mixed> */
    private function preparePayload(string $soLineId, string $resId, string $offset, string $qty, int $soVersion = 1): array
    {
        return [
            'expected_so_version' => $soVersion,
            'expected_so_material_version' => 1,
            'recipient_name' => 'Buyer Post',
            'recipient_relationship' => 'buyer_self',
            'recipient_id_presented' => null,
            'handed_over_at' => '2026-12-04T02:00:00.000000Z',
            'acknowledged_at' => null,
            'recipient_accepts_partial' => true,
            'lines' => [[
                'so_line_id' => $soLineId,
                'reservation_id' => $resId,
                'release_quantity' => $qty,
                'intervals' => [[
                    'lot_id' => $this->lotId,
                    'basis_segment_id' => $this->basisSegmentId,
                    'offset_quantity' => $offset,
                    'quantity' => $qty,
                ]],
            ]],
            'notes' => 'Posting batch',
        ];
    }

    private function seedDrSeriesPolicy(): void
    {
        $policyId = (string) Str::uuid();
        $rules = ['document_kind' => 'DR', 'prefix' => 'CEBDR', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6];
        PolicyRecord::create([
            'id' => $policyId,
            'aggregate_id' => $policyId,
            'chapter_id' => $this->chapterId,
            'policy_code' => 'reference_series',
            'policy_version' => 1,
            'effective_from' => now()->subMinute(),
            'effective_until' => null,
            'rules_json' => $rules,
        ]);
        AuditLog::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'user_id' => $this->headId,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy_record',
            'entity_id' => $policyId,
            'details' => [
                'version' => 1,
                'value_sha256' => CanonicalJson::sha256($rules),
                'ownership' => 'operational',
                'subject_id' => null,
                'value_schema_reference' => '#/components/schemas/DrReferenceSeriesPolicyValue',
                'approvals' => [['authority' => 'CHAPTER_HEAD', 'user_id' => $this->headId]],
            ],
        ]);
    }

    /** @return array{so: SalesOrder, line: SalesOrderLine, reservation: SoStockReservation} */
    private function seedProtectedSo(string $soRef, string $qty, string $unitPrice): array
    {
        $so = SalesOrder::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'buyer_id' => $this->buyerId,
            'so_number' => $soRef,
            'so_reference' => $soRef,
            'buyer_snapshot' => [
                'buyer_id' => $this->buyerId,
                'buyer_material_version' => 1,
                'buyer_type' => 'external',
                'display_name' => 'Buyer Post',
                'organization_name' => 'Buyer Post Coop',
                'contact_person' => 'Buyer Post',
                'phone' => '+63-917-555-0122',
                'email' => 'post@coop.invalid',
                'address' => 'Cebu',
                'member_reference' => null,
                'login_account_supported' => false,
            ],
            'status' => 'approved',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $this->dispatchId,
        ]);
        $line = SalesOrderLine::create([
            'id' => (string) Str::uuid(),
            'so_id' => $so->id,
            'line_number' => 1,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'ordered_quantity' => $qty,
            'canonical_ordered_quantity' => $qty,
            'reserved_quantity' => $qty,
            'canonical_reserved_quantity' => $qty,
            'demand_state' => 'reserved_paid_protected',
            'approved_unit_price_php' => $unitPrice,
            'effective_unit_price_php' => $unitPrice,
            'line_net_php' => '500.00',
        ]);
        $res = SoStockReservation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_line_id' => $line->id,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'status' => 'reserved_paid_protected',
            'quantity_reserved' => $qty,
            'quantity_consumed' => '0',
            'quantity_released' => '0',
            'quantity_active' => $qty,
            'version' => 1,
        ]);
        SoReservationLotInterval::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_reservation_id' => $res->id,
            'so_id' => $so->id,
            'so_line_id' => $line->id,
            'lot_id' => $this->lotId,
            'basis_segment_id' => $this->basisSegmentId,
            'offset_quantity' => '0',
            'quantity' => $qty,
            'consumed_quantity' => '0',
            'released_quantity' => '0',
            'status' => 'active',
        ]);

        return ['so' => $so, 'line' => $line, 'reservation' => $res];
    }

    private function seedVerifiedAllocation(string $soId, string $soLineId, string $amountPhp): PaymentCreditAllocation
    {
        $pay = Payment::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $soId,
            'so_reference' => 'SO-REF',
            'buyer_snapshot' => ['buyer_id' => $this->buyerId, 'display_name' => 'Buyer Post'],
            'payment_account_id' => (string) Str::uuid(),
            'payment_account_snapshot' => ['payment_account_id' => (string) Str::uuid(), 'channel' => 'cash', 'account_code' => 'CASH', 'label' => 'Cash'],
            'channel' => 'cash',
            'amount_php' => $amountPhp,
            'or_reference' => 'CEBOR-2026-'.random_int(100000, 999999),
            'allocated_total_php' => $amountPhp,
            'unallocated_credit_php' => '0.00',
            'status' => 'verified',
            'version' => 1,
            'material_version' => 1,
            'buyer_paid_at' => now('UTC'),
            'actual_received_at' => now('UTC'),
            'submitted_by' => $this->dispatchId,
            'submitted_by_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'],
            'submitted_at' => now('UTC'),
            'verified_by' => $this->financeId,
            'verified_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'verified_at' => now('UTC'),
        ]);

        return PaymentCreditAllocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'payment_id' => $pay->id,
            'or_reference' => $pay->or_reference,
            'so_id' => $soId,
            'so_line_id' => $soLineId,
            'purpose' => 'release_coverage',
            'amount_php' => $amountPhp,
            'consumed_release_coverage_php' => '0.00',
            'unconsumed_release_coverage_php' => $amountPhp,
            'allocated_by' => $this->financeId,
            'allocated_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'allocated_at' => now('UTC'),
        ]);
    }

    /** @param list<string> $duties */
    private function createOfficer(string $email, array $duties): string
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
                'valid_until' => null,
            ]);
        }

        return $id;
    }
}
