<?php

namespace Tests\Feature\Stage2;

use App\Http\Resources\BuyerResource;
use App\Models\ActionReceipt;
use App\Models\AuditLog;
use App\Models\Buyer;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\DomainNotificationOutbox;
use App\Models\Donation;
use App\Models\InventoryLot;
use App\Models\OpeningRm;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PolicyRecord;
use App\Models\PurchaseOrderLine;
use App\Models\ReferenceSequence;
use App\Models\Repf;
use App\Models\RepfLine;
use App\Models\RfReservationAllocation;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoReservationLotInterval;
use App\Models\SoStockReservation;
use App\Models\User;
use App\Services\Inventory\PhysicalPostingService;
use App\Services\Inventory\StockViewQueryService;
use App\Services\Sales\SoDemandTransitionService;
use App\Services\Shared\CanonicalJson;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\Feature\Stage3B\CustomerReleaseFixtures;
use Tests\TestCase;

class Stage2MysqlConcurrencyTest extends TestCase
{
    use AuthenticatesBrowserOfficer, CustomerReleaseFixtures, DatabaseTruncation;

    private string $origin = 'https://stage2-concurrency.example.invalid';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires real MySQL connection.');
        }

        $this->browserOrigin = $this->origin;
        config(['app.url' => $this->origin]);
        app('url')->useOrigin($this->origin);
        app('url')->forceScheme('https');
    }

    public function test_concurrent_rf_and_so_reservations_share_one_lot_without_overlap(): void
    {
        $ctx = $this->seedChapterContext();
        $chapterId = $ctx['chapter']->id;
        $actor = $ctx['inventory']->id;
        $variantId = $ctx['variant']->id;
        $unitId = $ctx['unit']->id;
        $base = "/api/v1/chapters/{$chapterId}";
        $rf = $this->createAndApproveRf($ctx, '4');
        app(PhysicalPostingService::class)->createPosting($chapterId, 'IPC', (string) Str::uuid(), $actor, [[
            'variant_id' => $variantId, 'unit_id' => $unitId, 'location_id' => $ctx['location']->id,
            'condition' => 'USABLE', 'custody' => 'STOCKROOM', 'lot_code' => 'SHARED-LOT', 'quantity' => 8,
        ]]);
        $lot = InventoryLot::where('chapter_id', $chapterId)->sole();
        $rfVersions = [
            'expected_rf_version' => $rf['version'],
            'expected_rf_material_version' => $rf['material_version'],
            'expected_rf_progress_version' => $rf['progress_version'],
        ];
        $prep = $this->asBrowserOfficer($actor, (string) Str::uuid())
            ->postJson("{$base}/internal-rfs/{$rf['id']}/reservation-preparations", $rfVersions + [
                'rf_line_id' => $rf['lines'][0]['id'],
                'targets' => [[
                    'stock_lot_id' => $lot->id, 'basis_segment_id' => $lot->basis_segment_id,
                    'offset_quantity' => '0', 'quantity' => '4',
                    'expected_lot_material_version' => $lot->material_version, 'expected_stock_version' => $lot->stock_version,
                ]],
                'override_policy_id' => null, 'reason' => 'Reserve the lower half of the shared lot',
            ])->assertCreated()->json('data.resource_id');

        $buyer = Buyer::create([
            'chapter_id' => $chapterId, 'buyer_type' => 'external', 'status' => 'active',
            'name' => 'Race Buyer', 'display_name' => 'Race Buyer', 'created_by' => $actor,
        ]);
        $so = SalesOrder::create([
            'chapter_id' => $chapterId, 'buyer_id' => $buyer->id, 'buyer_snapshot' => BuyerResource::snapshot($buyer),
            'so_number' => 'SO-RACE', 'so_reference' => 'SO-RACE', 'status' => 'approved', 'order_kind' => 'standard',
            'price_policy_status' => 'bound_from_stage1_price', 'prepared_by' => $actor, 'created_by' => $actor,
        ]);
        SalesOrderLine::create([
            'so_id' => $so->id, 'line_number' => 1, 'variant_id' => $variantId, 'unit_id' => $unitId,
            'quantity_scale' => 0, 'ordered_quantity' => '4', 'demand_state' => 'unsplit', 'unit_price' => 100,
            'line_total' => 400, 'approved_unit_price_php' => '100', 'effective_unit_price_php' => '100', 'line_net_php' => '400',
        ]);

        $jobs = [];
        foreach ([
            ["{$base}/internal-rfs/{$rf['id']}/reservation-preparations/{$prep}/commit", $rfVersions + ['expected_preparation_version' => 1]],
            ["{$base}/sales-orders/{$so->id}/reservations", [
                'expected_version' => 1, 'expected_material_version' => 1, 'mode' => 'deterministic', 'targets' => [],
            ]],
        ] as [$path, $body]) {
            $session = $this->browserSessionFor($actor);
            $jobs[] = [
                'origin' => $this->origin, 'path' => $path, 'body' => $body,
                'token' => $session['token'], 'csrf' => $session['csrf'], 'action_key' => (string) Str::uuid(),
            ];
        }

        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM inventory_lots WHERE id = ? FOR UPDATE', [$lot->id], $jobs, queueInOrder: true,
        );

        $this->assertGreaterThanOrEqual(2, $waiters);
        $this->assertSame([201, 200], array_column($results, 'status'), json_encode($results));
        $rfRange = RfReservationAllocation::where('lot_id', $lot->id)->sole();
        $soRange = SoReservationLotInterval::where('lot_id', $lot->id)->sole();
        $this->assertSame([0.0, 4.0], [(float) $rfRange->offset_quantity, (float) $rfRange->quantity]);
        $this->assertSame([4.0, 4.0], [(float) $soRange->offset_quantity, (float) $soRange->quantity]);
        $metrics = app(StockViewQueryService::class)->getRawMetrics($chapterId, $variantId, 'sale');
        $this->assertSame(4.0, $metrics['rf_reserved']);
        $this->assertSame(4.0, $metrics['so_reserved']);
        $this->assertSame(0.0, $metrics['available_to_allocate']);

        $reservation = SoStockReservation::findOrFail($soRange->so_reservation_id);
        $transitions = app(SoDemandTransitionService::class);
        foreach ([
            'expireUnpaidReservation' => $reservation->id,
            'expireBackorderFundingWindow' => $reservation->so_line_id,
        ] as $method => $id) {
            try {
                $transitions->{$method}($chapterId, $id, $reservation->rsv_01_expires_at);
                $this->fail("{$method} ran without a caller transaction.");
            } catch (LogicException $exception) {
                $this->assertSame('Sales Order deadline transitions require an active transaction.', $exception->getMessage());
            }
        }
        $expired = DB::transaction(fn () => $transitions
            ->expireUnpaidReservation($chapterId, $reservation->id, $reservation->rsv_01_expires_at));
        $this->assertTrue($expired['expired']);
        $this->assertSame($rfRange->getAttributes(), $rfRange->fresh()->getAttributes());
        $metrics = app(StockViewQueryService::class)->getRawMetrics($chapterId, $variantId, 'sale');
        $this->assertSame(4.0, $metrics['rf_reserved']);
        $this->assertSame(0.0, $metrics['so_reserved']);
        $this->assertSame(4.0, $metrics['available_to_allocate']);
    }

    #[TestWith([false], 'chapter RF')]
    #[TestWith([true], 'funded SO')]
    public function test_concurrent_repf_submissions_serialize_without_duplicate_supply_coverage(bool $funded): void
    {
        $ctx = $this->seedChapterContext();
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";
        $rf = $funded ? null : $this->createAndApproveRf($ctx, '10');
        $funding = $funded ? $this->fundedRepfSource($ctx) : [];

        $repfBody = [
            'funding_source' => $funded ? 'buyer_or_deposit' : 'chapter_funds',
            'urgency' => 'normal',
            'justification' => 'Concurrent RepF race',
            'lines' => [[
                ...$funding,
                'trigger_kind' => $funded ? 'so_shortage' : 'rf_shortage',
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'rf_id' => $rf['id'] ?? null,
                'rf_line_id' => $rf['lines'][0]['id'] ?? null,
                'requested_quantity' => '10',
                'estimated_unit_cost_php' => '10.00',
                'needed_by' => null,
                'additional_purchase_reason' => null,
                'notes' => null,
            ]],
        ];

        if ($funded) {
            $repfBody['funding_source'] = 'mixed';
            $repfBody['lines'][] = array_replace($repfBody['lines'][0], [
                'trigger_kind' => 'rop_replenishment',
                'so_id' => null, 'so_line_id' => null, 'funding_designation_ids' => [],
                'requested_quantity' => '2',
            ]);
            $bad = $repfBody;
            $bad['lines'][0]['funding_designation_ids'] = [(string) Str::uuid()];
            $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())
                ->postJson("{$base}/repfs", $bad)->assertConflict()->assertJsonPath('error.code', 'so_funding_gate_unmet');

            $line = SalesOrderLine::findOrFail($funding['so_line_id']);
            foreach ([
                ['accepted_backorder_quantity' => 0, 'demand_state' => 'backorder_awaiting_acceptance'],
                ['approved_procurement_cost_php' => null],
                ['approved_procurement_cost_php' => '110.00'],
                ['demand_state' => 'backorder_cost_review_required'],
                ['demand_state' => 'backorder_unfunded_lapsed'],
            ] as $changes) {
                $original = array_intersect_key($line->getAttributes(), $changes);
                $line->update($changes);
                $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())
                    ->postJson("{$base}/repfs", $repfBody)->assertConflict()->assertJsonPath('error.code', 'so_funding_gate_unmet');
                $line->update($original);
            }
        }

        $repf1 = $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->postJson("{$base}/repfs", $repfBody)->assertCreated()->json('data.result.id');
        $repf2 = $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->postJson("{$base}/repfs", $repfBody)->assertCreated()->json('data.result.id');

        $s1 = $this->browserSessionFor($ctx['inventory']->id);
        $s2 = $this->browserSessionFor($ctx['inventory']->id);

        [$results, $waiters] = $this->runOverlappingWorkers(
            $funded ? 'SELECT id FROM sales_orders WHERE id = ? FOR UPDATE'
                : 'SELECT chapter_id FROM chapter_variant_procurement_guards WHERE chapter_id = ? AND variant_id = ? FOR UPDATE',
            $funded ? [$funding['so_id']] : [$ctx['chapter']->id, $ctx['variant']->id],
            [
                [
                    'origin' => $this->origin,
                    'path' => "{$base}/repfs/{$repf1}/submit",
                    'token' => $s1['token'],
                    'csrf' => $s1['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => ['expected_version' => 1, 'expected_material_version' => 1],
                ],
                [
                    'origin' => $this->origin,
                    'path' => "{$base}/repfs/{$repf2}/submit",
                    'token' => $s2['token'],
                    'csrf' => $s2['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => ['expected_version' => 1, 'expected_material_version' => 1],
                ],
            ]
        );

        $this->assertGreaterThanOrEqual(2, $waiters, 'Both submitRepf workers must overlap on the shared demand or variant lock. '.json_encode($results));
        $statuses = [$results[0]['status'], $results[1]['status']];
        sort($statuses);
        $this->assertSame([200, 409], $statuses, json_encode($results));
        $loser = $results[0]['status'] === 409 ? $results[0] : $results[1];
        $this->assertSame('duplicate_supply_coverage', $loser['body']['error']['code'] ?? null);
        $this->assertSame(1, (int) ReferenceSequence::where('chapter_id', $ctx['chapter']->id)->where('document_kind', 'REPF')->value('last_sequence'));

        if ($funded) {
            $id = $results[0]['status'] === 200 ? $repf1 : $repf2;
            $approve = ['expected_version' => 2, 'expected_material_version' => 1, 'decision' => 'approve', 'reason' => null];
            $payment = Payment::where('so_id', $funding['so_id'])->sole();
            $payment->update(['grants_funding_authority' => false]);
            $this->asBrowserOfficer($ctx['budget_approver']->id, (string) Str::uuid())
                ->postJson("{$base}/repfs/{$id}/budget-review", $approve)
                ->assertConflict()->assertJsonPath('error.code', 'so_funding_gate_unmet');
            $payment->update(['grants_funding_authority' => true]);
            $this->asBrowserOfficer($ctx['budget_approver']->id, (string) Str::uuid())
                ->postJson("{$base}/repfs/{$id}/budget-review", $approve)->assertOk()
                ->assertJsonPath('data.result.funding_source', 'mixed')
                ->assertJsonPath('data.result.chapter_funds_total_php', '20.00')
                ->assertJsonPath('data.result.buyer_or_deposit_total_php', '100.00')
                ->assertJsonPath('data.result.lines.1.so_funding_attribution', null)
                ->assertJsonPath('data.result.so_funding_gate_verified', true)
                ->assertJsonPath('data.result.lines.0.so_funding_attribution.verified_or_references', ['OR-REPF']);
            $this->asBrowserOfficer($ctx['inventory']->id)
                ->get("{$base}/repfs/{$id}/versions/3")->assertOk()
                ->assertJsonPath('data.lines.0.so_funding_attribution.funding_designation_ids', $funding['funding_designation_ids']);
            $this->assertDatabaseCount('payments', 1);
            $this->assertDatabaseHas('payment_credit_allocations', [
                'id' => $funding['funding_designation_ids'][0], 'consumed_release_coverage_php' => '0.00',
            ]);
        }
    }

    #[TestWith(['deadline', true, true], 'timely funding survives an earlier deadline run')]
    #[TestWith(['deadline', true, false], 'timely funding permits issuance before the deadline worker')]
    #[TestWith(['deadline', false, false], 'issuance at the exact deadline rejects insufficient funding')]
    #[TestWith(['deadline', false, true], 'deadline wins before issuance')]
    #[TestWith(['cancel', true, false], 'commitment wins before cancellation')]
    #[TestWith(['cancel', true, true], 'cancellation wins before commitment')]
    public function test_funded_purchase_order_races(string $competitor, bool $funded, bool $competitorFirst): void
    {
        $ctx = $this->seedChapterContext();
        $source = $this->fundedRepfSource($ctx);
        [$po, $poLine] = $this->createPendingApprovalPo($ctx, '4', '10.00', $source);
        $chapter = $ctx['chapter']->id;
        $base = "/api/v1/chapters/{$chapter}";
        $poPath = "{$base}/purchase-orders/{$po['id']}";
        $so = SalesOrder::findOrFail($source['so_id']);
        $line = SalesOrderLine::findOrFail($source['so_line_id']);
        $deadline = now('UTC')->addMinute()->toImmutable();
        $line->update(['rsv_04_funding_expires_at' => $deadline]);
        if (! $funded) {
            $line->update(['demand_state' => 'backorder_awaiting_deposit', 'verified_designated_funding_php' => '0.00']);
            PaymentCreditAllocation::whereKey($source['funding_designation_ids'][0])->update(['amount_php' => '40.00']);
        }

        $approver = $ctx['budget_approver'];
        $session = $this->browserSessionFor($approver->id);
        $approval = [
            'origin' => $this->origin, 'now' => $deadline->toISOString(),
            'path' => "$poPath/approve", 'token' => $session['token'], 'csrf' => $session['csrf'],
            'action_key' => (string) Str::uuid(),
            'body' => ['expected_version' => 2, 'expected_material_version' => 1, 'approval_notes' => null],
        ];
        $other = ['origin' => $this->origin];
        if ($competitor === 'deadline') {
            $other['deadline_options'] = [
                '--chapter' => $chapter, '--so' => [$so->id], '--evaluated-at' => $deadline->toISOString(), '--json' => true,
            ];
        } else {
            $sales = $this->officer($ctx['chapter'], ['SALES_OFFICER']);
            $session = $this->browserSessionFor($sales->id);
            $other += [
                'path' => "{$base}/sales-orders/{$so->id}/cancel", 'token' => $session['token'], 'csrf' => $session['csrf'],
                'action_key' => (string) Str::uuid(),
                'body' => [
                    'expected_version' => $so->version, 'expected_material_version' => $so->material_version,
                    'reason' => 'Buyer canceled the accepted demand.', 'cancel_line_ids' => null,
                ],
            ];
        }

        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM sales_orders WHERE id = ? FOR UPDATE',
            [$so->id], $competitorFirst ? [$other, $approval] : [$approval, $other], queueInOrder: true,
        );
        $this->assertSame(2, $waiters, json_encode($results));
        $issue = $results[(int) $competitorFirst];
        if ($competitor === 'cancel') {
            $this->assertSame(200, $results[(int) ! $competitorFirst]['status'], json_encode($results));
        }
        $repfLine = RepfLine::findOrFail($poLine['repf_line_id']);
        $storedLine = PurchaseOrderLine::findOrFail($poLine['id']);
        $this->assertSame($source['so_id'], $storedLine->so_id);
        $this->assertSame($source['so_line_id'], $storedLine->so_line_id);
        $chapterLine = $storedLine->purchaseOrder->lines()->where('id', '!=', $storedLine->id)->sole();
        $this->assertNull($chapterLine->so_id);
        $this->assertNull($chapterLine->so_line_id);
        $this->assertFalse($chapterLine->linked_demand_canceled);
        $this->assertSame($competitor === 'cancel', $storedLine->linked_demand_canceled);
        $this->assertSame([], InventoryLot::where('chapter_id', $chapter)->pluck('id')->all());
        if (! $funded || ($competitor === 'cancel' && $competitorFirst)) {
            $this->assertSame(409, $issue['status'], json_encode($results));
            $this->assertSame('source_not_eligible', $issue['body']['error']['code']);
            $this->assertSame('pending_approval', $storedLine->purchaseOrder->status);
            $this->assertSame(0, (int) $repfLine->ordered_quantity);
            $this->assertFalse(ActionReceipt::where('key', $approval['action_key'])->exists());
            if ($competitor === 'deadline') {
                $this->assertSame('backorder_unfunded_lapsed', $line->fresh()->demand_state);
            }

            return;
        }

        $this->assertSame(200, $issue['status'], json_encode($results));
        $this->assertSame(4, (int) $repfLine->ordered_quantity);
        $this->assertSame(4, (int) $repfLine->remaining_to_order_quantity);
        $this->assertSame(4, (int) $storedLine->outstanding_quantity);
        $outbox = DomainNotificationOutbox::where('chapter_id', $chapter);
        $beforeReplay = $outbox->count();
        $this->asBrowserOfficer($approver->id, $approval['action_key'])
            ->postJson($approval['path'], $approval['body'])->assertOk()
            ->assertHeader('X-Action-Replayed', 'true')->assertExactJson($issue['body']);
        $this->assertSame(1, ActionReceipt::where('key', $approval['action_key'])->count());
        $this->assertSame($beforeReplay, $outbox->count());

        if ($competitor === 'deadline' && $competitorFirst) {
            $proposal = $this->asBrowserOfficer($ctx['purchasing']->id, (string) Str::uuid())
                ->postJson("$poPath/amendments", [
                    'expected_version' => 3, 'expected_material_version' => 1,
                    'reason' => 'Order another accepted unit.',
                    'delivery_location' => $po['delivery_location'], 'expected_delivery_date' => $po['expected_delivery_date'],
                    'payment_and_delivery_terms' => $po['payment_and_delivery_terms'],
                    'lines' => collect($po['lines'])->map(fn (array $line) => [
                        ...array_intersect_key($line, array_flip(['repf_line_id', 'variant_id', 'unit_id', 'unit_price_php', 'specifications', 'notes'])),
                        'po_line_id' => $line['id'], 'ordered_quantity' => $line['id'] === $poLine['id'] ? '5' : $line['ordered_quantity'],
                    ])->all(),
                ])->assertCreated()->json('data.result');
            $path = "$poPath/amendments/{$proposal['amendment']['id']}/approve";
            $body = ['expected_version' => 4, 'expected_material_version' => 1, 'approval_notes' => null];
            $key = (string) Str::uuid();
            $designation = PaymentCreditAllocation::findOrFail($source['funding_designation_ids'][0]);
            $designation->update(['amount_php' => '40.00']);
            $this->asBrowserOfficer($approver->id, $key)->postJson($path, $body)
                ->assertConflict()->assertJsonPath('error.code', 'source_not_eligible');
            $this->assertSame(4, (int) $storedLine->fresh()->outstanding_quantity);
            $designation->update(['amount_php' => '100.00']);
            $response = $this->asBrowserOfficer($approver->id, $key)->postJson($path, $body)->assertOk();
            $beforeReplay = $outbox->count();
            $this->asBrowserOfficer($approver->id, $key)->postJson($path, $body)
                ->assertOk()->assertHeader('X-Action-Replayed', 'true')->assertExactJson($response->json());
            $this->assertSame(1, ActionReceipt::where('key', $key)->count());
            $this->assertSame($beforeReplay, $outbox->count());
            $this->assertSame(5, (int) $repfLine->fresh()->ordered_quantity);
            $this->assertSame(5, (int) $storedLine->fresh()->outstanding_quantity);
            $this->assertSame($source['so_line_id'], $storedLine->fresh()->so_line_id);
            $this->asBrowserOfficer($ctx['inventory']->id)
                ->get("$base/replenishment/needs?variant_id={$ctx['variant']->id}")->assertOk()
                ->assertJsonPath('data.0.open_so_funded_inbound_coverage', '8')
                ->assertJsonPath('data.0.open_chapter_inbound_coverage', '4')
                ->assertJsonPath('data.0.uncovered_funded_so_shortage_quantity', '2');
        }
    }

    public function test_verified_or_funds_mixed_procurement_and_two_signed_customer_release_batches(): void
    {
        $ctx = $this->seedChapterContext();
        $this->chapterId = $ctx['chapter']->id;
        $this->headId = $ctx['head']->id;
        $this->financeId = $ctx['finance']->id;
        $this->dispatchId = $this->officer($ctx['chapter'], ['DISPATCH'])->id;
        $this->seedDrSeriesPolicy();
        $this->seedApprovedPolicy('reference_series', 'OrReferenceSeriesPolicyValue', [
            'document_kind' => 'OR', 'prefix' => 'OR', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila',
        ], finance: true);
        $account = (string) Str::uuid();
        $this->seedApprovedPolicy('payment_accounts', 'PaymentAccountsPolicyValue', [
            'accounts' => [[
                'payment_account_id' => $account, 'channel' => 'cash', 'account_code' => 'CASH',
                'label' => 'Cash desk', 'treasury_or_account_holder' => 'Treasury',
                'masked_account_number' => null, 'active' => true,
            ]],
        ], finance: true);
        [$so, $line] = $this->seedAcceptedBackorder($ctx);
        $base = "{$this->origin}/api/v1/chapters/{$this->chapterId}";
        $finance = fn () => $this->asBrowserOfficer($this->financeId, (string) Str::uuid());
        $payment = $finance()->postJson("{$base}/payments", [
            'so_id' => $so->id, 'payment_account_id' => $account, 'channel' => 'cash',
            'amount_php' => '100.00', 'channel_transaction_reference' => null,
            'buyer_paid_at' => now('UTC')->subMinute()->toISOString(),
            'direct_finance_cash_collection' => true,
            'evidence_id' => null, 'evidence_version_id' => null, 'evidence_sha256' => null, 'notes' => null,
        ])->assertCreated()->json('data');
        $verified = $finance()->postJson("{$base}/payments/{$payment['id']}/verify", [
            'expected_version' => 1, 'expected_material_version' => 1,
            'payment_account_id' => $account, 'channel' => 'cash',
            'verified_amount_php' => '100.00', 'channel_transaction_reference' => null,
            'actual_received_at' => now('UTC')->toISOString(),
            'direct_finance_cash_self_verification' => true,
            'evidence_id' => null, 'evidence_version_id' => null, 'evidence_sha256' => null,
            'verification_notes' => 'Direct cash received.',
        ])->assertOk()->assertJsonPath('data.status', 'verified')->json('data');
        $this->assertNotEmpty($verified['or_reference']);
        $finance()->postJson("{$base}/payments/{$payment['id']}/allocations", [
            'expected_version' => 2, 'expected_material_version' => 2, 'so_id' => $so->id,
            'allocations' => [[
                'so_line_id' => $line->id, 'purpose' => 'procurement_funding', 'amount_php' => '100.00', 'notes' => null,
            ]],
        ])->assertOk()->assertJsonPath('data.so_line_effects.0.to_demand_state', 'backorder_funded');
        $designation = PaymentCreditAllocation::where('payment_id', $payment['id'])->sole();
        $this->assertSame($verified['or_reference'], $designation->or_reference);

        [$po, $poLine] = $this->issuePoViaHttp($ctx, '8', '10.00', [
            'so_id' => $so->id, 'so_line_id' => $line->id, 'funding_designation_ids' => [$designation->id],
        ]);
        foreach ([1, 2] as $batch) {
            [$rmId, $ackId] = $this->prepareMatchedPoRm($ctx, $po, $poLine, '4', "DR-OR-{$batch}");
            $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())
                ->postJson("{$base}/receiving-reports/{$rmId}/post", [
                    'expected_version' => 3, 'expected_material_version' => 1,
                    'source_material_version' => 1, 'acknowledgment_id' => $ackId,
                ])->assertOk();

            $lot = InventoryLot::where('source_id', $rmId)->sole();
            $this->lotId = $lot->id;
            $this->basisSegmentId = $lot->basis_segment_id;
            $interval = SoReservationLotInterval::where('lot_id', $lot->id)->where('so_line_id', $line->id)->sole();
            $this->assertSame(4, (int) $interval->quantity);
            [$release, $payload] = $this->signedRelease(
                $so->id, $line->id, $interval->so_reservation_id, '4', '0', $so->fresh()->version,
            );
            $key = (string) Str::uuid();
            $post = fn () => $this->asBrowserOfficer($this->dispatchId, $key)
                ->postJson("{$base}/customer-releases/{$release}/post", $payload);
            $post()->assertOk()->assertJsonPath('data.total_consumed_coverage_php', '40.00');
            $post()->assertOk()->assertHeader('X-Action-Replayed', 'true')->assertJsonPath('data.total_consumed_coverage_php', '40.00');
            $this->assertSame(sprintf('%d.00', $batch * 40), $designation->fresh()->consumed_release_coverage_php);
            $this->assertSame(0, (int) $lot->fresh()->quantity_on_hand);
        }
        $this->assertSame(8, (int) $line->fresh()->fulfilled_quantity);
        $this->assertSame(0, (int) PurchaseOrderLine::findOrFail($poLine['id'])->outstanding_quantity);
    }

    public function test_funding_attribution_migrates_populated_stage_two_and_stage_three_a_data(): void
    {
        $ctx = $this->seedChapterContext();
        [$so, $soLine] = $this->seedAcceptedBackorder($ctx);
        [, $poLine] = $this->issuePoViaHttp($ctx, '8', '10.00');
        $repfLine = RepfLine::findOrFail($poLine['repf_line_id']);
        $migration = require database_path('migrations/2026_12_03_000001_add_so_funding_attribution_to_repf_lines.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('repf_lines', 'so_funding_attribution'));
        $historicalRepf = $repfLine->fresh()->getAttributes();
        $historicalOrder = $so->fresh()->getAttributes();
        $historicalOrderLine = $soLine->fresh()->getAttributes();
        $migration->up();

        $this->assertSame($historicalRepf + ['so_funding_attribution' => null], $repfLine->fresh()->getAttributes());
        $this->assertSame($historicalOrder, $so->fresh()->getAttributes());
        $this->assertSame($historicalOrderLine, $soLine->fresh()->getAttributes());
    }

    private function seedAcceptedBackorder(array $ctx): array
    {
        $chapter = $ctx['chapter']->id;
        $finance = $ctx['finance']->id;
        $buyer = Buyer::create([
            'chapter_id' => $chapter, 'buyer_type' => 'external', 'status' => 'active',
            'display_name' => 'Buyer', 'name' => 'Buyer', 'created_by' => $finance,
        ]);
        $so = SalesOrder::create([
            'chapter_id' => $chapter, 'so_number' => 'SO-REPF', 'so_reference' => 'SO-REPF',
            'buyer_id' => $buyer->id, 'order_kind' => 'normal', 'status' => 'approved',
            'buyer_snapshot' => BuyerResource::snapshot($buyer), 'currency' => 'PHP', 'net_total_php' => '120.00',
            'prepared_by' => $finance, 'created_by' => $finance,
        ]);
        $line = SalesOrderLine::create([
            'so_id' => $so->id, 'line_number' => 1, 'variant_id' => $ctx['variant']->id, 'unit_id' => $ctx['unit']->id,
            'quantity_scale' => 0, 'ordered_quantity' => 12, 'unit_price' => 10, 'line_total' => 120,
            'effective_unit_price_php' => '10.00', 'line_net_php' => '120.00',
            'demand_state' => 'backorder_awaiting_deposit', 'shortage_quantity' => 10, 'accepted_backorder_quantity' => 10,
            'approved_procurement_cost_php' => '100.00',
            'rsv_04_funding_expires_at' => now('UTC')->addHour(),
        ]);

        return [$so, $line];
    }

    private function fundedRepfSource(array $ctx): array
    {
        [$so, $line] = $this->seedAcceptedBackorder($ctx);
        $chapter = $ctx['chapter']->id;
        $finance = $ctx['finance']->id;
        $line->update([
            'demand_state' => 'backorder_replenished_protected',
            'verified_designated_funding_php' => '100.00',
            'rsv_04_funding_expires_at' => now('UTC')->subHour(),
        ]);

        $payment = Payment::create([
            'chapter_id' => $chapter, 'so_id' => $so->id, 'so_reference' => $so->so_reference,
            'buyer_snapshot' => ['display_name' => 'Buyer'], 'status' => 'verified', 'version' => 2, 'material_version' => 2,
            'channel' => 'cash', 'currency' => 'PHP', 'amount_php' => '100.00',
            'payment_account_id' => (string) Str::uuid(), 'payment_account_snapshot' => ['account_code' => 'CASH'],
            'or_reference' => 'OR-REPF', 'grants_funding_authority' => true,
            'buyer_paid_at' => now('UTC')->subHours(2), 'actual_received_at' => now('UTC')->subHours(2),
            'submitted_by' => $finance, 'submitted_by_json' => ['user_id' => $finance], 'submitted_at' => now('UTC')->subHours(2),
            'verified_by' => $finance, 'verified_by_json' => ['user_id' => $finance], 'verified_at' => now('UTC')->subHours(2),
        ]);
        $designation = PaymentCreditAllocation::create([
            'chapter_id' => $chapter, 'payment_id' => $payment->id, 'or_reference' => 'OR-REPF',
            'so_id' => $so->id, 'so_line_id' => $line->id, 'purpose' => 'procurement_funding', 'amount_php' => '100.00',
            'consumed_release_coverage_php' => '0.00', 'unconsumed_release_coverage_php' => '100.00',
            'allocated_by' => $finance, 'allocated_by_json' => ['user_id' => $finance], 'allocated_at' => now('UTC')->subHours(2),
        ]);
        $line->update(['funding_designation_ids' => [$designation->id]]);

        return ['so_id' => $so->id, 'so_line_id' => $line->id, 'funding_designation_ids' => [$designation->id]];
    }

    public function test_concurrent_cancel_internal_rf_and_repf_submit_or_review_have_zero_deadlocks(): void
    {
        // Case A: cancelInternalRf vs submitRepf
        $ctxA = $this->seedChapterContext();
        $baseA = "/api/v1/chapters/{$ctxA['chapter']->id}";
        $rfA = $this->createAndApproveRf($ctxA, '10');
        $repfA = $this->asBrowserOfficer($ctxA['inventory']->id, (string) Str::uuid())->postJson("{$baseA}/repfs", [
            'funding_source' => 'chapter_funds',
            'urgency' => 'normal',
            'justification' => 'Race cancel vs submit',
            'lines' => [[
                'trigger_kind' => 'rf_shortage',
                'variant_id' => $ctxA['variant']->id,
                'unit_id' => $ctxA['unit']->id,
                'rf_id' => $rfA['id'],
                'rf_line_id' => $rfA['lines'][0]['id'],
                'requested_quantity' => '10',
                'estimated_unit_cost_php' => '10.00',
                'needed_by' => null,
                'additional_purchase_reason' => null,
                'notes' => null,
            ]],
        ])->assertCreated()->json('data.result.id');

        $sCancelA = $this->browserSessionFor($ctxA['requester']->id);
        $sSubmitA = $this->browserSessionFor($ctxA['inventory']->id);

        [$resA, $waitersA] = $this->runOverlappingWorkers(
            'SELECT id FROM internal_rfs WHERE id = ? FOR UPDATE',
            [$rfA['id']],
            [
                [
                    'origin' => $this->origin,
                    'path' => "{$baseA}/internal-rfs/{$rfA['id']}/cancel",
                    'token' => $sCancelA['token'],
                    'csrf' => $sCancelA['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => [
                        'reason' => 'Cancel concurrent with RepF submit',
                        'expected_version' => $rfA['version'],
                        'expected_material_version' => $rfA['material_version'],
                        'expected_progress_version' => $rfA['progress_version'],
                    ],
                ],
                [
                    'origin' => $this->origin,
                    'path' => "{$baseA}/repfs/{$repfA}/submit",
                    'token' => $sSubmitA['token'],
                    'csrf' => $sSubmitA['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => ['expected_version' => 1, 'expected_material_version' => 1],
                ],
            ]
        );

        $this->assertGreaterThanOrEqual(2, $waitersA);
        $this->assertSame(200, $resA[0]['status'], json_encode($resA));
        $this->assertContains($resA[1]['status'], [200, 409], json_encode($resA));
        if ($resA[1]['status'] === 200) {
            $this->assertTrue((bool) Repf::findOrFail($repfA)->linked_demand_canceled);
        }

        // Case B: cancelInternalRf vs reviewRepfBudget (approve)
        $ctxB = $this->seedChapterContext();
        $baseB = "/api/v1/chapters/{$ctxB['chapter']->id}";
        $rfB = $this->createAndApproveRf($ctxB, '10');
        $repfB = $this->asBrowserOfficer($ctxB['inventory']->id, (string) Str::uuid())->postJson("{$baseB}/repfs", [
            'funding_source' => 'chapter_funds',
            'urgency' => 'normal',
            'justification' => 'Race cancel vs budget review',
            'lines' => [[
                'trigger_kind' => 'rf_shortage',
                'variant_id' => $ctxB['variant']->id,
                'unit_id' => $ctxB['unit']->id,
                'rf_id' => $rfB['id'],
                'rf_line_id' => $rfB['lines'][0]['id'],
                'requested_quantity' => '10',
                'estimated_unit_cost_php' => '10.00',
                'needed_by' => null,
                'additional_purchase_reason' => null,
                'notes' => null,
            ]],
        ])->assertCreated()->json('data.result.id');
        $this->asBrowserOfficer($ctxB['inventory']->id, (string) Str::uuid())
            ->postJson("{$baseB}/repfs/{$repfB}/submit", ['expected_version' => 1, 'expected_material_version' => 1])
            ->assertOk();

        $sCancelB = $this->browserSessionFor($ctxB['requester']->id);
        $sReviewB = $this->browserSessionFor($ctxB['budget_approver']->id);

        [$resB, $waitersB] = $this->runOverlappingWorkers(
            'SELECT id FROM internal_rfs WHERE id = ? FOR UPDATE',
            [$rfB['id']],
            [
                [
                    'origin' => $this->origin,
                    'path' => "{$baseB}/internal-rfs/{$rfB['id']}/cancel",
                    'token' => $sCancelB['token'],
                    'csrf' => $sCancelB['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => [
                        'reason' => 'Cancel concurrent with budget review',
                        'expected_version' => $rfB['version'],
                        'expected_material_version' => $rfB['material_version'],
                        'expected_progress_version' => $rfB['progress_version'],
                    ],
                ],
                [
                    'origin' => $this->origin,
                    'path' => "{$baseB}/repfs/{$repfB}/budget-review",
                    'token' => $sReviewB['token'],
                    'csrf' => $sReviewB['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => ['expected_version' => 2, 'expected_material_version' => 1, 'decision' => 'approve', 'reason' => null],
                ],
            ]
        );

        $this->assertGreaterThanOrEqual(2, $waitersB);
        $this->assertSame(200, $resB[0]['status'], json_encode($resB));
        $this->assertContains($resB[1]['status'], [200, 409], json_encode($resB));
        $this->assertTrue((bool) Repf::findOrFail($repfB)->linked_demand_canceled);
    }

    public function test_concurrent_repf_po_da_rm_and_opening_rm_allocate_unique_yearly_and_shared_rm_references(): void
    {
        $ctx = $this->seedChapterContext();
        $chapterId = $ctx['chapter']->id;
        $base = "/api/v1/chapters/{$chapterId}";

        // 1. Draft RepF ready to submit
        $repfDraft = $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->postJson("{$base}/repfs", [
            'funding_source' => 'chapter_funds',
            'urgency' => 'normal',
            'justification' => 'Concurrent sequence test',
            'lines' => [[
                'trigger_kind' => 'rop_replenishment',
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'rf_id' => null,
                'rf_line_id' => null,
                'requested_quantity' => '10',
                'estimated_unit_cost_php' => '10.00',
                'needed_by' => null,
                'additional_purchase_reason' => null,
                'notes' => null,
            ]],
        ])->assertCreated()->json('data.result.id');

        // 2. Pending-approval PO ready to approve
        [$poPending] = $this->createPendingApprovalPo($ctx, '20', '10.00');

        // 3. Submitted DA ready to acknowledge
        $da = $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->postJson("{$base}/donations", [
            'donor_name' => 'Concurrent Sequence Donor',
            'lines' => [[
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'pledged_quantity' => '5',
                'unit_value_php' => '10.00',
                'valuation_kind' => 'declared',
                'valuation_basis' => 'Receipt',
                'condition_notes' => 'Good',
                'restrictions' => [
                    'state' => 'unrestricted', 'allowed_uses' => [], 'event_ids' => [], 'requesting_unit_ids' => [],
                    'effective_from' => null, 'effective_until' => null, 'interpretation_id' => null, 'source_condition_reference' => null,
                ],
            ]],
        ])->assertCreated()->json('data.result');
        $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->postJson("{$base}/donations/{$da['da_id']}/submit", ['expected_version' => 1, 'expected_material_version' => 1])->assertOk();
        $daPaper = $this->uploadRealPaper($ctx, $ctx['inventory'], 'da_acknowledgment', $da['da_id']);

        // 4. Matched PO-RM ready to post
        [$poIssued, $poIssuedLine] = $this->issuePoViaHttp($ctx, '10', '10.00');
        [$poRmId, $poRmAckId] = $this->prepareMatchedPoRm($ctx, $poIssued, $poIssuedLine, '10', 'DR-SEQ-1');

        // 5. Matched Stage 1 OpeningRm ready to post (racing RM sequence against Stage 2 PO-RM!)
        $openingRm = $this->seedMatchedOpeningRm($ctx);

        $sessions = [
            $this->browserSessionFor($ctx['inventory']->id),
            $this->browserSessionFor($ctx['budget_approver']->id),
            $this->browserSessionFor($ctx['head']->id),
            $this->browserSessionFor($ctx['receiving']->id),
            $this->browserSessionFor($ctx['receiving']->id),
        ];

        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM chapters WHERE id = ? FOR UPDATE',
            [$chapterId],
            [
                [
                    'origin' => $this->origin,
                    'path' => "{$base}/repfs/{$repfDraft}/submit",
                    'token' => $sessions[0]['token'],
                    'csrf' => $sessions[0]['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => ['expected_version' => 1, 'expected_material_version' => 1],
                ],
                [
                    'origin' => $this->origin,
                    'path' => "{$base}/purchase-orders/{$poPending['id']}/approve",
                    'token' => $sessions[1]['token'],
                    'csrf' => $sessions[1]['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => ['expected_version' => 2, 'expected_material_version' => 1, 'approval_notes' => 'Concurrent approve'],
                ],
                [
                    'origin' => $this->origin,
                    'path' => "{$base}/donations/{$da['da_id']}/acknowledge",
                    'token' => $sessions[2]['token'],
                    'csrf' => $sessions[2]['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => [
                        'expected_version' => 2,
                        'expected_material_version' => 1,
                        'evidence' => $daPaper,
                        'signed_at' => now('UTC')->subMinute()->format('Y-m-d\TH:i:s.u\Z'),
                        'confirm_paper_matches' => true,
                    ],
                ],
                [
                    'origin' => $this->origin,
                    'path' => "{$base}/receiving-reports/{$poRmId}/post",
                    'token' => $sessions[3]['token'],
                    'csrf' => $sessions[3]['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => [
                        'expected_version' => 3,
                        'expected_material_version' => 1,
                        'source_material_version' => $poIssued['material_version'],
                        'acknowledgment_id' => $poRmAckId,
                    ],
                ],
                [
                    'origin' => $this->origin,
                    'path' => "{$base}/opening-rms/{$openingRm['rm_id']}/post",
                    'token' => $sessions[4]['token'],
                    'csrf' => $sessions[4]['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => [
                        'expected_revision' => $openingRm['rm_revision'],
                        'material_version' => 2,
                        'ipc_material_version' => 1,
                        'acknowledgment_id' => $openingRm['acknowledgment_id'],
                    ],
                ],
            ]
        );

        $this->assertGreaterThanOrEqual(5, $waiters, 'All 5 sequence-allocating workers must overlap.');
        foreach ($results as $idx => $res) {
            $this->assertSame(200, $res['status'], "Worker {$idx} failed: ".json_encode($res));
        }

        $stage2RmRef = $results[3]['body']['data']['result']['rm_reference'];
        $openingRmRef = $results[4]['body']['data']['record']['reference'];
        $this->assertNotSame($stage2RmRef, $openingRmRef);
        $this->assertSame(2, (int) ReferenceSequence::where('chapter_id', $chapterId)->where('document_kind', 'RM')->value('last_sequence'));
        $this->assertSame(3, (int) ReferenceSequence::where('chapter_id', $chapterId)->where('document_kind', 'REPF')->value('last_sequence'));
        $this->assertSame(2, (int) ReferenceSequence::where('chapter_id', $chapterId)->where('document_kind', 'PO')->value('last_sequence'));
        $this->assertSame(1, (int) ReferenceSequence::where('chapter_id', $chapterId)->where('document_kind', 'DA')->value('last_sequence'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_concurrent_partial_po_rm_posts_never_over_receive_past_outstanding_quantity(bool $funded): void
    {
        $ctx = $this->seedChapterContext();
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";
        $funding = $funded ? $this->fundedRepfSource($ctx) : [];
        $ordered = $funded ? '8' : '50';
        $delivered = $funded ? '5' : '30';
        [$po, $poLine] = $this->issuePoViaHttp($ctx, $ordered, '10.00', $funding);

        [$rm1Id, $ack1Id] = $this->prepareMatchedPoRm($ctx, $po, $poLine, $delivered, 'DR-PART-1');
        [$rm2Id, $ack2Id] = $this->prepareMatchedPoRm($ctx, $po, $poLine, $delivered, 'DR-PART-2');

        $s1 = $this->browserSessionFor($ctx['receiving']->id);
        $s2 = $this->browserSessionFor($ctx['receiving']->id);

        [$results, $waiters] = $this->runOverlappingWorkers(
            $funded ? 'SELECT id FROM sales_orders WHERE id = ? FOR UPDATE' : 'SELECT id FROM purchase_orders WHERE id = ? FOR UPDATE',
            [$funding['so_id'] ?? $po['id']],
            [
                [
                    'origin' => $this->origin,
                    'path' => "{$base}/receiving-reports/{$rm1Id}/post",
                    'token' => $s1['token'],
                    'csrf' => $s1['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => ['expected_version' => 3, 'expected_material_version' => 1, 'source_material_version' => 1, 'acknowledgment_id' => $ack1Id],
                ],
                [
                    'origin' => $this->origin,
                    'path' => "{$base}/receiving-reports/{$rm2Id}/post",
                    'token' => $s2['token'],
                    'csrf' => $s2['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => ['expected_version' => 3, 'expected_material_version' => 1, 'source_material_version' => 1, 'acknowledgment_id' => $ack2Id],
                ],
            ]
        );

        $this->assertGreaterThanOrEqual(2, $waiters);
        $statuses = [$results[0]['status'], $results[1]['status']];
        sort($statuses);
        $this->assertSame([200, 409], $statuses, json_encode($results));

        $line = PurchaseOrderLine::findOrFail($poLine['id']);
        $this->assertSame((int) $delivered, (int) $line->accepted_quantity);
        $this->assertSame((int) $ordered - (int) $delivered, (int) $line->outstanding_quantity);
        $this->assertSame(1, (int) ReferenceSequence::where('chapter_id', $ctx['chapter']->id)->where('document_kind', 'RM')->value('last_sequence'));

        if ($funded) {
            $reservation = SoStockReservation::where('so_line_id', $funding['so_line_id'])->sole();
            $this->assertSame(5, (int) $reservation->quantity_active);
            $this->assertSame(5, (int) SalesOrderLine::findOrFail($funding['so_line_id'])->accepted_backorder_quantity);
            $this->assertSame(1, DomainNotificationOutbox::where('event_name', 'stage3.sales-order.changed.v1')
                ->where('resource_id', $funding['so_id'])->count());
        }
    }

    #[TestWith([true, 5], 'cancellation commits before partial receiving')]
    #[TestWith([false, 5], 'partial receiving commits before cancellation')]
    #[TestWith([false, 7], 'receiving completes before cancellation')]
    public function test_funded_cancellation_and_receiving_serialize(bool $cancelFirst, int $received): void
    {
        $ctx = $this->seedChapterContext();
        $chapter = $ctx['chapter']->id;
        $base = "/api/v1/chapters/{$chapter}";
        $funding = $this->fundedRepfSource($ctx);
        $ordered = $cancelFirst ? 8 : 7;
        [$po, $poLine] = $this->issuePoViaHttp($ctx, (string) $ordered, '10.00', $funding);
        $chapterLine = collect($po['lines'])->first(fn (array $line) => $line['id'] !== $poLine['id']);
        if ($received === 7) {
            [$chapterRm, $chapterAck] = $this->prepareMatchedPoRm($ctx, $po, $chapterLine, '7', 'DR-CHAPTER');
            $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())
                ->postJson("{$base}/receiving-reports/{$chapterRm}/post", [
                    'expected_version' => 3, 'expected_material_version' => 1,
                    'source_material_version' => 1, 'acknowledgment_id' => $chapterAck,
                ])->assertOk();
        }
        [$rmId, $ackId] = $this->prepareMatchedPoRm($ctx, $po, $poLine, (string) $received, 'DR-CANCEL');
        $so = SalesOrder::findOrFail($funding['so_id']);
        $poBefore = PurchaseOrderLine::findOrFail($poLine['id'])->purchaseOrder;
        $repfBefore = $poBefore->repf;
        $payment = Payment::where('so_id', $so->id)->sole();
        $sales = $this->officer($ctx['chapter'], ['SALES_OFFICER']);
        $salesSession = $this->browserSessionFor($sales->id);
        $receivingSession = $this->browserSessionFor($ctx['receiving']->id);
        $cancel = [
            'origin' => $this->origin,
            'path' => "{$base}/sales-orders/{$so->id}/cancel",
            'token' => $salesSession['token'],
            'csrf' => $salesSession['csrf'],
            'action_key' => (string) Str::uuid(),
            'body' => [
                'expected_version' => $so->version,
                'expected_material_version' => $so->material_version,
                'reason' => 'Buyer canceled the funded remainder.',
                'cancel_line_ids' => [$funding['so_line_id']],
            ],
        ];
        $post = [
            'origin' => $this->origin,
            'path' => "{$base}/receiving-reports/{$rmId}/post",
            'token' => $receivingSession['token'],
            'csrf' => $receivingSession['csrf'],
            'action_key' => (string) Str::uuid(),
            'body' => [
                'expected_version' => 3, 'expected_material_version' => 1,
                'source_material_version' => 1, 'acknowledgment_id' => $ackId,
            ],
        ];
        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM sales_orders WHERE id = ? FOR UPDATE',
            [$so->id], $cancelFirst ? [$cancel, $post] : [$post, $cancel], queueInOrder: true,
        );
        $this->assertSame(2, $waiters, json_encode($results));
        $this->assertSame(200, $results[(int) $cancelFirst]['status'], json_encode($results));
        if ($cancelFirst) {
            $this->assertSame(200, $results[0]['status'], json_encode($results));
        } else {
            $this->assertSame(409, $results[1]['status'], json_encode($results));
            $cancel['body']['expected_version'] = $so->fresh()->version;
            $this->asBrowserOfficer($sales->id, $cancel['action_key'])
                ->postJson($cancel['path'], $cancel['body'])->assertOk();
        }

        $lot = InventoryLot::where('origin_source_line_id', $poLine['id'])->sole();
        $this->assertSame($rmId, $lot->source_id);
        $this->assertSame(! $cancelFirst, $lot->immediately_allocatable);
        $reservations = SoStockReservation::where('so_line_id', $funding['so_line_id']);
        $this->assertSame($cancelFirst ? 0 : $received, (int) $reservations->sum('quantity_active'));

        $line = PurchaseOrderLine::findOrFail($poLine['id']);
        $this->assertSame($received < $ordered, $line->linked_demand_canceled);
        $this->assertSame($received < $ordered, $line->purchaseOrder->linked_demand_canceled);
        $this->assertFalse(PurchaseOrderLine::findOrFail($chapterLine['id'])->linked_demand_canceled);
        $this->assertSame($received, (int) $line->accepted_quantity);
        $this->assertSame($ordered - $received, (int) $line->outstanding_quantity);
        $this->assertSame($poBefore->version + ($received < $ordered ? 2 : 1), $line->purchaseOrder->version);
        $this->assertSame($poBefore->material_version, $line->purchaseOrder->material_version);
        $this->assertSame($received < $ordered ? 'partially_received' : 'receiving_complete', $line->purchaseOrder->status);
        $this->assertSame($repfBefore->material_version, $repfBefore->fresh()->material_version);
        $this->assertSame(! $cancelFirst, $repfBefore->fresh()->linked_demand_canceled);
        $this->assertSame($payment->amount_php, $payment->fresh()->amount_php);
        $obligation = $so->financialResolutionObligations()->sole();
        $this->assertSame($line->po_id, $obligation->po_id);
        $this->assertSame($line->purchaseOrder->repf_id, $obligation->repf_id);
        $this->assertSame('100.00', $obligation->amount_php);
        $this->assertSame([$payment->id], $obligation->or_ids);
        $this->assertTrue($so->fresh()->blocks_so_closure);

        $outbox = DomainNotificationOutbox::where('chapter_id', $chapter);
        $this->assertSame($cancelFirst ? 1 : 2, (clone $outbox)->where('resource_id', $so->id)
            ->where('event_name', 'stage3.sales-order.changed.v1')->count());
        $noticeCount = $outbox->count();
        $this->asBrowserOfficer($sales->id, $cancel['action_key'])
            ->postJson($cancel['path'], $cancel['body'])->assertOk()->assertHeader('X-Action-Replayed', 'true');
        $this->asBrowserOfficer($ctx['receiving']->id, $post['action_key'])
            ->postJson($post['path'], $post['body'])->assertOk()->assertHeader('X-Action-Replayed', 'true');
        $this->assertSame($noticeCount, $outbox->count());
        $this->assertSame(1, $so->financialResolutionObligations()->count());

        if ($cancelFirst) {
            $purchaseOrder = $line->purchaseOrder;
            $poPath = "{$base}/purchase-orders/{$po['id']}";
            $proposal = $this->asBrowserOfficer($ctx['purchasing']->id, (string) Str::uuid())
                ->postJson("$poPath/amendments", [
                    'expected_version' => $purchaseOrder->version,
                    'expected_material_version' => 1,
                    'reason' => 'Supplier accepted a reduced commitment.',
                    'delivery_location' => $po['delivery_location'],
                    'expected_delivery_date' => $po['expected_delivery_date'],
                    'payment_and_delivery_terms' => $po['payment_and_delivery_terms'],
                    'lines' => collect($po['lines'])->map(fn (array $poItem) => [
                        ...array_intersect_key($poItem, array_flip(['repf_line_id', 'variant_id', 'unit_id', 'unit_price_php', 'specifications', 'notes'])),
                        'po_line_id' => $poItem['id'],
                        'ordered_quantity' => $poItem['id'] === $poLine['id'] ? '6' : $poItem['ordered_quantity'],
                    ])->all(),
                ])->assertCreated()->json('data.result');
            $amended = $this->asBrowserOfficer($ctx['budget_approver']->id, (string) Str::uuid())
                ->postJson("$poPath/amendments/{$proposal['amendment']['id']}/approve", [
                    'expected_version' => $purchaseOrder->version + 1,
                    'expected_material_version' => 1, 'approval_notes' => null,
                ])->assertOk()->json('data.result.purchase_order');
            $retained = collect($amended['lines'])->firstWhere('id', $line->id);
            $this->assertTrue($retained['linked_demand_canceled']);
            [$lastRm, $lastAck] = $this->prepareMatchedPoRm($ctx, $amended, $retained, '1', 'DR-AMENDED');
            $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())
                ->postJson("{$base}/receiving-reports/{$lastRm}/post", [
                    'expected_version' => 3, 'expected_material_version' => 1,
                    'source_material_version' => 2, 'acknowledgment_id' => $lastAck,
                ])->assertOk();
            $this->assertFalse(InventoryLot::where('source_id', $lastRm)->sole()->immediately_allocatable);
        }
    }

    public function test_concurrent_da_rm_post_vs_resolve_donation_restriction_serialize_on_da_row(): void
    {
        $ctx = $this->seedChapterContext();
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";
        $uninterpreted = [
            'state' => 'uninterpreted', 'allowed_uses' => [], 'event_ids' => [], 'requesting_unit_ids' => [],
            'effective_from' => null, 'effective_until' => null, 'interpretation_id' => null, 'source_condition_reference' => 'Donor note',
        ];
        $unrestricted = [
            'state' => 'unrestricted', 'allowed_uses' => [], 'event_ids' => [], 'requesting_unit_ids' => [],
            'effective_from' => null, 'effective_until' => null, 'interpretation_id' => null, 'source_condition_reference' => null,
        ];

        $da = $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->postJson("{$base}/donations", [
            'donor_name' => 'Concurrent Restriction Donor',
            'lines' => [[
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'pledged_quantity' => '10',
                'unit_value_php' => '10.00',
                'valuation_kind' => 'declared',
                'valuation_basis' => 'Slip',
                'condition_notes' => 'Good',
                'restrictions' => $uninterpreted,
            ]],
        ])->assertCreated()->json('data.result');
        $daId = $da['da_id'];
        $daLineId = $da['lines'][0]['line_id'];
        $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->postJson("{$base}/donations/{$daId}/submit", ['expected_version' => 1, 'expected_material_version' => 1])->assertOk();
        $daAckPaper = $this->uploadRealPaper($ctx, $ctx['inventory'], 'da_acknowledgment', $daId);
        $this->asBrowserOfficer($ctx['head']->id, (string) Str::uuid())->postJson("{$base}/donations/{$daId}/acknowledge", [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'evidence' => $daAckPaper,
            'signed_at' => now('UTC')->subMinutes(3)->format('Y-m-d\TH:i:s.u\Z'),
            'confirm_paper_matches' => true,
        ])->assertOk();

        // Post DA-RM #1 (4 units) so a posted DA-RM stockroom lot already exists
        [$rm1Id, $ack1Id] = $this->prepareMatchedDaRm($ctx, $daId, $daLineId, '4');
        $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->postJson("{$base}/receiving-reports/{$rm1Id}/post", [
            'expected_version' => 3, 'expected_material_version' => 1, 'source_material_version' => 1, 'acknowledgment_id' => $ack1Id,
        ])->assertOk();

        // Prepare DA-RM #2 (3 units) and a signed restriction resolution
        [$rm2Id, $ack2Id] = $this->prepareMatchedDaRm($ctx, $daId, $daLineId, '3');
        $resPaper = $this->uploadRealPaper($ctx, $ctx['inventory'], 'donor_restriction_resolution', $daId);

        $sRm = $this->browserSessionFor($ctx['receiving']->id);
        $sRes = $this->browserSessionFor($ctx['head']->id);

        [$results, $waiters] = $this->runOverlappingWorkers(
            'SELECT id FROM donations WHERE id = ? FOR UPDATE',
            [$daId],
            [
                [
                    'origin' => $this->origin,
                    'path' => "{$base}/receiving-reports/{$rm2Id}/post",
                    'token' => $sRm['token'],
                    'csrf' => $sRm['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => ['expected_version' => 3, 'expected_material_version' => 1, 'source_material_version' => 1, 'acknowledgment_id' => $ack2Id],
                ],
                [
                    'origin' => $this->origin,
                    'path' => "{$base}/donations/{$daId}/restriction-resolutions",
                    'token' => $sRes['token'],
                    'csrf' => $sRes['csrf'],
                    'action_key' => (string) Str::uuid(),
                    'body' => [
                        'expected_version' => 3,
                        'expected_material_version' => 1,
                        'evidence' => $resPaper,
                        'signed_at' => now('UTC')->subMinute()->format('Y-m-d\TH:i:s.u\Z'),
                        'confirm_paper_matches' => true,
                        'da_line_id' => $daLineId,
                        'reason' => 'Concurrent restriction resolution',
                        'resolution_kind' => 'apply',
                        'restrictions' => $unrestricted,
                    ],
                ],
            ]
        );

        $this->assertGreaterThanOrEqual(2, $waiters);
        $statuses = [$results[0]['status'], $results[1]['status']];
        sort($statuses);
        $this->assertContains($statuses, [[200, 409], [201, 409]], json_encode($results));

        $daFresh = Donation::with('lines')->findOrFail($daId);
        if ($results[0]['status'] === 200) {
            $resPaper2 = $this->uploadRealPaper($ctx, $ctx['inventory'], 'donor_restriction_resolution', $daId);
            $this->asBrowserOfficer($ctx['head']->id, (string) Str::uuid())->postJson("{$base}/donations/{$daId}/restriction-resolutions", [
                'expected_version' => $daFresh->version,
                'expected_material_version' => $daFresh->material_version,
                'evidence' => $resPaper2,
                'signed_at' => now('UTC')->subMinute()->format('Y-m-d\TH:i:s.u\Z'),
                'confirm_paper_matches' => true,
                'da_line_id' => $daLineId,
                'reason' => 'Apply restriction resolution after serialized DA-RM post',
                'resolution_kind' => 'apply',
                'restrictions' => $unrestricted,
            ])->assertCreated();
            $daFresh = Donation::with('lines')->findOrFail($daId);
        }

        $this->assertSame('unrestricted', $daFresh->lines->first()->restrictions['state']);
        foreach (InventoryLot::where('origin_source_id', $daId)->get() as $lot) {
            $this->assertTrue((bool) $lot->immediately_allocatable);
            $this->assertSame('unrestricted', $lot->segments[0]['restrictions']['state']);
        }
    }

    /**
     * @param  array<int, mixed>  $lockParams
     * @param  array<int, array<string, mixed>>  $jobs
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function runOverlappingWorkers(string $lockSql, array $lockParams, array $jobs, bool $queueInOrder = false): array
    {
        $cfg = config('database.connections.mysql');
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $cfg['database']);
        $holder = new PDO($dsn, $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $rootPass = getenv('MYSQL_ROOT_PASSWORD');
        $observer = ($rootPass !== false && $rootPass !== '')
            ? new PDO($dsn, 'root', $rootPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION])
            : new PDO($dsn, $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $countWaiters = static function () use ($observer, $rootPass): int {
            $trxWaiters = (int) $observer->query("SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->fetchColumn();
            $psWaiters = ($rootPass !== false && $rootPass !== '')
                ? (int) $observer->query('SELECT COUNT(DISTINCT REQUESTING_ENGINE_TRANSACTION_ID) FROM performance_schema.data_lock_waits')->fetchColumn()
                : 0;

            return max($trxWaiters, $psWaiters);
        };

        $holder->beginTransaction();
        $stmt = $holder->prepare($lockSql);
        $stmt->execute($lockParams);
        $this->assertNotFalse($stmt->fetch());

        $workerScript = base_path('tests/Fixtures/opening-post-worker.php');
        $procs = [];
        $pipesList = [];
        foreach ($jobs as $i => $job) {
            $proc = proc_open(['php', $workerScript], [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);
            $this->assertIsResource($proc);
            fwrite($pipes[0], json_encode($job, JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            $procs[$i] = $proc;
            $pipesList[$i] = $pipes;

            if ($queueInOrder && $i + 1 < count($jobs)) {
                $deadline = microtime(true) + 15.0;
                while ($countWaiters() <= $i && proc_get_status($proc)['running'] && microtime(true) < $deadline) {
                    usleep(50_000);
                }
            }
        }

        $targetCount = count($jobs);
        $observedWaiters = 0;
        $deadline = microtime(true) + 15.0;
        while (microtime(true) < $deadline) {
            $observedWaiters = max($observedWaiters, $countWaiters());
            if ($observedWaiters >= $targetCount) {
                break;
            }
            $allDone = true;
            foreach ($procs as $proc) {
                if (proc_get_status($proc)['running']) {
                    $allDone = false;
                    break;
                }
            }
            if ($allDone) {
                break;
            }
            usleep(50_000);
        }

        $holder->rollBack();

        $results = [];
        foreach ($procs as $i => $proc) {
            $stdout = stream_get_contents($pipesList[$i][1]);
            $stderr = stream_get_contents($pipesList[$i][2]);
            fclose($pipesList[$i][1]);
            fclose($pipesList[$i][2]);
            $exit = proc_close($proc);
            $this->assertSame(0, $exit, "Worker {$i} exited {$exit}: {$stderr} {$stdout}");
            $results[$i] = json_decode((string) $stdout, true, flags: JSON_THROW_ON_ERROR);
        }

        return [$results, $observedWaiters];
    }

    /** @return array<string, mixed> */
    private function seedChapterContext(): array
    {
        $chapter = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'SYN-CONC-'.substr((string) Str::uuid(), 0, 8), 'name' => 'Concurrency Chapter', 'status' => 'live', 'version' => 1]);
        $reqUnitId = (string) Str::uuid();
        DB::table('chapter_organizational_units')->insert([
            'id' => $reqUnitId,
            'chapter_id' => $chapter->id,
            'code' => 'HEALTH',
            'name' => 'Health Committee',
            'ended_at' => null,
        ]);

        $requester = $this->officer($chapter, ['COMMITTEE_REQUESTER'], unitId: $reqUnitId);
        $rfApprover = $this->officer($chapter, ['RF_APPROVER'], unitId: $reqUnitId);
        $inventory = $this->officer($chapter, ['INVENTORY']);
        $purchasing = $this->officer($chapter, ['PURCHASING', 'INVENTORY']);
        $receiving = $this->officer($chapter, ['RECEIVING', 'INVENTORY']);
        $budgetApprover = $this->officer($chapter, ['BUDGET_APPROVER'], limitPhp: '100000.00');
        $head = $this->officer($chapter, ['CHAPTER_HEAD', 'BUDGET_APPROVER'], limitPhp: '100000.00');
        $finance = $this->officer($chapter, ['FINANCE']);

        $location = CatalogueLocation::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'code' => 'STK-MAIN', 'name' => 'Main Stockroom',
            'kind' => 'stockroom', 'custodian_id' => $inventory->id, 'state' => 'active', 'material_version' => 1,
        ]);
        $unit = CatalogueUnit::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'code' => 'PCS', 'name' => 'Pieces',
            'quantity_kind' => 'counted', 'quantity_scale' => 0, 'state' => 'active', 'material_version' => 1,
        ]);
        $item = CatalogueItem::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'code' => 'SHIRT', 'name' => 'Chapter Shirt',
            'unit_id' => $unit->id, 'state' => 'active', 'is_active' => true, 'material_version' => 1,
        ]);
        $variant = CatalogueVariant::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $chapter->id, 'item_id' => $item->id, 'unit_id' => $unit->id,
            'code' => 'SHIRT-M', 'sku' => 'SHIRT-M', 'name' => 'Medium Shirt', 'label' => 'Medium Shirt',
            'quantity_scale' => 0, 'state' => 'active', 'is_active' => true, 'material_version' => 1,
        ]);

        $rfApproverGrantId = $rfApprover->dutyGrants()->where('duty_code', 'RF_APPROVER')->value('id');
        $openingPolicies = $this->seedEffectiveStage1Policies($chapter->id, $head->id, $finance->id, $reqUnitId, $rfApproverGrantId, countTeamIds: [$inventory->id, $receiving->id]);

        foreach ([
            ['quantity_scale', 'CHAPTER_HEAD', 'CatalogueQuantityPolicyValue', $variant->id, ['unit_id' => $unit->id, 'quantity_scale' => 0], $head->id],
            ['rop', 'CHAPTER_HEAD', 'CatalogueThresholdPolicyValue', $item->id, ['unit_id' => $unit->id, 'quantity' => '10'], $head->id],
            ['target_level', 'CHAPTER_HEAD', 'CatalogueThresholdPolicyValue', $item->id, ['unit_id' => $unit->id, 'quantity' => '100'], $head->id],
            ['allocation_priority', 'CHAPTER_HEAD', 'AllocationPriorityPolicyValue', null, ['priorities' => [['requesting_unit_id' => $reqUnitId, 'rank' => 1]], 'overrides' => []], $head->id],
            ['reference_series', 'CHAPTER_HEAD', 'RepfReferenceSeriesPolicyValue', null, ['document_kind' => 'REPF', 'prefix' => 'REPF', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila'], $head->id],
            ['reference_series', 'CHAPTER_HEAD', 'PoReferenceSeriesPolicyValue', null, ['document_kind' => 'PO', 'prefix' => 'PO', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila'], $head->id],
            ['reference_series', 'CHAPTER_HEAD', 'DaReferenceSeriesPolicyValue', null, ['document_kind' => 'DA', 'prefix' => 'DA', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila'], $head->id],
            ['purchasing_quotation_policy', 'CHAPTER_HEAD', 'PurchasingQuotationPolicyValue', null, [
                'currency' => 'PHP',
                'tiers' => [['min_amount_php' => '0.00', 'max_amount_php' => null, 'minimum_comparable_quotes' => 1]],
                'emergency_waiver' => ['permitted' => true, 'require_reason' => true, 'minimum_quotes_when_waived' => 1, 'approving_duties' => ['CHAPTER_HEAD']],
            ], $head->id],
            ['da_authorization', 'CHAPTER_HEAD', 'DaAuthorizationPolicyValue', null, [
                'acknowledge_duties' => ['CHAPTER_HEAD', 'FINANCE'],
                'restriction_resolve_duties' => ['CHAPTER_HEAD', 'FINANCE'],
                'require_preparer_independence' => true,
            ], $head->id],
        ] as [$code, $owner, $schema, $subjectId, $rules, $approverId]) {
            $id = (string) Str::uuid();
            PolicyRecord::create([
                'id' => $id, 'aggregate_id' => $id, 'chapter_id' => $chapter->id,
                'policy_code' => $code, 'policy_version' => 1,
                'rules_json' => $rules, 'effective_from' => now('UTC')->subDay(),
            ]);
            AuditLog::create([
                'chapter_id' => $chapter->id, 'user_id' => $approverId, 'action' => 'controlled:recordPolicy',
                'entity_type' => 'policy', 'entity_id' => $id,
                'details' => [
                    'version' => 1, 'subject_id' => $subjectId, 'value_schema_reference' => '#/components/schemas/'.$schema,
                    'value_sha256' => CanonicalJson::sha256($rules), 'approvals' => [['authority' => $owner, 'approver_id' => $approverId]],
                ],
            ]);
        }

        return [
            'chapter' => $chapter,
            'requesting_unit_id' => $reqUnitId,
            'requester' => $requester,
            'rf_approver' => $rfApprover,
            'inventory' => $inventory,
            'purchasing' => $purchasing,
            'receiving' => $receiving,
            'budget_approver' => $budgetApprover,
            'head' => $head,
            'finance' => $finance,
            'location' => $location,
            'unit' => $unit,
            'item' => $item,
            'variant' => $variant,
            'opening_policies' => $openingPolicies,
        ];
    }

    /** @return array<string, mixed> */
    private function createAndApproveRf(array $ctx, string $qty): array
    {
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";
        $draft = $this->asBrowserOfficer($ctx['requester']->id, (string) Str::uuid())->postJson("{$base}/internal-rfs", [
            'requesting_unit_id' => $ctx['requesting_unit_id'],
            'purpose' => 'internal_use',
            'justification' => 'Concurrency test need',
            'needed_at' => now('UTC')->addDays(7)->format('Y-m-d\TH:i:s.u\Z'),
            'lines' => [[
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'requested_quantity' => $qty,
                'notes' => null,
            ]],
        ])->assertCreated()->json('data.result');
        $this->asBrowserOfficer($ctx['requester']->id, (string) Str::uuid())->postJson("{$base}/internal-rfs/{$draft['id']}/submit", [
            'expected_version' => 1, 'expected_material_version' => 1,
        ])->assertOk();

        return $this->asBrowserOfficer($ctx['rf_approver']->id, (string) Str::uuid())->postJson("{$base}/internal-rfs/{$draft['id']}/approve", [
            'expected_version' => 2, 'expected_material_version' => 1,
        ])->assertOk()->json('data.result');
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function createPendingApprovalPo(array $ctx, string $qty, string $price, array $funding = []): array
    {
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";
        $line = [
            'trigger_kind' => 'rop_replenishment',
            'variant_id' => $ctx['variant']->id, 'unit_id' => $ctx['unit']->id,
            'rf_id' => null, 'rf_line_id' => null,
            'requested_quantity' => $qty, 'estimated_unit_cost_php' => $price,
            'needed_by' => null, 'additional_purchase_reason' => null, 'notes' => null,
        ];
        $repf = $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->postJson("{$base}/repfs", [
            'funding_source' => $funding === [] ? 'chapter_funds' : 'mixed',
            'urgency' => 'normal',
            'justification' => 'ROP stock',
            'lines' => $funding === [] ? [$line] : [
                array_replace($line, $funding, ['trigger_kind' => 'so_shortage', 'requested_quantity' => '8']),
                $line,
            ],
        ])->assertCreated()->json('data.result');
        $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->postJson("{$base}/repfs/{$repf['id']}/submit", ['expected_version' => 1, 'expected_material_version' => 1])->assertOk();
        $this->asBrowserOfficer($ctx['budget_approver']->id, (string) Str::uuid())->postJson("{$base}/repfs/{$repf['id']}/budget-review", [
            'expected_version' => 2, 'expected_material_version' => 1, 'decision' => 'approve', 'reason' => null,
        ])->assertOk();

        $quote = $this->asBrowserOfficer($ctx['purchasing']->id, (string) Str::uuid())->postJson("{$base}/repfs/{$repf['id']}/quotations", [
            'supplier' => ['supplier_name' => 'Vendor Seq', 'supplier_subtype' => 'wholesaler', 'contact_reference' => 'seq@example.invalid', 'supplier_reference' => 'S-1'],
            'quoted_at' => '2026-11-28T01:00:00.000000Z',
            'valid_until' => '2026-12-20',
            'lead_time_days' => 5,
            'availability_summary' => 'In stock',
            'quality_warranty_terms' => 'Warranty',
            'payment_and_delivery_terms' => 'Net 15',
            'reliability_notes' => null,
            'evidence' => null,
            'lines' => array_map(fn (array $line) => [
                'repf_line_id' => $line['id'], 'variant_id' => $line['variant_id'], 'unit_id' => $line['unit_id'],
                'quoted_quantity' => $qty, 'unit_price_php' => $price, 'notes' => null,
            ], $repf['lines']),
        ])->assertCreated()->json('data.result');

        $sel = $this->asBrowserOfficer($ctx['purchasing']->id, (string) Str::uuid())->postJson("{$base}/repfs/{$repf['id']}/supplier-selection", [
            'expected_repf_version' => 3,
            'expected_repf_material_version' => 1,
            'selected_quotation_id' => $quote['id'],
            'comparable_quotation_ids' => [$quote['id']],
            'selection_rationale' => 'Single tier quote',
            'emergency_waiver' => null,
        ])->assertCreated()->json('data.result');

        $po = $this->asBrowserOfficer($ctx['purchasing']->id, (string) Str::uuid())->postJson("{$base}/purchase-orders", [
            'repf_id' => $repf['id'],
            'supplier_selection_id' => $sel['id'],
            'delivery_location' => $ctx['location']->name,
            'expected_delivery_date' => '2026-12-25',
            'payment_and_delivery_terms' => 'Net 15',
            'lines' => array_map(fn (array $line) => [
                'repf_line_id' => $line['repf_line_id'],
                'quotation_line_id' => $line['id'],
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'ordered_quantity' => $qty,
                'unit_price_php' => $price,
                'specifications' => 'Shirt',
                'notes' => null,
            ], $quote['lines']),
        ])->assertCreated()->json('data.result');

        $pending = $this->asBrowserOfficer($ctx['purchasing']->id, (string) Str::uuid())->postJson("{$base}/purchase-orders/{$po['id']}/submit", [
            'expected_version' => 1, 'expected_material_version' => 1,
        ])->assertOk()->json('data.result');

        $firstLine = $funding === [] ? $pending['lines'][0] : collect($pending['lines'])->firstWhere(
            'repf_line_id', collect($repf['lines'])->firstWhere('trigger_kind', 'so_shortage')['id'],
        );

        return [$pending, $firstLine];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function issuePoViaHttp(array $ctx, string $qty, string $price, array $funding = []): array
    {
        [$pending, $pendingLine] = $this->createPendingApprovalPo($ctx, $qty, $price, $funding);
        $issued = $this->asBrowserOfficer($ctx['budget_approver']->id, (string) Str::uuid())
            ->postJson("/api/v1/chapters/{$ctx['chapter']->id}/purchase-orders/{$pending['id']}/approve", [
                'expected_version' => 2, 'expected_material_version' => 1, 'approval_notes' => 'Approved',
            ])->assertOk()->json('data.result');

        return [$issued, collect($issued['lines'])->firstWhere('id', $pendingLine['id'])];
    }

    /** @return array{0: string, 1: string} */
    private function prepareMatchedPoRm(array $ctx, array $po, array $poLine, string $qty, string $drRef): array
    {
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";
        $line = [
            'source_line_id' => $poLine['id'],
            'variant_id' => $poLine['variant_id'],
            'unit_id' => $poLine['unit_id'],
            'delivered_quantity' => $qty,
            'accepted_quantity' => $qty,
            'damaged_quantity' => '0',
            'rejected_quantity' => '0',
            'unit_valuation_php' => $poLine['unit_price_php'],
            'discrepancy_notes' => null,
            'resolves_discrepancy_id' => null,
        ];
        $rmId = $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->postJson("{$base}/receiving-reports", [
            'source_kind' => 'po',
            'source_id' => $po['id'],
            'source_material_version' => $po['material_version'],
            'originating_hold_id' => null,
            'supplier_dr_reference' => $drRef,
            'supplier_dr_date' => '2026-11-28',
            'location_id' => $ctx['location']->id,
            'lines' => [$line],
        ])->assertCreated()->json('data.result.id');

        $snap = $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->postJson("{$base}/receiving-reports/{$rmId}/inspection", [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'source_material_version' => $po['material_version'],
            'technical_or_requesting_representative_id' => null,
            'inspected_at' => '2026-11-28T03:00:00.000000Z',
            'inspection_notes' => 'Inspected',
            'lines' => [$line],
        ])->assertOk()->json('data.result.snapshot.sha256');

        $paper = $this->uploadRealPaper($ctx, $ctx['receiving'], 'po_supplier_dr', $rmId);
        $ackId = $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->postJson("{$base}/receiving-reports/{$rmId}/evidence-match", [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'snapshot_sha256' => $snap,
            'evidence' => $paper,
            'acknowledged_at' => '2026-11-28T03:05:00.000000Z',
        ])->assertOk()->json('data.result.evidence_acknowledgment.acknowledgment_id');

        return [$rmId, $ackId];
    }

    /** @return array{0: string, 1: string} */
    private function prepareMatchedDaRm(array $ctx, string $daId, string $daLineId, string $qty): array
    {
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";
        $line = [
            'source_line_id' => $daLineId,
            'variant_id' => $ctx['variant']->id,
            'unit_id' => $ctx['unit']->id,
            'delivered_quantity' => $qty,
            'accepted_quantity' => $qty,
            'damaged_quantity' => '0',
            'rejected_quantity' => '0',
            'unit_valuation_php' => '10.00',
            'discrepancy_notes' => null,
            'resolves_discrepancy_id' => null,
        ];
        $rmId = $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->postJson("{$base}/receiving-reports", [
            'source_kind' => 'da',
            'source_id' => $daId,
            'source_material_version' => 1,
            'originating_hold_id' => null,
            'supplier_dr_reference' => null,
            'supplier_dr_date' => null,
            'location_id' => $ctx['location']->id,
            'lines' => [$line],
        ])->assertCreated()->json('data.result.id');

        $snap = $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->postJson("{$base}/receiving-reports/{$rmId}/inspection", [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'source_material_version' => 1,
            'technical_or_requesting_representative_id' => null,
            'inspected_at' => '2026-11-28T04:00:00.000000Z',
            'inspection_notes' => 'Inspected DA',
            'lines' => [$line],
        ])->assertOk()->json('data.result.snapshot.sha256');

        $paper = $this->uploadRealPaper($ctx, $ctx['receiving'], 'da_receipt', $rmId);
        $ackId = $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->postJson("{$base}/receiving-reports/{$rmId}/evidence-match", [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'snapshot_sha256' => $snap,
            'evidence' => $paper,
            'acknowledged_at' => '2026-11-28T04:05:00.000000Z',
        ])->assertOk()->json('data.result.evidence_acknowledgment.acknowledgment_id');

        return [$rmId, $ackId];
    }

    /** @return array{rm_id: string, rm_revision: int, acknowledgment_id: string} */
    private function seedMatchedOpeningRm(array $ctx): array
    {
        $chapterId = $ctx['chapter']->id;
        $base = "/api/v1/chapters/{$chapterId}";
        $lineId = (string) Str::uuid();
        $ipcLines = [[
            'line_id' => $lineId,
            'item_id' => $ctx['item']->id,
            'variant_id' => $ctx['variant']->id,
            'variant_material_version' => 1,
            'unit_id' => $ctx['unit']->id,
            'unit_material_version' => 1,
            'quantity_scale' => 0,
            'historical_variant_label' => 'Medium Shirt',
            'location_id' => $ctx['location']->id,
            'location_material_version' => 1,
            'regular_custodian_ids' => [$ctx['inventory']->id],
            'condition' => 'usable',
            'counted_quantity' => '15',
            'unit_value' => '10.00',
            'valuation_basis' => 'Documented cost basis',
            'provenance_reference' => 'Sheet M-1',
            'restrictions' => [
                'state' => 'unrestricted', 'allowed_uses' => ['internal_use', 'sale', 'booth_custody'],
                'event_ids' => [], 'requesting_unit_ids' => [], 'effective_from' => null,
                'effective_until' => null, 'interpretation_id' => null, 'source_condition_reference' => null,
            ],
        ]];
        $ipc = $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->postJson("{$base}/ipcs", [
            'material' => [
                'cutoff_at' => '2026-11-01T00:00:00.000000Z',
                'informal_movements_suspended' => true,
                'count_team' => [
                    ['user_id' => $ctx['inventory']->id, 'regular_custodian' => true],
                    ['user_id' => $ctx['receiving']->id, 'regular_custodian' => false],
                ],
                'policies' => $ctx['opening_policies'],
                'lines' => $ipcLines,
                'notes' => 'Opening IPC',
            ],
        ])->assertCreated()->json('data.record');

        $rm = $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->postJson("{$base}/opening-rms", [
            'ipc_id' => $ipc['id'],
            'material' => ['ipc_material_version' => 1, 'lines' => [], 'notes' => null],
        ])->assertCreated()->json('data.record');

        $countedAt = now('UTC')->subMinutes(4)->format('Y-m-d\TH:i:s.u\Z');
        $entries = [[
            'ipc_line_id' => $lineId,
            'quantity' => '15',
            'condition' => 'usable',
            'notes' => null,
        ]];
        $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->putJson("{$base}/ipcs/{$ipc['id']}/my-count", [
            'expected_revision' => 1, 'material_version' => 1, 'counted_at' => $countedAt, 'completed' => true, 'signed_at' => $countedAt, 'entries' => $entries,
        ])->assertOk();
        $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->putJson("{$base}/ipcs/{$ipc['id']}/my-count", [
            'expected_revision' => 2, 'material_version' => 1, 'counted_at' => $countedAt, 'completed' => true, 'signed_at' => $countedAt, 'entries' => $entries,
        ])->assertOk();

        $signedIpc = $this->uploadRealPaper($ctx, $ctx['inventory'], 'opening_receipt', $ipc['id']);
        $this->asBrowserOfficer($ctx['inventory']->id, (string) Str::uuid())->postJson("{$base}/ipcs/{$ipc['id']}/submit", [
            'expected_revision' => 3, 'material_version' => 1, 'signed_ipc' => $signedIpc,
        ])->assertOk();
        $authSignedAt = now('UTC')->subMinutes(3)->format('Y-m-d\TH:i:s.u\Z');
        $this->asBrowserOfficer($ctx['head']->id, (string) Str::uuid())->postJson("{$base}/ipcs/{$ipc['id']}/authorizations", [
            'duty' => 'CHAPTER_HEAD', 'expected_revision' => 4, 'material_version' => 1, 'signed_at' => $authSignedAt,
        ])->assertOk();
        $this->asBrowserOfficer($ctx['finance']->id, (string) Str::uuid())->postJson("{$base}/ipcs/{$ipc['id']}/authorizations", [
            'duty' => 'FINANCE', 'expected_revision' => 5, 'material_version' => 1, 'signed_at' => $authSignedAt,
        ])->assertOk();

        $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->putJson("{$base}/opening-rms/{$rm['id']}", [
            'expected_revision' => 1,
            'reason' => 'Populate Opening RM lines',
            'material' => [
                'ipc_material_version' => 1,
                'lines' => [[
                    'ipc_line_id' => $lineId,
                    'accepted_quantity' => '15',
                    'damaged_quantity' => '0',
                    'rejected_quantity' => '0',
                    'accepted_value' => '150.00',
                    'finding_reason' => null,
                ]],
                'notes' => 'Opening RM',
            ],
        ])->assertOk();

        $insp = $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->postJson("{$base}/opening-rms/{$rm['id']}/inspection", [
            'expected_revision' => 2,
            'ipc_material_version' => 1,
            'inspected_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            'technical_representative_id' => null,
            'inspection_notes' => 'Inspected at receiving table',
        ])->assertOk()->json('data.record');

        $paper = $this->uploadRealPaper($ctx, $ctx['receiving'], 'opening_receipt', $rm['id']);
        $matched = $this->asBrowserOfficer($ctx['receiving']->id, (string) Str::uuid())->postJson("{$base}/opening-rms/{$rm['id']}/evidence-match", [
            'expected_revision' => $insp['revision'],
            'material_version' => 2,
            'snapshot_sha256' => $insp['snapshot_sha256'],
            'bytes' => $paper,
            'acknowledged_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
        ])->assertOk()->json('data.record');

        return [
            'rm_id' => $rm['id'],
            'rm_revision' => $matched['revision'],
            'acknowledgment_id' => $matched['acknowledgment']['acknowledgment_id'],
        ];
    }

    /** @return array<string, mixed> */
    private function uploadRealPaper(array $ctx, User $actor, string $purpose, string $recordId): array
    {
        $pdf = $this->validPaperPdf("Concurrency {$purpose} {$recordId}");
        $uploaded = $this->sendRawMultipartPaper(
            "/api/v1/chapters/{$ctx['chapter']->id}/evidence",
            $actor->id,
            (string) Str::uuid(),
            ['purpose' => $purpose, 'record_id' => $recordId],
            [['filename' => 'paper.pdf', 'media_type' => 'application/pdf', 'bytes' => $pdf]],
        )->assertCreated()->json('data');

        return [
            'evidence_id' => $uploaded['evidence_id'],
            'version_id' => $uploaded['version_id'],
            'attachments' => [[
                'attachment_id' => $uploaded['attachments'][0]['attachment_id'],
                'sha256' => hash('sha256', $pdf),
            ]],
        ];
    }

    private function officer(Chapter $chapter, array $duties, ?string $unitId = null, ?string $limitPhp = null): User
    {
        $id = (string) Str::uuid();
        $user = User::create([
            'id' => $id,
            'name' => 'Officer '.substr($id, 0, 6),
            'public_id' => "conc-{$id}@example.invalid",
            'email' => "conc-{$id}@example.invalid",
            'password_hash' => Hash::make('Synthetic test credential'),
            'status' => 'active',
            'version' => 1,
        ]);
        $user->memberships()->create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $chapter->id,
            'membership_status' => 'active',
            'version' => 1,
        ]);
        foreach ($duties as $duty) {
            $scope = ($unitId !== null && in_array($duty, ['COMMITTEE_REQUESTER', 'RF_APPROVER'], true))
                ? ['unit_id' => $unitId]
                : ($limitPhp !== null && in_array($duty, ['BUDGET_APPROVER', 'CHAPTER_HEAD'], true)
                    ? ['limit_php' => $limitPhp]
                    : null);
            $user->dutyGrants()->create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $chapter->id,
                'duty_code' => $duty,
                'status' => 'active',
                'is_alternate' => false,
                'scope' => $scope,
                'valid_from' => now()->subDay(),
                'version' => 1,
            ]);
        }

        return $user;
    }
}
