<?php

declare(strict_types=1);

namespace Tests\Feature\Stage4C;

use App\Models\ActionReceipt;
use App\Models\Adj;
use App\Models\AuditLog;
use App\Models\Booth;
use App\Models\BoothSale;
use App\Models\BoothSaleLine;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\CustomerRelease;
use App\Models\CustomerReleaseMovement;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\EvidenceBinding;
use App\Models\EvidenceBlob;
use App\Models\EvidenceRecord;
use App\Models\FinancialResolution;
use App\Models\FinancialResolutionObligation;
use App\Models\InventoryLot;
use App\Models\OpeningCount;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PaymentRefundAdjustment;
use App\Models\PolicyRecord;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Repf;
use App\Models\RepfLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Models\User;
use App\Models\VerifiedPaymentReference;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Notifications\DomainNotificationOutboxService;
use App\Services\Notifications\NotificationSubjectRead;
use App\Services\Shared\CanonicalJson;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\Feature\Concerns\ConnectsToNotificationGateway;
use Tests\Feature\Concerns\UploadsStage4Evidence;
use Tests\TestCase;

final class Stage4CAdjClaimsAndFinancialCloseoutTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use ConnectsToNotificationGateway;
    use RefreshDatabase { connectionsToTransact as private transactionalTestConnections; }
    use UploadsStage4Evidence;

    private const PASSWORD = 'Synthetic Stage 4C notification password';

    private bool $liveNotifications = false;

    private string $chapterId;

    private string $otherChapterId;

    private string $eventId;

    private string $stockroomLocationId;

    private string $boothLocationId;

    private string $unitId;

    private string $variantId;

    private string $higherVariantId;

    private string $salesOfficerId;

    private string $salesReviewerId;

    private string $inventoryId;

    private string $dispatchId;

    private string $financeId;

    private string $secondFinanceId;

    private string $headId;

    private string $reviewerId;

    private string $custodianId;

    private string $gcashAccountId;

    protected function setUp(): void
    {
        $this->liveNotifications = str_starts_with((string) $this->dataName(), 'live Reverb');
        if ($this->liveNotifications && ! getenv('NOTIFICATION_TEST_GATEWAY')) {
            $this->markTestSkipped('Requires isolated MySQL and the Reverb gateway.');
        }
        if ($this->liveNotifications) {
            RefreshDatabaseState::$migrated = false;
        }
        parent::setUp();
        if ($this->liveNotifications) {
            RefreshDatabaseState::$migrated = false;
            $this->useNotificationGateway();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.18.'.random_int(0, 255).'.'.random_int(0, 255)]);
        Storage::fake('evidence');
        $this->browserOrigin = 'https://stage4c.example.invalid';
        config(['app.url' => $this->browserOrigin]);
        app('url')->useOrigin($this->browserOrigin);
        app('url')->forceScheme('https');

        $this->chapterId = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'CEB', 'name' => 'YSP Cebu', 'status' => 'active'])->id;
        $this->otherChapterId = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'DVO', 'name' => 'YSP Davao', 'status' => 'active'])->id;

        $this->eventId = (string) Str::uuid();
        DB::table('chapter_events')->insert([
            'id' => $this->eventId,
            'chapter_id' => $this->chapterId,
            'code' => 'EVT-4C',
            'name' => 'Stage 4C Fair',
            'status' => 'active',
            'starts_at' => now('UTC')->subDays(2),
            'ends_at' => now('UTC')->addDays(2),
        ]);

        $this->stockroomLocationId = CatalogueLocation::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'STK-1', 'name' => 'Main Stockroom', 'kind' => 'stockroom', 'is_active' => true, 'state' => 'active'])->id;
        $this->boothLocationId = CatalogueLocation::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'BTH-1', 'name' => 'Booth 1', 'kind' => 'booth', 'is_active' => true, 'state' => 'active'])->id;
        $this->unitId = CatalogueUnit::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'PCS', 'name' => 'Piece', 'quantity_kind' => 'piece', 'quantity_scale' => 0, 'state' => 'active'])->id;
        $item = CatalogueItem::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'code' => 'MERCH', 'name' => 'YSP Merch', 'unit_id' => $this->unitId, 'state' => 'active']);
        $this->variantId = CatalogueVariant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'item_id' => $item->id, 'unit_id' => $this->unitId, 'code' => 'TEE-M', 'sku' => 'TEE-M', 'label' => 'Tee Medium', 'name' => 'Tee Medium', 'quantity_scale' => 0, 'state' => 'active'])->id;
        $this->higherVariantId = CatalogueVariant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'item_id' => $item->id, 'unit_id' => $this->unitId, 'code' => 'HOODIE-L', 'sku' => 'HOODIE-L', 'label' => 'Hoodie Large', 'name' => 'Hoodie Large', 'quantity_scale' => 0, 'state' => 'active'])->id;

        $this->salesOfficerId = $this->seedUser('sales@ysp.invalid', ['SALES_OFFICER']);
        $this->salesReviewerId = $this->seedUser('salesrev@ysp.invalid', ['SALES_REVIEWER']);
        $this->inventoryId = $this->seedUser('inv@ysp.invalid', ['INVENTORY']);
        $this->dispatchId = $this->seedUser('dispatch@ysp.invalid', ['DISPATCH']);
        $this->financeId = $this->seedUser('finance@ysp.invalid', ['FINANCE']);
        $this->secondFinanceId = $this->seedUser('finance2@ysp.invalid', ['FINANCE']);
        $this->headId = $this->seedUser('head@ysp.invalid', ['CHAPTER_HEAD']);
        $this->reviewerId = $this->seedUser('reviewer@ysp.invalid', ['INDEPENDENT_REVIEWER']);
        $this->custodianId = $this->seedUser('custodian@ysp.invalid', ['BOOTH_CUSTODIAN']);
        $this->gcashAccountId = (string) Str::uuid();

        $this->seedAllPolicies();
    }

    protected function connectionsToTransact(): array
    {
        return $this->liveNotifications ? [] : $this->transactionalTestConnections();
    }

    public function test_claim_sources_track1_vs_track2_separation_window_and_cumulative_cap(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $time = now('UTC')->subDays(2)->startOfSecond()->toImmutable();
        $t1 = $this->seedTrack1Source(qty: '2', unitPricePhp: '50.00', postedAt: $time);
        $t2 = $this->seedTrack2Sale(qty: '2', unitPricePhp: '50.00', soldAt: $time);
        $latest = $this->seedTrack2Sale(qty: '2', unitPricePhp: '50.00', soldAt: $time->copy()->addHour());
        $expiredT2 = $this->seedTrack2Sale(qty: '1', unitPricePhp: '50.00', soldAt: now('UTC')->subDays(20));

        // Unsigned / unposted Customer DR must NEVER appear in claim candidates or createAdj.
        $unsignedDr = CustomerRelease::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $t1['so']->id,
            'so_reference' => $t1['so']->so_reference, 'dr_reference' => 'CEBDR-2026-999999',
            'status' => 'prepared', 'buyer_snapshot' => ['id' => $t1['buyer']->id, 'display_name' => 'Buyer 1'],
            'dr_reference_policy_id' => (string) Str::uuid(), 'dr_reference_policy_version' => 1,
            'issuing_officer_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'],
            'recipient_name' => 'Buyer 1', 'recipient_relationship' => 'buyer', 'so_material_version' => 1,
            'material_json' => ['lines' => []], 'snapshot_json' => [], 'line_coverages_json' => [],
            'total_merchandise_value_php' => '50.00', 'created_by' => $this->dispatchId,
            'created_by_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'],
            'setup_blockers_json' => [],
        ]);

        $candRes = $this->asBrowserOfficer($this->salesOfficerId)->get("{$base}/candidates/claim-sources")->assertOk();
        $candidates = collect($candRes->json('data'));
        $t1Cand = $candidates->firstWhere('source_track', 'track1');
        $t2Cand = $candidates->where('source_track', 'track2')->firstWhere('booth_sale_id', $t2['sale']->id);
        $this->assertNotNull($t1Cand);
        $this->assertSame($t1['payment']->id, $t1Cand['official_receipt_id']);
        $this->assertSame($t1['dr']->id, $t1Cand['customer_dr_id']);
        $this->assertNotNull($t2Cand);
        $this->assertNull($t2Cand['customer_dr_reference']);
        $this->assertNull($candidates->firstWhere('customer_dr_id', $unsignedDr->id));

        $candidatePath = "{$base}/candidates/claim-sources";
        $tiedIds = [$t1['dr']->id, $t2['sale']->id];
        sort($tiedIds);
        $this->assertSame(
            [$latest['sale']->id, ...$tiedIds],
            $candidates->map(fn (array $row) => $row['customer_dr_id'] ?? $row['booth_sale_id'])->all(),
        );
        foreach (['tee-m', 'medium'] as $search) {
            $this->asBrowserOfficer($this->salesOfficerId)->get("{$candidatePath}?q={$search}")
                ->assertOk()->assertJsonCount(3, 'data');
        }
        $this->asBrowserOfficer($this->salesOfficerId)->get("{$candidatePath}?booth_id={$t2['booth']->id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.booth_sale_id', $t2['sale']->id);
        $this->asBrowserOfficer($this->salesOfficerId)->get("{$candidatePath}?buyer_id={$t1['buyer']->id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.customer_dr_id', $t1['dr']->id);
        foreach (['booth_id', 'buyer_id'] as $selector) {
            $this->asBrowserOfficer($this->salesOfficerId)->get("{$candidatePath}?{$selector}=invalid")
                ->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        }

        $ackId = $t1['dr']->acknowledgment_id;
        $signed = $t1['dr']->acknowledgment_json;
        $t1['dr']->update(['acknowledgment_json' => null]);
        $selectors = http_build_query(['purpose' => 'adj_claim_evidence', 'record_id' => $t1['payment']->id]);
        $this->asBrowserOfficer($this->salesOfficerId)->get("{$base}/candidates/evidence?{$selectors}")
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $t1['dr']->update(['acknowledgment_json' => $signed]);

        // Reject unsigned/unposted DR claim.
        $ev1 = $this->uploadAndPickPngEvidence($this->chapterId, $this->salesOfficerId, 'adj_claim_evidence', $t1['payment']->id, withInk: true);
        $this->uploadAndPickPngEvidence($this->chapterId, $this->salesOfficerId, 'adj_claim_evidence', $t1['payment']->id, withInk: true);
        $firstPage = "{$base}/candidates/evidence?{$selectors}&limit=1";
        $cursor = $this->asBrowserOfficer($this->salesOfficerId)->get($firstPage)->assertOk()
            ->assertJsonCount(1, 'data')->json('page.next_cursor');
        $this->assertNotNull($cursor);
        $nextPage = $firstPage.'&cursor='.rawurlencode($cursor);
        $this->asBrowserOfficer($this->salesOfficerId)->get($nextPage)->assertOk()->assertJsonCount(1, 'data');
        $t1['dr']->update(['acknowledgment_id' => null]);
        $this->asBrowserOfficer($this->salesOfficerId)->get($nextPage)->assertNotFound();
        $t1['dr']->update(['acknowledgment_id' => $ackId]);

        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs", [
            'adj_kind' => 'claim_return_refund',
            'source' => [
                'source_track' => 'track1',
                'official_receipt_id' => $t1['payment']->id,
                'customer_dr_id' => $unsignedDr->id,
                'signed_customer_dr_evidence_id' => $t1['signed_dr_ev_id'],
            ],
            'reason' => 'Unposted DR attempt.',
            'lines' => [['source_line_id' => $t1['line_id'], 'claimed_quantity' => '1']],
            'claim_evidence' => $ev1,
        ])->assertConflict()->assertJsonPath('error.code', 'invalid_transition');

        $claim = [
            'adj_kind' => 'claim_return_refund',
            'source' => [
                'source_track' => 'track1',
                'official_receipt_id' => $t1['payment']->id,
                'customer_dr_id' => $t1['dr']->id,
                'signed_customer_dr_evidence_id' => $t1['signed_dr_ev_id'],
            ],
            'reason' => 'Track 1 return.',
            'lines' => [['source_line_id' => $t1['line_id'], 'claimed_quantity' => '2']],
            'claim_evidence' => $ev1,
        ];
        $track1AdjId = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("{$base}/adjs", $claim)->assertCreated()
            ->assertJsonPath('data.buyer_balance_due_php', '0.00')
            ->assertJsonPath('data.refundable_php', '0.00')
            ->assertJsonPath('data.replacement_entitlement', [])->json('data.id');
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("{$base}/adjs", $claim)->assertConflict()->assertJsonPath('error.code', 'claim_quantity_exceeds_original');
        $claim['lines'][] = ['source_line_id' => $t1['so_line']->id, 'claimed_quantity' => '1'];
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("{$base}/adjs", $claim)->assertUnprocessable();
        $kinds = $this->asBrowserOfficer($this->headId)->get("{$base}/adjs/{$track1AdjId}/related")
            ->assertOk()->json('data.*.kind');
        $this->assertContains('official_receipt', $kinds);
        $this->assertContains('customer_dr', $kinds);
        $this->assertSame([], array_diff($kinds, ['official_receipt', 'customer_dr', 'evidence']));

        // Reject expired claim past return_window_days.
        $evExp = $this->uploadAndPickPngEvidence($this->chapterId, $this->salesOfficerId, 'adj_claim_evidence', $expiredT2['sale']->id, withInk: true);
        $expResp = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs", [
            'adj_kind' => 'claim_even_exchange',
            'source' => ['source_track' => 'track2', 'booth_id' => $expiredT2['booth']->id, 'booth_sale_id' => $expiredT2['sale']->id],
            'reason' => 'Past window.',
            'lines' => [['source_line_id' => $expiredT2['line']->id, 'claimed_quantity' => '1']],
            'claim_evidence' => $evExp,
        ]);
        $this->assertLockedNullConflict($expResp, 'Stage4Conflict', 'Stage4Conflict');
        $expResp->assertJsonPath('error.code', 'return_window_expired');

        // Claim 1 of 2 -> succeeds; second claim of 2 -> 409 claim_quantity_exceeds_original.
        $evT2 = $this->uploadAndPickPngEvidence($this->chapterId, $this->salesOfficerId, 'adj_claim_evidence', $t2['sale']->id, withInk: true);
        $first = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs", [
            'adj_kind' => 'claim_even_exchange',
            'source' => ['source_track' => 'track2', 'booth_id' => $t2['booth']->id, 'booth_sale_id' => $t2['sale']->id],
            'reason' => 'Claim 1 of 2.',
            'lines' => [['source_line_id' => $t2['line']->id, 'claimed_quantity' => '1']],
            'claim_evidence' => $evT2,
        ])->assertCreated();
        $firstId = $first->json('data.id');

        $over = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs", [
            'adj_kind' => 'claim_even_exchange',
            'source' => ['source_track' => 'track2', 'booth_id' => $t2['booth']->id, 'booth_sale_id' => $t2['sale']->id],
            'reason' => 'Over limit.',
            'lines' => [['source_line_id' => $t2['line']->id, 'claimed_quantity' => '2']],
            'claim_evidence' => $evT2,
        ]);
        $this->assertLockedNullConflict($over, 'Stage4Conflict', 'Stage4Conflict');
        $over->assertJsonPath('error.code', 'claim_quantity_exceeds_original');

        // Canceling first draft frees the quota so 2 units can now be claimed.
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$firstId}/cancel", ['expected_version' => 1, 'reason' => 'Free quota.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled');

        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs", [
            'adj_kind' => 'claim_even_exchange',
            'source' => ['source_track' => 'track2', 'booth_id' => $t2['booth']->id, 'booth_sale_id' => $t2['sale']->id],
            'reason' => 'Claim all 2 after cancel.',
            'lines' => [['source_line_id' => $t2['line']->id, 'claimed_quantity' => '2']],
            'claim_evidence' => $evT2,
        ])->assertCreated();
    }

    public function test_ordinary_exchange_without_dual_approval_inspection_and_canvas_handover(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $t2 = $this->seedTrack2Sale(qty: '1', unitPricePhp: '50.00', soldAt: now('UTC')->subHours(3));
        $repLot = $this->seedStockroomLot($this->variantId, '5', '50.00');
        $evClaim = $this->uploadAndPickPngEvidence($this->chapterId, $this->salesOfficerId, 'adj_claim_evidence', $t2['sale']->id, withInk: true);

        $create = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs", [
            'adj_kind' => 'claim_even_exchange',
            'source' => ['source_track' => 'track2', 'booth_id' => $t2['booth']->id, 'booth_sale_id' => $t2['sale']->id],
            'reason' => 'Size exchange.',
            'lines' => [['source_line_id' => $t2['line']->id, 'claimed_quantity' => '1']],
            'claim_evidence' => $evClaim,
        ])->assertCreated();
        $adjId = $create->json('data.id');

        $submit = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$adjId}/submit", ['expected_version' => 1])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_inspection');
        $ref = $submit->json('data.reference_number');
        $this->assertStringStartsWith('CEBADJ-', $ref);

        // Bad split sum rejected.
        $inspMat = ['adj_id' => $adjId, 'material_version' => 1, 'lines' => [[
            'source_line_id' => $t2['line']->id,
            'resalable_quantity' => '1', 'unsalable_nondefective_quantity' => '0', 'defective_quantity' => '0',
        ]]];
        $inspEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->inventoryId, 'adj_inspection_evidence', $adjId, withInk: true);
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/inspection", [
            'expected_version' => 2,
            'lines' => [['source_line_id' => $t2['line']->id, 'resalable_quantity' => '1', 'unsalable_nondefective_quantity' => '1', 'defective_quantity' => '0']],
            'evidence' => ['snapshot' => ['target' => ['purpose' => 'adj_inspection_evidence', 'record_id' => $adjId], 'material_version' => 1, 'sha256' => CanonicalJson::sha256($inspMat)], 'bytes' => $inspEv],
        ])->assertStatus(422);

        // Valid inspection -> single ordinary_claim slot only (no universal dual approval).
        $insp = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/inspection", [
            'expected_version' => 2,
            'lines' => $inspMat['lines'],
            'evidence' => ['snapshot' => ['target' => ['purpose' => 'adj_inspection_evidence', 'record_id' => $adjId], 'material_version' => 1, 'sha256' => CanonicalJson::sha256($inspMat)], 'bytes' => $inspEv],
        ])->assertOk()
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.approval_route.required_slots', ['ordinary_claim'])
            ->assertJsonPath('data.approval_route.slot_authority.0.approved_alternate_permitted', false);

        // Preparer blocked with 403 independence_required.
        DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $this->salesOfficerId, 'duty_code' => 'SALES_REVIEWER', 'status' => 'active', 'is_alternate' => false, 'valid_from' => now('UTC')->subDay()]);
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$adjId}/approvals", ['expected_version' => 3, 'slot' => 'ordinary_claim', 'reason' => 'Self approve.'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'independence_required');

        // Single eligible actor moves pending_approval -> approved.
        $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$adjId}/approvals", ['expected_version' => 3, 'slot' => 'ordinary_claim', 'reason' => 'Verified exchange.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.replacement_entitlement.0.quantity', '1');

        // Post -> credits resalable to STOCKROOM USABLE (5 -> 5 + 1 new lot = 6 total), zero replacement deduction yet.
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$adjId}/post", ['expected_version' => 4])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted_pending_followup')
            ->assertJsonPath('data.followups.replacement_pending', true);
        $this->assertSame('5.000000', (string) $repLot->fresh()->quantity_on_hand);

        // Prepare, match (reject blank ink first), and post replacement handover.
        $recipientId = (string) Str::uuid();
        $prepare = [
            'expected_version' => 5,
            'recipient_id' => (string) Str::uuid(),
            'lines' => [[
                'source_line_id' => $t2['line']->id,
                'variant_id' => $this->variantId,
                'stock_lot_id' => $repLot->id,
                'basis_segment_id' => $repLot->basis_segment_id,
                'offset_quantity' => '0',
                'quantity' => '1',
                'unit_value_php' => '50.00',
            ]],
        ];
        $preparePath = "{$base}/adjs/{$adjId}/replacement-handover/prepare";
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($preparePath, $prepare)
            ->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $t2['sale']->update(['payment_json' => [...$t2['sale']->payment_json, 'buyer_id' => $recipientId]]);
        $prepare['recipient_id'] = $recipientId;
        $prepare['lines'][0]['offset_quantity'] = '5';
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($preparePath, $prepare)
            ->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $prepare['lines'][0]['offset_quantity'] = '2';
        $restriction = [
            'state' => 'bounded', 'allowed_uses' => ['internal_use'],
            'event_ids' => [], 'requesting_unit_ids' => [],
            'effective_from' => null, 'effective_until' => null,
            'interpretation_id' => null, 'source_condition_reference' => 'Donation for internal use.',
        ];
        $repLot->update(['restrictions_json' => $restriction]);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($preparePath, $prepare)
            ->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $repLot->update(['restrictions_json' => null]);
        $prep = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($preparePath, $prepare)->assertOk();
        $handoverId = $prep->json('data.replacement_handover.id');
        $snapshot = $prep->json('data.replacement_handover.snapshot');

        $blankSig = $this->uploadAndPickPngEvidence($this->chapterId, $this->dispatchId, 'adj_replacement_acknowledgment', $handoverId, withInk: false);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/replacement-handover/acknowledgments", [
            'expected_version' => 6,
            'mode' => 'canvas_signature',
            'recipient_id' => $recipientId,
            'acknowledged_at' => $this->utc(now('UTC')),
            'snapshot' => $snapshot,
            'bytes' => $blankSig,
            'handover_id' => $handoverId,
        ])->assertConflict()->assertJsonPath('error.code', 'evidence_invalid');

        $inkSig = $this->uploadAndPickPngEvidence($this->chapterId, $this->dispatchId, 'adj_replacement_acknowledgment', $handoverId, withInk: true);
        $matched = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/replacement-handover/acknowledgments", [
            'expected_version' => 6,
            'mode' => 'canvas_signature',
            'recipient_id' => $recipientId,
            'acknowledged_at' => $this->utc(now('UTC')),
            'snapshot' => $snapshot,
            'bytes' => $inkSig,
            'handover_id' => $handoverId,
        ])->assertOk();
        $ackId = $matched->json('data.replacement_handover.acknowledgment.acknowledgment_id');

        $postPath = "{$base}/adjs/{$adjId}/replacement-handover/post";
        $post = ['expected_version' => 7, 'handover_id' => $handoverId, 'acknowledgment_id' => $ackId];
        $segments = $repLot->segments;
        $repLot->update(['segments' => [[
            'basis_segment_id' => $repLot->basis_segment_id, 'offset_quantity' => '3', 'quantity' => '2',
        ]]]);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($postPath, $post)
            ->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $repLot->update(['segments' => [[
            'basis_segment_id' => $repLot->basis_segment_id, 'offset_quantity' => '0', 'quantity' => '5',
            'restrictions' => $restriction,
        ]]]);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($postPath, $post)
            ->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $repLot->update(['segments' => $segments]);

        $buyerPayment = $t2['sale']->payment_json;
        $t2['sale']->update(['payment_json' => array_diff_key($buyerPayment, ['buyer_id' => true])]);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($postPath, $post)
            ->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $t2['sale']->update(['payment_json' => $buyerPayment]);
        $boothEvents = DomainNotificationOutbox::where('event_name', 'stage4.booth.changed.v1')->where('resource_id', $t2['booth']->id);
        $priorBoothEvents = $boothEvents->count();
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson($postPath, $post)->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.followups.replacement_pending', false);
        $this->assertSame($priorBoothEvents + 1, $boothEvents->count());
        $this->assertSame('4.000000', (string) $repLot->fresh()->quantity_on_hand);
        $stockView = app(StockViewQueryService::class);
        $consumed = $stockView->getConsumedIntervalsForLot($repLot->fresh());
        $this->assertSame([['offset' => '2', 'quantity' => '1']], $consumed['consumed_intervals']);
        $repLot->update(['quantity_on_hand' => '1']);
        $availability = $stockView->getLotAvailability($repLot->fresh(), now('UTC'), 'sale');
        $this->assertSame('1.000000', $availability['eligible_free_quantity']);
    }

    public function test_defective_quarantine_disposition_and_later_found_stockroom_variance(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $t1 = $this->seedTrack1Source(qty: '1', unitPricePhp: '50.00', postedAt: now('UTC')->subHours(2));
        $repLot = $this->seedStockroomLot($this->variantId, '3', '50.00');
        $evClaim = $this->uploadAndPickPngEvidence($this->chapterId, $this->salesOfficerId, 'adj_claim_evidence', $t1['payment']->id, withInk: true);

        $adjId = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs", [
            'adj_kind' => 'claim_defective_replacement',
            'source' => [
                'source_track' => 'track1',
                'official_receipt_id' => $t1['payment']->id,
                'customer_dr_id' => $t1['dr']->id,
                'signed_customer_dr_evidence_id' => $t1['signed_dr_ev_id'],
            ],
            'reason' => 'Defective stitching.',
            'lines' => [['source_line_id' => $t1['line_id'], 'claimed_quantity' => '1']],
            'claim_evidence' => $evClaim,
        ])->assertCreated()->json('data.id');

        $record = EvidenceRecord::findOrFail($evClaim['evidence_id']);
        $record->update(['technical_state' => 'invalid']);
        $signed = $t1['dr']->acknowledgment_json;
        $t1['dr']->update(['acknowledgment_json' => null]);
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/submit", ['expected_version' => 1])
            ->assertConflict()->assertJsonPath('error.code', 'evidence_mismatch');
        $t1['dr']->update(['acknowledgment_json' => $signed]);

        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/submit", ['expected_version' => 1])
            ->assertConflict()->assertJsonPath('error.code', 'evidence_invalid');
        $record->update(['technical_state' => 'ready']);

        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/submit", ['expected_version' => 1])->assertOk();
        $inspMat = ['adj_id' => $adjId, 'material_version' => 1, 'lines' => [[
            'source_line_id' => $t1['line_id'],
            'resalable_quantity' => '0', 'unsalable_nondefective_quantity' => '0', 'defective_quantity' => '1',
        ]]];
        $inspEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->inventoryId, 'adj_inspection_evidence', $adjId, withInk: true);
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/inspection", [
            'expected_version' => 2,
            'lines' => $inspMat['lines'],
            'evidence' => ['snapshot' => ['target' => ['purpose' => 'adj_inspection_evidence', 'record_id' => $adjId], 'material_version' => 1, 'sha256' => CanonicalJson::sha256($inspMat)], 'bytes' => $inspEv],
        ])->assertOk();
        $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/approvals", ['expected_version' => 3, 'slot' => 'ordinary_claim', 'reason' => 'Confirmed defect.'])->assertOk();
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/post", ['expected_version' => 4])->assertOk()
            ->assertJsonPath('data.followups.quarantine_pending', true)
            ->assertJsonPath('data.followups.replacement_pending', true)
            ->assertJsonPath('data.followups.supplier_pending', true);

        // Hold blocks replacement prepare with 409 stock_held.
        $hold = StockHold::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'reason_code' => 'audit', 'reason' => 'Audit hold', 'status' => 'active', 'placed_by_user_id' => $this->inventoryId, 'placed_at' => now('UTC'), 'version' => 1, 'material_version' => 1]);
        StockHoldRange::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'hold_id' => $hold->id, 'lot_id' => $repLot->id, 'basis_segment_id' => $repLot->basis_segment_id, 'offset_quantity' => '0', 'quantity' => '3']);
        $recipientId = $t1['buyer']->id;
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/replacement-handover/prepare", [
            'expected_version' => 5,
            'recipient_id' => $recipientId,
            'lines' => [['source_line_id' => $t1['line_id'], 'variant_id' => $this->variantId, 'stock_lot_id' => $repLot->id, 'basis_segment_id' => $repLot->basis_segment_id, 'offset_quantity' => '0', 'quantity' => '1', 'unit_value_php' => '50.00']],
        ])->assertConflict()->assertJsonPath('error.code', 'stock_held');
        StockHoldRange::where('hold_id', $hold->id)->delete();
        $hold->update(['status' => 'cleared']);

        // Replacement handover with signed_paper_scan.
        $prep = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/replacement-handover/prepare", [
            'expected_version' => 5,
            'recipient_id' => $recipientId,
            'lines' => [['source_line_id' => $t1['line_id'], 'variant_id' => $this->variantId, 'stock_lot_id' => $repLot->id, 'basis_segment_id' => $repLot->basis_segment_id, 'offset_quantity' => '0', 'quantity' => '1', 'unit_value_php' => '50.00']],
        ])->assertOk();
        $hId = $prep->json('data.replacement_handover.id');
        $scanEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->dispatchId, 'adj_replacement_acknowledgment', $hId, withInk: true);
        $match = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/replacement-handover/acknowledgments", [
            'expected_version' => 6, 'mode' => 'signed_paper_scan', 'recipient_id' => $recipientId,
            'acknowledged_at' => $this->utc(now('UTC')), 'snapshot' => $prep->json('data.replacement_handover.snapshot'), 'bytes' => $scanEv, 'handover_id' => $hId,
        ])->assertOk();
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/replacement-handover/post", [
            'expected_version' => 7, 'handover_id' => $hId, 'acknowledgment_id' => $match->json('data.replacement_handover.acknowledgment.acknowledgment_id'),
        ])->assertOk();

        $qLot = InventoryLot::where('chapter_id', $this->chapterId)->where('source_id', $adjId)->where('condition', 'QUARANTINE')->firstOrFail();
        $followups = "{$base}/supplier-followups";
        $followupId = $this->asBrowserOfficer($this->headId, (string) Str::uuid())->postJson($followups, [
            'kind' => 'defective_return_claim', 'adj_id' => $adjId, 'quarantine_lot_id' => $qLot->id,
            'obligation_id' => null, 'repf_id' => null, 'po_id' => null, 'reason' => 'Supplier replacement agreed',
        ])->assertCreated()->json('data.id');
        $alert = "{$base}/alerts?alert_type=supplier_followup_pending";
        $this->asBrowserOfficer($this->headId)->get($alert)->assertOk()->assertJsonPath('data.0.record_id', $followupId);
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())->postJson("{$followups}/{$followupId}/contact", [
            'expected_version' => 1, 'status' => 'supplier_contacted', 'notes' => 'Called supplier',
        ])->assertOk();
        $proof = $this->uploadAndPickPngEvidence($this->chapterId, $this->headId, 'supplier_followup_evidence', $followupId, withInk: true);
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())->postJson("{$followups}/{$followupId}/resolve", [
            'expected_version' => 2, 'disposition' => 'approved_write_off', 'rm_id' => null,
            'supplier_followup_evidence' => $proof, 'reason' => 'Supplier follow-up complete',
        ])->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->asBrowserOfficer($this->headId)->get($alert)->assertOk()->assertJsonCount(0, 'data');
        $this->asBrowserOfficer($this->headId)->get("{$base}/adjs/{$adjId}")
            ->assertOk()->assertJsonPath('data.followups.supplier_pending', false)
            ->assertJsonPath('data.status', 'posted_pending_followup');
        $today = now('Asia/Manila')->format('Y-m-d');
        $period = "date_from={$today}&date_to={$today}";
        $this->asBrowserOfficer($this->headId)->get("{$base}/reports/control?{$period}")
            ->assertOk()->assertJsonPath('supplier_followups.0.id', $followupId);
        $this->asBrowserOfficer($this->headId)->get("{$base}/reports/control/print?{$period}")
            ->assertOk()->assertSee($followupId)->assertDontSee('/evidence/');

        $qMat = ['adj_id' => $adjId, 'material_version' => 1, 'stock_lot_id' => $qLot->id, 'quantity' => '1', 'disposition' => 'returned_to_supplier', 'reason' => 'Signed supplier return.'];
        $qEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->financeId, 'adj_quarantine_disposition', $adjId, withInk: true);
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/quarantine-dispositions", [
            'expected_version' => 9, 'stock_lot_id' => $qLot->id, 'quantity' => '1', 'disposition' => 'returned_to_supplier', 'reason' => 'Signed supplier return.',
            'evidence' => ['snapshot' => ['target' => ['purpose' => 'adj_quarantine_disposition', 'record_id' => $adjId], 'material_version' => 1, 'sha256' => CanonicalJson::sha256($qMat)], 'bytes' => $qEv],
        ])->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.followups.quarantine_pending', false)
            ->assertJsonPath('data.followups.supplier_pending', false);

        // Later-found stockroom count variance does not mutate locked opening IPC.
        $ipc = OpeningCount::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'ipc_number' => 'CEB-IPC-2026-0001',
            'status' => 'POSTED', 'revision' => 1, 'material_version' => 1, 'created_by' => $this->inventoryId,
            'authorized_at' => now('UTC')->subDays(5), 'material_json' => ['lines' => []], 'counts_json' => [],
        ]);
        $varLineId = (string) Str::uuid();
        $varAdjId = $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())->postJson("{$base}/adjs", [
            'adj_kind' => 'stockroom_count_variance',
            'source' => ['count_kind' => 'later_found_after_opening_ipc', 'count_record_id' => (string) Str::uuid(), 'opening_ipc_id' => $ipc->id],
            'reason' => 'Found 2 extra shirts behind cabinet.',
            'lines' => [['source_line_id' => $varLineId, 'variant_id' => $this->variantId, 'stock_lot_id' => $repLot->id, 'expected_quantity' => '2', 'counted_quantity' => '4']],
        ])->assertCreated()->json('data.id');

        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())->postJson("{$base}/adjs/{$varAdjId}/submit", ['expected_version' => 1])->assertOk();
        $recMat = ['adj_id' => $varAdjId, 'material_version' => 1, 'lines' => [['source_line_id' => $varLineId, 'recounted_quantity' => '4']]];
        $recEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->reviewerId, 'adj_variance_count_sheet', $varAdjId, withInk: true);
        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())->postJson("{$base}/adjs/{$varAdjId}/recount", [
            'expected_version' => 2, 'lines' => $recMat['lines'],
            'evidence' => ['snapshot' => ['target' => ['purpose' => 'adj_variance_count_sheet', 'record_id' => $varAdjId], 'material_version' => 1, 'sha256' => CanonicalJson::sha256($recMat)], 'bytes' => $recEv],
        ])->assertOk();
        $overlap = $this->seedUser('overlap@ysp.invalid', ['CHAPTER_HEAD', 'FINANCE']);
        $this->asBrowserOfficer($overlap, (string) Str::uuid())->postJson("{$base}/adjs/{$varAdjId}/approvals", ['expected_version' => 3, 'slot' => 'chapter_head', 'reason' => 'Head approved.'])->assertOk();
        $this->asBrowserOfficer($overlap, (string) Str::uuid())->postJson("{$base}/adjs/{$varAdjId}/approvals", ['expected_version' => 4, 'slot' => 'finance', 'reason' => 'Finance approved.'])
            ->assertOk()->assertJsonPath('data.status', 'pending_second_approval');
        $this->asBrowserOfficer($this->reviewerId, (string) Str::uuid())->postJson("{$base}/adjs/{$varAdjId}/approvals", ['expected_version' => 5, 'slot' => 'independent_co_approver', 'reason' => 'Independent approval.'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$varAdjId}/post", ['expected_version' => 6])->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->assertSame('4.000000', (string) $repLot->fresh()->quantity_on_hand); // 3 - 1 + 2 = 4
        $this->assertSame(1, (int) $ipc->fresh()->revision);
    }

    public function test_refund_approval_vs_execution_booth_cash_credit_reapplication_and_finance_report(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $t2 = $this->seedTrack2Sale(qty: '1', unitPricePhp: '500.00', soldAt: now('UTC')->subHours(2), boothStatus: 'closing_in_progress');
        $evClaim = $this->uploadAndPickPngEvidence($this->chapterId, $this->salesOfficerId, 'adj_claim_evidence', $t2['sale']->id, withInk: true);

        $adjId = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs", [
            'adj_kind' => 'claim_return_refund',
            'source' => ['source_track' => 'track2', 'booth_id' => $t2['booth']->id, 'booth_sale_id' => $t2['sale']->id],
            'reason' => 'Buyer returned kit.',
            'lines' => [['source_line_id' => $t2['line']->id, 'claimed_quantity' => '1']],
            'claim_evidence' => $evClaim,
        ])->assertCreated()->json('data.id');
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/submit", ['expected_version' => 1])->assertOk();
        $inspMat = ['adj_id' => $adjId, 'material_version' => 1, 'lines' => [['source_line_id' => $t2['line']->id, 'resalable_quantity' => '1', 'unsalable_nondefective_quantity' => '0', 'defective_quantity' => '0']]];
        $inspEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->inventoryId, 'adj_inspection_evidence', $adjId, withInk: true);
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/inspection", [
            'expected_version' => 2, 'lines' => $inspMat['lines'],
            'evidence' => ['snapshot' => ['target' => ['purpose' => 'adj_inspection_evidence', 'record_id' => $adjId], 'material_version' => 1, 'sha256' => CanonicalJson::sha256($inspMat)], 'bytes' => $inspEv],
        ])->assertOk();
        $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/approvals", ['expected_version' => 3, 'slot' => 'ordinary_claim', 'reason' => 'Operational OK.'])->assertOk();
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/approvals", ['expected_version' => 4, 'slot' => 'claim_finance', 'reason' => 'Finance OK.'])->assertOk()
            ->assertJsonPath('data.refundable_php', '500.00');
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/post", ['expected_version' => 5])->assertOk();

        // Create and independently approve refund (approval does NOT execute or reduce booth cash due).
        $resId = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/financial-resolutions", [
            'source_kind' => 'adj', 'adj_id' => $adjId, 'obligation_id' => null,
            'resolution_mode' => 'refund_disbursement', 'amount_php' => '500.00', 'reason' => 'Refund PHP 500.',
        ])->assertCreated()->json('data.id');

        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/financial-resolutions/{$resId}/approve", ['expected_version' => 1])
            ->assertStatus(403)->assertJsonPath('error.code', 'independence_required');

        $this->asBrowserOfficer($this->secondFinanceId, (string) Str::uuid())
            ->postJson("{$base}/financial-resolutions/{$resId}/approve", ['expected_version' => 1])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved_pending_execution')
            ->assertJsonPath('data.refund', null);

        $today = now('Asia/Manila')->format('Y-m-d');
        $this->asBrowserOfficer($this->financeId)
            ->get("{$base}/reports/finance?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('booth_reconciliation_deferred_to_stage4', false)
            ->assertJsonPath('booth_executed_refunds_php', '0.00');

        $financeReader = $this->seedUser('finance-observer@ysp.invalid', ['FINANCE']);
        $alert = "{$base}/alerts?alert_type=refund_approved_pending_execution";
        $this->asBrowserOfficer($financeReader)->get($alert)->assertOk()->assertJsonPath('data.0.record_id', $resId);

        // Missing proof -> 409 evidence_missing.
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/financial-resolutions/{$resId}/execute", [
            'expected_version' => 2, 'disbursement_source' => 'booth_cash', 'disbursement_channel' => 'cash',
            'booth_id' => $t2['booth']->id, 'disbursed_at' => $this->utc(now('UTC')),
        ])->assertConflict()->assertJsonPath('error.code', 'evidence_missing');

        $proof = $this->uploadAndPickPngEvidence($this->chapterId, $this->financeId, 'refund_execution_proof', $resId, withInk: true);
        $refund = [
            'expected_version' => 2, 'disbursement_source' => 'booth_cash', 'disbursement_channel' => 'cash',
            'booth_id' => $t2['booth']->id, 'disbursed_at' => $this->utc(now('UTC')), 'refund_execution_proof' => $proof,
        ];
        $execute = fn () => $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/financial-resolutions/{$resId}/execute", $refund);
        $policy = PolicyRecord::where('policy_code', 'adj_financial_policy')->firstOrFail();
        $rules = $policy->rules_json;
        $audit = AuditLog::where('entity_id', $policy->id)->sole();
        $setRules = function (array $rules) use ($policy, $audit): void {
            $policy->update(['rules_json' => $rules]);
            $audit->update(['details' => ['value_sha256' => CanonicalJson::sha256($rules)] + $audit->details]);
        };
        foreach ([
            ['allowed_refund_disbursement_sources' => ['chapter_treasury']],
            ['max_booth_cash_refund_php' => '499.00'],
        ] as $overrides) {
            $setRules($overrides + $rules);
            $execute()->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        }
        $setRules($rules);
        $t2['booth']->update(['status' => 'closed']);
        $execute()->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $t2['booth']->update(['status' => 'closing_in_progress']);
        $t2['sale']->update(['total_php' => '499.00']);
        $execute()->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $t2['sale']->update(['total_php' => '500.00']);
        $this->assertSame(0, PaymentRefundAdjustment::where('financial_resolution_id', $resId)->count());

        $oldBlob = EvidenceBlob::findOrFail($proof['attachments'][0]['attachment_id']);
        $disk = Storage::disk('evidence');
        $bytes = $disk->get($oldBlob->payload_path);
        $replacement = $this->sendRawMultipartPaper(
            "{$base}/evidence/{$proof['evidence_id']}/versions",
            $this->financeId,
            (string) Str::uuid(),
            ['expected_version' => '1', 'reason' => 'Corrected disbursement scan'],
            [['filename' => 'corrected.png', 'media_type' => 'image/png', 'bytes' => $bytes]],
        )->assertCreated()->json('data');
        $candidates = "{$base}/candidates/evidence?purpose=refund_execution_proof&record_id={$resId}";
        $this->asBrowserOfficer($this->financeId)->get($candidates.'&q='.$proof['version_id'])
            ->assertOk()->assertJsonCount(0, 'data');
        $execute()->assertConflict()->assertJsonPath('error.code', 'evidence_mismatch');
        $proof = [
            'evidence_id' => $replacement['evidence_id'],
            'version_id' => $replacement['version_id'],
            'attachments' => [['attachment_id' => $replacement['attachments'][0]['attachment_id'], 'sha256' => hash('sha256', $bytes)]],
        ];
        $refund['refund_execution_proof'] = $proof;
        $execute = fn () => $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/financial-resolutions/{$resId}/execute", $refund);
        $blob = EvidenceBlob::findOrFail($proof['attachments'][0]['attachment_id']);
        $disk->put($blob->payload_path, 'unusable evidence');
        $this->asBrowserOfficer($this->financeId)->get($candidates)->assertOk()->assertJsonCount(0, 'data');
        $execute()->assertConflict()->assertJsonPath('error.code', 'evidence_invalid');
        $disk->put($blob->payload_path, $bytes);

        $exec = $execute()->assertOk()->assertJsonPath('data.status', 'executed');
        $this->asBrowserOfficer($financeReader)->get($alert)->assertOk()->assertJsonCount(0, 'data');
        $material = FinancialResolution::findOrFail($resId)->refund_json['material'];
        $binding = EvidenceBinding::where('source_type', 'refund_execution_proof')->where('source_id', $resId)->sole();
        $this->assertSame(CanonicalJson::sha256($material), $binding->item_fingerprint);
        $this->assertStringStartsWith('CEBRFND-', $exec->json('data.refund.refund_reference'));
        $this->assertSame('resolved', Adj::findOrFail($adjId)->status);

        $this->asBrowserOfficer($this->financeId)->get("{$base}/reports/finance?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonPath('booth_executed_refunds_php', '500.00');
        $this->asBrowserOfficer($this->financeId)->get("{$base}/reports/finance/print?date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee($exec->json('data.refund.refund_reference'));

        // Credit reapplication on Stage 3 obligation (zero second OR created).
        $t1 = $this->seedTrack1Source(qty: '1', unitPricePhp: '250.00', postedAt: now('UTC')->subHours(2), withUnconsumedCredit: '250.00');
        $targetSo = SalesOrder::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_reference' => 'CEBSO-2026-8888',
            'so_number' => 'CEBSO-2026-8888', 'buyer_id' => $t1['buyer']->id,
            'buyer_snapshot' => ['id' => $t1['buyer']->id, 'display_name' => 'Buyer 1'],
            'status' => 'approved', 'version' => 1, 'material_version' => 1, 'prepared_by' => $this->salesOfficerId,
        ]);
        SalesOrderLine::create([
            'id' => (string) Str::uuid(), 'so_id' => $targetSo->id, 'line_number' => 1,
            'variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'ordered_quantity' => '1',
            'effective_unit_price_php' => '250.00', 'line_net_php' => '250.00', 'demand_state' => 'ready_to_reserve',
        ]);
        $ob = FinancialResolutionObligation::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $t1['so']->id,
            'kind' => 'excess_credit_balance', 'amount_php' => '250.00', 'or_ids' => [$t1['payment']->id],
            'status' => 'pending_stage4_resolution', 'blocks_so_closure' => true, 'reason' => 'Excess credit', 'created_at' => now('UTC'),
        ]);
        $crId = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/financial-resolutions", [
            'source_kind' => 'financial_obligation', 'adj_id' => null, 'obligation_id' => $ob->id,
            'resolution_mode' => 'credit_reapplication', 'amount_php' => '250.00', 'reason' => 'Apply to new SO.',
        ])->assertCreated()->json('data.id');
        $this->asBrowserOfficer($this->secondFinanceId, (string) Str::uuid())->postJson("{$base}/financial-resolutions/{$crId}/approve", ['expected_version' => 1])->assertOk();
        $beforePayments = Payment::where('chapter_id', $this->chapterId)->count();
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/financial-resolutions/{$crId}/execute", [
            'expected_version' => 2, 'target_so_id' => $targetSo->id,
        ])->assertOk()->assertJsonPath('data.status', 'executed')->assertJsonPath('data.credit.target_so_id', $targetSo->id);
        $this->assertSame($beforePayments, Payment::where('chapter_id', $this->chapterId)->count());
        $this->assertSame('resolved', $ob->fresh()->status);
    }

    public function test_unequal_exchange_additional_payment_gate_and_duplicate_gcash_ref(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $t1 = $this->seedTrack1Source(qty: '1', unitPricePhp: '50.00', postedAt: now('UTC')->subHours(2));
        $hoodieLot = $this->seedStockroomLot($this->higherVariantId, '2', '60.00');
        $evClaim = $this->uploadAndPickPngEvidence($this->chapterId, $this->salesOfficerId, 'adj_claim_evidence', $t1['payment']->id, withInk: true);

        $adjId = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs", [
            'adj_kind' => 'claim_unequal_exchange',
            'source' => ['source_track' => 'track1', 'official_receipt_id' => $t1['payment']->id, 'customer_dr_id' => $t1['dr']->id, 'signed_customer_dr_evidence_id' => $t1['signed_dr_ev_id']],
            'reason' => 'Upgrade to hoodie.',
            'lines' => [['source_line_id' => $t1['line_id'], 'claimed_quantity' => '1']],
            'claim_evidence' => $evClaim,
        ])->assertCreated()->json('data.id');
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/submit", ['expected_version' => 1])->assertOk();
        $inspMat = ['adj_id' => $adjId, 'material_version' => 1, 'lines' => [['source_line_id' => $t1['line_id'], 'resalable_quantity' => '1', 'unsalable_nondefective_quantity' => '0', 'defective_quantity' => '0']]];
        $inspEv = $this->uploadAndPickPngEvidence($this->chapterId, $this->inventoryId, 'adj_inspection_evidence', $adjId, withInk: true);
        $this->asBrowserOfficer($this->inventoryId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/inspection", [
            'expected_version' => 2, 'lines' => $inspMat['lines'],
            'evidence' => ['snapshot' => ['target' => ['purpose' => 'adj_inspection_evidence', 'record_id' => $adjId], 'material_version' => 1, 'sha256' => CanonicalJson::sha256($inspMat)], 'bytes' => $inspEv],
        ])->assertOk();
        $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/approvals", ['expected_version' => 3, 'slot' => 'ordinary_claim', 'reason' => 'Op OK.'])->assertOk();
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/approvals", ['expected_version' => 4, 'slot' => 'claim_finance', 'reason' => 'Fin OK.'])->assertOk();
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/post", ['expected_version' => 5])->assertOk();

        $refund = [
            'source_kind' => 'adj', 'adj_id' => $adjId, 'obligation_id' => null,
            'resolution_mode' => 'refund_disbursement', 'reason' => 'Refund against the returned item.',
        ];
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/financial-resolutions", $refund + ['amount_php' => '50.01'])
            ->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $key = (string) Str::uuid();
        $rejectedId = $this->asBrowserOfficer($this->financeId, $key)->postJson("{$base}/financial-resolutions", $refund + ['amount_php' => '50.00'])
            ->assertCreated()->json('data.id');
        $this->asBrowserOfficer($this->secondFinanceId, (string) Str::uuid())
            ->postJson("{$base}/financial-resolutions/{$rejectedId}/reject", ['expected_version' => 1, 'reason' => 'Check the requested exchange first.'])
            ->assertOk()->assertJsonPath('data.rejection_reason', 'Check the requested exchange first.');
        $this->assertSame(0, PaymentRefundAdjustment::where('financial_resolution_id', $rejectedId)->count());
        $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/financial-resolutions", $refund + ['amount_php' => '50.00'])
            ->assertCreated();
        $byKey = "{$base}/finance-operations/by-key?operation_name=createFinancialResolution&action_key={$key}";
        $operationId = $this->asBrowserOfficer($this->financeId)->get($byKey)->assertOk()
            ->assertJsonPath('data.resource_id', $rejectedId)->json('data.operation_id');
        $byId = "{$base}/finance-operations/{$operationId}";
        $this->asBrowserOfficer($this->financeId)->get($byId)->assertOk()->assertJsonPath('data.resource_id', $rejectedId);
        foreach ([$byKey, $byId] as $url) {
            $this->asBrowserOfficer($this->secondFinanceId)->get($url)->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');
        }

        $resId = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/financial-resolutions", [
            'source_kind' => 'adj', 'adj_id' => $adjId, 'obligation_id' => null,
            'resolution_mode' => 'additional_payment_collection', 'amount_php' => '10.00', 'reason' => 'PHP 10 upgrade balance.',
        ])->assertCreated()->json('data.id');
        $this->asBrowserOfficer($this->secondFinanceId, (string) Str::uuid())->postJson("{$base}/financial-resolutions/{$resId}/approve", ['expected_version' => 1])->assertOk();

        // Replacement handover blocked before additional payment execution.
        $recipientId = $t1['buyer']->id;
        $version = Adj::findOrFail($adjId)->version;
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/replacement-handover/prepare", [
            'expected_version' => $version,
            'recipient_id' => $recipientId,
            'lines' => [['source_line_id' => $t1['line_id'], 'variant_id' => $this->higherVariantId, 'stock_lot_id' => $hoodieLot->id, 'basis_segment_id' => $hoodieLot->basis_segment_id, 'offset_quantity' => '0', 'quantity' => '1', 'unit_value_php' => '60.00']],
        ])->assertConflict()->assertJsonPath('error.code', 'additional_payment_unverified');

        $collection = [
            'expected_version' => 2, 'amount_php' => '10.00', 'channel' => 'gcash',
            'received_at' => $this->utc(now('UTC')), 'payment_account_id' => $this->gcashAccountId,
            'channel_transaction_reference' => 'GCASH-EXCHANGE-2026-84',
        ];
        $existingReference = VerifiedPaymentReference::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId,
            'payment_account_id' => $this->gcashAccountId, 'payment_id' => $t1['payment']->id,
            'channel_transaction_reference' => $collection['channel_transaction_reference'], 'verified_at' => now('UTC'),
        ]);
        $collectPayment = fn () => $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/financial-resolutions/{$resId}/collect-additional-payment", $collection);
        $collectPayment()->assertConflict()->assertJsonPath('error.code', 'duplicate_payment_reference')->assertJsonPath('current', null);
        $existingReference->delete();
        $collect = $collectPayment()->assertOk()->assertJsonPath('data.status', 'executed');
        $this->assertStringStartsWith('CEBOR-', $collect->json('data.payment.official_receipt_reference'));
        $payment = Payment::findOrFail($collect->json('data.payment.official_receipt_id'));
        $this->assertDatabaseHas('verified_payment_references', [
            'payment_id' => $payment->id, 'payment_account_id' => $this->gcashAccountId,
            'channel_transaction_reference' => $collection['channel_transaction_reference'],
        ]);

        $prep = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())->postJson("{$base}/adjs/{$adjId}/replacement-handover/prepare", [
            'expected_version' => $version + 1,
            'recipient_id' => $recipientId,
            'lines' => [['source_line_id' => $t1['line_id'], 'variant_id' => $this->higherVariantId, 'stock_lot_id' => $hoodieLot->id, 'basis_segment_id' => $hoodieLot->basis_segment_id, 'offset_quantity' => '0', 'quantity' => '1', 'unit_value_php' => '60.00']],
        ])->assertOk();
        $this->assertSame('prepared', $prep->json('data.replacement_handover.status'));
        $handoverId = $prep->json('data.replacement_handover.id');
        $signature = $this->uploadAndPickPngEvidence($this->chapterId, $this->dispatchId, 'adj_replacement_acknowledgment', $handoverId, withInk: true);
        $ackId = $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$adjId}/replacement-handover/acknowledgments", [
                'expected_version' => $version + 2, 'handover_id' => $handoverId,
                'recipient_id' => $recipientId, 'mode' => 'canvas_signature',
                'acknowledged_at' => $this->utc(now('UTC')), 'bytes' => $signature,
                'snapshot' => $prep->json('data.replacement_handover.snapshot'),
            ])->assertOk()->json('data.replacement_handover.acknowledgment.acknowledgment_id');
        FinancialResolution::whereKey($resId)->update(['status' => 'approved_pending_execution']);
        $this->asBrowserOfficer($this->dispatchId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$adjId}/replacement-handover/post", [
                'expected_version' => $version + 3, 'handover_id' => $handoverId, 'acknowledgment_id' => $ackId,
            ])->assertConflict()->assertJsonPath('error.code', 'additional_payment_unverified');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    #[TestWith([true, true], 'untracked open PO')]
    #[TestWith([true, false, true], 'additional supplier commitment money first')]
    #[TestWith([false, false, true], 'additional supplier commitment supplier first')]
    #[TestWith([true], 'live Reverb money first')]
    #[TestWith([false], 'live Reverb supplier first')]
    public function test_funded_cancellation_obligation_retains_block_across_both_completion_orders(bool $moneyFirst, bool $untracked = false, bool $additionalCommitment = false): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $t1 = $this->seedTrack1Source(qty: '1', unitPricePhp: '300.00', postedAt: now('UTC')->subHours(2), withUnconsumedCredit: '300.00');
        $itemId = CatalogueVariant::findOrFail($this->variantId)->item_id;
        $repf = Repf::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'repf_reference' => 'REPF-1', 'status' => 'ordered', 'prepared_by' => $this->inventoryId, 'version' => 1, 'material_version' => 1]);
        $repfLine = RepfLine::create([
            'id' => (string) Str::uuid(), 'repf_id' => $repf->id, 'line_number' => 1, 'trigger_kind' => 'sales_order',
            'item_id' => $itemId, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'quantity_scale' => 0,
            'requested_quantity' => '1', 'remaining_to_order_quantity' => '0',
            'estimated_unit_cost_php' => '200.00', 'estimated_line_total_php' => '200.00', 'net_need_breakdown' => [],
        ] + (Schema::hasColumn('repf_lines', 'so_id') ? ['so_id' => $t1['so']->id] : []));
        $selectionId = (string) Str::uuid();
        $repf->update(['supplier_selection_json' => ['selections' => [$selectionId => ['id' => $selectionId]]]]);
        $po = PurchaseOrder::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'repf_id' => $repf->id,
            'supplier_selection_id' => $selectionId, 'po_reference' => 'PO-1', 'status' => 'issued',
            'prepared_by' => $this->inventoryId, 'supplier' => ['name' => 'Vendor'], 'delivery_location' => 'Main',
            'expected_delivery_date' => now('UTC')->addDays(7)->toDateString(),
            'payment_and_delivery_terms' => 'Net 30', 'total_amount_php' => '200.00',
            'version' => 1, 'material_version' => 1,
        ]);
        PurchaseOrderLine::create([
            'id' => (string) Str::uuid(), 'po_id' => $po->id, 'repf_id' => $repf->id, 'repf_line_id' => $repfLine->id,
            'variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'quantity_scale' => 0,
            'ordered_quantity' => '1', 'outstanding_quantity' => '1', 'unit_price_php' => '200.00', 'line_total_php' => '200.00',
        ]);

        $ob = FinancialResolutionObligation::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $t1['so']->id,
            'kind' => 'funded_so_cancellation', 'amount_php' => '300.00', 'or_ids' => [$t1['payment']->id],
            'repf_id' => $repf->id, 'po_id' => $po->id, 'status' => 'pending_stage4_resolution',
            'blocks_so_closure' => true, 'reason' => 'AC-20 funded cancellation', 'created_at' => now('UTC'),
        ]);
        $t1['so']->update(['blocks_so_closure' => true, 'financial_resolution_status' => 'pending_stage4_resolution']);

        $selectors = "kind=funded_so_cancellation&so_id={$t1['so']->id}";
        $this->asBrowserOfficer($this->financeId)->get("{$base}/candidates/financial-obligations?{$selectors}")->assertOk()
            ->assertJsonPath('data.0.obligation_id', $ob->id)->assertJsonPath('data.0.buyer_label', 'Buyer 1');
        $this->asBrowserOfficer($this->financeId)->get("{$base}/candidates/financial-obligations?kind=excess_credit_balance")
            ->assertOk()->assertJsonCount(0, 'data');

        $resId = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/financial-resolutions", [
            'source_kind' => 'financial_obligation', 'adj_id' => null, 'obligation_id' => $ob->id,
            'resolution_mode' => 'refund_disbursement', 'amount_php' => '300.00', 'reason' => 'Refund funded cancel.',
        ])->assertCreated()->json('data.id');
        $this->asBrowserOfficer($this->secondFinanceId, (string) Str::uuid())->postJson("{$base}/financial-resolutions/{$resId}/approve", ['expected_version' => 1])->assertOk();
        $this->asBrowserOfficer($this->financeId)->get("{$base}/financial-resolutions?so_id={$t1['so']->id}")
            ->assertOk()->assertJsonPath('data.0.id', $resId);
        $this->asBrowserOfficer($this->financeId)->get("{$base}/financial-resolutions/{$resId}/history")
            ->assertOk()->assertJsonPath('data.0.version', 2)->assertJsonPath('data.1.version', 1);
        $proof = $this->uploadAndPickPngEvidence($this->chapterId, $this->financeId, 'refund_execution_proof', $resId, withInk: true);

        $followups = "{$base}/supplier-followups";
        $followupId = $this->asBrowserOfficer($this->headId, (string) Str::uuid())->postJson($followups, [
            'kind' => 'funded_cancellation_commitment', 'adj_id' => null, 'quarantine_lot_id' => null,
            'obligation_id' => $ob->id, 'repf_id' => $repf->id, 'po_id' => $po->id, 'reason' => 'Confirm cancellation',
        ])->assertCreated()->json('data.id');
        $this->asBrowserOfficer($this->headId, (string) Str::uuid())->postJson("{$followups}/{$followupId}/contact", [
            'expected_version' => 1, 'status' => 'supplier_contacted', 'notes' => 'Called supplier',
        ])->assertOk();
        $supplierProof = $this->uploadAndPickPngEvidence($this->chapterId, $this->headId, 'supplier_followup_evidence', $followupId, withInk: true);
        $this->asBrowserOfficer($this->headId)->get("{$base}/financial-resolutions/{$resId}/related")
            ->assertOk()->assertJsonFragment(['kind' => 'supplier_followup', 'id' => $followupId]);
        $this->asBrowserOfficer($this->financeId)->get("{$base}/financial-resolutions/{$resId}/related")
            ->assertOk()->assertJsonMissing(['kind' => 'supplier_followup', 'id' => $followupId]);
        $execute = fn () => $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/financial-resolutions/{$resId}/execute", [
                'expected_version' => 2, 'disbursement_source' => 'chapter_treasury', 'disbursement_channel' => 'gcash',
                'booth_id' => null, 'disbursed_at' => $this->utc(now('UTC')), 'refund_execution_proof' => $proof,
            ])->assertOk();
        $resolve = fn () => $this->asBrowserOfficer($this->headId, (string) Str::uuid())
            ->postJson("{$followups}/{$followupId}/resolve", [
                'expected_version' => 2, 'disposition' => 'po_canceled', 'rm_id' => null,
                'supplier_followup_evidence' => $supplierProof, 'reason' => 'Supplier confirmed cancellation',
            ])->assertOk();
        if ($additionalCommitment) {
            $additionalPo = $po->replicate(['po_reference']);
            $additionalPo->fill(['po_reference' => 'PO-2'])->save();
            $additionalObligation = $ob->replicate(['po_id', 'amount_php', 'or_ids']);
            $additionalObligation->fill([
                'po_id' => $additionalPo->id, 'amount_php' => '0.00', 'or_ids' => [], 'created_at' => $ob->created_at,
            ])->save();
            $additionalId = $this->asBrowserOfficer($this->headId, (string) Str::uuid())->postJson($followups, [
                'kind' => 'funded_cancellation_commitment', 'adj_id' => null, 'quarantine_lot_id' => null,
                'obligation_id' => $additionalObligation->id, 'repf_id' => $repf->id, 'po_id' => $additionalPo->id,
                'reason' => 'Confirm second supplier cancellation',
            ])->assertCreated()->json('data.id');
            $this->asBrowserOfficer($this->headId, (string) Str::uuid())->postJson("{$followups}/{$additionalId}/contact", [
                'expected_version' => 1, 'status' => 'supplier_contacted', 'notes' => 'Called second supplier',
            ])->assertOk();
            $additionalProof = $this->uploadAndPickPngEvidence($this->chapterId, $this->headId, 'supplier_followup_evidence', $additionalId, withInk: true);
            $additionalPo->update(['status' => 'canceled']);
            $resolveAdditional = fn () => $this->asBrowserOfficer($this->headId, (string) Str::uuid())
                ->postJson("{$followups}/{$additionalId}/resolve", [
                    'expected_version' => 2, 'disposition' => 'po_canceled', 'rm_id' => null,
                    'supplier_followup_evidence' => $additionalProof, 'reason' => 'Second supplier confirmed cancellation',
                ])->assertOk();
        }
        $watchers = $this->liveNotifications ? $this->watchResolutionEvents($base) : [];
        $repf->update(['status' => 'canceled']);
        $cancel = $this->asBrowserOfficer($this->headId, (string) Str::uuid())->postJson("{$base}/purchase-orders/{$po->id}/cancel", [
            'expected_version' => 1, 'expected_material_version' => 1, 'reason' => 'Supplier accepted cancellation',
        ]);
        $cancel->assertOk();
        if ($untracked) {
            $open = $po->replicate(['id', 'po_reference', 'review_json']);
            $open->fill(['status' => 'issued', 'po_reference' => 'PO-UNTRACKED'])->save();
        }
        $first = $moneyFirst ? $execute : $resolve;
        $second = $moneyFirst ? $resolve : $execute;
        $first();
        $this->assertTrue($ob->fresh()->blocks_so_closure);
        $this->assertSame('pending_stage4_resolution', $ob->fresh()->status);
        if ($additionalCommitment) {
            if (! $moneyFirst) {
                $resolveAdditional();
            }
            $this->assertSame('pending_stage4_resolution', $additionalObligation->fresh()->status);
            $this->assertTrue($t1['so']->fresh()->blocks_so_closure);
        }
        $financialEvent = ['stage4.financial-resolution.changed.v1' => $resId];
        $supplierEvent = ['stage4.supplier-followup.changed.v1' => $followupId];
        $disbursedAt = $this->utc(now('UTC'));
        $secondExecute = function (int $expectedVersion, ?string $actionKey = null) use ($base, $resId, $proof, $disbursedAt) {
            return $this->asBrowserOfficer($this->financeId, $actionKey ?? (string) Str::uuid())
                ->postJson("{$base}/financial-resolutions/{$resId}/execute", [
                    'expected_version' => $expectedVersion, 'disbursement_source' => 'chapter_treasury', 'disbursement_channel' => 'gcash',
                    'booth_id' => null, 'disbursed_at' => $disbursedAt, 'refund_execution_proof' => $proof,
                ]);
        };
        $secondResolve = function (int $expectedVersion, ?string $actionKey = null) use ($followups, $followupId, $supplierProof) {
            return $this->asBrowserOfficer($this->headId, $actionKey ?? (string) Str::uuid())
                ->postJson("{$followups}/{$followupId}/resolve", [
                    'expected_version' => $expectedVersion, 'disposition' => 'po_canceled', 'rm_id' => null,
                    'supplier_followup_evidence' => $supplierProof, 'reason' => 'Supplier confirmed cancellation',
                ]);
        };
        if ($this->liveNotifications) {
            $this->assertResolutionDelivery($watchers, ($moneyFirst ? $financialEvent : $supplierEvent)
                + ['stage2.purchase-order.changed.v1' => $po->id]);
            $watchers['revoked'][0]->dutyGrants()->update(['status' => 'revoked', 'version' => 2]);
            $watchers['revoked_membership'][0]->memberships()->update(['membership_status' => 'revoked', 'version' => 2]);
            $watchers['revoked_account'][0]->update(['status' => 'disabled', 'version' => 2]);
            $staleAttempt = ($moneyFirst ? $secondResolve : $secondExecute)(99, (string) Str::uuid());
            $staleAttempt->assertConflict()->assertJsonPath('error.code', 'version_conflict');
            $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
            foreach (['allowed', 'denied'] as $quietRole) {
                $this->assertQuiet($watchers[$quietRole][1]);
            }
            $replayKey = (string) Str::uuid();
            ($moneyFirst ? $secondResolve : $secondExecute)(2, $replayKey)->assertOk();
            $replayResponse = ($moneyFirst ? $secondResolve : $secondExecute)(2, $replayKey);
            $replayResponse->assertOk()->assertHeader('X-Action-Replayed', 'true');
        } else {
            $second();
        }
        if ($additionalCommitment) {
            if ($moneyFirst) {
                $this->assertSame('pending_stage4_resolution', $additionalObligation->fresh()->status);
                $this->assertTrue($t1['so']->fresh()->blocks_so_closure);
                $resolveAdditional();
            }
            $this->assertSame('resolved', $additionalObligation->fresh()->status);
            $this->assertFalse($additionalObligation->fresh()->blocks_so_closure);
        }
        if ($untracked) {
            $this->assertSame('pending_stage4_resolution', $ob->fresh()->status);
            $this->assertTrue($ob->fresh()->blocks_so_closure);
            $this->assertTrue($t1['so']->fresh()->blocks_so_closure);

            return;
        }
        $this->assertFalse((bool) $ob->fresh()->blocks_so_closure);
        $this->assertSame('resolved', $ob->fresh()->status);
        $this->assertFalse((bool) $t1['so']->fresh()->blocks_so_closure);
        if ($this->liveNotifications) {
            $this->assertResolutionDelivery($watchers, ($moneyFirst ? $supplierEvent : $financialEvent)
                + ['stage3.sales-order.changed.v1' => $t1['so']->id], revoked: true);
            foreach ($watchers as [, $socket]) {
                fclose($socket);
            }
        }
    }

    private function watchResolutionEvents(string $base): array
    {
        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        $watchers = [];
        foreach ([
            'allowed' => ['FINANCE', 'CHAPTER_HEAD'],
            'revoked' => ['FINANCE', 'CHAPTER_HEAD'],
            'revoked_membership' => ['FINANCE', 'CHAPTER_HEAD'],
            'revoked_account' => ['FINANCE', 'CHAPTER_HEAD'],
            'denied' => ['COMMITTEE_REQUESTER'],
        ] as $name => $duties) {
            $user = User::findOrFail($this->seedUser("{$name}-live@ysp.invalid", $duties));
            $user->update(['password_hash' => Hash::make(self::PASSWORD)]);
            $cookies = $this->signIn($user);
            [$socket, $socketId] = $this->connect($cookies);
            $channel = "private-stage1.chapter.{$this->chapterId}.user.{$user->id}";
            $this->subscribe($socket, "{$base}/notification-subscriptions/authorize", [
                'socket_id' => $socketId, 'channel_name' => $channel,
            ], $cookies);
            $watchers[$name] = [$user, $socket];
        }

        return $watchers;
    }

    private function assertResolutionDelivery(array $watchers, array $subjects, bool $revoked = false): void
    {
        $pending = DomainNotificationOutbox::where('chapter_id', $this->chapterId)->whereNull('dispatched_at')->get();
        foreach ($subjects as $name => $id) {
            $event = $pending->where('event_name', $name)->where('resource_id', $id)->sole();
            foreach ($watchers as $role => [$user]) {
                // The broker checks account status before the subject read. Verify account fencing on the socket below.
                if ($revoked && $role === 'revoked_account') {
                    continue;
                }
                $isRevokedRole = in_array($role, ['revoked', 'revoked_membership', 'revoked_account'], true);
                $allowed = $role === 'allowed' || ($isRevokedRole && ! $revoked);
                $this->assertSame($allowed, DB::transaction(fn () => app(NotificationSubjectRead::class)->allows($user, $event)), "{$name}: {$role}");
            }
        }

        $this->assertSame(0, Artisan::call('notifications:dispatch', ['--once' => true]));
        foreach ($watchers as $role => [$user, $socket]) {
            if ($role === 'denied') {
                $this->assertQuiet($socket);

                continue;
            }
            if (in_array($role, ['revoked', 'revoked_membership', 'revoked_account'], true) && $revoked) {
                $this->assertFenced($socket);

                continue;
            }
            $seen = [];
            foreach ($pending->filter(fn ($event) => DB::transaction(fn () => app(NotificationSubjectRead::class)->allows($user, $event))) as $_) {
                $wire = $this->receive($socket);
                $this->assertNotNull($wire);
                $notice = json_decode($wire['data'], true, flags: JSON_THROW_ON_ERROR);
                $seen[$wire['event']] = $notice['resource_id'];
            }
            foreach ($subjects as $name => $id) {
                $this->assertSame($id, $seen[$name] ?? null);
            }
            $this->assertQuiet($socket);
        }
    }

    public function test_authority_replay_recovery_atomic_rollback_and_outbox(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $t2 = $this->seedTrack2Sale(qty: '1', unitPricePhp: '50.00', soldAt: now('UTC')->subHours(2));
        $evClaim = $this->uploadAndPickPngEvidence($this->chapterId, $this->salesOfficerId, 'adj_claim_evidence', $t2['sale']->id, withInk: true);
        $actionKey = (string) Str::uuid();
        $body = [
            'adj_kind' => 'claim_even_exchange',
            'source' => ['source_track' => 'track2', 'booth_id' => $t2['booth']->id, 'booth_sale_id' => $t2['sale']->id],
            'reason' => 'Replay test.',
            'lines' => [['source_line_id' => $t2['line']->id, 'claimed_quantity' => '1']],
            'claim_evidence' => $evClaim,
        ];

        $created = $this->asBrowserOfficer($this->salesOfficerId, $actionKey)->postJson("{$base}/adjs", $body)->assertCreated();
        $adjId = $created->json('data.id');

        // Replay returns X-Action-Replayed: true; mutated payload returns 409 action_key_conflict.
        $this->asBrowserOfficer($this->salesOfficerId, $actionKey)->postJson("{$base}/adjs", $body)
            ->assertCreated()->assertHeader('X-Action-Replayed', 'true');
        $this->asBrowserOfficer($this->salesOfficerId, $actionKey)->postJson("{$base}/adjs", ['reason' => 'Changed!'] + $body)
            ->assertConflict()->assertJsonPath('error.code', 'action_key_conflict');

        // Original actor recovers via /adj-operations/by-key; other actor gets 404.
        $this->asBrowserOfficer($this->salesOfficerId)->get("{$base}/adj-operations/by-key?operation_name=createAdj&action_key={$actionKey}")
            ->assertOk()->assertJsonPath('data.resource_id', $adjId);
        $this->asBrowserOfficer($this->inventoryId)->get("{$base}/adj-operations/by-key?operation_name=createAdj&action_key={$actionKey}")
            ->assertNotFound()->assertJsonPath('error.code', 'operation_not_found');

        // Outbox intent allowed for authorized officer via NotificationSubjectRead.
        $outboxRow = DomainNotificationOutbox::where('event_name', 'stage4.adj.changed.v1')->where('resource_id', $adjId)->firstOrFail();
        $this->assertTrue(app(NotificationSubjectRead::class)->allows(User::findOrFail($this->inventoryId), $outboxRow));

        // Fault injection rolls back ADJ + outbox atomically.
        $beforeOutboxCount = DomainNotificationOutbox::count();
        app()->instance(DomainNotificationOutboxService::class, new class extends DomainNotificationOutboxService
        {
            public function recordIntent(string $eventName, ?string $chapterId, string $resourceId, ?int $resourceVersion = null, ?int $materialVersion = null, ?string $targetUserId = null, ?CarbonInterface $committedAt = null): DomainNotificationOutbox
            {
                throw new RuntimeException('Simulated outbox fault.');
            }
        });
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("{$base}/adjs/{$adjId}/submit", ['expected_version' => 1])
            ->assertStatus(500);
        $this->assertSame('draft', Adj::findOrFail($adjId)->status);
        $this->assertSame($beforeOutboxCount, DomainNotificationOutbox::count());
    }

    public function test_track1_refund_drains_coverage_and_keeps_receipt_amounts(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $t1 = $this->seedTrack1Source(qty: '1', unitPricePhp: '100.00', postedAt: now('UTC')->subHour(), withUnconsumedCredit: '20.00');
        $allocation = PaymentCreditAllocation::where('payment_id', $t1['payment']->id)->sole();
        $allocation->update(['amount_php' => '90.00', 'consumed_release_coverage_php' => '70.00']);
        $t1['payment']->update(['amount_php' => '150.00', 'allocated_total_php' => '90.00', 'unallocated_credit_php' => '10.00']);
        $adj = Adj::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'adj_kind' => 'claim_return_refund',
            'status' => 'posted_pending_followup', 'prepared_by' => $this->salesOfficerId, 'reason' => 'Returned merchandise',
            'affected_custodian_user_ids_json' => [], 'lines_json' => [], 'movement_ids_json' => [], 'followups_json' => [],
            'source_json' => ['source_track' => 'track1', 'customer_dr_id' => $t1['dr']->id, 'official_receipt_id' => $t1['payment']->id],
            'refundable_php' => '100.00',
        ]);
        $id = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/financial-resolutions", [
            'source_kind' => 'adj', 'adj_id' => $adj->id, 'resolution_mode' => 'refund_disbursement',
            'amount_php' => '60.00', 'reason' => 'Buyer refund',
        ])->assertCreated()->json('data.id');
        $priorRefund = FinancialResolution::findOrFail($id)->replicate()->forceFill([
            'adj_id' => null, 'amount_php' => '50.00', 'status' => 'executed',
        ]);
        $priorRefund->save();
        PaymentRefundAdjustment::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'financial_resolution_id' => $priorRefund->id,
            'payment_id' => $t1['payment']->id, 'adjusted_amount_php' => '50.00', 'remaining_unconsumed_credit_php' => '30.00',
            'recorded_by' => $this->financeId, 'recorded_at' => now('UTC')->subMinute(),
        ]);
        $this->asBrowserOfficer($this->secondFinanceId, (string) Str::uuid())
            ->postJson("{$base}/financial-resolutions/{$id}/approve", ['expected_version' => 1])->assertOk();
        $proof = $this->uploadAndPickPngEvidence($this->chapterId, $this->financeId, 'refund_execution_proof', $id, withInk: true);
        $execute = fn () => $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/financial-resolutions/{$id}/execute", [
                'expected_version' => 2, 'disbursement_source' => 'chapter_treasury', 'disbursement_channel' => 'cash',
                'booth_id' => null, 'disbursed_at' => $this->utc(now('UTC')), 'refund_execution_proof' => $proof,
            ]);
        $t1['payment']->update(['status' => 'rejected']);
        $execute()->assertConflict()->assertJsonPath('error.code', 'refund_exceeds_unconsumed_credit');
        $t1['payment']->update(['status' => 'verified']);
        $execute()->assertOk()->assertJsonPath('data.status', 'executed');
        $this->assertSame('0.00', $allocation->fresh()->unconsumed_release_coverage_php);
        $payment = $t1['payment']->fresh();
        $this->assertSame('150.00', $payment->amount_php);
        $this->assertSame('10.00', $payment->unallocated_credit_php);
        $this->assertSame('0.00', $payment->availableUnallocatedCredit());
        $adjustments = PaymentRefundAdjustment::where('financial_resolution_id', $id)->get();
        $this->assertEqualsCanonicalizing(['20.00', '10.00', '30.00'], $adjustments->map(fn ($row) => $row->adjusted_amount_php)->all());
    }

    public function test_track2_cash_collection_persists_receipt_and_invalidates_booth(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $t2 = $this->seedTrack2Sale(qty: '1', unitPricePhp: '50.00', soldAt: now('UTC')->subHour());
        $adj = Adj::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'adj_kind' => 'claim_unequal_exchange',
            'status' => 'posted_pending_followup', 'prepared_by' => $this->salesOfficerId, 'reason' => 'Upgrade',
            'affected_custodian_user_ids_json' => [], 'lines_json' => [], 'movement_ids_json' => [],
            'source_json' => ['source_track' => 'track2', 'booth_id' => $t2['booth']->id, 'booth_sale_id' => $t2['sale']->id],
            'booth_id' => $t2['booth']->id, 'followups_json' => ['replacement_pending' => true, 'financial_pending' => true],
        ]);
        $id = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/financial-resolutions", [
            'source_kind' => 'adj', 'adj_id' => $adj->id, 'resolution_mode' => 'additional_payment_collection',
            'amount_php' => '10.00', 'reason' => 'Upgrade balance',
        ])->assertCreated()->json('data.id');
        $this->asBrowserOfficer($this->secondFinanceId, (string) Str::uuid())
            ->postJson("{$base}/financial-resolutions/{$id}/approve", ['expected_version' => 1])->assertOk();
        $response = $this->asBrowserOfficer($this->financeId, (string) Str::uuid())
            ->postJson("{$base}/financial-resolutions/{$id}/collect-additional-payment", [
                'expected_version' => 2, 'amount_php' => '10.00', 'received_at' => $this->utc(now('UTC')), 'channel' => 'cash',
            ])->assertOk()->assertJsonPath('data.status', 'executed');
        $payment = Payment::findOrFail($response->json('data.payment.official_receipt_id'));
        $this->assertNull($payment->so_id);
        $this->assertSame('10.00', $payment->amount_php);
        $this->assertSame('CASH-MAIN', $payment->payment_account_snapshot['account_code']);
        $this->assertDatabaseHas('domain_notification_outbox', ['event_name' => 'stage4.booth.changed.v1', 'resource_id' => $t2['booth']->id]);
        $this->asBrowserOfficer($this->financeId)->get("{$base}/financial-resolutions/{$id}/related")
            ->assertOk()->assertJsonPath('data.0.kind', 'adj')->assertJsonFragment(['kind' => 'official_receipt', 'id' => $payment->id]);

        foreach ([[$this->salesOfficerId, 'SALES_OFFICER', "adjs/{$adj->id}", ['history', 'related']],
            [$this->financeId, 'FINANCE', "financial-resolutions/{$id}", ['history', 'related', 'print']]] as [$actor, $duty, $path, $suffixes]) {
            $membership = ChapterMembership::where('chapter_id', $this->chapterId)->where('user_id', $actor)->sole();
            $membership->replicate()->forceFill(['id' => (string) Str::uuid(), 'chapter_id' => $this->otherChapterId])->save();
            $grant = DutyGrant::where('chapter_id', $this->chapterId)->where('user_id', $actor)->where('duty_code', $duty)->sole();
            $grant->replicate()->forceFill(['id' => (string) Str::uuid(), 'chapter_id' => $this->otherChapterId])->save();
            $foreignUrl = "/api/v1/chapters/{$this->otherChapterId}/{$path}";
            foreach ([$foreignUrl, ...array_map(fn ($suffix) => "{$foreignUrl}/{$suffix}", $suffixes)] as $url) {
                $this->asBrowserOfficer($actor)->get($url)->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
            }
        }

    }

    public function test_finance_mutation_rechecks_membership_and_duty_after_route_admission(): void
    {
        $base = "/api/v1/chapters/{$this->chapterId}";
        $t1 = $this->seedTrack1Source(qty: '1', unitPricePhp: '50.00', postedAt: now('UTC')->subHour());
        $obligation = FinancialResolutionObligation::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $t1['so']->id,
            'kind' => 'excess_credit_balance', 'amount_php' => '50.00', 'or_ids' => [$t1['payment']->id],
            'status' => 'pending_stage4_resolution', 'blocks_so_closure' => true, 'reason' => 'Excess credit', 'created_at' => now('UTC'),
        ]);
        $membership = ChapterMembership::where('chapter_id', $this->chapterId)->where('user_id', $this->financeId)->sole();
        $duty = DutyGrant::where('chapter_id', $this->chapterId)->where('user_id', $this->financeId)->where('duty_code', 'FINANCE')->sole();
        $router = app('router');
        $router->getRoutes()->getByName('createFinancialResolution')->middleware('test.revoke-finance');
        $before = [FinancialResolution::count(), ActionReceipt::count(), DomainNotificationOutbox::count()];

        foreach ([[$duty, 'status', 403], [$membership, 'membership_status', 404]] as [$record, $status, $expectedHttp]) {
            app()->instance('test.revoke-finance', new class($record, $status)
            {
                public function __construct(private object $record, private string $status) {}

                public function handle($request, $next)
                {
                    $this->record->update([$this->status => 'revoked']);

                    return $next($request);
                }
            });
            $this->asBrowserOfficer($this->financeId, (string) Str::uuid())->postJson("{$base}/financial-resolutions", [
                'source_kind' => 'financial_obligation', 'obligation_id' => $obligation->id, 'resolution_mode' => 'refund_disbursement',
                'amount_php' => '50.00', 'reason' => 'Authority can change after admission.',
            ])->assertStatus($expectedHttp);
            $record->update([$status => 'active']);
            $this->assertSame($before, [FinancialResolution::count(), ActionReceipt::count(), DomainNotificationOutbox::count()]);
        }
    }

    private function seedTrack1Source(string $qty, string $unitPricePhp, CarbonInterface $postedAt, string $withUnconsumedCredit = '0.00'): array
    {
        $buyer = Buyer::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'buyer_type' => 'member',
            'name' => 'Buyer 1', 'display_name' => 'Buyer 1', 'status' => 'active', 'version' => 1, 'material_version' => 1,
        ]);
        $so = SalesOrder::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_reference' => 'CEBSO-'.Str::random(6),
            'so_number' => 'CEBSO-'.Str::random(6), 'buyer_id' => $buyer->id, 'buyer_snapshot' => ['buyer_id' => $buyer->id, 'display_name' => 'Buyer 1'],
            'status' => 'fulfilled', 'version' => 1, 'material_version' => 1, 'prepared_by' => $this->salesOfficerId,
        ]);
        $soLine = SalesOrderLine::create([
            'id' => (string) Str::uuid(), 'so_id' => $so->id, 'line_number' => 1,
            'variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'ordered_quantity' => $qty,
            'effective_unit_price_php' => $unitPricePhp, 'line_net_php' => $unitPricePhp, 'demand_state' => 'fulfilled',
        ]);
        $origLot = $this->seedStockroomLot($this->variantId, '10', $unitPricePhp);
        $pay = Payment::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $so->id, 'so_reference' => $so->so_reference,
            'buyer_snapshot' => ['buyer_id' => $buyer->id, 'display_name' => 'Buyer 1'], 'status' => 'verified', 'version' => 1, 'material_version' => 1,
            'currency' => 'PHP', 'channel' => 'cash', 'payment_account_id' => $this->gcashAccountId,
            'payment_account_snapshot' => ['payment_account_id' => $this->gcashAccountId, 'channel' => 'cash'],
            'amount_php' => number_format((float) $qty * (float) $unitPricePhp, 2, '.', ''),
            'buyer_paid_at' => $postedAt, 'actual_received_at' => $postedAt, 'or_reference' => 'CEBOR-'.Str::random(6),
            'allocated_total_php' => number_format((float) $qty * (float) $unitPricePhp, 2, '.', ''), 'unallocated_credit_php' => '0.00',
            'submitted_by' => $this->salesOfficerId, 'submitted_by_json' => ['user_id' => $this->salesOfficerId, 'display_name' => 'Sales'],
            'submitted_at' => $postedAt, 'verified_by' => $this->financeId, 'verified_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'],
            'verified_at' => $postedAt,
        ]);
        if ((float) $withUnconsumedCredit > 0) {
            PaymentCreditAllocation::create([
                'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'payment_id' => $pay->id,
                'or_reference' => $pay->or_reference, 'so_id' => $so->id, 'so_line_id' => $soLine->id,
                'purpose' => 'release_coverage', 'amount_php' => $withUnconsumedCredit, 'consumed_release_coverage_php' => '0.00',
                'unconsumed_release_coverage_php' => $withUnconsumedCredit, 'allocated_by' => $this->financeId,
                'allocated_by_json' => ['user_id' => $this->financeId, 'display_name' => 'Finance'], 'allocated_at' => $postedAt,
            ]);
        }
        $signedDrEvId = (string) Str::uuid();
        $dr = CustomerRelease::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'so_id' => $so->id, 'so_reference' => $so->so_reference,
            'dr_reference' => 'CEBDR-'.Str::random(6), 'status' => 'posted', 'posted_at' => $postedAt,
            'buyer_snapshot' => ['buyer_id' => $buyer->id, 'display_name' => 'Buyer 1'],
            'dr_reference_policy_id' => (string) Str::uuid(), 'dr_reference_policy_version' => 1,
            'issuing_officer_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'],
            'recipient_name' => 'Buyer 1', 'recipient_relationship' => 'buyer', 'so_material_version' => 1,
            'material_json' => ['lines' => [['so_line_id' => $soLine->id, 'variant_id' => $this->variantId, 'release_quantity' => $qty, 'effective_unit_price_php' => $unitPricePhp]]],
            'snapshot_json' => [], 'acknowledgment_json' => ['evidence_binding' => ['bytes' => ['evidence_id' => $signedDrEvId]]],
            'acknowledgment_id' => (string) Str::uuid(),
            'line_coverages_json' => [], 'total_merchandise_value_php' => $unitPricePhp,
            'created_by' => $this->dispatchId, 'created_by_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'], 'setup_blockers_json' => [],
        ]);
        $mov = CustomerReleaseMovement::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'release_id' => $dr->id, 'dr_reference' => $dr->dr_reference,
            'release_material_version' => 1, 'so_id' => $so->id, 'so_line_id' => $soLine->id, 'reservation_id' => (string) Str::uuid(),
            'variant_id' => $this->variantId, 'unit_id' => $this->unitId, 'location_id' => $this->stockroomLocationId,
            'intervals_json' => [['lot_id' => $origLot->id, 'basis_segment_id' => $origLot->basis_segment_id, 'offset_quantity' => '0', 'quantity' => $qty]],
            'quantity' => $qty, 'handed_over_at' => $postedAt, 'posted_at' => $postedAt,
            'posted_by_json' => ['user_id' => $this->dispatchId, 'display_name' => 'Dispatch'],
        ]);

        return ['buyer' => $buyer, 'so' => $so, 'so_line' => $soLine, 'payment' => $pay, 'dr' => $dr, 'signed_dr_ev_id' => $signedDrEvId, 'line_id' => $mov->id];
    }

    private function seedTrack2Sale(string $qty, string $unitPricePhp, CarbonInterface $soldAt, string $boothStatus = 'trading'): array
    {
        $booth = Booth::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'event_id' => $this->eventId,
            'reference' => 'CEBBTH-'.Str::random(5), 'name' => 'Booth 1', 'location_id' => $this->boothLocationId,
            'status' => $boothStatus, 'version' => 3, 'material_version' => 1, 'prepared_by' => $this->custodianId,
            'custodian_id' => $this->custodianId, 'cashier_id' => $this->salesOfficerId,
            'opens_at' => $soldAt->subHour(), 'closes_at' => $soldAt->addHours(4),
            'authorized_float_php' => '1000.00', 'remittance_due_at' => $soldAt->addHours(6),
            'prices_json' => [['variant_id' => $this->variantId, 'price_php' => $unitPricePhp]],
        ]);
        $origLot = $this->seedStockroomLot($this->variantId, '10', $unitPricePhp);
        $total = number_format((float) $qty * (float) $unitPricePhp, 2, '.', '');
        $sale = BoothSale::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'booth_id' => $booth->id, 'event_id' => $this->eventId,
            'entry_mode' => 'live', 'recorded_by' => $this->salesOfficerId, 'original_sold_at' => $soldAt, 'entered_at' => $soldAt,
            'receipt_reference' => 'CEBOR-'.Str::random(6), 'electronic_or_issued' => true,
            'payment_json' => ['channel' => 'cash', 'amount_php' => $total, 'verified' => true, 'payer_name' => 'Booth Buyer'],
            'total_php' => $total, 'inventory_posting_id' => (string) Str::uuid(),
        ]);
        $line = BoothSaleLine::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'booth_sale_id' => $sale->id,
            'variant_id' => $this->variantId, 'quantity' => $qty, 'quantity_scale' => 0,
            'unit_price_php' => $unitPricePhp, 'line_total_php' => $total,
            'movements_json' => [['lot_id' => $origLot->id]],
        ]);

        return ['booth' => $booth, 'sale' => $sale, 'line' => $line];
    }

    private function seedStockroomLot(string $variantId, string $qty, string $unitPricePhp): InventoryLot
    {
        $id = (string) Str::uuid();

        return InventoryLot::create([
            'id' => $id, 'chapter_id' => $this->chapterId, 'variant_id' => $variantId, 'unit_id' => $this->unitId,
            'location_id' => $this->stockroomLocationId, 'condition' => 'USABLE', 'custody' => 'STOCKROOM',
            'lot_code' => 'LOT-'.Str::random(6), 'basis_segment_id' => $id, 'quantity_on_hand' => $qty, 'original_quantity' => $qty,
            'unit_cost_php' => $unitPricePhp, 'restriction_state' => 'unrestricted', 'immediately_allocatable' => true,
            'stock_version' => 1, 'material_version' => 1,
        ]);
    }

    private function seedUser(string $email, array $duties): string
    {
        $user = User::create([
            'id' => (string) Str::uuid(),
            'public_id' => $email,
            'name' => explode('@', $email)[0],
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
            'user_id' => $user->id,
            'membership_status' => 'active',
            'version' => 1,
        ]);
        foreach ($duties as $duty) {
            DutyGrant::create(['id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $user->id, 'duty_code' => $duty, 'status' => 'active', 'is_alternate' => false, 'valid_from' => now('UTC')->subDay()]);
        }

        return $user->id;
    }

    private function seedAllPolicies(): void
    {
        $this->seedPolicy('reference_series', 'CHAPTER_HEAD', 'AdjReferenceSeriesPolicyValue', ['document_kind' => 'ADJ', 'prefix' => 'CEBADJ', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('reference_series', 'FINANCE', 'OrReferenceSeriesPolicyValue', ['document_kind' => 'OR', 'prefix' => 'CEBOR', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('reference_series', 'FINANCE', 'RfndReferenceSeriesPolicyValue', ['document_kind' => 'RFND', 'prefix' => 'CEBRFND', 'year_basis' => 'Asia/Manila', 'sequence_width' => 6]);
        $this->seedPolicy('adj_operational_policy', 'CHAPTER_HEAD', 'AdjOperationalPolicyValue', [
            'return_window_days' => 14,
            'ordinary_claim_approving_duties' => ['INVENTORY', 'SALES_REVIEWER'],
            'variance_fallback_approving_duties' => ['INDEPENDENT_REVIEWER', 'BUDGET_APPROVER'],
            'require_inspection_before_claim_approval' => true,
            'require_recount_before_variance_approval' => true,
        ]);
        $this->seedPolicy('adj_financial_policy', 'FINANCE', 'AdjFinancialPolicyValue', [
            'allow_booth_cash_refunds' => true,
            'max_booth_cash_refund_php' => '1000.00',
            'require_separate_refund_execution' => true,
            'require_refund_execution_proof' => true,
            'allowed_refund_disbursement_sources' => ['chapter_treasury', 'booth_cash'],
        ]);
        $this->seedPolicy('payment_accounts', 'FINANCE', 'PaymentAccountsPolicyValue', ['accounts' => [[
            'payment_account_id' => $this->gcashAccountId, 'channel' => 'gcash', 'account_code' => 'GCASH-MAIN',
            'label' => 'YSP Cebu GCash', 'treasury_or_account_holder' => 'YSP Cebu', 'masked_account_number' => '0917****890', 'active' => true,
        ], [
            'payment_account_id' => (string) Str::uuid(), 'channel' => 'cash', 'account_code' => 'CASH-MAIN',
            'label' => 'YSP Cebu Treasury', 'treasury_or_account_holder' => 'YSP Cebu', 'masked_account_number' => null, 'active' => true,
        ]]]);
    }

    private function seedPolicy(string $code, string $owner, string $schema, array $rules): void
    {
        $id = (string) Str::uuid();
        PolicyRecord::create(['id' => $id, 'aggregate_id' => $id, 'chapter_id' => $this->chapterId, 'policy_code' => $code, 'policy_version' => 1, 'rules_json' => $rules, 'effective_from' => now('UTC')->subDay()]);
        $officer = $owner === 'FINANCE' ? $this->financeId : $this->headId;
        AuditLog::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $officer, 'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy_record', 'entity_id' => $id,
            'details' => ['version' => 1, 'value_sha256' => CanonicalJson::sha256($rules), 'ownership' => $owner === 'FINANCE' ? 'financial' : 'operational', 'subject_id' => null, 'value_schema_reference' => "#/components/schemas/{$schema}", 'approvals' => [['authority' => $owner, 'user_id' => $officer]]],
        ]);
    }

    protected function createTestResponse($response, $request): TestResponse
    {
        $result = parent::createTestResponse($response, $request);
        if (getenv('OPENAPI_REQUIRE_SPEC') !== '1' || ! in_array($result->status(), [200, 201], true)) {
            return $result;
        }

        $requestPath = $request->getPathInfo();
        if (! preg_match('~^/api/v1/chapters/[^/]+/(?:adjs(?:/.*)?|financial-resolutions(?:/.*)?|candidates/(?:claim-sources|financial-obligations)|reports/finance)$~', $requestPath)
            || str_ends_with($requestPath, '/print')) {
            return $result;
        }

        static $spec;
        $file = base_path('../contracts/stage4/openapi.yaml');
        $this->assertFileExists($file);
        $spec ??= Yaml::parseFile($file, Yaml::PARSE_OBJECT_FOR_MAP);
        $route = $this->app['request']->route();
        $this->assertNotNull($route, "Missing matched route for {$requestPath}.");
        $path = '/'.$route->uri();
        $method = strtolower($request->getMethod());
        $contract = $spec->paths->{$path}->{$method}->responses->{(string) $result->status()} ?? null;
        $schema = $contract->content->{'application/json'}->schema ?? null;
        $this->assertNotNull($schema, "Missing JSON response schema for {$method} {$path} ({$result->status()}).");
        $result->assertHeader('Content-Type', 'application/json')->assertHeader('Cache-Control', 'no-store');
        if (isset($contract->headers->{'X-Action-Replayed'})) {
            $this->assertContains($result->headers->get('X-Action-Replayed'), ['true', 'false']);
        }

        $document = (object) ((array) $schema + [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'components' => $spec->components,
        ]);
        $payload = json_decode($result->getContent(), flags: JSON_THROW_ON_ERROR);
        $validation = (new Validator)->validate($payload, $document);
        $error = $validation->error();
        $this->assertNull($error, $error === null ? '' : "{$method} {$path}: ".json_encode((new ErrorFormatter)->format($error)));

        return $result;
    }

    private function assertLockedNullConflict(TestResponse $response, string $responseName, string $shape): void
    {
        $response->assertConflict()->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('failed_intent_committed', false)->assertJsonPath('current', null)->assertJsonPath('setup_blockers', []);
        $path = base_path('../contracts/stage4/openapi.yaml');
        if (! is_file($path)) {
            $this->assertNotSame('1', getenv('OPENAPI_REQUIRE_SPEC'), 'Locked Stage 4 OpenAPI file is required.');

            return;
        }
        $components = Yaml::parseFile($path)['components'];
        $schema = $components['schemas'][$shape];
        $this->assertEqualsCanonicalizing($schema['required'], array_keys($response->json()));
    }

    private function utc(CarbonInterface $at): string
    {
        return $at->setTimezone('UTC')->format('Y-m-d\TH:i:s.u\Z');
    }
}
