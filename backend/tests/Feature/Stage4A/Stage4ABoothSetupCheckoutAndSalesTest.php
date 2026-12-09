<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4A;

use App\Models\ActionReceipt;
use App\Models\ActualIssue;
use App\Models\ActualIssueLine;
use App\Models\AuditLog;
use App\Models\Booth;
use App\Models\BoothCheckout;
use App\Models\BoothManualOrBook;
use App\Models\BoothSale;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\InternalRf;
use App\Models\InternalRfLine;
use App\Models\InventoryLot;
use App\Models\InventoryPosting;
use App\Models\LotRestrictionAssignment;
use App\Models\PolicyRecord;
use App\Models\RfReservationAllocation;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Notifications\NotificationSubjectRead;
use App\Services\Shared\CanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use RuntimeException;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\Feature\Concerns\UploadsStage4Evidence;
use Tests\TestCase;

final class Stage4ABoothSetupCheckoutAndSalesTest extends TestCase
{
    use AuthenticatesBrowserOfficer, RefreshDatabase, UploadsStage4Evidence;

    private string $chapterId;

    private string $otherChapterId;

    private string $eventId;

    private string $otherEventId;

    private string $stockroomLocationId;

    private string $boothLocationId;

    private string $otherBoothLocationId;

    private string $unitId;

    private string $variantId;

    private string $custodianId;

    private string $cashierId;

    private string $headId;

    private string $financeId;

    private string $inventoryId;

    private string $reviewerId;

    private string $requesterId;

    private string $gcashAccountId;

    private CarbonImmutable $boothOpen;

    private CarbonImmutable $boothClose;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('evidence');
        $this->boothOpen = CarbonImmutable::now('UTC')->subHours(8);
        $this->boothClose = CarbonImmutable::now('UTC')->subHour();

        $chapter = Chapter::create([
            'id' => (string) Str::uuid(),
            'code' => 'CEB',
            'name' => 'YSP Cebu',
            'status' => 'active',
        ]);
        $otherChapter = Chapter::create([
            'id' => (string) Str::uuid(),
            'code' => 'MNL',
            'name' => 'YSP Manila',
            'status' => 'active',
        ]);
        $this->chapterId = $chapter->id;
        $this->otherChapterId = $otherChapter->id;

        $this->eventId = (string) Str::uuid();
        $this->otherEventId = (string) Str::uuid();
        DB::table('chapter_events')->insert([
            [
                'id' => $this->eventId,
                'chapter_id' => $this->chapterId,
                'code' => 'EVT-FAIR',
                'name' => 'December service fair',
                'status' => 'active',
                'starts_at' => now('UTC')->subDay(),
                'ends_at' => now('UTC')->addDays(2),
            ],
            [
                'id' => $this->otherEventId,
                'chapter_id' => $this->chapterId,
                'code' => 'EVT-OTHER',
                'name' => 'Other chapter event',
                'status' => 'active',
                'starts_at' => now('UTC')->subDay(),
                'ends_at' => now('UTC')->addDays(5),
            ],
        ]);

        $this->unitId = CatalogueUnit::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'PCS',
            'name' => 'Pieces',
            'quantity_kind' => 'piece',
            'quantity_scale' => 0,
            'state' => 'active',
        ])->id;

        $item = CatalogueItem::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'SHIRT',
            'name' => 'YSP Shirt',
            'unit_id' => $this->unitId,
            'state' => 'active',
        ]);
        $this->variantId = CatalogueVariant::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'item_id' => $item->id,
            'sku' => 'SHIRT-M',
            'label' => 'Shirt Medium',
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'state' => 'active',
        ])->id;

        $this->stockroomLocationId = CatalogueLocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'STK-MAIN',
            'name' => 'Main Stockroom',
            'kind' => 'stockroom',
            'is_active' => true,
            'state' => 'active',
        ])->id;
        $this->boothLocationId = CatalogueLocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'BTH-LOC-1',
            'name' => 'Fair Booth 1',
            'kind' => 'booth',
            'is_active' => true,
            'state' => 'active',
        ])->id;
        $this->otherBoothLocationId = CatalogueLocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'code' => 'BTH-LOC-2',
            'name' => 'Other Event Booth',
            'kind' => 'booth',
            'is_active' => true,
            'state' => 'active',
        ])->id;

        $this->custodianId = $this->seedOfficer($this->chapterId, ['BOOTH_CUSTODIAN'], 'Custodian');
        $this->cashierId = $this->seedOfficer($this->chapterId, ['BOOTH_CASHIER'], 'Cashier');
        $this->headId = $this->seedOfficer($this->chapterId, ['CHAPTER_HEAD', 'BOOTH_CUSTODIAN', 'FINANCE'], 'Chapter Head');
        $this->financeId = $this->seedOfficer($this->chapterId, ['FINANCE'], 'Finance Officer');
        $this->inventoryId = $this->seedOfficer($this->chapterId, ['INVENTORY', 'DISPATCH'], 'Inventory Officer');
        $this->reviewerId = $this->seedOfficer($this->chapterId, ['INDEPENDENT_REVIEWER'], 'Independent Reviewer');
        $this->requesterId = $this->seedOfficer($this->chapterId, ['COMMITTEE_REQUESTER'], 'Requester');

        $this->gcashAccountId = (string) Str::uuid();
        $this->seedEffectivePolicies();
    }

    public function test_booth_setup_dual_independence_policy_gates_and_connector_e(): void
    {
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";

        // Missing booth_policy -> 409 setup_blocked
        PolicyRecord::where('chapter_id', $this->chapterId)->where('policy_code', 'booth_policy')->delete();
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths", $this->boothSetupPayload())
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'setup_blocked');

        $this->seedPolicy('booth_policy', 'FINANCE', 'BoothPolicyValue', [
            'max_float_php' => '5000.00',
            'default_remittance_window_hours' => 24,
            'allow_event_price_override' => true,
            'require_finance_approval_for_price_override' => true,
            'allow_manual_or_booklets' => true,
            'max_manual_or_booklet_size' => 100,
            'require_independent_closeout_review' => true,
        ]);

        // Create booth (draft, reference: null)
        $created = $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths", $this->boothSetupPayload())
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'false')
            ->assertHeader('Cache-Control', 'no-store');
        $boothId = $created->json('data.id');
        $this->assertNull($created->json('data.reference'));
        $this->assertSame('draft', $created->json('data.status'));

        // Submit booth -> allocates BOOTH reference once
        $submitted = $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/submit", ['expected_version' => 1])
            ->assertOk();
        $boothRef = $submitted->json('data.reference');
        $this->assertStringStartsWith('CEBBOOTH-', (string) $boothRef);
        $this->assertSame('pending_approval', $submitted->json('data.status'));

        $approvalAlert = "{$base}/alerts?alert_type=booth_pending_approval";
        $this->asBrowserOfficer($this->headId)->get($approvalAlert)
            ->assertOk()->assertJsonPath('data.0.record_id', $boothId)->assertJsonPath('data.0.responsible_duty', 'CHAPTER_HEAD');

        // Preparer self-approval -> 403 independence_required
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/approve-operational", ['expected_version' => 2])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'duty_denied');

        $selfApprover = $this->seedOfficer($this->chapterId, ['BOOTH_CUSTODIAN', 'CHAPTER_HEAD'], 'Self Approver');
        $selfBooth = $this->asBrowserOfficer($selfApprover, (string) Str::uuid())
            ->postJson("{$base}/booths", $this->boothSetupPayload(['location_id' => $this->otherBoothLocationId]))
            ->assertCreated()
            ->json('data.id');
        $this->asBrowserOfficer($selfApprover, (string) Str::uuid())
            ->postJson("{$base}/booths/{$selfBooth}/submit", ['expected_version' => 1])
            ->assertOk();
        $this->asBrowserOfficer($selfApprover, (string) Str::uuid())
            ->postJson("{$base}/booths/{$selfBooth}/approve-operational", ['expected_version' => 2])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'independence_required');
        $this->asBrowserOfficer($selfApprover, (string) Str::uuid())
            ->postJson("{$base}/booths/{$selfBooth}/cancel", ['expected_version' => 2, 'reason' => 'Cancel clean booth'])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled');

        // Operational approval by head
        $opApproved = $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/approve-operational", ['expected_version' => 2])
            ->assertOk();
        $this->assertSame('operational_approved', $opApproved->json('data.status'));

        $this->asBrowserOfficer($this->headId)->get($approvalAlert)->assertOk()->assertJsonCount(0, 'data');
        $this->asBrowserOfficer($this->financeId)->get($approvalAlert)
            ->assertOk()->assertJsonPath('data.0.record_id', $boothId)->assertJsonPath('data.0.responsible_duty', 'FINANCE');

        // Same actor cannot fill both operational and financial slots -> 403 independence_required
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/approve-financial", ['expected_version' => 3])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'independence_required');

        // Return for revision clears both approval slots, keeps BOOTH reference
        $returned = $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/return", ['expected_version' => 3, 'reason' => 'Adjust float'])
            ->assertOk();
        $this->assertSame('returned_for_revision', $returned->json('data.status'));
        $this->assertNull($returned->json('data.operational_approval'));
        $this->assertSame($boothRef, $returned->json('data.reference'));

        // Revise -> replace -> resubmit -> independent dual approval
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/revise", ['expected_version' => 4])
            ->assertOk();
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->putJson("{$base}/booths/{$boothId}", [
                'expected_version' => 5,
                'setup' => $this->boothSetupPayload(['authorized_float_php' => '2500.00']),
            ])
            ->assertOk()
            ->assertJsonPath('data.material_version', 2);
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/submit", ['expected_version' => 6])
            ->assertOk()
            ->assertJsonPath('data.reference', $boothRef);
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/approve-financial", ['expected_version' => 7])
            ->assertOk()
            ->assertJsonPath('data.status', 'financial_approved');
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$boothId}/approve-operational", ['expected_version' => 8])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        // Candidates, read, history, related, print
        $cand = $this->asBrowserOfficer($this->custodianId)
            ->get("{$base}/candidates/booths?eligible_for=checkout");
        $this->assertSame(200, $cand->status(), $cand->getContent());
        $cand->assertJsonPath('data.0.id', $boothId);
        $this->asBrowserOfficer($this->custodianId)
            ->get("{$base}/booths/{$boothId}/print")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Connector E: Stage 1 Actual Issue rejects booth_checkout RF
        ['rf' => $rf, 'line' => $rfLine, 'reservation' => $res, 'lot' => $lot] = $this->seedBoothRfAndStock($boothId, '100');
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/internal-rfs/{$rf->id}/actual-issues", [
                'recipient_id' => $this->custodianId,
                'lines' => [[
                    'rf_line_id' => $rfLine->id,
                    'reservation_id' => $res->id,
                    'expected_reservation_version' => 1,
                    'expected_reservation_material_version' => 1,
                    'targets' => [[
                        'stock_lot_id' => $lot->id,
                        'basis_segment_id' => $lot->basis_segment_id,
                        'offset_quantity' => '0',
                        'quantity' => '10',
                        'expected_lot_material_version' => 1,
                        'expected_stock_version' => 1,
                    ]],
                ]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'state_conflict');
    }

    public function test_signed_checkout_float_live_sale_manual_or_recovery_and_outbox(): void
    {
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";
        $booth = $this->createApprovedBooth($base);

        // Seed 100 units for target booth RF + 20 units already in another booth location
        ['rf' => $rf, 'line' => $rfLine, 'reservation' => $res, 'lot' => $stockLot] = $this->seedBoothRfAndStock($booth['id'], '100');
        InventoryLot::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'location_id' => $this->otherBoothLocationId,
            'lot_code' => 'OTHER-EVT-LOT',
            'condition' => 'USABLE',
            'custody' => 'BOOTH',
            'quantity_on_hand' => '20',
            'original_quantity' => '20',
            'quantity_scale' => 0,
            'stock_version' => 1,
            'material_version' => 1,
        ]);

        // Prepare checkout (IS_AR allocated once)
        $prep = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts", [
                'rf_id' => $rf->id,
                'expected_rf_version' => (int) $rf->version,
                'expected_booth_version' => (int) $booth['version'],
                'lines' => [[
                    'rf_line_id' => $rfLine->id,
                    'reservation_id' => $res->id,
                    'expected_reservation_version' => 1,
                    'expected_reservation_material_version' => 1,
                    'targets' => [[
                        'stock_lot_id' => $stockLot->id,
                        'basis_segment_id' => $stockLot->basis_segment_id,
                        'offset_quantity' => '0',
                        'quantity' => '100',
                        'expected_lot_material_version' => 1,
                        'expected_stock_version' => 1,
                    ]],
                ]],
            ])
            ->assertCreated();
        $checkoutId = $prep->json('data.id');
        $snapshot = $prep->json('data.snapshot');

        $blankBinding = $this->uploadAndPickPngEvidence($this->chapterId, $this->custodianId, 'booth_checkout_acknowledgment', $checkoutId, withInk: false);

        // Reject wrong recipient or mismatched snapshot on checkout acknowledgment
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'signed_paper_scan',
                'recipient_id' => $this->cashierId,
                'acknowledged_at' => $this->utc($this->boothOpen),
                'snapshot' => $snapshot,
                'bytes' => $blankBinding,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'evidence_mismatch');

        // Reject blank canvas_signature PNG
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'canvas_signature',
                'recipient_id' => $this->custodianId,
                'acknowledged_at' => $this->utc($this->boothOpen),
                'snapshot' => $snapshot,
                'bytes' => $blankBinding,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'evidence_invalid');

        $inkBinding = $this->uploadAndPickPngEvidence($this->chapterId, $this->custodianId, 'booth_checkout_acknowledgment', $checkoutId, withInk: true);
        $pageUrl = "{$base}/candidates/evidence?purpose=booth_checkout_acknowledgment&record_id={$checkoutId}&limit=1";
        $page = $this->asBrowserOfficer($this->custodianId)->get($pageUrl)->assertOk()->assertJsonCount(1, 'data');
        $cursor = $page->json('page.next_cursor');
        $this->assertNotNull($cursor);
        $this->asBrowserOfficer($this->custodianId)->get($pageUrl.'&cursor='.urlencode($cursor))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('page.next_cursor', null);

        $matchUrl = "{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/acknowledgments";
        $match = [
            'expected_version' => 1,
            'mode' => 'canvas_signature',
            'recipient_id' => $this->custodianId,
            'acknowledged_at' => $this->utc($this->boothOpen),
            'snapshot' => $snapshot,
            'bytes' => $inkBinding,
        ];
        $grant = DutyGrant::where('user_id', $this->custodianId)->where('chapter_id', $this->chapterId)
            ->where('duty_code', 'BOOTH_CUSTODIAN')->sole();
        $grant->update(['status' => 'revoked']);
        $this->asBrowserOfficer($this->custodianId)->get($pageUrl.'&cursor='.urlencode($cursor))
            ->assertForbidden()->assertJsonPath('error.code', 'duty_denied');
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())->postJson($matchUrl, $match)
            ->assertForbidden()->assertJsonPath('error.code', 'duty_denied');
        $grant->update(['status' => 'active']);

        $replacementCustodian = $this->seedOfficer($this->chapterId, ['BOOTH_CUSTODIAN'], 'Replacement Custodian');
        Booth::whereKey($booth['id'])->update(['custodian_id' => $replacementCustodian]);
        $this->asBrowserOfficer($this->custodianId)->get($pageUrl.'&cursor='.urlencode($cursor))
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())->postJson($matchUrl, $match)
            ->assertForbidden()->assertJsonPath('error.code', 'duty_denied');
        Booth::whereKey($booth['id'])->update(['custodian_id' => $this->custodianId]);

        $this->sendRawMultipartPaper(
            "{$base}/evidence/{$blankBinding['evidence_id']}/versions",
            $this->custodianId,
            (string) Str::uuid(),
            ['expected_version' => '1', 'reason' => 'Clearer signature'],
            [['filename' => 'signature.pdf', 'media_type' => 'application/pdf', 'bytes' => $this->validPaperPdf()]],
        )->assertCreated();
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson($matchUrl, ['bytes' => $blankBinding] + $match)
            ->assertConflict()->assertJsonPath('error.code', 'evidence_mismatch');

        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())->postJson($matchUrl, $match)
            ->assertOk()->assertJsonPath('data.status', 'acknowledgment_matched');

        // Post checkout -> stockroom drops by 100 (to 0), booth custody becomes 100, other booth stays 20
        $postKey = (string) Str::uuid();
        $posted = $this->asBrowserOfficer($this->inventoryId, $postKey)
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/post", ['expected_version' => 2]);
        $this->assertSame(200, $posted->status(), $posted->getContent());
        $this->assertSame('posted', $posted->json('data.status'));
        $this->assertEquals(0, (float) InventoryLot::whereKey($stockLot->id)->value('quantity_on_hand'));
        $boothOnHand = InventoryLot::where('chapter_id', $this->chapterId)
            ->where('location_id', $this->boothLocationId)
            ->where('custody', 'BOOTH')
            ->sum('quantity_on_hand');
        $this->assertEquals(100, (int) $boothOnHand);
        $this->assertEquals(20, (int) InventoryLot::where('location_id', $this->otherBoothLocationId)->value('quantity_on_hand'));

        // Float issue PHP 2,000.00 and return PHP 2,000.00, rejecting excess
        $boothVersion = (int) Booth::whereKey($booth['id'])->value('version');
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/float-movements", [
                'expected_booth_version' => $boothVersion,
                'direction' => 'issue',
                'amount_php' => '2000.00',
                'transferred_at' => $this->utc($this->boothOpen),
            ])
            ->assertCreated()
            ->assertJsonPath('data.float_outstanding_php', '2000.00')
            ->assertJsonPath('data.revenue_recognized_php', '0.00')
            ->assertJsonPath('data.material_version', null);

        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/float-movements", [
                'expected_booth_version' => $boothVersion + 1,
                'direction' => 'issue',
                'amount_php' => '500.00',
                'transferred_at' => $this->utc($this->boothOpen->addMinutes(5)),
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'invalid_transition');

        // Return full float PHP 2,000.00 and reject excess float return
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/float-movements", [
                'expected_booth_version' => $boothVersion + 1,
                'direction' => 'return',
                'amount_php' => '2000.00',
                'transferred_at' => $this->utc($this->boothOpen->addHours(6)),
            ])
            ->assertCreated()
            ->assertJsonPath('data.float_outstanding_php', '0.00');
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/float-movements", [
                'expected_booth_version' => $boothVersion + 2,
                'direction' => 'return',
                'amount_php' => '1.00',
                'transferred_at' => $this->utc($this->boothOpen->addHours(6)->addMinute()),
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'invalid_transition');

        // Live sale: 30 units @ 50.00 = 1500.00 cash -> booth custody 100 -> 70
        $liveKey = (string) Str::uuid();
        $liveSale = $this->asBrowserOfficer($this->cashierId, $liveKey)
            ->postJson("{$base}/booths/{$booth['id']}/sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '30']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '1500.00',
                    'payer_name' => 'Cash buyer',
                    'received_at' => $this->utc($this->boothOpen->addHours(5)),
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.entry_mode', 'live')
            ->assertJsonPath('data.electronic_or_issued', true)
            ->assertJsonPath('data.independent_reconciliation_required', true)
            ->assertJsonPath('data.total_php', '1500.00');
        $this->assertStringStartsWith('CEBOR-', (string) $liveSale->json('data.receipt_reference'));
        $this->assertEquals(70, (int) InventoryLot::where('location_id', $this->boothLocationId)->where('custody', 'BOOTH')->sum('quantity_on_hand'));

        // Action-key replay returns same OR without second debit
        $this->asBrowserOfficer($this->cashierId, $liveKey)
            ->postJson("{$base}/booths/{$booth['id']}/sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '30']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '1500.00',
                    'payer_name' => 'Cash buyer',
                    'received_at' => $this->utc($this->boothOpen->addHours(5)),
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                ],
            ])
            ->assertCreated()
            ->assertHeader('X-Action-Replayed', 'true')
            ->assertJsonPath('data.receipt_reference', $liveSale->json('data.receipt_reference'));

        // Changed payload on same action key -> 409 action_key_conflict
        $this->asBrowserOfficer($this->cashierId, $liveKey)
            ->postJson("{$base}/booths/{$booth['id']}/sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '31']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '1550.00',
                    'payer_name' => 'Cash buyer',
                    'received_at' => $this->utc($this->boothOpen->addHours(5)),
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'action_key_conflict');

        // Unverified / non-official GCash account -> 409 booth_payment_unverified
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'gcash',
                    'amount_php' => '50.00',
                    'payer_name' => 'Bad account buyer',
                    'received_at' => $this->utc($this->boothOpen->addHours(5)->addMinutes(6)),
                    'payment_account_id' => (string) Str::uuid(),
                    'channel_transaction_reference' => 'GCASH-BAD-ACC',
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'booth_payment_unverified');

        // Oversale 71 units -> 409 insufficient_booth_stock
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '71']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '3550.00',
                    'payer_name' => 'Oversale buyer',
                    'received_at' => $this->utc($this->boothOpen->addHours(5)->addMinutes(5)),
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'insufficient_booth_stock');

        // Recovery endpoints: original actor succeeds, other actor gets 404
        $opRec = $this->asBrowserOfficer($this->cashierId)
            ->get("{$base}/booth-operations/by-key?operation_name=recordBoothLiveSale&action_key={$liveKey}")
            ->assertOk()
            ->assertJsonPath('data.outcome', 'committed')
            ->assertJsonPath('data.result.id', $liveSale->json('data.id'));
        $opId = $opRec->json('data.operation_id');
        $this->asBrowserOfficer($this->cashierId)->get("{$base}/booth-operations/{$opId}")->assertOk();
        $this->asBrowserOfficer($this->custodianId)->get("{$base}/booth-operations/{$opId}")->assertStatus(404);

        // Manual OR booklet allocation + outage sale (101), void (102), verify_tail (104), resolve_missing (103)
        $book = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books", [
                'series_prefix' => 'PAPER',
                'start_number' => 101,
                'end_number' => 105,
                'issued_to_user_id' => $this->cashierId,
            ])
            ->assertCreated();
        $bookId = $book->json('data.id');
        $this->asBrowserOfficer($this->financeId)->get("{$base}/alerts?alert_type=booth_manual_or_reconciliation_pending")
            ->assertOk()->assertJsonPath('data.0.record_id', $booth['id']);

        // Overlapping booklet rejected
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books", [
                'series_prefix' => 'PAPER',
                'start_number' => 105,
                'end_number' => 110,
                'issued_to_user_id' => $this->cashierId,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'manual_or_range_overlap');

        $slip101Ev = $this->uploadAndPickPngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);
        $saleUrl = "{$base}/booths/{$booth['id']}/manual-sales";
        $manualSale = [
            'lines' => [['variant_id' => $this->variantId, 'quantity' => '5']],
            'payment' => [
                'channel' => 'gcash',
                'amount_php' => '250.00',
                'payment_account_id' => $this->gcashAccountId,
                'channel_transaction_reference' => 'GCASH-130417',
                'payer_name' => 'Outage buyer',
                'received_at' => $this->utc($this->boothClose),
            ],
            'manual_or_book_id' => $bookId,
            'manual_or_number' => 101,
            'original_sold_at' => $this->utc($this->boothClose),
            'evidence' => $slip101Ev,
        ];
        $replacementCashier = $this->seedOfficer($this->chapterId, ['BOOTH_CASHIER'], 'Replacement Cashier');
        Booth::whereKey($booth['id'])->update(['cashier_id' => $replacementCashier]);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())->postJson($saleUrl, $manualSale)
            ->assertForbidden()->assertJsonPath('error.code', 'duty_denied');
        Booth::whereKey($booth['id'])->update(['cashier_id' => $this->cashierId]);

        $manSale = $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())->postJson($saleUrl, $manualSale)
            ->assertCreated()
            ->assertJsonPath('data.entry_mode', 'manual_outage')
            ->assertJsonPath('data.electronic_or_issued', false)
            ->assertJsonPath('data.receipt_reference', 'PAPER-101');
        $this->assertNotSame($manSale->json('data.original_sold_at'), $manSale->json('data.entered_at'));

        // Duplicate GCash reference across chapters/sales -> 409 duplicate_payment_reference
        $slip102Ev = $this->uploadAndPickPngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '5']],
                'payment' => [
                    'channel' => 'gcash',
                    'amount_php' => '250.00',
                    'payment_account_id' => $this->gcashAccountId,
                    'channel_transaction_reference' => 'gcash-130417',
                    'payer_name' => 'Dup buyer',
                    'received_at' => $this->utc($this->boothClose->subMinutes(10)),
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 102,
                'original_sold_at' => $this->utc($this->boothClose->subMinutes(10)),
                'evidence' => $slip102Ev,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'duplicate_payment_reference');

        $boothStock = InventoryLot::where('location_id', $this->boothLocationId)->where('custody', 'BOOTH');
        $boothSales = BoothSale::where('booth_id', $booth['id']);
        $stockBeforeDuplicate = $boothStock->sum('quantity_on_hand');
        $salesCountBeforeDuplicate = $boothSales->count();
        $salesTotalBeforeDuplicate = $boothSales->sum('total_php');

        // Reject duplicate slip 101 and out-of-range slip 106
        $extraEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '50.00',
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                    'payer_name' => 'Dup slip buyer',
                    'received_at' => $this->utc($this->boothClose->subMinutes(9)),
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 101,
                'original_sold_at' => $this->utc($this->boothClose->subMinutes(9)),
                'evidence' => $extraEv,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'duplicate_manual_or_reference');
        $this->assertEquals(65, $stockBeforeDuplicate);
        $this->assertSame($stockBeforeDuplicate, $boothStock->sum('quantity_on_hand'));
        $this->assertSame($salesCountBeforeDuplicate, $boothSales->count());
        $this->assertSame($salesTotalBeforeDuplicate, $boothSales->sum('total_php'));

        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '50.00',
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                    'payer_name' => 'OOR buyer',
                    'received_at' => $this->utc($this->boothClose->subMinutes(8)),
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 106,
                'original_sold_at' => $this->utc($this->boothClose->subMinutes(8)),
                'evidence' => $extraEv,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'manual_or_out_of_range');

        // Void 102 -> independent verify_tail (104..105) -> missing [103] -> Finance resolve_missing (103)
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books/{$bookId}/void-receipt", [
                'expected_version' => 2,
                'manual_or_number' => 102,
                'reason' => 'Spoiled carbon copy',
                'evidence' => $slip102Ev,
            ])
            ->assertOk();

        // Allocator/assignee/recorder cannot verify tail -> 403 independence_required
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books/{$bookId}/reconcile", [
                'expected_version' => 3,
                'action' => 'verify_tail',
                'tail' => ['first_unused_number' => 104, 'all_used' => false],
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'independence_required');

        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books/{$bookId}/reconcile", [
                'expected_version' => 3,
                'action' => 'verify_tail',
                'tail' => ['first_unused_number' => 104, 'all_used' => false],
            ])
            ->assertOk()
            ->assertJsonPath('data.missing_numbers', [103]);

        // Reject claims inside verified unused tail (104)
        $tailEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '50.00',
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                    'payer_name' => 'Tail buyer',
                    'received_at' => $this->utc($this->boothClose->subMinutes(5)),
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 104,
                'original_sold_at' => $this->utc($this->boothClose->subMinutes(5)),
                'evidence' => $tailEv,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'duplicate_manual_or_reference');

        $slip103Ev = $this->uploadAndPickPngEvidence($this->chapterId, $this->financeId, 'booth_manual_or', $bookId, withInk: true);
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books/{$bookId}/reconcile", [
                'expected_version' => 4,
                'action' => 'resolve_missing',
                'manual_or_number' => 103,
                'reason' => 'Documented missing slip',
                'evidence' => $slip103Ev,
            ])
            ->assertOk()
            ->assertJsonPath('data.missing_numbers', []);

        // Revoked duty denies subsequent mutation with zero writes
        $saleId = $liveSale->json('data.id');
        $this->asBrowserOfficer($this->custodianId)
            ->get("{$base}/candidates/evidence?purpose=adj_claim_evidence&record_id={$saleId}")
            ->assertOk()->assertJsonPath('data', []);

        $saleEvent = DomainNotificationOutbox::where('event_name', 'stage4.booth-sale.changed.v1')
            ->where('resource_id', $saleId)->sole();
        $subjectRead = app(NotificationSubjectRead::class);
        $cashier = User::findOrFail($this->cashierId);
        $this->assertTrue($subjectRead->allows($cashier, $saleEvent));
        $boothEvent = DomainNotificationOutbox::where('event_name', 'stage4.booth.changed.v1')
            ->where('resource_id', $booth['id'])->firstOrFail();
        $this->assertTrue($subjectRead->allows($cashier, $boothEvent));

        DutyGrant::where('chapter_id', $this->chapterId)->where('user_id', $this->cashierId)->update(['status' => 'revoked']);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '50.00',
                    'payer_name' => 'Revoked buyer',
                    'received_at' => $this->utc($this->boothOpen->addHours(5)->addMinutes(10)),
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                ],
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'duty_denied');

        $this->assertFalse($subjectRead->allows($cashier, $saleEvent));

        // Zero SO/SI/Customer DR records created by Track 2 booth sales
        $this->assertDatabaseCount('sales_orders', 0);
        $this->assertDatabaseCount('sales_invoices', 0);
        $this->assertDatabaseCount('customer_releases', 0);

        // Outbox assertions
        $this->assertTrue(DomainNotificationOutbox::where('event_name', 'stage4.booth.changed.v1')->exists());
        $this->assertTrue(DomainNotificationOutbox::where('event_name', 'stage4.booth-sale.changed.v1')->exists());
        $this->assertTrue(DomainNotificationOutbox::where('event_name', 'stage1.stock-lot.changed.v1')->exists());
        $this->assertTrue(DomainNotificationOutbox::where('event_name', 'stage1.internal-rf.changed.v1')->exists());
        $this->assertTrue(DomainNotificationOutbox::where('event_name', 'stage1.rf-reservation.changed.v1')->exists());
    }

    public function test_atomic_rollback_on_late_posting_failure_and_foreign_chapter_404(): void
    {
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";
        $booth = $this->createApprovedBooth($base);
        ['rf' => $rf, 'line' => $rfLine, 'reservation' => $res, 'lot' => $stockLot] = $this->seedBoothRfAndStock($booth['id'], '10');

        // Foreign chapter access -> 404
        $this->asBrowserOfficer($this->custodianId)
            ->get("{$this->browserOrigin}/api/v1/chapters/{$this->otherChapterId}/booths/{$booth['id']}")
            ->assertStatus(404);

        // Prepare + match checkout, then inject late posting failure
        $prep = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts", [
                'rf_id' => $rf->id,
                'expected_rf_version' => (int) $rf->version,
                'expected_booth_version' => (int) $booth['version'],
                'lines' => [[
                    'rf_line_id' => $rfLine->id,
                    'reservation_id' => $res->id,
                    'expected_reservation_version' => 1,
                    'expected_reservation_material_version' => 1,
                    'targets' => [[
                        'stock_lot_id' => $stockLot->id,
                        'basis_segment_id' => $stockLot->basis_segment_id,
                        'offset_quantity' => '0',
                        'quantity' => '10',
                        'expected_lot_material_version' => 1,
                        'expected_stock_version' => 1,
                    ]],
                ]],
            ])->assertCreated();
        $checkoutId = $prep->json('data.id');
        $inkBinding = $this->uploadAndPickPngEvidence($this->chapterId, $this->custodianId, 'booth_checkout_acknowledgment', $checkoutId, withInk: true);
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'signed_paper_scan',
                'recipient_id' => $this->custodianId,
                'acknowledged_at' => $this->utc($this->boothOpen),
                'snapshot' => $prep->json('data.snapshot'),
                'bytes' => $inkBinding,
            ])->assertOk();

        $this->app->bind(PhysicalPostingService::class, fn () => new class extends PhysicalPostingService
        {
            public function createPosting(string $chapterId, string $sourceType, string $sourceId, string $actorId, array $movements, ?string $notes = null, ?string $sourceReference = null): InventoryPosting
            {
                throw new RuntimeException('Simulated posting failure');
            }
        });

        $failKey = (string) Str::uuid();
        $this->withoutExceptionHandling();
        $this->expectException(RuntimeException::class);
        try {
            $this->asBrowserOfficer($this->inventoryId, $failKey)
                ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/post", ['expected_version' => 2]);
        } finally {
            $this->assertSame('acknowledgment_matched', BoothCheckout::whereKey($checkoutId)->value('status'));
            $this->assertNull(ActionReceipt::where('key', $failKey)->first());
            $this->assertEquals(10, (int) InventoryLot::whereKey($stockLot->id)->value('quantity_on_hand'));
        }
    }

    public function test_closed_envelopes_finance_return_and_recovery_and_connector_e_post(): void
    {
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";

        // ValidationError closed envelope: fields inside error.fields, no top-level fields
        $invalidResp = $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths", ['name' => 'Missing fields'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_input')
            ->assertJsonMissingPath('fields');
        $this->assertNotEmpty($invalidResp->json('error.fields'));

        // SetupBlocked closed envelope: blockers inside error.blockers, no extra top-level keys
        PolicyRecord::where('chapter_id', $this->chapterId)->where('policy_code', 'booth_policy')->delete();
        $blockedResp = $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths", $this->boothSetupPayload())
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'setup_blocked')
            ->assertJsonMissingPath('failed_intent_committed')
            ->assertJsonMissingPath('current')
            ->assertJsonMissingPath('setup_blockers');
        $this->assertNotEmpty($blockedResp->json('error.blockers'));
        $this->seedEffectivePolicies();

        // Missing or malformed X-Action-Key -> 400 malformed_request
        $this->asBrowserOfficer($this->custodianId)
            ->postJson("{$base}/booths", $this->boothSetupPayload())
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'malformed_request');
        $this->asBrowserOfficer($this->custodianId, 'not-a-uuid')
            ->postJson("{$base}/booths", $this->boothSetupPayload())
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'malformed_request');

        // Malformed GET path/query UUIDs -> 400 invalid_selector
        $this->asBrowserOfficer($this->custodianId)->get("{$base}/booths/not-a-uuid")
            ->assertStatus(400)->assertJsonPath('error.code', 'invalid_selector');
        $this->asBrowserOfficer($this->custodianId)->get("{$base}/booths/{$this->chapterId}/checkouts/not-a-uuid")
            ->assertStatus(400)->assertJsonPath('error.code', 'invalid_selector');
        $this->asBrowserOfficer($this->custodianId)->get("{$base}/booths/{$this->chapterId}/sales/not-a-uuid")
            ->assertStatus(400)->assertJsonPath('error.code', 'invalid_selector');
        $this->asBrowserOfficer($this->custodianId)->get("{$base}/booths?event_id=not-a-uuid")
            ->assertStatus(400)->assertJsonPath('error.code', 'invalid_selector');

        // FINANCE can returnBoothForRevision and recover via /booth-operations/*; non-approver gets 403 duty_denied
        $created = $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths", $this->boothSetupPayload())->assertCreated()->json('data');
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$created['id']}/submit", ['expected_version' => 1])->assertOk();
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$created['id']}/return", ['expected_version' => 2, 'reason' => 'Unauthorized return'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'duty_denied');

        $returnKey = (string) Str::uuid();
        $returned = $this->asBrowserOfficer($this->financeId, $returnKey)
            ->postJson("{$base}/booths/{$created['id']}/return", ['expected_version' => 2, 'reason' => 'Finance return'])
            ->assertOk()
            ->assertJsonPath('data.status', 'returned_for_revision');
        $this->assertNotNull($returned->json('data.reference'));

        $recovered = $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/booth-operations/by-key?operation_name=returnBoothForRevision&action_key={$returnKey}")
            ->assertOk()
            ->assertJsonPath('data.outcome', 'committed')
            ->assertJsonPath('data.result.status', 'returned_for_revision');
        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/booth-operations/".$recovered->json('data.operation_id'))
            ->assertOk()
            ->assertJsonPath('data.result.id', $created['id']);

        // Connector E: Stage 1 ActualIssue post rejects booth_checkout RF with 409 invalid_transition
        ['rf' => $rf, 'line' => $rfLine, 'reservation' => $res, 'lot' => $lot] = $this->seedBoothRfAndStock($created['id'], '10');
        $issue = ActualIssue::create([
            'chapter_id' => $this->chapterId,
            'requisition_id' => $rf->id,
            'issue_number' => 'IS-CON-E-1',
            'status' => 'acknowledgment_matched',
            'recipient_user_id' => $this->custodianId,
            'recipient_name' => 'Custodian',
            'prepared_by_user_id' => $this->inventoryId,
            'handed_over_at' => now('UTC')->subMinutes(2),
            'acknowledged_at' => now('UTC')->subMinute(),
            'entered_at' => now('UTC'),
            'recipient_accepts_partial' => true,
            'material_json' => ['rf_id' => $rf->id],
            'material_sha256' => CanonicalJson::sha256(['rf_id' => $rf->id]),
        ])->refresh();
        ActualIssueLine::create([
            'actual_issue_id' => $issue->id,
            'requisition_line_id' => $rfLine->id,
            'reservation_id' => $res->id,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'lot_id' => $lot->id,
            'basis_segment_id' => $lot->basis_segment_id,
            'offset_quantity' => '0',
            'allocated_quantity' => '10',
            'issued_quantity' => '10',
        ]);
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/actual-issues/{$issue->id}/post", ['expected_version' => 1])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'state_conflict');
    }

    public function test_track1_so_handoff_cancel_checkout_and_multi_lot_scale_validation(): void
    {
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";
        $booth = $this->createApprovedBooth($base);

        // Seed 2 stockroom lots under one RF reservation (lotA=6, lotB=4)
        $lotA = $this->createStockroomLot('6', 'LOT-MULTI-A');
        $lotB = $this->createStockroomLot('4', 'LOT-MULTI-B');
        $rf = InternalRf::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'rf_number' => 'CEB-RF-MULTI',
            'requester_user_id' => $this->requesterId,
            'event_id' => $this->eventId,
            'booth_id' => $booth['id'],
            'purpose' => 'booth_checkout',
            'justification' => 'Multi lot fair stock',
            'needed_at' => now('UTC')->addDay(),
            'status' => 'approved',
            'fulfillment_status' => 'unfulfilled',
            'version' => 1,
            'material_version' => 1,
            'progress_version' => 1,
        ]);
        $rfLine = InternalRfLine::create([
            'id' => (string) Str::uuid(),
            'rf_id' => $rf->id,
            'line_order' => 1,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'requested_quantity' => '10',
            'approved_quantity' => '10',
            'reserved_quantity' => '10',
            'issued_quantity' => '0',
            'canceled_quantity' => '0',
        ]);
        $res = StockReservation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'source_type' => 'REQUISITION',
            'source_id' => $rf->id,
            'source_line_id' => $rfLine->id,
            'rf_line_id' => $rfLine->id,
            'lot_id' => $lotA->id,
            'quantity' => '10',
            'committed_quantity' => '10',
            'active_quantity' => '10',
            'fulfilled_quantity' => '0',
            'status' => 'ACTIVE',
            'state' => 'active',
            'version' => 1,
            'material_version' => 1,
        ]);
        foreach ([[$lotA, '6'], [$lotB, '4']] as [$l, $q]) {
            RfReservationAllocation::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $this->chapterId,
                'reservation_id' => $res->id,
                'lot_id' => $l->id,
                'basis_segment_id' => $l->basis_segment_id,
                'offset_quantity' => '0',
                'quantity' => $q,
                'consumed_quantity' => '0',
                'released_quantity' => '0',
                'status' => 'active',
            ]);
        }

        // Scale validation rejects fractional offset_quantity and quantity on scale-0 variant
        foreach (['offset_quantity' => '0.5', 'quantity' => '1.5'] as $field => $badVal) {
            $target = [
                'stock_lot_id' => $lotA->id,
                'basis_segment_id' => $lotA->basis_segment_id,
                'offset_quantity' => '0',
                'quantity' => '1',
                'expected_lot_material_version' => 1,
                'expected_stock_version' => 1,
            ];
            $target[$field] = $badVal;
            $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
                ->postJson("{$base}/booths/{$booth['id']}/checkouts", [
                    'rf_id' => $rf->id,
                    'expected_rf_version' => 1,
                    'expected_booth_version' => (int) $booth['version'],
                    'lines' => [[
                        'rf_line_id' => $rfLine->id,
                        'reservation_id' => $res->id,
                        'expected_reservation_version' => 1,
                        'expected_reservation_material_version' => 1,
                        'targets' => [$target],
                    ]],
                ])
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'invalid_input')
                ->assertJsonPath('error.fields.0.pointer', "/lines/0/targets/0/{$field}")
                ->assertJsonMissingPath('fields');
        }

        // Cancel checkout preserves IS_AR reference and leaves RF reservation intact
        $canceledPrep = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts", [
                'rf_id' => $rf->id,
                'expected_rf_version' => 1,
                'expected_booth_version' => (int) $booth['version'],
                'lines' => [[
                    'rf_line_id' => $rfLine->id,
                    'reservation_id' => $res->id,
                    'expected_reservation_version' => 1,
                    'expected_reservation_material_version' => 1,
                    'targets' => [[
                        'stock_lot_id' => $lotA->id,
                        'basis_segment_id' => $lotA->basis_segment_id,
                        'offset_quantity' => '0',
                        'quantity' => '6',
                        'expected_lot_material_version' => 1,
                        'expected_stock_version' => 1,
                    ]],
                ]],
            ])
            ->assertCreated();
        $cancelRef = $canceledPrep->json('data.material.reference');
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/".$canceledPrep->json('data.id').'/cancel', [
                'expected_version' => 1,
                'reason' => 'Recount needed',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.material.reference', $cancelRef);
        $res->refresh();
        $this->assertSame('ACTIVE', $res->status);
        $this->assertEquals(0, (float) $res->fulfilled_quantity);

        // Prepare multi-lot checkout: emits closed StockRange objects & hashes clean material
        $prep = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts", [
                'rf_id' => $rf->id,
                'expected_rf_version' => 1,
                'expected_booth_version' => (int) $booth['version'],
                'lines' => [[
                    'rf_line_id' => $rfLine->id,
                    'reservation_id' => $res->id,
                    'expected_reservation_version' => 1,
                    'expected_reservation_material_version' => 1,
                    'targets' => [
                        [
                            'stock_lot_id' => $lotA->id,
                            'basis_segment_id' => $lotA->basis_segment_id,
                            'offset_quantity' => '0',
                            'quantity' => '6',
                            'expected_lot_material_version' => 1,
                            'expected_stock_version' => 1,
                        ],
                        [
                            'stock_lot_id' => $lotB->id,
                            'basis_segment_id' => $lotB->basis_segment_id,
                            'offset_quantity' => '0',
                            'quantity' => '4',
                            'expected_lot_material_version' => 1,
                            'expected_stock_version' => 1,
                        ],
                    ],
                ]],
            ])
            ->assertCreated();

        $ranges = $prep->json('data.material.lines.0.ranges');
        $this->assertCount(2, $ranges);
        foreach ($ranges as $r) {
            $keys = array_keys($r);
            sort($keys);
            $this->assertSame(['basis_segment_id', 'offset_quantity', 'quantity', 'stock_lot_id'], $keys);
        }
        $this->assertSame(CanonicalJson::sha256($prep->json('data.material')), $prep->json('data.snapshot.sha256'));

        $checkoutId = $prep->json('data.id');
        $ackEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->custodianId, 'booth_checkout_acknowledgment', $checkoutId, withInk: true);
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'canvas_signature',
                'recipient_id' => $this->custodianId,
                'acknowledged_at' => $this->utc($this->boothOpen),
                'snapshot' => $prep->json('data.snapshot'),
                'bytes' => $ackEv,
            ])
            ->assertOk();
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/post", ['expected_version' => 2])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');

        // Both target stockroom lots debited to 0; booth custody holds 10 across 2 booth lots
        $this->assertEquals(0, (float) InventoryLot::whereKey($lotA->id)->value('quantity_on_hand'));
        $this->assertEquals(0, (float) InventoryLot::whereKey($lotB->id)->value('quantity_on_hand'));
        $this->assertEquals(10, (int) InventoryLot::where('location_id', $this->boothLocationId)->where('custody', 'BOOTH')->sum('quantity_on_hand'));

        // Track 1 out-of-stock handoff: POST /sales-orders leaves booth custody and ORs untouched
        $salesOfficer = $this->seedOfficer($this->chapterId, ['SALES_OFFICER'], 'Sales Officer');
        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'SoReferenceSeriesPolicyValue', [
            'document_kind' => 'SO', 'prefix' => 'CEBSO', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila',
        ]);
        $this->seedPolicy('so_sales_policy', 'FINANCE', 'SoSalesPolicyValue', [
            'max_preparer_discount_percent' => '10.00',
            'max_reviewer_discount_percent' => '20.00',
            'require_reason_above_discount_percent' => '5.00',
            'allow_unapproved_price_override' => false,
            'require_independent_so_review' => true,
            'default_pickup_window_days' => 3,
            'allow_custom_pickup_deadline' => false,
        ]);
        $this->seedPolicy('quantity_scale', 'CHAPTER_HEAD', 'CatalogueQuantityPolicyValue', [
            'unit_id' => $this->unitId, 'quantity_kind' => 'piece', 'quantity_scale' => 0,
        ], $this->variantId);
        $buyer = Buyer::create([
            'chapter_id' => $this->chapterId,
            'buyer_type' => 'external',
            'status' => 'active',
            'display_name' => 'Track 1 Buyer',
            'name' => 'Track 1 Buyer',
            'version' => 1,
            'material_version' => 1,
            'created_by' => $salesOfficer,
        ]);

        $this->asBrowserOfficer($salesOfficer, (string) Str::uuid())
            ->postJson("{$base}/sales-orders", [
                'buyer_id' => $buyer->id,
                'buyer_material_version' => 1,
                'order_kind' => 'standard',
                'pickup_deadline_at' => null,
                'notes' => 'Track 1 handoff from out-of-stock booth',
                'lines' => [[
                    'variant_id' => $this->variantId,
                    'unit_id' => $this->unitId,
                    'ordered_quantity' => '2',
                    'discount_percent' => '0.00',
                    'discount_reason' => null,
                    'notes' => null,
                ]],
            ])
            ->assertCreated();

        $this->assertEquals(10, (int) InventoryLot::where('location_id', $this->boothLocationId)->where('custody', 'BOOTH')->sum('quantity_on_hand'));
        $this->assertSame(0, BoothSale::where('booth_id', $booth['id'])->count());
        $this->assertDatabaseCount('sales_orders', 1);
    }

    public function test_booth_lot_holds_restrictions_manual_or_conflicts_window_and_late_reconciliation(): void
    {
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";
        $booth = $this->createApprovedBooth($base);
        $this->seedPostedCheckout($base, $booth, '20');

        $boothLot = InventoryLot::where('location_id', $this->boothLocationId)->where('custody', 'BOOTH')->firstOrFail();

        // Active hold on booth lot rejects live sale
        $hold = StockHold::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'reason_code' => 'damage_review',
            'reason' => 'Booth hold test',
            'status' => 'active',
            'placed_by_user_id' => $this->inventoryId,
            'version' => 1,
        ]);
        StockHoldRange::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'hold_id' => $hold->id,
            'lot_id' => $boothLot->id,
            'basis_segment_id' => $boothLot->basis_segment_id ?? $boothLot->id,
            'offset_quantity' => '0',
            'quantity' => '20',
        ]);

        $saleBody = [
            'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
            'payment' => [
                'channel' => 'cash',
                'amount_php' => '50.00',
                'payer_name' => 'Blocked buyer',
                'received_at' => $this->utc($this->boothOpen->addHour()),
                'payment_account_id' => null,
                'channel_transaction_reference' => null,
            ],
        ];
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/sales", $saleBody)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'insufficient_booth_stock');

        // Release hold, attach LotRestrictionAssignment -> still rejected on live sale
        $hold->update(['status' => 'released']);
        LotRestrictionAssignment::create([
            'id' => (string) Str::uuid(),
            'lot_id' => $boothLot->id,
            'restriction_code' => 'restricted_donor',
        ]);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/sales", $saleBody)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'insufficient_booth_stock');
        LotRestrictionAssignment::where('lot_id', $boothLot->id)->delete();

        // Allocate manual OR booklet (101..103)
        $book = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books", [
                'series_prefix' => 'MAN',
                'start_number' => 101,
                'end_number' => 103,
                'issued_to_user_id' => $this->cashierId,
            ])
            ->assertCreated()
            ->json('data');
        $bookId = $book['id'];

        $ev101 = $this->uploadAndPickPngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);

        // Out-of-window original_sold_at (< opens_at and > closes_at) -> 422 invalid_input
        foreach ([$this->boothOpen->subMinute(), $this->boothClose->addMinute()] as $badSoldAt) {
            $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
                ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                    'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                    'payment' => [
                        'channel' => 'cash',
                        'amount_php' => '50.00',
                        'payer_name' => 'Window buyer',
                        'received_at' => $this->utc($this->boothOpen->addHour()),
                        'payment_account_id' => null,
                        'channel_transaction_reference' => null,
                    ],
                    'manual_or_book_id' => $bookId,
                    'manual_or_number' => 101,
                    'original_sold_at' => $this->utc($badSoldAt),
                    'evidence' => $ev101,
                ])
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'invalid_input')
                ->assertJsonPath('error.fields.0.pointer', '/original_sold_at');
        }

        // Valid manual sale on slip 101
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '50.00',
                    'payer_name' => 'Valid buyer',
                    'received_at' => $this->utc($this->boothOpen->addHour()),
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 101,
                'original_sold_at' => $this->utc($this->boothOpen->addMinutes(15)),
                'evidence' => $ev101,
            ])
            ->assertCreated();

        // Reuse of evidence_version_id on another slip -> 409 evidence_mismatch with current: null
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books/{$bookId}/void-receipt", [
                'expected_version' => 2,
                'manual_or_number' => 102,
                'reason' => 'Reuse attempt',
                'evidence' => $ev101,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'evidence_mismatch')
            ->assertJsonPath('failed_intent_committed', false)
            ->assertJsonPath('current', null)
            ->assertJsonPath('setup_blockers', []);

        // voidBoothManualOrReceipt 409 conflict (version_conflict and wrapped verifyCurrentBytes) returns current: null
        $evVoid = $this->uploadAndPickPngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books/{$bookId}/void-receipt", [
                'expected_version' => 1,
                'manual_or_number' => 102,
                'reason' => 'Stale version',
                'evidence' => $evVoid,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'version_conflict')
            ->assertJsonPath('failed_intent_committed', false)
            ->assertJsonPath('current', null)
            ->assertJsonPath('setup_blockers', []);

        $otherBookId = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books", [
                'series_prefix' => 'MAN', 'start_number' => 104, 'end_number' => 105, 'issued_to_user_id' => $this->cashierId,
            ])->assertCreated()->json('data.id');
        $wrongTargetEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $otherBookId, withInk: true);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books/{$bookId}/void-receipt", [
                'expected_version' => 2,
                'manual_or_number' => 102,
                'reason' => 'Wrong evidence target',
                'evidence' => $wrongTargetEv,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'evidence_mismatch')
            ->assertJsonPath('failed_intent_committed', false)
            ->assertJsonPath('current', null)
            ->assertJsonPath('setup_blockers', []);

        // Verify tail all_used=true -> missing_numbers=[102, 103] (status=missing_slips)
        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books/{$bookId}/reconcile", [
                'expected_version' => 2,
                'action' => 'verify_tail',
                'tail' => ['first_unused_number' => null, 'all_used' => true],
            ])
            ->assertOk()
            ->assertJsonPath('data.missing_numbers', [102, 103]);

        // Reconcile resolve_missing wrapped verifyCurrentBytes 409 returns current: null
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books/{$bookId}/reconcile", [
                'expected_version' => 3,
                'action' => 'resolve_missing',
                'manual_or_number' => 102,
                'reason' => 'Wrong target',
                'evidence' => $wrongTargetEv,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'evidence_mismatch')
            ->assertJsonPath('failed_intent_committed', false)
            ->assertJsonPath('current', null)
            ->assertJsonPath('setup_blockers', []);

        // Void 102 -> missing=[103], still missing_slips; late manual sale on 103 clears missing_slips -> reconciled
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-or-books/{$bookId}/void-receipt", [
                'expected_version' => 3,
                'manual_or_number' => 102,
                'reason' => 'Spoiled 102',
                'evidence' => $evVoid,
            ])
            ->assertOk()
            ->assertJsonPath('data.missing_numbers', [103]);

        $ev103 = $this->uploadAndPickPngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '50.00',
                    'payer_name' => 'Late slip buyer',
                    'received_at' => $this->utc($this->boothOpen->addHours(2)),
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 103,
                'original_sold_at' => $this->utc($this->boothOpen->addMinutes(45)),
                'evidence' => $ev103,
            ])
            ->assertCreated();

        $bookModel = BoothManualOrBook::whereKey($bookId)->firstOrFail();
        $this->assertSame('reconciled', $bookModel->status);
    }

    public function test_cursor_pagination_sort_order_and_independent_authority_assignment_checks(): void
    {
        $base = "{$this->browserOrigin}/api/v1/chapters/{$this->chapterId}";
        $booth1 = $this->createApprovedBooth($base);
        $booth2 = $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths", $this->boothSetupPayload(['location_id' => $this->otherBoothLocationId, 'name' => 'Second Fair Booth']))
            ->assertCreated()->json('data');
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth2['id']}/submit", ['expected_version' => 1])->assertOk();
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth2['id']}/approve-operational", ['expected_version' => 2])->assertOk();
        $booth2 = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth2['id']}/approve-financial", ['expected_version' => 3])->assertOk()->json('data');

        $otherCustodian = $this->seedOfficer($this->chapterId, ['BOOTH_CUSTODIAN'], 'Other Custodian');
        $otherCashier = $this->seedOfficer($this->chapterId, ['BOOTH_CASHIER'], 'Other Cashier');

        // Prepare second checkout while booth1 is approved, test unassigned custodian rejection, then post primary checkout
        ['rf' => $rfExtra, 'line' => $rfExtraLine, 'reservation' => $resExtra, 'lot' => $lotExtra] = $this->seedBoothRfAndStock($booth1['id'], '5');
        $prep2 = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth1['id']}/checkouts", [
                'rf_id' => $rfExtra->id,
                'expected_rf_version' => 1,
                'expected_booth_version' => (int) Booth::whereKey($booth1['id'])->value('version'),
                'lines' => [[
                    'rf_line_id' => $rfExtraLine->id,
                    'reservation_id' => $resExtra->id,
                    'expected_reservation_version' => 1,
                    'expected_reservation_material_version' => 1,
                    'targets' => [[
                        'stock_lot_id' => $lotExtra->id,
                        'basis_segment_id' => $lotExtra->basis_segment_id,
                        'offset_quantity' => '0',
                        'quantity' => '5',
                        'expected_lot_material_version' => 1,
                        'expected_stock_version' => 1,
                    ]],
                ]],
            ])->assertCreated()->json('data');

        $otherAckEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->custodianId, 'booth_checkout_acknowledgment', $prep2['id'], withInk: true);
        $this->asBrowserOfficer($otherCustodian, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth1['id']}/checkouts/{$prep2['id']}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'canvas_signature',
                'recipient_id' => $this->custodianId,
                'acknowledged_at' => $this->utc($this->boothOpen),
                'snapshot' => $prep2['snapshot'],
                'bytes' => $otherAckEv,
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'duty_denied');

        $this->seedPostedCheckout($base, $booth1, '50');

        // Unassigned cashier rejected on recordBoothLiveSale, while FINANCE succeeds
        $salePayload = [
            'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
            'payment' => [
                'channel' => 'cash',
                'amount_php' => '50.00',
                'payer_name' => 'Buyer 1',
                'received_at' => $this->utc($this->boothOpen->addHour()),
                'payment_account_id' => null,
                'channel_transaction_reference' => null,
            ],
        ];
        $this->asBrowserOfficer($otherCashier, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth1['id']}/sales", $salePayload)
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'duty_denied');
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth1['id']}/sales", $salePayload)
            ->assertCreated();
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth1['id']}/sales", $salePayload)
            ->assertCreated();

        // Two float movements
        $v = (int) Booth::whereKey($booth1['id'])->value('version');
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth1['id']}/float-movements", [
                'expected_booth_version' => $v,
                'direction' => 'issue',
                'amount_php' => '100.00',
                'transferred_at' => $this->utc($this->boothOpen),
            ])->assertCreated();
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth1['id']}/float-movements", [
                'expected_booth_version' => $v + 1,
                'direction' => 'return',
                'amount_php' => '50.00',
                'transferred_at' => $this->utc($this->boothOpen->addMinutes(10)),
            ])->assertCreated();

        // Non-booth-duty assignee rejected on allocateBoothManualOrBook -> 422
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth1['id']}/manual-or-books", [
                'series_prefix' => 'ERRBOOK',
                'start_number' => 1,
                'end_number' => 5,
                'issued_to_user_id' => $this->requesterId,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.fields.0.pointer', '/issued_to_user_id');

        // Two booklets with distinct allocated_at -> verify descending allocated_at order
        $bookOld = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth1['id']}/manual-or-books", [
                'series_prefix' => 'OLDER',
                'start_number' => 1,
                'end_number' => 5,
                'issued_to_user_id' => $this->cashierId,
            ])->assertCreated()->json('data');
        BoothManualOrBook::whereKey($bookOld['id'])->update(['allocated_at' => now('UTC')->subMinutes(10)]);
        $bookNew = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth1['id']}/manual-or-books", [
                'series_prefix' => 'NEWER',
                'start_number' => 1,
                'end_number' => 5,
                'issued_to_user_id' => $this->cashierId,
            ])->assertCreated()->json('data');

        // Independent authority on listBoothRelatedRecords: custodian lacks rf.read, inventory has rf.read
        $custRelated = $this->asBrowserOfficer($this->custodianId)
            ->get("{$base}/booths/{$booth1['id']}/related?limit=20")
            ->assertOk();
        $custKinds = array_column($custRelated->json('data'), 'kind');
        $this->assertNotContains('internal_rf', $custKinds);

        $invRelated = $this->asBrowserOfficer($this->inventoryId)
            ->get("{$base}/booths/{$booth1['id']}/related?limit=20")
            ->assertOk();
        $invKinds = array_column($invRelated->json('data'), 'kind');
        $this->assertContains('internal_rf', $invKinds, $invRelated->getContent());

        // Page-2 cursor pagination across all 8 paginated GET endpoints
        $paginatedPaths = [
            "{$base}/booths?limit=1",
            "{$base}/candidates/booths?q=EVT-FAIR&limit=1",
            "{$base}/booths/{$booth1['id']}/history?limit=1",
            "{$base}/booths/{$booth1['id']}/related?limit=1",
            "{$base}/booths/{$booth1['id']}/float-movements?limit=1",
            "{$base}/booths/{$booth1['id']}/checkouts?limit=1",
            "{$base}/booths/{$booth1['id']}/sales?limit=1&channel=cash",
            "{$base}/booths/{$booth1['id']}/manual-or-books?limit=1",
        ];
        foreach ($paginatedPaths as $url) {
            $page1 = $this->asBrowserOfficer($this->financeId)->get($url)->assertOk();
            $cursor = $page1->json('page.next_cursor');
            $this->assertNotNull($cursor, "Expected page 1 cursor for {$url}");
            $page2 = $this->asBrowserOfficer($this->financeId)->get($url.'&cursor='.urlencode((string) $cursor))->assertOk();
            $this->assertCount(1, $page2->json('data'), "Expected 1 item on page 2 for {$url}");
            $this->assertNotSame($page1->json('data.0'), $page2->json('data.0'));
            if (str_contains($url, 'manual-or-books')) {
                $this->assertSame($bookNew['id'], $page1->json('data.0.id'));
                $this->assertSame($bookOld['id'], $page2->json('data.0.id'));
            }
        }

        // Cross-booth cursor scope rejected with 400 invalid_selector
        foreach (['history', 'related', 'float-movements'] as $sub) {
            $p1 = $this->asBrowserOfficer($this->financeId)->get("{$base}/booths/{$booth1['id']}/{$sub}?limit=1")->assertOk();
            $c = $p1->json('page.next_cursor');
            $this->assertNotNull($c);
            $this->asBrowserOfficer($this->financeId)
                ->get("{$base}/booths/{$booth2['id']}/{$sub}?limit=1&cursor=".urlencode((string) $c))
                ->assertStatus(400)
                ->assertJsonPath('error.code', 'invalid_selector');
        }

        // listBoothCandidates matches event code/name and checks caller duty, assignment, active event, and policy gates
        $candCashier = $this->asBrowserOfficer($this->cashierId)
            ->get("{$base}/candidates/booths?q=December+service")
            ->assertOk();
        $b1Cashier = collect($candCashier->json('data'))->firstWhere('id', $booth1['id']);
        $this->assertSame(['trading'], $b1Cashier['eligible_for']);

        $candOtherCashier = $this->asBrowserOfficer($otherCashier)
            ->get("{$base}/candidates/booths?q=EVT-FAIR")
            ->assertOk();
        $b1OtherCashier = collect($candOtherCashier->json('data'))->firstWhere('id', $booth1['id']);
        $this->assertSame([], $b1OtherCashier['eligible_for']);

        // Missing payment_accounts removes 'trading' from eligible_for
        PolicyRecord::where('chapter_id', $this->chapterId)->where('policy_code', 'payment_accounts')->delete();
        $candNoAccounts = $this->asBrowserOfficer($this->cashierId)
            ->get("{$base}/candidates/booths?q=EVT-FAIR")
            ->assertOk();
        $b1NoAccounts = collect($candNoAccounts->json('data'))->firstWhere('id', $booth1['id']);
        $this->assertSame([], $b1NoAccounts['eligible_for']);

        // Inactive event clears all eligible_for
        DB::table('chapter_events')->where('id', $this->eventId)->update(['status' => 'closed']);
        $candClosedEvent = $this->asBrowserOfficer($this->inventoryId)
            ->get("{$base}/candidates/booths?q=EVT-FAIR")
            ->assertOk();
        $b2ClosedEvent = collect($candClosedEvent->json('data'))->firstWhere('id', $booth2['id']);
        $this->assertSame([], $b2ClosedEvent['eligible_for']);
    }

    private function createStockroomLot(string $qty, string $code): InventoryLot
    {
        $lot = InventoryLot::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'location_id' => $this->stockroomLocationId,
            'lot_code' => $code,
            'condition' => 'USABLE',
            'custody' => 'STOCKROOM',
            'quantity_on_hand' => $qty,
            'original_quantity' => $qty,
            'quantity_scale' => 0,
            'stock_version' => 1,
            'material_version' => 1,
            'immediately_allocatable' => true,
            'restriction_state' => 'unrestricted',
        ]);
        $lot->update([
            'basis_segment_id' => $lot->id,
            'segments' => [['basis_segment_id' => $lot->id, 'offset_quantity' => '0', 'quantity' => $qty]],
        ]);

        return $lot->refresh();
    }

    /** @return array{rf: InternalRf, checkout_id: string} */
    private function seedPostedCheckout(string $base, array $booth, string $qty): array
    {
        ['rf' => $rf, 'line' => $rfLine, 'reservation' => $res, 'lot' => $lot] = $this->seedBoothRfAndStock($booth['id'], $qty);
        $prep = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts", [
                'rf_id' => $rf->id,
                'expected_rf_version' => 1,
                'expected_booth_version' => (int) $booth['version'],
                'lines' => [[
                    'rf_line_id' => $rfLine->id,
                    'reservation_id' => $res->id,
                    'expected_reservation_version' => 1,
                    'expected_reservation_material_version' => 1,
                    'targets' => [[
                        'stock_lot_id' => $lot->id,
                        'basis_segment_id' => $lot->basis_segment_id,
                        'offset_quantity' => '0',
                        'quantity' => $qty,
                        'expected_lot_material_version' => 1,
                        'expected_stock_version' => 1,
                    ]],
                ]],
            ])->assertCreated();
        $checkoutId = $prep->json('data.id');
        $ev = $this->uploadAndPickPngEvidence($this->chapterId, $this->custodianId, 'booth_checkout_acknowledgment', $checkoutId, withInk: true);
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'canvas_signature',
                'recipient_id' => $this->custodianId,
                'acknowledged_at' => $this->utc($this->boothOpen),
                'snapshot' => $prep->json('data.snapshot'),
                'bytes' => $ev,
            ])->assertOk();
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/post", ['expected_version' => 2])
            ->assertOk();

        return ['rf' => $rf, 'checkout_id' => $checkoutId];
    }

    private function createApprovedBooth(string $base): array
    {
        $b = $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths", $this->boothSetupPayload())->assertCreated()->json('data');
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$b['id']}/submit", ['expected_version' => 1])->assertOk();
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$b['id']}/approve-operational", ['expected_version' => 2])->assertOk();

        return $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$b['id']}/approve-financial", ['expected_version' => 3])->assertOk()->json('data');
    }

    private function boothSetupPayload(array $overrides = []): array
    {
        return array_merge([
            'event_id' => $this->eventId,
            'name' => 'December service fair',
            'location_id' => $this->boothLocationId,
            'opens_at' => $this->utc($this->boothOpen),
            'closes_at' => $this->utc($this->boothClose),
            'custodian_id' => $this->custodianId,
            'cashier_id' => $this->cashierId,
            'prices' => [[
                'variant_id' => $this->variantId,
                'price_php' => '50.00',
                'source' => 'catalogue_price',
                'approval_reference' => 'PRICE-001',
            ]],
            'authorized_float_php' => '2000.00',
            'remittance_due_at' => $this->utc($this->boothClose->addHours(3)),
        ], $overrides);
    }

    private function utc(CarbonImmutable $instant): string
    {
        return $instant->setTimezone('UTC')->format('Y-m-d\TH:i:s.u\Z');
    }

    private function seedBoothRfAndStock(string $boothId, string $qty): array
    {
        $lot = InventoryLot::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'location_id' => $this->stockroomLocationId,
            'lot_code' => 'STK-LOT-'.Str::random(6),
            'condition' => 'USABLE',
            'custody' => 'STOCKROOM',
            'quantity_on_hand' => $qty,
            'original_quantity' => $qty,
            'quantity_scale' => 0,
            'stock_version' => 1,
            'material_version' => 1,
            'immediately_allocatable' => true,
            'restriction_state' => 'unrestricted',
        ]);
        $lot->update([
            'basis_segment_id' => $lot->id,
            'segments' => [['basis_segment_id' => $lot->id, 'offset_quantity' => '0', 'quantity' => $qty]],
        ]);

        $rf = InternalRf::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'rf_number' => 'CEB-RF-'.Str::random(6),
            'requester_user_id' => $this->requesterId,
            'event_id' => $this->eventId,
            'booth_id' => $boothId,
            'purpose' => 'booth_checkout',
            'justification' => 'Fair booth stock',
            'needed_at' => now('UTC')->addDay(),
            'status' => 'approved',
            'fulfillment_status' => 'unfulfilled',
            'version' => 1,
            'material_version' => 1,
            'progress_version' => 1,
        ]);
        $rfLine = InternalRfLine::create([
            'id' => (string) Str::uuid(),
            'rf_id' => $rf->id,
            'line_order' => 1,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'requested_quantity' => $qty,
            'approved_quantity' => $qty,
            'reserved_quantity' => $qty,
            'issued_quantity' => '0',
            'canceled_quantity' => '0',
        ]);
        $res = StockReservation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'source_type' => 'REQUISITION',
            'source_id' => $rf->id,
            'source_line_id' => $rfLine->id,
            'rf_line_id' => $rfLine->id,
            'lot_id' => $lot->id,
            'quantity' => $qty,
            'committed_quantity' => $qty,
            'active_quantity' => $qty,
            'fulfilled_quantity' => '0',
            'status' => 'ACTIVE',
            'state' => 'active',
            'version' => 1,
            'material_version' => 1,
        ]);
        RfReservationAllocation::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'reservation_id' => $res->id,
            'lot_id' => $lot->id,
            'basis_segment_id' => $lot->id,
            'offset_quantity' => '0',
            'quantity' => $qty,
            'consumed_quantity' => '0',
            'released_quantity' => '0',
            'status' => 'active',
        ]);

        return ['rf' => $rf, 'line' => $rfLine, 'reservation' => $res, 'lot' => $lot];
    }

    private function seedOfficer(string $chapterId, array $duties, string $name): string
    {
        $email = Str::slug($name).'-'.Str::random(6).'@ysp.invalid';
        $user = User::create([
            'id' => (string) Str::uuid(),
            'public_id' => $email,
            'name' => $name,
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
        ChapterMembership::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapterId, 'user_id' => $user->id, 'membership_status' => 'active', 'version' => 1]);
        foreach ($duties as $duty) {
            DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $chapterId, 'user_id' => $user->id, 'duty_code' => $duty, 'status' => 'active', 'is_alternate' => false, 'valid_from' => now('UTC')->subDay(), 'valid_until' => null]);
        }

        return $user->id;
    }

    private function seedEffectivePolicies(): void
    {
        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'BoothReferenceSeriesPolicyValue', ['document_kind' => 'BOOTH', 'prefix' => 'CEBBOOTH', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'IssueReferenceSeriesPolicyValue', ['document_kind' => 'IS_AR', 'prefix' => 'CEBISAR', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('reference_series', 'FINANCE', 'OrReferenceSeriesPolicyValue', ['document_kind' => 'OR', 'prefix' => 'CEBOR', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('booth_policy', 'FINANCE', 'BoothPolicyValue', [
            'max_float_php' => '5000.00',
            'default_remittance_window_hours' => 24,
            'allow_event_price_override' => true,
            'require_finance_approval_for_price_override' => true,
            'allow_manual_or_booklets' => true,
            'max_manual_or_booklet_size' => 100,
            'require_independent_closeout_review' => true,
        ]);
        $this->seedPolicy('payment_accounts', 'FINANCE', 'PaymentAccountsPolicyValue', [
            'accounts' => [[
                'payment_account_id' => $this->gcashAccountId,
                'channel' => 'gcash',
                'account_code' => 'GCASH-MAIN',
                'label' => 'YSP Cebu GCash',
                'treasury_or_account_holder' => 'YSP Cebu',
                'masked_account_number' => '0917****890',
                'active' => true,
            ]],
        ]);
        $this->seedPolicy('price', 'FINANCE', 'CataloguePricePolicyValue', ['currency' => 'PHP', 'amount' => '50.00'], $this->variantId);
    }

    private function seedPolicy(string $code, string $owner, string $schema, array $rules, ?string $subjectId = null): void
    {
        $id = (string) Str::uuid();
        PolicyRecord::create([
            'id' => $id,
            'aggregate_id' => $id,
            'chapter_id' => $this->chapterId,
            'policy_code' => $code,
            'policy_version' => 1,
            'rules_json' => $rules,
            'effective_from' => now('UTC')->subDay(),
            'effective_until' => null,
        ]);
        $officer = $owner === 'FINANCE' ? $this->financeId : $this->headId;
        AuditLog::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'user_id' => $officer,
            'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy_record',
            'entity_id' => $id,
            'details' => [
                'version' => 1,
                'value_sha256' => CanonicalJson::sha256($rules),
                'ownership' => $owner === 'FINANCE' ? 'financial' : 'operational',
                'subject_id' => $subjectId,
                'value_schema_reference' => "#/components/schemas/{$schema}",
                'approvals' => [['authority' => $owner, 'user_id' => $officer]],
            ],
        ]);
    }
}
