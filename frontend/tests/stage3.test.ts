import assert from 'node:assert/strict';
import test from 'node:test';
import { ContractApiError } from '../src/api/client.ts';
import { actionBlockReason } from '../src/api/access.ts';
import type { ChapterAccessSnapshot } from '../src/api/types.ts';
import {
  allocatePaymentCredit,
  buildAccessSetupConflict,
  buildCustomerReleaseLineSelections,
  classifyClockDeadline,
  computePaymentAllocationSplit,
  detectDirtyMaterialConflict,
  extractDuplicateReferenceConflict,
  extractFundedSoDesignationIds,
  extractStage3Conflict,
  findFinanceOperationByKey,
  findSalesOperationByKey,
  formatScaledDecimal,
  listAllBuyers,
  listAllSalesInvoices,
  listEvidenceCandidates,
  listStage3OfficerAlerts,
  matchCustomerReleaseAcknowledgment,
  normalizeDiscountPercent,
  normalizeNegativeAdjustmentPhp,
  parseDecimalScaled,
  postCustomerRelease,
  prepareCustomerRelease,
  readFinanceReport,
  readSalesOrderFinancialSummary,
  recordCustomerReleaseReconciliation,
  recordPaymentSubmission,
  registerStage3PreviewAdapter,
  remainingReservationQuantity,
  reviseCustomerRelease,
  sliceReservationIntervalsForRelease,
  syncReservationSelectionQtys,
  toNullableTrimmed,
  validateCostExceedanceResolutionInput,
  validateCustomerReleaseAckInput,
  validateFinanceReportFilters,
  validatePaymentSubmissionInput,
  validateSoAcceptanceQuantities,
} from '../src/api/stage3Client.ts';
import { Stage2NoticeTracker } from '../src/realtime/stage2NoticeRouter.ts';
import {
  parseStage3RealtimeEnvelope,
  Stage3NoticeTracker,
} from '../src/realtime/stage3NoticeRouter.ts';
import { memoryDraftStore } from '../src/state/memoryDraftStore.ts';
import { createStage3FixtureAdapter, STAGE3_TEST_IDS } from './fixtures/stage3Fixtures.ts';

function validEnvelope(
  eventName:
    | 'stage3.buyer.changed.v1'
    | 'stage3.sales-order.changed.v1'
    | 'stage3.sales-invoice.changed.v1'
    | 'stage3.payment.changed.v1'
    | 'stage3.customer-release.changed.v1',
  resourceKind: 'buyer' | 'sales_order' | 'sales_invoice' | 'payment' | 'customer_release',
  overrides: Record<string, unknown> = {},
) {
  return {
    event_name: eventName,
    event_id: '11111111-1111-4111-8111-111111111191',
    committed_at: '2026-11-30T10:15:30.123456Z',
    chapter_id: STAGE3_TEST_IDS.chapterId,
    resource_kind: resourceKind,
    resource_id: STAGE3_TEST_IDS.soId,
    resource_version: 2,
    material_version: 2,
    ...overrides,
  };
}

test('Stage 3 realtime envelopes reject negative schemas and route equal-version unseen events per contract', () => {
  const s3Tracker = new Stage3NoticeTracker();
  const s2Tracker = new Stage2NoticeTracker();

  // Negative closed-envelope cases matching contracts/stage3/events.yaml
  const negatives = [
    // Extra field on buyer
    { ...validEnvelope('stage3.buyer.changed.v1', 'buyer'), display_name: 'Forbidden' },
    // Mismatched resource_kind
    validEnvelope('stage3.sales-order.changed.v1', 'sales_invoice'),
    // Extra money field on sales-invoice
    { ...validEnvelope('stage3.sales-invoice.changed.v1', 'sales_invoice'), net_invoice_due_php: '10.00' },
    // Extra channel ref on payment
    { ...validEnvelope('stage3.payment.changed.v1', 'payment'), channel_transaction_reference: 'GC' },
    // Extra acknowledgment on customer-release
    { ...validEnvelope('stage3.customer-release.changed.v1', 'customer_release'), acknowledgment: {} },
    // Non-positive int32 or > INT32_MAX
    validEnvelope('stage3.sales-order.changed.v1', 'sales_order', { resource_version: 0 }),
    validEnvelope('stage3.sales-order.changed.v1', 'sales_order', { resource_version: 2_147_483_648 }),
    // Non-6-digit UtcInstant or null chapter_id
    validEnvelope('stage3.sales-order.changed.v1', 'sales_order', { committed_at: '2026-11-30T10:15:30Z' }),
    validEnvelope('stage3.sales-order.changed.v1', 'sales_order', { chapter_id: null }),
    // Non-UUIDv4 event_id
    validEnvelope('stage3.sales-order.changed.v1', 'sales_order', { event_id: 'not-a-uuid' }),
  ];

  for (const bad of negatives) {
    assert.equal(parseStage3RealtimeEnvelope(bad), null);
    assert.deepEqual(s3Tracker.evaluate(bad, STAGE3_TEST_IDS.chapterId), {
      accepted: false,
      reason: 'invalid_envelope',
    });
    assert.deepEqual(s2Tracker.evaluate(bad, STAGE3_TEST_IDS.chapterId), {
      accepted: false,
      reason: 'invalid_envelope',
    });
  }

  // Foreign chapter drop
  const foreign = validEnvelope('stage3.sales-order.changed.v1', 'sales_order', {
    chapter_id: STAGE3_TEST_IDS.otherChapterId,
  });
  assert.deepEqual(s3Tracker.evaluate(foreign, STAGE3_TEST_IDS.chapterId), {
    accepted: false,
    reason: 'foreign_chapter',
  });

  // Equal-version unseen event semantics:
  // Buyer MUST reject equal version even with unseen event_id
  const buyerV1 = validEnvelope('stage3.buyer.changed.v1', 'buyer', {
    event_id: '11111111-1111-4111-8111-000000000001',
    resource_id: STAGE3_TEST_IDS.buyerId,
    resource_version: 3,
    material_version: 1,
  });
  const buyerSameVerUnseen = validEnvelope('stage3.buyer.changed.v1', 'buyer', {
    event_id: '11111111-1111-4111-8111-000000000002',
    resource_id: STAGE3_TEST_IDS.buyerId,
    resource_version: 3,
    material_version: 1,
  });
  assert.equal(s3Tracker.evaluate(buyerV1, STAGE3_TEST_IDS.chapterId).accepted, true);
  assert.deepEqual(s3Tracker.evaluate(buyerSameVerUnseen, STAGE3_TEST_IDS.chapterId), {
    accepted: false,
    reason: 'stale_version',
  });

  // Sales Order, Sales Invoice, Payment, and Customer Release MUST accept unseen equal-version child updates
  // AND reject duplicate event_id and strictly lower version!
  const pairs: Array<
    [
      'stage3.sales-order.changed.v1' | 'stage3.sales-invoice.changed.v1' | 'stage3.payment.changed.v1' | 'stage3.customer-release.changed.v1',
      'sales_order' | 'sales_invoice' | 'payment' | 'customer_release',
    ]
  > = [
    ['stage3.sales-order.changed.v1', 'sales_order'],
    ['stage3.sales-invoice.changed.v1', 'sales_invoice'],
    ['stage3.payment.changed.v1', 'payment'],
    ['stage3.customer-release.changed.v1', 'customer_release'],
  ];

  pairs.forEach(([ev, kind], idx) => {
    const id1 = `22222222-2222-4222-8222-00000000001${idx}`;
    const id2 = `22222222-2222-4222-8222-00000000002${idx}`;
    const id3 = `22222222-2222-4222-8222-00000000003${idx}`;
    const first = validEnvelope(ev, kind, { event_id: id1, resource_version: 5, material_version: 2 });
    const unseenEqual = validEnvelope(ev, kind, { event_id: id2, resource_version: 5, material_version: 2 });
    const olderVersion = validEnvelope(ev, kind, { event_id: id3, resource_version: 4, material_version: 2 });

    assert.equal(s3Tracker.evaluate(first, STAGE3_TEST_IDS.chapterId).accepted, true);
    assert.deepEqual(s3Tracker.evaluate(first, STAGE3_TEST_IDS.chapterId), {
      accepted: false,
      reason: 'duplicate_event',
    });
    assert.equal(s3Tracker.evaluate(unseenEqual, STAGE3_TEST_IDS.chapterId).accepted, true);
    const s2First = s2Tracker.evaluate(first, STAGE3_TEST_IDS.chapterId);
    assert.equal(s2First.accepted, true);
    if (s2First.accepted && ev === 'stage3.sales-order.changed.v1') {
      assert.ok(s2First.domains.includes('alerts'));
      assert.ok(s2First.domains.includes('replenishment'));
    }
    assert.equal(s2Tracker.evaluate(unseenEqual, STAGE3_TEST_IDS.chapterId).accepted, true);
    assert.deepEqual(s3Tracker.evaluate(olderVersion, STAGE3_TEST_IDS.chapterId), {
      accepted: false,
      reason: 'stale_version',
    });
  });
});

test('Variant-scale arithmetic, nullable serialization, acceptance & exceedance validation boundaries', () => {
  // Nullable string serializer must never leak ""
  assert.equal(toNullableTrimmed(''), null);
  assert.equal(toNullableTrimmed('   \t\n  '), null);
  assert.equal(toNullableTrimmed('  Note A  '), 'Note A');
  assert.equal(toNullableTrimmed(undefined), null);

  // Scaled BigInt decimals at scale 0, 2, 3 without IEEE-754 drift
  assert.equal(parseDecimalScaled('0.10', 2)! + parseDecimalScaled('0.20', 2)!, 30n);
  assert.equal(formatScaledDecimal(30n, 2), '0.30');
  assert.equal(parseDecimalScaled('2.500', 3), 2500n);
  assert.equal(parseDecimalScaled('2.5001', 3), null);
  assert.equal(parseDecimalScaled('2.5', 0), null);

  // RSV-01 buyer acceptance boundaries
  assert.notEqual(
    validateSoAcceptanceQuantities({
      decision: 'backorder',
      orderedQuantity: '5.000',
      reservedQuantity: '2.000',
      acceptedAvailableQuantity: '1.000',
      acceptedBackorderQuantity: '4.000',
      declinedQuantity: '0.000',
      quantityScale: 3,
    }),
    null,
    'Must reject reserved units reclassified into backorder',
  );
  assert.notEqual(
    validateSoAcceptanceQuantities({
      decision: 'full',
      orderedQuantity: '5',
      reservedQuantity: '2',
      acceptedAvailableQuantity: '2',
      acceptedBackorderQuantity: '2',
      declinedQuantity: '1',
      quantityScale: 0,
    }),
    null,
    'Full decision must reject non-zero declined',
  );
  assert.equal(
    validateSoAcceptanceQuantities({
      decision: 'partial',
      orderedQuantity: '5.000',
      reservedQuantity: '2.000',
      acceptedAvailableQuantity: '2.000',
      acceptedBackorderQuantity: '0.000',
      declinedQuantity: '3.000',
      quantityScale: 3,
    }),
    null,
  );

  // Payment submission GCash rules
  assert.notEqual(
    validatePaymentSubmissionInput({
      channel: 'gcash',
      amountPhp: '500.00',
      channelTransactionReference: '   ',
      directFinanceCashCollection: false,
      evidenceId: STAGE3_TEST_IDS.evidenceId,
    }),
    null,
  );
  assert.notEqual(
    validatePaymentSubmissionInput({
      channel: 'gcash',
      amountPhp: '500.00',
      channelTransactionReference: 'GC-001',
      directFinanceCashCollection: true,
      evidenceId: STAGE3_TEST_IDS.evidenceId,
    }),
    null,
  );

  // RSV-06 cost exceedance resolution rules
  assert.notEqual(
    validateCostExceedanceResolutionInput({
      expected_version: 1,
      expected_material_version: 1,
      so_line_id: STAGE3_TEST_IDS.soLine2Id,
      decision: 'cancel_backorder_line',
      revised_unit_price_php: '120.00',
      revised_price_policy_id: null,
      revised_price_policy_version: null,
      reason: 'Exceeds selling margin',
    }),
    null,
    'cancel_backorder_line must force null pricing',
  );
  assert.equal(
    validateCostExceedanceResolutionInput({
      expected_version: 1,
      expected_material_version: 1,
      so_line_id: STAGE3_TEST_IDS.soLine2Id,
      decision: 'cancel_backorder_line',
      revised_unit_price_php: null,
      revised_price_policy_id: null,
      revised_price_policy_version: null,
      reason: 'Exceeds selling margin',
    }),
    null,
  );
});

test('Two-clock exact >= expiry boundary & 366-day Finance Report window boundaries', () => {
  const expiresAt = '2026-12-03T08:00:00.000000Z';
  const expiresMs = Date.parse(expiresAt);

  const before1Ms = classifyClockDeadline(expiresAt, expiresMs - 1);
  assert.equal(before1Ms.expired, false);
  assert.equal(before1Ms.remainingMs, 1);
  assert.equal(before1Ms.urgency, 'critical_soon');

  const exactAtExpiry = classifyClockDeadline(expiresAt, expiresMs);
  assert.equal(exactAtExpiry.expired, true);
  assert.equal(exactAtExpiry.remainingMs, 0);
  assert.equal(exactAtExpiry.urgency, 'expired');

  // 366 inclusive calendar date boundary (2026-01-01..2027-01-01 = 366 inclusive days)
  assert.equal(
    validateFinanceReportFilters({ date_from: '2026-01-01', date_to: '2027-01-01' }),
    null,
  );
  assert.notEqual(
    validateFinanceReportFilters({ date_from: '2026-01-01', date_to: '2027-01-02' }),
    null,
  );
  // Reject calendar rollovers like Feb 30
  assert.notEqual(
    validateFinanceReportFilters({ date_from: '2026-02-01', date_to: '2026-02-30' }),
    null,
  );
  assert.notEqual(
    validateFinanceReportFilters({ date_from: '2026-12-02', date_to: '2026-12-01' }),
    null,
  );
});

test('Adapter E2E boundary suite: snapshot_stale retry, duplicate OR guard, PAY-06 split, DR dual-mode & invalidation', async () => {
  const { adapter, recordedRequests, getRelease, getPayment } = createStage3FixtureAdapter();
  registerStage3PreviewAdapter(adapter);
  try {
    // 1. Cursor snapshot_stale retry recovers cleanly
    const buyers = await listAllBuyers(STAGE3_TEST_IDS.chapterId);
    assert.equal(buyers.length, 1);
    assert.equal(buyers[0].display_name, 'Maria Santos');

    // 2. Duplicate payment reference returns 409 without mutating verified OR
    let dupCaught: unknown = null;
    try {
      await recordPaymentSubmission(STAGE3_TEST_IDS.chapterId, {
        so_id: STAGE3_TEST_IDS.soId,
        payment_account_id: STAGE3_TEST_IDS.paymentAccountGcashId,
        channel: 'gcash',
        amount_php: '1500.00',
        channel_transaction_reference: 'GCASH-DUP-12345',
        buyer_paid_at: '2026-11-30T01:45:00.000000Z',
        direct_finance_cash_collection: false,
        evidence_id: STAGE3_TEST_IDS.evidenceId,
        evidence_version_id: STAGE3_TEST_IDS.evidenceVersionId,
        evidence_sha256: 'a'.repeat(64),
        notes: null,
      });
    } catch (err) {
      dupCaught = err;
    }
    const dupInfo = extractDuplicateReferenceConflict(dupCaught);
    assert.equal(dupInfo.isDuplicate, true);
    assert.equal(extractStage3Conflict(dupCaught)?.current, null);

    // 3. Post Customer DR BEFORE release coverage allocated -> 409 insufficient_release_coverage
    const initialRelease = getRelease();
    let covErr: unknown = null;
    try {
      await postCustomerRelease(STAGE3_TEST_IDS.chapterId, initialRelease.id, {
        expected_version: initialRelease.version,
        expected_material_version: initialRelease.material_version,
        expected_so_version: 3,
        expected_so_material_version: 2,
        acknowledgment_id: initialRelease.acknowledgment!.acknowledgment_id,
      });
    } catch (err) {
      covErr = err;
    }
    assert.equal(extractStage3Conflict(covErr)?.error.code, 'insufficient_release_coverage');

    // 4. PAY-06 Batch 1 allocates 1000.00 of 1500.00, leaving 500.00; Batch 2 trying 550.00 fails; exact 500.00 exhausts OR cleanly
    const p1 = await allocatePaymentCredit(STAGE3_TEST_IDS.chapterId, getPayment().id, {
      expected_version: getPayment().version,
      expected_material_version: getPayment().material_version,
      so_id: STAGE3_TEST_IDS.soId,
      allocations: [
        {
          so_line_id: STAGE3_TEST_IDS.soLine1Id,
          purpose: 'release_coverage',
          amount_php: '1000.00',
          notes: null,
        },
      ],
    });
    assert.equal(p1.data.unallocated_credit_php, '500.00');

    const overSplit = computePaymentAllocationSplit(p1.data.unallocated_credit_php, [
      { so_line_id: STAGE3_TEST_IDS.soLine2Id, amount_php: '550.00' },
    ]);
    assert.equal(overSplit.valid, false);

    const exactSplit = computePaymentAllocationSplit(p1.data.unallocated_credit_php, [
      { so_line_id: STAGE3_TEST_IDS.soLine2Id, amount_php: '500.00' },
    ]);
    assert.equal(exactSplit.valid, true);
    assert.equal(exactSplit.remainingUnallocatedPhp, '0.00');

    // 5. Dual-mode DR acknowledgment boundaries
    assert.notEqual(
      validateCustomerReleaseAckInput({
        captureMode: 'canvas_signature',
        mediaType: 'image/png',
        strokeMetadata: {
          stroke_count: 0,
          point_count: 1,
          canvas_width_px: 440,
          canvas_height_px: 160,
          captured_duration_ms: 100,
          ink_coverage_ratio: 0,
        },
        recipientProofConfirmed: true,
      }),
      null,
      'Empty canvas signature must be rejected',
    );
    assert.notEqual(
      validateCustomerReleaseAckInput({
        captureMode: 'signed_paper_scan',
        mediaType: 'application/pdf',
        strokeMetadata: {
          stroke_count: 1,
          point_count: 5,
          canvas_width_px: 440,
          canvas_height_px: 160,
          captured_duration_ms: 200,
          ink_coverage_ratio: 0.02,
        },
        recipientProofConfirmed: true,
      }),
      null,
      'signed_paper_scan must reject non-null canvas_stroke_metadata',
    );

    // 6. reviseCustomerRelease invalidates previous signature -> stale snapshot gives 409 evidence_mismatch -> fresh re-ack + post succeeds
    const revised = await reviseCustomerRelease(STAGE3_TEST_IDS.chapterId, getRelease().id, {
      expected_version: getRelease().version,
      expected_material_version: getRelease().material_version,
      expected_so_version: 3,
      expected_so_material_version: 2,
      recipient_name: 'Maria Santos',
      recipient_relationship: 'buyer_self',
      recipient_id_presented: null,
      handed_over_at: null,
      acknowledged_at: null,
      recipient_accepts_partial: false,
      lines: [],
      notes: 'Updated pickup notes',
      reason: 'Updated note before release',
    });
    assert.equal(revised.data.status, 'invalidated');
    assert.equal(revised.data.acknowledgment, null);

    let mismatchErr: unknown = null;
    try {
      await matchCustomerReleaseAcknowledgment(STAGE3_TEST_IDS.chapterId, revised.data.id, {
        expected_version: revised.data.version,
        expected_material_version: revised.data.material_version,
        expected_snapshot: initialRelease.snapshot,
        evidence: {
          evidence_id: STAGE3_TEST_IDS.evidenceId,
          version_id: STAGE3_TEST_IDS.evidenceVersionId,
          attachments: [
            { attachment_id: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb3', sha256: 'a'.repeat(64) },
          ],
        },
        capture_mode: 'signed_paper_scan',
        attachment_media_type: 'application/pdf',
        canvas_stroke_metadata: null,
        handed_over_at: '2026-11-30T03:05:00.000000Z',
        acknowledged_at: '2026-11-30T03:06:00.000000Z',
        matches_recipient_proof: true,
      });
    } catch (err) {
      mismatchErr = err;
    }
    assert.equal(extractStage3Conflict(mismatchErr)?.error.code, 'evidence_mismatch');

    const reAck = await matchCustomerReleaseAcknowledgment(
      STAGE3_TEST_IDS.chapterId,
      revised.data.id,
      {
        expected_version: revised.data.version,
        expected_material_version: revised.data.material_version,
        expected_snapshot: revised.data.snapshot,
        evidence: {
          evidence_id: STAGE3_TEST_IDS.evidenceId,
          version_id: STAGE3_TEST_IDS.evidenceVersionId,
          attachments: [
            { attachment_id: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb3', sha256: 'a'.repeat(64) },
          ],
        },
        capture_mode: 'signed_paper_scan',
        attachment_media_type: 'application/pdf',
        canvas_stroke_metadata: null,
        handed_over_at: '2026-11-30T03:05:00.000000Z',
        acknowledged_at: '2026-11-30T03:06:00.000000Z',
        matches_recipient_proof: true,
      },
    );
    assert.equal(reAck.data.status, 'acknowledged');

    const posted = await postCustomerRelease(STAGE3_TEST_IDS.chapterId, reAck.data.id, {
      expected_version: reAck.data.version,
      expected_material_version: reAck.data.material_version,
      expected_so_version: 3,
      expected_so_material_version: 2,
      acknowledgment_id: reAck.data.acknowledgment!.acknowledgment_id,
    });
    assert.equal(posted.data.status, 'posted');
    assert.equal(posted.data.handover_fence, 'committed');
    assert.equal(posted.data.posting?.rop_visibility_refreshed, true);

    // 7. Action-key lookups, evidence candidate discovery, SI non-release invariant, FinancialSummary & Alerts
    const opReceipt = await findSalesOperationByKey(
      STAGE3_TEST_IDS.chapterId,
      'createSalesOrder',
      'key-123',
    );
    assert.equal(opReceipt?.operation_id, 'op-1');
    const opCall = recordedRequests.find((r) => r.path.includes('/sales-operations/by-key'));
    assert.ok(opCall?.path.includes('operation_name=createSalesOrder'));
    assert.ok(opCall?.path.includes('action_key=key-123'));

    const finReceipt = await findFinanceOperationByKey(
      STAGE3_TEST_IDS.chapterId,
      'verifyPaymentAndIssueOr',
      'fin-key-1',
    );
    assert.equal(finReceipt?.operation_id, 'fin-op-1');

    const evCands = await listEvidenceCandidates(STAGE3_TEST_IDS.chapterId, {
      purpose: 'customer_dr_acknowledgment',
      record_id: STAGE3_TEST_IDS.releaseId,
    });
    assert.equal(evCands.data.length, 1);
    assert.equal(evCands.data[0].technical_state, 'ready');

    const siList = await listAllSalesInvoices(STAGE3_TEST_IDS.chapterId);
    assert.equal(siList[0].is_proof_of_payment, false);
    assert.equal(siList[0].authorizes_release, false);

    const summary = await readSalesOrderFinancialSummary(
      STAGE3_TEST_IDS.chapterId,
      STAGE3_TEST_IDS.soId,
    );
    assert.equal(summary.total_verified_received_php, '1500.00');
    assert.equal(summary.total_release_coverage_consumed_php, '1000.00');

    const alertsRes = await listStage3OfficerAlerts(STAGE3_TEST_IDS.chapterId);
    assert.equal(alertsRes.data[0].alert_type, 'so_payment_verification_pending');

    const repAll = await readFinanceReport(STAGE3_TEST_IDS.chapterId, {
      date_from: '2026-11-01',
      date_to: '2026-11-30',
      channel: 'all',
    });
    assert.equal(repAll.booth_reconciliation_deferred_to_stage4, true);
    const reportAllCall = recordedRequests
      .filter((r) => r.path.includes('/reports/finance'))
      .at(-1);
    assert.ok(reportAllCall && !reportAllCall.path.includes('channel='));

    await readFinanceReport(STAGE3_TEST_IDS.chapterId, {
      date_from: '2026-11-01',
      date_to: '2026-11-30',
      channel: 'gcash',
    });
    const reportGcashCall = recordedRequests
      .filter((r) => r.path.includes('/reports/finance'))
      .at(-1);
    assert.ok(reportGcashCall?.path.includes('channel=gcash'));

    // Customer release reconciliation returns CustomerRelease with reconciliation & updated fence
    const reconRes = await recordCustomerReleaseReconciliation(
      STAGE3_TEST_IDS.chapterId,
      posted.data.id,
      {
        expected_version: posted.data.version,
        finding: 'committed',
        reason: 'Verified physical handover matched posted movement',
        evidence: null,
      },
    );
    assert.equal(reconRes.data.reconciliation?.finding, 'committed');
    assert.equal(reconRes.data.handover_fence, 'committed');

    // 8. Dirty draft conflict detection & cross-chapter/user isolation
    assert.equal(detectDirtyMaterialConflict(1, 2), true);
    assert.equal(detectDirtyMaterialConflict(2, 2), false);

    memoryDraftStore.purgeAll();
    memoryDraftStore.saveDraft({
      userId: STAGE3_TEST_IDS.userPreparer,
      chapterId: STAGE3_TEST_IDS.chapterId,
      formKey: 'stage3_sales_order::new',
      label: 'Sales Order Draft',
      baseVersion: 1,
      pendingActionKey: null,
      payloadJson: JSON.stringify({ notes: 'unsaved SO edit' }),
    });
    assert.equal(
      memoryDraftStore.getDraft(
        STAGE3_TEST_IDS.userPreparer,
        STAGE3_TEST_IDS.otherChapterId,
        'stage3_sales_order::new',
      ),
      null,
    );
    assert.equal(
      memoryDraftStore.getDraft(
        STAGE3_TEST_IDS.userReviewer,
        STAGE3_TEST_IDS.chapterId,
        'stage3_sales_order::new',
      ),
      null,
    );
    memoryDraftStore.purgeUser(STAGE3_TEST_IDS.userPreparer);
    assert.equal(
      memoryDraftStore.getDraft(
        STAGE3_TEST_IDS.userPreparer,
        STAGE3_TEST_IDS.chapterId,
        'stage3_sales_order::new',
      ),
      null,
    );

    // 9. Canonical Stage 3 action keys honor duty_denied & setup_blocked gates
    const snapshot: ChapterAccessSnapshot = {
      chapter_id: STAGE3_TEST_IDS.chapterId,
      user_id: STAGE3_TEST_IDS.userPreparer,
      authority_version: 1,
      setup_version: 1,
      checked_at: '2026-11-30T04:00:00.000000Z',
      actions: [
        {
          action: 'buyers.manage',
          state: 'duty_denied',
          required_duties: ['SALES_OFFICER', 'SALES_REVIEWER', 'CHAPTER_HEAD'],
          blockers: [],
        },
        {
          action: 'sales_orders.manage',
          state: 'setup_blocked',
          required_duties: ['SALES_OFFICER'],
          blockers: [{ setting_key: 'so_sales_policy', code: 'missing_policy', message: 'Missing SO policy' }],
        },
        {
          action: 'sales_orders.approve_backorder_cost',
          state: 'duty_denied',
          required_duties: ['FINANCE'],
          blockers: [],
        },
        {
          action: 'payments.verify',
          state: 'setup_blocked',
          required_duties: ['FINANCE'],
          blockers: [{ setting_key: 'payment_accounts', code: 'missing_accounts', message: 'No approved payment accounts' }],
        },
        {
          action: 'customer_releases.prepare',
          state: 'duty_denied',
          required_duties: ['DISPATCH', 'INVENTORY', 'CHAPTER_HEAD'],
          blockers: [],
        },
      ],
    };
    assert.ok(actionBlockReason(snapshot, 'buyers.manage'));
    assert.ok(actionBlockReason(snapshot, 'sales_orders.manage'));
    assert.ok(actionBlockReason(snapshot, 'sales_orders.approve_backorder_cost'));
    assert.ok(actionBlockReason(snapshot, 'payments.verify'));
    assert.ok(actionBlockReason(snapshot, 'customer_releases.prepare'));

    // 10. Merged backend 409 setup_blocked nested error.blockers & SO funded designation arrays
    const nestedSetupErr = new ContractApiError(409, 'setup_blocked', 'Payment accounts missing', {
      requestId: '88888888-8888-4888-8888-888888888888',
      extra: {
        request_id: '88888888-8888-4888-8888-888888888888',
        error: {
          code: 'setup_blocked',
          message: 'Payment accounts missing',
          blockers: [
            {
              setting_key: 'payment_accounts',
              code: 'missing',
              message: 'Approve payment_accounts policy first',
            },
          ],
        },
      },
    });
    const parsedNested = extractStage3Conflict(nestedSetupErr);
    assert.ok(parsedNested);
    assert.equal(parsedNested.setup_blockers.length, 1);
    assert.equal(parsedNested.setup_blockers[0]?.setting_key, 'payment_accounts');

    const topLevelSetupErr = new ContractApiError(
      409,
      'duplicate_payment_reference',
      'Duplicate payment reference',
      {
        extra: {
          error: { code: 'duplicate_payment_reference', message: 'Duplicate payment reference' },
          setup_blockers: [
            {
              setting_key: 'payment_accounts',
              code: 'not_effective',
              message: 'Account effective next week',
            },
          ],
        },
      },
    );
    const dupExtracted = extractDuplicateReferenceConflict(topLevelSetupErr);
    assert.equal(dupExtracted.isDuplicate, true);
    assert.equal(dupExtracted.setupBlockers.length, 1);
    assert.equal(dupExtracted.setupBlockers[0]?.code, 'not_effective');

    assert.deepEqual(
      extractFundedSoDesignationIds({
        funding_designation_ids: ['11111111-1111-4111-8111-111111111111'],
        funding_designation_id: '22222222-2222-4222-8222-222222222222',
      }),
      ['11111111-1111-4111-8111-111111111111'],
    );
    assert.deepEqual(
      extractFundedSoDesignationIds({
        funding_designation_ids: [],
        funding_designation_id: '22222222-2222-4222-8222-222222222222',
      }),
      ['22222222-2222-4222-8222-222222222222'],
    );
    assert.deepEqual(extractFundedSoDesignationIds(null), []);

    // 11. Partial Customer DR interval slicing & access-level setup_blocked alert synthesis
    const slicedSingle = sliceReservationIntervalsForRelease(
      [
        {
          lot_id: 'lot-1',
          basis_segment_id: 'seg-1',
          offset_quantity: '0',
          quantity: '5',
        },
      ],
      '2',
      0,
    );
    assert.deepEqual(slicedSingle, [
      {
        lot_id: 'lot-1',
        basis_segment_id: 'seg-1',
        offset_quantity: '0',
        quantity: '2',
      },
    ]);

    const slicedMulti = sliceReservationIntervalsForRelease(
      [
        {
          lot_id: 'lot-1',
          basis_segment_id: 'seg-1',
          offset_quantity: '0.000',
          quantity: '2.500',
        },
        {
          lot_id: 'lot-2',
          basis_segment_id: 'seg-2',
          offset_quantity: '1.000',
          quantity: '3.000',
        },
      ],
      '4.250',
      3,
    );
    assert.deepEqual(slicedMulti, [
      {
        lot_id: 'lot-1',
        basis_segment_id: 'seg-1',
        offset_quantity: '0.000',
        quantity: '2.500',
      },
      {
        lot_id: 'lot-2',
        basis_segment_id: 'seg-2',
        offset_quantity: '1.000',
        quantity: '1.750',
      },
    ]);
    assert.throws(
      () =>
        sliceReservationIntervalsForRelease(
          [
            {
              lot_id: 'lot-1',
              basis_segment_id: 'seg-1',
              offset_quantity: '0',
              quantity: '5',
            },
          ],
          '6',
          0,
        ),
      /exceeds reserved interval total/,
    );
    assert.throws(
      () => sliceReservationIntervalsForRelease([], '0', 0),
      /must be positive/,
    );

    const accessConflict = buildAccessSetupConflict(
      {
        chapter_id: STAGE3_TEST_IDS.chapterId,
        user_id: STAGE3_TEST_IDS.userPreparer,
        authority_version: 1,
        setup_version: 1,
        checked_at: '2026-12-05T09:00:00.000000Z',
        actions: [
          {
            action: 'payment_accounts.read',
            state: 'setup_blocked',
            required_duties: ['FINANCE'],
            blockers: [
              {
                setting_key: 'payment_accounts',
                code: 'missing',
                message: 'Approved payment_accounts policy missing',
              },
            ],
          },
          {
            action: 'payments.submit',
            state: 'setup_blocked',
            required_duties: ['SALES_OFFICER'],
            blockers: [
              {
                setting_key: 'payment_accounts',
                code: 'missing',
                message: 'Approved payment_accounts policy missing',
              },
            ],
          },
        ],
      },
      ['payment_accounts.read', 'payments.submit'],
      'Setup policies required',
    );
    assert.ok(accessConflict);
    assert.equal(accessConflict.error.code, 'setup_blocked');
    assert.equal(accessConflict.setup_blockers.length, 1);

    // 12. Strict audit normalization boundaries for SO discount percent & negative SI adjustment
    assert.equal(normalizeDiscountPercent(''), '0.00');
    assert.equal(normalizeDiscountPercent('5'), '5.00');
    assert.equal(normalizeDiscountPercent('12.5'), '12.50');
    assert.equal(normalizeDiscountPercent('100.00'), '100.00');
    assert.throws(() => normalizeDiscountPercent('-0.01'), /between 0\.00 and 100\.00/);
    assert.throws(() => normalizeDiscountPercent('100.01'), /between 0\.00 and 100\.00/);
    assert.throws(() => normalizeDiscountPercent('5.555'), /between 0\.00 and 100\.00/);

    assert.equal(normalizeNegativeAdjustmentPhp('-250'), '-250.00');
    assert.equal(normalizeNegativeAdjustmentPhp('-0.01'), '-0.01');
    assert.throws(() => normalizeNegativeAdjustmentPhp('0.00'), /strictly negative/);
    assert.throws(() => normalizeNegativeAdjustmentPhp('250.00'), /strictly negative/);

    // 13. Multi-reservation Customer DR selection on the same SO line & partial-reservation remaining qty
    const sharedLineReservations: import('../src/api/stage3Types.ts').SoStockReservation[] = [
      {
        reservation_id: 'res-1',
        so_id: STAGE3_TEST_IDS.soId,
        so_line_id: STAGE3_TEST_IDS.soLine1Id,
        variant_id: 'var-1',
        unit_id: 'unit-1',
        quantity_scale: 0,
        status: 'reserved_paid_protected',
        quantity: '2',
        consumed_quantity: '1',
        released_quantity: '0',
        intervals: [{ lot_id: 'lot-1', basis_segment_id: 'seg-1', offset_quantity: '1', quantity: '1' }],
        source_lot_condition: 'usable',
        source_lot_custody: 'stockroom',
        excluded_non_saleable_lot_ids: [],
        rsv_01_expires_at: null,
      },
      {
        reservation_id: 'res-2',
        so_id: STAGE3_TEST_IDS.soId,
        so_line_id: STAGE3_TEST_IDS.soLine1Id,
        variant_id: 'var-1',
        unit_id: 'unit-1',
        quantity_scale: 0,
        status: 'reserved_paid_protected',
        quantity: '1',
        consumed_quantity: '0',
        released_quantity: '0',
        intervals: [{ lot_id: 'lot-1', basis_segment_id: 'seg-1', offset_quantity: '2', quantity: '1' }],
        source_lot_condition: 'usable',
        source_lot_custody: 'stockroom',
        excluded_non_saleable_lot_ids: [],
        rsv_01_expires_at: null,
      },
    ];

    assert.equal(remainingReservationQuantity(sharedLineReservations[0]), '1');
    const syncedInitial = syncReservationSelectionQtys({}, sharedLineReservations, true);
    assert.deepEqual(syncedInitial, { 'res-1': '1', 'res-2': '1' });

    const syncedAfterSecondPayment = syncReservationSelectionQtys(
      { 'res-1': '1', 'stale-res': '2' },
      sharedLineReservations,
      false,
    );
    assert.deepEqual(syncedAfterSecondPayment, { 'res-1': '1', 'res-2': '1' });

    const combinedLines = buildCustomerReleaseLineSelections(
      sharedLineReservations,
      syncedAfterSecondPayment,
    );
    assert.equal(combinedLines.length, 2);
    assert.equal(combinedLines[0].so_line_id, STAGE3_TEST_IDS.soLine1Id);
    assert.equal(combinedLines[1].so_line_id, STAGE3_TEST_IDS.soLine1Id);
    assert.equal(combinedLines[0].reservation_id, 'res-1');
    assert.equal(combinedLines[1].reservation_id, 'res-2');
    assert.equal(combinedLines[0].intervals[0].offset_quantity, '1');
    assert.equal(combinedLines[1].intervals[0].offset_quantity, '2');

    assert.throws(
      () => buildCustomerReleaseLineSelections(sharedLineReservations, { 'res-1': '2', 'res-2': '1' }),
      /exceeds reserved interval total/,
    );

    let capturedPrepareBody: unknown = null;
    let combinedDr: import('../src/api/stage3Types.ts').CustomerRelease = {
      ...initialRelease,
      id: 'rel-combined-1',
      version: 1,
      material_version: 1,
      status: 'prepared',
      acknowledgment: null,
      total_merchandise_value_php: '50.00',
      total_consumed_coverage_php: '0.00',
    };
    registerStage3PreviewAdapter({
      isEnabled: () => true,
      handleJson: async (req) => {
        if (req.method === 'POST' && req.path.endsWith(`/sales-orders/${STAGE3_TEST_IDS.soId}/customer-releases`)) {
          capturedPrepareBody = req.body;
          combinedDr = {
            ...combinedDr,
            material: {
              ...initialRelease.material,
              lines: (req.body as { lines: typeof combinedLines }).lines.map((l) => ({
                ...initialRelease.material.lines[0],
                so_line_id: l.so_line_id,
                reservation_id: l.reservation_id,
                release_quantity: l.release_quantity,
                intervals: l.intervals,
              })),
            },
          };
          return combinedDr;
        }
        if (req.method === 'POST' && req.path.endsWith(`/customer-releases/${combinedDr.id}/acknowledgments`)) {
          combinedDr = {
            ...combinedDr,
            version: 2,
            status: 'acknowledged',
            acknowledgment: {
              ...initialRelease.acknowledgment!,
              acknowledgment_id: 'ack-combined-1',
            },
          };
          return combinedDr;
        }
        if (req.method === 'POST' && req.path.endsWith(`/customer-releases/${combinedDr.id}/post`)) {
          combinedDr = {
            ...combinedDr,
            version: 3,
            status: 'posted',
            handover_fence: 'committed',
            total_consumed_coverage_php: '50.00',
          };
          return combinedDr;
        }
        return null;
      },
      handleText: async () => null,
    });

    const preparedCombined = await prepareCustomerRelease(STAGE3_TEST_IDS.chapterId, STAGE3_TEST_IDS.soId, {
      expected_so_version: 3,
      expected_so_material_version: 2,
      recipient_name: 'Maria Santos',
      recipient_relationship: 'buyer_self',
      recipient_id_presented: null,
      handed_over_at: null,
      acknowledged_at: null,
      recipient_accepts_partial: true,
      lines: combinedLines,
      notes: 'Combined DR',
    });
    assert.equal(preparedCombined.data.status, 'prepared');
    assert.equal(preparedCombined.data.material.lines.length, 2);
    assert.equal((capturedPrepareBody as { lines: typeof combinedLines }).lines.length, 2);

    const ackedCombined = await matchCustomerReleaseAcknowledgment(
      STAGE3_TEST_IDS.chapterId,
      preparedCombined.data.id,
      {
        expected_version: preparedCombined.data.version,
        expected_material_version: preparedCombined.data.material_version,
        expected_snapshot: preparedCombined.data.snapshot,
        evidence: {
          evidence_id: STAGE3_TEST_IDS.evidenceId,
          version_id: STAGE3_TEST_IDS.evidenceVersionId,
          attachments: [
            { attachment_id: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb3', sha256: 'a'.repeat(64) },
          ],
        },
        capture_mode: 'signed_paper_scan',
        attachment_media_type: 'application/pdf',
        canvas_stroke_metadata: null,
        handed_over_at: '2026-11-30T03:05:00.000000Z',
        acknowledged_at: '2026-11-30T03:06:00.000000Z',
        matches_recipient_proof: true,
      },
    );
    assert.equal(ackedCombined.data.status, 'acknowledged');

    const postedCombined = await postCustomerRelease(
      STAGE3_TEST_IDS.chapterId,
      ackedCombined.data.id,
      {
        expected_version: ackedCombined.data.version,
        expected_material_version: ackedCombined.data.material_version,
        expected_so_version: 3,
        expected_so_material_version: 2,
        acknowledgment_id: ackedCombined.data.acknowledgment!.acknowledgment_id,
      },
    );
    assert.equal(postedCombined.data.status, 'posted');
    assert.equal(postedCombined.data.total_consumed_coverage_php, '50.00');
  } finally {
    registerStage3PreviewAdapter(null);
  }
});
