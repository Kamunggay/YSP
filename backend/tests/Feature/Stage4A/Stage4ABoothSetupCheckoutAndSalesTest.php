<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4A;

use App\Models\ActionReceipt;
use App\Models\AuditLog;
use App\Models\Booth;
use App\Models\BoothCheckout;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\EvidenceBlob;
use App\Models\EvidenceRecord;
use App\Models\InternalRf;
use App\Models\InternalRfLine;
use App\Models\InventoryLot;
use App\Models\InventoryPosting;
use App\Models\PolicyRecord;
use App\Models\RfReservationAllocation;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OTPHP\TOTP;
use RuntimeException;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

final class Stage4ABoothSetupCheckoutAndSalesTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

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

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('evidence');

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
            ->assertJsonPath('error.code', 'invalid_transition');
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

        $blankBinding = $this->storePngEvidence($this->chapterId, $this->custodianId, 'booth_checkout_acknowledgment', $checkoutId, withInk: false);

        // Reject wrong recipient or mismatched snapshot on checkout acknowledgment
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'signed_paper_scan',
                'recipient_id' => $this->cashierId,
                'acknowledged_at' => '2026-12-05T02:00:00.000000Z',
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
                'acknowledged_at' => '2026-12-05T02:00:00.000000Z',
                'snapshot' => $snapshot,
                'bytes' => $blankBinding,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'evidence_invalid');

        // Match valid inked canvas_signature
        $inkBinding = $this->storePngEvidence($this->chapterId, $this->custodianId, 'booth_checkout_acknowledgment', $checkoutId, withInk: true);
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'canvas_signature',
                'recipient_id' => $this->custodianId,
                'acknowledged_at' => '2026-12-05T02:00:00.000000Z',
                'snapshot' => $snapshot,
                'bytes' => $inkBinding,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'acknowledgment_matched');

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
                'transferred_at' => '2026-12-05T02:00:00.000000Z',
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
                'transferred_at' => '2026-12-05T02:05:00.000000Z',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'invalid_transition');

        // Return full float PHP 2,000.00 and reject excess float return
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/float-movements", [
                'expected_booth_version' => $boothVersion + 1,
                'direction' => 'return',
                'amount_php' => '2000.00',
                'transferred_at' => '2026-12-05T08:30:00.000000Z',
            ])
            ->assertCreated()
            ->assertJsonPath('data.float_outstanding_php', '0.00');
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/float-movements", [
                'expected_booth_version' => $boothVersion + 2,
                'direction' => 'return',
                'amount_php' => '1.00',
                'transferred_at' => '2026-12-05T08:31:00.000000Z',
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
                    'received_at' => '2026-12-05T08:00:00.000000Z',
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
                    'received_at' => '2026-12-05T08:00:00.000000Z',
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
                    'received_at' => '2026-12-05T08:00:00.000000Z',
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
                    'received_at' => '2026-12-05T08:06:00.000000Z',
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
                    'received_at' => '2026-12-05T08:05:00.000000Z',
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

        $slip101Ev = $this->storePngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);
        $manSale = $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '5']],
                'payment' => [
                    'channel' => 'gcash',
                    'amount_php' => '250.00',
                    'payment_account_id' => $this->gcashAccountId,
                    'channel_transaction_reference' => 'GCASH-130417',
                    'payer_name' => 'Outage buyer',
                    'received_at' => '2026-12-05T09:00:00.000000Z',
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 101,
                'original_sold_at' => '2026-12-05T09:00:00.000000Z',
                'evidence' => $slip101Ev,
            ])
            ->assertCreated()
            ->assertJsonPath('data.entry_mode', 'manual_outage')
            ->assertJsonPath('data.electronic_or_issued', false)
            ->assertJsonPath('data.receipt_reference', 'PAPER-101');
        $this->assertNotSame($manSale->json('data.original_sold_at'), $manSale->json('data.entered_at'));

        // Duplicate GCash reference across chapters/sales -> 409 duplicate_payment_reference
        $slip102Ev = $this->storePngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '5']],
                'payment' => [
                    'channel' => 'gcash',
                    'amount_php' => '250.00',
                    'payment_account_id' => $this->gcashAccountId,
                    'channel_transaction_reference' => 'gcash-130417',
                    'payer_name' => 'Dup buyer',
                    'received_at' => '2026-12-05T09:01:00.000000Z',
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 102,
                'original_sold_at' => '2026-12-05T09:01:00.000000Z',
                'evidence' => $slip102Ev,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'duplicate_payment_reference');

        // Reject duplicate slip 101 and out-of-range slip 106
        $extraEv = $this->storePngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '50.00',
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                    'payer_name' => 'Dup slip buyer',
                    'received_at' => '2026-12-05T09:02:00.000000Z',
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 101,
                'original_sold_at' => '2026-12-05T09:02:00.000000Z',
                'evidence' => $extraEv,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'duplicate_manual_or_reference');
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '50.00',
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                    'payer_name' => 'OOR buyer',
                    'received_at' => '2026-12-05T09:02:00.000000Z',
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 106,
                'original_sold_at' => '2026-12-05T09:02:00.000000Z',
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
        $tailEv = $this->storePngEvidence($this->chapterId, $this->cashierId, 'booth_manual_or', $bookId, withInk: true);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/manual-sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '50.00',
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                    'payer_name' => 'Tail buyer',
                    'received_at' => '2026-12-05T09:03:00.000000Z',
                ],
                'manual_or_book_id' => $bookId,
                'manual_or_number' => 104,
                'original_sold_at' => '2026-12-05T09:03:00.000000Z',
                'evidence' => $tailEv,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'duplicate_manual_or_reference');

        $slip103Ev = $this->storePngEvidence($this->chapterId, $this->financeId, 'booth_manual_or', $bookId, withInk: true);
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
        DutyGrant::where('chapter_id', $this->chapterId)->where('user_id', $this->cashierId)->update(['status' => 'revoked']);
        $this->asBrowserOfficer($this->cashierId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/sales", [
                'lines' => [['variant_id' => $this->variantId, 'quantity' => '1']],
                'payment' => [
                    'channel' => 'cash',
                    'amount_php' => '50.00',
                    'payer_name' => 'Revoked buyer',
                    'received_at' => '2026-12-05T08:10:00.000000Z',
                    'payment_account_id' => null,
                    'channel_transaction_reference' => null,
                ],
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'duty_denied');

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
        $inkBinding = $this->storePngEvidence($this->chapterId, $this->custodianId, 'booth_checkout_acknowledgment', $checkoutId, withInk: true);
        $this->asBrowserOfficer($this->custodianId, (string) Str::uuid())
            ->postJson("{$base}/booths/{$booth['id']}/checkouts/{$checkoutId}/acknowledgments", [
                'expected_version' => 1,
                'mode' => 'signed_paper_scan',
                'recipient_id' => $this->custodianId,
                'acknowledged_at' => '2026-12-05T02:00:00.000000Z',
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
            'opens_at' => '2026-12-05T02:00:00.000000Z',
            'closes_at' => '2026-12-05T09:00:00.000000Z',
            'custodian_id' => $this->custodianId,
            'cashier_id' => $this->cashierId,
            'prices' => [[
                'variant_id' => $this->variantId,
                'price_php' => '50.00',
                'source' => 'catalogue_price',
                'approval_reference' => 'PRICE-001',
            ]],
            'authorized_float_php' => '2000.00',
            'remittance_due_at' => '2026-12-05T12:00:00.000000Z',
        ], $overrides);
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

    private function storePngEvidence(string $chapterId, string $actorId, string $purpose, string $recordId, bool $withInk): array
    {
        $img = imagecreatetruecolor(64, 32);
        if ($withInk) {
            imageline($img, 4, 18, 50, 8, 0xFFFFFF);
        }
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        $sha = hash('sha256', $bytes);
        $evidenceId = (string) Str::uuid();
        $versionId = (string) Str::uuid();
        $blobId = (string) Str::uuid();
        $path = "uploads/{$actorId}/{$blobId}.png";
        Storage::disk('evidence')->put($path, $bytes);

        EvidenceRecord::create([
            'id' => $evidenceId,
            'chapter_id' => $chapterId,
            'evidence_type' => 'paper',
            'purpose' => $purpose,
            'record_id' => $recordId,
            'technical_state' => 'ready',
            'created_by' => $actorId,
        ]);
        EvidenceBlob::create([
            'id' => $blobId,
            'evidence_id' => $evidenceId,
            'version_id' => $versionId,
            'version' => 1,
            'position' => 1,
            'sha256_hash' => $sha,
            'mime_type' => 'image/png',
            'file_size' => strlen($bytes),
            'payload_path' => $path,
            'created_by' => $actorId,
        ]);

        return [
            'evidence_id' => $evidenceId,
            'version_id' => $versionId,
            'attachments' => [['attachment_id' => $blobId, 'sha256' => $sha]],
        ];
    }
}
