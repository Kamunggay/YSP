<?php

declare(strict_types=1);

namespace Tests\Feature\Stage3;

use App\Http\Resources\BuyerResource;
use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DomainNotificationOutbox;
use App\Models\DutyGrant;
use App\Models\FinancialResolutionObligation;
use App\Models\InventoryLot;
use App\Models\Payment;
use App\Models\PolicyRecord;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Repf;
use App\Models\RepfLine;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoStockReservation;
use App\Models\Stage2RecordHistory;
use App\Models\StockHold;
use App\Models\StockHoldRange;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Sales\Participants\ReserveSoStockParticipantInterface;
use App\Services\Sales\SoDemandTransitionService;
use App\Services\Shared\CanonicalJson;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage3AReservationsAndIsolationTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId;

    private string $salesOfficerId;

    private string $salesReviewerId;

    private string $inventoryId;

    private string $purchasingId;

    private string $headId;

    private string $financeId;

    private string $unitId;

    private string $itemId;

    private string $variantId;

    private string $stockroomId;

    private string $boothId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('evidence');
        $this->travelTo(CarbonImmutable::parse('2026-11-26T08:00:00Z'));

        $this->chapterId = (string) Str::uuid();
        Chapter::create(['id' => $this->chapterId, 'code' => 'CEB-3A-RES', 'name' => 'Cebu Chapter', 'status' => 'live', 'version' => 1]);

        $this->salesOfficerId = $this->createUser('sales.officer@ysp.invalid', 'Sales Officer', ['SALES_OFFICER']);
        $this->salesReviewerId = $this->createUser('sales.reviewer@ysp.invalid', 'Sales Reviewer', ['SALES_REVIEWER']);
        $this->inventoryId = $this->createUser('inventory@ysp.invalid', 'Inventory Officer', ['INVENTORY']);
        $this->purchasingId = $this->createUser('purchasing@ysp.invalid', 'Purchasing Officer', ['PURCHASING']);
        $this->headId = $this->createUser('head@ysp.invalid', 'Chapter Head', ['CHAPTER_HEAD']);
        $this->financeId = $this->createUser('finance@ysp.invalid', 'Finance Officer', ['FINANCE']);

        $this->unitId = (string) Str::uuid();
        CatalogueUnit::create([
            'id' => $this->unitId, 'chapter_id' => $this->chapterId, 'code' => 'PCS', 'name' => 'Pieces',
            'quantity_kind' => 'piece', 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1,
        ]);

        $this->itemId = (string) Str::uuid();
        CatalogueItem::create([
            'id' => $this->itemId, 'chapter_id' => $this->chapterId, 'code' => 'ITEM-TEE', 'name' => 'Event Tee',
            'unit_id' => $this->unitId, 'state' => 'active', 'material_version' => 1,
        ]);

        $this->variantId = (string) Str::uuid();
        CatalogueVariant::create([
            'id' => $this->variantId, 'chapter_id' => $this->chapterId, 'item_id' => $this->itemId,
            'code' => 'VAR-TEE-L', 'sku' => 'VAR-TEE-L', 'name' => 'Event Tee L', 'label' => 'Event Tee L',
            'unit_id' => $this->unitId, 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1,
        ]);

        $this->stockroomId = (string) Str::uuid();
        CatalogueLocation::create([
            'id' => $this->stockroomId, 'chapter_id' => $this->chapterId, 'code' => 'LOC-SR', 'name' => 'Stockroom',
            'kind' => 'stockroom', 'state' => 'active', 'material_version' => 1,
        ]);

        $this->boothId = (string) Str::uuid();
        CatalogueLocation::create([
            'id' => $this->boothId, 'chapter_id' => $this->chapterId, 'code' => 'LOC-BOOTH', 'name' => 'Booth',
            'kind' => 'booth', 'state' => 'active', 'material_version' => 1,
        ]);

        $this->seedThresholdsAndRop();
    }

    /** @param list<string> $duties */
    private function createUser(string $email, string $name, array $duties): string
    {
        $id = (string) Str::uuid();
        User::create([
            'id' => $id, 'public_id' => $email, 'name' => $name, 'email' => $email,
            'password_hash' => hash('sha256', 'Password123!'), 'status' => 'active', 'version' => 1,
        ]);
        ChapterMembership::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $id,
            'membership_status' => 'active', 'version' => 1,
        ]);
        foreach ($duties as $duty) {
            DutyGrant::create([
                'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'user_id' => $id,
                'duty_code' => $duty, 'status' => 'active', 'is_alternate' => false,
                'valid_from' => CarbonImmutable::parse('2026-01-01T00:00:00Z'), 'version' => 1,
            ]);
        }

        return $id;
    }

    private function seedThresholdsAndRop(): void
    {
        foreach ([
            ['quantity_scale', 'CHAPTER_HEAD', 'CatalogueQuantityPolicyValue', $this->variantId, ['unit_id' => $this->unitId, 'quantity_kind' => 'piece', 'quantity_scale' => 0], $this->headId],
            ['rop', 'CHAPTER_HEAD', 'CatalogueThresholdPolicyValue', $this->itemId, ['unit_id' => $this->unitId, 'quantity' => '2'], $this->headId],
            ['target_level', 'CHAPTER_HEAD', 'CatalogueThresholdPolicyValue', $this->itemId, ['unit_id' => $this->unitId, 'quantity' => '2'], $this->headId],
            ['allocation_priority', 'CHAPTER_HEAD', 'AllocationPriorityPolicyValue', null, ['priorities' => [], 'overrides' => []], $this->headId],
            ['purchasing_quotation_policy', 'CHAPTER_HEAD', 'PurchasingQuotationPolicyValue', null, [
                'currency' => 'PHP',
                'tiers' => [['min_amount_php' => '0.00', 'max_amount_php' => null, 'minimum_comparable_quotes' => 1]],
                'emergency_waiver' => ['permitted' => false, 'require_reason' => false, 'minimum_quotes_when_waived' => null, 'approving_duties' => []],
            ], $this->headId],
            ['reference_series', 'CHAPTER_HEAD', 'RepfReferenceSeriesPolicyValue', null, ['document_kind' => 'REPF', 'prefix' => 'REPF', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila'], $this->headId],
        ] as [$key, $owner, $schema, $subjectId, $value, $approverId]) {
            $id = (string) Str::uuid();
            PolicyRecord::create([
                'id' => $id, 'aggregate_id' => $id, 'chapter_id' => $this->chapterId, 'policy_code' => $key,
                'policy_version' => 1, 'rules_json' => $value, 'effective_from' => now()->subDay(), 'effective_until' => null,
            ]);
            AuditLog::create([
                'chapter_id' => $this->chapterId, 'user_id' => $approverId, 'action' => 'controlled:recordPolicy',
                'entity_type' => 'policy', 'entity_id' => $id,
                'details' => [
                    'version' => 1, 'subject_id' => $subjectId, 'value_schema_reference' => '#/components/schemas/'.$schema,
                    'value_sha256' => CanonicalJson::sha256($value), 'approvals' => [['authority' => $owner, 'approver_id' => $approverId]],
                ],
            ]);
        }
    }

    private function postLot(string $code, int $qty, string $condition = 'USABLE', string $custody = 'STOCKROOM', ?array $extra = null): InventoryLot
    {
        $location = $custody === 'BOOTH' ? $this->boothId : $this->stockroomId;
        app(PhysicalPostingService::class)->createPosting(
            $this->chapterId,
            'IPC',
            (string) Str::uuid(),
            $this->inventoryId,
            [[
                'variant_id' => $this->variantId,
                'unit_id' => $this->unitId,
                'location_id' => $location,
                'condition' => $condition,
                'custody' => $custody,
                'lot_code' => $code,
                'quantity' => $qty,
            ]]
        );

        $lot = InventoryLot::where('chapter_id', $this->chapterId)->where('lot_code', $code)->firstOrFail();
        if ($extra !== null) {
            $lot->update($extra);
        }

        return $lot->fresh();
    }

    private function seedApprovedOrder(string $qty, string $unitPrice = '150.00'): SalesOrder
    {
        $buyer = Buyer::create([
            'chapter_id' => $this->chapterId, 'buyer_type' => 'external', 'status' => 'active',
            'display_name' => 'Cathedral Bookstore', 'name' => 'Cathedral Bookstore',
            'version' => 1, 'material_version' => 1, 'created_by' => $this->salesOfficerId,
        ]);
        $so = SalesOrder::create([
            'chapter_id' => $this->chapterId,
            'so_number' => 'SO-2026-'.random_int(100000, 999999),
            'so_reference' => 'SO-2026-'.random_int(100000, 999999),
            'buyer_id' => $buyer->id, 'buyer_snapshot' => BuyerResource::snapshot($buyer),
            'order_kind' => 'standard', 'status' => 'approved', 'version' => 1, 'material_version' => 1,
            'currency' => 'PHP', 'gross_total_php' => '1500.00', 'discount_total_php' => '0.00', 'net_total_php' => '1500.00',
            'price_policy_status' => 'bound_from_stage1_price',
            'prepared_by' => $this->salesOfficerId, 'created_by' => $this->salesOfficerId, 'approved_by' => $this->salesReviewerId,
            'financial_resolution_status' => 'none', 'blocks_so_closure' => false,
        ]);
        $lineNet = (string) BigDecimal::of($qty)->multipliedBy($unitPrice)->toScale(2);
        SalesOrderLine::create([
            'so_id' => $so->id, 'line_number' => 1, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId,
            'quantity_scale' => 0, 'ordered_quantity' => $qty, 'discount_percent' => '0.00',
            'approved_unit_price_php' => $unitPrice, 'effective_unit_price_php' => $unitPrice,
            'line_net_php' => $lineNet, 'unit_price' => (float) $unitPrice,
            'line_total' => (float) $lineNet,
            'demand_state' => 'unsplit', 'material_version' => 1,
        ]);

        return $so->fresh(['lines']);
    }

    public function test_officer_alerts_follow_committed_sales_state(): void
    {
        $url = "/api/v1/chapters/{$this->chapterId}/alerts";
        $order = $this->seedApprovedOrder('5');
        $second = $this->seedApprovedOrder('5');
        $order->update(['status' => 'pending_review']);
        $second->update(['status' => 'pending_review']);
        DutyGrant::create(['chapter_id' => $this->chapterId, 'user_id' => $this->salesReviewerId, 'duty_code' => 'FINANCE']);

        $urlWithLimit = $url.'?alert_type=so_pending_review&limit=1';
        $response = $this->asBrowserOfficer($this->salesReviewerId)->get($urlWithLimit)
            ->assertOk()->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('persisted_ack_supported', false)
            ->assertJsonPath('data.0.responsible_duty', 'SALES_REVIEWER');
        $path = base_path('../contracts/stage4/openapi.yaml');
        if (is_file($path)) {
            $schemas = Yaml::parseFile($path)['components']['schemas'];
            $this->assertEqualsCanonicalizing($schemas['OfficerAlertList']['required'], array_keys($response->json()));
            $this->assertEqualsCanonicalizing($schemas['OfficerAlert']['required'], array_keys($response->json('data.0')));
        } else {
            $this->assertNotSame('1', getenv('OPENAPI_REQUIRE_SPEC'), 'Locked Stage 4 OpenAPI is required.');
        }
        $cursor = rawurlencode($response->json('page.next_cursor'));
        $this->get("$urlWithLimit&cursor=$cursor")->assertOk()->assertJsonCount(1, 'data');
        $this->get("$urlWithLimit&responsible_duty=FINANCE")->assertOk()->assertJsonPath('data.0.responsible_duty', 'FINANCE');
        $this->get("$urlWithLimit&limit=2")->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');
        $this->get("$urlWithLimit&cursor=malformed")->assertBadRequest()->assertJsonPath('error.code', 'invalid_selector');

        $this->travel(5)->minutes();
        $this->get("$urlWithLimit&cursor=$cursor")->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');
        $cursor = rawurlencode($this->get($urlWithLimit)->assertOk()->json('page.next_cursor'));
        $order->update(['status' => 'approved', 'pickup_deadline_at' => now()->subMinute()]);
        $this->get("$urlWithLimit&cursor=$cursor")->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');

        $line = $order->lines->first();
        foreach ([
            ['backorder_pending_cost', 'so_backorder_cost_pending', $this->financeId],
            ['backorder_cost_review_required', 'so_backorder_cost_exceeded', $this->salesReviewerId],
            ['backorder_unfunded_lapsed', 'so_backorder_funding_lapsed', $this->salesOfficerId],
        ] as [$state, $type, $actor]) {
            $line->update(['demand_state' => $state]);
            $this->asBrowserOfficer($actor)->get("$url?alert_type=$type")
                ->assertOk()->assertJsonPath('data.0.record_id', $line->id)
                ->assertJsonPath('data.0.target_route_hint', "/api/v1/chapters/{$this->chapterId}/sales-orders/{$order->id}");
            $line->update(['demand_state' => 'unsplit']);
            $this->get("$url?alert_type=$type")->assertOk()->assertJsonCount(0, 'data');
        }

        $expiredAt = now()->subMinute();
        $reservation = [
            'chapter_id' => $this->chapterId, 'so_id' => $order->id, 'so_line_id' => $line->id,
            'variant_id' => $line->variant_id, 'unit_id' => $line->unit_id, 'quantity_reserved' => '1',
        ];
        $paid = SoStockReservation::create($reservation + ['status' => 'reserved_paid_protected', 'quantity_active' => '1']);
        SoStockReservation::create($reservation + ['status' => 'payment_hold_reservation_expired', 'quantity_active' => '0', 'expired_at' => $expiredAt]);
        $outboxCount = DomainNotificationOutbox::count();
        $this->asBrowserOfficer($this->salesOfficerId)->get("$url?alert_type=so_pickup_overdue")
            ->assertOk()->assertJsonPath('data.0.record_id', $order->id);
        $paid->update(['quantity_active' => '0']);
        $this->get("$url?alert_type=so_pickup_overdue")->assertOk()->assertJsonCount(0, 'data');
        $expiryUrl = $url.'?alert_type=so_reservation_expired_notify_buyer';
        $communication = [
            'chapter_id' => $this->chapterId, 'so_id' => $order->id, 'channel' => 'phone',
            'purpose' => 'reservation_expiry_notice', 'outcome' => 'no_answer',
            'officer_user_id' => $this->salesOfficerId, 'officer_json' => '{}',
            'summary' => 'Called the buyer', 'version' => 1, 'material_version' => 1, 'created_at' => now(),
        ];
        DB::table('sales_order_communications')->insert($communication + ['id' => (string) Str::uuid(), 'communicated_at' => $expiredAt->copy()->subSecond()]);
        $this->get($expiryUrl)->assertOk()->assertJsonPath('data.0.record_id', $order->id);
        DB::table('sales_order_communications')->insert($communication + ['id' => (string) Str::uuid(), 'communicated_at' => $expiredAt]);
        $this->get($expiryUrl)->assertOk()->assertJsonCount(0, 'data');
        SoStockReservation::create($reservation + ['status' => 'payment_hold_reservation_expired', 'quantity_active' => '0', 'expired_at' => now()]);
        $this->get($expiryUrl)->assertOk()->assertJsonPath('data.0.record_id', $order->id);
        $this->assertSame($outboxCount, DomainNotificationOutbox::count());
        DB::enableQueryLog();
        $this->get($expiryUrl)->assertOk();
        $writes = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn ($query) => preg_match('/^\s*(insert|update|delete|replace)\b/i', $query))
            // Browser authority records request limits in the database cache.
            ->reject(fn ($query) => preg_match('/\b(?:into|from|update) ["`]cache(?:_locks)?["`]/i', $query));
        DB::disableQueryLog();
        $this->assertCount(0, $writes, $writes->implode(PHP_EOL));

        $payment = Payment::create([
            'chapter_id' => $this->chapterId, 'so_id' => $order->id, 'so_reference' => $order->so_reference,
            'buyer_snapshot' => [], 'channel' => 'cash', 'payment_account_id' => (string) Str::uuid(),
            'payment_account_snapshot' => [], 'amount_php' => '100.00', 'buyer_paid_at' => now(),
            'submitted_by' => $this->salesOfficerId, 'submitted_by_json' => [], 'submitted_at' => now(),
        ]);
        $obligation = FinancialResolutionObligation::create([
            'chapter_id' => $this->chapterId, 'so_id' => $order->id, 'kind' => 'funded_so_cancellation',
            'amount_php' => '100.00', 'or_ids' => [], 'reason' => 'Cancelled commitment', 'created_at' => now(),
        ]);
        $this->asBrowserOfficer($this->financeId)->get("$url?alert_type=so_payment_verification_pending")
            ->assertOk()->assertJsonPath('data.0.record_id', $payment->id);
        $this->get("$url?alert_type=so_financial_resolution_pending")
            ->assertOk()->assertJsonPath('data.0.record_id', $obligation->id);
        $payment->update(['status' => 'verified']);
        DB::table('financial_resolution_obligations')->where('id', $obligation->id)->update(['status' => 'resolved']);
        $this->get("$url?alert_type=so_financial_resolution_pending")->assertOk()->assertJsonCount(0, 'data');
        $this->get("$url?alert_type=so_payment_verification_pending")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_targeted_reservation_excludes_ineligible_lots_and_updates_stock_views_without_double_subtraction(): void
    {
        $saleLot = $this->postLot('LOT-SALE', 6);
        $internalDonationLot = $this->postLot('LOT-DON-INT', 5, 'USABLE', 'STOCKROOM', [
            'restriction_state' => 'bounded',
            'restrictions_json' => [
                'state' => 'bounded', 'allowed_uses' => ['internal_use'], 'event_ids' => [],
                'requesting_unit_ids' => [], 'effective_from' => null, 'effective_until' => null,
                'interpretation_id' => null, 'source_condition_reference' => 'Internal only',
            ],
        ]);
        $uninterpretedLot = $this->postLot('LOT-UNINTERP', 4, 'USABLE', 'STOCKROOM', ['restriction_state' => 'uninterpreted']);
        $quarantineLot = $this->postLot('LOT-QUAR', 3, 'QUARANTINE', 'STOCKROOM');
        $boothLot = $this->postLot('LOT-BOOTH', 2, 'USABLE', 'BOOTH');

        // Hold 2 units [0, 2) on $saleLot -> 4 free sale-eligible units remain [2, 6)
        $hold = StockHold::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId,
            'reason_code' => 'audit_hold', 'reason' => 'Audit count hold', 'status' => 'active',
            'placed_by_user_id' => $this->inventoryId, 'version' => 1,
        ]);
        StockHoldRange::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $this->chapterId, 'hold_id' => $hold->id,
            'lot_id' => $saleLot->id, 'basis_segment_id' => $saleLot->basis_segment_id,
            'offset_quantity' => '0', 'quantity' => '2',
        ]);

        $so = $this->seedApprovedOrder('5');
        $lineId = $so->lines->first()->id;

        // Selecting an internal_use donation lot or uninterpreted/quarantine/booth lot fails cleanly
        foreach ([$internalDonationLot->id, $uninterpretedLot->id, $quarantineLot->id, $boothLot->id] as $badLotId) {
            $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
                ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/reservations", [
                    'expected_version' => 1,
                    'expected_material_version' => 1,
                    'mode' => 'targeted',
                    'targets' => [['so_line_id' => $lineId, 'preferred_lot_ids' => [$badLotId]]],
                ])
                ->assertConflict()
                ->assertJsonPath('error.code', 'reservation_ineligible');
        }

        // Targeting $saleLot reserves the 4 free units [2, 6) and leaves 1 shortage
        $res = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/reservations", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'mode' => 'targeted',
                'targets' => [['so_line_id' => $lineId, 'preferred_lot_ids' => [$saleLot->id]]],
            ])
            ->assertOk()
            ->assertJsonPath('data.lines.0.reserved_quantity', '4')
            ->assertJsonPath('data.lines.0.shortage_quantity', '1')
            ->assertJsonPath('data.reservations.0.intervals.0.lot_id', $saleLot->id)
            ->assertJsonPath('data.reservations.0.intervals.0.offset_quantity', '2')
            ->assertJsonPath('data.reservations.0.intervals.0.quantity', '4')
            ->json('data');

        $this->assertEqualsCanonicalizing([
            'reservation_id', 'so_id', 'so_line_id', 'variant_id', 'unit_id', 'quantity_scale',
            'status', 'quantity', 'consumed_quantity', 'released_quantity', 'intervals',
            'source_lot_condition', 'source_lot_custody', 'excluded_non_saleable_lot_ids',
            'rsv_01_expires_at', 'created_at', 'updated_at',
        ], array_keys($res['reservations'][0]));

        // Verify StockViewQueryService keeps so_reserved separate from rf_reserved & blocked_reserved, with zero double subtraction
        $views = app(StockViewQueryService::class)->getRawMetrics($this->chapterId, $this->variantId, 'sale');
        $this->assertSame(4.0, $views['so_reserved']);
        $this->assertSame(0.0, $views['rf_reserved']);
        $this->assertSame(0.0, $views['blocked_reserved']);
        $this->assertSame(0.0, $views['available_to_allocate']);
        $this->assertSame(2.0, $views['booth_custody']);
        $this->assertSame(3.0, $views['quarantine_or_rejected']);
    }

    public function test_acceptance_with_paper_evidence_redaction_replacement_guard_and_communications_same_version(): void
    {
        $this->postLot('LOT-PARTIAL', 3);
        $so = $this->seedApprovedOrder('5');
        $lineId = $so->lines->first()->id;
        SalesOrderLine::findOrFail($lineId)->update(['approved_procurement_cost_php' => '200.00']);

        $candidates = "/api/v1/chapters/{$this->chapterId}/candidates/evidence?purpose=so_buyer_acceptance_evidence&record_id={$so->id}";
        $this->asBrowserOfficer($this->salesReviewerId)->get($candidates)
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');

        $line = $so->lines->first();
        $line->update(['demand_state' => 'backorder_pending_cost', 'canceled_quantity' => '5']);
        $this->asBrowserOfficer($this->salesReviewerId)->get($candidates)
            ->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $line->update(['demand_state' => 'unsplit', 'canceled_quantity' => '0']);

        $reserved = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/reservations", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'mode' => 'deterministic',
                'targets' => [],
            ])
            ->assertOk()
            ->json('data');

        [, $blob, $binding] = $this->storeReadyPaperEvidence(
            $this->chapterId,
            $this->salesOfficerId,
            'so_buyer_acceptance_evidence',
            $so->id,
            'Buyer Signed Backorder Conforme',
        );
        $ev = ['evidence_id' => $binding['evidence_id'], 'version_id' => $binding['version_id']];
        $sha = $blob->sha256_hash;

        $this->asBrowserOfficer($this->salesReviewerId)
            ->get($candidates.'&limit=1&q='.$ev['version_id'])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.evidence_id', $ev['evidence_id'])
            ->assertJsonPath('data.0.version_id', $ev['version_id']);

        $this->storeReadyPaperEvidence($this->chapterId, $this->salesOfficerId, 'so_buyer_acceptance_evidence', $so->id, 'Second signed copy');
        [$unready] = $this->storeReadyPaperEvidence($this->chapterId, $this->salesOfficerId, 'so_buyer_acceptance_evidence', $so->id, 'Unready copy');
        $unready->update(['technical_state' => 'invalid']);
        $cursor = $this->asBrowserOfficer($this->salesReviewerId)->get($candidates.'&limit=1')
            ->assertOk()->json('page.next_cursor');
        $this->assertNotNull($cursor);
        $next = $candidates.'&limit=1&cursor='.urlencode($cursor);
        $this->asBrowserOfficer($this->salesReviewerId)->get($next)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('page.next_cursor', null);

        $grant = DutyGrant::where('user_id', $this->salesReviewerId)->where('duty_code', 'SALES_REVIEWER')->firstOrFail();
        $grant->update(['status' => 'revoked']);
        $this->asBrowserOfficer($this->salesReviewerId)->get($next)
            ->assertForbidden()->assertJsonPath('error.code', 'duty_denied');
        $grant->update(['status' => 'active']);

        // Record backorder acceptance by SALES_REVIEWER -> recorded_by reflects reviewer (not preparer) & sets 48h RSV-04 expiry
        $accepted = $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/acceptance", [
                'expected_version' => $reserved['version'],
                'expected_material_version' => $reserved['material_version'],
                'decision' => 'backorder',
                'accepted_at' => '2026-11-26T09:00:00.000000Z',
                'channel' => 'in_person',
                'evidence_id' => $ev['evidence_id'],
                'evidence_version_id' => $ev['version_id'],
                'evidence_sha256' => $sha,
                'line_decisions' => [[
                    'so_line_id' => $lineId,
                    'accepted_available_quantity' => '3',
                    'accepted_backorder_quantity' => '2',
                    'declined_quantity' => '0',
                ]],
                'notes' => 'Signed conforme.',
            ])
            ->assertOk()
            ->assertJsonPath('data.acceptance_summary.recorded_by.user_id', $this->salesReviewerId)
            ->assertJsonPath('data.lines.0.rsv_04_funding_expires_at', '2026-11-28T09:00:00.000000Z')
            ->assertJsonPath('data.acceptance_summary.evidence_binding.bytes.evidence_id', $ev['evidence_id'])
            ->json('data');

        $this->sendRawMultipartPaper(
            "/api/v1/chapters/{$this->chapterId}/evidence/{$ev['evidence_id']}/versions",
            $this->salesOfficerId,
            (string) Str::uuid(),
            ['expected_version' => '1', 'reason' => 'Replacement for bound evidence'],
            [['filename' => 'replacement.pdf', 'media_type' => 'application/pdf', 'bytes' => $this->validPaperPdf('Replacement')]],
        )->assertConflict()->assertJsonPath('error.code', 'target_locked');

        // CHAPTER_HEAD lacks evidence.read -> evidence_binding is redacted on GET, replay, operation recovery, and 409 conflict current
        $this->asBrowserOfficer($this->headId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}")
            ->assertOk()
            ->assertJsonPath('data.acceptance_summary.evidence_binding', null);

        $headCancelKey = (string) Str::uuid();
        $this->asBrowserOfficer($this->headId, $headCancelKey)
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/cancel", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'reason' => 'Stale conflict redaction check',
                'cancel_line_ids' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'version_conflict')
            ->assertJsonPath('current.acceptance_summary.evidence_binding', null);

        $headAcceptKey = (string) Str::uuid();
        $soRedact = $this->seedApprovedOrder('5');
        $redactLineId = $soRedact->lines->first()->id;
        $redactLine = $soRedact->lines->first();
        $redactLine->update(['shortage_quantity' => '5', 'demand_state' => 'backorder_awaiting_acceptance']);

        [, $headBlob, $headBinding] = $this->storeReadyPaperEvidence(
            $this->chapterId,
            $this->salesOfficerId,
            'so_buyer_acceptance_evidence',
            $soRedact->id,
            'Buyer Signed Backorder Conforme',
        );
        $evHead = ['evidence_id' => $headBinding['evidence_id'], 'version_id' => $headBinding['version_id']];
        $headSha = $headBlob->sha256_hash;

        $this->asBrowserOfficer($this->headId, $headAcceptKey)
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soRedact->id}/acceptance", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'decision' => 'backorder',
                'accepted_at' => '2026-11-26T09:05:00.000000Z',
                'channel' => 'phone',
                'evidence_id' => $evHead['evidence_id'],
                'evidence_version_id' => $evHead['version_id'],
                'evidence_sha256' => $headSha,
                'line_decisions' => [[
                    'so_line_id' => $redactLineId,
                    'accepted_available_quantity' => '0',
                    'accepted_backorder_quantity' => '5',
                    'declined_quantity' => '0',
                ]],
                'notes' => 'Head records acceptance without evidence.read.',
            ])
            ->assertOk()
            ->assertJsonPath('data.lines.0.demand_state', 'backorder_pending_cost')
            ->assertJsonPath('data.lines.0.rsv_04_funding_expires_at', null)
            ->assertJsonPath('data.acceptance_summary.evidence_binding', null);

        // Replay & recovery by CHAPTER_HEAD also redact evidence_binding while SALES_OFFICER retains access on GET
        $this->asBrowserOfficer($this->headId, $headAcceptKey)
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soRedact->id}/acceptance", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'decision' => 'backorder',
                'accepted_at' => '2026-11-26T09:05:00.000000Z',
                'channel' => 'phone',
                'evidence_id' => $evHead['evidence_id'],
                'evidence_version_id' => $evHead['version_id'],
                'evidence_sha256' => $headSha,
                'line_decisions' => [[
                    'so_line_id' => $redactLineId,
                    'accepted_available_quantity' => '0',
                    'accepted_backorder_quantity' => '5',
                    'declined_quantity' => '0',
                ]],
                'notes' => 'Head records acceptance without evidence.read.',
            ])
            ->assertOk()
            ->assertHeader('X-Action-Replayed', 'true')
            ->assertJsonPath('data.acceptance_summary.evidence_binding', null);

        $this->asBrowserOfficer($this->headId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-operations/by-key?operation_name=recordSalesOrderAcceptance&action_key={$headAcceptKey}")
            ->assertOk()
            ->assertJsonPath('data.result.acceptance_summary.evidence_binding', null);

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders/{$soRedact->id}")
            ->assertOk()
            ->assertJsonPath('data.acceptance_summary.evidence_binding.bytes.evidence_id', $evHead['evidence_id']);

        $accepted = $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}")
            ->assertOk()
            ->json('data');
        $this->assertNotNull($accepted['acceptance_summary']['evidence_binding']);

        // Mismatched SHA-256 or missing evidence is rejected by CheckEvidenceBindingParticipant
        $soMismatch = $this->seedApprovedOrder('5');
        $mismatchLine = $soMismatch->lines->first();
        $mismatchLine->update(['shortage_quantity' => '5', 'demand_state' => 'backorder_awaiting_acceptance']);
        [$mismatchRecord, $mismatchBlob, $mismatchBinding] = $this->storeReadyPaperEvidence(
            $this->chapterId,
            $this->salesOfficerId,
            'so_buyer_acceptance_evidence',
            $soMismatch->id,
            'Different',
        );

        $candidateInput = [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'decision' => 'backorder',
            'accepted_at' => '2026-11-26T09:10:00.000000Z',
            'channel' => 'in_person',
            'evidence_id' => $mismatchBinding['evidence_id'],
            'evidence_version_id' => $mismatchBinding['version_id'],
            'evidence_sha256' => $mismatchBlob->sha256_hash,
            'line_decisions' => [[
                'so_line_id' => $mismatchLine->id,
                'accepted_available_quantity' => '0',
                'accepted_backorder_quantity' => '5',
                'declined_quantity' => '0',
            ]],
            'notes' => 'Candidate became unusable.',
        ];
        $acceptanceUrl = "/api/v1/chapters/{$this->chapterId}/sales-orders/{$soMismatch->id}/acceptance";
        $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())
            ->postJson($acceptanceUrl, array_replace($candidateInput, ['evidence_sha256' => str_repeat('0', 64)]))
            ->assertConflict()->assertJsonPath('error.code', 'evidence_mismatch');
        $grant->update(['status' => 'revoked']);
        $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())->postJson($acceptanceUrl, $candidateInput)
            ->assertForbidden()->assertJsonPath('error.code', 'duty_denied');
        $grant->update(['status' => 'active']);

        $mismatchRecord->update(['technical_state' => 'invalid']);
        $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())->postJson($acceptanceUrl, $candidateInput)
            ->assertConflict()->assertJsonPath('error.code', 'evidence_invalid')
            ->assertJsonPath('failed_intent_committed', false);
        $mismatchRecord->update(['technical_state' => 'ready']);

        $this->sendRawMultipartPaper(
            "/api/v1/chapters/{$this->chapterId}/evidence/{$mismatchRecord->id}/versions",
            $this->salesOfficerId,
            (string) Str::uuid(),
            ['expected_version' => '1', 'reason' => 'Clearer copy'],
            [['filename' => 'clearer.pdf', 'media_type' => 'application/pdf', 'bytes' => $this->validPaperPdf('Clearer copy')]],
        )->assertCreated();
        $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())->postJson($acceptanceUrl, $candidateInput)
            ->assertConflict()->assertJsonPath('error.code', 'evidence_mismatch');

        $this->asBrowserOfficer($this->salesReviewerId, (string) Str::uuid())
            ->postJson($acceptanceUrl, array_replace($candidateInput, ['evidence_id' => (string) Str::uuid()]))
            ->assertConflict()->assertJsonPath('error.code', 'evidence_missing');

        // Append-only communication logs at parent version without bumping SO version; receipt uses comm.version = 1 & committed_at > so.updated_at
        $commKey = (string) Str::uuid();
        $comm = $this->asBrowserOfficer($this->salesOfficerId, $commKey)
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/communications", [
                'expected_so_version' => $accepted['version'],
                'channel' => 'phone',
                'purpose' => 'reservation_expiry_notice',
                'outcome' => 'reached_confirmed',
                'communicated_at' => '2026-11-26T10:00:00.000000Z',
                'summary' => 'Reminded buyer of deposit cutoff.',
                'next_follow_up_at' => null,
            ])
            ->assertCreated()
            ->assertJsonPath('data.clears_expiry_alert', false)
            ->json('data');

        $this->assertEqualsCanonicalizing([
            'id', 'chapter_id', 'so_id', 'channel', 'purpose', 'outcome', 'communicated_at',
            'officer', 'summary', 'next_follow_up_at', 'clears_expiry_alert', 'version',
            'material_version', 'created_at',
        ], array_keys($comm));

        $commReceipt = $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-operations/by-key?operation_name=recordSalesOrderCommunication&action_key={$commKey}")
            ->assertOk()
            ->assertJsonPath('data.resource_kind', 'sales_order_communication')
            ->assertJsonPath('data.resource_id', $comm['id'])
            ->assertJsonPath('data.committed_version', 1)
            ->assertJsonPath('data.committed_material_version', 1)
            ->assertJsonPath('data.status_code', 201)
            ->json('data');

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}")
            ->assertOk()
            ->assertJsonPath('data.version', $accepted['version'])
            ->assertJsonPath('data.material_version', $accepted['material_version']);

        $this->asBrowserOfficer($this->salesOfficerId)
            ->get("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/communications")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        // Outbox events exist at parent SO version/material_version for both acceptance and communication, with committed_at === comm.created_at > accepted.updated_at
        $soEvents = DomainNotificationOutbox::where('event_name', 'stage3.sales-order.changed.v1')
            ->where('resource_id', $so->id)
            ->where('resource_version', (int) $accepted['version'])
            ->where('material_version', (int) $accepted['material_version'])
            ->get();
        $this->assertCount(2, $soEvents);
        $evPayloads = $soEvents->pluck('payload_json')->all();
        usort($evPayloads, fn (array $a, array $b) => $a['committed_at'] <=> $b['committed_at']);
        $lastEvPayload = $evPayloads[1];
        $this->assertSame($comm['created_at'], $lastEvPayload['committed_at']);
        $this->assertSame($commReceipt['committed_at'], $comm['created_at']);
        $this->assertGreaterThan($accepted['updated_at'], $lastEvPayload['committed_at']);

        $transitions = app(SoDemandTransitionService::class);
        $unpaid = SoStockReservation::where('so_line_id', $lineId)->where('status', 'reserved_unpaid')->sole();
        $this->travelTo($unpaid->rsv_01_expires_at);
        $this->assertTrue($transitions->expireUnpaidReservation($this->chapterId, $unpaid->id, $unpaid->rsv_01_expires_at)['expired']);

        foreach ([
            ['reservation_expiry_notice', 'reached_confirmed', true],
            ['overdue_pickup_followup', 'reached_confirmed', false],
            ['reservation_expiry_notice', 'unreachable_no_answer', true],
        ] as [$purpose, $outcome, $clearsAlert]) {
            $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
                ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/communications", [
                    'expected_so_version' => $accepted['version'],
                    'channel' => 'phone',
                    'purpose' => $purpose,
                    'outcome' => $outcome,
                    'communicated_at' => $unpaid->rsv_01_expires_at->format('Y-m-d\TH:i:s.u\Z'),
                    'summary' => 'Followed up with buyer.',
                    'next_follow_up_at' => null,
                ])
                ->assertCreated()
                ->assertJsonPath('data.clears_expiry_alert', $clearsAlert);
        }

        $fundingDeadline = CarbonImmutable::parse($accepted['lines'][0]['rsv_04_funding_expires_at']);
        $orId = (string) Str::uuid();
        $transitions->recordBackorderFundingProgress($this->chapterId, $lineId, '100.00', [$orId], $fundingDeadline->subMinute());

        $early = $transitions->expireBackorderFundingWindow($this->chapterId, $lineId, $fundingDeadline->subMicrosecond(), [$orId]);
        $this->assertSame('backorder_awaiting_deposit', $early->demand_state);
        $this->assertSame('2.000000', $early->accepted_backorder_quantity);
        $this->assertFalse(FinancialResolutionObligation::where('so_id', $so->id)->exists());

        $lapsed = $transitions->expireBackorderFundingWindow($this->chapterId, $lineId, $fundingDeadline, [$orId]);
        $this->assertSame('backorder_unfunded_lapsed', $lapsed->demand_state);
        $this->assertSame('0.000000', $lapsed->accepted_backorder_quantity);
        $obligation = FinancialResolutionObligation::where('so_id', $so->id)->where('so_line_id', $lineId)->sole();
        $this->assertSame('partial_deposit_unfunded_lapse', $obligation->kind);
        $this->assertSame('100.00', (string) $obligation->amount_php);
        $this->assertTrue($so->fresh()->blocks_so_closure);
    }

    public function test_replenishment_needs_isolates_funded_so_shortages_and_so_funded_inbound_and_cancel_flags_procurement(): void
    {
        // Two approved orders: one UNFUNDED backorder (5), one FUNDED backorder (4) with SO-funded RepF/PO (1)
        $unfundedSo = $this->seedApprovedOrder('5', '100.00');
        $unfundedLine = $unfundedSo->lines->first();
        $unfundedLine->update([
            'shortage_quantity' => '5',
            'accepted_backorder_quantity' => '5',
            'backordered_quantity' => 5,
            'demand_state' => 'backorder_awaiting_deposit',
        ]);

        // SO with 2 units reserved_unpaid (3) promoted to paid_protected via SoDemandTransitionService + 4 units funded backorder
        $this->postLot('LOT-PROT', 3);
        $fundedSo = $this->seedApprovedOrder('7', '200.00');
        $fundedLine = $fundedSo->lines->first();

        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$fundedSo->id}/reservations", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'mode' => 'deterministic',
                'targets' => [],
            ])
            ->assertOk();

        $fundingDeadline = now('UTC')->toImmutable()->addHours(48);
        $fundedLine->refresh();
        $fundedLine->update([
            'shortage_quantity' => '4',
            'accepted_backorder_quantity' => '4',
            'backordered_quantity' => 4,
            'approved_procurement_cost_php' => '400.00',
            'rsv_04_funding_expires_at' => $fundingDeadline,
            'demand_state' => 'backorder_awaiting_deposit',
        ]);

        $transitions = app(SoDemandTransitionService::class);
        $orId = (string) Str::uuid();
        $transitions->promotePaidProtectedReservations($this->chapterId, $fundedSo->id, [$fundedLine->id => '2'], $orId, now('UTC')->toImmutable());
        $transitions->recordBackorderFundingProgress($this->chapterId, $fundedLine->id, '400.00', [$orId], now('UTC')->toImmutable());

        $stillFunded = $transitions->expireBackorderFundingWindow($this->chapterId, $fundedLine->id, $fundingDeadline, [$orId]);
        $this->assertSame('backorder_funded', $stillFunded->demand_state);
        $this->assertSame('4.000000', $stillFunded->accepted_backorder_quantity);
        $this->assertFalse(FinancialResolutionObligation::where('so_id', $fundedSo->id)->exists());

        // Seed an open SO-funded RepF + PO for 1 unit of the backordered funded SO line
        $repf = Repf::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'repf_reference' => 'REPF-2026-000101',
            'status' => 'partially_ordered',
            'funding_source' => 'so_customer_funded',
            'urgency' => 'normal',
            'justification' => 'SO backorder procurement',
            'estimated_total_php' => '100.00',
            'prepared_by' => $this->purchasingId,
            'version' => 1,
            'material_version' => 1,
        ]);
        $repfLine = RepfLine::create([
            'id' => (string) Str::uuid(),
            'repf_id' => $repf->id,
            'line_number' => 1,
            'trigger_kind' => 'so_shortage',
            'item_id' => $this->itemId,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'so_id' => $fundedSo->id,
            'so_line_id' => $fundedLine->id,
            'funding_designation_ids' => [$orId],
            'requested_quantity' => '1',
            'ordered_quantity' => '1',
            'remaining_to_order_quantity' => '0',
            'estimated_unit_cost_php' => '100.00',
            'estimated_line_total_php' => '100.00',
            'net_need_breakdown' => ['gross_need' => '1'],
            'rf_material_version' => 1,
        ]);

        $po = PurchaseOrder::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'po_reference' => 'PO-2026-000101',
            'status' => 'issued',
            'version' => 1,
            'material_version' => 1,
            'repf_id' => $repf->id,
            'supplier_selection_id' => (string) Str::uuid(),
            'supplier' => ['name' => 'Supplier A'],
            'delivery_location' => $this->stockroomId,
            'expected_delivery_date' => '2026-12-01',
            'payment_and_delivery_terms' => 'COD',
            'total_amount_php' => '100.00',
            'prepared_by' => $this->purchasingId,
            'issued_at' => now()->subHour(),
        ]);
        PurchaseOrderLine::create([
            'id' => (string) Str::uuid(),
            'po_id' => $po->id,
            'repf_id' => $repf->id,
            'repf_line_id' => $repfLine->id,
            'variant_id' => $this->variantId,
            'unit_id' => $this->unitId,
            'quantity_scale' => 0,
            'so_id' => $fundedSo->id,
            'so_line_id' => $fundedLine->id,
            'ordered_quantity' => '1',
            'accepted_quantity' => '0',
            'rejected_or_disputed_quantity' => '0',
            'closed_short_quantity' => '0',
            'canceled_quantity' => '0',
            'outstanding_quantity' => '1',
            'unit_price_php' => '100.00',
            'line_total_php' => '100.00',
        ]);

        // Verify replenishment/needs exposes ONLY funded SO shortage (4), excludes unfunded (5), and isolates SO-funded PO inbound (1) from chapter RF/ROP inbound (0)
        $needs = $this->asBrowserOfficer($this->purchasingId)
            ->get("/api/v1/chapters/{$this->chapterId}/replenishment/needs?variant_id={$this->variantId}")
            ->assertOk()
            ->json('data.0');

        $this->assertSame('4', $needs['gross_funded_so_shortage_need']);
        $this->assertSame('1', $needs['open_so_funded_inbound_coverage']);
        $this->assertSame('3', $needs['uncovered_funded_so_shortage_quantity']);
        $this->assertSame('0', $needs['open_chapter_inbound_coverage']);
        $this->assertTrue($needs['unfunded_so_shortage_excluded']);
        $this->assertTrue($needs['so_funded_inbound_isolated_from_chapter_inbound']);

        $receiptLot = $this->postLot('LOT-PARTIAL-RECEIPT', 2);
        $receipt = app(ReserveSoStockParticipantInterface::class)->reserveSoStock([
            'chapter_id' => $this->chapterId,
            'actor_id' => $this->purchasingId,
            'so_id' => $fundedSo->id,
            'committed_at' => now('UTC')->toISOString(),
            'lines' => [[
                'so_line_id' => $fundedLine->id, 'variant_id' => $this->variantId, 'unit_id' => $this->unitId,
                'quantity_scale' => 0, 'requested_quantity' => '4', 'protection_mode' => 'replenished_backorder_protected',
                'preferred_lot_ids' => [$receiptLot->id],
            ]],
        ]);
        $this->assertSame('2', $receipt['line_outcomes'][0]['reserved_quantity']);
        $remaining = $this->asBrowserOfficer($this->purchasingId)
            ->get("/api/v1/chapters/{$this->chapterId}/replenishment/needs?variant_id={$this->variantId}")
            ->assertOk()->json('data.0');
        $this->assertSame('2', $remaining['gross_funded_so_shortage_need']);
        $this->assertSame('1', $remaining['open_so_funded_inbound_coverage']);
        $this->assertSame('1', $remaining['uncovered_funded_so_shortage_quantity']);
        $this->assertSame('0', $remaining['open_chapter_inbound_coverage']);

        // Cancel the funded SO (AC-20): releases the 1 unpaid RSV-01, preserves 2 paid-protected, flags RepF & PO, creates Stage 4 FinancialResolutionObligation
        $freshSo = $fundedSo->fresh();
        $cancelResp = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$fundedSo->id}/cancel", [
                'expected_version' => $freshSo->version,
                'expected_material_version' => $freshSo->material_version,
                'reason' => 'Buyer requested cancellation after funding.',
                'cancel_line_ids' => null,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.financial_resolution_status', 'pending_stage4_resolution')
            ->assertJsonPath('data.blocks_so_closure', true)
            ->json('data');

        $this->assertCount(1, $cancelResp['financial_resolution_obligations']);
        $this->assertEqualsCanonicalizing([
            'obligation_id', 'chapter_id', 'so_id', 'so_line_id', 'status', 'kind', 'amount_php',
            'or_ids', 'repf_id', 'po_id', 'linked_demand_canceled', 'blocks_so_closure',
            'read_only_in_stage3', 'reason', 'created_at',
        ], array_keys($cancelResp['financial_resolution_obligations'][0]));
        $this->assertSame('400.00', $cancelResp['financial_resolution_obligations'][0]['amount_php']);
        $this->assertTrue($cancelResp['financial_resolution_obligations'][0]['linked_demand_canceled']);

        $this->assertSame(0, SoStockReservation::where('so_id', $fundedSo->id)->where('status', 'reserved_unpaid')->count());
        $this->assertSame(1, SoStockReservation::where('so_id', $fundedSo->id)->where('status', 'reserved_paid_protected')->count());
        $this->assertTrue((bool) $repf->fresh()->linked_demand_canceled);
        $this->assertTrue((bool) $repfLine->fresh()->linked_demand_canceled);
        $this->assertTrue((bool) $po->fresh()->linked_demand_canceled);
        $this->assertSame(1, Stage2RecordHistory::where('record_kind', 'repf')->where('record_id', $repf->id)->where('event_type', 'linked_demand_canceled')->count());
        $this->assertSame(1, Stage2RecordHistory::where('record_kind', 'purchase_order')->where('record_id', $po->id)->where('event_type', 'linked_demand_canceled')->count());
        $this->assertSame(1, DomainNotificationOutbox::where('event_name', 'stage2.repf.changed.v1')->where('resource_id', $repf->id)->count());
        $this->assertSame(1, DomainNotificationOutbox::where('event_name', 'stage2.purchase-order.changed.v1')->where('resource_id', $po->id)->count());
        $this->assertSame(1, FinancialResolutionObligation::where('so_id', $fundedSo->id)->where('status', 'pending_stage4_resolution')->count());
    }

    public function test_funded_cancellation_records_verified_credit_and_receipt_ids(): void
    {
        $order = $this->seedApprovedOrder('5');
        $line = $order->lines->firstOrFail();
        $second = $line->replicate()->fill(['line_number' => 2]);
        $second->save();
        $chapter = ['chapter_id' => $this->chapterId];
        $payment = (string) Str::uuid();
        $reference = 'OR-2026-000001';
        $actor = ['user_id' => $this->salesOfficerId, 'display_name' => 'Sales officer'];
        DB::table('payments')->insert($chapter + [
            'id' => $payment, 'so_id' => $order->id, 'so_reference' => $order->so_reference,
            'status' => 'verified', 'amount_php' => '200.00', 'or_reference' => $reference,
            'buyer_snapshot' => json_encode($order->buyer_snapshot), 'channel' => 'cash',
            'payment_account_id' => (string) Str::uuid(), 'payment_account_snapshot' => '{}',
            'buyer_paid_at' => now(), 'submitted_at' => now(), 'verified_at' => now(),
            'submitted_by' => $this->salesOfficerId, 'submitted_by_json' => json_encode($actor),
        ]);
        DB::table('payment_credit_allocations')->insert($chapter + [
            'id' => (string) Str::uuid(), 'payment_id' => $payment, 'so_id' => $order->id, 'so_line_id' => $line->id,
            'or_reference' => $reference, 'purpose' => 'release_coverage',
            'amount_php' => '140.00', 'consumed_release_coverage_php' => '40.00', 'unconsumed_release_coverage_php' => '100.00',
            'allocated_by' => $this->salesOfficerId, 'allocated_by_json' => json_encode($actor), 'allocated_at' => now(),
        ]);
        $url = "/api/v1/chapters/{$this->chapterId}/sales-orders/{$order->id}/cancel";
        $cancel = fn (int $version, ?array $lineIds) => $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson($url, [
                'expected_version' => $version, 'expected_material_version' => $version,
                'reason' => 'Buyer canceled after verification.', 'cancel_line_ids' => $lineIds,
            ]);
        $cancel(1, [$second->id])->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.blocks_so_closure', true)
            ->assertJsonCount(1, 'data.financial_resolution_obligations');
        $cancel(2, [$second->id])->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        DB::table('payment_credit_allocations')->where('payment_id', $payment)->update(['amount_php' => '200.00', 'unconsumed_release_coverage_php' => '160.00']);
        $obligations = $cancel(2, null)->assertOk()->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.blocks_so_closure', true)
            ->assertJsonCount(2, 'data.financial_resolution_obligations')
            ->json('data.financial_resolution_obligations');

        $this->assertSame('100.00', collect($obligations)->firstWhere('so_line_id', $line->id)['amount_php']);
        $this->assertSame('60.00', collect($obligations)->firstWhere('so_line_id', null)['amount_php']);
        foreach ($obligations as $obligation) {
            $this->assertSame([$payment], $obligation['or_ids']);
            $this->assertTrue($obligation['read_only_in_stage3']);
            $this->assertTrue($obligation['blocks_so_closure']);
        }
    }

    public function test_review_picker_filters_duties_and_independence_before_pagination(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $first = $this->seedApprovedOrder('1');
        $other = $this->seedApprovedOrder('1');
        $self = $this->seedApprovedOrder('1');
        $approved = $this->seedApprovedOrder('1');
        foreach ([$first, $other, $self, $approved] as $order) {
            $order->update(['notes' => 'Parish preorder']);
        }
        $first->update(['status' => 'pending_review', 'created_at' => now()->subDay()]);
        $other->update(['status' => 'pending_review']);
        $self->update(['status' => 'pending_review', 'prepared_by' => $this->salesReviewerId]);
        $invoice = "/api/v1/chapters/{$this->chapterId}/sales-orders?eligible_for=invoice";
        $this->asBrowserOfficer($this->salesOfficerId)->get($invoice)->assertOk()->assertJsonCount(0, 'data');
        $approved->lines()->update(['demand_state' => 'reserved_unpaid']);
        $this->asBrowserOfficer($this->salesOfficerId)->get($invoice)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $approved->id);
        $this->asBrowserOfficer($this->purchasingId)->get($invoice)->assertOk()->assertJsonCount(0, 'data');

        $url = "/api/v1/chapters/{$this->chapterId}/sales-orders?eligible_for=review&limit=1";
        $this->asBrowserOfficer($this->salesOfficerId)->get($url)->assertOk()->assertJsonCount(0, 'data');
        $pageUrl = $url.'&q=PARISH';
        $page = $this->asBrowserOfficer($this->salesReviewerId)->get($pageUrl)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $other->id);
        $next = $pageUrl.'&cursor='.rawurlencode($page->json('page.next_cursor'));
        $this->asBrowserOfficer($this->salesReviewerId)->get($next)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('page.next_cursor', null);
        DutyGrant::where('user_id', $this->salesReviewerId)->where('duty_code', 'SALES_REVIEWER')
            ->firstOrFail()->replicate()->fill(['duty_code' => 'SALES_OFFICER'])->save();
        DutyGrant::where('user_id', $this->salesReviewerId)->where('duty_code', 'SALES_REVIEWER')
            ->update(['status' => 'revoked']);
        $this->asBrowserOfficer($this->salesReviewerId)->get($next)->assertConflict()->assertJsonPath('error.code', 'snapshot_stale');
        $this->asBrowserOfficer($this->salesReviewerId)->get($pageUrl)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_acceptance_rejects_excess_and_releases_only_declined_intervals(): void
    {
        $this->postLot('LOT-ACCEPTANCE', 6);
        $so = $this->seedApprovedOrder('4');
        $first = $so->lines->firstOrFail();
        $second = $first->replicate()->fill(['line_number' => 2]);
        $second->save();
        $url = "/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}";
        $post = fn (string $suffix, array $body) => $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson($url.$suffix, $body);
        $post('/reservations', [
            'expected_version' => 1, 'expected_material_version' => 1, 'mode' => 'targeted',
            'targets' => [['so_line_id' => $first->id, 'preferred_lot_ids' => [(string) Str::uuid()], '~/' => true]],
        ])->assertUnprocessable()->assertJsonPath('error.code', 'invalid_input')
            ->assertJsonPath('error.fields.0.code', 'unexpected_field')
            ->assertJsonPath('error.fields.0.pointer', '/targets/0/~0~1');
        $split = $post('/reservations', [
            'expected_version' => 1, 'expected_material_version' => 1, 'mode' => 'deterministic', 'targets' => [],
        ])->assertOk()->json('data');
        $body = [
            'expected_version' => $split['version'], 'expected_material_version' => $split['material_version'],
            'accepted_at' => '2026-11-26T09:00:00.000000Z', 'channel' => 'phone', 'notes' => null,
            'evidence_id' => null, 'evidence_version_id' => null, 'evidence_sha256' => null,
        ];
        $line = [
            'so_line_id' => $first->id, 'accepted_available_quantity' => '2',
            'accepted_backorder_quantity' => '0', 'declined_quantity' => '2',
        ];
        foreach ([
            ['full', $line],
            ['decline', $line],
            ['partial', array_replace($line, ['accepted_available_quantity' => '2.0'])],
            ['backorder', array_replace($line, ['accepted_backorder_quantity' => '2', 'declined_quantity' => '0'])],
        ] as [$decision, $lineDecision]) {
            $post('/acceptance', $body + ['decision' => $decision, 'line_decisions' => [$lineDecision]])
                ->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        }
        $post('/acceptance', $body + ['decision' => 'partial', 'line_decisions' => [$line + ['a/~b' => true]]])
            ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_input')
            ->assertJsonPath('error.fields.0.code', 'unexpected_field')
            ->assertJsonPath('error.fields.0.pointer', '/line_decisions/0/a~1~0b');
        $post('/acceptance', $body + ['decision' => 'partial', 'line_decisions' => [$line]])
            ->assertOk()->assertJsonPath('data.lines.0.reserved_quantity', '2')
            ->assertJsonPath('data.lines.0.canceled_quantity', '2')
            ->assertJsonPath('data.lines.0.rsv_01_expires_at', $split['lines'][0]['rsv_01_expires_at'])
            ->assertJsonPath('data.lines.1.reserved_quantity', '2');
        $so->refresh();
        $post('/acceptance', array_replace($body, [
            'expected_version' => $so->version, 'expected_material_version' => $so->material_version,
        ]) + ['decision' => 'decline', 'line_decisions' => [array_replace($line, [
            'so_line_id' => $second->id, 'accepted_available_quantity' => '0', 'declined_quantity' => '4',
        ])]])->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.lines.0.reserved_quantity', '2')->assertJsonPath('data.lines.1.demand_state', 'canceled');
    }

    public function test_transition_guards_object_as_list_validation_and_partially_fulfilled_decline(): void
    {
        $this->postLot('LOT-GUARD', 2);
        $so = $this->seedApprovedOrder('5');
        $line = $so->lines->first();

        // Object-as-list JSON payloads return 422 invalid_type instead of passing array rules
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/cancel", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'reason' => 'Object list check',
                'cancel_line_ids' => (object) ['0' => $line->id],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'invalid_input')
            ->assertJsonPath('error.fields.0.code', 'invalid_type');

        // Acceptance cannot bypass stock split on an unsplit line
        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/acceptance", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'decision' => 'decline',
                'accepted_at' => '2026-11-26T09:00:00.000000Z',
                'channel' => 'phone',
                'evidence_id' => null,
                'evidence_version_id' => null,
                'evidence_sha256' => null,
                'line_decisions' => [[
                    'so_line_id' => $line->id,
                    'accepted_available_quantity' => '0',
                    'accepted_backorder_quantity' => '0',
                    'declined_quantity' => '5',
                ]],
                'notes' => null,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'invalid_transition');

        // After stock split (reserved_unpaid), repeat deterministic reserveSalesOrderStock cannot run on non-unsplit/non-expired line
        $reserved = $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/reservations", [
                'expected_version' => 1,
                'expected_material_version' => 1,
                'mode' => 'deterministic',
                'targets' => [],
            ])
            ->assertOk()
            ->json('data');

        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/reservations", [
                'expected_version' => $reserved['version'],
                'expected_material_version' => $reserved['material_version'],
                'mode' => 'deterministic',
                'targets' => [],
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'reservation_ineligible');

        // Partially fulfilled order declining remaining unfulfilled units keeps top-level status as partially_fulfilled per x-stage3-so-transitions
        $so->refresh();
        $so->update(['status' => 'partially_fulfilled']);
        $line->refresh();
        $line->update([
            'fulfilled_quantity' => '2',
            'delivered_quantity' => 2,
            'reserved_quantity' => '0',
            'shortage_quantity' => '3',
            'demand_state' => 'backorder_awaiting_acceptance',
        ]);

        $this->asBrowserOfficer($this->salesOfficerId, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$this->chapterId}/sales-orders/{$so->id}/acceptance", [
                'expected_version' => $reserved['version'],
                'expected_material_version' => $reserved['material_version'],
                'decision' => 'decline',
                'accepted_at' => '2026-11-26T09:10:00.000000Z',
                'channel' => 'phone',
                'evidence_id' => null,
                'evidence_version_id' => null,
                'evidence_sha256' => null,
                'line_decisions' => [[
                    'so_line_id' => $line->id,
                    'accepted_available_quantity' => '0',
                    'accepted_backorder_quantity' => '0',
                    'declined_quantity' => '3',
                ]],
                'notes' => 'Buyer declined remaining backorder after initial fulfillment.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'partially_fulfilled')
            ->assertJsonPath('data.lines.0.demand_state', 'canceled');
    }
}
