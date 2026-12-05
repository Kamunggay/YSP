import { ContractApiError } from '../../src/api/client.ts';
import type { Stage3PreviewAdapter, Stage3PreviewRequest } from '../../src/api/stage3Client.ts';
import type {
  Buyer,
  BuyerCandidate,
  CustomerRelease,
  EvidenceCandidate,
  FinanceOperationReceipt,
  FinanceReport,
  Payment,
  PaymentAccountCandidate,
  SalesInvoice,
  SalesOperationReceipt,
  SalesOrder,
  SalesOrderFinancialSummary,
} from '../../src/api/stage3Types.ts';
import type { OfficerAlert } from '../../src/api/stage2Types.ts';

export const STAGE3_TEST_IDS = {
  chapterId: '11111111-1111-4111-8111-111111111111',
  otherChapterId: '22222222-2222-4222-8222-222222222222',
  userPreparer: '33333333-3333-4333-8333-333333333331',
  userReviewer: '33333333-3333-4333-8333-333333333332',
  buyerId: '44444444-4444-4444-8444-444444444441',
  soId: '55555555-5555-4555-8555-555555555551',
  soLine1Id: '55555555-5555-4555-8555-555555555511',
  soLine2Id: '55555555-5555-4555-8555-555555555512',
  reservation1Id: '66666666-6666-4666-8666-666666666661',
  siId: '77777777-7777-4777-8777-777777777771',
  paymentAccountCashId: '88888888-8888-4888-8888-888888888881',
  paymentAccountGcashId: '88888888-8888-4888-8888-888888888882',
  paymentVerifiedId: '99999999-9999-4999-8999-999999999991',
  releaseId: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1',
  evidenceId: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb1',
  evidenceVersionId: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb2',
  variantId: 'cccccccc-cccc-4ccc-8ccc-ccccccccccc1',
  unitId: 'dddddddd-dddd-4ddd-8ddd-ddddddddddd1',
  pricePolicyId: 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeee1',
} as const;

export function createStage3FixtureAdapter(): {
  adapter: Stage3PreviewAdapter;
  recordedRequests: Stage3PreviewRequest[];
  getRelease: () => CustomerRelease;
  getPayment: () => Payment;
} {
  const recordedRequests: Stage3PreviewRequest[] = [];
  let staleOnce = true;

  const buyer: Buyer = {
    id: STAGE3_TEST_IDS.buyerId,
    chapter_id: STAGE3_TEST_IDS.chapterId,
    status: 'active',
    buyer_type: 'member',
    display_name: 'Maria Santos',
    organization_name: 'YSP Manila South',
    contact_person: 'Maria Santos',
    phone: '+63 917 555 0101',
    email: 'maria@example.org',
    address: 'Manila',
    member_reference: 'MEM-2026-001',
    notes: null,
    login_account_supported: false,
    snapshot_on_downstream_records: true,
    version: 1,
    material_version: 1,
    created_by: { user_id: STAGE3_TEST_IDS.userPreparer, display_name: 'Preparer' },
    updated_by: { user_id: STAGE3_TEST_IDS.userPreparer, display_name: 'Preparer' },
    created_at: '2026-11-30T01:00:00.000000Z',
    updated_at: '2026-11-30T01:00:00.000000Z',
  };

  const buyerCandidate: BuyerCandidate = {
    buyer_id: buyer.id,
    chapter_id: buyer.chapter_id,
    buyer_type: buyer.buyer_type,
    display_name: buyer.display_name,
    organization_name: buyer.organization_name,
    contact_person: buyer.contact_person,
    phone: buyer.phone,
    email: buyer.email,
    member_reference: buyer.member_reference,
    material_version: buyer.material_version,
    login_account_supported: false,
  };

  const paymentAccounts: PaymentAccountCandidate[] = [
    {
      payment_account_id: STAGE3_TEST_IDS.paymentAccountCashId,
      chapter_id: STAGE3_TEST_IDS.chapterId,
      policy_id: 'f1111111-1111-4111-8111-111111111111',
      policy_version: 1,
      channel: 'cash',
      account_code: 'CASH-TREASURY-01',
      label: 'Chapter Treasury Cashbox',
      treasury_or_account_holder: 'YSP Manila Treasury',
      masked_account_number: null,
      active: true,
    },
    {
      payment_account_id: STAGE3_TEST_IDS.paymentAccountGcashId,
      chapter_id: STAGE3_TEST_IDS.chapterId,
      policy_id: 'f1111111-1111-4111-8111-111111111111',
      policy_version: 1,
      channel: 'gcash',
      account_code: 'GCASH-01',
      label: 'Chapter GCash Official',
      treasury_or_account_holder: 'YSP Chapter Treasurer',
      masked_account_number: '****7890',
      active: true,
    },
  ];

  const evidenceCandidate: EvidenceCandidate = {
    evidence_id: STAGE3_TEST_IDS.evidenceId,
    chapter_id: STAGE3_TEST_IDS.chapterId,
    target: { purpose: 'customer_dr_acknowledgment', record_id: STAGE3_TEST_IDS.releaseId },
    version_id: STAGE3_TEST_IDS.evidenceVersionId,
    version: 1,
    technical_state: 'ready',
    uploaded_by: STAGE3_TEST_IDS.userPreparer,
    uploaded_by_name: 'Preparer',
    uploaded_by_public_id: 'USR-1',
    uploaded_at: '2026-11-30T02:00:00.000000Z',
    replacement_reason: null,
    attachments: [
      {
        attachment_id: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbb3',
        position: 1,
        media_type: 'image/png',
        byte_length: 1024,
        sha256: 'a'.repeat(64),
      },
    ],
  };

  let salesOrder: SalesOrder = {
    id: STAGE3_TEST_IDS.soId,
    chapter_id: STAGE3_TEST_IDS.chapterId,
    so_reference: 'SO-2026-0001',
    buyer_id: buyer.id,
    buyer_snapshot: {
      buyer_id: buyer.id,
      buyer_material_version: 1,
      buyer_type: 'member',
      display_name: buyer.display_name,
      organization_name: buyer.organization_name,
      contact_person: buyer.contact_person,
      phone: buyer.phone,
      email: buyer.email,
      address: buyer.address,
      member_reference: buyer.member_reference,
      login_account_supported: false,
    },
    order_kind: 'standard',
    status: 'approved',
    version: 3,
    material_version: 2,
    pickup_deadline_at: '2026-12-05T10:00:00.000000Z',
    currency: 'PHP',
    gross_total_php: '1500.00',
    discount_total_php: '0.00',
    net_total_php: '1500.00',
    price_policy_status: 'bound_from_stage1_price',
    so_sales_policy_id: 'f2222222-2222-4222-8222-222222222222',
    so_sales_policy_version: 1,
    prepared_by: { user_id: STAGE3_TEST_IDS.userPreparer, display_name: 'Preparer' },
    reviewed_by: { user_id: STAGE3_TEST_IDS.userReviewer, display_name: 'Reviewer' },
    reviewed_at: '2026-11-30T01:30:00.000000Z',
    review_decision: 'approve',
    review_reason: 'Approved',
    canceled_by: null,
    canceled_at: null,
    cancellation_reason: null,
    acceptance_summary: null,
    lines: [
      {
        id: STAGE3_TEST_IDS.soLine1Id,
        line_number: 1,
        variant_id: STAGE3_TEST_IDS.variantId,
        unit_id: STAGE3_TEST_IDS.unitId,
        quantity_scale: 0,
        ordered_quantity: '2',
        reserved_quantity: '2',
        shortage_quantity: '0',
        accepted_backorder_quantity: '0',
        fulfilled_quantity: '0',
        canceled_quantity: '0',
        demand_state: 'reserved_paid_protected',
        approved_unit_price_php: '500.00',
        price_policy_id: STAGE3_TEST_IDS.pricePolicyId,
        price_policy_version: 1,
        discount_percent: '0.00',
        discount_reason: null,
        effective_unit_price_php: '500.00',
        line_net_php: '1000.00',
        rsv_01_expires_at: null,
        rsv_04_funding_expires_at: null,
        notes: null,
      },
      {
        id: STAGE3_TEST_IDS.soLine2Id,
        line_number: 2,
        variant_id: STAGE3_TEST_IDS.variantId,
        unit_id: STAGE3_TEST_IDS.unitId,
        quantity_scale: 3,
        ordered_quantity: '5.000',
        reserved_quantity: '0.000',
        shortage_quantity: '5.000',
        accepted_backorder_quantity: '5.000',
        fulfilled_quantity: '0.000',
        canceled_quantity: '0.000',
        demand_state: 'backorder_awaiting_deposit',
        approved_unit_price_php: '100.00',
        price_policy_id: STAGE3_TEST_IDS.pricePolicyId,
        price_policy_version: 1,
        discount_percent: '0.00',
        discount_reason: null,
        effective_unit_price_php: '100.00',
        line_net_php: '500.00',
        rsv_01_expires_at: null,
        rsv_04_funding_expires_at: '2026-12-03T08:00:00.000000Z',
        notes: null,
      },
    ],
    reservations: [
      {
        reservation_id: STAGE3_TEST_IDS.reservation1Id,
        so_id: STAGE3_TEST_IDS.soId,
        so_line_id: STAGE3_TEST_IDS.soLine1Id,
        variant_id: STAGE3_TEST_IDS.variantId,
        unit_id: STAGE3_TEST_IDS.unitId,
        quantity_scale: 0,
        status: 'reserved_paid_protected',
        quantity: '2',
        consumed_quantity: '0',
        released_quantity: '0',
        intervals: [
          {
            lot_id: 'f3333333-3333-4333-8333-333333333331',
            basis_segment_id: 'f4444444-4444-4444-8444-444444444441',
            offset_quantity: '0',
            quantity: '2',
          },
        ],
        source_lot_condition: 'usable',
        source_lot_custody: 'stockroom',
        excluded_non_saleable_lot_ids: [],
        rsv_01_expires_at: null,
        created_at: '2026-11-30T01:40:00.000000Z',
        updated_at: '2026-11-30T01:40:00.000000Z',
      },
    ],
    financial_resolution_status: 'none',
    blocks_so_closure: false,
    financial_resolution_obligations: [],
    notes: null,
    created_at: '2026-11-30T01:10:00.000000Z',
    updated_at: '2026-11-30T01:40:00.000000Z',
  };

  let payment: Payment = {
    id: STAGE3_TEST_IDS.paymentVerifiedId,
    chapter_id: STAGE3_TEST_IDS.chapterId,
    so_id: salesOrder.id,
    so_reference: 'SO-2026-0001',
    si_id: STAGE3_TEST_IDS.siId,
    buyer_snapshot: salesOrder.buyer_snapshot,
    status: 'verified',
    version: 2,
    material_version: 2,
    currency: 'PHP',
    channel: 'gcash',
    payment_account_snapshot: {
      payment_account_id: paymentAccounts[1].payment_account_id,
      policy_id: paymentAccounts[1].policy_id,
      policy_version: 1,
      channel: 'gcash',
      account_code: paymentAccounts[1].account_code,
      label: paymentAccounts[1].label,
      treasury_or_account_holder: paymentAccounts[1].treasury_or_account_holder,
      masked_account_number: paymentAccounts[1].masked_account_number,
    },
    amount_php: '1500.00',
    channel_transaction_reference: 'GCASH-DUP-12345',
    buyer_paid_at: '2026-11-30T01:45:00.000000Z',
    actual_received_at: '2026-11-30T01:46:00.000000Z',
    or_reference: 'OR-2026-0001',
    direct_finance_cash_collection: false,
    independent_reconciliation_required: false,
    grants_credit_authority: true,
    grants_funding_authority: true,
    grants_release_authority: true,
    allocated_total_php: '0.00',
    unallocated_credit_php: '1500.00',
    submission_evidence_binding: null,
    verification_evidence_binding: null,
    submitted_by: { user_id: STAGE3_TEST_IDS.userPreparer, display_name: 'Preparer' },
    submitted_at: '2026-11-30T01:45:00.000000Z',
    verified_by: { user_id: STAGE3_TEST_IDS.userReviewer, display_name: 'Reviewer' },
    verified_at: '2026-11-30T01:46:00.000000Z',
    rejected_by: null,
    rejected_at: null,
    rejection_reason: null,
    allocations: [],
    so_line_effects: [],
    notes: null,
    updated_at: '2026-11-30T01:46:00.000000Z',
  };

  let release: CustomerRelease = {
    id: STAGE3_TEST_IDS.releaseId,
    chapter_id: STAGE3_TEST_IDS.chapterId,
    so_id: salesOrder.id,
    so_reference: 'SO-2026-0001',
    dr_reference: 'DR-2026-0001',
    version: 1,
    material_version: 1,
    status: 'acknowledged',
    handover_fence: 'none',
    buyer_snapshot: salesOrder.buyer_snapshot,
    material: {
      chapter_id: STAGE3_TEST_IDS.chapterId,
      release_id: STAGE3_TEST_IDS.releaseId,
      dr_reference: 'DR-2026-0001',
      dr_reference_policy_id: 'f5555555-5555-4555-8555-555555555551',
      dr_reference_policy_version: 1,
      so_id: salesOrder.id,
      so_reference: 'SO-2026-0001',
      so_material_version: 2,
      buyer_snapshot: salesOrder.buyer_snapshot,
      issuing_officer: { user_id: STAGE3_TEST_IDS.userPreparer, display_name: 'Preparer' },
      recipient_name: 'Maria Santos',
      recipient_relationship: 'buyer_self',
      recipient_id_presented: null,
      lines: [
        {
          so_line_id: STAGE3_TEST_IDS.soLine1Id,
          reservation_id: STAGE3_TEST_IDS.reservation1Id,
          reservation_status: 'reserved_paid_protected',
          variant_id: STAGE3_TEST_IDS.variantId,
          unit_id: STAGE3_TEST_IDS.unitId,
          quantity_scale: 0,
          historical_variant_label: 'Kit A',
          location_id: 'f6666666-6666-4666-8666-666666666661',
          intervals: salesOrder.reservations[0].intervals,
          release_quantity: '2',
          effective_unit_price_php: '500.00',
          batch_line_merchandise_value_php: '1000.00',
        },
      ],
      total_merchandise_value_php: '1000.00',
      recipient_accepts_partial: false,
    },
    snapshot: {
      snapshot_version: 1,
      material_version: 1,
      sha256: 'c'.repeat(64),
    },
    handed_over_at: '2026-11-30T03:00:00.000000Z',
    acknowledged_at: '2026-11-30T03:01:00.000000Z',
    acknowledgment: {
      acknowledgment_id: 'f7777777-7777-4777-8777-777777777771',
      capture_mode: 'canvas_signature',
      attachment_media_type: 'image/png',
      evidence_binding: {
        matched: true,
        evidence_id: evidenceCandidate.evidence_id,
        version_id: evidenceCandidate.version_id,
        attachments: evidenceCandidate.attachments.map((a) => ({
          attachment_id: a.attachment_id,
          sha256: a.sha256,
        })),
      },
      canvas_stroke_metadata: {
        stroke_count: 2,
        point_count: 14,
        canvas_width_px: 440,
        canvas_height_px: 160,
        captured_duration_ms: 420,
        ink_coverage_ratio: 0.045,
      },
      recipient_name: 'Maria Santos',
      handed_over_at: '2026-11-30T03:00:00.000000Z',
      acknowledged_at: '2026-11-30T03:01:00.000000Z',
    },
    line_coverages: [],
    total_merchandise_value_php: '1000.00',
    total_consumed_coverage_php: '0.00',
    posting: null,
    reconciliation: null,
    canceled_by: null,
    canceled_at: null,
    cancellation_reason: null,
    notes: null,
    created_by: { user_id: STAGE3_TEST_IDS.userPreparer, display_name: 'Preparer' },
    created_at: '2026-11-30T02:00:00.000000Z',
    updated_at: '2026-11-30T03:01:00.000000Z',
    setup_blockers: [],
  };

  let allocatedLine1Cents = 0;

  const adapter: Stage3PreviewAdapter = {
    isEnabled: () => true,
    async handleText() {
      return '<!doctype html><html><head><title>Print</title></head><body><h1>Stage 3 Print</h1></body></html>';
    },
    async handleJson<T>(req: Stage3PreviewRequest): Promise<T | null> {
      recordedRequests.push(req);
      const url = new URL(req.path, 'http://localhost');
      const pathname = url.pathname;

      if (pathname.endsWith('/buyers') && req.method === 'GET') {
        const cursor = url.searchParams.get('cursor');
        if (!cursor && staleOnce) {
          staleOnce = false;
          return { data: [buyer], page: { next_cursor: 'cur-2', snapshot_version: 1 } } as T;
        }
        if (cursor === 'cur-2') {
          throw new ContractApiError(409, 'snapshot_stale', 'Snapshot expired mid-pagination');
        }
        return { data: [buyer], page: { next_cursor: null, snapshot_version: 2 } } as T;
      }

      if (pathname.endsWith('/candidates/buyers')) {
        return { data: [buyerCandidate], page: { next_cursor: null } } as T;
      }
      if (pathname.endsWith('/candidates/payment-accounts')) {
        return { data: paymentAccounts, page: { next_cursor: null } } as T;
      }
      if (pathname.endsWith('/candidates/evidence')) {
        return { data: [evidenceCandidate], page: { next_cursor: null } } as T;
      }

      if (pathname.endsWith('/payments') && req.method === 'POST') {
        const body = req.body as {
          payment_account_id: string;
          channel_transaction_reference: string | null;
        };
        if (
          body.payment_account_id === payment.payment_account_snapshot.payment_account_id &&
          body.channel_transaction_reference === payment.channel_transaction_reference
        ) {
          throw new ContractApiError(
            409,
            'duplicate_payment_reference',
            'Channel transaction reference already used on this approved payment account.',
            {
              extra: {
                error: {
                  code: 'duplicate_payment_reference',
                  message: 'Duplicate reference',
                },
                current: null,
                failed_intent_committed: false,
              },
            },
          );
        }
        return payment as T;
      }

      if (pathname.endsWith(`/payments/${payment.id}/allocations`) && req.method === 'POST') {
        const body = req.body as {
          allocations: Array<{ so_line_id: string; purpose: string; amount_php: string }>;
        };
        const sumCents = body.allocations.reduce(
          (acc, row) => acc + Math.round(Number.parseFloat(row.amount_php) * 100),
          0,
        );
        const remCents = Math.round(Number.parseFloat(payment.unallocated_credit_php) * 100);
        if (sumCents > remCents) {
          throw new ContractApiError(
            409,
            'credit_exhausted',
            'Allocation exceeds unallocated Official Receipt credit balance.',
          );
        }
        for (const row of body.allocations) {
          if (row.so_line_id === STAGE3_TEST_IDS.soLine1Id && row.purpose === 'release_coverage') {
            allocatedLine1Cents += Math.round(Number.parseFloat(row.amount_php) * 100);
          }
        }
        const nextAllocated = (
          Math.round(Number.parseFloat(payment.allocated_total_php) * 100) + sumCents
        ) / 100;
        const nextUnalloc = (remCents - sumCents) / 100;
        payment = {
          ...payment,
          version: payment.version + 1,
          allocated_total_php: nextAllocated.toFixed(2),
          unallocated_credit_php: nextUnalloc.toFixed(2),
        };
        return payment as T;
      }

      if (pathname.endsWith(`/customer-releases/${release.id}`) && req.method === 'PUT') {
        release = {
          ...release,
          version: release.version + 1,
          material_version: release.material_version + 1,
          status: 'invalidated',
          snapshot: {
            snapshot_version: release.snapshot.snapshot_version + 1,
            material_version: release.material_version + 1,
            sha256: 'd'.repeat(64),
          },
          acknowledgment: null,
        };
        return release as T;
      }

      if (
        pathname.endsWith(`/customer-releases/${release.id}/acknowledgments`) &&
        req.method === 'POST'
      ) {
        const body = req.body as { expected_snapshot: { material_version: number } };
        if (body.expected_snapshot.material_version !== release.material_version) {
          throw new ContractApiError(
            409,
            'evidence_mismatch',
            'DR was materially revised; re-capture signed acknowledgment against latest snapshot.',
            {
              extra: {
                error: {
                  code: 'evidence_mismatch',
                  message: 'Snapshot mismatch',
                },
                current: release,
                failed_intent_committed: false,
              },
            },
          );
        }
        release = {
          ...release,
          version: release.version + 1,
          status: 'acknowledged',
          acknowledgment: {
            acknowledgment_id: 'f7777777-7777-4777-8777-777777777772',
            capture_mode: 'signed_paper_scan',
            attachment_media_type: 'application/pdf',
            evidence_binding: {
              matched: true,
              evidence_id: evidenceCandidate.evidence_id,
              version_id: evidenceCandidate.version_id,
              attachments: evidenceCandidate.attachments.map((a) => ({
                attachment_id: a.attachment_id,
                sha256: a.sha256,
              })),
            },
            canvas_stroke_metadata: null,
            recipient_name: 'Maria Santos',
            handed_over_at: '2026-11-30T03:05:00.000000Z',
            acknowledged_at: '2026-11-30T03:06:00.000000Z',
          },
        };
        return release as T;
      }

      if (pathname.endsWith(`/customer-releases/${release.id}/post`) && req.method === 'POST') {
        if (allocatedLine1Cents < 100000) {
          throw new ContractApiError(
            409,
            'insufficient_release_coverage',
            'Allocated release coverage on line 1 is below PHP 1000.00 batch value.',
            {
              extra: {
                error: {
                  code: 'insufficient_release_coverage',
                  message: 'Insufficient coverage',
                },
                current: release,
                failed_intent_committed: false,
              },
            },
          );
        }
        release = {
          ...release,
          version: release.version + 1,
          status: 'posted',
          handover_fence: 'committed',
          total_consumed_coverage_php: '1000.00',
          posting: {
            posting_id: 'f8888888-8888-4888-8888-888888888881',
            release_id: release.id,
            so_id: salesOrder.id,
            so_status_before: 'approved',
            so_status_after: 'partially_fulfilled',
            so_version_after: salesOrder.version + 1,
            acknowledgment_id: release.acknowledgment!.acknowledgment_id,
            posted_at: '2026-11-30T03:10:00.000000Z',
            posted_by: { user_id: STAGE3_TEST_IDS.userPreparer, display_name: 'Preparer' },
            rop_visibility_refreshed: true,
            movements: [],
            line_outcomes: [],
            rop_snapshots: [],
          },
        };
        return release as T;
      }

      if (pathname.endsWith('/sales-operations/by-key')) {
        const receipt: SalesOperationReceipt = {
          operation_id: 'op-1',
          chapter_id: STAGE3_TEST_IDS.chapterId,
          actor_id: STAGE3_TEST_IDS.userPreparer,
          operation_name: 'createSalesOrder',
          action_key: url.searchParams.get('action_key') ?? '',
          resource_kind: 'sales_order',
          resource_id: salesOrder.id,
          committed_version: salesOrder.version,
          committed_material_version: salesOrder.material_version,
          status_code: 201,
          committed_at: '2026-11-30T01:10:00.000000Z',
          outcome: 'committed',
          result: salesOrder,
        };
        return receipt as T;
      }

      if (pathname.endsWith('/finance-operations/by-key')) {
        const receipt: FinanceOperationReceipt<Payment> = {
          operation_id: 'fin-op-1',
          chapter_id: STAGE3_TEST_IDS.chapterId,
          actor_id: STAGE3_TEST_IDS.userReviewer,
          operation_name: 'verifyPaymentAndIssueOr',
          action_key: url.searchParams.get('action_key') ?? '',
          resource_kind: 'payment',
          resource_id: payment.id,
          committed_version: payment.version,
          committed_material_version: payment.material_version,
          status_code: 200,
          committed_at: '2026-11-30T01:46:00.000000Z',
          outcome: 'committed',
          result: payment,
        };
        return receipt as T;
      }

      if (pathname.endsWith('/sales-invoices') && req.method === 'GET') {
        const si: SalesInvoice = {
          id: STAGE3_TEST_IDS.siId,
          chapter_id: STAGE3_TEST_IDS.chapterId,
          so_id: salesOrder.id,
          so_reference: 'SO-2026-0001',
          si_reference: 'SI-2026-0001',
          status: 'issued',
          version: 1,
          material_version: 1,
          currency: 'PHP',
          buyer_snapshot: salesOrder.buyer_snapshot,
          original_invoice_total_php: '1500.00',
          adjustments_total_php: '0.00',
          net_invoice_due_php: '1500.00',
          is_proof_of_payment: false,
          authorizes_release: false,
          lines: [],
          adjustments: [],
          issued_by: { user_id: STAGE3_TEST_IDS.userReviewer, display_name: 'Reviewer' },
          issued_at: '2026-11-30T01:35:00.000000Z',
          notes: null,
          updated_at: '2026-11-30T01:35:00.000000Z',
        };
        return { data: [si], page: { next_cursor: null } } as T;
      }

      if (pathname.endsWith(`/sales-orders/${salesOrder.id}/financial-summary`)) {
        const summary: SalesOrderFinancialSummary = {
          so_id: salesOrder.id,
          chapter_id: STAGE3_TEST_IDS.chapterId,
          so_reference: 'SO-2026-0001',
          so_status: 'approved',
          currency: 'PHP',
          sales_invoice: null,
          net_invoice_due_php: '1500.00',
          pending_unverified_amount_php: '0.00',
          total_verified_received_php: '1500.00',
          total_allocated_credit_php: payment.allocated_total_php,
          total_unallocated_credit_php: payment.unallocated_credit_php,
          total_procurement_funding_designated_php: '0.00',
          total_release_coverage_consumed_php: release.total_consumed_coverage_php,
          total_release_coverage_available_php: (allocatedLine1Cents / 100).toFixed(2),
          remaining_balance_due_php: '0.00',
          verified_official_receipts: [],
          lines: [],
          financial_resolution_obligations: [],
        };
        return summary as T;
      }

      if (pathname.endsWith(`/customer-releases/${release.id}/reconciliations`) && req.method === 'POST') {
        const body = req.body as {
          finding: 'no_handover' | 'handed_over_unposted' | 'committed' | 'disputed';
          reason: string;
        };
        release = {
          ...release,
          version: release.version + 1,
          handover_fence: body.finding === 'committed' ? 'committed' : 'retry_authorized',
          reconciliation: {
            reconciliation_id: 'f9999999-9999-4999-8999-999999999991',
            release_id: release.id,
            observed_by: { user_id: STAGE3_TEST_IDS.userReviewer, display_name: 'Reviewer' },
            observed_at: '2026-11-30T03:15:00.000000Z',
            finding: body.finding,
            reason: body.reason,
            evidence: null,
            accepted_post_operation_id: null,
            retry_permitted: body.finding !== 'committed',
            inventory_delta: 'none',
          },
        };
        return release as T;
      }

      if (pathname.endsWith('/reports/finance')) {
        const channel = url.searchParams.get('channel');
        if (channel !== null && channel !== 'cash' && channel !== 'gcash') {
          throw new ContractApiError(422, 'invalid_selector', `Invalid channel selector: ${channel}`);
        }
        const rep: FinanceReport = {
          chapter_id: STAGE3_TEST_IDS.chapterId,
          date_from: url.searchParams.get('date_from') ?? '2026-11-01',
          date_to: url.searchParams.get('date_to') ?? '2026-11-30',
          generated_at: '2026-11-30T04:00:00.000000Z',
          currency: 'PHP',
          booth_reconciliation_deferred_to_stage4: true,
          orders: [],
          collections_by_channel: [],
          collections_by_payment_account: [],
        };
        return rep as T;
      }

      if (pathname.endsWith('/alerts')) {
        const alerts: OfficerAlert[] = [
          {
            alert_key: 'alert-so-1',
            alert_type: 'so_payment_verification_pending',
            severity: 'warning',
            record_kind: 'payment',
            record_id: payment.id,
            record_reference: 'SO-2026-0001',
            responsible_duty: 'FINANCE',
            summary: '1 submitted payment awaiting Finance OR verification',
            target_route_hint: 'sales_finance_clocks',
            detected_at: '2026-11-30T01:45:00.000000Z',
          },
        ];
        return {
          data: alerts,
          caller_matched_duties: ['FINANCE'],
          persisted_ack_supported: false,
          observed_at: '2026-11-30T04:00:00.000000Z',
          page: { next_cursor: null },
        } as T;
      }

      return null;
    },
  };

  return {
    adapter,
    recordedRequests,
    getRelease: () => release,
    getPayment: () => payment,
  };
}
