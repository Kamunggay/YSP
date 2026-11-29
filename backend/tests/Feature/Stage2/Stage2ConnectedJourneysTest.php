<?php

namespace Tests\Feature\Stage2;

use App\Models\ActualIssue;
use App\Models\AuditLog;
use App\Models\CatalogueItem;
use App\Models\CatalogueLocation;
use App\Models\CatalogueUnit;
use App\Models\CatalogueVariant;
use App\Models\Chapter;
use App\Models\ChapterOpeningGuard;
use App\Models\DomainNotificationOutbox;
use App\Models\Donation;
use App\Models\EvidenceBinding;
use App\Models\InternalRf;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\PolicyRecord;
use App\Models\PurchaseOrder;
use App\Models\ReceivingDiscrepancy;
use App\Models\Repf;
use App\Models\Stage2RecordHistory;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Shared\CanonicalJson;
use Brick\Math\BigDecimal;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class Stage2ConnectedJourneysTest extends TestCase
{
    use AuthenticatesBrowserOfficer, DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires real MySQL connection.');
        }

        Storage::fake('evidence');
    }

    public function test_journey_1_net_shortage_to_repf_po_cancel_internal_rf_and_demand_changed_alerts(): void
    {
        $ctx = $this->seedFullChapterContext();
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";

        // 1. Create, submit, and approve an Internal RF for 10 units
        $rf = $this->createAndApproveRf($ctx, '10');
        $rfLineId = $rf['lines'][0]['id'];

        // 2. Live GET /replenishment/needs via Glenn's ComputeNetShortageSnapshotParticipant
        $needs = $this->asBrowserOfficer($ctx['inventory']->id)
            ->get("{$base}/replenishment/needs?variant_id={$ctx['variant']->id}")
            ->assertOk();
        $needs->assertJsonPath('data.0.variant_id', $ctx['variant']->id)
            ->assertJsonPath('data.0.unreserved_approved_rf_shortage', '10')
            ->assertJsonPath('data.0.uncovered_rf_shortage_quantity', '10')
            ->assertJsonPath('data.0.proposed_uncovered_quantity', '160');

        // 3. Create, submit, and budget-approve a RepF (line 1: rf_shortage=10, line 2: rop_replenishment=10)
        $repfBody = [
            'funding_source' => 'chapter_funds',
            'urgency' => 'normal',
            'justification' => 'Connected RF shortage and ROP replenishment',
            'lines' => [
                [
                    'trigger_kind' => 'rf_shortage',
                    'variant_id' => $ctx['variant']->id,
                    'unit_id' => $ctx['unit']->id,
                    'rf_id' => $rf['id'],
                    'rf_line_id' => $rfLineId,
                    'requested_quantity' => '10',
                    'estimated_unit_cost_php' => '12.50',
                    'needed_by' => '2026-12-20T00:00:00.000000Z',
                    'additional_purchase_reason' => null,
                    'notes' => null,
                ],
                [
                    'trigger_kind' => 'rop_replenishment',
                    'variant_id' => $ctx['variant']->id,
                    'unit_id' => $ctx['unit']->id,
                    'rf_id' => null,
                    'rf_line_id' => null,
                    'requested_quantity' => '10',
                    'estimated_unit_cost_php' => '12.50',
                    'needed_by' => '2026-12-20T00:00:00.000000Z',
                    'additional_purchase_reason' => null,
                    'notes' => null,
                ],
            ],
        ];
        $repfDraft = $this->write($ctx['inventory'], "{$base}/repfs", $repfBody)->assertCreated()->json('data.result');
        $repfId = $repfDraft['id'];
        $rfShortageRepfLineId = $repfDraft['lines'][0]['id'];
        $this->assertSame('10', $repfDraft['lines'][0]['net_need_breakdown']['uncovered_need']);

        $this->write($ctx['inventory'], "{$base}/repfs/{$repfId}/submit", ['expected_version' => 1, 'expected_material_version' => 1])
            ->assertOk();
        $approvedRepf = $this->write($ctx['budget_approver'], "{$base}/repfs/{$repfId}/budget-review", [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'decision' => 'approve',
            'reason' => null,
        ])->assertOk()->json('data.result');
        $this->assertSame('approved', $approvedRepf['status']);

        // 4. Add quotation + emergency waiver selection + create/submit/approve PO for the rf_shortage line (leaving ROP line open so RepF stays partially_ordered)
        $quote = $this->createQuotation($ctx, $repfId, $rfShortageRepfLineId, '10', '12.50', 'Vendor One');
        $sel = $this->write($ctx['head'], "{$base}/repfs/{$repfId}/supplier-selection", [
            'expected_repf_version' => 3,
            'expected_repf_material_version' => 1,
            'selected_quotation_id' => $quote['id'],
            'comparable_quotation_ids' => [$quote['id']],
            'selection_rationale' => 'Urgent fulfillment',
            'emergency_waiver' => [
                'reason' => 'Single emergency supplier available',
            ],
        ])->assertCreated()->json('data.result');

        $po = $this->write($ctx['purchasing'], "{$base}/purchase-orders", [
            'repf_id' => $repfId,
            'supplier_selection_id' => $sel['id'],
            'delivery_location' => $ctx['location']->name,
            'expected_delivery_date' => '2026-12-15',
            'payment_and_delivery_terms' => 'Net 15',
            'lines' => [[
                'repf_line_id' => $rfShortageRepfLineId,
                'quotation_line_id' => $quote['lines'][0]['id'],
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'ordered_quantity' => '10',
                'unit_price_php' => '12.50',
                'specifications' => 'Chapter shirt',
                'notes' => null,
            ]],
        ])->assertCreated()->json('data.result');
        $poId = $po['id'];
        $this->write($ctx['purchasing'], "{$base}/purchase-orders/{$poId}/submit", ['expected_version' => 1, 'expected_material_version' => 1])->assertOk();
        $this->write($ctx['po_approver'], "{$base}/purchase-orders/{$poId}/approve", [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'approval_notes' => 'Approved',
        ])->assertOk()->assertJsonPath('data.result.status', 'issued');

        // 5. Cancel the approved Internal RF via Stage 1 cancelInternalRf -> propagates PRC-08 flags & events
        $rfBefore = InternalRf::findOrFail($rf['id']);
        $repfBefore = Repf::findOrFail($repfId);
        $poBefore = PurchaseOrder::findOrFail($poId);

        $this->write($ctx['requester'], "{$base}/internal-rfs/{$rf['id']}/cancel", [
            'reason' => 'Program canceled',
            'expected_version' => $rfBefore->version,
            'expected_material_version' => $rfBefore->material_version,
            'expected_progress_version' => $rfBefore->progress_version,
        ])->assertOk()
            ->assertJsonPath('data.result.status', 'canceled')
            ->assertJsonPath('data.result.fulfillment', 'closed_canceled');

        $repfView = $this->asBrowserOfficer($ctx['purchasing']->id)->get("{$base}/repfs/{$repfId}")->assertOk()->json('data');
        $this->assertTrue($repfView['linked_demand_canceled']);
        $this->assertSame($repfBefore->version + 1, $repfView['version']);
        $this->assertSame($repfBefore->material_version, $repfView['material_version']);
        $this->assertTrue($repfView['lines'][0]['linked_demand_canceled']);
        $this->assertNotNull($repfView['lines'][0]['linked_demand_canceled_at']);
        $this->assertFalse($repfView['lines'][1]['linked_demand_canceled']);
        $this->assertNull($repfView['lines'][1]['linked_demand_canceled_at']);

        $poView = $this->asBrowserOfficer($ctx['purchasing']->id)->get("{$base}/purchase-orders/{$poId}")->assertOk()->json('data');
        $this->assertTrue($poView['linked_demand_canceled']);
        $this->assertSame($poBefore->version + 1, $poView['version']);
        $this->assertSame($poBefore->material_version, $poView['material_version']);
        $this->assertTrue($poView['lines'][0]['linked_demand_canceled']);
        $this->assertNotNull($poView['lines'][0]['linked_demand_canceled_at']);

        $this->assertTrue(Stage2RecordHistory::where('record_kind', 'repf')->where('record_id', $repfId)->where('event_type', 'linked_demand_canceled')->exists());
        $this->assertTrue(Stage2RecordHistory::where('record_kind', 'purchase_order')->where('record_id', $poId)->where('event_type', 'linked_demand_canceled')->exists());

        $this->assertTrue(DomainNotificationOutbox::where('resource_id', $rf['id'])->where('event_name', 'stage1.internal-rf.changed.v1')->where('resource_version', $rfBefore->version + 1)->exists());
        $this->assertTrue(DomainNotificationOutbox::where('resource_id', $repfId)->where('event_name', 'stage2.repf.changed.v1')->where('resource_version', $repfBefore->version + 1)->exists());
        $this->assertTrue(DomainNotificationOutbox::where('resource_id', $poId)->where('event_name', 'stage2.purchase-order.changed.v1')->where('resource_version', $poBefore->version + 1)->exists());

        // Live derived demand_changed alerts surface for both RepF and PO
        $alerts = $this->asBrowserOfficer($ctx['head']->id)->get("{$base}/alerts?alert_type=demand_changed")->assertOk();
        $alertTargets = collect($alerts->json('data'))->pluck('record_id')->all();
        $this->assertContains($repfId, $alertTargets);
        $this->assertContains($poId, $alertTargets);
    }

    public function test_journey_2_3_6_quotations_po_inbound_partial_receiving_short_close_reports_candidates_consent_and_rf_issue(): void
    {
        $ctx = $this->seedFullChapterContext();
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";

        // Journey 2: Comparable quotations + PO issuance -> live Stage 1 inbound_open_po updates without usable stock
        [$po1, $po1Line] = $this->issuePoViaHttp($ctx, '100', '12.50', comparableQuotes: true);
        $this->asBrowserOfficer($ctx['inventory']->id)->get("{$base}/stock/variants/{$ctx['variant']->id}")->assertOk()
            ->assertJsonPath('data.views.usable_stockroom_on_hand.quantity', '0')
            ->assertJsonPath('data.views.available_to_allocate.quantity', '0')
            ->assertJsonPath('data.views.inbound_open_po.quantity', '100');
        $this->asBrowserOfficer($ctx['inventory']->id)->get("{$base}/stock")->assertOk()
            ->assertJsonPath('data.0.views.inbound_open_po.quantity', '100');

        // Journey 3: PO 100 / RM1 40 accepted + 10 rejected -> 40 immediately usable, 60 inbound, open discrepancy
        [$rm1Id] = $this->postPoReceivingReport($ctx, $po1, $po1Line, '50', '40', '0', '10', 'DR-RM-1', '10 units rejected');
        $this->asBrowserOfficer($ctx['inventory']->id)->get("{$base}/stock/variants/{$ctx['variant']->id}")->assertOk()
            ->assertJsonPath('data.views.usable_stockroom_on_hand.quantity', '40')
            ->assertJsonPath('data.views.available_to_allocate.quantity', '40')
            ->assertJsonPath('data.views.quarantined_rejected.quantity', '10')
            ->assertJsonPath('data.views.inbound_open_po.quantity', '60');

        $discId = ReceivingDiscrepancy::where('rm_id', $rm1Id)->value('id');
        $this->assertNotNull($discId);
        $this->write($ctx['purchasing'], "{$base}/receiving-discrepancies/{$discId}/notify-supplier", [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'supplier_contact_reference' => 'SUP-REPL-1',
            'notification_notes' => 'Replace 10 rejected units + deliver remaining 50.',
            'expected_resolution_date' => '2026-12-20',
        ])->assertOk();
        $this->write($ctx['purchasing'], "{$base}/receiving-discrepancies/{$discId}/resolutions", [
            'action' => 'start_review',
            'expected_version' => 2,
            'expected_material_version' => 1,
            'review_notes' => 'Replacement shipment scheduled.',
        ])->assertOk();

        // Replacement PO-RM2 (60 accepted, total 100) -> completes PO, inbound_open_po=0, discrepancy resolved
        [$rm2Id] = $this->postPoReceivingReport($ctx, $po1, $po1Line, '60', '60', '0', '0', 'DR-RM-2', null, $discId);
        $discPaper = $this->uploadPaper($ctx, $ctx['receiving'], 'receiving_discrepancy', $discId);
        $this->write($ctx['receiving'], "{$base}/receiving-discrepancies/{$discId}/resolutions", [
            'action' => 'resolve',
            'expected_version' => 3,
            'expected_material_version' => 1,
            'resolution_kind' => 'supplier_replacement_received',
            'reason' => 'Replacement accepted on RM2.',
            'replacement_rm_id' => $rm2Id,
            'quarantined_lot_disposition' => 'returned_to_supplier_physically',
            'evidence' => $discPaper,
            'signed_at' => '2026-11-28T04:00:00.000000Z',
        ])->assertOk()->assertJsonPath('data.result.status', 'resolved');

        $this->asBrowserOfficer($ctx['inventory']->id)->get("{$base}/stock/variants/{$ctx['variant']->id}")->assertOk()
            ->assertJsonPath('data.views.usable_stockroom_on_hand.quantity', '100')
            ->assertJsonPath('data.views.inbound_open_po.quantity', '0');

        // Second PO short-close preserves quarantined rejected lot (never auto-cleared)
        $rfShortClose = $this->createAndApproveRf($ctx, '120');
        [$po2, $po2Line] = $this->issuePoViaHttp($ctx, '20', '12.50', comparableQuotes: false, rfId: $rfShortClose['id'], rfLineId: $rfShortClose['lines'][0]['id']);
        [$rm3Id] = $this->postPoReceivingReport($ctx, $po2, $po2Line, '15', '10', '0', '5', 'DR-RM-3', '5 torn on arrival');
        $rejectedLot = InventoryLot::where('source_id', $rm3Id)->where('condition', 'REJECTED')->firstOrFail();
        $po2Fresh = PurchaseOrder::findOrFail($po2['id']);
        $this->write($ctx['po_approver'], "{$base}/purchase-orders/{$po2['id']}/close-short", [
            'expected_version' => $po2Fresh->version,
            'expected_material_version' => $po2Fresh->material_version,
            'reason' => 'Supplier discontinued remaining 5.',
        ])->assertOk()->assertJsonPath('data.result.status', 'closed_short');
        $rejectedLot->refresh();
        $this->assertSame('REJECTED', $rejectedLot->condition);
        $this->assertSame('5.000000', (string) $rejectedLot->quantity_on_hand);

        // Journey 6: Alerts, JSON + /print reports, candidates, partial-consent gate, & repeated signed RF issue
        $this->asBrowserOfficer($ctx['head']->id)->get("{$base}/alerts")->assertOk();
        $date = now('Asia/Manila')->toDateString();
        $period = "date_from={$date}&date_to={$date}";
        foreach (['inventory', 'procurement', 'control'] as $kind) {
            $this->asBrowserOfficer($ctx['head']->id)->get("{$base}/reports/{$kind}?{$period}")->assertOk();
            $this->asBrowserOfficer($ctx['head']->id)->get("{$base}/reports/{$kind}/print?{$period}")->assertOk()
                ->assertHeader('X-Content-Type-Options', 'nosniff');
        }

        // Candidate endpoints
        $officers = $this->asBrowserOfficer($ctx['inventory']->id)
            ->get("{$base}/candidates/officers?duty=COMMITTEE_REQUESTER&requesting_unit_id={$ctx['requesting_unit_id']}")
            ->assertOk();
        $this->assertContains($ctx['requester']->id, collect($officers->json('data'))->pluck('user_id')->all());

        // Create & approve RF for 10 units and reserve 4 from newly accepted PO replenishment lot
        $rf = $this->createAndApproveRf($ctx, '10');
        $rfLineId = $rf['lines'][0]['id'];
        $acceptedLot = InventoryLot::where('source_id', $rm1Id)->where('condition', 'USABLE')->firstOrFail();

        $prepRes = $this->write($ctx['inventory'], "{$base}/internal-rfs/{$rf['id']}/reservation-preparations", [
            'expected_rf_version' => $rf['version'],
            'expected_rf_material_version' => $rf['material_version'],
            'expected_rf_progress_version' => $rf['progress_version'],
            'rf_line_id' => $rfLineId,
            'targets' => [[
                'stock_lot_id' => $acceptedLot->id,
                'basis_segment_id' => $acceptedLot->basis_segment_id,
                'offset_quantity' => '0',
                'quantity' => '4',
                'expected_lot_material_version' => $acceptedLot->material_version,
                'expected_stock_version' => $acceptedLot->stock_version,
            ]],
            'override_policy_id' => null,
            'reason' => 'Reserve 4 from accepted PO lot',
        ])->assertCreated()->json('data.resource_id');

        $reservation = $this->write($ctx['inventory'], "{$base}/internal-rfs/{$rf['id']}/reservation-preparations/{$prepRes}/commit", [
            'expected_preparation_version' => 1,
            'expected_rf_version' => $rf['version'],
            'expected_rf_material_version' => $rf['material_version'],
            'expected_rf_progress_version' => $rf['progress_version'],
        ])->assertCreated()->json('data.result');

        // Prepare partial issue (2 out of 10) with recipient_accepts_partial=false
        $acceptedLot->refresh();
        $rfFresh = InternalRf::findOrFail($rf['id']);
        $issueDraft = $this->write($ctx['inventory'], "{$base}/internal-rfs/{$rf['id']}/actual-issues", [
            'expected_rf_version' => $rfFresh->version,
            'expected_rf_material_version' => $rfFresh->material_version,
            'expected_rf_progress_version' => $rfFresh->progress_version,
            'recipient_id' => $ctx['requester']->id,
            'recipient_name' => $ctx['requester']->name,
            'lines' => [[
                'rf_line_id' => $rfLineId,
                'reservation_id' => $reservation['id'],
                'expected_reservation_version' => $reservation['version'],
                'expected_reservation_material_version' => $reservation['material_version'],
                'targets' => [[
                    'stock_lot_id' => $acceptedLot->id,
                    'basis_segment_id' => $acceptedLot->basis_segment_id,
                    'offset_quantity' => '0',
                    'quantity' => '2',
                    'expected_lot_material_version' => $acceptedLot->material_version,
                    'expected_stock_version' => $acceptedLot->stock_version,
                ]],
            ]],
            'handed_over_at' => now('UTC')->subMinutes(2)->format('Y-m-d\TH:i:s.u\Z'),
            'acknowledged_at' => now('UTC')->subMinute()->format('Y-m-d\TH:i:s.u\Z'),
            'recipient_accepts_partial' => false,
        ])->assertCreated()->json('data');

        // Upload actual_issue paper and verify /candidates/evidence surfaces it
        $issuePaper = $this->uploadPaper($ctx, $ctx['inventory'], 'actual_issue', $issueDraft['id']);
        $evCandidates = $this->asBrowserOfficer($ctx['inventory']->id)
            ->get("{$base}/candidates/evidence?purpose=actual_issue&record_id={$issueDraft['id']}")
            ->assertOk();
        $this->assertContains($issuePaper['evidence_id'], collect($evCandidates->json('data'))->pluck('evidence_id')->all());

        // Unchecked partial consent -> reject acknowledgment BEFORE binding evidence
        $movBeforeReject = InventoryMovement::count();
        $bindingsBeforeReject = EvidenceBinding::count();
        $this->write($ctx['inventory'], "{$base}/actual-issues/{$issueDraft['id']}/acknowledgments", [
            'expected_version' => $issueDraft['version'],
            'expected_material_version' => $issueDraft['material_version'],
            'expected_snapshot' => $issueDraft['snapshot'],
            'evidence' => $issuePaper,
            'matches_paper' => true,
        ])->assertConflict()->assertJsonPath('error.code', 'recipient_invalid');

        $this->assertSame($bindingsBeforeReject, EvidenceBinding::count());
        $this->assertSame($movBeforeReject, InventoryMovement::count());
        $this->assertSame('prepared', ActualIssue::findOrFail($issueDraft['id'])->status);
        $this->assertSame(1, ActualIssue::findOrFail($issueDraft['id'])->version);
        $this->assertSame('4.000000', (string) StockReservation::findOrFail($reservation['id'])->active_quantity);
        $this->assertSame($rfFresh->progress_version, InternalRf::findOrFail($rf['id'])->progress_version);

        // Even if an EvidenceBinding row existed in DB, post MUST still reject recipient_accepts_partial=false
        $bindingId = (string) Str::uuid();
        $seededBinding = EvidenceBinding::create([
            'id' => $bindingId,
            'chapter_id' => $ctx['chapter']->id,
            'evidence_id' => $issuePaper['evidence_id'],
            'blob_id' => $issuePaper['attachments'][0]['attachment_id'],
            'source_type' => 'actual_issue',
            'source_id' => $issueDraft['id'],
            'recipient_name' => $ctx['requester']->name,
            'item_fingerprint' => $issueDraft['snapshot']['sha256'],
            'match_projection' => [
                'acknowledgment_id' => $bindingId,
                'matched_by' => $ctx['inventory']->id,
                'matched_at' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
                'recipient_id' => $ctx['requester']->id,
                'acknowledged_at' => $issueDraft['acknowledged_at'],
                'snapshot' => $issueDraft['snapshot'],
                'bytes' => $issuePaper,
            ],
            'created_at' => now('UTC'),
            'status' => 'active',
        ]);
        ActualIssue::whereKey($issueDraft['id'])->update([
            'status' => 'acknowledged',
            'handover_fence' => 'unresolved',
            'evidence_binding_id' => $seededBinding->id,
            'matched_by_user_id' => $ctx['inventory']->id,
            'matched_at' => now('UTC'),
        ]);
        $this->write($ctx['inventory'], "{$base}/actual-issues/{$issueDraft['id']}/post", [
            'expected_version' => $issueDraft['version'],
            'expected_material_version' => $issueDraft['material_version'],
            'expected_rf_version' => $rfFresh->version,
            'expected_rf_material_version' => $rfFresh->material_version,
            'expected_rf_progress_version' => $rfFresh->progress_version,
            'acknowledgment_id' => $seededBinding->id,
            'current_sources' => [[
                'reservation_id' => $reservation['id'],
                'expected_version' => $reservation['version'],
                'expected_material_version' => $reservation['material_version'],
                'targets' => [[
                    'stock_lot_id' => $acceptedLot->id,
                    'basis_segment_id' => $acceptedLot->basis_segment_id,
                    'offset_quantity' => '0',
                    'quantity' => '2',
                    'expected_lot_material_version' => $acceptedLot->material_version,
                    'expected_stock_version' => $acceptedLot->stock_version,
                ]],
            ]],
        ])->assertConflict()->assertJsonPath('error.code', 'recipient_invalid');
        $this->assertSame($movBeforeReject, InventoryMovement::count());
        $this->assertSame('acknowledged', ActualIssue::findOrFail($issueDraft['id'])->status);
        $this->assertSame('4.000000', (string) StockReservation::findOrFail($reservation['id'])->active_quantity);
        $this->assertSame($rfFresh->progress_version, InternalRf::findOrFail($rf['id'])->progress_version);

        // Reset seeded state cleanly via revise with recipient_accepts_partial=true, match, and post
        ActualIssue::whereKey($issueDraft['id'])->update([
            'status' => 'prepared',
            'handover_fence' => 'none',
            'evidence_binding_id' => null,
            'matched_by_user_id' => null,
            'matched_at' => null,
        ]);
        $seededBinding->delete();

        $revised = $this->putWrite($ctx['inventory'], "{$base}/actual-issues/{$issueDraft['id']}", [
            'expected_version' => $issueDraft['version'],
            'expected_material_version' => $issueDraft['material_version'],
            'expected_rf_version' => $rfFresh->version,
            'expected_rf_material_version' => $rfFresh->material_version,
            'expected_rf_progress_version' => $rfFresh->progress_version,
            'recipient_id' => $ctx['requester']->id,
            'recipient_name' => $ctx['requester']->name,
            'lines' => [[
                'rf_line_id' => $rfLineId,
                'reservation_id' => $reservation['id'],
                'expected_reservation_version' => $reservation['version'],
                'expected_reservation_material_version' => $reservation['material_version'],
                'targets' => [[
                    'stock_lot_id' => $acceptedLot->id,
                    'basis_segment_id' => $acceptedLot->basis_segment_id,
                    'offset_quantity' => '0',
                    'quantity' => '2',
                    'expected_lot_material_version' => $acceptedLot->material_version,
                    'expected_stock_version' => $acceptedLot->stock_version,
                ]],
            ]],
            'handed_over_at' => now('UTC')->subMinutes(2)->format('Y-m-d\TH:i:s.u\Z'),
            'acknowledged_at' => now('UTC')->subMinute()->format('Y-m-d\TH:i:s.u\Z'),
            'recipient_accepts_partial' => true,
        ])->assertOk()->json('data');

        $issuePaper2 = $this->uploadPaper($ctx, $ctx['inventory'], 'actual_issue', $revised['id']);
        $matched = $this->write($ctx['inventory'], "{$base}/actual-issues/{$revised['id']}/acknowledgments", [
            'expected_version' => $revised['version'],
            'expected_material_version' => $revised['material_version'],
            'expected_snapshot' => $revised['snapshot'],
            'evidence' => $issuePaper2,
            'matches_paper' => true,
        ])->assertOk()->json('data.result');

        $this->write($ctx['inventory'], "{$base}/actual-issues/{$revised['id']}/post", [
            'expected_version' => $matched['version'],
            'expected_material_version' => $matched['material_version'],
            'expected_rf_version' => $rfFresh->version,
            'expected_rf_material_version' => $rfFresh->material_version,
            'expected_rf_progress_version' => $rfFresh->progress_version,
            'acknowledgment_id' => $matched['acknowledgment']['acknowledgment_id'],
            'current_sources' => [[
                'reservation_id' => $reservation['id'],
                'expected_version' => $reservation['version'],
                'expected_material_version' => $reservation['material_version'],
                'targets' => [[
                    'stock_lot_id' => $acceptedLot->id,
                    'basis_segment_id' => $acceptedLot->basis_segment_id,
                    'offset_quantity' => '0',
                    'quantity' => '2',
                    'expected_lot_material_version' => $acceptedLot->material_version,
                    'expected_stock_version' => $acceptedLot->stock_version,
                ]],
            ]],
        ])->assertOk()->assertJsonPath('status', 'posted');

        $this->asBrowserOfficer($ctx['requester']->id)->get("{$base}/internal-rfs/{$rf['id']}")->assertOk()
            ->assertJsonPath('data.fulfillment', 'partially_issued')
            ->assertJsonPath('data.lines.0.progress.issued_quantity', '2')
            ->assertJsonPath('data.lines.0.progress.remaining_quantity', '8');

        // Repeated RF partial handover from the same reservation + allocation queue check
        $this->asBrowserOfficer($ctx['inventory']->id)->get("{$base}/allocation-queue")->assertOk();
        $rfAfterFirstIssue = InternalRf::findOrFail($rf['id']);
        $resAfterFirstIssue = StockReservation::findOrFail($reservation['id']);
        $acceptedLot->refresh();
        $secondIssueDraft = $this->write($ctx['inventory'], "{$base}/internal-rfs/{$rf['id']}/actual-issues", [
            'expected_rf_version' => $rfAfterFirstIssue->version,
            'expected_rf_material_version' => $rfAfterFirstIssue->material_version,
            'expected_rf_progress_version' => $rfAfterFirstIssue->progress_version,
            'recipient_id' => $ctx['requester']->id,
            'recipient_name' => $ctx['requester']->name,
            'lines' => [[
                'rf_line_id' => $rfLineId,
                'reservation_id' => $resAfterFirstIssue->id,
                'expected_reservation_version' => $resAfterFirstIssue->version,
                'expected_reservation_material_version' => $resAfterFirstIssue->material_version,
                'targets' => [[
                    'stock_lot_id' => $acceptedLot->id,
                    'basis_segment_id' => $acceptedLot->basis_segment_id,
                    'offset_quantity' => '2',
                    'quantity' => '2',
                    'expected_lot_material_version' => $acceptedLot->material_version,
                    'expected_stock_version' => $acceptedLot->stock_version,
                ]],
            ]],
            'handed_over_at' => now('UTC')->subMinutes(2)->format('Y-m-d\TH:i:s.u\Z'),
            'acknowledged_at' => now('UTC')->subMinute()->format('Y-m-d\TH:i:s.u\Z'),
            'recipient_accepts_partial' => true,
        ])->assertCreated()->json('data');

        $secondPaper = $this->uploadPaper($ctx, $ctx['inventory'], 'actual_issue', $secondIssueDraft['id']);
        $secondMatched = $this->write($ctx['inventory'], "{$base}/actual-issues/{$secondIssueDraft['id']}/acknowledgments", [
            'expected_version' => $secondIssueDraft['version'],
            'expected_material_version' => $secondIssueDraft['material_version'],
            'expected_snapshot' => $secondIssueDraft['snapshot'],
            'evidence' => $secondPaper,
            'matches_paper' => true,
        ])->assertOk()->json('data.result');

        $this->write($ctx['inventory'], "{$base}/actual-issues/{$secondIssueDraft['id']}/post", [
            'expected_version' => $secondMatched['version'],
            'expected_material_version' => $secondMatched['material_version'],
            'expected_rf_version' => $rfAfterFirstIssue->version,
            'expected_rf_material_version' => $rfAfterFirstIssue->material_version,
            'expected_rf_progress_version' => $rfAfterFirstIssue->progress_version,
            'acknowledgment_id' => $secondMatched['acknowledgment']['acknowledgment_id'],
            'current_sources' => [[
                'reservation_id' => $resAfterFirstIssue->id,
                'expected_version' => $resAfterFirstIssue->version,
                'expected_material_version' => $resAfterFirstIssue->material_version,
                'targets' => [[
                    'stock_lot_id' => $acceptedLot->id,
                    'basis_segment_id' => $acceptedLot->basis_segment_id,
                    'offset_quantity' => '2',
                    'quantity' => '2',
                    'expected_lot_material_version' => $acceptedLot->material_version,
                    'expected_stock_version' => $acceptedLot->stock_version,
                ]],
            ]],
        ])->assertOk()->assertJsonPath('status', 'posted');

        $this->asBrowserOfficer($ctx['requester']->id)->get("{$base}/internal-rfs/{$rf['id']}")->assertOk()
            ->assertJsonPath('data.fulfillment', 'partially_issued')
            ->assertJsonPath('data.lines.0.progress.issued_quantity', '4')
            ->assertJsonPath('data.lines.0.progress.remaining_quantity', '6');
    }

    public function test_journey_4_and_5_missing_source_hold_ipc_block_and_donation_mixed_sku_restriction_resolutions(): void
    {
        $ctx = $this->seedFullChapterContext();
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";

        // Mark opening baseline posted so IPC creation is rejected even when missing-source holds arrive
        $postedRmId = (string) Str::uuid();
        ChapterOpeningGuard::where('chapter_id', $ctx['chapter']->id)->update([
            'posted_rm_id' => $postedRmId,
            'posted_at' => now('UTC'),
        ]);

        // Journey 4: Missing-source holds never post usable stock and never allow IPC creation
        $hold1 = $this->write($ctx['receiving'], "{$base}/receiving-holds", [
            'arrived_at' => '2026-11-28T03:00:00.000000Z',
            'holding_location_id' => $ctx['location']->id,
            'carrier_or_sender_name' => 'Courier Alpha',
            'sender_kind' => 'carrier',
            'delivery_document_reference' => 'WAYBILL-1',
            'hold_reason' => 'No PO/DA presented at gate',
            'items' => [[
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'item_description' => 'Boxed shirts',
                'arrived_quantity' => '10',
                'condition_notes' => 'Intact',
            ]],
            'intake_evidence' => null,
        ])->assertCreated()
            ->assertJsonPath('data.result.ipc_creation_prohibited', true)
            ->assertJsonPath('data.result.usable_stock_posted', false)
            ->json('data.result');

        $this->write($ctx['inventory'], "{$base}/ipcs", [
            'material' => [
                'cutoff_at' => '2026-11-01T00:00:00.000000Z',
                'informal_movements_suspended' => true,
                'count_team' => [
                    ['user_id' => $ctx['inventory']->id, 'regular_custodian' => true],
                    ['user_id' => $ctx['receiving']->id, 'regular_custodian' => false],
                ],
                'policies' => $ctx['opening_policies'],
                'lines' => [[
                    'line_id' => (string) Str::uuid(),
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
                    'counted_quantity' => '1',
                    'unit_value' => '10.00',
                    'valuation_basis' => 'Slip',
                    'provenance_reference' => 'Hold check',
                    'restrictions' => [
                        'state' => 'unrestricted', 'allowed_uses' => ['internal_use'], 'event_ids' => [],
                        'requesting_unit_ids' => [], 'effective_from' => null, 'effective_until' => null,
                        'interpretation_id' => null, 'source_condition_reference' => null,
                    ],
                ]],
                'notes' => 'Must be rejected after baseline',
            ],
        ])->assertConflict()->assertJsonPath('error.code', 'baseline_already_posted');

        [$po, $poLine] = $this->issuePoViaHttp($ctx, '10', '12.50', comparableQuotes: false);
        $this->write($ctx['receiving'], "{$base}/receiving-holds/{$hold1['id']}/link-source", [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'source_kind' => 'po',
            'source_id' => $po['id'],
            'supplier_dr_reference' => 'DR-HOLD-1',
            'supplier_dr_date' => '2026-11-28',
            'link_notes' => 'Matched to issued PO',
        ])->assertOk()->assertJsonPath('data.result.status', 'linked_to_source');

        $hold2 = $this->write($ctx['receiving'], "{$base}/receiving-holds", [
            'arrived_at' => '2026-11-28T04:00:00.000000Z',
            'holding_location_id' => $ctx['location']->id,
            'carrier_or_sender_name' => 'Courier Beta',
            'sender_kind' => 'unknown',
            'delivery_document_reference' => null,
            'hold_reason' => 'Unverified parcel',
            'items' => [[
                'variant_id' => null,
                'unit_id' => null,
                'item_description' => 'Unknown parcel',
                'arrived_quantity' => '2',
                'condition_notes' => 'Sealed',
            ]],
            'intake_evidence' => null,
        ])->assertCreated()->json('data.result');
        $hold2Paper = $this->uploadPaper($ctx, $ctx['receiving'], 'missing_source_hold', $hold2['id']);
        $this->write($ctx['receiving'], "{$base}/receiving-holds/{$hold2['id']}/reject-return", [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'reason' => 'Returned to carrier',
            'recipient_or_carrier_name' => 'Driver Beta',
            'evidence' => $hold2Paper,
            'signed_at' => '2026-11-28T04:30:00.000000Z',
        ])->assertOk()->assertJsonPath('data.result.status', 'rejected_returned');

        // Journey 5: Mixed-SKU DA (bounded + uninterpreted + unrestricted) -> DA-RM -> StockHold + audit_review vs apply
        $otherVariant = CatalogueVariant::create([
            'id' => (string) Str::uuid(), 'chapter_id' => $ctx['chapter']->id, 'item_id' => $ctx['item']->id, 'unit_id' => $ctx['unit']->id,
            'code' => 'SHIRT-L', 'sku' => 'SHIRT-L', 'name' => 'Large Shirt', 'label' => 'Large Shirt',
            'quantity_scale' => 0, 'state' => 'active', 'is_active' => true, 'material_version' => 1,
        ]);
        $qsId = (string) Str::uuid();
        $qsRules = ['unit_id' => $ctx['unit']->id, 'quantity_scale' => 0];
        PolicyRecord::create([
            'id' => $qsId, 'aggregate_id' => $qsId, 'chapter_id' => $ctx['chapter']->id,
            'policy_code' => 'quantity_scale', 'policy_version' => 1,
            'rules_json' => $qsRules, 'effective_from' => now('UTC')->subDay(),
        ]);
        AuditLog::create([
            'chapter_id' => $ctx['chapter']->id, 'user_id' => $ctx['head']->id, 'action' => 'controlled:recordPolicy',
            'entity_type' => 'policy', 'entity_id' => $qsId,
            'details' => [
                'version' => 1, 'subject_id' => $otherVariant->id, 'value_schema_reference' => '#/components/schemas/CatalogueQuantityPolicyValue',
                'value_sha256' => CanonicalJson::sha256($qsRules), 'approvals' => [['authority' => 'CHAPTER_HEAD', 'approver_id' => $ctx['head']->id]],
            ],
        ]);

        $uninterpreted = [
            'state' => 'uninterpreted',
            'allowed_uses' => [],
            'event_ids' => [],
            'requesting_unit_ids' => [],
            'effective_from' => null,
            'effective_until' => null,
            'interpretation_id' => null,
            'source_condition_reference' => 'Donor letter item 2',
        ];
        $bounded = [
            'state' => 'bounded',
            'allowed_uses' => ['internal_use'],
            'event_ids' => [],
            'requesting_unit_ids' => [$ctx['requesting_unit_id']],
            'effective_from' => null,
            'effective_until' => null,
            'interpretation_id' => (string) Str::uuid(),
            'source_condition_reference' => 'Donor letter item 1',
        ];
        $unrestricted = [
            'state' => 'unrestricted',
            'allowed_uses' => [],
            'event_ids' => [],
            'requesting_unit_ids' => [],
            'effective_from' => null,
            'effective_until' => null,
            'interpretation_id' => null,
            'source_condition_reference' => null,
        ];

        $daDraft = $this->write($ctx['inventory'], "{$base}/donations", [
            'donor_name' => 'Mixed SKU Donor',
            'lines' => [
                [
                    'variant_id' => $ctx['variant']->id,
                    'unit_id' => $ctx['unit']->id,
                    'pledged_quantity' => '5',
                    'unit_value_php' => '10.00',
                    'valuation_kind' => 'declared',
                    'valuation_basis' => 'Donor sheet',
                    'condition_notes' => 'New',
                    'restrictions' => $bounded,
                ],
                [
                    'variant_id' => $otherVariant->id,
                    'unit_id' => $ctx['unit']->id,
                    'pledged_quantity' => '4',
                    'unit_value_php' => '15.00',
                    'valuation_kind' => 'estimated',
                    'valuation_basis' => 'Catalog ref',
                    'condition_notes' => 'New',
                    'restrictions' => $uninterpreted,
                ],
                [
                    'variant_id' => $ctx['variant']->id,
                    'unit_id' => $ctx['unit']->id,
                    'pledged_quantity' => '3',
                    'unit_value_php' => '10.00',
                    'valuation_kind' => 'declared',
                    'valuation_basis' => 'Donor sheet',
                    'condition_notes' => 'New',
                    'restrictions' => $unrestricted,
                ],
            ],
        ])->assertCreated()->json('data.result');
        $daId = $daDraft['da_id'];
        $daLineUninterpretedId = $daDraft['lines'][1]['line_id'];

        $this->assertDatabaseCount('sales_orders', 0);
        $this->write($ctx['inventory'], "{$base}/donations/{$daId}/submit", ['expected_version' => 1, 'expected_material_version' => 1])->assertOk();
        $daPaper = $this->uploadPaper($ctx, $ctx['inventory'], 'da_acknowledgment', $daId);
        $this->write($ctx['head'], "{$base}/donations/{$daId}/acknowledge", [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'evidence' => $daPaper,
            'signed_at' => now('UTC')->subMinutes(3)->format('Y-m-d\TH:i:s.u\Z'),
            'confirm_paper_matches' => true,
        ])->assertOk()->assertJsonPath('data.result.status', 'acknowledged');

        // Post DA-RM accepting all 3 mixed-SKU lines
        $daModel = Donation::with('lines')->findOrFail($daId);
        $daLinesInput = [];
        foreach ($daModel->lines as $dLine) {
            $daLinesInput[] = [
                'source_line_id' => $dLine->id,
                'variant_id' => $dLine->variant_id,
                'unit_id' => $dLine->unit_id,
                'delivered_quantity' => (string) BigDecimal::of($dLine->pledged_quantity)->toScale(0),
                'accepted_quantity' => (string) BigDecimal::of($dLine->pledged_quantity)->toScale(0),
                'damaged_quantity' => '0',
                'rejected_quantity' => '0',
                'unit_valuation_php' => (string) $dLine->unit_value_php,
                'discrepancy_notes' => null,
                'resolves_discrepancy_id' => null,
            ];
        }
        $daRmDraft = $this->write($ctx['receiving'], "{$base}/receiving-reports", [
            'source_kind' => 'da',
            'source_id' => $daId,
            'source_material_version' => 1,
            'originating_hold_id' => null,
            'supplier_dr_reference' => null,
            'supplier_dr_date' => null,
            'location_id' => $ctx['location']->id,
            'lines' => $daLinesInput,
        ])->assertCreated()->json('data.result');
        $daRmId = $daRmDraft['id'];

        $daRmSnap = $this->write($ctx['receiving'], "{$base}/receiving-reports/{$daRmId}/inspection", [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'source_material_version' => 1,
            'technical_or_requesting_representative_id' => null,
            'inspected_at' => '2026-11-28T05:00:00.000000Z',
            'inspection_notes' => 'Mixed SKU donation verified.',
            'lines' => $daLinesInput,
        ])->assertOk()->json('data.result.snapshot.sha256');
        $daRmPaper = $this->uploadPaper($ctx, $ctx['receiving'], 'da_receipt', $daRmId);
        $daRmAck = $this->write($ctx['receiving'], "{$base}/receiving-reports/{$daRmId}/evidence-match", [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'snapshot_sha256' => $daRmSnap,
            'evidence' => $daRmPaper,
            'acknowledged_at' => '2026-11-28T05:05:00.000000Z',
        ])->assertOk()->json('data.result.evidence_acknowledgment.acknowledgment_id');
        $this->write($ctx['receiving'], "{$base}/receiving-reports/{$daRmId}/post", [
            'expected_version' => 3,
            'expected_material_version' => 1,
            'source_material_version' => 1,
            'acknowledgment_id' => $daRmAck,
        ])->assertOk();

        $uninterpretedLot = InventoryLot::where('origin_source_line_id', $daLineUninterpretedId)->firstOrFail();
        $this->assertFalse((bool) $uninterpretedLot->immediately_allocatable);

        // Place an independent StockHold on the uninterpreted DA-RM lot
        $holdRes = $this->write($ctx['inventory'], "{$base}/stock-holds", [
            'reason_code' => 'source_dispute',
            'reason' => 'Independent QA hold',
            'targets' => [[
                'stock_lot_id' => $uninterpretedLot->id,
                'basis_segment_id' => $uninterpretedLot->basis_segment_id,
                'offset_quantity' => '0',
                'quantity' => '1',
                'expected_lot_material_version' => $uninterpretedLot->material_version,
                'expected_stock_version' => $uninterpretedLot->stock_version,
            ]],
        ])->assertCreated()->json('data.result');

        // Signed audit_review leaves lot uninterpreted
        $auditPaper = $this->uploadPaper($ctx, $ctx['inventory'], 'donor_restriction_resolution', $daId);
        $daFresh = Donation::findOrFail($daId);
        $this->write($ctx['head'], "{$base}/donations/{$daId}/restriction-resolutions", [
            'expected_version' => $daFresh->version,
            'expected_material_version' => $daFresh->material_version,
            'evidence' => $auditPaper,
            'signed_at' => now('UTC')->subMinutes(2)->format('Y-m-d\TH:i:s.u\Z'),
            'confirm_paper_matches' => true,
            'da_line_id' => $daLineUninterpretedId,
            'reason' => 'Still pending clarification',
            'resolution_kind' => 'audit_review',
            'restrictions' => $uninterpreted,
        ])->assertCreated();
        $this->assertSame('uninterpreted', $uninterpretedLot->fresh()->segments[0]['restrictions']['state']);

        // Signed apply updates posted segments atomically while preserving independent StockHold
        $applyPaper = $this->uploadPaper($ctx, $ctx['inventory'], 'donor_restriction_resolution', $daId);
        $daFresh->refresh();
        $lotEventsBefore = DomainNotificationOutbox::where('event_name', 'stage1.stock-lot.changed.v1')->count();
        $this->write($ctx['head'], "{$base}/donations/{$daId}/restriction-resolutions", [
            'expected_version' => $daFresh->version,
            'expected_material_version' => $daFresh->material_version,
            'evidence' => $applyPaper,
            'signed_at' => now('UTC')->subMinute()->format('Y-m-d\TH:i:s.u\Z'),
            'confirm_paper_matches' => true,
            'da_line_id' => $daLineUninterpretedId,
            'reason' => 'Clarified to unrestricted',
            'resolution_kind' => 'apply',
            'restrictions' => $unrestricted,
        ])->assertCreated();

        $uninterpretedLot->refresh();
        $this->assertSame('unrestricted', $uninterpretedLot->segments[0]['restrictions']['state']);
        $this->assertTrue((bool) $uninterpretedLot->immediately_allocatable);
        $this->assertSame('active', DB::table('stock_holds')->where('id', $holdRes['id'])->value('status'));
        $this->assertSame($lotEventsBefore + 1, DomainNotificationOutbox::where('event_name', 'stage1.stock-lot.changed.v1')->count());
    }

    public function test_post_commit_lost_response_recovery_across_procurement_donation_and_receiving(): void
    {
        $ctx = $this->seedFullChapterContext();
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";
        $dropNextCommit = false;

        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$dropNextCommit): void {
            if ($dropNextCommit && $event->connection->transactionLevel() === 0) {
                $dropNextCommit = false;
                throw new RuntimeException('Simulated post-commit response loss.');
            }
        });

        // 1. Procurement (/procurement-operations/by-key) — submitRepf
        $rf = $this->createAndApproveRf($ctx, '5');
        $repfDraft = $this->write($ctx['inventory'], "{$base}/repfs", [
            'funding_source' => 'chapter_funds',
            'urgency' => 'normal',
            'justification' => 'Lost response recovery test',
            'lines' => [[
                'trigger_kind' => 'rf_shortage',
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'rf_id' => $rf['id'],
                'rf_line_id' => $rf['lines'][0]['id'],
                'requested_quantity' => '5',
                'estimated_unit_cost_php' => '10.00',
                'needed_by' => null,
                'additional_purchase_reason' => null,
                'notes' => null,
            ]],
        ])->assertCreated()->json('data.result');

        $repfSubmitKey = (string) Str::uuid();
        $outboxBeforeRepf = DomainNotificationOutbox::where('resource_id', $repfDraft['id'])->count();
        $dropNextCommit = true;
        $this->write($ctx['inventory'], "{$base}/repfs/{$repfDraft['id']}/submit", [
            'expected_version' => 1,
            'expected_material_version' => 1,
        ], $repfSubmitKey)->assertStatus(500);
        $dropNextCommit = false;

        $replayedRepf = $this->write($ctx['inventory'], "{$base}/repfs/{$repfDraft['id']}/submit", [
            'expected_version' => 1,
            'expected_material_version' => 1,
        ], $repfSubmitKey)->assertOk()->assertHeader('X-Action-Replayed', 'true');
        $this->asBrowserOfficer($ctx['inventory']->id)
            ->get("{$base}/procurement-operations/by-key?operation_name=submitRepf&action_key={$repfSubmitKey}")
            ->assertOk()
            ->assertExactJson($replayedRepf->json());
        $this->assertSame($outboxBeforeRepf + 1, DomainNotificationOutbox::where('resource_id', $repfDraft['id'])->count());

        // 2. Donations (/donation-operations/by-key) — acknowledgeDonation
        $daDraft = $this->write($ctx['inventory'], "{$base}/donations", [
            'donor_name' => 'Recovery Donor',
            'lines' => [[
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'pledged_quantity' => '3',
                'unit_value_php' => '10.00',
                'valuation_kind' => 'declared',
                'valuation_basis' => 'Slip',
                'condition_notes' => 'Good',
                'restrictions' => [
                    'state' => 'unrestricted', 'allowed_uses' => [], 'event_ids' => [], 'requesting_unit_ids' => [],
                    'effective_from' => null, 'effective_until' => null, 'interpretation_id' => null, 'source_condition_reference' => null,
                ],
            ]],
        ])->assertCreated()->json('data.result');
        $this->write($ctx['inventory'], "{$base}/donations/{$daDraft['da_id']}/submit", ['expected_version' => 1, 'expected_material_version' => 1])->assertOk();
        $daPaper = $this->uploadPaper($ctx, $ctx['inventory'], 'da_acknowledgment', $daDraft['da_id']);
        $daAckPayload = [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'evidence' => $daPaper,
            'signed_at' => now('UTC')->subMinute()->format('Y-m-d\TH:i:s.u\Z'),
            'confirm_paper_matches' => true,
        ];
        $daAckKey = (string) Str::uuid();
        $outboxBeforeDa = DomainNotificationOutbox::where('resource_id', $daDraft['da_id'])->count();
        $dropNextCommit = true;
        $this->write($ctx['head'], "{$base}/donations/{$daDraft['da_id']}/acknowledge", $daAckPayload, $daAckKey)->assertStatus(500);
        $dropNextCommit = false;

        $replayedDa = $this->write($ctx['head'], "{$base}/donations/{$daDraft['da_id']}/acknowledge", $daAckPayload, $daAckKey)
            ->assertOk()->assertHeader('X-Action-Replayed', 'true');
        $this->asBrowserOfficer($ctx['head']->id)
            ->get("{$base}/donation-operations/by-key?operation_name=acknowledgeDonation&action_key={$daAckKey}")
            ->assertOk()
            ->assertExactJson($replayedDa->json());
        $this->assertSame($outboxBeforeDa + 1, DomainNotificationOutbox::where('resource_id', $daDraft['da_id'])->count());

        // 3. Receiving (/receiving-operations/by-key) — postReceivingReport
        [$po, $poLine] = $this->issuePoViaHttp($ctx, '10', '10.00', comparableQuotes: false);
        $rmLine = [
            'source_line_id' => $poLine['id'],
            'variant_id' => $ctx['variant']->id,
            'unit_id' => $ctx['unit']->id,
            'delivered_quantity' => '10',
            'accepted_quantity' => '10',
            'damaged_quantity' => '0',
            'rejected_quantity' => '0',
            'unit_valuation_php' => '10.00',
            'discrepancy_notes' => null,
            'resolves_discrepancy_id' => null,
        ];
        $rmId = $this->write($ctx['receiving'], "{$base}/receiving-reports", [
            'source_kind' => 'po',
            'source_id' => $po['id'],
            'source_material_version' => 1,
            'originating_hold_id' => null,
            'supplier_dr_reference' => 'DR-RECOV-1',
            'supplier_dr_date' => '2026-11-28',
            'location_id' => $ctx['location']->id,
            'lines' => [$rmLine],
        ])->assertCreated()->json('data.result.id');
        $snap = $this->write($ctx['receiving'], "{$base}/receiving-reports/{$rmId}/inspection", [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'source_material_version' => 1,
            'technical_or_requesting_representative_id' => null,
            'inspected_at' => '2026-11-28T06:00:00.000000Z',
            'inspection_notes' => 'Inspected',
            'lines' => [$rmLine],
        ])->assertOk()->json('data.result.snapshot.sha256');
        $rmPaper = $this->uploadPaper($ctx, $ctx['receiving'], 'po_supplier_dr', $rmId);
        $ackId = $this->write($ctx['receiving'], "{$base}/receiving-reports/{$rmId}/evidence-match", [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'snapshot_sha256' => $snap,
            'evidence' => $rmPaper,
            'acknowledged_at' => '2026-11-28T06:05:00.000000Z',
        ])->assertOk()->json('data.result.evidence_acknowledgment.acknowledgment_id');

        $postKey = (string) Str::uuid();
        $postPayload = [
            'expected_version' => 3,
            'expected_material_version' => 1,
            'source_material_version' => 1,
            'acknowledgment_id' => $ackId,
        ];
        $outboxBeforeRm = DomainNotificationOutbox::where('resource_id', $rmId)->count();
        $movBeforeRm = InventoryMovement::count();
        $dropNextCommit = true;
        $this->write($ctx['receiving'], "{$base}/receiving-reports/{$rmId}/post", $postPayload, $postKey)->assertStatus(500);
        $dropNextCommit = false;

        $replayedRm = $this->write($ctx['receiving'], "{$base}/receiving-reports/{$rmId}/post", $postPayload, $postKey)
            ->assertOk()->assertHeader('X-Action-Replayed', 'true');
        $this->asBrowserOfficer($ctx['receiving']->id)
            ->get("{$base}/receiving-operations/by-key?operation_name=postReceivingReport&action_key={$postKey}")
            ->assertOk()
            ->assertExactJson($replayedRm->json());
        $this->assertSame($outboxBeforeRm + 1, DomainNotificationOutbox::where('resource_id', $rmId)->count());
        $this->assertSame($movBeforeRm + 1, InventoryMovement::count());
    }

    /** @return array<string, mixed> */
    private function seedFullChapterContext(): array
    {
        $chapter = Chapter::create(['id' => (string) Str::uuid(), 'code' => 'SYN-CONN', 'name' => 'Connected Chapter', 'status' => 'live', 'version' => 1]);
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
        $poApprover = $this->officer($chapter, ['BUDGET_APPROVER', 'CHAPTER_HEAD'], limitPhp: '100000.00');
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
            ['target_level', 'CHAPTER_HEAD', 'CatalogueThresholdPolicyValue', $item->id, ['unit_id' => $unit->id, 'quantity' => '150'], $head->id],
            ['allocation_priority', 'CHAPTER_HEAD', 'AllocationPriorityPolicyValue', null, ['priorities' => [['requesting_unit_id' => $reqUnitId, 'rank' => 1]], 'overrides' => []], $head->id],
            ['reference_series', 'CHAPTER_HEAD', 'RepfReferenceSeriesPolicyValue', null, ['document_kind' => 'REPF', 'prefix' => 'REPF', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila'], $head->id],
            ['reference_series', 'CHAPTER_HEAD', 'PoReferenceSeriesPolicyValue', null, ['document_kind' => 'PO', 'prefix' => 'PO', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila'], $head->id],
            ['reference_series', 'CHAPTER_HEAD', 'DaReferenceSeriesPolicyValue', null, ['document_kind' => 'DA', 'prefix' => 'DA', 'sequence_width' => 6, 'year_basis' => 'Asia/Manila'], $head->id],
            ['purchasing_quotation_policy', 'CHAPTER_HEAD', 'PurchasingQuotationPolicyValue', null, [
                'currency' => 'PHP',
                'tiers' => [
                    ['min_amount_php' => '0.00', 'max_amount_php' => '10000.00', 'minimum_comparable_quotes' => 2],
                    ['min_amount_php' => '10000.01', 'max_amount_php' => null, 'minimum_comparable_quotes' => 3],
                ],
                'emergency_waiver' => [
                    'permitted' => true, 'require_reason' => true, 'minimum_quotes_when_waived' => 1, 'approving_duties' => ['CHAPTER_HEAD'],
                ],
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
            'po_approver' => $poApprover,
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
        $draft = $this->write($ctx['requester'], "{$base}/internal-rfs", [
            'requesting_unit_id' => $ctx['requesting_unit_id'],
            'purpose' => 'internal_use',
            'justification' => 'Committee need',
            'needed_at' => now('UTC')->addDays(7)->format('Y-m-d\TH:i:s.u\Z'),
            'lines' => [[
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'requested_quantity' => $qty,
                'notes' => null,
            ]],
        ])->assertCreated()->json('data.result');

        $this->write($ctx['requester'], "{$base}/internal-rfs/{$draft['id']}/submit", [
            'expected_version' => 1,
            'expected_material_version' => 1,
        ])->assertOk();

        return $this->write($ctx['rf_approver'], "{$base}/internal-rfs/{$draft['id']}/approve", [
            'expected_version' => 2,
            'expected_material_version' => 1,
        ])->assertOk()->json('data.result');
    }

    /** @return array<string, mixed> */
    private function createQuotation(array $ctx, string $repfId, string $repfLineId, string $qty, string $price, string $supplier): array
    {
        return $this->write($ctx['purchasing'], "/api/v1/chapters/{$ctx['chapter']->id}/repfs/{$repfId}/quotations", [
            'supplier' => [
                'supplier_name' => $supplier,
                'supplier_subtype' => 'wholesaler',
                'contact_reference' => strtolower(str_replace(' ', '', $supplier)).'@example.invalid',
                'supplier_reference' => 'SUP-REF',
            ],
            'quoted_at' => '2026-11-28T01:00:00.000000Z',
            'valid_until' => '2026-12-20',
            'lead_time_days' => 5,
            'availability_summary' => 'In stock',
            'quality_warranty_terms' => '30-day warranty',
            'payment_and_delivery_terms' => 'Net 15',
            'reliability_notes' => null,
            'evidence' => null,
            'lines' => [[
                'repf_line_id' => $repfLineId,
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'quoted_quantity' => $qty,
                'unit_price_php' => $price,
                'notes' => null,
            ]],
        ])->assertCreated()->json('data.result');
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function issuePoViaHttp(array $ctx, string $qty, string $price, bool $comparableQuotes, ?string $rfId = null, ?string $rfLineId = null): array
    {
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";
        $repf = $this->write($ctx['inventory'], "{$base}/repfs", [
            'funding_source' => 'chapter_funds',
            'urgency' => 'normal',
            'justification' => $rfLineId !== null ? 'RF shortage restock' : 'ROP restock',
            'lines' => [[
                'trigger_kind' => $rfLineId !== null ? 'rf_shortage' : 'rop_replenishment',
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'rf_id' => $rfId,
                'rf_line_id' => $rfLineId,
                'requested_quantity' => $qty,
                'estimated_unit_cost_php' => $price,
                'needed_by' => null,
                'additional_purchase_reason' => null,
                'notes' => null,
            ]],
        ])->assertCreated()->json('data.result');
        $repfId = $repf['id'];
        $repfLineId = $repf['lines'][0]['id'];
        $this->write($ctx['inventory'], "{$base}/repfs/{$repfId}/submit", ['expected_version' => 1, 'expected_material_version' => 1])->assertOk();
        $this->write($ctx['budget_approver'], "{$base}/repfs/{$repfId}/budget-review", [
            'expected_version' => 2, 'expected_material_version' => 1, 'decision' => 'approve', 'reason' => null,
        ])->assertOk();

        $q1 = $this->createQuotation($ctx, $repfId, $repfLineId, $qty, $price, 'Supplier A');
        $comparableIds = [$q1['id']];
        $selector = $ctx['purchasing'];
        $waiver = ['reason' => 'Emergency waiver'];
        if ($comparableQuotes) {
            $q2 = $this->createQuotation($ctx, $repfId, $repfLineId, $qty, '13.50', 'Supplier B');
            $comparableIds[] = $q2['id'];
            $waiver = null;
        } else {
            $selector = $ctx['head'];
        }

        $sel = $this->write($selector, "{$base}/repfs/{$repfId}/supplier-selection", [
            'expected_repf_version' => 3,
            'expected_repf_material_version' => 1,
            'selected_quotation_id' => $q1['id'],
            'comparable_quotation_ids' => $comparableIds,
            'selection_rationale' => 'Lowest qualified quote',
            'emergency_waiver' => $waiver,
        ])->assertCreated()->json('data.result');

        $po = $this->write($ctx['purchasing'], "{$base}/purchase-orders", [
            'repf_id' => $repfId,
            'supplier_selection_id' => $sel['id'],
            'delivery_location' => $ctx['location']->name,
            'expected_delivery_date' => '2026-12-25',
            'payment_and_delivery_terms' => 'Net 15',
            'lines' => [[
                'repf_line_id' => $repfLineId,
                'quotation_line_id' => $q1['lines'][0]['id'],
                'variant_id' => $ctx['variant']->id,
                'unit_id' => $ctx['unit']->id,
                'ordered_quantity' => $qty,
                'unit_price_php' => $price,
                'specifications' => 'Chapter shirt',
                'notes' => null,
            ]],
        ])->assertCreated()->json('data.result');

        $this->write($ctx['purchasing'], "{$base}/purchase-orders/{$po['id']}/submit", ['expected_version' => 1, 'expected_material_version' => 1])->assertOk();
        $issued = $this->write($ctx['po_approver'], "{$base}/purchase-orders/{$po['id']}/approve", [
            'expected_version' => 2, 'expected_material_version' => 1, 'approval_notes' => 'Approved',
        ])->assertOk()->json('data.result');

        return [$issued, $issued['lines'][0]];
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function postPoReceivingReport(
        array $ctx,
        array $po,
        array $poLine,
        string $delivered,
        string $accepted,
        string $damaged,
        string $rejected,
        string $drRef,
        ?string $discrepancyNotes,
        ?string $resolvesDiscrepancyId = null,
    ): array {
        $base = "/api/v1/chapters/{$ctx['chapter']->id}";
        $line = [
            'source_line_id' => $poLine['id'],
            'variant_id' => $poLine['variant_id'],
            'unit_id' => $poLine['unit_id'],
            'delivered_quantity' => $delivered,
            'accepted_quantity' => $accepted,
            'damaged_quantity' => $damaged,
            'rejected_quantity' => $rejected,
            'unit_valuation_php' => $poLine['unit_price_php'],
            'discrepancy_notes' => $discrepancyNotes,
            'resolves_discrepancy_id' => $resolvesDiscrepancyId,
        ];
        $rm = $this->write($ctx['receiving'], "{$base}/receiving-reports", [
            'source_kind' => 'po',
            'source_id' => $po['id'],
            'source_material_version' => $po['material_version'],
            'originating_hold_id' => null,
            'supplier_dr_reference' => $drRef,
            'supplier_dr_date' => '2026-11-28',
            'location_id' => $ctx['location']->id,
            'lines' => [$line],
        ])->assertCreated()->json('data.result');

        $snap = $this->write($ctx['receiving'], "{$base}/receiving-reports/{$rm['id']}/inspection", [
            'expected_version' => 1,
            'expected_material_version' => 1,
            'source_material_version' => $po['material_version'],
            'technical_or_requesting_representative_id' => null,
            'inspected_at' => '2026-11-28T03:00:00.000000Z',
            'inspection_notes' => 'Counted delivery',
            'lines' => [$line],
        ])->assertOk()->json('data.result.snapshot.sha256');

        $paper = $this->uploadPaper($ctx, $ctx['receiving'], 'po_supplier_dr', $rm['id']);
        $ackId = $this->write($ctx['receiving'], "{$base}/receiving-reports/{$rm['id']}/evidence-match", [
            'expected_version' => 2,
            'expected_material_version' => 1,
            'snapshot_sha256' => $snap,
            'evidence' => $paper,
            'acknowledged_at' => '2026-11-28T03:05:00.000000Z',
        ])->assertOk()->json('data.result.evidence_acknowledgment.acknowledgment_id');

        $posted = $this->write($ctx['receiving'], "{$base}/receiving-reports/{$rm['id']}/post", [
            'expected_version' => 3,
            'expected_material_version' => 1,
            'source_material_version' => $po['material_version'],
            'acknowledgment_id' => $ackId,
        ])->assertOk()->json('data');

        return [$rm['id'], $posted];
    }

    /** @return array<string, mixed> */
    private function uploadPaper(array $ctx, User $actor, string $purpose, string $recordId): array
    {
        $pdf = $this->validPaperPdf("Paper {$purpose} {$recordId}");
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
            'public_id' => "conn-{$id}@example.invalid",
            'email' => "conn-{$id}@example.invalid",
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

    private function write(User $actor, string $url, array $payload, ?string $key = null): TestResponse
    {
        return $this->asBrowserOfficer($actor->id, $key ?? (string) Str::uuid())->postJson($url, $payload);
    }

    private function putWrite(User $actor, string $url, array $payload, ?string $key = null): TestResponse
    {
        return $this->asBrowserOfficer($actor->id, $key ?? (string) Str::uuid())->putJson($url, $payload);
    }
}
