import type { ChapterAccessSnapshot, ChapterActionAccess, ChapterContext } from './types.ts';

export function getActionAccess(access: ChapterAccessSnapshot | null, action: string): ChapterActionAccess | null {
  if (!access) {
    return null;
  }
  return access.actions.find((a) => a.action === action) ?? null;
}

const ACTION_LABELS: Record<string, string> = {
  'catalogue.read': 'Viewing catalogue records',
  'catalogue.maintain': 'Adding or updating catalogue items',
  'history.read': 'Viewing change history',
  'evidence.prepare': 'Uploading signed documents',
  'evidence.read': 'Viewing signed documents',
  'ipc.read': 'Viewing opening inventory counts',
  'ipc.draft': 'Preparing an opening inventory count',
  'ipc.count': 'Recording opening physical count quantities',
  'ipc.authorize': 'Authorizing an opening inventory count',
  'opening_rm.read': 'Viewing opening receipt memos',
  'opening_rm.prepare': 'Preparing an opening receipt & inspection',
  'opening_rm.post': 'Posting opening stock balances',
  'opening.result.read': 'Viewing opening inventory status',
  'stock.read': 'Viewing stock levels',
  'rf.read': 'Viewing requisitions',
  'rf.draft': 'Saving draft requisitions',
  'rf.submit': 'Submitting requisitions',
  'rf.approve': 'Approving requisitions',
  'rf.reserve': 'Reserving stock for requisitions',
  'rf.reallocate': 'Moving reserved stock',
  'reservation_result.read': 'Viewing reservation change status',
  'hold.place': 'Placing stock holds',
  'hold.clear': 'Clearing stock holds',
  'issue.prepare': 'Preparing stock issue handovers',
  'issue.post': 'Posting completed issue handovers',
  'issue_result.read': 'Viewing issue handover status',
  // Stage 2 action keys (39 canonical keys from contracts/stage2/handoff.yaml)
  'replenishment.read': 'Viewing net shortage & replenishment needs',
  'repf.read': 'Viewing replenishment forms',
  'repf.draft': 'Drafting & revising replenishment forms',
  'repf.submit': 'Submitting replenishment forms for budget review',
  'repf.budget_review': 'Reviewing replenishment budgets',
  'repf.cancel': 'Canceling replenishment forms',
  'quotation.read': 'Viewing supplier quotations',
  'quotation.manage': 'Recording & updating supplier quotations',
  'quotation.select': 'Selecting a supplier quotation',
  'po.read': 'Viewing purchase orders',
  'po.draft': 'Drafting & editing purchase orders',
  'po.submit': 'Submitting purchase orders for approval',
  'po.approve': 'Approving or returning purchase orders',
  'po.acknowledge': 'Recording supplier acknowledgment',
  'po.amend_propose': 'Proposing purchase order amendments',
  'po.amend_approve': 'Approving purchase order amendments',
  'po.close_short': 'Closing short purchase orders',
  'po.cancel': 'Canceling purchase orders',
  'da.read': 'Viewing donation acknowledgments',
  'da.history_read': 'Viewing donation revision history',
  'da.draft': 'Drafting & revising donations',
  'da.submit': 'Submitting donations for acknowledgment',
  'da.acknowledge': 'Acknowledging donations & donor conditions',
  'da.cancel': 'Canceling donations',
  'da.restriction_resolve': 'Resolving donor restrictions',
  'receiving.read': 'Viewing receiving reports, discrepancies & holds',
  'receiving.draft': 'Preparing PO & donation receiving reports',
  'receiving.inspect': 'Recording receiving inspections',
  'receiving.match_evidence': 'Binding signed receiving paper',
  'receiving.post': 'Posting inspected receiving reports',
  'receiving.cancel': 'Canceling unposted receiving reports',
  'discrepancy.manage': 'Notifying suppliers of discrepancies',
  'discrepancy.resolve': 'Reviewing & resolving receiving discrepancies',
  'receiving.hold_manage': 'Recording & linking missing-source holds',
  'allocation_queue.read': 'Viewing allocation priority queue',
  'alerts.read': 'Viewing operational alerts',
  'reports.inventory.read': 'Viewing inventory reports',
  'reports.procurement.read': 'Viewing procurement reports',
  'reports.control.read': 'Viewing control & donation reports',
  // Stage 3 action keys (contracts/stage3/openapi.yaml x-stage3-action-duties)
  'buyers.read': 'Viewing chapter buyers',
  'buyers.manage': 'Creating & updating buyers',
  'payment_accounts.read': 'Viewing approved chapter payment accounts',
  'sales_orders.read': 'Viewing sales orders',
  'sales_orders.manage': 'Creating, editing, submitting & accepting sales orders',
  'sales_orders.review': 'Independently approving or returning sales orders',
  'sales_orders.reserve': 'Splitting & reserving sale-eligible SO stock',
  'sales_orders.cancel': 'Canceling sales orders or lines',
  'sales_orders.approve_backorder_cost': 'Approving estimated backorder procurement costs',
  'sales_orders.resolve_backorder_cost': 'Independently resolving backorder cost exceedances',
  'sales_operations.read': 'Recovering committed sales operation receipts',
  'sales_invoices.read': 'Viewing full-order sales invoices',
  'sales_invoices.manage': 'Issuing full-order sales invoices',
  'sales_invoices.adjust': 'Recording linked sales invoice adjustments',
  'payments.read': 'Viewing payments & official receipts',
  'payments.submit': 'Recording buyer payment submissions',
  'payments.verify': 'Verifying payments & issuing official receipts',
  'payments.allocate': 'Allocating verified payment credit to SO lines',
  'finance_operations.read': 'Recovering committed finance operation receipts',
  'customer_releases.read': 'Viewing customer release delivery receipts',
  'customer_releases.prepare': 'Preparing & revising customer release batches',
  'customer_releases.acknowledge': 'Binding signed customer release acknowledgments',
  'customer_releases.post': 'Posting covered customer releases',
  'customer_releases.reconcile': 'Recording post-handover release reconciliation findings',
  'customer_release_operations.read': 'Recovering committed customer release operation receipts',
  'reports.finance.read': 'Viewing Track 1 & booth finance reconciliation reports',
  // Stage 4 action keys (contracts/stage4/openapi.yaml x-stage4-action-duties)
  'booths.read': 'Viewing booth events, pricing & closure blockers',
  'booths.manage': 'Creating, editing, submitting & canceling booth events',
  'booths.approve_operational': 'Recording Chapter Head operational approval for booths',
  'booths.approve_financial': 'Recording Finance approval for booth budgets & float',
  'booths.close': 'Closing reconciled booth events',
  'booth_operations.read': 'Recovering committed booth operation receipts',
  'booth_checkouts.read': 'Viewing signed booth checkouts',
  'booth_checkouts.prepare': 'Preparing or canceling booth checkout batches',
  'booth_checkouts.acknowledge': 'Matching signed booth checkout acknowledgments',
  'booth_checkouts.post': 'Posting signed booth custody checkouts',
  'booth_sales.read': 'Viewing booth eligible stock & recorded sales',
  'booth_sales.record': 'Recording immediate paid booth sales & issuing ORs',
  'booth_manual_or.read': 'Viewing allocated manual OR booklets & slip status',
  'booth_manual_or.allocate': 'Allocating manual OR receipt number ranges',
  'booth_manual_or.manage': 'Voiding spoiled manual OR slips with evidence',
  'booth_manual_or.reconcile': 'Reconciling unused manual OR tails & missing slips',
  'booth_manual_or.record_sale': 'Entering delayed manual outage booth sales',
  'booth_counts.read': 'Viewing independent booth closing counts',
  'booth_counts.record': 'Recording independent booth closing counts',
  'booth_returns.read': 'Viewing usable booth-to-stockroom return batches',
  'booth_returns.prepare': 'Preparing or canceling usable booth return batches',
  'booth_returns.acknowledge': 'Matching signed usable booth return acknowledgments',
  'booth_returns.post': 'Posting verified usable booth-to-stockroom returns',
  'booth_remittances.read': 'Viewing booth float movements & cash/GCash remittances',
  'booth_remittances.manage': 'Recording verified booth float movements & remittances',
  'booth_remittances.independent_verify': 'Independently verifying booth remittances',
  'booth_remittances.review': 'Recording independent booth closeout reviews',
  'reports.booths.read': 'Viewing booth reconciliation reports',
  'adjs.read': 'Viewing stock adjustment & return slips (ADJ)',
  'adjs.manage': 'Drafting, submitting, revising & canceling ADJ slips',
  'adjs.inspect': 'Recording pre-approval claim inspections on returned stock',
  'adjs.recount': 'Recording independent recounts on variance or damage ADJs',
  'adjs.approve': 'Approving, returning or rejecting ADJ slips',
  'adjs.post': 'Posting approved ADJ stock or variance movements',
  'adjs.handover': 'Preparing, signing & posting ADJ replacement handovers',
  'adjs.dispose_quarantine': 'Recording authorized quarantine stock dispositions',
  'adj_operations.read': 'Recovering committed ADJ operation receipts',
  'financial_resolutions.read': 'Viewing financial resolutions & open obligations',
  'financial_resolutions.manage': 'Preparing financial resolution proposals',
  'financial_resolutions.approve': 'Independently approving or rejecting financial resolutions',
  'financial_resolutions.execute': 'Executing refunds, credit reapplications & extra collections',
  'supplier_followups.read': 'Viewing supplier follow-ups on defective claims & cancellations',
  'supplier_followups.manage': 'Opening & recording supplier contact updates',
  'supplier_followups.resolve': 'Resolving supplier follow-ups against Stage 2 outcomes',
};

const DUTY_LABELS: Record<string, string> = {
  INVENTORY: 'Inventory Officer',
  APPROVAL: 'Requisition Approver',
  RF_APPROVER: 'Requisition Approver',
  RF_CREATOR: 'Requisition Preparer',
  COMMITTEE_REQUESTER: 'Committee Requester',
  CUSTODY: 'Stock Custodian',
  DISPATCH: 'Dispatch Officer',
  OPENING: 'Opening Inventory Officer',
  EVIDENCE: 'Document Verification Officer',
  CHAPTER_HEAD: 'Chapter Head',
  FINANCE: 'Finance Officer',
  PURCHASING: 'Purchasing Officer',
  BUDGET_APPROVER: 'Budget Approver',
  RECEIVING: 'Receiving Officer',
  SALES_OFFICER: 'Sales Officer',
  SALES_REVIEWER: 'Sales Reviewer',
  BOOTH_CUSTODIAN: 'Booth Custodian',
  BOOTH_CASHIER: 'Booth Cashier',
  INDEPENDENT_REVIEWER: 'Independent Reviewer',
};

export function formatActionName(action: string): string {
  if (ACTION_LABELS[action]) {
    return ACTION_LABELS[action];
  }
  const readable = action
    .replace(/[._]/g, ' ')
    .replace(/\bopening rm\b/gi, 'opening receipt')
    .replace(/\bopening result\b/gi, 'opening status')
    .replace(/\bopening action\b/gi, 'opening activity')
    .replace(/\bipc\b/gi, 'opening count')
    .replace(/\brf\b/gi, 'requisition');
  return readable.charAt(0).toUpperCase() + readable.slice(1);
}

export function formatDutyName(duty: string): string {
  const mapped = DUTY_LABELS[duty];
  if (mapped) {
    return mapped;
  }
  return duty
    .replace(/^CHAPTER_/, '')
    .replace(/_/g, ' ')
    .replace(/\bRF\b/gi, 'Requisition')
    .replace(/\bIPC\b/gi, 'Opening Count')
    .replace(/\bRM\b/gi, 'Opening Receipt')
    .toLowerCase()
    .replace(/\b\w/g, (ch) => ch.toUpperCase());
}

export function formatSettingKey(key: string): string {
  return key
    .replace(/\bipc_authorization\b/g, 'Count Authorization Rule')
    .replace(/\breference_series\b/g, 'Reference Numbering Rule')
    .replace(/\bvaluation_rounding\b/g, 'Valuation Rounding Rule')
    .replace(/\brf_approval_route\b/g, 'Requisition Approval Route')
    .replace(/\ballocation_priority\b/g, 'Allocation Priority Rule')
    .replace(/\bquantity_scale\b/g, 'Quantity Decimal Precision Rule')
    .replace(/\bpurchasing_quotation_policy\b/g, 'quotation tier policy')
    .replace(/\bda_authorization\b/g, 'donation authorization policy')
    .replace(/\bso_sales_policy\b/g, 'sales order discount and terms policy')
    .replace(/\bpayment_accounts\b/g, 'approved chapter payment accounts policy')
    .replace(/\bbooth_policy\b/g, 'booth trading, float, and manual OR policy')
    .replace(/\badj_operational_policy\b/g, 'ADJ return window and approval policy')
    .replace(/\badj_financial_policy\b/g, 'ADJ booth cash and refund execution policy')
    .replace(/_/g, ' ')
    .replace(/\brepf\b/gi, 'replenishment form')
    .replace(/\bpo\b/gi, 'purchase order')
    .replace(/\bda\b/gi, 'donation acknowledgment')
    .replace(/\brfnd\b/gi, 'refund execution receipt series')
    .replace(/\badj\b/g, 'stock adjustment slip')
    .replace(/\brf\b/gi, 'requisition')
    .replace(/\bipc\b/gi, 'opening count')
    .replace(/\brm\b/gi, 'receiving report')
    .replace(/\bsi\b/gi, 'sales invoice')
    .replace(/\bor\b/gi, 'official receipt')
    .replace(/\bso\b/gi, 'sales order')
    .replace(/\bdr\b/gi, 'customer delivery receipt');
}

const SUPPLIER_FOLLOWUP_WRITE_ACTIONS = new Set([
  'supplier_followups.manage',
  'supplier_followups.resolve',
]);
const SUPPLIER_FOLLOWUP_WRITE_DUTIES = ['PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD'] as const;

export interface AccessEvaluationOptions {
  expectedChapterId?: string | null;
  context?: ChapterContext | null;
}

function formatEntryBlockMessage(action: string, entry: ChapterActionAccess): string {
  const label = formatActionName(action);
  if (entry.state === 'setup_blocked') {
    const detail = entry.blockers
      .map((b) =>
        b.message
          ? formatSettingKey(b.message)
          : b.setting_key
            ? formatSettingKey(b.setting_key)
            : b.code
              ? formatSettingKey(b.code)
              : 'chapter setup incomplete',
      )
      .filter(Boolean)
      .join('; ');
    return `${label} is unavailable until chapter setup is complete${detail ? ` (${detail})` : ''}`;
  }
  const duties =
    entry.required_duties.length > 0
      ? ` — requires the ${entry.required_duties.map(formatDutyName).join(' or ')} role`
      : '';
  return `${label} is restricted${duties}`;
}

/**
 * Evaluate whether one action is permitted in the active chapter (fail-closed by default).
 * Returns null when permitted, or a concise human-readable reason when blocked.
 */
export function evaluateSingleActionBlockReason(
  access: ChapterAccessSnapshot | null,
  action: string,
  options?: AccessEvaluationOptions,
): string | null {
  if (!access || (options?.expectedChapterId && access.chapter_id !== options.expectedChapterId)) {
    return 'Verifying chapter permissions...';
  }

  // Frontend-only derivation for Stage 4 supplier follow-up write gates:
  // ChapterAuthority enforces these via EVIDENCE_TARGET_ACTION_DUTIES rather than /access actions[].
  if (SUPPLIER_FOLLOWUP_WRITE_ACTIONS.has(action)) {
    const ctx = options?.context;
    const duties = ctx && ctx.membership.chapter.id === access.chapter_id ? ctx.membership.duties : [];
    const hasWriteDuty = duties.some((duty) =>
      (SUPPLIER_FOLLOWUP_WRITE_DUTIES as readonly string[]).includes(duty),
    );
    if (hasWriteDuty) {
      return null;
    }
    return `${formatActionName(action)} is restricted — requires the ${SUPPLIER_FOLLOWUP_WRITE_DUTIES.map(formatDutyName).join(' or ')} role`;
  }

  const entry = getActionAccess(access, action);
  if (!entry) {
    return `${formatActionName(action)} is not permitted in this chapter`;
  }
  if (entry.state === 'allowed' || entry.state === 'context_required') {
    return null;
  }
  return formatEntryBlockMessage(action, entry);
}

export function actionBlockReasonWithContext(
  access: ChapterAccessSnapshot | null,
  context: ChapterContext | null,
  ...actions: string[]
): string | null {
  if (!access) {
    return 'Verifying chapter permissions...';
  }
  const messages: string[] = [];
  for (const action of actions) {
    const reason = evaluateSingleActionBlockReason(access, action, { context });
    if (reason) {
      messages.push(reason);
    }
  }
  return messages.length > 0 ? messages.join(' | ') : null;
}

export function isActionPermittedWithContext(
  access: ChapterAccessSnapshot | null,
  context: ChapterContext | null,
  ...actions: string[]
): boolean {
  return actionBlockReasonWithContext(access, context, ...actions) === null;
}

export function actionBlockReason(access: ChapterAccessSnapshot | null, ...actions: string[]): string | null {
  return actionBlockReasonWithContext(access, null, ...actions);
}

export function isActionPermitted(access: ChapterAccessSnapshot | null, ...actions: string[]): boolean {
  return actionBlockReason(access, ...actions) === null;
}

/**
 * Succeeds (returns null) if ANY of the alternative actions is permitted; otherwise returns block reasons.
 */
export function eitherActionBlockReason(access: ChapterAccessSnapshot | null, ...actions: string[]): string | null {
  if (!access) {
    return 'Verifying chapter permissions...';
  }
  const reasons: string[] = [];
  for (const action of actions) {
    const reason = evaluateSingleActionBlockReason(access, action);
    if (reason === null) {
      return null;
    }
    reasons.push(reason);
  }
  return reasons[0] ?? 'Action is not permitted in this chapter';
}

export type WorkflowEntryAccess = 'loading' | 'allowed' | 'denied';

/**
 * Layer 1 / Layer 2 workflow entry check: allows access if the officer holds a duty for at least one
 * entry action (including setup_blocked so policy gaps remain inspectable inside the workspace).
 */
export function hasWorkflowEntryAccess(
  access: ChapterAccessSnapshot | null,
  entryActions: readonly string[],
  expectedChapterId?: string | null,
): WorkflowEntryAccess {
  if (!access || (expectedChapterId && access.chapter_id !== expectedChapterId)) {
    return 'loading';
  }
  if (entryActions.length === 0) {
    return 'allowed';
  }
  for (const action of entryActions) {
    const entry = getActionAccess(access, action);
    if (entry && (entry.state === 'allowed' || entry.state === 'context_required' || entry.state === 'setup_blocked')) {
      return 'allowed';
    }
  }
  return 'denied';
}

export function unwrapMutationData<T extends Record<string, unknown>>(
  data: unknown,
): { record: T; operationId?: string } {
  if (!data || typeof data !== 'object') {
    return { record: {} as T };
  }
  const obj = data as Record<string, unknown>;
  const nestedOp = obj.operation && typeof obj.operation === 'object' ? (obj.operation as Record<string, unknown>) : null;
  const operationId =
    typeof obj.operation_id === 'string'
      ? obj.operation_id
      : nestedOp && typeof nestedOp.id === 'string'
        ? nestedOp.id
        : undefined;

  if (obj.record && typeof obj.record === 'object') {
    return { record: obj.record as T, operationId };
  }
  if (obj.result && typeof obj.result === 'object') {
    return { record: obj.result as T, operationId };
  }
  if (obj.resource && typeof obj.resource === 'object') {
    return { record: obj.resource as T, operationId };
  }
  return { record: obj as T, operationId };
}
