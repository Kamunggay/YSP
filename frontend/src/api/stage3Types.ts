import type {
  AllEvidencePurpose,
  ProcurementActor,
  Stage2EvidenceByteBinding,
  Stage2EvidenceMatchAcknowledgment,
  Stage2EvidenceSnapshot,
} from './stage2Types.ts';
import type { CursorPage, SettingBlocker } from './types.ts';

export type Stage3EvidencePurpose =
  | 'payment_submission_proof'
  | 'payment_verification_proof'
  | 'customer_dr_acknowledgment'
  | 'so_buyer_acceptance_evidence';

export type BuyerType = 'member' | 'external';
export type BuyerStatus = 'active' | 'archived';

export interface Buyer {
  id: string;
  chapter_id: string;
  status: BuyerStatus;
  buyer_type: BuyerType;
  display_name: string;
  organization_name: string | null;
  contact_person: string | null;
  phone: string | null;
  email: string | null;
  address: string | null;
  member_reference: string | null;
  notes: string | null;
  login_account_supported: false;
  snapshot_on_downstream_records: true;
  version: number;
  material_version: number;
  created_by: ProcurementActor;
  updated_by: ProcurementActor;
  created_at: string;
  updated_at: string;
}

export interface BuyerSnapshot {
  buyer_id: string;
  buyer_material_version: number;
  buyer_type: BuyerType;
  display_name: string;
  organization_name: string | null;
  contact_person: string | null;
  phone: string | null;
  email: string | null;
  address: string | null;
  member_reference: string | null;
  login_account_supported: false;
}

export interface CreateBuyerRequest {
  buyer_type: BuyerType;
  display_name: string;
  organization_name: string | null;
  contact_person: string | null;
  phone: string | null;
  email: string | null;
  address: string | null;
  member_reference: string | null;
  notes: string | null;
}

export interface ReplaceBuyerRequest extends CreateBuyerRequest {
  expected_version: number;
  expected_material_version: number;
  status: BuyerStatus;
}

export interface BuyerCandidate {
  buyer_id: string;
  chapter_id: string;
  buyer_type: BuyerType;
  display_name: string;
  organization_name: string | null;
  contact_person: string | null;
  phone: string | null;
  email: string | null;
  member_reference: string | null;
  material_version: number;
  login_account_supported: false;
}

export type PaymentChannel = 'cash' | 'gcash';
export type PaymentAccountChannelFilter = 'all' | 'cash' | 'gcash';

export type SalesInvoiceEligibleFor = 'payment' | 'adjust' | 'print';
export type PaymentEligibleFor = 'verify' | 'reject' | 'allocate' | 'print';
export type CustomerReleaseEligibleFor = 'revise' | 'acknowledge' | 'post' | 'cancel' | 'reconcile';

export interface PaymentAccountCandidate {
  payment_account_id: string;
  chapter_id: string;
  policy_id: string;
  policy_version: number;
  channel: PaymentChannel;
  account_code: string;
  label: string;
  treasury_or_account_holder: string;
  masked_account_number: string | null;
  active: true;
}

export interface EvidenceCandidateAttachment {
  attachment_id: string;
  position: number;
  media_type: 'application/pdf' | 'image/png' | 'image/jpeg';
  byte_length: number;
  sha256: string;
}

export interface EvidenceCandidate {
  evidence_id: string;
  chapter_id: string;
  target: {
    purpose: AllEvidencePurpose;
    record_id: string;
  };
  version_id: string;
  version: number;
  technical_state: 'ready';
  uploaded_by: string;
  uploaded_by_name: string;
  uploaded_by_public_id: string;
  uploaded_at: string;
  replacement_reason: string | null;
  attachments: EvidenceCandidateAttachment[];
}

export type SalesOperationName =
  | 'createBuyer'
  | 'replaceBuyer'
  | 'createSalesOrder'
  | 'replaceSalesOrder'
  | 'submitSalesOrder'
  | 'reviewSalesOrder'
  | 'reviseSalesOrder'
  | 'reserveSalesOrderStock'
  | 'recordSalesOrderAcceptance'
  | 'recordSalesOrderCommunication'
  | 'cancelSalesOrder';

export type SalesOrderStatus =
  | 'draft'
  | 'pending_review'
  | 'returned_for_revision'
  | 'approved'
  | 'partially_fulfilled'
  | 'fulfilled'
  | 'canceled'
  | 'closed';

export type SalesOrderEligibleFor = 'review' | 'reserve' | 'acceptance' | 'invoice' | 'payment';

export type SalesOrderLineDemandState =
  | 'unsplit'
  | 'reserved_unpaid'
  | 'reserved_paid_protected'
  | 'payment_hold_reservation_expired'
  | 'backorder_pending_cost'
  | 'backorder_cost_review_required'
  | 'backorder_awaiting_acceptance'
  | 'backorder_awaiting_deposit'
  | 'backorder_funded'
  | 'backorder_replenished_protected'
  | 'backorder_unfunded_lapsed'
  | 'fulfilled'
  | 'canceled';

export type SalesOrderKind = 'standard' | 'preorder';
export type SoReviewDecision = 'approve' | 'return';
export type SoAcceptanceDecision = 'full' | 'partial' | 'backorder' | 'decline';
export type SoCommunicationChannel = 'in_person' | 'phone' | 'sms' | 'email' | 'chat';
export type SoCommunicationPurpose =
  | 'shortage_lead_time_notice'
  | 'payment_hold_notice'
  | 'reservation_expiry_notice'
  | 'overdue_pickup_followup'
  | 'general_followup';
export type SoCommunicationOutcome =
  | 'reached_confirmed'
  | 'reached_pending_decision'
  | 'unreachable_no_answer'
  | 'message_sent';

export interface SoReservationLotInterval {
  lot_id: string;
  basis_segment_id: string;
  offset_quantity: string;
  quantity: string;
}

export type SoReservationStatus =
  | 'reserved_unpaid'
  | 'reserved_paid_protected'
  | 'backorder_replenished_protected'
  | 'payment_hold_reservation_expired'
  | 'released'
  | 'consumed';

export interface SoStockReservation {
  reservation_id: string;
  so_id: string;
  so_line_id: string;
  variant_id: string;
  unit_id: string;
  quantity_scale: number;
  status: SoReservationStatus;
  quantity: string;
  consumed_quantity: string;
  released_quantity: string;
  intervals: SoReservationLotInterval[];
  source_lot_condition: 'usable';
  source_lot_custody: 'stockroom';
  excluded_non_saleable_lot_ids: string[];
  rsv_01_expires_at: string | null;
  created_at: string;
  updated_at: string;
}

export type FinancialResolutionObligationKind =
  | 'partial_deposit_unfunded_lapse'
  | 'late_payment_no_stock'
  | 'funded_so_cancellation'
  | 'excess_credit_balance';

export interface FinancialResolutionObligation {
  obligation_id: string;
  chapter_id: string;
  so_id: string;
  so_line_id: string | null;
  status: 'pending_stage4_resolution';
  kind: FinancialResolutionObligationKind;
  amount_php: string;
  or_ids: string[];
  repf_id: string | null;
  po_id: string | null;
  linked_demand_canceled: boolean;
  blocks_so_closure: true;
  read_only_in_stage3: true;
  reason: string;
  created_at: string;
}

export interface SalesOrderLine {
  id: string;
  line_number: number;
  variant_id: string;
  unit_id: string;
  quantity_scale: number;
  ordered_quantity: string;
  reserved_quantity: string;
  shortage_quantity: string;
  accepted_backorder_quantity: string;
  fulfilled_quantity: string;
  canceled_quantity: string;
  demand_state: SalesOrderLineDemandState;
  approved_unit_price_php: string | null;
  price_policy_id: string | null;
  price_policy_version: number | null;
  discount_percent: string;
  discount_reason: string | null;
  effective_unit_price_php: string | null;
  line_net_php: string | null;
  rsv_01_expires_at: string | null;
  rsv_04_funding_expires_at: string | null;
  notes: string | null;
}

export interface SalesOrderAcceptanceSummary {
  decision: SoAcceptanceDecision;
  accepted_at: string;
  channel: SoCommunicationChannel;
  recorded_by: ProcurementActor;
  evidence_binding: Stage2EvidenceMatchAcknowledgment | null;
  notes: string | null;
}

export interface SalesOrder {
  id: string;
  chapter_id: string;
  so_reference: string | null;
  buyer_id: string;
  buyer_snapshot: BuyerSnapshot;
  order_kind: SalesOrderKind;
  status: SalesOrderStatus;
  version: number;
  material_version: number;
  pickup_deadline_at: string | null;
  currency: 'PHP';
  gross_total_php: string | null;
  discount_total_php: string | null;
  net_total_php: string | null;
  price_policy_status: 'unpriced' | 'bound_from_stage1_price';
  so_sales_policy_id: string | null;
  so_sales_policy_version: number | null;
  prepared_by: ProcurementActor;
  reviewed_by: ProcurementActor | null;
  reviewed_at: string | null;
  review_decision: SoReviewDecision | null;
  review_reason: string | null;
  canceled_by: ProcurementActor | null;
  canceled_at: string | null;
  cancellation_reason: string | null;
  acceptance_summary: SalesOrderAcceptanceSummary | null;
  lines: SalesOrderLine[];
  reservations: SoStockReservation[];
  financial_resolution_status: 'none' | 'pending_stage4_resolution';
  blocks_so_closure: boolean;
  financial_resolution_obligations: FinancialResolutionObligation[];
  notes: string | null;
  created_at: string;
  updated_at: string;
}

export interface SalesOrderLineInput {
  variant_id: string;
  unit_id: string;
  ordered_quantity: string;
  discount_percent: string;
  discount_reason: string | null;
  notes: string | null;
}

export interface CreateSalesOrderRequest {
  buyer_id: string;
  buyer_material_version: number;
  order_kind: SalesOrderKind;
  pickup_deadline_at: string | null;
  lines: SalesOrderLineInput[];
  notes: string | null;
}

export interface ReplaceSalesOrderRequest extends CreateSalesOrderRequest {
  expected_version: number;
  expected_material_version: number;
}

export interface SubmitSalesOrderRequest {
  expected_version: number;
  expected_material_version: number;
  notes: string | null;
}

export interface ReviewSalesOrderRequest {
  expected_version: number;
  expected_material_version: number;
  decision: SoReviewDecision;
  reason: string | null;
}

export interface ReviseSalesOrderRequest {
  expected_version: number;
  expected_material_version: number;
  reason: string | null;
}

export interface SoReservationTargetLine {
  so_line_id: string;
  preferred_lot_ids: string[];
}

export interface ReserveSalesOrderStockRequest {
  expected_version: number;
  expected_material_version: number;
  mode: 'deterministic' | 'targeted';
  targets: SoReservationTargetLine[];
}

export interface SoLineAcceptanceDecision {
  so_line_id: string;
  accepted_available_quantity: string;
  accepted_backorder_quantity: string;
  declined_quantity: string;
}

export interface RecordSalesOrderAcceptanceRequest {
  expected_version: number;
  expected_material_version: number;
  decision: SoAcceptanceDecision;
  accepted_at: string;
  channel: SoCommunicationChannel;
  evidence_id: string | null;
  evidence_version_id: string | null;
  evidence_sha256: string | null;
  line_decisions: SoLineAcceptanceDecision[];
  notes: string | null;
}

export interface CancelSalesOrderRequest {
  expected_version: number;
  expected_material_version: number;
  reason: string;
  cancel_line_ids: string[] | null;
}

export interface SalesOrderCommunication {
  id: string;
  chapter_id: string;
  so_id: string;
  channel: SoCommunicationChannel;
  purpose: SoCommunicationPurpose;
  outcome: SoCommunicationOutcome;
  communicated_at: string;
  officer: ProcurementActor;
  summary: string;
  next_follow_up_at: string | null;
  clears_expiry_alert: boolean;
  version: number;
  material_version: number;
  created_at: string;
}

export interface RecordSalesOrderCommunicationRequest {
  expected_so_version: number;
  channel: SoCommunicationChannel;
  purpose: SoCommunicationPurpose;
  outcome: SoCommunicationOutcome;
  communicated_at: string;
  summary: string;
  next_follow_up_at: string | null;
}

export interface SalesOrderHistoryEntry {
  id: string;
  version: number;
  material_version: number;
  action: string;
  from_status: SalesOrderStatus | null;
  to_status: SalesOrderStatus;
  actor: ProcurementActor;
  reason: string | null;
  so_reference: string | null;
  occurred_at: string;
}

export interface SalesOrderRelatedRecord {
  kind:
    | 'buyer'
    | 'so_reservation'
    | 'sales_invoice'
    | 'payment'
    | 'official_receipt'
    | 'customer_release'
    | 'repf'
    | 'purchase_order'
    | 'financial_resolution_obligation';
  id: string;
  so_line_id: string | null;
  reference: string | null;
  material_version: number;
  state: string;
  linked_demand_canceled: boolean;
}

export interface SalesOperationReceipt<T = Buyer | SalesOrder | SalesOrderCommunication> {
  operation_id: string;
  chapter_id: string;
  actor_id: string;
  operation_name: SalesOperationName;
  action_key: string;
  resource_kind: 'buyer' | 'sales_order' | 'sales_order_communication';
  resource_id: string;
  committed_version: number;
  committed_material_version: number;
  status_code: 200 | 201;
  committed_at: string;
  outcome: 'committed';
  result: T;
}

/* ==================== Ticket 03/04: SI, Payments/OR & Backorder Cost Gate ==================== */

export type SalesInvoiceStatus = 'issued' | 'adjusted';
export type SalesInvoiceAdjustmentKind =
  | 'unfunded_backorder_lapse'
  | 'partial_cancellation'
  | 'full_cancellation';

export interface SalesInvoiceLine {
  id: string;
  so_line_id: string;
  line_number: number;
  variant_id: string;
  unit_id: string;
  quantity_scale: number;
  ordered_quantity: string;
  available_quantity: string;
  backordered_quantity: string;
  approved_unit_price_php: string;
  discount_percent: string;
  discount_amount_php: string;
  effective_unit_price_php: string;
  line_gross_php: string;
  line_net_php: string;
}

export interface SalesInvoiceAdjustmentLine {
  si_line_id: string;
  so_line_id: string;
  quantity_reduced: string;
  adjustment_amount_php: string;
}

export interface SalesInvoiceAdjustment {
  id: string;
  si_id: string;
  adjustment_number: number;
  kind: SalesInvoiceAdjustmentKind;
  reason: string;
  adjustment_amount_php: string;
  lines: SalesInvoiceAdjustmentLine[];
  recorded_by: ProcurementActor;
  recorded_at: string;
  immutable: true;
}

export interface SalesInvoice {
  id: string;
  chapter_id: string;
  so_id: string;
  so_reference: string;
  si_reference: string;
  status: SalesInvoiceStatus;
  version: number;
  material_version: number;
  currency: 'PHP';
  buyer_snapshot: BuyerSnapshot;
  original_invoice_total_php: string;
  adjustments_total_php: string;
  net_invoice_due_php: string;
  is_proof_of_payment: false;
  authorizes_release: false;
  lines: SalesInvoiceLine[];
  adjustments: SalesInvoiceAdjustment[];
  issued_by: ProcurementActor;
  issued_at: string;
  notes: string | null;
  updated_at: string;
}

export interface IssueSalesInvoiceRequest {
  expected_so_version: number;
  expected_so_material_version: number;
  notes: string | null;
}

export interface RecordSalesInvoiceAdjustmentRequest {
  expected_version: number;
  expected_material_version: number;
  kind: SalesInvoiceAdjustmentKind;
  reason: string;
  lines: Array<{
    si_line_id: string;
    quantity_reduced: string;
    adjustment_amount_php: string;
  }>;
}

export interface SalesInvoiceHistoryEntry {
  id: string;
  version: number;
  material_version: number;
  action: 'issued' | 'adjustment_recorded';
  from_status: SalesInvoiceStatus | null;
  to_status: SalesInvoiceStatus;
  actor: ProcurementActor;
  reason: string | null;
  si_reference: string;
  occurred_at: string;
}

export interface SalesInvoiceRelatedRecord {
  kind: 'sales_order' | 'payment' | 'official_receipt' | 'financial_resolution_obligation';
  id: string;
  reference: string | null;
  material_version: number;
  state: string;
}

export type PaymentStatus = 'pending_verification' | 'verified' | 'rejected';
export type PaymentAllocationPurpose = 'release_coverage' | 'procurement_funding';

export interface PaymentAccountSnapshot {
  payment_account_id: string;
  policy_id: string;
  policy_version: number;
  channel: PaymentChannel;
  account_code: string;
  label: string;
  treasury_or_account_holder: string;
  masked_account_number: string | null;
}

export interface PaymentCreditAllocation {
  allocation_id: string;
  payment_id: string;
  or_reference: string;
  so_id: string;
  so_line_id: string;
  purpose: PaymentAllocationPurpose;
  amount_php: string;
  consumed_release_coverage_php: string;
  unconsumed_release_coverage_php: string;
  counts_once_for_line_release_coverage: true;
  creates_second_payment: false;
  shared_with_other_lines: false;
  allocated_by: ProcurementActor;
  allocated_at: string;
  notes: string | null;
}

export interface PaymentLineDemandEffect {
  so_line_id: string;
  from_demand_state: SalesOrderLineDemandState;
  to_demand_state: SalesOrderLineDemandState;
}

export interface Payment {
  id: string;
  chapter_id: string;
  so_id: string;
  so_reference: string;
  si_id: string | null;
  buyer_snapshot: BuyerSnapshot;
  status: PaymentStatus;
  version: number;
  material_version: number;
  currency: 'PHP';
  channel: PaymentChannel;
  payment_account_snapshot: PaymentAccountSnapshot;
  amount_php: string;
  channel_transaction_reference: string | null;
  buyer_paid_at: string;
  actual_received_at: string | null;
  or_reference: string | null;
  direct_finance_cash_collection: boolean;
  independent_reconciliation_required: boolean;
  grants_credit_authority: boolean;
  grants_funding_authority: boolean;
  grants_release_authority: boolean;
  allocated_total_php: string;
  unallocated_credit_php: string;
  submission_evidence_binding: Stage2EvidenceMatchAcknowledgment | null;
  verification_evidence_binding: Stage2EvidenceMatchAcknowledgment | null;
  submitted_by: ProcurementActor;
  submitted_at: string;
  verified_by: ProcurementActor | null;
  verified_at: string | null;
  rejected_by: ProcurementActor | null;
  rejected_at: string | null;
  rejection_reason: string | null;
  allocations: PaymentCreditAllocation[];
  so_line_effects: PaymentLineDemandEffect[];
  notes: string | null;
  updated_at: string;
}

export interface RecordPaymentSubmissionRequest {
  so_id: string;
  payment_account_id: string;
  channel: PaymentChannel;
  amount_php: string;
  channel_transaction_reference: string | null;
  buyer_paid_at: string;
  direct_finance_cash_collection: boolean;
  evidence_id: string | null;
  evidence_version_id: string | null;
  evidence_sha256: string | null;
  notes: string | null;
}

export interface VerifyPaymentAndIssueOrRequest {
  expected_version: number;
  expected_material_version: number;
  payment_account_id: string;
  channel: PaymentChannel;
  verified_amount_php: string;
  channel_transaction_reference: string | null;
  actual_received_at: string;
  direct_finance_cash_self_verification: boolean;
  evidence_id: string | null;
  evidence_version_id: string | null;
  evidence_sha256: string | null;
  verification_notes: string | null;
}

export interface RejectPaymentSubmissionRequest {
  expected_version: number;
  expected_material_version: number;
  reason: string;
}

export interface AllocatePaymentCreditRequest {
  expected_version: number;
  expected_material_version: number;
  so_id: string;
  allocations: Array<{
    so_line_id: string;
    purpose: PaymentAllocationPurpose;
    amount_php: string;
    notes: string | null;
  }>;
}

export interface PaymentHistoryEntry {
  id: string;
  version: number;
  material_version: number;
  action:
    | 'submitted'
    | 'evidence_reuploaded'
    | 'verified_or_issued'
    | 'rejected'
    | 'credit_allocated';
  from_status: PaymentStatus | null;
  to_status: PaymentStatus;
  actor: ProcurementActor;
  reason: string | null;
  or_reference: string | null;
  occurred_at: string;
}

export interface PaymentRelatedRecord {
  kind:
    | 'sales_order'
    | 'sales_invoice'
    | 'customer_release'
    | 'repf'
    | 'financial_resolution_obligation';
  id: string;
  reference: string | null;
  material_version: number;
  state: string;
}

export interface SalesInvoiceBrief {
  id: string;
  si_reference: string;
  status: SalesInvoiceStatus;
  original_invoice_total_php: string;
  adjustments_total_php: string;
  net_invoice_due_php: string;
}

export interface VerifiedOfficialReceiptBrief {
  payment_id: string;
  or_reference: string;
  channel: PaymentChannel;
  amount_php: string;
  allocated_amount_php: string;
  unallocated_amount_php: string;
  actual_received_at: string;
  independent_reconciliation_required: boolean;
}

export interface SalesOrderLineFinancialSummary {
  so_line_id: string;
  line_number: number;
  variant_id: string;
  demand_state: SalesOrderLineDemandState;
  line_net_php: string;
  approved_procurement_cost_php: string | null;
  allocated_credit_php: string;
  procurement_funding_designated_php: string;
  release_coverage_consumed_php: string;
  release_coverage_available_php: string;
  isolated_to_line: true;
}

export interface SalesOrderFinancialSummary {
  so_id: string;
  chapter_id: string;
  so_reference: string | null;
  so_status: SalesOrderStatus;
  currency: 'PHP';
  sales_invoice: SalesInvoiceBrief | null;
  net_invoice_due_php: string;
  pending_unverified_amount_php: string;
  total_verified_received_php: string;
  total_allocated_credit_php: string;
  total_unallocated_credit_php: string;
  total_procurement_funding_designated_php: string;
  total_release_coverage_consumed_php: string;
  total_release_coverage_available_php: string;
  remaining_balance_due_php: string;
  verified_official_receipts: VerifiedOfficialReceiptBrief[];
  lines: SalesOrderLineFinancialSummary[];
  financial_resolution_obligations: FinancialResolutionObligation[];
}

export interface ApproveBackorderProcurementCostRequest {
  expected_version: number;
  expected_material_version: number;
  so_line_id: string;
  estimated_procurement_cost_php: string;
  cost_basis_notes: string;
  supplier_quote_reference: string | null;
}

export type BackorderCostExceedanceDecision =
  | 'revise_terms_require_fresh_buyer_acceptance'
  | 'cancel_backorder_line';

export interface ResolveBackorderCostExceedanceRequest {
  expected_version: number;
  expected_material_version: number;
  so_line_id: string;
  decision: BackorderCostExceedanceDecision;
  revised_unit_price_php: string | null;
  revised_price_policy_id: string | null;
  revised_price_policy_version: number | null;
  reason: string;
}

export interface BackorderCostDecision {
  id: string;
  chapter_id: string;
  so_id: string;
  so_reference: string;
  so_line_id: string;
  so_status: SalesOrderStatus;
  so_preparer_user_id: string;
  from_demand_state: SalesOrderLineDemandState;
  to_demand_state: SalesOrderLineDemandState;
  agreed_selling_amount_php: string;
  estimated_procurement_cost_php: string;
  cost_exceeds_agreed_selling_amount: boolean;
  deposit_request_permitted: boolean;
  repf_funding_gate_eligible: boolean;
  resolution_action: BackorderCostExceedanceDecision | null;
  revised_unit_price_php: string | null;
  revised_line_net_php: string | null;
  requires_fresh_buyer_acceptance: boolean;
  rsv_04_funding_expires_at: string | null;
  cost_basis_notes: string;
  supplier_quote_reference: string | null;
  resolution_reason: string | null;
  approved_by: ProcurementActor;
  approved_at: string;
  resolved_by: ProcurementActor | null;
  resolved_at: string | null;
  version: number;
  material_version: number;
}

export type FinanceOperationName =
  | 'issueSalesInvoice'
  | 'recordSalesInvoiceAdjustment'
  | 'recordPaymentSubmission'
  | 'verifyPaymentAndIssueOr'
  | 'rejectPaymentSubmission'
  | 'allocatePaymentCredit'
  | 'approveBackorderProcurementCost'
  | 'resolveBackorderCostExceedance';

export interface FinanceOperationReceipt<
  T = SalesInvoice | Payment | BackorderCostDecision,
> {
  operation_id: string;
  chapter_id: string;
  actor_id: string;
  operation_name: FinanceOperationName;
  action_key: string;
  resource_kind: 'sales_invoice' | 'payment' | 'backorder_cost_decision';
  resource_id: string;
  committed_version: number;
  committed_material_version: number;
  status_code: 200 | 201;
  committed_at: string;
  outcome: 'committed';
  result: T;
}

/* ==================== Ticket 05: Covered Signed Customer Releases ==================== */

export type CustomerReleaseStatus =
  | 'prepared'
  | 'acknowledged'
  | 'invalidated'
  | 'posted'
  | 'canceled';

export type CustomerReleaseHandoverFence =
  | 'none'
  | 'unresolved'
  | 'retry_authorized'
  | 'committed';

export type CustomerReleaseAcknowledgmentMode = 'canvas_signature' | 'signed_paper_scan';
export type CustomerReleaseAttachmentMediaType = 'image/png' | 'image/jpeg' | 'application/pdf';
export type CustomerReleaseRecipientRelationship = 'buyer_self' | 'authorized_representative';
export type CustomerReleaseReconciliationFinding =
  | 'no_handover'
  | 'handed_over_unposted'
  | 'committed'
  | 'disputed';

export interface CustomerReleaseCanvasStrokeMetadata {
  stroke_count: number;
  point_count: number;
  canvas_width_px: number;
  canvas_height_px: number;
  captured_duration_ms: number;
  ink_coverage_ratio: number;
}

export interface CustomerReleaseLineSelectionInput {
  so_line_id: string;
  reservation_id: string;
  release_quantity: string;
  intervals: SoReservationLotInterval[];
}

export interface PrepareCustomerReleaseRequest {
  expected_so_version: number;
  expected_so_material_version: number;
  recipient_name: string;
  recipient_relationship: CustomerReleaseRecipientRelationship;
  recipient_id_presented: string | null;
  handed_over_at: string | null;
  acknowledged_at: string | null;
  recipient_accepts_partial: boolean;
  lines: CustomerReleaseLineSelectionInput[];
  notes: string | null;
}

export interface ReviseCustomerReleaseRequest extends PrepareCustomerReleaseRequest {
  expected_version: number;
  expected_material_version: number;
  reason: string;
}

export interface CancelCustomerReleaseRequest {
  expected_version: number;
  expected_material_version: number;
  reason: string;
}

export interface MatchCustomerReleaseAcknowledgmentRequest {
  expected_version: number;
  expected_material_version: number;
  expected_snapshot: Stage2EvidenceSnapshot;
  evidence: Stage2EvidenceByteBinding;
  capture_mode: CustomerReleaseAcknowledgmentMode;
  attachment_media_type: CustomerReleaseAttachmentMediaType;
  canvas_stroke_metadata: CustomerReleaseCanvasStrokeMetadata | null;
  handed_over_at: string;
  acknowledged_at: string;
  matches_recipient_proof: true;
}

export interface PostCustomerReleaseRequest {
  expected_version: number;
  expected_material_version: number;
  expected_so_version: number;
  expected_so_material_version: number;
  acknowledgment_id: string;
}

export interface RecordCustomerReleaseReconciliationRequest {
  expected_version: number;
  finding: CustomerReleaseReconciliationFinding;
  reason: string;
  evidence: Stage2EvidenceByteBinding | null;
}

export interface CustomerReleaseMaterialLine {
  so_line_id: string;
  reservation_id: string;
  reservation_status: 'reserved_paid_protected' | 'backorder_replenished_protected';
  variant_id: string;
  unit_id: string;
  quantity_scale: number;
  historical_variant_label: string;
  location_id: string;
  intervals: SoReservationLotInterval[];
  release_quantity: string;
  effective_unit_price_php: string;
  batch_line_merchandise_value_php: string;
}

export interface CustomerReleaseEvidenceMaterial {
  chapter_id: string;
  release_id: string;
  dr_reference: string;
  dr_reference_policy_id: string;
  dr_reference_policy_version: number;
  so_id: string;
  so_reference: string;
  so_material_version: number;
  buyer_snapshot: BuyerSnapshot;
  issuing_officer: ProcurementActor;
  recipient_name: string;
  recipient_relationship: CustomerReleaseRecipientRelationship;
  recipient_id_presented: string | null;
  lines: CustomerReleaseMaterialLine[];
  total_merchandise_value_php: string;
  recipient_accepts_partial: boolean;
}

export interface CustomerReleaseAcknowledgment {
  acknowledgment_id: string;
  capture_mode: CustomerReleaseAcknowledgmentMode;
  attachment_media_type: CustomerReleaseAttachmentMediaType;
  evidence_binding: Stage2EvidenceMatchAcknowledgment;
  canvas_stroke_metadata: CustomerReleaseCanvasStrokeMetadata | null;
  recipient_name: string;
  handed_over_at: string;
  acknowledged_at: string;
}

export interface CustomerReleaseLineCoverage {
  so_line_id: string;
  batch_line_merchandise_value_php: string;
  unconsumed_allocated_credit_php: string;
  consumed_coverage_php: string;
  source_allocation_ids: string[];
  includes_procurement_funding_credit: boolean;
  double_charged: false;
  cross_line_credit_used: false;
  invoice_or_unverified_only: false;
}

export interface CustomerReleaseMovement {
  id: string;
  chapter_id: string;
  release_id: string;
  dr_reference: string;
  release_material_version: number;
  so_id: string;
  so_line_id: string;
  reservation_id: string;
  kind: 'customer_release';
  direction: 'out';
  variant_id: string;
  unit_id: string;
  location_id: string;
  intervals: SoReservationLotInterval[];
  quantity: string;
  handed_over_at: string;
  posted_at: string;
  posted_by: ProcurementActor;
}

export interface CustomerReleaseLineOutcome {
  so_line_id: string;
  reservation_id: string;
  variant_id: string;
  released_quantity: string;
  so_line_fulfilled_quantity_after: string;
  so_line_remaining_quantity_after: string;
  from_demand_state: SalesOrderLineDemandState;
  to_demand_state: SalesOrderLineDemandState;
  consumed_coverage_php: string;
  remaining_line_coverage_php: string;
  stock_lot_ids: string[];
}

export interface CustomerReleaseRopRefresh {
  variant_id: string;
  on_hand_after: string;
  available_to_allocate_after: string;
  rop_threshold: string | null;
  below_rop_after: boolean;
}

export interface CustomerReleasePostingOutcome {
  posting_id: string;
  release_id: string;
  so_id: string;
  so_status_before: SalesOrderStatus;
  so_status_after: SalesOrderStatus;
  so_version_after: number;
  acknowledgment_id: string;
  posted_at: string;
  posted_by: ProcurementActor;
  rop_visibility_refreshed: true;
  movements: CustomerReleaseMovement[];
  line_outcomes: CustomerReleaseLineOutcome[];
  rop_snapshots: CustomerReleaseRopRefresh[];
}

export interface CustomerReleaseReconciliation {
  reconciliation_id: string;
  release_id: string;
  observed_by: ProcurementActor;
  observed_at: string;
  finding: CustomerReleaseReconciliationFinding;
  reason: string;
  evidence: Stage2EvidenceByteBinding | null;
  accepted_post_operation_id: string | null;
  retry_permitted: boolean;
  inventory_delta: 'none';
}

export interface CustomerReleaseReconciliationView {
  release_id: string;
  dr_reference: string;
  status: CustomerReleaseStatus;
  handover_fence: CustomerReleaseHandoverFence;
  latest_reconciliation: CustomerReleaseReconciliation | null;
  entries: CustomerReleaseReconciliation[];
}

export interface CustomerRelease {
  id: string;
  chapter_id: string;
  so_id: string;
  so_reference: string;
  dr_reference: string;
  version: number;
  material_version: number;
  status: CustomerReleaseStatus;
  handover_fence: CustomerReleaseHandoverFence;
  buyer_snapshot: BuyerSnapshot;
  material: CustomerReleaseEvidenceMaterial;
  snapshot: Stage2EvidenceSnapshot;
  handed_over_at: string | null;
  acknowledged_at: string | null;
  acknowledgment: CustomerReleaseAcknowledgment | null;
  line_coverages: CustomerReleaseLineCoverage[];
  total_merchandise_value_php: string;
  total_consumed_coverage_php: string;
  posting: CustomerReleasePostingOutcome | null;
  reconciliation: CustomerReleaseReconciliation | null;
  canceled_by: ProcurementActor | null;
  canceled_at: string | null;
  cancellation_reason: string | null;
  notes: string | null;
  created_by: ProcurementActor;
  created_at: string;
  updated_at: string;
  setup_blockers: SettingBlocker[];
}

export interface CustomerReleaseHistoryEntry {
  id: string;
  version: number;
  material_version: number;
  action:
    | 'prepared'
    | 'revised'
    | 'acknowledgment_matched'
    | 'acknowledgment_invalidated'
    | 'posted'
    | 'canceled'
    | 'reconciled';
  from_status: CustomerReleaseStatus | null;
  to_status: CustomerReleaseStatus;
  actor: ProcurementActor;
  reason: string | null;
  dr_reference: string;
  occurred_at: string;
}

export interface CustomerReleaseRelatedRecord {
  kind:
    | 'sales_order'
    | 'sales_invoice'
    | 'payment'
    | 'stock_lot'
    | 'evidence'
    | 'financial_resolution_obligation';
  id: string;
  reference: string | null;
  material_version: number;
  state: string;
}

export type CustomerReleaseOperationName =
  | 'prepareCustomerRelease'
  | 'reviseCustomerRelease'
  | 'cancelCustomerRelease'
  | 'matchCustomerReleaseAcknowledgment'
  | 'postCustomerRelease'
  | 'recordCustomerReleaseReconciliation';

export interface CustomerReleaseOperationReceipt {
  operation_id: string;
  chapter_id: string;
  actor_id: string;
  operation_name: CustomerReleaseOperationName;
  action_key: string;
  resource_kind: 'customer_release';
  resource_id: string;
  committed_version: number;
  committed_material_version: number;
  status_code: 200 | 201;
  committed_at: string;
  outcome: 'committed';
  result: CustomerRelease;
}

/* ==================== Ticket 06: Track 1 Finance Reconciliation Report ==================== */

export interface FinanceReportReceipt {
  payment_id: string;
  or_reference: string;
  channel: PaymentChannel;
  amount_php: string;
  allocated_amount_php: string;
  unallocated_amount_php: string;
  actual_received_at: string;
  independent_reconciliation_required: boolean;
  payment_account_id: string;
}

export interface FinanceReportPostedRelease {
  id: string;
  dr_reference: string;
  posted_at: string;
  status: 'posted';
  release_coverage_consumed_php: string;
}

export interface FinanceReportOrder {
  so_id: string;
  buyer_id: string;
  so_reference: string | null;
  so_status: SalesOrderStatus;
  order_date: string;
  sales_invoice: SalesInvoiceBrief | null;
  verified_official_receipts: FinanceReportReceipt[];
  credit_allocations: PaymentCreditAllocation[];
  lines: SalesOrderLineFinancialSummary[];
  posted_customer_releases: FinanceReportPostedRelease[];
  remaining_balance_due_php: string;
  financial_resolution_obligations: FinancialResolutionObligation[];
}

export interface FinanceReport {
  chapter_id: string;
  date_from: string;
  date_to: string;
  generated_at: string;
  currency: 'PHP';
  booth_reconciliation_deferred_to_stage4: true;
  orders: FinanceReportOrder[];
  collections_by_channel: Array<{
    channel: PaymentChannel;
    receipt_count: number;
    collected_php: string;
  }>;
  collections_by_payment_account: Array<{
    payment_account_id: string;
    channel: PaymentChannel;
    receipt_count: number;
    collected_php: string;
  }>;
}

export interface Stage3PagedResult<T> {
  data: T[];
  page: CursorPage;
}

export interface Stage3ConflictPayload<T = unknown> {
  request_id: string;
  error: {
    code: string;
    message: string;
  };
  failed_intent_committed: false;
  current: T | null;
  setup_blockers: SettingBlocker[];
}
