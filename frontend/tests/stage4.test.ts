import assert from 'node:assert/strict';
import test from 'node:test';
import { actionBlockReason, formatActionName, formatSettingKey, isActionPermitted } from '../src/api/access.ts';
import { ContractApiError } from '../src/api/client.ts';
import type { ChapterAccessSnapshot } from '../src/api/types.ts';
import type { Adj, Booth, BoothCount, BoothCountLine, Stage4StockLotSummary } from '../src/api/stage4Types.ts';
import {
  allocateBoothManualOrBook,
  approveAdj,
  approveBoothFinancial,
  approveBoothOperational,
  approveFinancialResolution,
  closeBooth,
  collectUnequalExchangePayment,
  computeBoothCashReconciliationSummary,
  computeBoothLineTotalPhp,
  computeCanonicalSnapshotSha256,
  createAdj,
  createBooth,
  createFinancialResolution,
  createStage4InternalRf,
  createSupplierFollowup,
  detectStage4DirtyMaterialConflict,
  encodeCanonicalJson,
  evaluateAdjActorIndependence,
  executeFinancialResolution,
  extractStage4Conflict,
  findAdjOperationByKey,
  findBoothOperationByKey,
  findStage4FinanceOperationByKey,
  findStage4ProcurementOperationByKey,
  formatScaledUnits,
  listAllBooths,
  listAllStage4Events,
  listAllStage4Officers,
  listClaimSourceCandidates,
  listStage4InternalRfs,
  listStage4OfficerAlerts,
  matchAdjReplacementAcknowledgment,
  matchBoothCheckoutAcknowledgment,
  matchBoothReturnAcknowledgment,
  parseScaledUnits,
  postAdj,
  postAdjReplacementHandover,
  postBoothCheckout,
  postBoothReturn,
  prepareAdjReplacementHandover,
  prepareBoothCheckout,
  prepareBoothReturn,
  printBoothsReport,
  printStage4ControlReport,
  printStage4FinanceReport,
  readBoothOperation,
  readBoothsReport,
  readStage4ControlReport,
  readStage4FinanceReport,
  reconcileBoothManualOrBook,
  recordAdjInspection,
  recordAdjQuarantineDisposition,
  recordBoothClosingCount,
  recordBoothCloseoutReview,
  recordBoothFloatMovement,
  recordBoothLiveSale,
  recordBoothManualSale,
  recordBoothRemittance,
  recordSupplierFollowupContact,
  registerStage4PreviewAdapter,
  replaceBooth,
  replaceStage4InternalRfDraft,
  resolveSupplierFollowup,
  stepScaledQuantity,
  submitBooth,
  sumPhpAmounts,
  validateStage4ReportDateRange,
  voidBoothManualOrReceipt,
} from '../src/api/stage4Client.ts';
import { Stage2NoticeTracker } from '../src/realtime/stage2NoticeRouter.ts';
import { getStage3RefreshDomainsForNotice, Stage3NoticeTracker } from '../src/realtime/stage3NoticeRouter.ts';
import {
  getStage4RefreshDomainsForNotice,
  parseStage4RealtimeEnvelope,
  Stage4NoticeTracker,
} from '../src/realtime/stage4NoticeRouter.ts';
import { createSelectionGuardController } from '../src/state/useSelectionGuard.ts';
import { memoryDraftStore } from '../src/state/memoryDraftStore.ts';
import {
  BTH06_RECONCILIATION_METRICS,
  buildPrepareBoothReturnPayload,
  createSelectionGuardController as createCloseoutSelectionGuard,
  deriveInitialClaimLineDrafts,
  deriveInitialInspectionDrafts,
  deriveInitialRecountDrafts,
  deriveReturnAllocationsFromCount,
  isStage4WriteHeld,
  pickDefaultApprovalSlot,
  pickEffectiveApprovalSlot,
  resolveClosureBlockerTarget,
  stage4WriteHoldReason,
} from '../src/workspaces/stage4CloseoutHelpers.ts';
import {
  createStage4FixtureAdapter,
  makeStage4BoundEvidenceRecord,
  makeStage4EvidenceBinding,
  STAGE4_TEST_IDS,
} from './fixtures/stage4Fixtures.ts';

function validStage4Envelope(
  eventName:
    | 'stage4.booth.changed.v1'
    | 'stage4.booth-sale.changed.v1'
    | 'stage4.adj.changed.v1'
    | 'stage4.financial-resolution.changed.v1'
    | 'stage4.supplier-followup.changed.v1',
  resourceKind:
    | 'booth'
    | 'booth_sale'
    | 'adj'
    | 'financial_resolution'
    | 'supplier_followup',
  overrides: Record<string, unknown> = {},
) {
  return {
    event_name: eventName,
    event_id: '11111111-1111-4111-8111-111111111191',
    committed_at: '2026-12-06T10:15:30.123456Z',
    chapter_id: STAGE4_TEST_IDS.chapterId,
    resource_kind: resourceKind,
    resource_id: STAGE4_TEST_IDS.boothId,
    resource_version: 2,
    material_version: 2,
    ...overrides,
  };
}

test('Stage 4 realtime envelopes validate closed 8-field schema, delegate across routers, and buffer reconnects', () => {
  const s4 = new Stage4NoticeTracker();
  const s3 = new Stage3NoticeTracker();
  const s2 = new Stage2NoticeTracker();

  // Negative closed-envelope validations matching contracts/stage4/events.yaml
  const negatives = [
    // Extra leaked fields must fail closed-schema check
    { ...validStage4Envelope('stage4.booth.changed.v1', 'booth'), authorized_float_php: '1500.00' },
    { ...validStage4Envelope('stage4.booth-sale.changed.v1', 'booth_sale'), total_php: '250.00' },
    { ...validStage4Envelope('stage4.adj.changed.v1', 'adj'), refundable_php: '100.00' },
    { ...validStage4Envelope('stage4.financial-resolution.changed.v1', 'financial_resolution'), refunded_php: '100.00' },
    { ...validStage4Envelope('stage4.supplier-followup.changed.v1', 'supplier_followup'), expected_resolution_date: '2026-12-10' },
    // Mismatched resource_kind
    validStage4Envelope('stage4.booth.changed.v1', 'adj'),
    // Non-positive or > int32 max version
    validStage4Envelope('stage4.adj.changed.v1', 'adj', { resource_version: 0 }),
    validStage4Envelope('stage4.adj.changed.v1', 'adj', { material_version: 0 }),
    validStage4Envelope('stage4.adj.changed.v1', 'adj', { resource_version: 2_147_483_648 }),
    // Non-microsecond committed_at, null chapter_id, invalid / non-v4 / uppercase UUID event_id
    validStage4Envelope('stage4.booth.changed.v1', 'booth', { committed_at: '2026-12-06T10:15:30Z' }),
    validStage4Envelope('stage4.booth.changed.v1', 'booth', { chapter_id: null }),
    validStage4Envelope('stage4.booth.changed.v1', 'booth', { event_id: 'not-a-uuid' }),
    validStage4Envelope('stage4.booth.changed.v1', 'booth', { event_id: '11111111-1111-4111-8111-11111111119A' }),
    validStage4Envelope('stage4.booth.changed.v1', 'booth', { event_id: '11111111-1111-1111-8111-111111111191' }),
    validStage4Envelope('stage4.booth.changed.v1', 'booth', { event_id: '11111111-1111-4111-0111-111111111191' }),
  ];

  for (const bad of negatives) {
    assert.equal(parseStage4RealtimeEnvelope(bad), null);
    assert.deepEqual(s4.evaluate(bad, STAGE4_TEST_IDS.chapterId, STAGE4_TEST_IDS.userPreparer), {
      accepted: false,
      reason: 'invalid_envelope',
    });
  }

  // Foreign chapter drop
  assert.deepEqual(
    s4.evaluate(
      validStage4Envelope('stage4.booth.changed.v1', 'booth', {
        chapter_id: STAGE4_TEST_IDS.otherChapterId,
      }),
      STAGE4_TEST_IDS.chapterId,
      STAGE4_TEST_IDS.userPreparer,
    ),
    { accepted: false, reason: 'foreign_chapter' },
  );

  // Equal-version unseen event acceptance across all 5 Stage 4 events + duplicate & older-version drop
  const allPairs: Array<
    [
      | 'stage4.booth.changed.v1'
      | 'stage4.booth-sale.changed.v1'
      | 'stage4.adj.changed.v1'
      | 'stage4.financial-resolution.changed.v1'
      | 'stage4.supplier-followup.changed.v1',
      'booth' | 'booth_sale' | 'adj' | 'financial_resolution' | 'supplier_followup',
    ]
  > = [
    ['stage4.booth.changed.v1', 'booth'],
    ['stage4.booth-sale.changed.v1', 'booth_sale'],
    ['stage4.adj.changed.v1', 'adj'],
    ['stage4.financial-resolution.changed.v1', 'financial_resolution'],
    ['stage4.supplier-followup.changed.v1', 'supplier_followup'],
  ];

  allPairs.forEach(([eventName, kind], idx) => {
    const id1 = `22222222-2222-4222-8222-00000000010${idx}`;
    const id2 = `22222222-2222-4222-8222-00000000020${idx}`;
    const id3 = `22222222-2222-4222-8222-00000000030${idx}`;
    const first = validStage4Envelope(eventName, kind, { event_id: id1, resource_version: 4, material_version: 2 });
    const unseenEqual = validStage4Envelope(eventName, kind, { event_id: id2, resource_version: 4, material_version: 2 });
    const older = validStage4Envelope(eventName, kind, { event_id: id3, resource_version: 3, material_version: 2 });

    const r1 = s4.evaluate(first, STAGE4_TEST_IDS.chapterId, STAGE4_TEST_IDS.userPreparer);
    assert.equal(r1.accepted, true);
    assert.deepEqual(s4.evaluate(first, STAGE4_TEST_IDS.chapterId, STAGE4_TEST_IDS.userPreparer), {
      accepted: false,
      reason: 'duplicate_event',
    });
    assert.equal(s4.evaluate(unseenEqual, STAGE4_TEST_IDS.chapterId, STAGE4_TEST_IDS.userPreparer).accepted, true);
    assert.deepEqual(s4.evaluate(older, STAGE4_TEST_IDS.chapterId, STAGE4_TEST_IDS.userPreparer), {
      accepted: false,
      reason: 'stale_version',
    });

    // Cross-router delegation check: Stage2NoticeTracker routes Stage 4 envelopes & Stage 3 router maps co-emissions
    assert.equal(s2.evaluate(first, STAGE4_TEST_IDS.chapterId).accepted, true);
    assert.equal(s2.evaluate(unseenEqual, STAGE4_TEST_IDS.chapterId).accepted, true);
    assert.deepEqual(s3.evaluate(first, STAGE4_TEST_IDS.chapterId), {
      accepted: false,
      reason: 'invalid_envelope',
    });
    const parsedNotice = parseStage4RealtimeEnvelope(first);
    assert.ok(parsedNotice);
    const s3Mapped = getStage3RefreshDomainsForNotice(parsedNotice);
    if (eventName === 'stage4.financial-resolution.changed.v1') {
      assert.ok(s3Mapped.includes('sales_orders'));
      assert.ok(s3Mapped.includes('payments'));
    } else if (eventName === 'stage4.adj.changed.v1') {
      assert.ok(s3Mapped.includes('sales_orders'));
      assert.ok(s3Mapped.includes('customer_releases'));
      assert.ok(s3Mapped.includes('finance_summary'));
    } else if (eventName === 'stage4.booth.changed.v1' || eventName === 'stage4.booth-sale.changed.v1') {
      assert.ok(s3Mapped.includes('reports'));
    }
  });

  // Co-emission refresh domains + user/chapter scope purge + reconnect buffer/drain
  const domains = getStage4RefreshDomainsForNotice({
    event_name: 'stage4.financial-resolution.changed.v1',
    event_id: '33333333-3333-4333-8333-000000000001',
    committed_at: '2026-12-06T10:15:30.123456Z',
    chapter_id: STAGE4_TEST_IDS.chapterId,
    resource_kind: 'financial_resolution',
    resource_id: STAGE4_TEST_IDS.resolutionId,
    resource_version: 2,
    material_version: 1,
  });
  assert.ok(domains.includes('financial_resolutions'));
  assert.ok(domains.includes('booth_remittances'));
  assert.ok(domains.includes('reports_finance'));
  assert.ok(domains.includes('sales_orders'));

  const rfDomains = getStage4RefreshDomainsForNotice({
    event_name: 'stage1.internal-rf.changed.v1',
    event_id: '33333333-3333-4333-8333-000000000002',
    committed_at: '2026-12-06T10:15:30.123456Z',
    chapter_id: STAGE4_TEST_IDS.chapterId,
    resource_kind: 'internal_rf',
    resource_id: STAGE4_TEST_IDS.rfId,
    resource_version: 2,
    material_version: 1,
  });
  assert.ok(rfDomains.includes('internal_rfs'));
  assert.ok(rfDomains.includes('rf_reservations'));

  s4.bufferReconnectHint(
    validStage4Envelope('stage4.booth.changed.v1', 'booth', {
      event_id: '44444444-4444-4444-8444-000000000001',
      resource_version: 9,
      material_version: 3,
    }) as never,
  );
  const drained = s4.drainReconnectHints();
  assert.ok(drained.includes('booths'));
  assert.ok(drained.includes('booth_checkouts'));
  assert.equal(s4.drainReconnectHints().length, 0);

  // Scope switch clears seen IDs so switching back accepts fresh evaluation
  s4.setContext(STAGE4_TEST_IDS.userFinance, STAGE4_TEST_IDS.chapterId);
  const resAfterSwitch = s4.evaluate(
    validStage4Envelope('stage4.booth.changed.v1', 'booth', {
      event_id: '22222222-2222-4222-8222-000000000100',
      resource_version: 1,
      material_version: 1,
    }),
    STAGE4_TEST_IDS.chapterId,
    STAGE4_TEST_IDS.userFinance,
  );
  assert.equal(resAfterSwitch.accepted, true);
});

test('Variant-scale POS math, BTH-06 float/cash/GCash reconciliation, GOV-06 checks, and SHA-256 canonicalization', async () => {
  // Variant scale precision (0, 3, 6)
  assert.equal(parseScaledUnits('3', 0), 3n);
  assert.equal(parseScaledUnits('3.5', 0), null);
  assert.equal(parseScaledUnits('2.500', 3), 2500n);
  assert.equal(parseScaledUnits('2.5001', 3), null);
  assert.equal(parseScaledUnits('00.50', 2), null);
  assert.equal(parseScaledUnits('01', 0), null);
  assert.equal(parseScaledUnits('1', -1), null);
  assert.equal(parseScaledUnits('1', 7), null);
  assert.equal(parseScaledUnits('1', 1.5), null);
  assert.equal(formatScaledUnits(2500n, 3), '2.500');
  assert.equal(stepScaledQuantity('1', 2, 0), '3');
  assert.equal(stepScaledQuantity('0.100', -5, 3), '0.000');
  assert.equal(stepScaledQuantity('1.250000', 1, 6), '1.350000');

  // Exact half-up PHP pricing without float drift
  assert.equal(computeBoothLineTotalPhp('2.500', '10.01', 3), '25.03'); // 25.025 -> 25.03
  assert.equal(computeBoothLineTotalPhp('0.333', '10.00', 3), '3.33');
  assert.equal(computeBoothLineTotalPhp('01', '10.00', 0), null);
  assert.equal(computeBoothLineTotalPhp('1', '010.00', 0), null);
  assert.equal(computeBoothLineTotalPhp('1', '10.00', 7), null);
  assert.equal(sumPhpAmounts(['25.03', '3.33', '100.00']), '128.36');

  // BTH-06 signed cash reconciliation (including negative shortage & overage + separate GCash)
  const shortageSummary = computeBoothCashReconciliationSummary({
    floatIssuedPhp: '1500.00',
    verifiedCashSalesPhp: '800.00',
    executedBoothCashRefundsPhp: '150.00',
    priorVerifiedSalesRemittancesPhp: '200.00',
    priorVerifiedFloatReturnsPhp: '500.00',
    actualCountedCashPhp: '1400.00',
    gcashExpectedTotalPhp: '1200.00',
    gcashVerifiedTotalPhp: '1250.00',
  });
  assert.equal(shortageSummary.float_still_due_php, '1000.00');
  assert.equal(shortageSummary.sales_cash_still_due_php, '450.00');
  assert.equal(shortageSummary.expected_cash_due_php, '1450.00');
  assert.equal(shortageSummary.cash_difference_php, '-50.00');
  assert.equal(shortageSummary.gcash_difference_php, '50.00');

  // GOV-06 preparer / custodian exclusion & fallback independent_co_approver slot
  const independenceAdj = {
    prepared_by: {
      user_id: STAGE4_TEST_IDS.userPreparer,
      display_name: 'Preparer',
    },
    affected_custodian_user_ids: [STAGE4_TEST_IDS.userCustodian],
    approval_route: {
      required_slots: ['chapter_head' as const, 'independent_co_approver' as const],
      slot_authority: [],
      approvals: [
        {
          slot: 'chapter_head' as const,
          actor: {
            user_id: STAGE4_TEST_IDS.userChapterHead,
            display_name: 'CH',
          },
          duty: 'CHAPTER_HEAD' as const,
          material_version: 1,
          reason: 'Slot 1 signed',
          approved_at: '2026-12-06T09:00:00.000000Z',
          alternate_authorization_id: null,
        },
      ],
      remaining_slots: ['independent_co_approver' as const],
      requires_independent_co_approver: true,
      blockers: [],
      eligible_slots_for_actor: ['chapter_head' as const, 'independent_co_approver' as const],
    },
  };
  assert.equal(evaluateAdjActorIndependence(independenceAdj, STAGE4_TEST_IDS.userPreparer).barredAsPreparerOrCustodian, true);
  assert.deepEqual(evaluateAdjActorIndependence(independenceAdj, STAGE4_TEST_IDS.userCustodian).eligibleSlots, []);
  // Chapter head who already signed slot 1 cannot sign second fallback slot
  assert.deepEqual(evaluateAdjActorIndependence(independenceAdj, STAGE4_TEST_IDS.userChapterHead).eligibleSlots, []);
  // Independent co-approver CAN sign remaining slot
  assert.deepEqual(evaluateAdjActorIndependence(independenceAdj, STAGE4_TEST_IDS.userCoApprover), {
    barredAsPreparerOrCustodian: false,
    eligibleSlots: ['independent_co_approver'],
    missingSlots: ['independent_co_approver'],
    requiresCoApprover: true,
  });

  // Canonical JSON + deterministic SHA-256 regardless of key insertion order
  assert.equal(encodeCanonicalJson({ b: 2, a: { d: 4, c: 3 } }), '{"a":{"c":3,"d":4},"b":2}');
  const h1 = await computeCanonicalSnapshotSha256({ booth_id: 'x', lines: [{ q: '1', id: 'a' }] });
  const h2 = await computeCanonicalSnapshotSha256({ lines: [{ id: 'a', q: '1' }], booth_id: 'x' });
  assert.equal(h1.length, 64);
  assert.equal(h1, h2);

  // Dirty material conflict & report 366-day range guard
  assert.equal(detectStage4DirtyMaterialConflict(1, 2), true);
  assert.equal(detectStage4DirtyMaterialConflict(2, 2), false);
  assert.equal(validateStage4ReportDateRange('2025-01-01', '2026-12-31') !== null, true);
  assert.equal(validateStage4ReportDateRange('2026-12-01', '2026-12-07'), null);

  // Chapter access action gating + Stage 4 labels
  const snap: ChapterAccessSnapshot = {
    chapter_id: STAGE4_TEST_IDS.chapterId,
    user_id: STAGE4_TEST_IDS.userChapterHead,
    authority_version: 1,
    setup_version: 1,
    checked_at: '2026-12-06T00:00:00.000000Z',
    actions: [
      {
        action: 'booths.approve_operational',
        state: 'allowed',
        required_duties: ['chapter_head'],
        blockers: [],
      },
      {
        action: 'adjs.approve',
        state: 'setup_blocked',
        required_duties: ['chapter_head', 'finance'],
        blockers: [{ code: 'missing_setting', setting_key: 'adj_financial_policy', message: 'Missing GOV-06 setting' }],
      },
    ],
  };
  assert.equal(actionBlockReason(snap, 'booths.approve_operational'), null);
  assert.ok(actionBlockReason(snap, 'adjs.approve')?.includes('Missing GOV-06 setting'));
  assert.equal(formatSettingKey('adj_financial_policy'), 'ADJ booth cash and refund execution policy');
  assert.equal(
    formatActionName('booths.approve_operational'),
    'Recording Chapter Head operational approval for booths',
  );

  // RAM-only draft store purge check
  memoryDraftStore.purgeAll();
  memoryDraftStore.saveDraft({
    userId: STAGE4_TEST_IDS.userPreparer,
    chapterId: STAGE4_TEST_IDS.chapterId,
    formKey: 'stage4_booth_setup::new',
    label: 'Booth draft',
    baseVersion: null,
    pendingActionKey: null,
    payloadJson: '{"name":"Caravan"}',
  });
  assert.equal(memoryDraftStore.listAllForUser(STAGE4_TEST_IDS.userPreparer).length, 1);
  memoryDraftStore.purgeUser(STAGE4_TEST_IDS.userPreparer);
  assert.equal(memoryDraftStore.listAllForUser(STAGE4_TEST_IDS.userPreparer).length, 0);
});

test('End-to-end Stage 4 workflow via Stage4PreviewAdapter: S-14 through S-20, conflicts, and /by-key recovery', async () => {
  const { adapter, recordedRequests, getBooth, getAdj, getResolution, getFollowup } =
    createStage4FixtureAdapter();
  registerStage4PreviewAdapter(adapter);
  try {
    // 1. Pagination snapshot_stale recovery & Stage 4 event/officer/internal-rf helpers
    const allBooths = await listAllBooths(STAGE4_TEST_IDS.chapterId);
    assert.equal(allBooths.length, 1);
    const events = await listAllStage4Events(STAGE4_TEST_IDS.chapterId);
    assert.equal(events[0]?.event_id, STAGE4_TEST_IDS.eventId);
    const officers = await listAllStage4Officers(STAGE4_TEST_IDS.chapterId);
    assert.equal(officers[0]?.public_id, 'YSP-OFF-004');
    const rfs = await listStage4InternalRfs(STAGE4_TEST_IDS.chapterId, {
      purpose: 'booth_checkout',
      booth_id: STAGE4_TEST_IDS.boothId,
      requesting_unit_id: STAGE4_TEST_IDS.chapterId,
    });
    assert.equal(rfs.data[0]?.fulfillment, 'open');
    const getRfReq = recordedRequests.find(
      (r) => r.method === 'GET' && r.path.includes('/internal-rfs?'),
    );
    assert.ok(getRfReq?.path.includes(`requesting_unit_id=${STAGE4_TEST_IDS.chapterId}`));

    await createStage4InternalRf(STAGE4_TEST_IDS.chapterId, {
      purpose: 'internal_use',
      requesting_unit_id: null,
      event_id: null,
      booth_id: STAGE4_TEST_IDS.boothId,
      needed_at: null,
      justification: 'Internal use without booth_id',
      lines: [
        {
          variant_id: STAGE4_TEST_IDS.variantKgId,
          unit_id: STAGE4_TEST_IDS.chapterId,
          requested_quantity: '1',
        },
      ],
    });
    const postInternalRfReq = recordedRequests.find(
      (r) => r.method === 'POST' && r.path.endsWith('/internal-rfs'),
    );
    assert.ok(postInternalRfReq);
    assert.equal('booth_id' in (postInternalRfReq.body as Record<string, unknown>), false);
    assert.equal(
      ((postInternalRfReq.body as { lines?: Array<{ line_id?: unknown }> })?.lines?.[0])?.line_id,
      null,
    );

    await replaceStage4InternalRfDraft(STAGE4_TEST_IDS.chapterId, STAGE4_TEST_IDS.rfId, {
      expected_version: 1,
      expected_material_version: 1,
      purpose: 'booth_checkout',
      requesting_unit_id: null,
      event_id: STAGE4_TEST_IDS.eventId,
      booth_id: STAGE4_TEST_IDS.boothId,
      needed_at: '2026-12-06T00:30:00.000000Z',
      justification: 'Updated booth RF',
      lines: [],
      reason: 'Attach booth & event',
    });
    const putBoothRfReq = recordedRequests.find(
      (r) => r.method === 'PUT' && r.path.includes(`/internal-rfs/${STAGE4_TEST_IDS.rfId}`),
    );
    assert.equal((putBoothRfReq?.body as Record<string, unknown>)?.booth_id, STAGE4_TEST_IDS.boothId);

    // 2. S-14 Booth Setup (with OpenAPI ReplaceBoothInput without expected_material_version) -> Approvals -> Checkout -> Float
    const created = await createBooth(STAGE4_TEST_IDS.chapterId, allBooths[0].setup);
    assert.equal(created.data.id, STAGE4_TEST_IDS.boothId);
    const replaced = await replaceBooth(STAGE4_TEST_IDS.chapterId, created.data.id, {
      expected_version: 1,
      setup: allBooths[0].setup,
    });
    assert.equal(replaced.data.version, 2);
    const putBoothReq = recordedRequests.find(
      (r) => r.method === 'PUT' && r.path.endsWith(`/booths/${created.data.id}`),
    );
    assert.ok(putBoothReq);
    assert.equal('expected_material_version' in (putBoothReq.body as Record<string, unknown>), false);
    const submitted = await submitBooth(STAGE4_TEST_IDS.chapterId, created.data.id, 1);
    assert.equal(submitted.data.status, 'pending_approval');
    const opApp = await approveBoothOperational(STAGE4_TEST_IDS.chapterId, created.data.id, 2);
    assert.equal(opApp.data.status, 'operational_approved');
    const finApp = await approveBoothFinancial(STAGE4_TEST_IDS.chapterId, created.data.id, 3);
    assert.equal(finApp.data.status, 'approved');

    const prepCo = await prepareBoothCheckout(STAGE4_TEST_IDS.chapterId, created.data.id, {
      rf_id: STAGE4_TEST_IDS.rfId,
      expected_rf_version: 1,
      expected_booth_version: 4,
      lines: [],
    });
    assert.equal(prepCo.data.status, 'prepared');
    const matchedCo = await matchBoothCheckoutAcknowledgment(
      STAGE4_TEST_IDS.chapterId,
      created.data.id,
      prepCo.data.id,
      {
        expected_version: 1,
        mode: 'canvas_signature',
        recipient_id: STAGE4_TEST_IDS.userCustodian,
        acknowledged_at: '2026-12-06T01:15:00.000000Z',
        snapshot: prepCo.data.snapshot,
        bytes: makeStage4EvidenceBinding(),
      },
    );
    assert.equal(matchedCo.data.status, 'acknowledgment_matched');
    const postedCo = await postBoothCheckout(
      STAGE4_TEST_IDS.chapterId,
      created.data.id,
      prepCo.data.id,
      2,
    );
    assert.equal(postedCo.data.status, 'posted');
    assert.equal(getBooth().status, 'trading');

    const floatIssue = await recordBoothFloatMovement(STAGE4_TEST_IDS.chapterId, created.data.id, {
      expected_booth_version: 6,
      direction: 'issue',
      amount_php: '1500.00',
      transferred_at: '2026-12-06T01:45:00.000000Z',
    });
    assert.equal(floatIssue.data.revenue_recognized_php, '0.00');

    // 3. S-15 / S-16 Live POS conflicts (duplicate payment ref, insufficient stock) + Manual OR
    await assert.rejects(
      () =>
        recordBoothLiveSale(STAGE4_TEST_IDS.chapterId, created.data.id, {
          lines: [{ variant_id: STAGE4_TEST_IDS.variantWholeId, quantity: '2' }],
          payment: {
            channel: 'gcash',
            amount_php: '500.00',
            payer_name: 'Dup Buyer',
            received_at: '2026-12-06T03:00:00.000000Z',
            payment_account_id: STAGE4_TEST_IDS.paymentAccountGcashId,
            channel_transaction_reference: 'GCASH-DUP-001',
          },
        }),
      (err: unknown) => {
        const c = extractStage4Conflict(err);
        assert.ok(c);
        assert.equal(c.error.code, 'duplicate_payment_reference');
        return true;
      },
    );

    const liveSale = await recordBoothLiveSale(STAGE4_TEST_IDS.chapterId, created.data.id, {
      lines: [{ variant_id: STAGE4_TEST_IDS.variantWholeId, quantity: '2' }],
      payment: {
        channel: 'gcash',
        amount_php: '500.00',
        payer_name: 'Walk-in Buyer',
        received_at: '2026-12-06T03:00:00.000000Z',
        payment_account_id: STAGE4_TEST_IDS.paymentAccountGcashId,
        channel_transaction_reference: 'GCASH-UNIQUE-777',
      },
    });
    assert.equal(liveSale.data.electronic_or_issued, true);

    const book = await allocateBoothManualOrBook(STAGE4_TEST_IDS.chapterId, created.data.id, {
      series_prefix: 'OR-BTH-',
      start_number: 1001,
      end_number: 1050,
      issued_to_user_id: STAGE4_TEST_IDS.userCashier,
    });
    const voided = await voidBoothManualOrReceipt(STAGE4_TEST_IDS.chapterId, created.data.id, book.data.id, {
      expected_version: 1,
      manual_or_number: 1001,
      reason: 'Smudged ink',
      evidence: makeStage4EvidenceBinding(),
    });
    assert.equal(voided.data.voided_receipts.length, 1);

    const manualSale = await recordBoothManualSale(STAGE4_TEST_IDS.chapterId, created.data.id, {
      manual_or_book_id: book.data.id,
      manual_or_number: 1002,
      original_sold_at: '2026-12-06T04:00:00.000000Z',
      lines: [{ variant_id: STAGE4_TEST_IDS.variantWholeId, quantity: '1' }],
      payment: {
        channel: 'cash',
        amount_php: '250.00',
        payer_name: 'Outage Buyer',
        received_at: '2026-12-06T04:00:00.000000Z',
        payment_account_id: null,
        channel_transaction_reference: null,
      },
      evidence: makeStage4EvidenceBinding('d'),
    });
    assert.equal(manualSale.data.entry_mode, 'manual_outage');

    const reconciledBook = await reconcileBoothManualOrBook(
      STAGE4_TEST_IDS.chapterId,
      created.data.id,
      book.data.id,
      {
        expected_version: 2,
        action: 'verify_tail',
        tail: { first_unused_number: 1003, all_used: false },
      },
    );
    assert.equal(reconciledBook.data.reconciliation?.tail.first_unused_number, 1003);

    // 4. S-17 Closeout: Blocked close initially -> Count -> Return -> Remittance -> Review -> Closed
    await assert.rejects(
      () => closeBooth(STAGE4_TEST_IDS.chapterId, created.data.id, 6),
      (err: unknown) => {
        const c = extractStage4Conflict(err);
        assert.ok(c);
        assert.equal(c.error.code, 'booth_closure_blocked');
        assert.equal(c.closure_blockers?.[0]?.code, 'cash_unreconciled');
        return true;
      },
    );

    await recordBoothClosingCount(STAGE4_TEST_IDS.chapterId, created.data.id, {
      expected_booth_version: 6,
      counted_at: '2026-12-06T10:15:00.000000Z',
      lines: [
        {
          variant_id: STAGE4_TEST_IDS.variantWholeId,
          usable_quantity: '7',
          damaged_quantity: '0',
          unexplained_quantity: '0',
          condition: 'Clean',
        },
      ],
      evidence: makeStage4EvidenceBinding(),
    });
    const prepRet = await prepareBoothReturn(STAGE4_TEST_IDS.chapterId, created.data.id, {
      expected_booth_version: 6,
      count_id: STAGE4_TEST_IDS.closingCountId,
      stockroom_receiver_id: STAGE4_TEST_IDS.userPreparer,
      lines: [
        {
          variant_id: STAGE4_TEST_IDS.variantWholeId,
          lot_id: STAGE4_TEST_IDS.lotId,
          quantity: '7',
          ranges: [
            {
              stock_lot_id: STAGE4_TEST_IDS.lotId,
              basis_segment_id: STAGE4_TEST_IDS.basisSegmentId,
              offset_quantity: '3',
              quantity: '7',
            },
          ],
        },
      ],
    });
    await matchBoothReturnAcknowledgment(STAGE4_TEST_IDS.chapterId, created.data.id, prepRet.data.id, {
      expected_version: 1,
      mode: 'signed_paper_scan',
      recipient_id: STAGE4_TEST_IDS.userPreparer,
      acknowledged_at: '2026-12-06T10:25:00.000000Z',
      snapshot: prepRet.data.snapshot,
      bytes: makeStage4EvidenceBinding(),
    });
    const postedRet = await postBoothReturn(
      STAGE4_TEST_IDS.chapterId,
      created.data.id,
      prepRet.data.id,
      2,
    );
    assert.equal(postedRet.data.status, 'posted');

    await recordBoothRemittance(STAGE4_TEST_IDS.chapterId, created.data.id, {
      expected_booth_version: 6,
      channel: 'cash',
      amount_php: '1750.00',
      transfer_reference: 'CASH-REMIT-001',
      verified_at: '2026-12-06T10:40:00.000000Z',
      evidence: makeStage4EvidenceBinding(),
    });
    await recordBoothCloseoutReview(STAGE4_TEST_IDS.chapterId, created.data.id, {
      expected_booth_version: 6,
      actual_counted_cash_php: '1750.00',
    });
    const closedBooth = await closeBooth(STAGE4_TEST_IDS.chapterId, created.data.id, 6);
    assert.equal(closedBooth.data.status, 'closed');

    // 5. S-18 / S-19 ADJ, Financial Resolutions & Supplier Follow-ups
    const sources = await listClaimSourceCandidates(STAGE4_TEST_IDS.chapterId);
    assert.equal(sources.data.length, 1);

    const createdAdj = await createAdj(STAGE4_TEST_IDS.chapterId, {
      adj_kind: 'claim_even_exchange',
      source: {
        source_track: 'track2',
        booth_id: created.data.id,
        booth_sale_id: liveSale.data.id,
      },
      reason: 'Defective shirt swap',
      lines: [
        {
          source_line_id: '66666666-6666-4666-8666-666666666611',
          claimed_quantity: '1',
        },
      ],
      claim_evidence: makeStage4EvidenceBinding('b'),
    });
    await recordAdjInspection(STAGE4_TEST_IDS.chapterId, createdAdj.data.id, {
      expected_version: 1,
      lines: [
        {
          source_line_id: '66666666-6666-4666-8666-666666666611',
          resalable_quantity: '0',
          unsalable_nondefective_quantity: '0',
          defective_quantity: '1',
        },
      ],
      evidence: makeStage4BoundEvidenceRecord('adj_claim_evidence', createdAdj.data.id, 'c'),
    });
    await approveAdj(STAGE4_TEST_IDS.chapterId, createdAdj.data.id, {
      expected_version: 2,
      slot: 'ordinary_claim',
      reason: 'Approved after inspection',
    });
    await postAdj(STAGE4_TEST_IDS.chapterId, createdAdj.data.id, 3);
    const prepRepl = await prepareAdjReplacementHandover(STAGE4_TEST_IDS.chapterId, createdAdj.data.id, {
      expected_version: 4,
      recipient_id: STAGE4_TEST_IDS.userCashier,
      lines: [
        {
          source_line_id: '66666666-6666-4666-8666-666666666611',
          variant_id: STAGE4_TEST_IDS.variantWholeId,
          stock_lot_id: STAGE4_TEST_IDS.lotId,
          basis_segment_id: '66666666-6666-4666-8666-666666666611',
          offset_quantity: '0',
          quantity: '1',
          unit_value_php: '250.00',
        },
      ],
    });
    assert.equal('replacement_handover' in prepRepl.data && prepRepl.data.replacement_handover?.status, 'prepared');
    if ('replacement_handover' in prepRepl.data && prepRepl.data.replacement_handover) {
      await matchAdjReplacementAcknowledgment(STAGE4_TEST_IDS.chapterId, createdAdj.data.id, {
        expected_version: 5,
        mode: 'canvas_signature',
        recipient_id: STAGE4_TEST_IDS.userCashier,
        acknowledged_at: '2026-12-06T08:45:00.000000Z',
        snapshot: prepRepl.data.replacement_handover.snapshot,
        bytes: makeStage4EvidenceBinding(),
        handover_id: prepRepl.data.replacement_handover.id,
      });
      await postAdjReplacementHandover(STAGE4_TEST_IDS.chapterId, createdAdj.data.id, {
        expected_version: 6,
        handover_id: prepRepl.data.replacement_handover.id,
        acknowledgment_id: 'f5555555-5555-4555-8555-555555555506',
      });
    }
    await recordAdjQuarantineDisposition(STAGE4_TEST_IDS.chapterId, createdAdj.data.id, {
      expected_version: 7,
      stock_lot_id: STAGE4_TEST_IDS.lotId,
      quantity: '1',
      disposition: 'returned_to_supplier',
      reason: 'Send back to vendor',
      evidence: makeStage4BoundEvidenceRecord('adj_replacement_acknowledgment', createdAdj.data.id, 'd'),
    });
    assert.equal(getAdj().status, 'resolved');

    const finRes = await createFinancialResolution(STAGE4_TEST_IDS.chapterId, {
      source_kind: 'adj',
      adj_id: createdAdj.data.id,
      obligation_id: null,
      resolution_mode: 'refund_disbursement',
      amount_php: '250.00',
      reason: 'Cashbox disbursement',
    });
    await approveFinancialResolution(STAGE4_TEST_IDS.chapterId, finRes.data.id, 1);
    await executeFinancialResolution(STAGE4_TEST_IDS.chapterId, finRes.data.id, {
      expected_version: 2,
      disbursement_source: 'booth_cash',
      disbursement_channel: 'cash',
      booth_id: created.data.id,
      disbursed_at: '2026-12-06T09:15:00.000000Z',
      refund_execution_proof: makeStage4EvidenceBinding('f'),
    });
    await collectUnequalExchangePayment(STAGE4_TEST_IDS.chapterId, finRes.data.id, {
      expected_version: 3,
      amount_php: '100.00',
      channel: 'gcash',
      received_at: '2026-12-06T09:20:00.000000Z',
      payment_account_id: STAGE4_TEST_IDS.paymentAccountGcashId,
      channel_transaction_reference: 'GC-EXCH-999',
    });
    assert.equal(getResolution().payment?.official_receipt_reference, 'OR-EXCH-0001');

    const sfu = await createSupplierFollowup(STAGE4_TEST_IDS.chapterId, {
      kind: 'defective_return_claim',
      adj_id: createdAdj.data.id,
      quarantine_lot_id: STAGE4_TEST_IDS.lotId,
      obligation_id: null,
      repf_id: null,
      po_id: null,
      reason: 'Vendor return follow-up',
    });
    await recordSupplierFollowupContact(STAGE4_TEST_IDS.chapterId, sfu.data.id, {
      expected_version: 1,
      status: 'supplier_contacted',
      notes: 'Called supplier',
    });
    await resolveSupplierFollowup(STAGE4_TEST_IDS.chapterId, sfu.data.id, {
      expected_version: 2,
      disposition: 'supplier_replacement_received',
      rm_id: null,
      supplier_followup_evidence: makeStage4EvidenceBinding('2'),
      reason: 'Replaced',
    });
    assert.equal(getFollowup().status, 'resolved');

    // 6. S-20 Officer Alerts + Reports + Print HTML + Operation Recovery (/by-key & /:id)
    const alerts = await listStage4OfficerAlerts(STAGE4_TEST_IDS.chapterId);
    assert.equal(alerts.data.length, 2);
    const boothsRep = await readBoothsReport(STAGE4_TEST_IDS.chapterId, {
      date_from: '2026-12-01',
      date_to: '2026-12-07',
    });
    assert.equal(boothsRep.business_timezone, 'Asia/Manila');
    assert.deepEqual(boothsRep.booths[0]?.checkouts.flatMap((entry) =>
      entry.lines.map((line) => [line.variant_id, line.actual_quantity]),
    ), [[STAGE4_TEST_IDS.variantWholeId, '10']]);
    assert.ok((await printBoothsReport(STAGE4_TEST_IDS.chapterId, { date_from: '2026-12-01', date_to: '2026-12-07' })).includes('Booths Report HTML'));
    assert.equal(
      (
        await readStage4FinanceReport(STAGE4_TEST_IDS.chapterId, {
          date_from: '2026-12-01',
          date_to: '2026-12-07',
          status: 'approved',
          channel: 'all',
        })
      ).booth_sales_totals?.gross_sales_php,
      '750.00',
    );
    const finReportReq = recordedRequests.find(
      (r) => r.method === 'GET' && r.path.includes('/reports/finance?'),
    );
    assert.ok(finReportReq);
    assert.ok(finReportReq.path.includes('status=approved'));
    assert.equal(finReportReq.path.includes('so_status='), false);
    assert.equal(finReportReq.path.includes('channel=all'), false);
    assert.ok((await printStage4FinanceReport(STAGE4_TEST_IDS.chapterId, { date_from: '2026-12-01', date_to: '2026-12-07' })).includes('Finance Report HTML'));
    assert.equal((await readStage4ControlReport(STAGE4_TEST_IDS.chapterId, { date_from: '2026-12-01', date_to: '2026-12-07' })).adjs.length, 1);
    assert.ok((await printStage4ControlReport(STAGE4_TEST_IDS.chapterId, { date_from: '2026-12-01', date_to: '2026-12-07' })).includes('Control Report HTML'));

    // Operation Recovery (/by-key & /:id + 404 operation_not_found -> null)
    assert.equal(
      await findBoothOperationByKey(STAGE4_TEST_IDS.chapterId, 'postBoothCheckout', STAGE4_TEST_IDS.actionKeyMissing),
      null,
    );
    const recBoothOp = await findBoothOperationByKey(
      STAGE4_TEST_IDS.chapterId,
      'postBoothCheckout',
      STAGE4_TEST_IDS.actionKeyCheckoutPost,
    );
    assert.equal(recBoothOp?.operation_id, STAGE4_TEST_IDS.opCheckoutPostId);
    assert.equal(
      (await readBoothOperation(STAGE4_TEST_IDS.chapterId, STAGE4_TEST_IDS.opCheckoutPostId))?.outcome,
      'committed',
    );
    assert.equal(
      (await findAdjOperationByKey(STAGE4_TEST_IDS.chapterId, 'approveAdj', STAGE4_TEST_IDS.actionKeyAdjApprove))?.operation_id,
      STAGE4_TEST_IDS.opAdjApproveId,
    );
    assert.equal(
      (await findStage4FinanceOperationByKey(STAGE4_TEST_IDS.chapterId, 'executeFinancialResolution', STAGE4_TEST_IDS.actionKeyFinExec))?.operation_id,
      STAGE4_TEST_IDS.opFinExecId,
    );
    assert.equal(
      (await findStage4ProcurementOperationByKey(STAGE4_TEST_IDS.chapterId, 'resolveSupplierFollowup', STAGE4_TEST_IDS.actionKeyProcResolve))?.operation_id,
      STAGE4_TEST_IDS.opProcResolveId,
    );
  } finally {
    registerStage4PreviewAdapter(null);
  }
});

test('useSelectionGuard race cancellation prevents stale async projection overwrites', async () => {
  const guard = createSelectionGuardController();
  const aliasGuard = createCloseoutSelectionGuard();
  assert.equal(typeof aliasGuard.capture, 'function');

  // Start load for Booth A, then rapidly switch to Booth B before Booth A resolves
  const isBoothAStillActive = guard.capture();
  let boothAResolved = false;
  let visibleBoothId = 'booth-a';

  const pendingBoothA = new Promise<void>((resolve) => {
    setTimeout(() => {
      if (isBoothAStillActive()) {
        boothAResolved = true;
        visibleBoothId = 'stale-booth-a-overwrite';
      }
      resolve();
    }, 15);
  });

  // Switching booth invalidates Booth A's captured generation token
  guard.invalidate();
  const isBoothBStillActive = guard.capture();
  visibleBoothId = 'booth-b-fresh';
  assert.equal(isBoothAStillActive(), false);
  assert.equal(isBoothBStillActive(), true);

  await pendingBoothA;
  assert.equal(boothAResolved, false);
  assert.equal(visibleBoothId, 'booth-b-fresh');
});

test('Dirty draft preservation across live updates and chapter/user purge isolation', () => {
  const tracker = new Stage4NoticeTracker();
  tracker.setContext(STAGE4_TEST_IDS.userPreparer, STAGE4_TEST_IDS.chapterId);
  memoryDraftStore.purgeAll();

  const formKey = `booth:${STAGE4_TEST_IDS.boothId}`;
  memoryDraftStore.saveDraft({
    userId: STAGE4_TEST_IDS.userPreparer,
    chapterId: STAGE4_TEST_IDS.chapterId,
    formKey,
    label: 'Main Booth Setup',
    baseVersion: 1,
    payloadJson: JSON.stringify({ name: 'Local Unsaved Booth Edit' }),
    pendingActionKey: null,
  });

  // Incoming live update bumps material_version from 1 -> 2
  const incomingNotice = validStage4Envelope('stage4.booth.changed.v1', 'booth', {
    resource_version: 2,
    material_version: 2,
  });
  const evalResult = tracker.evaluate(incomingNotice, STAGE4_TEST_IDS.chapterId, STAGE4_TEST_IDS.userPreparer);
  assert.equal(evalResult.accepted, true);
  if (evalResult.accepted) {
    assert.ok(evalResult.domains.includes('booths'));
    assert.equal(
      detectStage4DirtyMaterialConflict(
        memoryDraftStore.getDraft(STAGE4_TEST_IDS.userPreparer, STAGE4_TEST_IDS.chapterId, formKey)?.baseVersion ?? 0,
        evalResult.notice.material_version ?? 0,
      ),
      true,
    );
  }

  // Dirty draft remains preserved locally across live projection resync (not overwritten)
  const preserved = memoryDraftStore.getDraft(
    STAGE4_TEST_IDS.userPreparer,
    STAGE4_TEST_IDS.chapterId,
    formKey,
  );
  assert.ok(preserved);
  assert.equal(preserved.baseVersion, 1);
  assert.equal(preserved.payloadJson, JSON.stringify({ name: 'Local Unsaved Booth Edit' }));

  // Isolated per chapter, and purgeUser removes all buffered drafts cleanly
  assert.equal(
    memoryDraftStore.listForUserChapter(STAGE4_TEST_IDS.userPreparer, STAGE4_TEST_IDS.otherChapterId).length,
    0,
  );
  memoryDraftStore.purgeUser(STAGE4_TEST_IDS.userPreparer);
  assert.equal(
    memoryDraftStore.getDraft(STAGE4_TEST_IDS.userPreparer, STAGE4_TEST_IDS.chapterId, formKey),
    null,
  );
});

test('HTTP 403 independence_required and 422 invalid_input RFC 6901 field pointers parse into ContractApiError', async () => {
  const originalFetch = globalThis.fetch;
  registerStage4PreviewAdapter(null);
  try {
    let scenario: 'independence' | 'validation' = 'independence';
    globalThis.fetch = (async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url.endsWith('/api/v1/auth/csrf')) {
        return new Response(null, { status: 204 });
      }
      if (scenario === 'independence') {
        return new Response(
          JSON.stringify({
            error: {
              code: 'independence_required',
              message: 'Preparer or affected custodian cannot independently approve or co-approve this ADJ.',
              fields: [
                {
                  pointer: '/slot',
                  code: 'independence_required',
                  message: 'Independent officer required for independent_co_approver slot.',
                },
              ],
            },
            request_id: 'req-403-indep',
          }),
          { status: 403, headers: { 'Content-Type': 'application/json' } },
        );
      }
      return new Response(
        JSON.stringify({
          error: {
            code: 'invalid_input',
            message: 'Submitted manual OR sale payload failed contract validation.',
            fields: [
              {
                pointer: '/channel_transaction_reference',
                code: 'duplicate_gcash_reference',
                message: 'This GCash transaction reference was already used on another verified OR.',
              },
              {
                pointer: '/lines/0/claimed_quantity',
                code: 'exceeds_remaining_claimable',
                message: 'Claimed quantity exceeds remaining claimable quantity.',
              },
            ],
          },
          request_id: 'req-422-fields',
        }),
        { status: 422, headers: { 'Content-Type': 'application/json' } },
      );
    }) as typeof globalThis.fetch;

    await assert.rejects(
      approveAdj(STAGE4_TEST_IDS.chapterId, STAGE4_TEST_IDS.adjId, {
        expected_version: 1,
        slot: 'independent_co_approver',
        reason: 'Self approval attempt',
      }),
      (err: unknown) => {
        assert.ok(err instanceof ContractApiError);
        assert.equal(err.status, 403);
        assert.equal(err.code, 'independence_required');
        assert.equal(err.requestId, 'req-403-indep');
        assert.equal(err.fields[0]?.pointer, '/slot');
        return true;
      },
    );

    scenario = 'validation';
    await assert.rejects(
      recordBoothManualSale(STAGE4_TEST_IDS.chapterId, STAGE4_TEST_IDS.boothId, {
        expected_booth_version: 1,
        manual_or_book_id: STAGE4_TEST_IDS.manualBookId,
        manual_or_number: 1001,
        channel: 'gcash',
        amount_paid_php: '150.00',
        sold_at: '2026-12-06T12:05:00Z',
        payer_label: 'Walk-in',
        payment_account_id: STAGE4_TEST_IDS.paymentAccountGcashId,
        channel_transaction_reference: 'DUP-GCASH-999',
        lines: [{ variant_id: STAGE4_TEST_IDS.variantWholeId, quantity: '1' }],
      }),
      (err: unknown) => {
        assert.ok(err instanceof ContractApiError);
        assert.equal(err.status, 422);
        assert.equal(err.code, 'invalid_input');
        assert.equal(err.requestId, 'req-422-fields');
        assert.deepEqual(
          err.fields.map((f) => f.pointer),
          ['/channel_transaction_reference', '/lines/0/claimed_quantity'],
        );
        return true;
      },
    );
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test('Consequential writes held on WebSocket disconnect and reconnect hints buffer & drain once synced', () => {
  for (const state of ['disconnected', 'connecting', 'stale_reconnect', 'denied'] as const) {
    assert.equal(isStage4WriteHeld(state), true, `${state} should hold writes`);
    assert.ok(stage4WriteHoldReason(state));
  }
  assert.equal(isStage4WriteHeld('connected'), false);
  assert.equal(stage4WriteHoldReason('connected'), null);

  const tracker = new Stage4NoticeTracker();
  tracker.setContext(STAGE4_TEST_IDS.userPreparer, STAGE4_TEST_IDS.chapterId);

  const n1 = parseStage4RealtimeEnvelope(
    validStage4Envelope('stage4.booth-sale.changed.v1', 'booth_sale', {
      event_id: '11111111-1111-4111-8111-111111111181',
      resource_id: STAGE4_TEST_IDS.liveSaleId,
    }),
  );
  const n2 = parseStage4RealtimeEnvelope(
    validStage4Envelope('stage4.adj.changed.v1', 'adj', {
      event_id: '11111111-1111-4111-8111-111111111182',
      resource_id: STAGE4_TEST_IDS.adjId,
    }),
  );
  assert.ok(n1 && n2);
  tracker.bufferReconnectHint(n1);
  tracker.bufferReconnectHint(n2);

  const drained = tracker.drainReconnectHints();
  assert.ok(drained.includes('booth_sales'));
  assert.ok(drained.includes('adjs'));
  assert.deepEqual(tracker.drainReconnectHints(), []);
});

test('PR #59 blocker regressions: return derivation, GOV-06 slot sync, 9 blockers, BTH-06 fields, multi-line ADJ, independent remittance', () => {
  // 1. booth_remittances.independent_verify permitted when booth_remittances.manage is absent
  const verifierAccess: ChapterAccessSnapshot = {
    chapter_id: STAGE4_TEST_IDS.chapterId,
    user_id: STAGE4_TEST_IDS.userCoApprover,
    authority_version: 1,
    setup_version: 1,
    checked_at: '2026-12-06T12:00:00Z',
    actions: [
      {
        action: 'booth_remittances.manage',
        state: 'duty_denied',
        required_duties: ['finance'],
        blockers: [],
      },
      {
        action: 'booth_remittances.independent_verify',
        state: 'allowed',
        required_duties: ['independent_reviewer'],
        blockers: [],
      },
    ],
  };
  assert.equal(isActionPermitted(verifierAccess, 'booth_remittances.manage'), false);
  assert.equal(
    isActionPermitted(verifierAccess, 'booth_remittances.manage') ||
      isActionPermitted(verifierAccess, 'booth_remittances.independent_verify'),
    true,
  );

  // 2. prepareBoothReturn derivation refuses empty variant_id and derives lines from BoothCount
  const booth: Booth = {
    id: STAGE4_TEST_IDS.boothId,
    chapter_id: STAGE4_TEST_IDS.chapterId,
    reference: 'BTH-001',
    status: 'closing_in_progress',
    version: 3,
    material_version: 2,
    prepared_by: STAGE4_TEST_IDS.userPreparer,
    setup: {
      event_id: STAGE4_TEST_IDS.eventId,
      name: 'Main Booth',
      location_id: STAGE4_TEST_IDS.locationId,
      opens_at: '2026-12-06T00:00:00Z',
      closes_at: '2026-12-06T10:00:00Z',
      custodian_id: STAGE4_TEST_IDS.userCustodian,
      cashier_id: STAGE4_TEST_IDS.userCashier,
      prices: [],
      authorized_float_php: '1000.00',
      remittance_due_at: '2026-12-06T11:00:00Z',
    },
    operational_approval: null,
    financial_approval: null,
  };
  const countLines: BoothCountLine[] = [
    {
      id: 'line-a',
      variant_id: STAGE4_TEST_IDS.variantWholeId,
      usable_quantity: '15',
      damaged_quantity: '1',
      unexplained_quantity: '0',
      condition: 'Good',
      expected_quantity: '16',
      damage_adj_id: null,
      variance_adj_id: null,
    },
  ];
  const closingCount: BoothCount = {
    id: STAGE4_TEST_IDS.closingCountId,
    booth_id: booth.id,
    version: 1,
    material_version: 1,
    counted_at: '2026-12-06T09:00:00Z',
    recorded_by: STAGE4_TEST_IDS.userCoApprover,
    lines: countLines,
    evidence: makeStage4EvidenceBinding(),
    snapshot: {
      target: { purpose: 'booth_count_sheet', record_id: booth.id },
      material_version: 1,
      sha256: 'c'.repeat(64),
    },
    evidence_confirmation_id: STAGE4_TEST_IDS.evidenceId,
  };
  const lots: Stage4StockLotSummary[] = [
    {
      id: STAGE4_TEST_IDS.lotId,
      variant_id: STAGE4_TEST_IDS.variantWholeId,
      location_id: STAGE4_TEST_IDS.locationId,
      custody: 'booth',
      condition: 'usable',
      basis_segment_id: STAGE4_TEST_IDS.basisSegmentId,
      available_quantity: '15',
    },
  ];
  lots.push({ ...lots[0], id: 'second-lot' }, { ...lots[0], id: 'unavailable-lot' });
  const basis = STAGE4_TEST_IDS.basisSegmentId;
  const allocs = deriveReturnAllocationsFromCount({
    count: closingCount,
    returns: [],
    stockLots: lots,
    lotEligibilityById: {
      [lots[0].id]: {
        stock_lot_id: lots[0].id,
        free_intervals: [
          { basis_segment_id: basis, offset_quantity: '3', quantity: '4' },
          { basis_segment_id: basis, offset_quantity: '10', quantity: '2' },
        ],
      },
      'second-lot': {
        stock_lot_id: 'second-lot',
        free_intervals: [{ basis_segment_id: basis, offset_quantity: '0', quantity: '12' }],
      },
      'unavailable-lot': { stock_lot_id: 'unavailable-lot', free_intervals: [] },
    },
  });
  assert.deepEqual(allocs.map(({ offsetQuantity, quantity }) => [offsetQuantity, quantity]), [
    ['3', '4'], ['10', '2'], ['0', '9'],
  ]);
  const builtReturn = buildPrepareBoothReturnPayload({
    booth,
    selectedCount: closingCount,
    stockroomReceiverId: STAGE4_TEST_IDS.userCustodian,
    returns: [],
    allocations: allocs,
  });
  assert.equal(builtReturn.ok, true);
  if (builtReturn.ok) {
    assert.deepEqual(builtReturn.payload.lines.map(({ quantity }) => quantity), ['6', '9']);
    assert.deepEqual(builtReturn.payload.lines[0]?.ranges.map(({ offset_quantity }) => offset_quantity), ['3', '10']);
    assert.equal(builtReturn.payload.lines[0]?.variant_id, STAGE4_TEST_IDS.variantWholeId);
    assert.equal(builtReturn.payload.lines[0]?.lot_id, STAGE4_TEST_IDS.lotId);
    assert.equal(builtReturn.payload.lines[0]?.ranges[0]?.basis_segment_id, STAGE4_TEST_IDS.basisSegmentId);
  }
  const missingVariantGuard = buildPrepareBoothReturnPayload({
    booth,
    selectedCount: closingCount,
    stockroomReceiverId: STAGE4_TEST_IDS.userCustodian,
    returns: [],
    allocations: [{ ...allocs[0], variantId: '' }],
  });
  assert.equal(missingVariantGuard.ok, false);

  // 3. GOV-06 slot sync prevents ordinary_claim submission on variance/damage ADJ
  const varianceRoute = {
    required_slots: ['chapter_head', 'finance'] as const,
    slot_authority: [],
    approvals: [],
    remaining_slots: ['chapter_head', 'finance'] as const,
    requires_independent_co_approver: false,
    blockers: [],
    eligible_slots_for_actor: ['finance'] as const,
  };
  assert.equal(
    pickDefaultApprovalSlot({
      required_slots: [...varianceRoute.required_slots],
      slot_authority: [],
      approvals: [],
      remaining_slots: [...varianceRoute.remaining_slots],
      requires_independent_co_approver: false,
      blockers: [],
      eligible_slots_for_actor: [...varianceRoute.eligible_slots_for_actor],
    }),
    'finance',
  );
  assert.equal(
    pickEffectiveApprovalSlot(
      {
        required_slots: [...varianceRoute.required_slots],
        slot_authority: [],
        approvals: [],
        remaining_slots: [...varianceRoute.remaining_slots],
        requires_independent_co_approver: false,
        blockers: [],
        eligible_slots_for_actor: [],
      },
      'ordinary_claim',
    ),
    'chapter_head',
  );

  // 4. All 9 BoothClosureBlockerCode values route to concrete UI targets (zero silent no-ops)
  const variantsSet = new Set([STAGE4_TEST_IDS.variantWholeId]);
  assert.deepEqual(
    resolveClosureBlockerTarget({ code: 'unresolved_damage_adj', resource_id: 'a1', message: '' }, variantsSet),
    { kind: 'adj', adjId: 'a1' },
  );
  assert.deepEqual(
    resolveClosureBlockerTarget({ code: 'unresolved_count_variance_adj', resource_id: 'a2', message: '' }, variantsSet),
    { kind: 'adj', adjId: 'a2' },
  );
  assert.deepEqual(
    resolveClosureBlockerTarget({ code: 'manual_or_unreconciled', resource_id: 'b1', message: '' }, variantsSet),
    { kind: 'tab', tab: 'booth_pos_manual', posSection: 'manual_or' },
  );
  assert.deepEqual(
    resolveClosureBlockerTarget({ code: 'manual_or_missing_numbers', resource_id: 'b1', message: '' }, variantsSet),
    { kind: 'tab', tab: 'booth_pos_manual', posSection: 'manual_or' },
  );
  assert.deepEqual(
    resolveClosureBlockerTarget({ code: 'float_unreconciled', resource_id: 'b1', message: '' }, variantsSet),
    { kind: 'tab', tab: 'booth_setup_checkout', boothSection: 'float' },
  );
  assert.deepEqual(
    resolveClosureBlockerTarget({ code: 'remaining_custody', resource_id: STAGE4_TEST_IDS.variantWholeId, message: '' }, variantsSet),
    { kind: 'closeout_panel', panel: 'return', variantId: STAGE4_TEST_IDS.variantWholeId },
  );
  assert.deepEqual(
    resolveClosureBlockerTarget({ code: 'cash_unreconciled', resource_id: 'b1', message: '' }, variantsSet),
    { kind: 'closeout_panel', panel: 'remittance_cash' },
  );
  assert.deepEqual(
    resolveClosureBlockerTarget({ code: 'gcash_unreconciled', resource_id: 'b1', message: '' }, variantsSet),
    { kind: 'closeout_panel', panel: 'remittance_gcash' },
  );
  assert.deepEqual(
    resolveClosureBlockerTarget({ code: 'independent_review_missing', resource_id: 'b1', message: '' }, variantsSet),
    { kind: 'closeout_panel', panel: 'closeout_review' },
  );

  // 5. All 13 BTH-06 reconciliation fields are surfaced uniformly
  assert.equal(BTH06_RECONCILIATION_METRICS.length, 13);
  for (const requiredKey of [
    'float_issued_php',
    'prior_verified_float_returns_php',
    'verified_cash_sales_php',
    'executed_booth_cash_refunds_php',
    'prior_verified_sales_remittances_php',
    'actual_counted_cash_php',
    'cash_difference_php',
  ] as const) {
    assert.ok(BTH06_RECONCILIATION_METRICS.some((m) => m.key === requiredKey), `Missing BTH-06 metric ${requiredKey}`);
  }

  // 6. Multi-line ADJ claims, inspections, and recounts preserve independent per-line quantities
  const claimDrafts = deriveInitialClaimLineDrafts({
    source_track: 'track2',
    booth_id: booth.id,
    booth_sale_id: STAGE4_TEST_IDS.liveSaleId,
    receipt_reference: 'BOR-001',
    customer_dr_reference: null,
    buyer_id: null,
    buyer_label: null,
    sold_or_handed_over_at: '2026-12-06T03:00:00Z',
    claim_deadline_at: '2026-12-13T03:00:00Z',
    lines: [
      {
        source_line_id: 'src-line-1',
        variant_id: STAGE4_TEST_IDS.variantWholeId,
        variant_code: 'TEE-M',
        variant_label: 'Shirt Medium',
        quantity_scale: 0,
        original_actual_quantity: '5',
        remaining_claimable_quantity: '3',
      },
      {
        source_line_id: 'src-line-2',
        variant_id: STAGE4_TEST_IDS.variantKgId,
        variant_code: 'TEE-L',
        variant_label: 'Shirt Large',
        quantity_scale: 0,
        original_actual_quantity: '4',
        remaining_claimable_quantity: '2',
      },
    ],
  });
  assert.equal(claimDrafts['src-line-1']?.quantity, '3');
  assert.equal(claimDrafts['src-line-2']?.quantity, '2');

  const multiLineClaimAdj = {
    id: STAGE4_TEST_IDS.adjId,
    adj_kind: 'claim_defective_replacement',
    lines: [
      { source_line_id: 'src-line-1', claimed_quantity: '3' },
      { source_line_id: 'src-line-2', claimed_quantity: '1' },
    ],
    inspection: null,
  } as unknown as Adj;
  const insp = deriveInitialInspectionDrafts(multiLineClaimAdj);
  assert.equal(insp['src-line-1']?.defective_quantity, '3');
  assert.equal(insp['src-line-2']?.defective_quantity, '1');

  const multiLineVarAdj = {
    id: STAGE4_TEST_IDS.adjId,
    adj_kind: 'booth_count_variance',
    lines: [
      { source_line_id: 'var-1', variant_id: STAGE4_TEST_IDS.variantWholeId, stock_lot_id: null, expected_quantity: '10', counted_quantity: '8' },
      { source_line_id: 'var-2', variant_id: STAGE4_TEST_IDS.variantKgId, stock_lot_id: null, expected_quantity: '5', counted_quantity: '4' },
    ],
    recount: null,
  } as unknown as Adj;
  const recount = deriveInitialRecountDrafts(multiLineVarAdj);
  assert.equal(recount['var-1'], '8');
  assert.equal(recount['var-2'], '4');
});
