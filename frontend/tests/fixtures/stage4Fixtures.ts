import { ContractApiError } from '../../src/api/client.ts';
import type { Stage4FinanceReport, Stage4PreviewAdapter, Stage4PreviewRequest } from '../../src/api/stage4Client.ts';
import type {
  Adj,
  AdjClaimSourceCandidate,
  AdjOperationReceipt,
  Booth,
  BoothCandidate,
  BoothCheckout,
  BoothCount,
  BoothEligibleStockItem,
  BoothFloatMovement,
  BoothManualOrBook,
  BoothOperationReceipt,
  BoothRemittance,
  BoothRemittanceListResult,
  BoothReturn,
  BoothSale,
  BoothsReport,
  BoundEvidenceRecord,
  ChapterEventCandidate,
  ControlReportStage4Response,
  FinanceOperationReceipt,
  FinancialResolution,
  FinancialResolutionObligationCandidate,
  OfficerCandidate,
  ProcurementOperationReceipt,
  Stage4InternalRfRecord,
  SupplierFollowup,
} from '../../src/api/stage4Types.ts';
import type { OfficerAlert, Stage2EvidenceByteBinding, Stage2EvidenceSnapshot } from '../../src/api/stage2Types.ts';
import type { PaymentAccountCandidate } from '../../src/api/stage3Types.ts';

export const STAGE4_TEST_IDS = {
  chapterId: '11111111-1111-4111-8111-111111111111',
  otherChapterId: '22222222-2222-4222-8222-222222222222',
  userPreparer: '33333333-3333-4333-8333-333333333331',
  userChapterHead: '33333333-3333-4333-8333-333333333332',
  userFinance: '33333333-3333-4333-8333-333333333333',
  userCustodian: '33333333-3333-4333-8333-333333333334',
  userCashier: '33333333-3333-4333-8333-333333333335',
  userCoApprover: '33333333-3333-4333-8333-333333333336',
  eventId: '44444444-4444-4444-8444-444444444401',
  locationId: '44444444-4444-4444-8444-444444444402',
  boothId: '55555555-5555-4555-8555-555555555501',
  rfId: '55555555-5555-4555-8555-555555555502',
  checkoutId: '55555555-5555-4555-8555-555555555503',
  liveSaleId: '66666666-6666-4666-8666-666666666601',
  manualSaleId: '66666666-6666-4666-8666-666666666602',
  manualBookId: '66666666-6666-4666-8666-666666666603',
  closingCountId: '77777777-7777-4777-8777-777777777701',
  returnId: '77777777-7777-4777-8777-777777777702',
  remittanceId: '77777777-7777-4777-8777-777777777703',
  adjId: '88888888-8888-4888-8888-888888888801',
  resolutionId: '99999999-9999-4999-8999-999999999901',
  followupId: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaa01',
  obligationId: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbb01',
  soId: 'cccccccc-cccc-4ccc-8ccc-cccccccccc01',
  variantWholeId: 'dddddddd-dddd-4ddd-8ddd-dddddddddd01',
  variantKgId: 'dddddddd-dddd-4ddd-8ddd-dddddddddd02',
  unitId: 'dddddddd-dddd-4ddd-8ddd-dddddddddd03',
  lotId: 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeee01',
  basisSegmentId: 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeee02',
  paymentAccountCashId: 'f1111111-1111-4111-8111-111111111101',
  paymentAccountGcashId: 'f1111111-1111-4111-8111-111111111102',
  evidenceId: 'f2222222-2222-4222-8222-222222222201',
  evidenceVersionId: 'f2222222-2222-4222-8222-222222222202',
  attachmentId: 'f2222222-2222-4222-8222-222222222203',
  opCheckoutPostId: 'f3333333-3333-4333-8333-333333333301',
  opAdjApproveId: 'f3333333-3333-4333-8333-333333333302',
  opFinExecId: 'f3333333-3333-4333-8333-333333333303',
  opProcResolveId: 'f3333333-3333-4333-8333-333333333304',
  actionKeyCheckoutPost: 'f4444444-4444-4444-8444-444444444401',
  actionKeyAdjApprove: 'f4444444-4444-4444-8444-444444444402',
  actionKeyFinExec: 'f4444444-4444-4444-8444-444444444403',
  actionKeyProcResolve: 'f4444444-4444-4444-8444-444444444404',
  actionKeyMissing: 'f4444444-4444-4444-8444-444444444499',
} as const;

export function makeStage4EvidenceBinding(shaSeed = 'a'): Stage2EvidenceByteBinding {
  return {
    evidence_id: STAGE4_TEST_IDS.evidenceId,
    version_id: STAGE4_TEST_IDS.evidenceVersionId,
    attachments: [
      {
        attachment_id: STAGE4_TEST_IDS.attachmentId,
        sha256: shaSeed.repeat(64),
      },
    ],
  };
}

export function makeStage4BoundEvidenceRecord(
  purpose: 'adj_claim_evidence' | 'adj_replacement_acknowledgment' = 'adj_claim_evidence',
  recordId: string = STAGE4_TEST_IDS.adjId,
  shaSeed = 'a',
): BoundEvidenceRecord {
  return {
    snapshot: {
      target: { purpose, record_id: recordId },
      material_version: 1,
      sha256: 'c'.repeat(64),
    },
    bytes: makeStage4EvidenceBinding(shaSeed),
  };
}

export function createStage4FixtureAdapter(): {
  adapter: Stage4PreviewAdapter;
  recordedRequests: Stage4PreviewRequest[];
  getBooth: () => Booth;
  getAdj: () => Adj;
  getResolution: () => FinancialResolution;
  getFollowup: () => SupplierFollowup;
} {
  const recordedRequests: Stage4PreviewRequest[] = [];
  let staleBoothPageOnce = true;
  let countRecorded = false;
  let returnPosted = false;
  let remittanceVerified = false;
  let closeoutReviewed = false;
  let usedPaymentRefs = new Set<string>(['GCASH-DUP-001']);

  let booth: Booth = {
    id: STAGE4_TEST_IDS.boothId,
    chapter_id: STAGE4_TEST_IDS.chapterId,
    reference: 'BTH-2026-0001',
    status: 'draft',
    version: 1,
    material_version: 1,
    prepared_by: STAGE4_TEST_IDS.userPreparer,
    setup: {
      event_id: STAGE4_TEST_IDS.eventId,
      name: 'YSP Caravan Pop-up Booth',
      location_id: STAGE4_TEST_IDS.locationId,
      opens_at: '2026-12-06T01:00:00.000000Z',
      closes_at: '2026-12-06T10:00:00.000000Z',
      custodian_id: STAGE4_TEST_IDS.userCustodian,
      cashier_id: STAGE4_TEST_IDS.userCashier,
      prices: [
        {
          variant_id: STAGE4_TEST_IDS.variantWholeId,
          price_php: '250.00',
          source: 'catalogue_price',
          approval_reference: null,
        },
        {
          variant_id: STAGE4_TEST_IDS.variantKgId,
          price_php: '120.00',
          source: 'event_override',
          approval_reference: 'PRES-2026-OV-1',
        },
      ],
      authorized_float_php: '1500.00',
      remittance_due_at: '2026-12-06T12:00:00.000000Z',
    },
    operational_approval: null,
    financial_approval: null,
  };

  const makeSnapshot = (
    purpose: 'booth_checkout_acknowledgment' | 'booth_return_acknowledgment' | 'adj_replacement_acknowledgment',
    recordId: string,
    matVer: number,
  ): Stage2EvidenceSnapshot => ({
    target: { purpose, record_id: recordId },
    material_version: matVer,
    sha256: 'c'.repeat(64),
  });

  let checkout: BoothCheckout = {
    id: STAGE4_TEST_IDS.checkoutId,
    version: 1,
    material_version: 1,
    status: 'prepared',
    material: {
      chapter_id: STAGE4_TEST_IDS.chapterId,
      booth_id: STAGE4_TEST_IDS.boothId,
      event_id: STAGE4_TEST_IDS.eventId,
      checkout_id: STAGE4_TEST_IDS.checkoutId,
      rf_id: STAGE4_TEST_IDS.rfId,
      reference: 'BCO-2026-0001',
      custodian_id: STAGE4_TEST_IDS.userCustodian,
      lines: [
        {
          reservation_id: '55555555-5555-4555-8555-555555555511',
          rf_line_id: '55555555-5555-4555-8555-555555555512',
          lot_id: STAGE4_TEST_IDS.lotId,
          variant_id: STAGE4_TEST_IDS.variantWholeId,
          unit_id: STAGE4_TEST_IDS.unitId,
          reservation_material_version: 1,
          ranges: [
            {
              stock_lot_id: STAGE4_TEST_IDS.lotId,
              basis_segment_id: STAGE4_TEST_IDS.basisSegmentId,
              offset_quantity: '0',
              quantity: '10',
            },
          ],
          actual_quantity: '10',
          price_php: '250.00',
        },
      ],
    },
    snapshot: makeSnapshot('booth_checkout_acknowledgment', STAGE4_TEST_IDS.checkoutId, 1),
    acknowledgment: null,
    posted_at: null,
  };

  const eligibleStock: BoothEligibleStockItem[] = [
    {
      variant_id: STAGE4_TEST_IDS.variantWholeId,
      sku: 'TEE-M-BLK',
      name: 'YSP Caravan Tee (M)',
      quantity_scale: 0,
      eligible_quantity: '10',
      event_unit_price_php: '250.00',
    },
    {
      variant_id: STAGE4_TEST_IDS.variantKgId,
      sku: 'RICE-KG',
      name: 'Fair-Trade Rice (kg)',
      quantity_scale: 3,
      eligible_quantity: '5.500',
      event_unit_price_php: '120.00',
    },
  ];

  const paymentAccounts: PaymentAccountCandidate[] = [
    {
      payment_account_id: STAGE4_TEST_IDS.paymentAccountCashId,
      chapter_id: STAGE4_TEST_IDS.chapterId,
      policy_id: 'f1111111-1111-4111-8111-111111111110',
      policy_version: 1,
      channel: 'cash',
      account_code: 'CASH-BOOTH-01',
      label: 'Chapter Cashbox',
      treasury_or_account_holder: 'YSP Manila Treasury',
      masked_account_number: null,
      active: true,
    },
    {
      payment_account_id: STAGE4_TEST_IDS.paymentAccountGcashId,
      chapter_id: STAGE4_TEST_IDS.chapterId,
      policy_id: 'f1111111-1111-4111-8111-111111111110',
      policy_version: 1,
      channel: 'gcash',
      account_code: 'GCASH-OFF-01',
      label: 'Official YSP GCash',
      treasury_or_account_holder: 'YSP Treasury',
      masked_account_number: '****4321',
      active: true,
    },
  ];

  let manualBook: BoothManualOrBook = {
    id: STAGE4_TEST_IDS.manualBookId,
    booth_id: STAGE4_TEST_IDS.boothId,
    version: 1,
    material_version: 1,
    series_prefix: 'OR-BTH-',
    start_number: 1001,
    end_number: 1050,
    issued_to_user_id: STAGE4_TEST_IDS.userCashier,
    allocated_by: STAGE4_TEST_IDS.userFinance,
    allocated_at: '2026-12-06T00:45:00.000000Z',
    used_numbers: [],
    voided_receipts: [],
    reconciliation: null,
    missing_numbers: [],
    resolved_exceptions: [],
  };

  const sales: BoothSale[] = [];
  const floatMovements: BoothFloatMovement[] = [];
  const counts: BoothCount[] = [];

  let boothReturn: BoothReturn = {
    id: STAGE4_TEST_IDS.returnId,
    booth_id: STAGE4_TEST_IDS.boothId,
    version: 1,
    material_version: 1,
    status: 'prepared',
    material: {
      chapter_id: STAGE4_TEST_IDS.chapterId,
      booth_id: STAGE4_TEST_IDS.boothId,
      event_id: STAGE4_TEST_IDS.eventId,
      return_id: STAGE4_TEST_IDS.returnId,
      count_id: STAGE4_TEST_IDS.closingCountId,
      reference: 'BRET-2026-0001',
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
    },
    snapshot: makeSnapshot('booth_return_acknowledgment', STAGE4_TEST_IDS.returnId, 1),
    acknowledgment: null,
    posted_at: null,
  };

  let adj: Adj = {
    id: STAGE4_TEST_IDS.adjId,
    reference_number: 'ADJ-2026-0001',
    status: 'pending_inspection',
    version: 1,
    material_version: 1,
    prepared_by: {
      user_id: STAGE4_TEST_IDS.userPreparer,
      display_name: 'Preparer',
    },
    affected_custodian_user_ids: [STAGE4_TEST_IDS.userCustodian],
    approval_route: {
      required_slots: ['ordinary_claim'],
      slot_authority: [
        {
          slot: 'ordinary_claim',
          allowed_duties: ['CHAPTER_HEAD', 'FINANCE'],
          approved_alternate_permitted: false,
        },
      ],
      approvals: [],
      remaining_slots: ['ordinary_claim'],
      requires_independent_co_approver: false,
      blockers: ['inspection_required'],
      eligible_slots_for_actor: ['ordinary_claim'],
    },
    movement_ids: [],
    followups: {
      replacement_pending: true,
      quarantine_pending: false,
      financial_pending: false,
      supplier_pending: false,
    },
    posted_at: null,
    updated_at: '2026-12-06T08:00:00.000000Z',
    latest_reason: null,
    quarantine_dispositions: [],
    adj_kind: 'claim_even_exchange',
    source: {
      source_track: 'track2',
      booth_id: STAGE4_TEST_IDS.boothId,
      booth_sale_id: STAGE4_TEST_IDS.liveSaleId,
    },
    reason: 'Defective shirt size swap requested',
    lines: [
      {
        source_line_id: '66666666-6666-4666-8666-666666666611',
        claimed_quantity: '1',
      },
    ],
    claim_evidence: makeStage4EvidenceBinding('b'),
    inspection: null,
    buyer_balance_due_php: '0.00',
    refundable_php: '0.00',
    financial_resolution_id: null,
    replacement_entitlement: [
      {
        source_line_id: '66666666-6666-4666-8666-666666666611',
        variant_id: STAGE4_TEST_IDS.variantWholeId,
        quantity: '1',
        unit_value_php: '250.00',
      },
    ],
    replacement_handover: null,
  };

  let resolution: FinancialResolution = {
    id: STAGE4_TEST_IDS.resolutionId,
    chapter_id: STAGE4_TEST_IDS.chapterId,
    version: 1,
    material_version: 1,
    source_kind: 'adj',
    adj_id: STAGE4_TEST_IDS.adjId,
    obligation_id: null,
    so_id: null,
    booth_id: STAGE4_TEST_IDS.boothId,
    resolution_mode: 'refund_disbursement',
    amount_php: '250.00',
    reason: 'Approved claim refund via booth cashbox',
    status: 'pending_finance_approval',
    prepared_by: STAGE4_TEST_IDS.userPreparer,
    updated_at: '2026-12-06T09:00:00.000000Z',
    approved_by: null,
    approved_at: null,
    rejection_reason: null,
    executed_by: null,
    executed_at: null,
    refund: null,
    credit: null,
    payment: null,
  };

  let followup: SupplierFollowup = {
    id: STAGE4_TEST_IDS.followupId,
    chapter_id: STAGE4_TEST_IDS.chapterId,
    version: 1,
    material_version: 1,
    kind: 'defective_return_claim',
    status: 'open',
    adj_id: STAGE4_TEST_IDS.adjId,
    quarantine_lot_id: STAGE4_TEST_IDS.lotId,
    obligation_id: null,
    repf_id: null,
    po_id: null,
    reason: 'Batch stitching defect claim to supplier',
    prepared_by: STAGE4_TEST_IDS.userPreparer,
    updated_at: '2026-12-06T09:00:00.000000Z',
    last_contact: null,
    resolution: null,
  };

  const boothOpReceipt: BoothOperationReceipt<BoothCheckout> = {
    operation_id: STAGE4_TEST_IDS.opCheckoutPostId,
    chapter_id: STAGE4_TEST_IDS.chapterId,
    actor_id: STAGE4_TEST_IDS.userCustodian,
    operation_name: 'postBoothCheckout',
    action_key: STAGE4_TEST_IDS.actionKeyCheckoutPost,
    resource_kind: 'booth_checkout',
    resource_id: STAGE4_TEST_IDS.checkoutId,
    committed_version: 3,
    committed_material_version: 1,
    status_code: 200,
    committed_at: '2026-12-06T01:30:00.000000Z',
    outcome: 'committed',
    result: checkout,
  };

  const adjOpReceipt: AdjOperationReceipt = {
    operation_id: STAGE4_TEST_IDS.opAdjApproveId,
    chapter_id: STAGE4_TEST_IDS.chapterId,
    actor_id: STAGE4_TEST_IDS.userChapterHead,
    operation_name: 'approveAdj',
    action_key: STAGE4_TEST_IDS.actionKeyAdjApprove,
    resource_kind: 'adj',
    resource_id: STAGE4_TEST_IDS.adjId,
    committed_version: 3,
    committed_material_version: 1,
    status_code: 200,
    committed_at: '2026-12-06T08:30:00.000000Z',
    outcome: 'committed',
    result: adj,
  };

  const finOpReceipt: FinanceOperationReceipt = {
    operation_id: STAGE4_TEST_IDS.opFinExecId,
    chapter_id: STAGE4_TEST_IDS.chapterId,
    actor_id: STAGE4_TEST_IDS.userFinance,
    operation_name: 'executeFinancialResolution',
    action_key: STAGE4_TEST_IDS.actionKeyFinExec,
    resource_kind: 'financial_resolution',
    resource_id: STAGE4_TEST_IDS.resolutionId,
    committed_version: 3,
    committed_material_version: 1,
    status_code: 200,
    committed_at: '2026-12-06T09:15:00.000000Z',
    outcome: 'committed',
    result: resolution,
  };

  const procOpReceipt: ProcurementOperationReceipt = {
    operation_id: STAGE4_TEST_IDS.opProcResolveId,
    chapter_id: STAGE4_TEST_IDS.chapterId,
    actor_id: STAGE4_TEST_IDS.userFinance,
    operation_name: 'resolveSupplierFollowup',
    action_key: STAGE4_TEST_IDS.actionKeyProcResolve,
    resource_kind: 'supplier_followup',
    resource_id: STAGE4_TEST_IDS.followupId,
    committed_version: 3,
    committed_material_version: 1,
    status_code: 200,
    committed_at: '2026-12-06T10:00:00.000000Z',
    outcome: 'committed',
    result: followup,
  };

  const adapter: Stage4PreviewAdapter = {
    isEnabled: () => true,
    async handleText(fullPath) {
      if (fullPath.includes('/reports/booths/print')) {
        return '<!doctype html><html><body><h1>Booths Report HTML</h1></body></html>';
      }
      if (fullPath.includes('/reports/finance/print')) {
        return '<!doctype html><html><body><h1>Stage 4 Finance Report HTML</h1></body></html>';
      }
      if (fullPath.includes('/reports/control/print')) {
        return '<!doctype html><html><body><h1>Stage 4 Control Report HTML</h1></body></html>';
      }
      if (fullPath.includes('/print')) {
        return '<!doctype html><html><body><h1>Printable Record HTML</h1></body></html>';
      }
      throw new Error(`Unhandled Stage 4 preview text route: ${fullPath}`);
    },
    async handleJson<T>(req: Stage4PreviewRequest): Promise<T | null> {
      recordedRequests.push(req);
      const url = new URL(req.path, 'http://localhost');
      const pathname = url.pathname.replace(`/api/v1/chapters/${STAGE4_TEST_IDS.chapterId}`, '');

      // Booth pagination + snapshot_stale retry simulation
      if (req.method === 'GET' && pathname === '/booths') {
        const cursor = url.searchParams.get('cursor');
        if (!cursor) {
          if (staleBoothPageOnce) {
            return {
              data: [booth],
              page: { next_cursor: 'page-2', snapshot_version: 1 },
            } as T;
          }
          return {
            data: [booth],
            page: { next_cursor: null, snapshot_version: 2 },
          } as T;
        }
        if (cursor === 'page-2' && staleBoothPageOnce) {
          staleBoothPageOnce = false;
          throw new ContractApiError(409, 'snapshot_stale', 'Snapshot updated mid-pagination');
        }
        return { data: [], page: { next_cursor: null, snapshot_version: 2 } } as T;
      }

      if (req.method === 'GET' && pathname === '/candidates/events') {
        const ev: ChapterEventCandidate = {
          event_id: STAGE4_TEST_IDS.eventId,
          chapter_id: STAGE4_TEST_IDS.chapterId,
          code: 'EVT-CARAVAN-26',
          name: 'YSP Caravan 2026',
          status: 'active',
          starts_at: '2026-12-06T00:00:00.000000Z',
          ends_at: '2026-12-06T12:00:00.000000Z',
        };
        return { data: [ev], page: { next_cursor: null, snapshot_version: 1 } } as T;
      }

      if (req.method === 'GET' && pathname === '/candidates/officers') {
        const off: OfficerCandidate = {
          user_id: STAGE4_TEST_IDS.userCustodian,
          public_id: 'YSP-OFF-004',
          display_name: 'Custodian Officer',
          duties: ['BOOTH_CUSTODIAN', 'BOOTH_CASHIER'],
          unit_ids: [],
          has_chapter_wide_scope: true,
        };
        return { data: [off], page: { next_cursor: null, snapshot_version: 1 } } as T;
      }

      if (req.method === 'GET' && pathname === '/internal-rfs') {
        const rfRow: Stage4InternalRfRecord = {
          id: STAGE4_TEST_IDS.rfId,
          reference: 'IRF-2026-0001',
          status: 'approved',
          fulfillment: 'open',
          version: 1,
          material_version: 1,
          progress_version: 1,
          purpose: 'booth_checkout',
          requesting_unit_id: null,
          event_id: STAGE4_TEST_IDS.eventId,
          booth_id: STAGE4_TEST_IDS.boothId,
          needed_at: '2026-12-06T00:30:00.000000Z',
          justification: 'Booth opening stock',
          lines: [
            {
              id: '55555555-5555-4555-8555-555555555512',
              variant_id: STAGE4_TEST_IDS.variantWholeId,
              unit_id: STAGE4_TEST_IDS.unitId,
              requested_quantity: '10',
            },
          ],
        };
        return { data: [rfRow], page: { next_cursor: null, snapshot_version: 1 } } as T;
      }

      if (req.method === 'POST' && pathname === '/internal-rfs') {
        const body = req.body as Record<string, unknown>;
        const rfCreated: Stage4InternalRfRecord = {
          id: STAGE4_TEST_IDS.rfId,
          reference: 'IRF-2026-0001',
          status: 'draft',
          fulfillment: 'open',
          version: 1,
          material_version: 1,
          progress_version: 1,
          purpose: String(body.purpose ?? 'internal_use'),
          requesting_unit_id: (body.requesting_unit_id as string | null) ?? null,
          event_id: (body.event_id as string | null) ?? null,
          booth_id: (body.booth_id as string | undefined) ?? null,
          needed_at: (body.needed_at as string | null) ?? null,
          justification: (body.justification as string | null) ?? null,
          lines: [],
        };
        return { data: rfCreated, replayed: false } as T;
      }

      if (req.method === 'PUT' && pathname === `/internal-rfs/${STAGE4_TEST_IDS.rfId}`) {
        const body = req.body as Record<string, unknown>;
        const rfUpdated: Stage4InternalRfRecord = {
          id: STAGE4_TEST_IDS.rfId,
          reference: 'IRF-2026-0001',
          status: 'draft',
          fulfillment: 'open',
          version: 2,
          material_version: 2,
          progress_version: 1,
          purpose: String(body.purpose ?? 'booth_checkout'),
          requesting_unit_id: (body.requesting_unit_id as string | null) ?? null,
          event_id: (body.event_id as string | null) ?? null,
          booth_id: (body.booth_id as string | undefined) ?? null,
          needed_at: (body.needed_at as string | null) ?? null,
          justification: (body.justification as string | null) ?? null,
          lines: [],
        };
        return { data: rfUpdated, replayed: false } as T;
      }

      if (req.method === 'GET' && pathname === '/candidates/booths') {
        const cand: BoothCandidate = {
          id: booth.id,
          event_id: booth.setup.event_id,
          name: booth.setup.name,
          reference: booth.reference,
          status: booth.status,
          version: booth.version,
          eligible_for: ['rf', 'checkout', 'trading'],
        };
        return { data: [cand], page: { next_cursor: null, snapshot_version: 1 } } as T;
      }

      if (req.method === 'GET' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}`) {
        return { data: booth } as T;
      }

      if (req.method === 'POST' && pathname === '/booths') {
        return { data: booth, replayed: false } as T;
      }

      if (req.method === 'PUT' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}`) {
        const body = req.body as { expected_version: number; setup: Booth['setup'] };
        booth = {
          ...booth,
          version: body.expected_version + 1,
          material_version: booth.material_version + 1,
          setup: body.setup,
        };
        return { data: booth, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/submit`) {
        booth = { ...booth, version: booth.version + 1, status: 'pending_approval' };
        return { data: booth, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/approve-operational`) {
        booth = {
          ...booth,
          version: booth.version + 1,
          status: booth.financial_approval ? 'approved' : 'operational_approved',
          operational_approval: {
            actor_id: STAGE4_TEST_IDS.userChapterHead,
            approved_at: '2026-12-06T00:30:00.000000Z',
            material_version: booth.material_version,
          },
        };
        return { data: booth, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/approve-financial`) {
        booth = {
          ...booth,
          version: booth.version + 1,
          status: booth.operational_approval ? 'approved' : 'financial_approved',
          financial_approval: {
            actor_id: STAGE4_TEST_IDS.userFinance,
            approved_at: '2026-12-06T00:35:00.000000Z',
            material_version: booth.material_version,
          },
        };
        return { data: booth, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/checkouts`) {
        booth = { ...booth, version: booth.version + 1 };
        return { data: checkout, replayed: false } as T;
      }

      if (
        req.method === 'POST' &&
        pathname === `/booths/${STAGE4_TEST_IDS.boothId}/checkouts/${STAGE4_TEST_IDS.checkoutId}/acknowledgments`
      ) {
        checkout = {
          ...checkout,
          version: checkout.version + 1,
          status: 'acknowledgment_matched',
          acknowledgment: {
            acknowledgment_id: 'f5555555-5555-4555-8555-555555555501',
            matched_by: STAGE4_TEST_IDS.userPreparer,
            matched_at: '2026-12-06T01:15:00.000000Z',
            recipient_id: STAGE4_TEST_IDS.userCustodian,
            acknowledged_at: '2026-12-06T01:15:00.000000Z',
            snapshot: checkout.snapshot,
            bytes: makeStage4EvidenceBinding(),
          },
        };
        return { data: checkout, replayed: false } as T;
      }

      if (
        req.method === 'POST' &&
        pathname === `/booths/${STAGE4_TEST_IDS.boothId}/checkouts/${STAGE4_TEST_IDS.checkoutId}/post`
      ) {
        checkout = {
          ...checkout,
          version: checkout.version + 1,
          status: 'posted',
          posted_at: '2026-12-06T01:30:00.000000Z',
        };
        booth = { ...booth, version: booth.version + 1, status: 'trading' };
        return { data: checkout, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/float-movements`) {
        const body = req.body as { direction: 'issue' | 'return'; amount_php: string; transferred_at: string };
        const fm: BoothFloatMovement = {
          id: '55555555-5555-4555-8555-555555555599',
          booth_id: booth.id,
          event_id: booth.setup.event_id,
          version: 1,
          material_version: null,
          direction: body.direction,
          amount_php: body.amount_php,
          transferred_at: body.transferred_at,
          verified_by: STAGE4_TEST_IDS.userFinance,
          float_outstanding_php: body.direction === 'issue' ? body.amount_php : '0.00',
          revenue_recognized_php: '0.00',
        };
        floatMovements.push(fm);
        return { data: fm, replayed: false } as T;
      }

      if (req.method === 'GET' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/eligible-stock`) {
        return { data: eligibleStock, page: { next_cursor: null, snapshot_version: 1 } } as T;
      }

      if (req.method === 'GET' && pathname === '/candidates/payment-accounts') {
        return { data: paymentAccounts, page: { next_cursor: null, snapshot_version: 1 } } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/sales`) {
        const body = req.body as {
          payment: {
            channel: 'cash' | 'gcash';
            amount_php: string;
            channel_transaction_reference: string | null;
          };
          lines: Array<{ variant_id: string; quantity: string }>;
        };
        if (body.payment.channel_transaction_reference) {
          if (usedPaymentRefs.has(body.payment.channel_transaction_reference)) {
            throw new ContractApiError(
              409,
              'duplicate_payment_reference',
              'Transaction reference was already used for this official account.',
              {
                extra: {
                  error: {
                    code: 'duplicate_payment_reference',
                    message: 'Transaction reference was already used for this official account.',
                  },
                  current: booth,
                },
              },
            );
          }
          usedPaymentRefs.add(body.payment.channel_transaction_reference);
        }
        if (Number(body.lines[0]?.quantity ?? 0) > 10) {
          throw new ContractApiError(
            409,
            'insufficient_booth_stock',
            'Requested booth sale quantity exceeds checked-out custody.',
            {
              extra: {
                error: {
                  code: 'insufficient_booth_stock',
                  message: 'Requested booth sale quantity exceeds checked-out custody.',
                },
                current: booth,
              },
            },
          );
        }
        const sale: BoothSale = {
          id: STAGE4_TEST_IDS.liveSaleId,
          booth_id: booth.id,
          event_id: booth.setup.event_id,
          version: 1,
          material_version: 1,
          entry_mode: 'live',
          recorded_by: STAGE4_TEST_IDS.userCashier,
          entered_at: '2026-12-06T03:00:00.000000Z',
          original_sold_at: '2026-12-06T03:00:00.000000Z',
          receipt_reference: 'BSL-2026-0001',
          electronic_or_issued: true,
          independent_reconciliation_required: true,
          manual_or_book_id: null,
          manual_or_number: null,
          evidence: null,
          payment: {
            verified: true,
            channel: body.payment.channel,
            amount_php: body.payment.amount_php,
            payer_name: 'Walk-in Buyer',
            received_at: '2026-12-06T03:00:00.000000Z',
            payment_account_id: STAGE4_TEST_IDS.paymentAccountGcashId,
            channel_transaction_reference: body.payment.channel_transaction_reference,
            verified_by: STAGE4_TEST_IDS.userCashier,
            verified_at: '2026-12-06T03:00:00.000000Z',
            verification_evidence: null,
          },
          lines: [
            {
              variant_id: STAGE4_TEST_IDS.variantWholeId,
              quantity: '2',
              quantity_scale: 0,
              unit_price_php: '250.00',
              line_total_php: '500.00',
            },
          ],
          total_php: '500.00',
        };
        sales.push(sale);
        return { data: sale, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/manual-or-books`) {
        return { data: manualBook, replayed: false } as T;
      }

      if (
        req.method === 'POST' &&
        pathname === `/booths/${STAGE4_TEST_IDS.boothId}/manual-or-books/${STAGE4_TEST_IDS.manualBookId}/void-receipt`
      ) {
        const body = req.body as { manual_or_number: number; reason: string; evidence: Stage2EvidenceByteBinding };
        manualBook = {
          ...manualBook,
          version: manualBook.version + 1,
          voided_receipts: [
            ...manualBook.voided_receipts,
            {
              manual_or_number: body.manual_or_number,
              reason: body.reason,
              evidence: body.evidence,
              voided_by: STAGE4_TEST_IDS.userFinance,
              voided_at: '2026-12-06T04:15:00.000000Z',
            },
          ],
        };
        return { data: manualBook, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/manual-sales`) {
        const body = req.body as { manual_or_number: number; payment: { amount_php: string } };
        manualBook = { ...manualBook, used_numbers: [...manualBook.used_numbers, body.manual_or_number] };
        const manualSale: BoothSale = {
          id: STAGE4_TEST_IDS.manualSaleId,
          booth_id: booth.id,
          event_id: booth.setup.event_id,
          version: 1,
          material_version: 1,
          entry_mode: 'manual_outage',
          recorded_by: STAGE4_TEST_IDS.userCashier,
          entered_at: '2026-12-06T05:00:00.000000Z',
          original_sold_at: '2026-12-06T04:00:00.000000Z',
          receipt_reference: 'OR-BTH-1002',
          electronic_or_issued: false,
          independent_reconciliation_required: true,
          manual_or_book_id: manualBook.id,
          manual_or_number: body.manual_or_number,
          evidence: makeStage4EvidenceBinding('d'),
          payment: {
            verified: true,
            channel: 'cash',
            amount_php: body.payment.amount_php,
            payer_name: 'Walk-in Buyer',
            received_at: '2026-12-06T04:00:00.000000Z',
            payment_account_id: null,
            channel_transaction_reference: null,
            verified_by: STAGE4_TEST_IDS.userFinance,
            verified_at: '2026-12-06T05:00:00.000000Z',
            verification_evidence: makeStage4EvidenceBinding('e'),
          },
          lines: [
            {
              variant_id: STAGE4_TEST_IDS.variantWholeId,
              quantity: '1',
              quantity_scale: 0,
              unit_price_php: '250.00',
              line_total_php: '250.00',
            },
          ],
          total_php: body.payment.amount_php,
        };
        sales.push(manualSale);
        return { data: manualSale, replayed: false } as T;
      }

      if (
        req.method === 'POST' &&
        pathname === `/booths/${STAGE4_TEST_IDS.boothId}/manual-or-books/${STAGE4_TEST_IDS.manualBookId}/reconcile`
      ) {
        manualBook = {
          ...manualBook,
          version: manualBook.version + 1,
          reconciliation: {
            tail: { first_unused_number: 1003, all_used: false },
            reconciled_by: STAGE4_TEST_IDS.userFinance,
            reconciled_at: '2026-12-06T10:30:00.000000Z',
          },
        };
        return { data: manualBook, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/counts`) {
        countRecorded = true;
        const bc: BoothCount = {
          id: STAGE4_TEST_IDS.closingCountId,
          booth_id: booth.id,
          version: 1,
          material_version: 1,
          counted_at: '2026-12-06T10:15:00.000000Z',
          recorded_by: STAGE4_TEST_IDS.userPreparer,
          lines: [
            {
              variant_id: STAGE4_TEST_IDS.variantWholeId,
              usable_quantity: '7',
              damaged_quantity: '0',
              unexplained_quantity: '0',
              condition: 'Clean',
              expected_quantity: '7',
              damage_adj_id: null,
              variance_adj_id: null,
            },
          ],
          evidence: makeStage4EvidenceBinding(),
          snapshot: makeSnapshot('booth_return_acknowledgment', STAGE4_TEST_IDS.closingCountId, 1),
          evidence_confirmation_id: 'f5555555-5555-4555-8555-555555555502',
        };
        counts.push(bc);
        return { data: bc, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/returns`) {
        return { data: boothReturn, replayed: false } as T;
      }

      if (
        req.method === 'POST' &&
        pathname === `/booths/${STAGE4_TEST_IDS.boothId}/returns/${STAGE4_TEST_IDS.returnId}/acknowledgments`
      ) {
        boothReturn = {
          ...boothReturn,
          version: boothReturn.version + 1,
          status: 'acknowledgment_matched',
          acknowledgment: {
            acknowledgment_id: 'f5555555-5555-4555-8555-555555555503',
            matched_by: STAGE4_TEST_IDS.userPreparer,
            matched_at: '2026-12-06T10:25:00.000000Z',
            recipient_id: STAGE4_TEST_IDS.userPreparer,
            acknowledged_at: '2026-12-06T10:25:00.000000Z',
            snapshot: boothReturn.snapshot,
            bytes: makeStage4EvidenceBinding(),
          },
        };
        return { data: boothReturn, replayed: false } as T;
      }

      if (
        req.method === 'POST' &&
        pathname === `/booths/${STAGE4_TEST_IDS.boothId}/returns/${STAGE4_TEST_IDS.returnId}/post`
      ) {
        returnPosted = true;
        boothReturn = {
          ...boothReturn,
          version: boothReturn.version + 1,
          status: 'posted',
          posted_at: '2026-12-06T10:30:00.000000Z',
        };
        return { data: boothReturn, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/remittances`) {
        remittanceVerified = true;
        const body = req.body as { channel: 'cash' | 'gcash'; amount_php: string; transfer_reference: string; verified_at: string };
        const rem: BoothRemittance = {
          id: STAGE4_TEST_IDS.remittanceId,
          booth_id: booth.id,
          version: 1,
          material_version: 1,
          channel: body.channel,
          amount_php: body.amount_php,
          transfer_reference: body.transfer_reference,
          verified_at: body.verified_at,
          evidence: makeStage4EvidenceBinding(),
          verified_by: STAGE4_TEST_IDS.userFinance,
          snapshot: makeSnapshot('booth_return_acknowledgment', STAGE4_TEST_IDS.remittanceId, 1),
          evidence_confirmation_id: 'f5555555-5555-4555-8555-555555555504',
        };
        return { data: rem, replayed: false } as T;
      }

      if (req.method === 'GET' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/remittances`) {
        const res: BoothRemittanceListResult = {
          data: [],
          reconciliation: {
            float_issued_php: '1500.00',
            verified_cash_sales_php: '250.00',
            executed_booth_cash_refunds_php: '0.00',
            prior_verified_sales_remittances_php: remittanceVerified ? '250.00' : '0.00',
            prior_verified_float_returns_php: remittanceVerified ? '1500.00' : '0.00',
            float_still_due_php: remittanceVerified ? '0.00' : '1500.00',
            sales_cash_still_due_php: remittanceVerified ? '0.00' : '250.00',
            actual_counted_cash_php: '1750.00',
            gcash_expected_total_php: '500.00',
            gcash_verified_total_php: '500.00',
            expected_cash_due_php: remittanceVerified ? '0.00' : '1750.00',
            cash_difference_php: '0.00',
            gcash_difference_php: '0.00',
          },
          page: { next_cursor: null, snapshot_version: 1 },
        };
        return res as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/closeout-review`) {
        closeoutReviewed = true;
        return {
          data: {
            id: '55555555-5555-4555-8555-555555555588',
            booth_id: booth.id,
            version: 1,
            reviewed_by: STAGE4_TEST_IDS.userFinance,
            reviewed_at: '2026-12-06T11:00:00.000000Z',
            notes: 'Verified zero balance',
          },
          replayed: false,
        } as T;
      }

      if (req.method === 'POST' && pathname === `/booths/${STAGE4_TEST_IDS.boothId}/close`) {
        if (!countRecorded || !returnPosted || !remittanceVerified || !closeoutReviewed) {
          throw new ContractApiError(409, 'booth_closure_blocked', 'Booth close-out prerequisites remain incomplete.', {
            extra: {
              error: {
                code: 'booth_closure_blocked',
                message: 'Booth close-out prerequisites remain incomplete.',
              },
              current: booth,
              closure_blockers: [
                {
                  code: 'cash_unreconciled',
                  resource_id: booth.id,
                  message: 'Booth cash reconciliation or independent review remains incomplete.',
                },
              ],
            },
          });
        }
        booth = { ...booth, version: booth.version + 1, status: 'closed' };
        return { data: booth, replayed: false } as T;
      }

      if (req.method === 'GET' && pathname === '/candidates/claim-sources') {
        const cand: AdjClaimSourceCandidate = {
          source_track: 'track2',
          booth_id: booth.id,
          booth_sale_id: STAGE4_TEST_IDS.liveSaleId,
          receipt_reference: 'BSL-2026-0001',
          customer_dr_reference: null,
          buyer_id: null,
          buyer_label: 'Walk-in Buyer',
          sold_or_handed_over_at: '2026-12-06T03:00:00.000000Z',
          claim_deadline_at: '2026-12-13T03:00:00.000000Z',
          lines: [
            {
              source_line_id: '66666666-6666-4666-8666-666666666611',
              variant_id: STAGE4_TEST_IDS.variantWholeId,
              variant_code: 'TEE-M-BLK',
              variant_label: 'YSP Caravan Tee (M)',
              quantity_scale: 0,
              original_actual_quantity: '2',
              remaining_claimable_quantity: '2',
            },
          ],
        };
        return { data: [cand], page: { next_cursor: null, snapshot_version: 1 } } as T;
      }

      if (req.method === 'POST' && pathname === '/adjs') {
        return { data: adj, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/adjs/${STAGE4_TEST_IDS.adjId}/inspection`) {
        if (adj.adj_kind.startsWith('claim_') && 'inspection' in adj) {
          adj = {
            ...adj,
            version: adj.version + 1,
            status: 'pending_approval',
            inspection: {
              actor: {
                user_id: STAGE4_TEST_IDS.userChapterHead,
                display_name: 'Chapter Head',
              },
              material_version: adj.material_version,
              recorded_at: '2026-12-06T08:15:00.000000Z',
              lines: [
                {
                  source_line_id: '66666666-6666-4666-8666-666666666611',
                  resalable_quantity: '0',
                  unsalable_nondefective_quantity: '0',
                  defective_quantity: '1',
                },
              ],
              evidence: makeStage4BoundEvidenceRecord('adj_replacement_acknowledgment', adj.id, 'c'),
            },
            approval_route: {
              ...adj.approval_route,
              blockers: [],
            },
          };
        }
        return { data: adj, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/adjs/${STAGE4_TEST_IDS.adjId}/approvals`) {
        adj = {
          ...adj,
          version: adj.version + 1,
          status: 'approved',
          approval_route: {
            ...adj.approval_route,
            approvals: [
              {
                slot: 'ordinary_claim',
                actor: {
                  user_id: STAGE4_TEST_IDS.userChapterHead,
                  display_name: 'Chapter Head',
                },
                duty: 'CHAPTER_HEAD',
                material_version: adj.material_version,
                reason: 'Inspection confirmed',
                approved_at: '2026-12-06T08:30:00.000000Z',
                alternate_authorization_id: null,
              },
            ],
            remaining_slots: [],
          },
        };
        return { data: adj, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/adjs/${STAGE4_TEST_IDS.adjId}/post`) {
        adj = { ...adj, version: adj.version + 1, status: 'posted_pending_followup', posted_at: '2026-12-06T08:40:00.000000Z' };
        return { data: adj, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/adjs/${STAGE4_TEST_IDS.adjId}/replacement-handover/prepare`) {
        if ('replacement_handover' in adj) {
          adj = {
            ...adj,
            version: adj.version + 1,
            replacement_handover: {
              id: '88888888-8888-4888-8888-888888888899',
              status: 'prepared',
              material: {
                adj_id: adj.id,
                adj_reference: adj.reference_number ?? 'ADJ-2026-0001',
                recipient_id: STAGE4_TEST_IDS.userCashier,
                adj_material_version: adj.material_version,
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
              },
              snapshot: makeSnapshot('adj_replacement_acknowledgment', adj.id, adj.material_version),
              acknowledgment: null,
              mode: null,
              posted_at: null,
              movement_ids: [],
            },
          };
        }
        return { data: adj, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/adjs/${STAGE4_TEST_IDS.adjId}/replacement-handover/acknowledgments`) {
        if ('replacement_handover' in adj && adj.replacement_handover) {
          adj = {
            ...adj,
            version: adj.version + 1,
            replacement_handover: {
              ...adj.replacement_handover,
              status: 'matched',
              mode: 'canvas_signature',
              acknowledgment: {
                acknowledgment_id: 'f5555555-5555-4555-8555-555555555506',
                matched_by: STAGE4_TEST_IDS.userPreparer,
                matched_at: '2026-12-06T08:45:00.000000Z',
                recipient_id: STAGE4_TEST_IDS.userCashier,
                acknowledged_at: '2026-12-06T08:45:00.000000Z',
                snapshot: adj.replacement_handover.snapshot,
                bytes: makeStage4EvidenceBinding(),
              },
            },
          };
        }
        return { data: adj, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/adjs/${STAGE4_TEST_IDS.adjId}/replacement-handover/post`) {
        if ('replacement_handover' in adj && adj.replacement_handover) {
          adj = {
            ...adj,
            version: adj.version + 1,
            followups: { ...adj.followups, replacement_pending: false },
            replacement_handover: {
              ...adj.replacement_handover,
              status: 'posted',
              posted_at: '2026-12-06T08:50:00.000000Z',
              movement_ids: ['88888888-8888-4888-8888-888888888877'],
            },
          };
        }
        return { data: adj, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/adjs/${STAGE4_TEST_IDS.adjId}/quarantine-dispositions`) {
        adj = {
          ...adj,
          version: adj.version + 1,
          status: 'resolved',
          quarantine_dispositions: [
            {
              id: '88888888-8888-4888-8888-888888888866',
              stock_lot_id: STAGE4_TEST_IDS.lotId,
              quantity: '1',
              disposition: 'returned_to_supplier',
              reason: 'Returned defective batch',
              evidence: makeStage4BoundEvidenceRecord('adj_replacement_acknowledgment', adj.id, 'd'),
              authorized_by: {
                user_id: STAGE4_TEST_IDS.userChapterHead,
                display_name: 'Chapter Head',
              },
              authorized_at: '2026-12-06T08:55:00.000000Z',
              movement_id: '88888888-8888-4888-8888-888888888855',
            },
          ],
        };
        return { data: adj, replayed: false } as T;
      }

      if (req.method === 'GET' && pathname === '/candidates/financial-obligations') {
        const obl: FinancialResolutionObligationCandidate = {
          obligation_id: STAGE4_TEST_IDS.obligationId,
          chapter_id: STAGE4_TEST_IDS.chapterId,
          so_id: STAGE4_TEST_IDS.soId,
          so_line_id: null,
          status: 'pending_stage4_resolution',
          kind: 'funded_so_cancellation',
          amount_php: '500.00',
          or_ids: [],
          repf_id: null,
          po_id: null,
          linked_demand_canceled: true,
          blocks_so_closure: true,
          read_only_in_stage3: true,
          reason: 'Backorder canceled with funded deposit',
          created_at: '2026-12-06T01:00:00.000000Z',
          so_reference: 'SO-2026-0001',
          buyer_label: 'Maria Santos',
        };
        return { data: [obl], page: { next_cursor: null, snapshot_version: 1 } } as T;
      }

      if (req.method === 'POST' && pathname === '/financial-resolutions') {
        return { data: resolution, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/financial-resolutions/${STAGE4_TEST_IDS.resolutionId}/approve`) {
        resolution = {
          ...resolution,
          version: resolution.version + 1,
          status: 'approved_pending_execution',
          approved_by: STAGE4_TEST_IDS.userFinance,
          approved_at: '2026-12-06T09:05:00.000000Z',
        };
        return { data: resolution, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/financial-resolutions/${STAGE4_TEST_IDS.resolutionId}/execute`) {
        resolution = {
          ...resolution,
          version: resolution.version + 1,
          status: 'executed',
          executed_by: STAGE4_TEST_IDS.userFinance,
          executed_at: '2026-12-06T09:15:00.000000Z',
          refund: {
            material: {
              resolution_id: resolution.id,
              amount_php: resolution.amount_php,
              disbursement_source: 'booth_cash',
              disbursement_channel: 'cash',
              booth_id: STAGE4_TEST_IDS.boothId,
              disbursed_at: '2026-12-06T09:15:00.000000Z',
            },
            refund_reference: 'RFND-2026-0001',
            refund_execution_proof: makeStage4EvidenceBinding('f'),
          },
        };
        return { data: resolution, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/financial-resolutions/${STAGE4_TEST_IDS.resolutionId}/collect-additional-payment`) {
        resolution = {
          ...resolution,
          version: resolution.version + 1,
          status: 'executed',
          payment: {
            payment_id: '99999999-9999-4999-8999-999999999999',
            official_receipt_id: '99999999-9999-4999-8999-999999999998',
            official_receipt_reference: 'OR-EXCH-0001',
          },
        };
        return { data: resolution, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === '/supplier-followups') {
        return { data: followup, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/supplier-followups/${STAGE4_TEST_IDS.followupId}/contact`) {
        followup = {
          ...followup,
          version: followup.version + 1,
          status: 'supplier_contacted',
          updated_at: '2026-12-06T09:30:00.000000Z',
          last_contact: '2026-12-06T09:30:00.000000Z',
        };
        return { data: followup, replayed: false } as T;
      }

      if (req.method === 'POST' && pathname === `/supplier-followups/${STAGE4_TEST_IDS.followupId}/resolve`) {
        followup = {
          ...followup,
          version: followup.version + 1,
          status: 'resolved',
          updated_at: '2026-12-06T10:00:00.000000Z',
          resolution: {
            material: {
              followup_id: followup.id,
              kind: followup.kind,
              adj_id: followup.adj_id,
              quarantine_lot_id: followup.quarantine_lot_id,
              obligation_id: followup.obligation_id,
              repf_id: followup.repf_id,
              po_id: followup.po_id,
              disposition: 'supplier_replacement_received',
              rm_id: null,
              reason: 'Replacement shirts delivered to stockroom',
            },
            supplier_followup_evidence: makeStage4EvidenceBinding('2'),
            resolved_by: STAGE4_TEST_IDS.userFinance,
            resolved_at: '2026-12-06T10:00:00.000000Z',
          },
        };
        return { data: followup, replayed: false } as T;
      }

      if (req.method === 'GET' && pathname === '/alerts') {
        const alerts: OfficerAlert[] = [
          {
            alert_key: 'booth_remittance_discrepancy:1',
            alert_type: 'booth_remittance_discrepancy',
            severity: 'critical',
            record_kind: 'booth',
            record_id: booth.id,
            record_reference: booth.reference,
            responsible_duty: 'FINANCE',
            summary: 'Float + verified cash due exceeds remitted total.',
            target_route_hint: 'booth_closeout_adj',
            detected_at: '2026-12-06T12:00:00.000000Z',
          },
          {
            alert_key: 'adj_pending_approval:1',
            alert_type: 'adj_pending_approval',
            severity: 'warning',
            record_kind: 'adj',
            record_id: adj.id,
            record_reference: adj.reference_number,
            responsible_duty: 'CHAPTER_HEAD',
            summary: 'Independent sign-off slot open.',
            target_route_hint: 'booth_closeout_adj',
            detected_at: '2026-12-06T08:30:00.000000Z',
          },
        ];
        return {
          data: alerts,
          observed_at: '2026-12-06T12:00:00.000000Z',
          persisted_ack_supported: false,
          page: { next_cursor: null, snapshot_version: 1 },
          caller_matched_duties: ['CHAPTER_HEAD', 'FINANCE'],
        } as T;
      }

      if (req.method === 'GET' && pathname === '/reports/booths') {
        const rep: BoothsReport = {
          chapter_id: STAGE4_TEST_IDS.chapterId,
          date_from: '2026-12-01',
          date_to: '2026-12-07',
          generated_at: '2026-12-06T11:30:00.000000Z',
          currency: 'PHP',
          business_timezone: 'Asia/Manila',
          booths: [
            {
              booth_id: booth.id,
              event_id: booth.setup.event_id,
              status: booth.status,
              checkouts: [{ id: checkout.id, posted_at: '2026-12-06T01:30:00.000000Z', lines: checkout.material.lines }],
              sales: [],
              sales_totals: { live_sales_php: '500.00', manual_sales_php: '250.00', gross_sales_php: '750.00' },
              manual_or_books: [],
              verified_returns: [],
              open_damage_or_variance_adj_ids: [],
              float_movements: [],
              verified_remittances: [],
              closure_ready: true,
              closure_blockers: [],
              cash_reconciliation: null,
            },
          ],
          stock_units: [{ variant_id: STAGE4_TEST_IDS.variantWholeId, unit: 'pc' }],
        };
        return rep as T;
      }

      if (req.method === 'GET' && pathname === '/reports/finance') {
        const baseFin: Stage4FinanceReport = {
          chapter_id: STAGE4_TEST_IDS.chapterId,
          date_from: '2026-12-01',
          date_to: '2026-12-07',
          generated_at: '2026-12-06T11:30:00.000000Z',
          currency: 'PHP',
          booth_reconciliation_deferred_to_stage4: false,
          orders: [],
          collections_by_channel: [],
          collections_by_payment_account: [],
          business_timezone: 'Asia/Manila',
          booth_sales_totals: { live_sales_php: '500.00', manual_sales_php: '250.00', gross_sales_php: '750.00' },
          booth_executed_refunds_php: '250.00',
          booth_verified_cash_remittances_php: '1750.00',
          booth_verified_gcash_remittances_php: '500.00',
          financial_resolutions: [],
          financial_obligations: [],
        };
        return baseFin as T;
      }

      if (req.method === 'GET' && pathname === '/reports/control') {
        const ctrl: ControlReportStage4Response = {
          metadata: {
            report_kind: 'control',
            chapter_id: STAGE4_TEST_IDS.chapterId,
            chapter_name: 'Manila South',
            currency_code: 'PHP',
            currency_label: 'Philippine Peso',
            generated_at: '2026-12-06T11:30:00.000000Z',
            filters: {
              date_from: '2026-12-01',
              date_to: '2026-12-07',
              item_id: null,
              variant_id: null,
              location_id: null,
              status: 'all',
            },
          },
          donation_restrictions: [],
          restriction_resolutions: [],
          overdue_exceptions: [],
          audit_history: [],
          totals: { adjs_count: 1 },
          page: { next_cursor: null, snapshot_version: 1 },
          business_timezone: 'Asia/Manila',
          adjs: [
            {
              id: adj.id,
              adj_kind: adj.adj_kind,
              reference_number: adj.reference_number,
              status: adj.status,
              reason: adj.reason,
              prepared_by: adj.prepared_by,
              affected_custodian_user_ids: adj.affected_custodian_user_ids,
              material_version: adj.material_version,
              approval_route: adj.approval_route,
              posted_at: adj.posted_at,
              updated_at: adj.updated_at,
              quarantine_dispositions: adj.quarantine_dispositions,
            },
          ],
          gov06_approvals: [],
          physical_counts: [],
          supplier_followups: [],
          stock_units: [{ variant_id: STAGE4_TEST_IDS.variantWholeId, unit: 'pc' }],
          ipc_count_history: [],
        };
        return ctrl as T;
      }

      // Operation recovery routes
      if (req.method === 'GET' && pathname === '/booth-operations/by-key') {
        const actionKey = url.searchParams.get('action_key');
        if (actionKey === STAGE4_TEST_IDS.actionKeyCheckoutPost) {
          return { data: boothOpReceipt } as T;
        }
        throw new ContractApiError(404, 'operation_not_found', 'Operation not found');
      }

      if (req.method === 'GET' && pathname === `/booth-operations/${STAGE4_TEST_IDS.opCheckoutPostId}`) {
        return { data: boothOpReceipt } as T;
      }

      if (req.method === 'GET' && pathname === '/adj-operations/by-key') {
        const actionKey = url.searchParams.get('action_key');
        if (actionKey === STAGE4_TEST_IDS.actionKeyAdjApprove) {
          return { data: adjOpReceipt } as T;
        }
        throw new ContractApiError(404, 'operation_not_found', 'Operation not found');
      }

      if (req.method === 'GET' && pathname === '/finance-operations/by-key') {
        const actionKey = url.searchParams.get('action_key');
        if (actionKey === STAGE4_TEST_IDS.actionKeyFinExec) {
          return { data: finOpReceipt } as T;
        }
        throw new ContractApiError(404, 'operation_not_found', 'Operation not found');
      }

      if (req.method === 'GET' && pathname === '/procurement-operations/by-key') {
        const actionKey = url.searchParams.get('action_key');
        if (actionKey === STAGE4_TEST_IDS.actionKeyProcResolve) {
          return { data: procOpReceipt } as T;
        }
        throw new ContractApiError(404, 'operation_not_found', 'Operation not found');
      }

      throw new Error(`Unhandled Stage 4 preview fixture route: ${req.method} ${req.path}`);
    },
  };

  return {
    adapter,
    recordedRequests,
    getBooth: () => booth,
    getAdj: () => adj,
    getResolution: () => resolution,
    getFollowup: () => followup,
  };
}
