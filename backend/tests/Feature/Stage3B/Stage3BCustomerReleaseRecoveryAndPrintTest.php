<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3B;

use App\Models\ActionReceipt;
use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\CustomerRelease;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\EvidenceBinding;
use App\Models\InventoryLot;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PolicyRecord;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Shared\BcMath;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OTPHP\TOTP;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3BCustomerReleaseRecoveryAndPrintTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $otherChapterId;

    private string $headId;

    private string $dispatchId;

    private string $secondDispatchId;

    private string $financeId;

    private string $buyerId;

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
        $this->otherChapterId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3B-REC', 'name' => 'Cebu <script>alert(1)</script>', 'status' => 'live', 'version' => 1]);
        Chapter::create(['id' => $this->otherChapterId, 'code' => 'DVO-3B-REC', 'name' => 'Davao', 'status' => 'live', 'version' => 1]);

        $this->headId = $this->createOfficer($this->chapterId, 'head.rec@ysp.invalid', ['CHAPTER_HEAD']);
        $this->dispatchId = $this->createOfficer($this->chapterId, 'dispatch1.rec@ysp.invalid', ['DISPATCH']);
        $this->secondDispatchId = $this->createOfficer($this->chapterId, 'dispatch2.rec@ysp.invalid', ['DISPATCH']);
        $this->financeId = $this->createOfficer($this->chapterId, 'finance.rec@ysp.invalid', ['FINANCE']);

        $this->buyerId = (string) Str::uuid();
        Buyer::create([
            'id' => $this->buyerId,
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'name' => 'Buyer <img src=x>',
            'display_name' => 'Buyer <img src=x>',
            'organization_name' => 'Org <svg onload=alert(1)>',
            'contact_person' => 'Ana',
            'phone' => '+63-917-555-0133',
            'email' => 'rec@coop.invalid',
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
        $itemId = (string) Str::uuid();
        CatalogueItem::create([
            'id' => $itemId,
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
            'item_id' => $itemId,
            'code' => 'SHIRT-S',
            'sku' => 'SHIRT-S',
            'name' => 'Small',
            'label' => 'Small',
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
                'lot_code' => 'LOT-REC-1',
                'quantity' => 5,
            ]]
        );
        $lot = InventoryLot::where('chapter_id', $this->chapterId)->where('lot_code', 'LOT-REC-1')->firstOrFail();
        $this->lotId = $lot->id;
        $this->basisSegmentId = (string) $lot->basis_segment_id;

        $this->seedDrSeriesPolicy();
    }

    public function test_reconciliation_inspection_trails_escaped_print_and_actor_scoped_recovery(): void
    {
        ['so' => $so, 'line' => $line, 'reservation' => $res] = $this->seedProtectedSo('CEBSO-2026-000301', '5', '100.00');
        $firstPayment = $this->seedVerifiedAllocation($so->id, $line->id, '200.00', 'CEBOR-2026-000301');
        $secondPayment = $this->seedVerifiedAllocation($so->id, $line->id, '300.00', 'CEBOR-2026-000302');
        SalesInvoice::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $so->id,
            'so_reference' => $so->so_reference,
            'si_reference' => 'CEBSI-2026-000301',
            'status' => 'issued',
            'version' => 1,
            'material_version' => 1,
            'currency' => 'PHP',
            'buyer_snapshot' => $so->buyer_snapshot,
            'original_invoice_total_php' => '500.00',
            'adjustments_total_php' => '0.00',
            'net_invoice_due_php' => '500.00',
            'is_proof_of_payment' => false,
            'authorizes_release' => false,
            'issued_by' => $this->financeId,
            'issued_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'issued_at' => now('UTC'),
        ]);

        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";
        $prepKey = (string) Str::uuid();
        $prep = $this->asBrowserOfficer($this->dispatchId, $prepKey)
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $res->id, '0', '2'))
            ->assertCreated();
        $relId = $prep->json('data.id');

        $ack = $this->acknowledge($base, $relId, $prep->json('data.snapshot'));
        $postKey = (string) Str::uuid();
        $postPath = "{$base}/customer-releases/{$relId}/post";
        $postInput = [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'expected_so_version' => 1,
            'expected_so_material_version' => 1,
            'acknowledgment_id' => $ack->json('data.acknowledgment.acknowledgment_id'),
        ];
        $picker = "{$base}/sales-orders/{$so->id}/customer-releases?eligible_for=post";
        $observe = "{$base}/customer-releases/{$relId}/reconciliations";
        $this->asBrowserOfficer($this->dispatchId)->get($picker)->assertOk()->assertJsonPath('data.0.id', $relId);
        $this->asBrowserOfficer($this->financeId)->get($picker)->assertOk()->assertJsonCount(0, 'data');
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson($postPath, $postInput)->assertForbidden();
        $foreign = str_replace($this->chapterId, $this->otherChapterId, $picker);
        $this->asBrowserOfficer($this->dispatchId)->get($foreign)->assertNotFound();
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson(str_replace($this->chapterId, $this->otherChapterId, $postPath), $postInput)
            ->assertNotFound();

        $observation = [
            'expected_version' => 2,
            'finding' => 'committed',
            'reason' => 'Observed handover',
            'evidence' => null,
        ];
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($observe, $observation)
            ->assertConflict()->assertJsonPath('error.code', 'handover_unresolved');
        $observation['finding'] = 'handed_over_unposted';
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($observe, $observation)
            ->assertOk()->assertJsonPath('data.handover_fence', 'unresolved')
            ->assertJsonPath('data.reconciliation.retry_permitted', false);
        $this->asBrowserOfficer($this->dispatchId)->get($picker)->assertOk()->assertJsonCount(0, 'data');
        $postInput['expected_version'] = 3;
        $this->asBrowserOfficer($this->dispatchId, $postKey)->postJson($postPath, $postInput)
            ->assertConflict()->assertJsonPath('error.code', 'handover_unresolved');
        $observation['expected_version'] = 3;
        $observation['finding'] = 'no_handover';
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($observe, $observation)
            ->assertOk()->assertJsonPath('data.handover_fence', 'retry_authorized')
            ->assertJsonPath('data.reconciliation.retry_permitted', true);
        $this->asBrowserOfficer($this->dispatchId)->get($picker)->assertOk()->assertJsonPath('data.0.id', $relId);
        $this->assertSame('500.00', BcMath::format((string) PaymentCreditAllocation::where('so_id', $so->id)->sum('unconsumed_release_coverage_php'), 2));
        $this->asBrowserOfficer($this->dispatchId)->get("{$base}/customer-releases/{$relId}/movements")
            ->assertOk()->assertJsonCount(0, 'data');

        $postInput['expected_version'] = 4;
        $posted = $this->asBrowserOfficer($this->dispatchId, $postKey)->postJson($postPath, $postInput)->assertOk();
        $this->asBrowserOfficer($this->dispatchId)->get($picker)->assertOk()->assertJsonCount(0, 'data');

        // Uncertain-outcome recovery by key & operation_id
        $byKey = $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-release-operations/by-key?operation_name=postCustomerRelease&action_key={$postKey}")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('data.operation_name', 'postCustomerRelease')
            ->assertJsonPath('data.resource_id', $relId)
            ->assertJsonPath('data.result.status', 'posted');
        $opId = $byKey->json('data.operation_id');
        $this->assertSame(CanonicalJson::encode($posted->json('data')), CanonicalJson::encode($byKey->json('data.result')));
        $unknownKey = (string) Str::uuid();
        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-release-operations/by-key?operation_name=postCustomerRelease&action_key={$unknownKey}")
            ->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');

        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-release-operations/{$opId}")
            ->assertOk()
            ->assertExactJson($byKey->json());

        $inFlight = ActionReceipt::findOrFail($opId)->replicate();
        $inFlight->id = (string) Str::uuid();
        $inFlight->key = (string) Str::uuid();
        $inFlight->result = [];
        $inFlight->save();
        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-release-operations/{$inFlight->id}")
            ->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');

        $postingGrant = DutyGrant::where('chapter_id', $this->chapterId)
            ->where('user_id', $this->dispatchId)->where('duty_code', 'DISPATCH')->firstOrFail();
        $postingGrant->update(['duty_code' => 'INDEPENDENT_REVIEWER']);
        $this->asBrowserOfficer($this->dispatchId)->get("{$base}/customer-release-operations/{$opId}")
            ->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');
        $postingGrant->update(['duty_code' => 'SALES_OFFICER']);
        $this->asBrowserOfficer($this->dispatchId)->get("{$base}/customer-release-operations/{$opId}")
            ->assertForbidden();
        $postingGrant->update(['duty_code' => 'DISPATCH']);

        // Wrong actor & foreign chapter receive uniform 404 operation_not_found
        $this->asBrowserOfficer($this->secondDispatchId)
            ->get("{$base}/customer-release-operations/by-key?operation_name=postCustomerRelease&action_key={$postKey}")
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'operation_not_found');

        $foreignBase = "{$this->browserOrigin}/api/v1/chapters/{$this->otherChapterId}";
        $this->asBrowserOfficer($this->dispatchId)->get("{$foreignBase}/customer-release-operations/{$opId}")
            ->assertNotFound()->assertJsonPath('error.code', 'chapter_not_found');
        $foreignOfficer = $this->createOfficer($this->otherChapterId, 'foreign.rec@ysp.invalid', ['DISPATCH']);
        $this->asBrowserOfficer($foreignOfficer)->get("{$foreignBase}/customer-release-operations/{$opId}")
            ->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');

        $observation['expected_version'] = 5;
        $observation['finding'] = 'no_handover';
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($observe, $observation)
            ->assertOk()->assertJsonPath('data.status', 'posted')->assertJsonPath('data.handover_fence', 'committed')
            ->assertJsonPath('data.reconciliation.retry_permitted', false);

        // Record reconciliation (inventory_delta: none) and verify terminal fence blocks second reconciliation
        $recKey = (string) Str::uuid();
        $this->asBrowserOfficer($this->dispatchId, $recKey)
            ->postJson("{$base}/customer-releases/{$relId}/reconciliations", [
                'expected_version' => 6,
                'finding' => 'committed',
                'reason' => 'Confirmed original post committed cleanly',
                'evidence' => null,
            ])
            ->assertOk()
            ->assertJsonPath('data.version', 7)
            ->assertJsonPath('data.reconciliation.accepted_post_operation_id', $opId)
            ->assertJsonPath('data.handover_fence', 'committed')
            ->assertJsonPath('data.reconciliation.inventory_delta', 'none')
            ->assertJsonPath('data.reconciliation.retry_permitted', false);

        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-releases/{$relId}/reconciliation")
            ->assertOk()
            ->assertJsonPath('data.latest_reconciliation.finding', 'committed')
            ->assertJsonCount(4, 'data.entries');

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$relId}/reconciliations", [
                'expected_version' => 7,
                'finding' => 'disputed',
                'reason' => 'Retry after terminal committed fence must fail',
                'evidence' => null,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'handover_unresolved');

        // Inspection trails (history, movements, related) + snapshot_stale on mutated version
        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-releases/{$relId}/history")
            ->assertOk()
            ->assertJsonCount(7, 'data');

        $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-releases/{$relId}/movements")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kind', 'customer_release')
            ->assertJsonPath('data.0.direction', 'out');

        $related = $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-releases/{$relId}/related")
            ->assertOk();
        $kinds = collect($related->json('data'))->pluck('kind')->all();
        $this->assertContains('sales_order', $kinds);
        $this->assertContains('sales_invoice', $kinds);
        $this->assertContains('payment', $kinds);
        $this->assertContains('stock_lot', $kinds);
        $this->assertContains('evidence', $kinds);

        // Printable DR HTML escapes untrusted text, sends PrintCsp + nosniff + no-store, omits raw image/evidence URLs
        $print = $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-releases/{$relId}/print")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        $html = (string) $print->getContent();
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img src=x>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('/evidence/', $html);
        $this->assertStringNotContainsString('data:image', $html);

        // Verify post-exhausted third installment batch rejected cleanly
        $prep2 = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $res->id, '2', '3', 2))
            ->assertCreated();
        $rel2Id = $prep2->json('data.id');
        $ack2 = $this->acknowledge($base, $rel2Id, $prep2->json('data.snapshot'));
        $disputed = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $res->id, '2', '3', 2))
            ->assertCreated();
        $disputedId = $disputed->json('data.id');
        $disputedAck = $this->acknowledge($base, $disputedId, $disputed->json('data.snapshot'));
        $observation['expected_version'] = 2;
        $observation['finding'] = 'disputed';
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$disputedId}/reconciliations", $observation)
            ->assertOk()->assertJsonPath('data.status', 'acknowledged')->assertJsonPath('data.reconciliation.retry_permitted', false);
        $this->asBrowserOfficer($this->dispatchId)->get($picker)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $rel2Id);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$disputedId}/post", [
                'expected_version' => 3,
                'expected_material_version' => 1,
                'expected_so_version' => 2,
                'expected_so_material_version' => 1,
                'acknowledgment_id' => $disputedAck->json('data.acknowledgment.acknowledgment_id'),
            ])->assertConflict()->assertJsonPath('error.code', 'handover_unresolved');

        $prepToCancel = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/sales-orders/{$so->id}/customer-releases", $this->preparePayload($line->id, $res->id, '2', '3', 2))
            ->assertCreated();
        $cancelId = $prepToCancel->json('data.id');
        $ackToCancel = $this->acknowledge($base, $cancelId, $prepToCancel->json('data.snapshot'));
        $cancelKey = (string) Str::uuid();
        $cancelInput = ['expected_version' => 2, 'expected_material_version' => 1, 'reason' => 'Canceled before posting'];
        $cancelPath = "{$base}/customer-releases/{$cancelId}/cancel";
        $canceled = $this->asBrowserOfficer($this->dispatchId, $cancelKey)->postJson($cancelPath, $cancelInput)
            ->assertOk()->assertHeader('X-Action-Replayed', 'false')
            ->assertJsonPath('data.status', 'canceled')->assertJsonPath('data.acknowledgment', null)
            ->assertJsonPath('data.dr_reference', $prepToCancel->json('data.dr_reference'));
        $this->assertSame('invalidated', EvidenceBinding::findOrFail($ackToCancel->json('data.acknowledgment.acknowledgment_id'))->status);
        $cancelReceipt = $this->asBrowserOfficer($this->dispatchId)
            ->get("{$base}/customer-release-operations/by-key?operation_name=cancelCustomerRelease&action_key={$cancelKey}")
            ->assertOk()->assertJsonPath('data.status_code', 200);
        $this->assertSame(CanonicalJson::encode($canceled->json('data')), CanonicalJson::encode($cancelReceipt->json('data.result')));

        $reconcileKey = (string) Str::uuid();
        $reconcilePath = "{$base}/customer-releases/{$cancelId}/reconciliations";
        $observation['expected_version'] = 3;
        $observation['finding'] = 'disputed';
        $reconciled = $this->asBrowserOfficer($this->dispatchId, $reconcileKey)->postJson($reconcilePath, $observation)
            ->assertOk()->assertJsonPath('data.status', 'canceled')->assertJsonPath('data.handover_fence', 'unresolved')
            ->assertJsonPath('data.reconciliation.retry_permitted', false);
        $this->asBrowserOfficer($this->dispatchId, $reconcileKey)->postJson($reconcilePath, $observation)
            ->assertOk()->assertHeader('X-Action-Replayed', 'true')->assertExactJson($reconciled->json());
        $this->asBrowserOfficer($this->dispatchId, $cancelKey)->postJson($cancelPath, $cancelInput)
            ->assertOk()->assertHeader('X-Action-Replayed', 'true')->assertExactJson($canceled->json());
        $this->asBrowserOfficer($this->dispatchId)->get("{$base}/customer-releases/{$cancelId}/history")
            ->assertOk()->assertJsonCount(4, 'data');

        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$rel2Id}/post", [
                'expected_version' => 2,
                'expected_material_version' => 1,
                'expected_so_version' => 2,
                'expected_so_material_version' => 1,
                'acknowledgment_id' => $ack2->json('data.acknowledgment.acknowledgment_id'),
            ])
            ->assertOk();

        foreach ([[$firstPayment, $relId, $prep], [$secondPayment, $rel2Id, $prep2]] as [$payment, $releaseId, $prepared]) {
            $related = $this->asBrowserOfficer($this->financeId)
                ->get("{$base}/payments/{$payment->id}/related")
                ->assertOk()
                ->assertHeader('Cache-Control', 'no-store');
            $this->assertSame([[
                'kind' => 'customer_release',
                'id' => $releaseId,
                'reference' => $prepared->json('data.dr_reference'),
                'material_version' => 1,
                'state' => 'posted',
            ]], collect($related->json('data'))->where('kind', 'customer_release')->values()->all());
        }

        // Confirm zero coverage left for any further batch
        $this->assertSame('0.00', BcMath::format((string) PaymentCreditAllocation::where('so_id', $so->id)->sum('unconsumed_release_coverage_php'), 2));
        $this->assertSame(2, CustomerRelease::where('so_id', $so->id)->where('status', 'posted')->count());
        $this->assertGreaterThanOrEqual(7, DomainNotificationOutbox::where('event_name', 'stage3.customer-release.changed.v1')->count());
    }

    private function acknowledge(string $base, string $releaseId, array $snapshot): TestResponse
    {
        $evidence = $this->uploadEvidence($releaseId);

        return $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/customer-releases/{$releaseId}/acknowledgments", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'expected_snapshot' => $snapshot,
                'evidence' => $evidence,
                'capture_mode' => 'canvas_signature',
                'attachment_media_type' => 'image/png',
                'canvas_stroke_metadata' => null,
                'handed_over_at' => '2026-12-04T04:00:00.000000Z',
                'acknowledged_at' => '2026-12-04T04:01:00.000000Z',
                'matches_recipient_proof' => true,
            ])->assertOk();
    }

    /** @return array<string, mixed> */
    private function uploadEvidence(string $releaseId): array
    {
        $img = imagecreatetruecolor(64, 32);
        ob_start();
        imageline($img, 4, 18, 50, 8, 0xFFFFFF);
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        $res = $this->sendRawMultipartPaper(
            "/api/v1/chapters/{$this->chapterId}/evidence",
            $this->dispatchId,
            (string) Str::uuid(),
            ['purpose' => 'customer_dr_acknowledgment', 'record_id' => $releaseId],
            [['filename' => 'sig.png', 'media_type' => 'image/png', 'bytes' => $bytes]],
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

    /** @return array<string, mixed> */
    private function preparePayload(string $soLineId, string $resId, string $offset, string $qty, int $soVersion = 1): array
    {
        return [
            'expected_so_version' => $soVersion,
            'expected_so_material_version' => 1,
            'recipient_name' => 'Ana <script>',
            'recipient_relationship' => 'buyer_self',
            'recipient_id_presented' => null,
            'handed_over_at' => '2026-12-04T04:00:00.000000Z',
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
            'notes' => 'Batch',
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
                'display_name' => 'Buyer <img src=x>',
                'organization_name' => 'Org <svg onload=alert(1)>',
                'contact_person' => 'Ana',
                'phone' => '+63-917-555-0133',
                'email' => 'rec@coop.invalid',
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

    private function seedVerifiedAllocation(string $soId, string $soLineId, string $amountPhp, string $orReference): Payment
    {
        $pay = Payment::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'so_id' => $soId,
            'so_reference' => 'SO-REF',
            'buyer_snapshot' => ['buyer_id' => $this->buyerId, 'display_name' => 'Buyer'],
            'payment_account_id' => (string) Str::uuid(),
            'payment_account_snapshot' => ['payment_account_id' => (string) Str::uuid(), 'channel' => 'cash', 'account_code' => 'CASH', 'label' => 'Cash'],
            'channel' => 'cash',
            'amount_php' => $amountPhp,
            'or_reference' => $orReference,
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
        PaymentCreditAllocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'payment_id' => $pay->id,
            'or_reference' => $orReference,
            'so_id' => $soId,
            'so_line_id' => $soLineId,
            'purpose' => 'release_coverage',
            'amount_php' => $amountPhp,
            'consumed_release_coverage_php' => '0.00',
            'unconsumed_release_coverage_php' => $amountPhp,
            'allocated_by' => $this->financeId,
            'allocated_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'allocated_at' => $orReference === 'CEBOR-2026-000301' ? now('UTC')->subMinute() : now('UTC'),
        ]);

        return $pay;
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
