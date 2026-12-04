<?php

namespace Tests\Feature\Stage1A;

use App\Models\ActionReceipt;
use App\Models\ActualIssue;
use App\Models\ActualIssueLine;
use App\Models\Buyer;
use App\Models\Chapter;
use App\Models\ChapterMembership;
use App\Models\DutyGrant;
use App\Models\EvidenceRecord;
use App\Models\Handover;
use App\Models\HandoverLine;
use App\Models\HandoverReceipt;
use App\Models\IdempotencyRecord;
use App\Models\InternalRf;
use App\Models\IssueReconciliation;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Services\Delivery\HandoverCoordinatorService;
use App\Services\Delivery\SalesReleaseService;
use App\Services\Evidence\Participants\CheckEvidenceBindingParticipant;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Concerns\AuthenticatesBrowserOfficer;
use Tests\TestCase;

class HandoverInfrastructureTest extends TestCase
{
    use AuthenticatesBrowserOfficer;
    use RefreshDatabase;

    private string $chapterId = '60000000-0000-4000-8000-000000000101';

    private string $otherChapterId = '60000000-0000-4000-8000-000000000102';

    private string $userId = '10000000-0000-4000-8000-000000000101';

    protected function setUp(): void
    {
        parent::setUp();

        Chapter::create([
            'id' => $this->chapterId,
            'code' => 'CEB-HO',
            'name' => 'Cebu Chapter',
            'status' => 'live',
            'version' => 1,
        ]);

        Chapter::create([
            'id' => $this->otherChapterId,
            'code' => 'DVO-HO',
            'name' => 'Davao Chapter',
            'status' => 'live',
            'version' => 1,
        ]);

        User::create([
            'id' => $this->userId,
            'public_id' => 'officer@example.invalid',
            'name' => 'Handover Officer',
            'email' => 'officer@example.invalid',
            'password_hash' => hash('sha256', 'Password123!'),
            'status' => 'active',
            'version' => 1,
        ]);

        ChapterMembership::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'user_id' => $this->userId,
            'membership_status' => 'active',
            'version' => 1,
        ]);

        foreach (['INVENTORY_CUSTODIAN', 'INVENTORY'] as $duty) {
            DutyGrant::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $this->chapterId,
                'user_id' => $this->userId,
                'duty_code' => $duty,
                'status' => 'active',
                'valid_from' => now()->subDay(),
                'version' => 1,
            ]);
        }

        $this->withHeader('X-User-Id', $this->userId);
    }

    /**
     * Test 1: Table creation and model relationships.
     */
    public function test_table_creation_and_model_relationships(): void
    {
        // ActualIssue & lines & reconciliations
        $actualIssue = ActualIssue::create([
            'chapter_id' => $this->chapterId,
            'requisition_id' => (string) Str::uuid(),
            'issue_number' => 'IS-TEST-001',
            'status' => 'prepared',
            'recipient_name' => 'John Custodian',
            'prepared_by_user_id' => $this->userId,
            'actual_handover_at' => now(),
            'evidence_binding_id' => (string) Str::uuid(),
            'material_version' => 1,
        ]);

        $line = ActualIssueLine::create([
            'actual_issue_id' => $actualIssue->id,
            'requisition_line_id' => (string) Str::uuid(),
            'variant_id' => 'VAR-TEST-01',
            'unit_id' => 'UNIT-PCS',
            'lot_id' => 'LOT-001',
            'allocated_quantity' => 10.0000,
            'issued_quantity' => 10.0000,
        ]);

        $reconciliation = IssueReconciliation::create([
            'chapter_id' => $this->chapterId,
            'actual_issue_id' => $actualIssue->id,
            'officer_user_id' => $this->userId,
            'finding' => 'handed_over_unposted',
            'notes' => 'Paper physical voucher signed but pending DB sync',
            'reconciled_at' => now(),
        ]);

        $this->assertCount(1, $actualIssue->lines);
        $this->assertEquals($line->id, $actualIssue->lines->first()->id);
        $this->assertEquals($actualIssue->id, $line->actualIssue->id);

        $this->assertCount(1, $actualIssue->reconciliations);
        $this->assertEquals($reconciliation->id, $actualIssue->reconciliations->first()->id);
        $this->assertEquals($actualIssue->id, $reconciliation->actualIssue->id);

        // Handover & lines & receipts
        $handover = Handover::create([
            'chapter_id' => $this->chapterId,
            'handover_reference' => 'HO-REF-001',
            'source_type' => 'SALES_ORDER',
            'source_id' => (string) Str::uuid(),
            'recipient_name' => 'Jane Recipient',
            'actual_handover_at' => now(),
            'handover_officer_id' => $this->userId,
            'evidence_binding_id' => (string) Str::uuid(),
            'status' => 'COMMITTED',
        ]);

        $hoLine = HandoverLine::create([
            'handover_id' => $handover->id,
            'source_line_id' => (string) Str::uuid(),
            'variant_id' => 'VAR-TEST-02',
            'unit_id' => 'UNIT-BOX',
            'actual_quantity' => 5.0000,
            'inventory_movement_id' => (string) Str::uuid(),
        ]);

        $hoReceipt = HandoverReceipt::create([
            'handover_id' => $handover->id,
            'receipt_type' => 'CUSTOMER_DR',
            'receipt_number' => 'DR-TEST-001',
            'printed_at' => now(),
            'printed_by' => $this->userId,
        ]);

        $this->assertCount(1, $handover->lines);
        $this->assertEquals($hoLine->id, $handover->lines->first()->id);
        $this->assertEquals($handover->id, $hoLine->handover->id);

        $this->assertCount(1, $handover->receipts);
        $this->assertEquals($hoReceipt->id, $handover->receipts->first()->id);
        $this->assertEquals($handover->id, $hoReceipt->handover->id);
    }

    /**
     * Test 2: Idempotency Key Replay (exact replay returns 201 with cached response and 0 duplicate records).
     */
    public function test_idempotency_key_replay(): void
    {
        $idempotencyKey = 'TEST-KEY-001';
        $soId = (string) Str::uuid();
        $sourceLineId = (string) Str::uuid();

        $evidence = EvidenceRecord::create([
            'id' => (string) Str::uuid(),
            'chapter_id' => $this->chapterId,
            'technical_state' => 'ready',
            'created_by' => $this->userId,
        ]);

        $binding = app(CheckEvidenceBindingParticipant::class)->createOrUpdateBinding(
            $this->chapterId,
            $evidence->id,
            (string) Str::uuid(),
            'sales_order',
            $soId,
            'Alice Recipient',
            [
                [
                    'source_line_id' => $sourceLineId,
                    'actual_quantity' => '2.000',
                ],
            ]
        );

        $payload = [
            'source' => [
                'kind' => 'sales_order',
                'id' => $soId,
                'expected_version' => 1,
            ],
            'lines' => [
                [
                    'source_line_id' => $sourceLineId,
                    'actual_quantity' => '2.000',
                ],
            ],
            'recipient_name' => 'Alice Recipient',
            'actual_handover_at' => '2026-10-22T09:30:00+08:00',
            'acknowledgment_binding_id' => $binding->id,
        ];

        $coordinator = app(HandoverCoordinatorService::class);

        // First attempt: should succeed and create record
        $result1 = $coordinator->coordinateHandover(
            $payload,
            $idempotencyKey,
            $this->chapterId,
            $this->userId,
        );

        $this->assertSame(201, $result1['status']);
        $this->assertFalse($result1['replayed']);
        $this->assertSame('committed', $result1['body']['outcome']);
        $this->assertSame('sales_order', $result1['body']['source']['kind']);
        $this->assertSame($soId, $result1['body']['source']['id']);

        $this->assertEquals(1, Handover::count());
        $this->assertEquals(1, HandoverLine::count());
        $this->assertEquals(1, IdempotencyRecord::count());

        $firstHandoverId = $result1['body']['handover_id'];

        // Second attempt: identical key and payload -> must return exact cached response with zero duplicate records
        $result2 = $coordinator->coordinateHandover(
            $payload,
            $idempotencyKey,
            $this->chapterId,
            $this->userId,
        );

        $this->assertSame(201, $result2['status']);
        $this->assertTrue($result2['replayed']);
        $this->assertSame($firstHandoverId, $result2['body']['handover_id']);

        // Verify ZERO duplicate records in database
        $this->assertEquals(1, Handover::count(), 'Zero duplicate Handover records should be created on replay');
        $this->assertEquals(1, HandoverLine::count(), 'Zero duplicate HandoverLine records should be created on replay');
        $this->assertEquals(1, IdempotencyRecord::count(), 'Zero duplicate Idempotency records should be created');
    }

    /**
     * Test 3: Altered Payload Conflict (same key with altered quantity returns 409 Conflict).
     */
    public function test_altered_payload_conflict(): void
    {
        $idempotencyKey = 'TEST-KEY-CONFLICT-001';
        $soId = (string) Str::uuid();
        $coordinator = app(HandoverCoordinatorService::class);

        $originalPayload = [
            'source' => [
                'kind' => 'sales_order',
                'id' => $soId,
            ],
            'lines' => [
                [
                    'source_line_id' => (string) Str::uuid(),
                    'actual_quantity' => '2.000',
                ],
            ],
            'recipient_name' => 'Bob Recipient',
        ];

        // Initial request
        $result1 = $coordinator->coordinateHandover(
            $originalPayload,
            $idempotencyKey,
            $this->chapterId,
            $this->userId,
        );
        $this->assertSame(201, $result1['status']);

        // Re-send with SAME key but altered line quantity (2.000 -> 3.000)
        $alteredPayload = $originalPayload;
        $alteredPayload['lines'][0]['actual_quantity'] = '3.000';

        try {
            $coordinator->coordinateHandover(
                $alteredPayload,
                $idempotencyKey,
                $this->chapterId,
                $this->userId,
            );
            $this->fail('Expected 409 conflict on altered payload replay.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
    }

    /**
     * Test 4: Source dispatching for sales_order and requisition.
     */
    public function test_source_dispatching_for_sales_order_and_requisition(): void
    {
        $coordinator = app(HandoverCoordinatorService::class);

        // 4a: Sales Order dispatching
        $buyer = Buyer::create([
            'chapter_id' => $this->chapterId,
            'name' => 'Community Partner',
        ]);

        $so = SalesOrder::create([
            'chapter_id' => $this->chapterId,
            'so_number' => 'SO-2026-DISPATCH-01',
            'buyer_id' => $buyer->id,
            'order_date' => '2026-11-02',
            'target_delivery_date' => '2026-11-10',
            'status' => 'APPROVED',
            'version' => 1,
            'created_by' => $this->userId,
        ]);

        $soLine = SalesOrderLine::create([
            'so_id' => $so->id,
            'variant_id' => 'VAR-SO-01',
            'unit_id' => 'UNIT-PCS',
            'ordered_quantity' => 10.00,
            'unit_price' => 50.00,
            'line_total' => 500.00,
            'delivered_quantity' => 0.00,
            'line_status' => 'ACTIVE',
        ]);

        $soPayload = [
            'source' => [
                'kind' => 'sales_order',
                'id' => $so->id,
                'expected_version' => 1,
            ],
            'lines' => [
                [
                    'source_line_id' => $soLine->id,
                    'actual_quantity' => '4.000',
                ],
            ],
            'recipient_name' => 'Sales Order Recipient',
        ];

        $soResult = $coordinator->coordinateHandover(
            $soPayload,
            'DISPATCH-SO-KEY',
            $this->chapterId,
            $this->userId,
        );

        $this->assertSame(201, $soResult['status']);
        $this->assertSame('committed', $soResult['body']['outcome']);
        $this->assertSame('sales_order', $soResult['body']['source']['kind']);
        $this->assertSame('4.000', $soResult['body']['lines'][0]['committed_quantity']);
        $this->assertSame('6.000', $soResult['body']['lines'][0]['remaining_quantity']);

        $this->assertDatabaseHas('handovers', [
            'source_type' => 'SALES_ORDER',
            'source_id' => $so->id,
            'status' => 'COMMITTED',
        ]);

        $this->assertDatabaseHas('handover_receipts', [
            'receipt_type' => 'CUSTOMER_DR',
        ]);

        // 4b: Requisition dispatching
        $reqId = (string) Str::uuid();
        $reqLineId = (string) Str::uuid();

        $reqPayload = [
            'source' => [
                'kind' => 'requisition',
                'id' => $reqId,
            ],
            'lines' => [
                [
                    'source_line_id' => $reqLineId,
                    'actual_quantity' => '7.000',
                    'variant_id' => 'VAR-REQ-01',
                    'unit_id' => 'UNIT-KG',
                ],
            ],
            'recipient_name' => 'Internal Requester Team',
        ];

        $reqResult = $coordinator->coordinateHandover(
            $reqPayload,
            'DISPATCH-REQ-KEY',
            $this->chapterId,
            $this->userId,
        );

        $this->assertSame(201, $reqResult['status']);
        $this->assertSame('committed', $reqResult['body']['outcome']);
        $this->assertSame('requisition', $reqResult['body']['source']['kind']);

        // Check that ActualIssue and Handover are created
        $this->assertDatabaseHas('actual_issues', [
            'requisition_id' => $reqId,
            'status' => 'posted',
            'recipient_name' => 'Internal Requester Team',
        ]);

        $this->assertDatabaseHas('actual_issue_lines', [
            'requisition_line_id' => $reqLineId,
            'issued_quantity' => 7.0000,
        ]);

        $this->assertDatabaseHas('handovers', [
            'source_type' => 'REQUISITION',
            'source_id' => $reqId,
            'status' => 'COMMITTED',
        ]);

        $this->assertDatabaseHas('handover_receipts', [
            'receipt_type' => 'IS_AR',
        ]);
    }

    /**
     * Test 5: Legacy idempotency route is superseded and canonical operation recovery lookup works.
     */
    public function test_get_operation_by_idempotency_key_lookup(): void
    {
        $actionKey = (string) Str::uuid();
        $releaseId = (string) Str::uuid();

        ActionReceipt::record(
            [
                'chapter_id' => $this->chapterId,
                'user_id' => $this->userId,
                'operation' => 'prepareCustomerRelease',
                'key' => $actionKey,
                'evidence_scope' => '',
            ],
            hash('sha256', 'canonical-operation-test'),
            201,
            [
                'data' => ['id' => $releaseId, 'status' => 'prepared'],
            ]
        );

        // Legacy placeholder lookup route stays decommissioned (x-stage3-supersession)
        $this->get("/api/v1/operations/by-idempotency-key/{$actionKey}")
            ->assertStatus(404);

        // Canonical Customer Release operation recovery endpoint
        $lookupResp = $this->asBrowserOfficer($this->userId)
            ->get("/api/v1/chapters/{$this->chapterId}/customer-release-operations/by-key?operation_name=prepareCustomerRelease&action_key={$actionKey}");

        $lookupResp->assertStatus(200)
            ->assertJsonPath('data.id', $releaseId)
            ->assertJsonPath('data.status', 'prepared');

        // Unknown key returns 404 operation_not_found
        $unknownKey = (string) Str::uuid();
        $notFoundResp = $this->asBrowserOfficer($this->userId)
            ->get("/api/v1/chapters/{$this->chapterId}/customer-release-operations/by-key?operation_name=prepareCustomerRelease&action_key={$unknownKey}");

        $notFoundResp->assertStatus(404)
            ->assertJsonPath('error.code', 'operation_not_found');
    }

    /**
     * Test 6: Transaction rollback safety (exception in source service rolls back everything).
     */
    public function test_transaction_rollback_safety(): void
    {
        $mockSalesService = $this->createStub(SalesReleaseService::class);
        $mockSalesService->method('postCustomerRelease')
            ->willThrowException(new Exception('Simulated inventory stock movement failure during release'));

        $coordinator = new HandoverCoordinatorService(salesReleaseService: $mockSalesService);

        $initialHandovers = Handover::count();
        $initialLines = HandoverLine::count();
        $initialIdempotency = IdempotencyRecord::count();

        $payload = [
            'source' => [
                'kind' => 'sales_order',
                'id' => (string) Str::uuid(),
            ],
            'lines' => [
                [
                    'source_line_id' => (string) Str::uuid(),
                    'actual_quantity' => '5.000',
                ],
            ],
            'recipient_name' => 'Rollback Recipient',
        ];

        try {
            $coordinator->coordinateHandover(
                $payload,
                'ROLLBACK-KEY-001',
                $this->chapterId,
                $this->userId,
            );
            $this->fail('Expected simulated release exception.');
        } catch (Exception $e) {
            $this->assertSame('Simulated inventory stock movement failure during release', $e->getMessage());
        }

        // Assert database state is completely pristine - zero writes persisted
        $this->assertEquals($initialHandovers, Handover::count(), 'Handover records must roll back on failure');
        $this->assertEquals($initialLines, HandoverLine::count(), 'HandoverLine records must roll back on failure');
        $this->assertEquals($initialIdempotency, IdempotencyRecord::count(), 'Idempotency records must not be retained on failure');
    }

    /**
     * Test 7: Multi-tenancy chapter isolation on canonical customer-release recovery routes.
     */
    public function test_multitenancy_chapter_isolation(): void
    {
        $actionKey = (string) Str::uuid();
        $releaseId = (string) Str::uuid();

        ActionReceipt::record(
            [
                'chapter_id' => $this->chapterId,
                'user_id' => $this->userId,
                'operation' => 'prepareCustomerRelease',
                'key' => $actionKey,
                'evidence_scope' => '',
            ],
            hash('sha256', 'chapter-a-operation'),
            201,
            [
                'data' => ['id' => $releaseId, 'chapter_id' => $this->chapterId],
            ]
        );

        // Attempt lookup under Chapter B context: must return uniform 404 (isolation enforced)
        $this->asBrowserOfficer($this->userId)
            ->get("/api/v1/chapters/{$this->otherChapterId}/customer-release-operations/by-key?operation_name=prepareCustomerRelease&action_key={$actionKey}")
            ->assertStatus(404);

        // Legacy placeholder handover routes stay superseded across all chapters
        $this->asBrowserOfficer($this->userId)
            ->get('/api/v1/handovers')
            ->assertStatus(404);
    }

    /**
     * Test 8: Issue reconciliation creation.
     */
    public function test_issue_reconciliation_creation(): void
    {
        $headId = (string) Str::uuid();
        $financeId = (string) Str::uuid();
        foreach ([[$headId, 'head-ho@example.invalid', 'CHAPTER_HEAD'], [$financeId, 'fin-ho@example.invalid', 'FINANCE']] as [$uid, $email, $duty]) {
            User::create([
                'id' => $uid,
                'public_id' => $email,
                'name' => $duty,
                'email' => $email,
                'password_hash' => hash('sha256', 'Password123!'),
                'status' => 'active',
                'version' => 1,
            ]);
            ChapterMembership::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $this->chapterId,
                'user_id' => $uid,
                'membership_status' => 'active',
                'version' => 1,
            ]);
            DutyGrant::create([
                'id' => (string) Str::uuid(),
                'chapter_id' => $this->chapterId,
                'user_id' => $uid,
                'duty_code' => $duty,
                'status' => 'active',
                'valid_from' => now()->subDay(),
                'version' => 1,
            ]);
        }

        $this->seedEffectiveStage1Policies($this->chapterId, $headId, $financeId);

        $rfId = (string) Str::uuid();
        InternalRf::create([
            'id' => $rfId,
            'chapter_id' => $this->chapterId,
            'rf_number' => 'SYN-RF-000001',
            'status' => 'approved',
            'purpose' => 'internal_use',
            'requester_user_id' => $headId,
            'version' => 1,
            'material_version' => 1,
            'progress_version' => 1,
        ]);

        // 1. Seed prepared actual issue directly (test covers reconciliation, not prepare)
        $issue = ActualIssue::create([
            'chapter_id' => $this->chapterId,
            'requisition_id' => $rfId,
            'issue_number' => 'IS-RECON-1',
            'status' => 'prepared',
            'recipient_name' => 'Recon Custodian',
            'prepared_by_user_id' => $this->userId,
            'material_version' => 1,
            'version' => 1,
            'handover_fence' => 'none',
        ]);
        $issueId = $issue->id;

        // 2. Post reconciliation record (handed_over_unposted requires matched acknowledgment or evidence reference)
        $reconPayload = [
            'finding' => 'handed_over_unposted',
            'notes' => 'Recipient verified delivery in physical log but server offline during event',
            'officer_user_id' => $this->userId,
            'evidence' => ['evidence_id' => (string) Str::uuid()],
        ];

        $reconResp = $this->asBrowserOfficer($this->userId, (string) Str::uuid())
            ->postJson(
                "/api/v1/chapters/{$this->chapterId}/actual-issues/{$issueId}/reconciliations",
                $reconPayload
            );

        $reconResp->assertStatus(201)
            ->assertJsonPath('data.actual_issue_id', $issueId)
            ->assertJsonPath('data.finding', 'handed_over_unposted')
            ->assertJsonPath('data.officer_user_id', $this->userId);

        $this->assertDatabaseHas('issue_reconciliations', [
            'actual_issue_id' => $issueId,
            'finding' => 'handed_over_unposted',
            'chapter_id' => $this->chapterId,
        ]);

        // 3. Read back reconciliation
        $readReconResp = $this->asBrowserOfficer($this->userId)
            ->get("/api/v1/chapters/{$this->chapterId}/actual-issues/{$issueId}/reconciliation");

        $readReconResp->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.finding', 'handed_over_unposted');
    }
}
