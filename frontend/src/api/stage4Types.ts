import type {
  AllEvidencePurpose,
  OfficerAlert,
  Stage2Duty,
  Stage2EvidenceByteBinding,
  Stage2EvidenceMatchAcknowledgment,
  Stage2EvidenceSnapshot,
} from './stage2Types.ts';
import type {
  CustomerReleaseAcknowledgmentMode,
  CustomerReleaseCanvasStrokeMetadata,
  EvidenceCandidate,
  PaymentChannel,
  SalesOrderStatus,
} from './stage3Types.ts';
import type { CursorPage, SettingBlocker } from './types.ts';

export type {
  CustomerReleaseAcknowledgmentMode,
  CustomerReleaseCanvasStrokeMetadata,
  EvidenceCandidate,
  PaymentChannel,
  SalesOrderStatus,
};

/* ==================== 1. Booth Setup, Approvals & Candidate Pickers ==================== */

export type BoothStatus =
  | 'draft'
  | 'pending_approval'
  | 'operational_approved'
  | 'financial_approved'
  | 'approved'
  | 'returned_for_revision'
  | 'canceled'
  | 'checked_out'
  | 'trading'
  | 'closing_in_progress'
  | 'closed';

export type BoothEligibleFor = 'rf' | 'checkout' | 'trading';

export type BoothPriceSource = 'catalogue_price' | 'event_override';

export interface BoothEventPrice {
  variant_id: string;
  price_php: string;
  source: BoothPriceSource;
  approval_reference: string | null;
}

export interface BoothSetupInput {
  event_id: string;
  name: string;
  location_id: string;
  opens_at: string;
  closes_at: string;
  custodian_id: string;
  cashier_id: string;
  prices: BoothEventPrice[];
  authorized_float_php: string;
  remittance_due_at: string;
}

export interface ChapterEventCandidate {
  event_id: string;
  chapter_id: string;
  code: string;
  name: string;
  status: string;
  starts_at: string | null;
  ends_at: string | null;
}

export interface OfficerCandidate {
  user_id: string;
  public_id: string;
  display_name: string;
  duties: string[];
  unit_ids: string[];
  has_chapter_wide_scope: boolean;
}

export interface Stage4InternalRfLine {
  line_id?: string | null;
  id?: string;
  variant_id: string | null;
  unit_id: string | null;
  requested_quantity: string | null;
  approved_quantity?: string | null;
}

export interface Stage4InternalRfRecord {
  id: string;
  reference: string | null;
  status: string;
  fulfillment?: string;
  fulfillment_status?: string;
  version: number;
  material_version: number;
  progress_version: number;
  purpose: string;
  requesting_unit_id: string | null;
  event_id: string | null;
  booth_id?: string | null;
  needed_at: string | null;
  justification: string | null;
  lines?: Stage4InternalRfLine[];
}

export interface CreateStage4InternalRfInput {
  purpose: 'internal_use' | 'booth_checkout';
  requesting_unit_id: string | null;
  event_id: string | null;
  booth_id?: string;
  needed_at: string | null;
  justification: string | null;
  lines: Array<{
    line_id?: string | null;
    variant_id: string;
    unit_id: string;
    requested_quantity: string;
  }>;
}

export interface ReplaceStage4InternalRfDraftInput extends CreateStage4InternalRfInput {
  expected_version: number;
  expected_material_version: number;
  reason: string;
}

export interface ReplaceBoothInput {
  expected_version: number;
  setup: BoothSetupInput;
}

export interface BoothVersionInput {
  expected_version: number;
}

export interface BoothReasonInput {
  expected_version: number;
  reason: string;
}

export interface BoothApproval {
  actor_id: string;
  approved_at: string;
  material_version: number;
}

export interface Booth {
  id: string;
  chapter_id: string;
  reference: string | null;
  status: BoothStatus;
  version: number;
  material_version: number;
  prepared_by: string;
  setup: BoothSetupInput;
  operational_approval: BoothApproval | null;
  financial_approval: BoothApproval | null;
  return_reason?: string | null;
  cancel_reason?: string | null;
}

export interface BoothCandidate {
  id: string;
  event_id: string;
  name: string;
  reference: string | null;
  status: BoothStatus;
  version: number;
  eligible_for: BoothEligibleFor[];
}

export interface BoothHistoryEntry {
  version: number;
  material_version: number;
  status: BoothStatus;
  actor_id: string;
  occurred_at: string;
  reason: string | null;
}

export interface BoothRelatedRecord {
  id: string;
  reference: string | null;
  kind: 'internal_rf' | 'booth_checkout' | 'booth_float_movement';
}

/* ==================== 2. Signed Booth Checkout & Float Movements ==================== */

export interface ReviewedStockTargetInput {
  stock_lot_id: string;
  basis_segment_id: string;
  offset_quantity: string;
  quantity: string;
  expected_lot_material_version: number;
  expected_stock_version: number;
}

export interface IssueLineSelectionInput {
  rf_line_id: string;
  reservation_id: string;
  expected_reservation_version: number;
  expected_reservation_material_version: number;
  targets: ReviewedStockTargetInput[];
}

export interface PrepareBoothCheckoutInput {
  rf_id: string;
  expected_rf_version: number;
  expected_booth_version: number;
  lines: IssueLineSelectionInput[];
}

export interface MatchBoothAcknowledgmentInput {
  expected_version: number;
  mode: CustomerReleaseAcknowledgmentMode;
  recipient_id: string;
  acknowledged_at: string;
  snapshot: Stage2EvidenceSnapshot;
  bytes: Stage2EvidenceByteBinding;
}

export interface BoothStockRange {
  stock_lot_id: string;
  basis_segment_id: string;
  offset_quantity: string;
  quantity: string;
}

export interface BoothCheckoutLine {
  reservation_id: string;
  rf_line_id: string;
  lot_id: string;
  variant_id: string;
  unit_id: string;
  reservation_material_version: number;
  ranges: BoothStockRange[];
  actual_quantity: string;
  price_php: string;
}

export interface BoothCheckoutEvidenceMaterial {
  chapter_id: string;
  booth_id: string;
  event_id: string;
  checkout_id: string;
  rf_id: string;
  reference: string;
  custodian_id: string;
  lines: BoothCheckoutLine[];
}

export type BoothCheckoutStatus = 'prepared' | 'acknowledgment_matched' | 'posted' | 'canceled';

export interface BoothCheckout {
  id: string;
  version: number;
  material_version: number;
  status: BoothCheckoutStatus;
  material: BoothCheckoutEvidenceMaterial;
  snapshot: Stage2EvidenceSnapshot;
  acknowledgment: Stage2EvidenceMatchAcknowledgment | null;
  posted_at: string | null;
}

export type BoothFloatDirection = 'issue' | 'return';

export interface BoothFloatInput {
  expected_booth_version: number;
  direction: BoothFloatDirection;
  amount_php: string;
  transferred_at: string;
}

export interface BoothFloatMovement {
  id: string;
  booth_id: string;
  event_id: string;
  version: number;
  material_version: null;
  direction: BoothFloatDirection;
  amount_php: string;
  transferred_at: string;
  verified_by: string;
  float_outstanding_php: string;
  revenue_recognized_php: '0.00';
}

/* ==================== 3. Booth Eligible Stock, Track 2 POS & Manual OR ==================== */

export interface BoothEligibleStockItem {
  variant_id: string;
  sku: string;
  name: string;
  quantity_scale: number;
  eligible_quantity: string;
  event_unit_price_php: string;
}

export interface BoothSaleLineInput {
  variant_id: string;
  quantity: string;
}

export interface BoothSalePaymentInput {
  channel: PaymentChannel;
  amount_php: string;
  payer_name: string;
  received_at: string;
  payment_account_id: string | null;
  channel_transaction_reference: string | null;
}

export interface BoothLiveSaleInput {
  lines: BoothSaleLineInput[];
  payment: BoothSalePaymentInput;
}

export interface BoothManualSaleInput extends BoothLiveSaleInput {
  manual_or_book_id: string;
  manual_or_number: number;
  original_sold_at: string;
  evidence: Stage2EvidenceByteBinding;
}

export interface BoothVerifiedSalePayment extends BoothSalePaymentInput {
  verified: true;
  verified_by: string;
  verified_at: string;
  verification_evidence: Stage2EvidenceByteBinding | null;
}

export interface BoothSaleLine {
  variant_id: string;
  quantity: string;
  quantity_scale: number;
  unit_price_php: string;
  line_total_php: string;
}

export type BoothSaleEntryMode = 'all' | 'live' | 'manual_outage';

export interface BoothSale {
  id: string;
  booth_id: string;
  event_id: string;
  version: number;
  material_version: number;
  entry_mode: BoothSaleEntryMode;
  recorded_by: string;
  entered_at: string;
  original_sold_at: string;
  receipt_reference: string;
  electronic_or_issued: boolean;
  independent_reconciliation_required: true;
  manual_or_book_id: string | null;
  manual_or_number: number | null;
  evidence: Stage2EvidenceByteBinding | null;
  payment: BoothVerifiedSalePayment;
  lines: BoothSaleLine[];
  total_php: string;
}

export interface BoothManualOrBookInput {
  series_prefix: string;
  start_number: number;
  end_number: number;
  issued_to_user_id: string;
}

export interface BoothManualOrVoidInput {
  expected_version: number;
  manual_or_number: number;
  reason: string;
  evidence: Stage2EvidenceByteBinding;
}

export interface BoothManualOrTail {
  first_unused_number: number | null;
  all_used: boolean;
}

export type BoothManualOrReconciliationInput =
  | {
      expected_version: number;
      action: 'verify_tail';
      tail: BoothManualOrTail;
    }
  | {
      expected_version: number;
      action: 'resolve_missing';
      manual_or_number: number;
      reason: string;
      evidence: Stage2EvidenceByteBinding;
    };

export interface BoothManualOrVoid {
  manual_or_number: number;
  reason: string;
  evidence: Stage2EvidenceByteBinding;
  voided_by: string;
  voided_at: string;
}

export interface BoothManualOrException {
  manual_or_number: number;
  reason: string;
  evidence: Stage2EvidenceByteBinding;
  approved_by: string;
  approved_at: string;
}

export interface BoothManualOrReconciliation {
  tail: BoothManualOrTail;
  reconciled_by: string;
  reconciled_at: string;
}

export interface BoothManualOrBook {
  id: string;
  booth_id: string;
  version: number;
  material_version: number;
  series_prefix: string;
  start_number: number;
  end_number: number;
  issued_to_user_id: string;
  allocated_by: string;
  allocated_at: string;
  used_numbers: number[];
  voided_receipts: BoothManualOrVoid[];
  reconciliation: BoothManualOrReconciliation | null;
  missing_numbers: number[];
  resolved_exceptions: BoothManualOrException[];
}

/* ==================== 4. Closing Counts, Returns, Remittances & Closure ==================== */

export interface BoothCountLineInput {
  variant_id: string;
  usable_quantity: string;
  damaged_quantity: string;
  unexplained_quantity: string;
  condition: string;
}

export interface BoothCountLine extends BoothCountLineInput {
  id?: string;
  line_id?: string;
  expected_quantity: string;
  damage_adj_id: string | null;
  variance_adj_id: string | null;
}

export interface Stage4StockLotSegment {
  basis_segment_id: string;
  offset_quantity: string;
  quantity: string;
}

export interface Stage4StockLotSummary {
  id: string;
  chapter_id?: string;
  basis_segment_id?: string;
  material_version?: number;
  stock_version?: number;
  variant_id: string;
  unit_id?: string;
  location_id: string;
  condition?: string;
  custody?: string;
  restriction_state?: 'unrestricted' | 'bounded' | 'uninterpreted';
  quantity?: string;
  available_quantity?: string;
  original_quantity?: string;
  historical_variant_label?: string;
  source?: {
    type?: string;
    id?: string | null;
    reference?: string | null;
  };
  source_reference?: string | null;
  segments?: Stage4StockLotSegment[];
}

export interface Stage4StockLotEligibility {
  stock_lot_id: string;
  stock_version?: number;
  lot_material_version?: number;
  eligible?: boolean;
  eligible_free_quantity?: string;
  free_intervals?: Array<{
    basis_segment_id: string;
    offset_quantity: string;
    quantity: string;
  }>;
  blockers?: string[];
}

export interface Stage4IpcSummary {
  id: string;
  reference: string | null;
  state?: string;
  status?: string;
  revision?: number;
  material_version?: number;
  lines?: Array<{
    id?: string;
    line_id?: string;
    variant_id: string;
    historical_variant_label?: string;
    location_id?: string;
    counted_quantity?: string;
    expected_quantity?: string;
  }>;
}

export interface Stage4OpeningRmSummary {
  id: string;
  reference: string | null;
  ipc_id?: string;
  state?: string;
  status?: string;
  revision?: number;
}

export interface Stage4RequestingUnitCandidate {
  unit_id: string;
  chapter_id?: string;
  code: string;
  name: string;
}

export interface Stage4ToSoHandoff {
  boothId?: string;
  boothName?: string;
  searchQuery?: string;
  items: Array<{
    variantId: string;
    quantity: string;
  }>;
}

export interface RecordBoothClosingCountInput {
  expected_booth_version: number;
  counted_at: string;
  lines: BoothCountLineInput[];
  evidence: Stage2EvidenceByteBinding;
}

export interface BoothCount {
  id: string;
  booth_id: string;
  version: number;
  material_version: number;
  counted_at: string;
  recorded_by: string;
  lines: BoothCountLine[];
  evidence: Stage2EvidenceByteBinding;
  snapshot: Stage2EvidenceSnapshot;
  evidence_confirmation_id: string;
}

export interface BoothReturnLine {
  variant_id: string;
  lot_id: string;
  quantity: string;
  ranges: BoothStockRange[];
}

export interface PrepareBoothReturnInput {
  expected_booth_version: number;
  count_id: string;
  lines: BoothReturnLine[];
  stockroom_receiver_id: string;
}

export interface BoothReturnEvidenceMaterial {
  chapter_id: string;
  booth_id: string;
  event_id: string;
  return_id: string;
  count_id: string;
  reference: string;
  stockroom_receiver_id: string;
  lines: BoothReturnLine[];
}

export type BoothReturnStatus = 'prepared' | 'acknowledgment_matched' | 'posted' | 'canceled';

export interface BoothReturn {
  id: string;
  booth_id: string;
  version: number;
  material_version: number;
  status: BoothReturnStatus;
  material: BoothReturnEvidenceMaterial;
  snapshot: Stage2EvidenceSnapshot;
  acknowledgment: Stage2EvidenceMatchAcknowledgment | null;
  posted_at: string | null;
}

export interface RecordBoothRemittanceInput {
  expected_booth_version: number;
  channel: PaymentChannel;
  amount_php: string;
  transfer_reference: string;
  verified_at: string;
  evidence: Stage2EvidenceByteBinding;
}

export interface BoothRemittance {
  id: string;
  booth_id: string;
  version: number;
  material_version: number;
  channel: PaymentChannel;
  amount_php: string;
  transfer_reference: string;
  verified_at: string;
  evidence: Stage2EvidenceByteBinding;
  verified_by: string;
  snapshot: Stage2EvidenceSnapshot;
  evidence_confirmation_id: string;
}

export interface BoothCashReconciliationSummary {
  float_issued_php: string;
  verified_cash_sales_php: string;
  executed_booth_cash_refunds_php: string;
  prior_verified_sales_remittances_php: string;
  prior_verified_float_returns_php: string;
  float_still_due_php: string;
  sales_cash_still_due_php: string;
  actual_counted_cash_php: string;
  gcash_expected_total_php: string;
  gcash_verified_total_php: string;
  expected_cash_due_php: string;
  cash_difference_php: string;
  gcash_difference_php: string;
}

export interface RecordBoothCloseoutReviewInput {
  expected_booth_version: number;
  actual_counted_cash_php: string;
}

export interface BoothCloseoutReview {
  id: string;
  booth_id: string;
  version: number;
  material_version: null;
  reviewed_by: string;
  reviewed_at: string;
  reviewed_booth_version: number;
  reconciliation: BoothCashReconciliationSummary;
}

export type BoothClosureBlockerCode =
  | 'remaining_custody'
  | 'manual_or_unreconciled'
  | 'manual_or_missing_numbers'
  | 'unresolved_damage_adj'
  | 'unresolved_count_variance_adj'
  | 'float_unreconciled'
  | 'cash_unreconciled'
  | 'gcash_unreconciled'
  | 'independent_review_missing';

export interface BoothClosureBlocker {
  code: BoothClosureBlockerCode;
  resource_id: string;
  message: string;
}

export interface BoothRemittanceListResult {
  data: BoothRemittance[];
  reconciliation: BoothCashReconciliationSummary;
  page: CursorPage;
}

/* ==================== 5. Unified ADJ Register, Claims, Variances & GOV-06 ==================== */

export type AdjClaimKind =
  | 'claim_return_refund'
  | 'claim_even_exchange'
  | 'claim_defective_replacement'
  | 'claim_unequal_exchange';

export type AdjVarianceKind = 'booth_count_variance' | 'booth_damage' | 'stockroom_count_variance';

export type AdjSourceTrack = 'track1' | 'track2';

export type AdjEligibleFor =
  | 'inspection'
  | 'recount'
  | 'approval'
  | 'posting'
  | 'replacement_handover'
  | 'quarantine_disposition';

export type AdjKind = AdjClaimKind | AdjVarianceKind;

export type AdjStatus =
  | 'draft'
  | 'pending_inspection'
  | 'pending_recount'
  | 'pending_approval'
  | 'pending_second_approval'
  | 'returned_for_revision'
  | 'approved'
  | 'posted_pending_followup'
  | 'resolved'
  | 'rejected'
  | 'canceled';

export type AdjApprovalSlot =
  | 'ordinary_claim'
  | 'claim_finance'
  | 'chapter_head'
  | 'finance'
  | 'independent_co_approver';

export type AdjApprovalBlockerCode =
  | 'inspection_required'
  | 'recount_required'
  | 'independence_required'
  | 'dual_approval_incomplete'
  | 'finance_approval_required';

export interface AdjActorSummary {
  user_id: string;
  display_name: string;
}

export interface AdjApproval {
  slot: AdjApprovalSlot;
  actor: AdjActorSummary;
  duty: Stage2Duty;
  material_version: number;
  reason: string;
  approved_at: string;
  alternate_authorization_id: string | null;
}

export interface AdjApprovalRoute {
  required_slots: AdjApprovalSlot[];
  slot_authority: Array<{
    slot: AdjApprovalSlot;
    allowed_duties: Stage2Duty[];
    approved_alternate_permitted: boolean;
  }>;
  approvals: AdjApproval[];
  remaining_slots: AdjApprovalSlot[];
  requires_independent_co_approver: boolean;
  blockers: AdjApprovalBlockerCode[];
  eligible_slots_for_actor: AdjApprovalSlot[];
}

export interface AdjFollowups {
  replacement_pending: boolean;
  quarantine_pending: boolean;
  financial_pending: boolean;
  supplier_pending: boolean;
}

export interface AdjClaimLineInput {
  source_line_id: string;
  claimed_quantity: string;
}

export interface AdjVarianceLineInput {
  source_line_id: string;
  variant_id: string;
  stock_lot_id: string | null;
  expected_quantity: string;
  counted_quantity: string;
}

export interface AdjInspectionLine {
  source_line_id: string;
  resalable_quantity: string;
  unsalable_nondefective_quantity: string;
  defective_quantity: string;
}

export interface AdjRecountLine {
  source_line_id: string;
  recounted_quantity: string;
}

export interface AdjReplacementLineInput {
  source_line_id: string;
  variant_id: string;
  stock_lot_id: string;
  basis_segment_id: string;
  offset_quantity: string;
  quantity: string;
  unit_value_php: string;
}

export interface BoundEvidenceRecord {
  snapshot: Stage2EvidenceSnapshot;
  bytes: Stage2EvidenceByteBinding;
}

export interface AdjReplacementHandover {
  id: string;
  status: 'prepared' | 'matched' | 'posted';
  material: {
    adj_id: string;
    adj_reference: string;
    recipient_id: string;
    adj_material_version: number;
    lines: AdjReplacementLineInput[];
  };
  snapshot: Stage2EvidenceSnapshot;
  acknowledgment: Stage2EvidenceMatchAcknowledgment | null;
  mode: CustomerReleaseAcknowledgmentMode | null;
  posted_at: string | null;
  movement_ids: string[];
}

export type QuarantineDispositionKind = 'cleared_to_usable' | 'returned_to_supplier' | 'disposed';

export interface AdjQuarantineDisposition {
  id: string;
  stock_lot_id: string;
  quantity: string;
  disposition: QuarantineDispositionKind;
  reason: string;
  evidence: BoundEvidenceRecord;
  authorized_by: AdjActorSummary;
  authorized_at: string;
  movement_id: string;
}

export interface AdjClaimSourceLine {
  source_line_id: string;
  variant_id: string;
  variant_code: string;
  variant_label: string;
  quantity_scale: number;
  original_actual_quantity: string;
  remaining_claimable_quantity: string;
}

export type AdjClaimSourceCandidate =
  | {
      source_track: 'track1';
      official_receipt_id: string;
      customer_dr_id: string;
      signed_customer_dr_evidence_id: string;
      receipt_reference: string;
      customer_dr_reference: string;
      buyer_id: string | null;
      buyer_label: string | null;
      sold_or_handed_over_at: string;
      claim_deadline_at: string;
      lines: AdjClaimSourceLine[];
    }
  | {
      source_track: 'track2';
      booth_id: string;
      booth_sale_id: string;
      receipt_reference: string;
      customer_dr_reference: null;
      buyer_id: string | null;
      buyer_label: string | null;
      sold_or_handed_over_at: string;
      claim_deadline_at: string;
      lines: AdjClaimSourceLine[];
    };

export type AdjDraftInput =
  | {
      adj_kind: AdjClaimKind;
      source:
        | {
            source_track: 'track1';
            official_receipt_id: string;
            customer_dr_id: string;
            signed_customer_dr_evidence_id: string;
          }
        | {
            source_track: 'track2';
            booth_id: string;
            booth_sale_id: string;
          };
      reason: string;
      lines: AdjClaimLineInput[];
      claim_evidence: Stage2EvidenceByteBinding;
    }
  | {
      adj_kind: 'booth_count_variance' | 'booth_damage';
      source: {
        booth_id: string;
        booth_closing_count_id: string;
      };
      reason: string;
      lines: AdjVarianceLineInput[];
    }
  | {
      adj_kind: 'stockroom_count_variance';
      source: {
        count_kind: 'routine_count' | 'later_found_after_opening_ipc';
        count_record_id: string;
        opening_ipc_id: string | null;
      };
      reason: string;
      lines: AdjVarianceLineInput[];
    };

export interface AdjBase {
  id: string;
  reference_number: string | null;
  status: AdjStatus;
  version: number;
  material_version: number;
  prepared_by: AdjActorSummary;
  affected_custodian_user_ids: string[];
  approval_route: AdjApprovalRoute;
  movement_ids: string[];
  followups: AdjFollowups;
  posted_at: string | null;
  updated_at: string;
  latest_reason: string | null;
  quarantine_dispositions: AdjQuarantineDisposition[];
}

export type Adj =
  | (AdjBase & {
      adj_kind: AdjClaimKind;
      source:
        | {
            source_track: 'track1';
            official_receipt_id: string;
            customer_dr_id: string;
            signed_customer_dr_evidence_id: string;
          }
        | {
            source_track: 'track2';
            booth_id: string;
            booth_sale_id: string;
          };
      reason: string;
      lines: AdjClaimLineInput[];
      claim_evidence: Stage2EvidenceByteBinding;
      inspection: {
        actor: AdjActorSummary;
        material_version: number;
        recorded_at: string;
        lines: AdjInspectionLine[];
        evidence: BoundEvidenceRecord;
      } | null;
      buyer_balance_due_php: string;
      refundable_php: string;
      financial_resolution_id: string | null;
      replacement_entitlement: Array<{
        source_line_id: string;
        variant_id: string;
        quantity: string;
        unit_value_php: string;
      }>;
      replacement_handover: AdjReplacementHandover | null;
    })
  | (AdjBase & {
      adj_kind: 'booth_count_variance' | 'booth_damage';
      source: { booth_id: string; booth_closing_count_id: string };
      reason: string;
      lines: AdjVarianceLineInput[];
      recount: {
        actor: AdjActorSummary;
        material_version: number;
        recorded_at: string;
        lines: AdjRecountLine[];
        evidence: BoundEvidenceRecord;
      } | null;
    })
  | (AdjBase & {
      adj_kind: 'stockroom_count_variance';
      source: {
        count_kind: 'routine_count' | 'later_found_after_opening_ipc';
        count_record_id: string;
        opening_ipc_id: string | null;
      };
      reason: string;
      lines: AdjVarianceLineInput[];
      recount: {
        actor: AdjActorSummary;
        material_version: number;
        recorded_at: string;
        lines: AdjRecountLine[];
        evidence: BoundEvidenceRecord;
      } | null;
    });

export interface AdjHistoryEntry {
  operation_name: AdjOperationName;
  actor: AdjActorSummary;
  occurred_at: string;
  reason: string | null;
  version: number;
  material_version: number;
  status: AdjStatus;
}

export interface AdjRelatedRecord {
  kind:
    | 'official_receipt'
    | 'customer_dr'
    | 'booth_sale'
    | 'booth_closing_count'
    | 'stockroom_count'
    | 'opening_ipc'
    | 'evidence'
    | 'movement'
    | 'financial_resolution'
    | 'supplier_followup'
    | 'replacement_handover';
  id: string;
  reference_number: string | null;
  label: string;
}

/* ==================== 6. Financial Resolutions & Supplier Follow-ups ==================== */

export type FinancialResolutionSourceKind = 'adj' | 'financial_obligation';
export type FinancialResolutionMode =
  | 'refund_disbursement'
  | 'credit_reapplication'
  | 'additional_payment_collection';
export type FinancialResolutionStatus =
  | 'pending_finance_approval'
  | 'rejected'
  | 'approved_pending_execution'
  | 'executed';

export type FinancialObligationKind =
  | 'partial_deposit_unfunded_lapse'
  | 'late_payment_no_stock'
  | 'funded_so_cancellation'
  | 'excess_credit_balance';

export interface FinancialResolutionObligationCandidate {
  obligation_id: string;
  chapter_id: string;
  so_id: string;
  so_line_id: string | null;
  status: 'pending_stage4_resolution';
  kind: FinancialObligationKind;
  amount_php: string;
  or_ids: string[];
  repf_id: string | null;
  po_id: string | null;
  linked_demand_canceled: boolean;
  blocks_so_closure: true;
  read_only_in_stage3: true;
  reason: string;
  created_at: string;
  so_reference: string;
  buyer_label: string;
}

export interface CreateFinancialResolutionInput {
  source_kind: FinancialResolutionSourceKind;
  adj_id: string | null;
  obligation_id: string | null;
  resolution_mode: FinancialResolutionMode;
  amount_php: string;
  reason: string;
}

export type ExecuteFinancialResolutionInput =
  | {
      expected_version: number;
      disbursement_source: 'chapter_treasury' | 'booth_cash';
      disbursement_channel: PaymentChannel;
      booth_id: string | null;
      disbursed_at: string;
      refund_execution_proof: Stage2EvidenceByteBinding;
    }
  | {
      expected_version: number;
      target_so_id: string;
    };

export interface CollectUnequalExchangePaymentInput {
  expected_version: number;
  amount_php: string;
  channel: PaymentChannel;
  received_at: string;
  payment_account_id: string | null;
  channel_transaction_reference: string | null;
}

export interface FinancialResolution {
  id: string;
  chapter_id: string;
  version: number;
  material_version: number;
  source_kind: FinancialResolutionSourceKind;
  adj_id: string | null;
  obligation_id: string | null;
  so_id: string | null;
  booth_id: string | null;
  resolution_mode: FinancialResolutionMode;
  amount_php: string;
  reason: string;
  status: FinancialResolutionStatus;
  prepared_by: string;
  updated_at: string;
  approved_by: string | null;
  approved_at: string | null;
  rejection_reason: string | null;
  executed_by: string | null;
  executed_at: string | null;
  refund: {
    material: {
      resolution_id: string;
      amount_php: string;
      disbursement_source: 'chapter_treasury' | 'booth_cash';
      disbursement_channel: PaymentChannel;
      booth_id: string | null;
      disbursed_at: string;
    };
    refund_reference: string;
    refund_execution_proof: Stage2EvidenceByteBinding;
  } | null;
  credit: {
    target_so_id: string;
    credit_allocation_id: string;
  } | null;
  payment: {
    payment_id: string;
    official_receipt_id: string;
    official_receipt_reference: string;
  } | null;
}

export interface FinancialResolutionHistoryEntry {
  action: FinanceOperationName;
  actor_id: string;
  recorded_at: string;
  reason: string | null;
  version: number;
  status: FinancialResolutionStatus;
}

export interface FinancialResolutionRelatedRecord {
  kind: 'adj' | 'sales_order' | 'financial_obligation' | 'official_receipt' | 'booth' | 'supplier_followup';
  id: string;
  label: string;
}

export type SupplierFollowupKind = 'defective_return_claim' | 'funded_cancellation_commitment';
export type SupplierFollowupStatus = 'open' | 'supplier_contacted' | 'under_review' | 'resolved';
export type SupplierFollowupDisposition =
  | 'po_canceled'
  | 'po_closed_short'
  | 'reallocated_to_chapter_stock'
  | 'supplier_replacement_received'
  | 'supplier_credit_received'
  | 'approved_write_off';

export interface CreateSupplierFollowupInput {
  kind: SupplierFollowupKind;
  adj_id: string | null;
  quarantine_lot_id: string | null;
  obligation_id: string | null;
  repf_id: string | null;
  po_id: string | null;
  reason: string;
}

export interface RecordSupplierFollowupContactInput {
  expected_version: number;
  status: 'supplier_contacted' | 'under_review';
  notes: string;
}

export interface ResolveSupplierFollowupInput {
  expected_version: number;
  disposition: SupplierFollowupDisposition;
  rm_id: string | null;
  supplier_followup_evidence: Stage2EvidenceByteBinding;
  reason: string;
}

export interface SupplierFollowup {
  id: string;
  chapter_id: string;
  version: number;
  material_version: number;
  kind: SupplierFollowupKind;
  adj_id: string | null;
  quarantine_lot_id: string | null;
  obligation_id: string | null;
  repf_id: string | null;
  po_id: string | null;
  status: SupplierFollowupStatus;
  reason: string;
  prepared_by: string;
  updated_at: string;
  last_contact: string | null;
  resolution: {
    material: {
      followup_id: string;
      kind: SupplierFollowupKind;
      adj_id: string | null;
      quarantine_lot_id: string | null;
      obligation_id: string | null;
      repf_id: string | null;
      po_id: string | null;
      disposition: SupplierFollowupDisposition;
      rm_id: string | null;
      reason: string;
    };
    supplier_followup_evidence: Stage2EvidenceByteBinding;
    resolved_by: string;
    resolved_at: string;
  } | null;
}

export interface SupplierFollowupHistoryEntry {
  action: ProcurementOperationName;
  actor_id: string;
  recorded_at: string;
  reason: string | null;
  version: number;
  status: SupplierFollowupStatus;
}

/* ==================== 7. Stage 4 Reports, Operation Receipts & Conflicts ==================== */

export interface BoothReportRow {
  booth_id: string;
  event_id: string;
  status: BoothStatus;
  checkouts: Array<{
    id: string;
    posted_at: string;
    lines: BoothCheckoutLine[];
  }>;
  sales: Array<{
    id: string;
    entry_mode: BoothSaleEntryMode;
    receipt_reference: string;
    original_sold_at: string;
    entered_at: string;
    manual_or_book_id: string | null;
    manual_or_number: number | null;
    payment: BoothVerifiedSalePayment;
    lines: BoothSaleLine[];
    total_php: string;
  }>;
  sales_totals: {
    live_sales_php: string;
    manual_sales_php: string;
    gross_sales_php: string;
  };
  manual_or_books: Array<{
    id: string;
    series_prefix: string;
    start_number: number;
    end_number: number;
    voided_receipts: BoothManualOrVoid[];
    missing_numbers: number[];
    resolved_exceptions: BoothManualOrException[];
    reconciliation: BoothManualOrReconciliation | null;
  }>;
  verified_returns: Array<{
    id: string;
    posted_at: string;
    lines: BoothReturnLine[];
  }>;
  open_damage_or_variance_adj_ids: string[];
  float_movements: Array<{
    id: string;
    direction: BoothFloatDirection;
    amount_php: string;
    transferred_at: string;
    revenue_recognized_php: '0.00';
  }>;
  verified_remittances: Array<{
    id: string;
    channel: PaymentChannel;
    amount_php: string;
    verified_at: string;
    verified_by: string;
  }>;
  closure_ready: boolean;
  closure_blockers: BoothClosureBlocker[];
  cash_reconciliation: BoothCashReconciliationSummary | null;
}

export interface BoothsReport {
  chapter_id: string;
  date_from: string;
  date_to: string;
  generated_at: string;
  currency: 'PHP';
  business_timezone: 'Asia/Manila';
  booths: BoothReportRow[];
  stock_units: Array<{ variant_id: string; unit: string }>;
}

export interface Stage4FinanceReportExtension {
  booth_reconciliation_deferred_to_stage4: boolean;
  business_timezone?: 'Asia/Manila';
  booth_sales_totals?: {
    live_sales_php: string;
    manual_sales_php: string;
    gross_sales_php: string;
  };
  booth_executed_refunds_php?: string;
  booth_verified_cash_remittances_php?: string;
  booth_verified_gcash_remittances_php?: string;
  financial_resolutions?: Array<{
    id: string;
    source_kind: FinancialResolutionSourceKind;
    adj_id: string | null;
    obligation_id: string | null;
    so_id: string | null;
    booth_id: string | null;
    resolution_mode: FinancialResolutionMode;
    status: FinancialResolutionStatus;
    amount_php: string;
    approved_at: string | null;
    executed_at: string | null;
    refund: FinancialResolution['refund'];
    credit: FinancialResolution['credit'];
    payment: FinancialResolution['payment'];
    refund_coverage_adjustment: {
      adjusted_amount_php: string;
      remaining_unconsumed_credit_php: string;
    } | null;
  }>;
  financial_obligations?: Array<{
    obligation_id: string;
    so_id: string;
    status: 'pending_stage4_resolution' | 'resolved';
    blocks_so_closure: boolean;
    financial_resolution_id: string | null;
    supplier_followup_ids: string[];
  }>;
}

export interface ControlReportStage4Response {
  metadata: {
    report_kind: 'control';
    chapter_id: string;
    chapter_name: string;
    currency_code: 'PHP';
    currency_label: string;
    generated_at: string;
    filters: {
      date_from: string;
      date_to: string;
      item_id: string | null;
      variant_id: string | null;
      location_id: string | null;
      status: string;
    };
  };
  donation_restrictions: Array<Record<string, unknown>>;
  restriction_resolutions: Array<Record<string, unknown>>;
  overdue_exceptions: Array<Record<string, unknown>>;
  audit_history: Array<Record<string, unknown>>;
  totals: Record<string, number | string>;
  page: CursorPage;
  business_timezone: 'Asia/Manila';
  adjs: Array<{
    id: string;
    adj_kind: AdjKind;
    reference_number: string | null;
    status: AdjStatus;
    reason: string;
    prepared_by: AdjActorSummary;
    affected_custodian_user_ids: string[];
    material_version: number;
    approval_route: AdjApprovalRoute;
    posted_at: string | null;
    updated_at: string;
    quarantine_dispositions: AdjQuarantineDisposition[];
  }>;
  gov06_approvals: Array<{
    adj_id: string;
    material_version: number;
    slot: 'chapter_head' | 'finance' | 'independent_co_approver';
    actor_id: string;
    approved_at: string;
  }>;
  physical_counts: Array<{
    id: string;
    booth_id: string;
    counted_at: string;
    recorded_by: string;
    lines: BoothCountLine[];
  }>;
  supplier_followups: Array<{
    id: string;
    kind: SupplierFollowupKind;
    adj_id: string | null;
    obligation_id: string | null;
    repf_id: string | null;
    po_id: string | null;
    status: SupplierFollowupStatus;
    prepared_by: string;
    updated_at: string;
    last_contact: string | null;
    resolution: SupplierFollowup['resolution'];
  }>;
  stock_units: Array<{ variant_id: string; unit: string }>;
  ipc_count_history: Array<{
    id: string;
    reference: string | null;
    revision: number;
    material_version: number;
    state: 'draft' | 'awaiting_authorization' | 'authorized' | 'posted';
    counts: Array<{
      actor_id: string;
      material_version: number;
      counted_at: string | null;
      completed: boolean;
      signed_at: string | null;
      entries: Array<{
        ipc_line_id: string;
        quantity: string | null;
        condition: 'usable' | 'damaged' | 'rejected' | null;
        notes: string | null;
      }>;
    }>;
    lines: Array<{
      line_id: string;
      variant_id: string;
      historical_variant_label: string;
      location_id: string;
      unit: string;
    }>;
  }>;
}

export type BoothOperationName =
  | 'createBooth'
  | 'replaceBooth'
  | 'submitBooth'
  | 'approveBoothOperational'
  | 'approveBoothFinancial'
  | 'returnBoothForRevision'
  | 'reviseBooth'
  | 'cancelBooth'
  | 'closeBooth'
  | 'prepareBoothCheckout'
  | 'matchBoothCheckoutAcknowledgment'
  | 'postBoothCheckout'
  | 'cancelBoothCheckout'
  | 'recordBoothLiveSale'
  | 'allocateBoothManualOrBook'
  | 'voidBoothManualOrReceipt'
  | 'reconcileBoothManualOrBook'
  | 'recordBoothManualSale'
  | 'recordBoothFloatMovement'
  | 'recordBoothClosingCount'
  | 'prepareBoothReturn'
  | 'matchBoothReturnAcknowledgment'
  | 'postBoothReturn'
  | 'cancelBoothReturn'
  | 'recordBoothRemittance'
  | 'recordBoothCloseoutReview';

export type AdjOperationName =
  | 'createAdj'
  | 'replaceAdj'
  | 'submitAdj'
  | 'recordAdjInspection'
  | 'recordAdjRecount'
  | 'approveAdj'
  | 'returnAdjForRevision'
  | 'rejectAdj'
  | 'reviseAdj'
  | 'postAdj'
  | 'prepareAdjReplacementHandover'
  | 'matchAdjReplacementAcknowledgment'
  | 'postAdjReplacementHandover'
  | 'recordAdjQuarantineDisposition'
  | 'cancelAdj';

export type FinanceOperationName =
  | 'issueSalesInvoice'
  | 'recordSalesInvoiceAdjustment'
  | 'recordPaymentSubmission'
  | 'verifyPaymentAndIssueOr'
  | 'rejectPaymentSubmission'
  | 'allocatePaymentCredit'
  | 'approveBackorderProcurementCost'
  | 'resolveBackorderCostExceedance'
  | 'createFinancialResolution'
  | 'approveFinancialResolution'
  | 'rejectFinancialResolution'
  | 'executeFinancialResolution'
  | 'collectUnequalExchangePayment';

export type ProcurementOperationName =
  | 'createRepf'
  | 'replaceRepf'
  | 'submitRepf'
  | 'reviewRepfBudget'
  | 'resumeRepfReview'
  | 'reviseRepf'
  | 'cancelRepf'
  | 'createRepfQuotation'
  | 'replaceRepfQuotation'
  | 'deleteRepfQuotation'
  | 'recordSupplierSelection'
  | 'createPurchaseOrder'
  | 'replacePurchaseOrder'
  | 'submitPurchaseOrder'
  | 'approvePurchaseOrder'
  | 'returnPurchaseOrder'
  | 'rejectPurchaseOrder'
  | 'recordPurchaseOrderAcknowledgment'
  | 'proposePurchaseOrderAmendment'
  | 'approvePurchaseOrderAmendment'
  | 'closeShortPurchaseOrder'
  | 'cancelPurchaseOrder'
  | 'createSupplierFollowup'
  | 'recordSupplierFollowupContact'
  | 'resolveSupplierFollowup';

export interface BoothOperationReceipt<T = unknown> {
  operation_id: string;
  chapter_id: string;
  actor_id: string;
  operation_name: BoothOperationName;
  action_key: string;
  resource_kind: string;
  resource_id: string;
  committed_version: number;
  committed_material_version: number | null;
  status_code: 200 | 201;
  committed_at: string;
  outcome: 'committed';
  result: T;
}

export interface AdjOperationReceipt {
  operation_id: string;
  chapter_id: string;
  actor_id: string;
  operation_name: AdjOperationName;
  action_key: string;
  resource_kind: 'adj';
  resource_id: string;
  committed_version: number;
  committed_material_version: number;
  status_code: 200 | 201;
  committed_at: string;
  outcome: 'committed';
  result: Adj;
}

export interface FinanceOperationReceipt<T = FinancialResolution> {
  operation_id: string;
  chapter_id: string;
  actor_id: string;
  operation_name: FinanceOperationName;
  action_key: string;
  resource_kind: string;
  resource_id: string;
  committed_version: number;
  committed_material_version: number | null;
  status_code: 200 | 201;
  committed_at: string;
  outcome: 'committed';
  result: T;
}

export interface ProcurementOperationReceipt<T = SupplierFollowup> {
  operation_id: string;
  chapter_id: string;
  actor_id: string;
  operation_name: ProcurementOperationName;
  action_key: string;
  resource_kind: string;
  resource_id: string;
  committed_version: number;
  committed_material_version: number | null;
  status_code: 200 | 201;
  committed_at: string;
  outcome: 'committed';
  result: T;
}

export interface Stage4ConflictPayload<T = unknown> {
  request_id: string;
  error: {
    code: string;
    message: string;
  };
  failed_intent_committed: false;
  current: T | null;
  setup_blockers: SettingBlocker[];
  closure_blockers?: BoothClosureBlocker[];
}

export interface Stage4PagedResult<T> {
  data: T[];
  page: CursorPage;
}

export type Stage4Alert = OfficerAlert;
export type Stage4Duty = Stage2Duty;
export type Stage4EvidencePurpose = AllEvidencePurpose;
