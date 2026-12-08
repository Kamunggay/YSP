import { actionBlockReason, getActionAccess } from './access.ts';
import {
  ContractApiError,
  apiGetRaw,
  apiGetText,
  apiMutate,
  buildQuery,
  newActionKey,
} from './client.ts';
import { listAllStage2Pages } from './stage2Client.ts';
import type {
  AllEvidencePurpose,
  OfficerAlertListResponse,
  OfficerAlertSeverity,
  OfficerAlertType,
  Stage2Duty,
} from './stage2Types.ts';
import type {
  ApproveBackorderProcurementCostRequest,
  BackorderCostDecision,
  Buyer,
  BuyerCandidate,
  BuyerStatus,
  BuyerType,
  CancelCustomerReleaseRequest,
  CancelSalesOrderRequest,
  CreateBuyerRequest,
  CreateSalesOrderRequest,
  CustomerRelease,
  CustomerReleaseAcknowledgmentMode,
  CustomerReleaseAttachmentMediaType,
  CustomerReleaseCanvasStrokeMetadata,
  CustomerReleaseEligibleFor,
  CustomerReleaseHistoryEntry,
  CustomerReleaseLineSelectionInput,
  CustomerReleaseMovement,
  CustomerReleaseOperationName,
  CustomerReleaseOperationReceipt,
  CustomerReleaseReconciliationView,
  CustomerReleaseRelatedRecord,
  CustomerReleaseStatus,
  EvidenceCandidate,
  FinanceOperationName,
  FinanceOperationReceipt,
  FinanceReport,
  IssueSalesInvoiceRequest,
  MatchCustomerReleaseAcknowledgmentRequest,
  Payment,
  PaymentAccountCandidate,
  PaymentAccountChannelFilter,
  PaymentChannel,
  PaymentEligibleFor,
  PaymentHistoryEntry,
  PaymentRelatedRecord,
  PaymentStatus,
  PostCustomerReleaseRequest,
  PrepareCustomerReleaseRequest,
  RecordCustomerReleaseReconciliationRequest,
  RecordPaymentSubmissionRequest,
  RecordSalesInvoiceAdjustmentRequest,
  RecordSalesOrderAcceptanceRequest,
  RecordSalesOrderCommunicationRequest,
  RejectPaymentSubmissionRequest,
  ReplaceBuyerRequest,
  ReplaceSalesOrderRequest,
  ReserveSalesOrderStockRequest,
  ResolveBackorderCostExceedanceRequest,
  ReviewSalesOrderRequest,
  ReviseCustomerReleaseRequest,
  ReviseSalesOrderRequest,
  SalesInvoice,
  SalesInvoiceEligibleFor,
  SalesInvoiceHistoryEntry,
  SalesInvoiceRelatedRecord,
  SalesInvoiceStatus,
  SalesOperationName,
  SalesOperationReceipt,
  SalesOrder,
  SalesOrderCommunication,
  SalesOrderEligibleFor,
  SalesOrderFinancialSummary,
  SalesOrderHistoryEntry,
  SalesOrderRelatedRecord,
  SalesOrderStatus,
  SoAcceptanceDecision,
  SoReservationLotInterval,
  SoStockReservation,
  Stage3ConflictPayload,
  Stage3PagedResult,
  SubmitSalesOrderRequest,
  VerifyPaymentAndIssueOrRequest,
  AllocatePaymentCreditRequest,
} from './stage3Types.ts';
import type { CursorPage, SettingBlocker } from './types.ts';

export interface Stage3PreviewRequest {
  method: 'GET' | 'POST' | 'PUT' | 'DELETE';
  path: string;
  body: unknown | null;
  actionKey?: string;
}

export interface Stage3PreviewAdapter {
  isEnabled(): boolean;
  handleJson<T>(request: Stage3PreviewRequest): Promise<T | null>;
  handleText(path: string): Promise<string | null>;
}

let stage3PreviewAdapter: Stage3PreviewAdapter | null = null;

/**
 * Registers an injectable request adapter strictly for automated Stage 3 contract tests.
 * Production code in `src/` never registers fixtures here.
 */
export function registerStage3PreviewAdapter(adapter: Stage3PreviewAdapter | null): void {
  stage3PreviewAdapter = adapter;
}

function normalizeStage3Path(basePath: string): string {
  return basePath.startsWith('/api/v1') ? basePath : `/api/v1${basePath}`;
}

async function s3Get<T>(
  basePath: string,
  query?: Record<string, string | number | boolean | null | undefined>,
): Promise<T> {
  const fullPath = `${normalizeStage3Path(basePath)}${buildQuery(query ?? {})}`;
  if (stage3PreviewAdapter?.isEnabled()) {
    const handled = await stage3PreviewAdapter.handleJson<T>({
      method: 'GET',
      path: fullPath,
      body: null,
    });
    if (handled !== null) {
      return handled;
    }
  }
  return apiGetRaw<T>(fullPath);
}

async function s3GetText(
  basePath: string,
  query?: Record<string, string | number | boolean | null | undefined>,
): Promise<string> {
  const fullPath = `${normalizeStage3Path(basePath)}${buildQuery(query ?? {})}`;
  if (stage3PreviewAdapter?.isEnabled()) {
    const handled = await stage3PreviewAdapter.handleText(fullPath);
    if (handled !== null) {
      return handled;
    }
  }
  return apiGetText(fullPath, 'text/html');
}

async function s3Mutate<T>(
  method: 'POST' | 'PUT' | 'DELETE',
  basePath: string,
  body: unknown | null,
  query?: Record<string, string | number | boolean | null | undefined>,
  explicitActionKey?: string,
): Promise<{ data: T; actionKey: string; replayed: boolean }> {
  const fullPath = `${normalizeStage3Path(basePath)}${buildQuery(query ?? {})}`;
  const key = explicitActionKey ?? newActionKey();
  if (stage3PreviewAdapter?.isEnabled()) {
    const handled = await stage3PreviewAdapter.handleJson<{ data: T } | T>({
      method,
      path: fullPath,
      body,
      actionKey: key,
    });
    if (handled !== null) {
      if (typeof handled === 'object' && handled !== null && 'data' in handled) {
        return { data: (handled as { data: T }).data, actionKey: key, replayed: false };
      }
      return { data: handled as T, actionKey: key, replayed: false };
    }
  }
  const { result, actionKey } = await apiMutate<T>(method, fullPath, body, key);
  return { data: result.data, actionKey, replayed: Boolean(result.replayed) };
}

function emptyCursor(): CursorPage {
  return { next_cursor: null, snapshot_version: 1 };
}

async function s3GetList<T>(
  basePath: string,
  query?: Record<string, string | number | boolean | null | undefined>,
): Promise<Stage3PagedResult<T>> {
  const payload = await s3Get<{ data?: T[]; page?: CursorPage }>(basePath, query);
  return {
    data: Array.isArray(payload.data) ? payload.data : [],
    page: payload.page ?? emptyCursor(),
  };
}

async function s3GetItem<T>(basePath: string): Promise<T> {
  const payload = await s3Get<{ data?: T } | T>(basePath);
  if (typeof payload === 'object' && payload !== null && 'data' in payload) {
    return (payload as { data: T }).data;
  }
  return payload as T;
}

async function s3FindByKey<T>(
  basePath: string,
  query: Record<string, string | number | boolean | null | undefined>,
): Promise<T | null> {
  try {
    const payload = await s3Get<{ data?: T } | T>(basePath, query);
    if (typeof payload === 'object' && payload !== null && 'data' in payload) {
      return (payload as { data: T }).data;
    }
    return payload as T;
  } catch (err) {
    if (err instanceof ContractApiError && err.status === 404 && err.code === 'operation_not_found') {
      return null;
    }
    throw err;
  }
}

/* ==================== Stage 3 Pure Boundary & Validation Utilities ==================== */

/**
 * Converts empty/whitespace-only UI strings to `null` so closed nullable
 * schema properties (`minLength: 1, pattern: "\\S"`) never send `""`.
 */
export function toNullableTrimmed(raw: string | null | undefined): string | null {
  if (raw === null || raw === undefined) {
    return null;
  }
  const trimmed = raw.trim();
  return trimmed.length > 0 ? trimmed : null;
}

/**
 * Parses a decimal string into exact scaled integer units (`BigInt`) to avoid
 * binary floating-point rounding drift across PHP cents (scale 2) and variant quantities (scale 0..6).
 */
export function parseDecimalScaled(raw: string, scale: number): bigint | null {
  const cleaned = raw.trim();
  if (!/^-?\d+(?:\.\d+)?$/.test(cleaned)) {
    return null;
  }
  const negative = cleaned.startsWith('-');
  const unsigned = negative ? cleaned.slice(1) : cleaned;
  const [intPart, fracPart = ''] = unsigned.split('.');
  if (fracPart.length > scale) {
    const extraDigits = fracPart.slice(scale);
    if (!/^0*$/.test(extraDigits)) {
      return null;
    }
  }
  const paddedFrac = fracPart.slice(0, scale).padEnd(scale, '0');
  const combined = `${intPart}${paddedFrac}`;
  const magnitude = BigInt(combined || '0');
  return negative ? -magnitude : magnitude;
}

export function formatScaledDecimal(scaled: bigint, scale: number): string {
  const negative = scaled < 0n;
  const abs = negative ? -scaled : scaled;
  if (scale === 0) {
    return `${negative ? '-' : ''}${abs.toString()}`;
  }
  const base = 10n ** BigInt(scale);
  const whole = abs / base;
  const frac = (abs % base).toString().padStart(scale, '0');
  return `${negative ? '-' : ''}${whole.toString()}.${frac}`;
}

/**
 * Formats and validates an SO discount percent against the backend `PERCENT` rule
 * (`0.00` .. `100.00`, strictly 2 decimal digits).
 */
export function normalizeDiscountPercent(raw: string): string {
  const trimmed = raw.trim() || '0.00';
  const scaled = parseDecimalScaled(trimmed, 2);
  if (scaled === null || scaled < 0n || scaled > 10_000n) {
    throw new Error(`Discount percent "${raw}" must be between 0.00 and 100.00 (up to 2 decimals).`);
  }
  return formatScaledDecimal(scaled, 2);
}

/**
 * Formats and validates a negative PHP SI adjustment amount against `NEGATIVE_PHP`.
 */
export function normalizeNegativeAdjustmentPhp(raw: string): string {
  const scaled = parseDecimalScaled(raw.trim(), 2);
  if (scaled === null || scaled >= 0n) {
    throw new Error(`Adjustment PHP amount "${raw}" must be strictly negative (e.g. -250.00).`);
  }
  return formatScaledDecimal(scaled, 2);
}

export interface AcceptanceQuantityCheckInput {
  decision: SoAcceptanceDecision;
  orderedQuantity: string;
  reservedQuantity: string;
  acceptedAvailableQuantity: string;
  acceptedBackorderQuantity: string;
  declinedQuantity: string;
  quantityScale: number;
}

export function validateSoAcceptanceQuantities(input: AcceptanceQuantityCheckInput): string | null {
  const scale = input.quantityScale;
  const ordered = parseDecimalScaled(input.orderedQuantity, scale);
  const reserved = parseDecimalScaled(input.reservedQuantity, scale);
  const accAvail = parseDecimalScaled(input.acceptedAvailableQuantity, scale);
  const accBack = parseDecimalScaled(input.acceptedBackorderQuantity, scale);
  const declined = parseDecimalScaled(input.declinedQuantity, scale);

  if (
    ordered === null ||
    reserved === null ||
    accAvail === null ||
    accBack === null ||
    declined === null
  ) {
    return `Enter valid quantities rounded to scale ${scale}.`;
  }
  if (accAvail < 0n || accBack < 0n || declined < 0n) {
    return 'Acceptance quantities cannot be negative.';
  }
  if (accAvail > reserved) {
    return 'Accepted available quantity cannot exceed reserved stockroom quantity.';
  }
  if (accAvail + accBack + declined !== ordered) {
    return 'Accepted available + accepted backorder + declined must equal ordered quantity.';
  }
  const shortage = ordered - reserved;
  if (accBack > shortage) {
    return 'Reserved stock cannot be classified as accepted backorder.';
  }
  if (input.decision === 'full' && (declined !== 0n || accBack !== shortage)) {
    return 'Full acceptance must confirm all reserved and shortage quantities with zero declined.';
  }
  if (input.decision === 'partial' && (accAvail !== reserved || accBack !== 0n)) {
    return 'Partial acceptance takes available stock and declines remaining shortage (0 backorder).';
  }
  if (input.decision === 'decline' && (accAvail !== 0n || accBack !== 0n || declined !== ordered)) {
    return 'Declining an order line must set accepted quantities to 0 and decline the full ordered quantity.';
  }
  return null;
}

export interface PaymentSplitResult {
  valid: boolean;
  error: string | null;
  paymentUnallocatedPhp: string;
  plannedTotalPhp: string;
  remainingUnallocatedPhp: string;
}

export function computePaymentAllocationSplit(
  paymentUnallocatedPhp: string,
  allocations: Array<{ so_line_id: string; amount_php: string }>,
): PaymentSplitResult {
  const available = parseDecimalScaled(paymentUnallocatedPhp, 2);
  if (available === null || available < 0n) {
    return {
      valid: false,
      error: 'Invalid payment unallocated credit balance.',
      paymentUnallocatedPhp,
      plannedTotalPhp: '0.00',
      remainingUnallocatedPhp: '0.00',
    };
  }
  let total = 0n;
  for (const row of allocations) {
    const parsed = parseDecimalScaled(row.amount_php, 2);
    if (parsed === null || parsed <= 0n) {
      return {
        valid: false,
        error: 'Each line allocation amount must be a positive PHP amount (up to 2 decimals).',
        paymentUnallocatedPhp: formatScaledDecimal(available, 2),
        plannedTotalPhp: formatScaledDecimal(total, 2),
        remainingUnallocatedPhp: formatScaledDecimal(available - total, 2),
      };
    }
    total += parsed;
  }
  const remaining = available - total;
  return {
    valid: remaining >= 0n && total > 0n,
    error:
      remaining < 0n
        ? 'Planned allocations exceed available unallocated credit on this Official Receipt.'
        : total <= 0n
          ? 'Add at least one positive line allocation.'
          : null,
    paymentUnallocatedPhp: formatScaledDecimal(available, 2),
    plannedTotalPhp: formatScaledDecimal(total, 2),
    remainingUnallocatedPhp: formatScaledDecimal(remaining, 2),
  };
}

export function validatePaymentSubmissionInput(input: {
  channel: PaymentChannel;
  amountPhp: string;
  channelTransactionReference: string;
  directFinanceCashCollection: boolean;
  evidenceId: string | null;
}): string | null {
  const amount = parseDecimalScaled(input.amountPhp, 2);
  if (amount === null || amount <= 0n) {
    return 'Payment amount must be a positive PHP value.';
  }
  if (input.channel === 'gcash') {
    if (!toNullableTrimmed(input.channelTransactionReference)) {
      return 'GCash payment submissions require a non-empty channel transaction reference.';
    }
    if (input.directFinanceCashCollection) {
      return 'Direct Finance cash collection flag only applies to cash payments.';
    }
  }
  if (!input.evidenceId) {
    return 'Upload or select authorized payment proof evidence first.';
  }
  return null;
}

export function validateCostExceedanceResolutionInput(
  req: ResolveBackorderCostExceedanceRequest,
): string | null {
  if (!toNullableTrimmed(req.reason)) {
    return 'Provide an executive reason for the backorder cost resolution.';
  }
  if (req.decision === 'cancel_backorder_line') {
    if (
      req.revised_unit_price_php !== null ||
      req.revised_price_policy_id !== null ||
      req.revised_price_policy_version !== null
    ) {
      return 'Canceling the backorder line requires null revised pricing fields.';
    }
    return null;
  }
  if (!req.revised_unit_price_php || !req.revised_price_policy_id || req.revised_price_policy_version === null) {
    return 'Revising terms requires revised unit price and approved Stage 1 selling price policy binding.';
  }
  const parsed = parseDecimalScaled(req.revised_unit_price_php, 2);
  if (parsed === null || parsed <= 0n) {
    return 'Revised unit price must be a positive PHP amount.';
  }
  return null;
}

export interface ClockDeadlineEvaluation {
  expired: boolean;
  remainingMs: number | null;
  urgency: 'expired' | 'critical_soon' | 'active' | 'none';
}

/**
 * Evaluates Stage 3 two-clock deadlines (`RSV-01` and `RSV-04`):
 * Contract rule: expired iff `now >= expires_at`.
 */
export function classifyClockDeadline(
  expiresAtUtc: string | null | undefined,
  nowUtcMs: number = Date.now(),
): ClockDeadlineEvaluation {
  if (!expiresAtUtc) {
    return { expired: false, remainingMs: null, urgency: 'none' };
  }
  const expiresMs = Date.parse(expiresAtUtc);
  if (!Number.isFinite(expiresMs)) {
    return { expired: false, remainingMs: null, urgency: 'none' };
  }
  const remainingMs = expiresMs - nowUtcMs;
  if (remainingMs <= 0) {
    return { expired: true, remainingMs: 0, urgency: 'expired' };
  }
  if (remainingMs <= 4 * 60 * 60 * 1000) {
    return { expired: false, remainingMs, urgency: 'critical_soon' };
  }
  return { expired: false, remainingMs, urgency: 'active' };
}

function extractBlockerList(extraObj: Record<string, unknown> | null): SettingBlocker[] {
  if (!extraObj) {
    return [];
  }
  if (Array.isArray(extraObj.setup_blockers)) {
    return extraObj.setup_blockers as SettingBlocker[];
  }
  const nestedError =
    extraObj.error && typeof extraObj.error === 'object'
      ? (extraObj.error as Record<string, unknown>)
      : null;
  return Array.isArray(nestedError?.blockers) ? (nestedError.blockers as SettingBlocker[]) : [];
}

/**
 * Normalizes `contributing_funded_so_lines` funding designation references across
 * merged Stage 3 backend arrays (`funding_designation_ids`) and legacy singular fixtures.
 */
export function extractFundedSoDesignationIds(
  line:
    | {
        funding_designation_ids?: string[];
        funding_designation_id?: string | null;
      }
    | null
    | undefined,
): string[] {
  if (!line) {
    return [];
  }
  if (Array.isArray(line.funding_designation_ids) && line.funding_designation_ids.length > 0) {
    return [...line.funding_designation_ids];
  }
  if (typeof line.funding_designation_id === 'string' && line.funding_designation_id.trim() !== '') {
    return [line.funding_designation_id];
  }
  return [];
}

export function extractStage3Conflict<T = unknown>(err: unknown): Stage3ConflictPayload<T> | null {
  if (!(err instanceof ContractApiError) || err.status !== 409) {
    return null;
  }
  const extraObj =
    err.extra && typeof err.extra === 'object'
      ? (err.extra as unknown as Record<string, unknown>)
      : null;
  return {
    request_id:
      err.requestId ??
      (typeof extraObj?.request_id === 'string' ? extraObj.request_id : ''),
    error: {
      code: err.code,
      message: err.message,
    },
    failed_intent_committed: false,
    current: (extraObj?.current ?? null) as T | null,
    setup_blockers: extractBlockerList(extraObj),
  };
}

export function extractDuplicateReferenceConflict(err: unknown): {
  isDuplicate: boolean;
  code: string;
  message: string;
  setupBlockers: SettingBlocker[];
} {
  const extraObj =
    err instanceof ContractApiError && err.extra && typeof err.extra === 'object'
      ? (err.extra as unknown as Record<string, unknown>)
      : null;
  const setupBlockers = extractBlockerList(extraObj);
  if (err instanceof ContractApiError && err.code === 'duplicate_payment_reference') {
    return {
      isDuplicate: true,
      code: err.code,
      message: err.message,
      setupBlockers,
    };
  }
  return {
    isDuplicate: false,
    code: err instanceof ContractApiError ? err.code : '',
    message: err instanceof Error ? err.message : '',
    setupBlockers,
  };
}

export function detectDirtyMaterialConflict(
  dirtyBaseMaterialVersion: number | null | undefined,
  latestServerMaterialVersion: number | null | undefined,
): boolean {
  return (
    typeof dirtyBaseMaterialVersion === 'number' &&
    typeof latestServerMaterialVersion === 'number' &&
    latestServerMaterialVersion > dirtyBaseMaterialVersion
  );
}

/**
 * Slices a reservation's active lot intervals in exact FIFO order so their
 * summed `quantity` equals `releaseQuantity` at variant `quantityScale`.
 */
export function sliceReservationIntervalsForRelease(
  intervals: SoReservationLotInterval[],
  releaseQuantity: string,
  quantityScale: number,
): SoReservationLotInterval[] {
  const targetScaled = parseDecimalScaled(releaseQuantity, quantityScale);
  if (targetScaled === null || targetScaled <= 0n) {
    throw new Error(
      `Release quantity "${releaseQuantity}" must be positive at scale ${quantityScale}.`,
    );
  }
  let remaining = targetScaled;
  const sliced: SoReservationLotInterval[] = [];
  for (const iv of intervals) {
    if (remaining <= 0n) {
      break;
    }
    const avail = parseDecimalScaled(iv.quantity, quantityScale);
    if (avail === null || avail <= 0n) {
      continue;
    }
    const take = remaining < avail ? remaining : avail;
    sliced.push({
      lot_id: iv.lot_id,
      basis_segment_id: iv.basis_segment_id,
      offset_quantity: iv.offset_quantity,
      quantity: formatScaledDecimal(take, quantityScale),
    });
    remaining -= take;
  }
  if (remaining > 0n) {
    const totalAvail = targetScaled - remaining;
    throw new Error(
      `Requested release quantity ${formatScaledDecimal(targetScaled, quantityScale)} exceeds reserved interval total ${formatScaledDecimal(totalAvail, quantityScale)}.`,
    );
  }
  return sliced;
}

const PROTECTED_RESERVATION_STATUSES = new Set([
  'reserved_paid_protected',
  'backorder_replenished_protected',
]);

export function isProtectedSoReservation(reservation: SoStockReservation): boolean {
  return PROTECTED_RESERVATION_STATUSES.has(reservation.status);
}

/**
 * Computes remaining active quantity on a reservation from its active intervals
 * (falling back to quantity - consumed - released when intervals are absent).
 */
export function remainingReservationQuantity(reservation: SoStockReservation): string {
  const scale = reservation.quantity_scale;
  if (reservation.intervals.length > 0) {
    let total = 0n;
    for (const iv of reservation.intervals) {
      const qty = parseDecimalScaled(iv.quantity, scale);
      if (qty !== null && qty > 0n) {
        total += qty;
      }
    }
    return formatScaledDecimal(total, scale);
  }
  const reserved = parseDecimalScaled(reservation.quantity, scale) ?? 0n;
  const consumed = parseDecimalScaled(reservation.consumed_quantity, scale) ?? 0n;
  const released = parseDecimalScaled(reservation.released_quantity, scale) ?? 0n;
  const remaining = reserved - consumed - released;
  return formatScaledDecimal(remaining > 0n ? remaining : 0n, scale);
}

/**
 * Keeps per-reservation release quantities synchronized when protected
 * reservations are added/consumed without wiping the officer's current edits.
 */
export function syncReservationSelectionQtys(
  prev: Record<string, string>,
  reservations: readonly SoStockReservation[],
  reset: boolean,
): Record<string, string> {
  const next: Record<string, string> = {};
  for (const r of reservations) {
    if (!isProtectedSoReservation(r)) {
      continue;
    }
    const remaining = remainingReservationQuantity(r);
    next[r.reservation_id] = reset ? remaining : (prev[r.reservation_id] ?? remaining);
  }
  return next;
}

/**
 * Builds Customer DR line selections across one or more protected reservations,
 * including multiple verified-payment reservations on the same SO line.
 */
export function buildCustomerReleaseLineSelections(
  reservations: readonly SoStockReservation[],
  qtyByReservation: Record<string, string>,
): CustomerReleaseLineSelectionInput[] {
  const lineInputs: CustomerReleaseLineSelectionInput[] = [];
  for (const r of reservations) {
    if (!isProtectedSoReservation(r)) {
      continue;
    }
    const requestedQty = (qtyByReservation[r.reservation_id] ?? remainingReservationQuantity(r)).trim();
    const scaled = parseDecimalScaled(requestedQty, r.quantity_scale);
    if (scaled === null) {
      throw new Error(`Invalid release quantity "${requestedQty}" for reservation ${r.reservation_id}.`);
    }
    if (scaled <= 0n) {
      continue;
    }
    lineInputs.push({
      so_line_id: r.so_line_id,
      reservation_id: r.reservation_id,
      release_quantity: requestedQty,
      intervals: sliceReservationIntervalsForRelease(r.intervals, requestedQty, r.quantity_scale),
    });
  }
  return lineInputs;
}

/**
 * Synthesizes a Stage3ConflictPayload when `/access` marks one or more
 * required Stage 3 actions as `setup_blocked` (e.g., before any records exist).
 */
export function buildAccessSetupConflict(
  chapterAccess: import('./types.ts').ChapterAccessSnapshot | null,
  actionKeys: string[],
  summaryMessage: string,
): Stage3ConflictPayload<unknown> | null {
  if (!chapterAccess) {
    return null;
  }
  const blockers: SettingBlocker[] = [];
  for (const key of actionKeys) {
    if (actionBlockReason(chapterAccess, key) === null) {
      continue;
    }
    const entry = getActionAccess(chapterAccess, key);
    if (entry?.state === 'setup_blocked') {
      for (const blocker of entry.blockers) {
        const dup = blockers.some(
          (b) => b.setting_key === blocker.setting_key && b.code === blocker.code,
        );
        if (!dup) {
          blockers.push(blocker);
        }
      }
    }
  }
  if (blockers.length === 0) {
    return null;
  }
  return {
    request_id: '',
    error: {
      code: 'setup_blocked',
      message: summaryMessage,
    },
    failed_intent_committed: false,
    current: null,
    setup_blockers: blockers,
  };
}

export function validateCustomerReleaseAckInput(input: {
  captureMode: CustomerReleaseAcknowledgmentMode;
  mediaType: CustomerReleaseAttachmentMediaType | null;
  strokeMetadata: CustomerReleaseCanvasStrokeMetadata | null;
  recipientProofConfirmed: boolean;
}): string | null {
  if (!input.recipientProofConfirmed) {
    return 'Confirm recipient proof match before recording the acknowledgment.';
  }
  if (input.captureMode === 'canvas_signature') {
    if (input.mediaType !== 'image/png') {
      return 'Canvas signature acknowledgment requires PNG signature capture.';
    }
    if (
      !input.strokeMetadata ||
      input.strokeMetadata.stroke_count < 1 ||
      input.strokeMetadata.point_count < 2 ||
      input.strokeMetadata.ink_coverage_ratio <= 0
    ) {
      return 'Draw the recipient signature on the pad before binding and recording.';
    }
    return null;
  }
  if (input.strokeMetadata !== null) {
    return 'Signed paper scan mode must not include canvas stroke metadata.';
  }
  if (
    input.mediaType !== 'image/png' &&
    input.mediaType !== 'image/jpeg' &&
    input.mediaType !== 'application/pdf'
  ) {
    return 'Select or upload a signed PDF, PNG, or JPEG paper scan first.';
  }
  return null;
}

export interface FinanceReportFilters {
  date_from: string;
  date_to: string;
  buyer_id?: string | null;
  so_id?: string | null;
  payment_account_id?: string | null;
  channel?: PaymentAccountChannelFilter | null;
  status?: SalesOrderStatus | null;
}

function parseStrictIsoCalendarDateMs(dateStr: string): number | null {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(dateStr)) {
    return null;
  }
  const ms = Date.parse(`${dateStr}T00:00:00.000Z`);
  if (!Number.isFinite(ms) || new Date(ms).toISOString().slice(0, 10) !== dateStr) {
    return null;
  }
  return ms;
}

export function validateFinanceReportFilters(filters: FinanceReportFilters): string | null {
  const fromMs = parseStrictIsoCalendarDateMs(filters.date_from);
  const toMs = parseStrictIsoCalendarDateMs(filters.date_to);
  if (fromMs === null || toMs === null) {
    return 'Report start and end dates must be valid YYYY-MM-DD calendar dates.';
  }
  if (fromMs > toMs) {
    return 'Report end date must be on or after the start date.';
  }
  const inclusiveDays = Math.floor((toMs - fromMs) / 86_400_000) + 1;
  if (inclusiveDays > 366) {
    return 'Report window cannot exceed 366 inclusive calendar dates.';
  }
  return null;
}

/* ==================== Candidates & Pickers ==================== */

export function listBuyerCandidates(
  chapterId: string,
  query?: { limit?: number; cursor?: string | null; buyer_type?: BuyerType; q?: string },
): Promise<Stage3PagedResult<BuyerCandidate>> {
  return s3GetList<BuyerCandidate>(
    `/chapters/${chapterId}/candidates/buyers`,
    query ? { ...query } : undefined,
  );
}

export function listAllBuyerCandidates(
  chapterId: string,
  query?: { buyer_type?: BuyerType; q?: string },
  shouldContinue?: () => boolean,
): Promise<BuyerCandidate[]> {
  return listAllStage2Pages(
    (opts) => listBuyerCandidates(chapterId, { ...query, ...opts }),
    { shouldContinue },
  );
}

export function listPaymentAccountCandidates(
  chapterId: string,
  query?: {
    limit?: number;
    cursor?: string | null;
    channel?: PaymentAccountChannelFilter;
    q?: string;
  },
): Promise<Stage3PagedResult<PaymentAccountCandidate>> {
  return s3GetList<PaymentAccountCandidate>(
    `/chapters/${chapterId}/candidates/payment-accounts`,
    query ? { ...query } : undefined,
  );
}

export function listAllPaymentAccountCandidates(
  chapterId: string,
  query?: { channel?: PaymentAccountChannelFilter; q?: string },
  shouldContinue?: () => boolean,
): Promise<PaymentAccountCandidate[]> {
  return listAllStage2Pages(
    (opts) => listPaymentAccountCandidates(chapterId, { ...query, ...opts }),
    { shouldContinue },
  );
}

export function listEvidenceCandidates(
  chapterId: string,
  query: {
    purpose: AllEvidencePurpose;
    record_id: string;
    limit?: number;
    cursor?: string | null;
    q?: string;
  },
): Promise<Stage3PagedResult<EvidenceCandidate>> {
  return s3GetList<EvidenceCandidate>(`/chapters/${chapterId}/candidates/evidence`, { ...query });
}

export function listAllEvidenceCandidates(
  chapterId: string,
  query: { purpose: AllEvidencePurpose; record_id: string; q?: string },
  shouldContinue?: () => boolean,
): Promise<EvidenceCandidate[]> {
  return listAllStage2Pages(
    (opts) => listEvidenceCandidates(chapterId, { ...query, ...opts }),
    { shouldContinue },
  );
}

/* ==================== Buyers ==================== */

export interface ListBuyersQuery {
  limit?: number;
  cursor?: string | null;
  status?: BuyerStatus;
  buyer_type?: BuyerType;
  q?: string;
}

export function listBuyers(
  chapterId: string,
  query?: ListBuyersQuery,
): Promise<Stage3PagedResult<Buyer>> {
  return s3GetList<Buyer>(`/chapters/${chapterId}/buyers`, query ? { ...query } : undefined);
}

export function listAllBuyers(
  chapterId: string,
  query?: Omit<ListBuyersQuery, 'limit' | 'cursor'>,
  shouldContinue?: () => boolean,
): Promise<Buyer[]> {
  return listAllStage2Pages((opts) => listBuyers(chapterId, { ...query, ...opts }), {
    shouldContinue,
  });
}

export function createBuyer(
  chapterId: string,
  payload: CreateBuyerRequest,
  explicitActionKey?: string,
): Promise<{ data: Buyer; actionKey: string; replayed: boolean }> {
  return s3Mutate<Buyer>('POST', `/chapters/${chapterId}/buyers`, payload, undefined, explicitActionKey);
}

export function readBuyer(chapterId: string, buyerId: string): Promise<Buyer> {
  return s3GetItem<Buyer>(`/chapters/${chapterId}/buyers/${buyerId}`);
}

export function replaceBuyer(
  chapterId: string,
  buyerId: string,
  payload: ReplaceBuyerRequest,
  explicitActionKey?: string,
): Promise<{ data: Buyer; actionKey: string; replayed: boolean }> {
  return s3Mutate<Buyer>(
    'PUT',
    `/chapters/${chapterId}/buyers/${buyerId}`,
    payload,
    undefined,
    explicitActionKey,
  );
}

/* ==================== Sales Orders & Sales Operations ==================== */

export interface ListSalesOrdersQuery {
  limit?: number;
  cursor?: string | null;
  status?: SalesOrderStatus;
  buyer_id?: string | null;
  eligible_for?: SalesOrderEligibleFor;
  q?: string;
}

export function listSalesOrders(
  chapterId: string,
  query?: ListSalesOrdersQuery,
): Promise<Stage3PagedResult<SalesOrder>> {
  return s3GetList<SalesOrder>(
    `/chapters/${chapterId}/sales-orders`,
    query ? { ...query } : undefined,
  );
}

export function listAllSalesOrders(
  chapterId: string,
  query?: Omit<ListSalesOrdersQuery, 'limit' | 'cursor'>,
  shouldContinue?: () => boolean,
): Promise<SalesOrder[]> {
  return listAllStage2Pages((opts) => listSalesOrders(chapterId, { ...query, ...opts }), {
    shouldContinue,
  });
}

export function createSalesOrder(
  chapterId: string,
  payload: CreateSalesOrderRequest,
  explicitActionKey?: string,
): Promise<{ data: SalesOrder; actionKey: string; replayed: boolean }> {
  return s3Mutate<SalesOrder>(
    'POST',
    `/chapters/${chapterId}/sales-orders`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function readSalesOrder(chapterId: string, soId: string): Promise<SalesOrder> {
  return s3GetItem<SalesOrder>(`/chapters/${chapterId}/sales-orders/${soId}`);
}

export function readSalesOrderVersion(
  chapterId: string,
  soId: string,
  version: number,
): Promise<SalesOrder> {
  return s3GetItem<SalesOrder>(`/chapters/${chapterId}/sales-orders/${soId}/versions/${version}`);
}

export function replaceSalesOrder(
  chapterId: string,
  soId: string,
  payload: ReplaceSalesOrderRequest,
  explicitActionKey?: string,
): Promise<{ data: SalesOrder; actionKey: string; replayed: boolean }> {
  return s3Mutate<SalesOrder>(
    'PUT',
    `/chapters/${chapterId}/sales-orders/${soId}`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function submitSalesOrder(
  chapterId: string,
  soId: string,
  payload: SubmitSalesOrderRequest,
  explicitActionKey?: string,
): Promise<{ data: SalesOrder; actionKey: string; replayed: boolean }> {
  return s3Mutate<SalesOrder>(
    'POST',
    `/chapters/${chapterId}/sales-orders/${soId}/submit`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function reviewSalesOrder(
  chapterId: string,
  soId: string,
  payload: ReviewSalesOrderRequest,
  explicitActionKey?: string,
): Promise<{ data: SalesOrder; actionKey: string; replayed: boolean }> {
  return s3Mutate<SalesOrder>(
    'POST',
    `/chapters/${chapterId}/sales-orders/${soId}/review`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function reviseSalesOrder(
  chapterId: string,
  soId: string,
  payload: ReviseSalesOrderRequest,
  explicitActionKey?: string,
): Promise<{ data: SalesOrder; actionKey: string; replayed: boolean }> {
  return s3Mutate<SalesOrder>(
    'POST',
    `/chapters/${chapterId}/sales-orders/${soId}/revise`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function reserveSalesOrderStock(
  chapterId: string,
  soId: string,
  payload: ReserveSalesOrderStockRequest,
  explicitActionKey?: string,
): Promise<{ data: SalesOrder; actionKey: string; replayed: boolean }> {
  return s3Mutate<SalesOrder>(
    'POST',
    `/chapters/${chapterId}/sales-orders/${soId}/reservations`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function recordSalesOrderAcceptance(
  chapterId: string,
  soId: string,
  payload: RecordSalesOrderAcceptanceRequest,
  explicitActionKey?: string,
): Promise<{ data: SalesOrder; actionKey: string; replayed: boolean }> {
  return s3Mutate<SalesOrder>(
    'POST',
    `/chapters/${chapterId}/sales-orders/${soId}/acceptance`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function listSalesOrderCommunications(
  chapterId: string,
  soId: string,
  query?: { limit?: number; cursor?: string | null },
): Promise<Stage3PagedResult<SalesOrderCommunication>> {
  return s3GetList<SalesOrderCommunication>(
    `/chapters/${chapterId}/sales-orders/${soId}/communications`,
    query ? { ...query } : undefined,
  );
}

export function listAllSalesOrderCommunications(
  chapterId: string,
  soId: string,
  shouldContinue?: () => boolean,
): Promise<SalesOrderCommunication[]> {
  return listAllStage2Pages(
    (opts) => listSalesOrderCommunications(chapterId, soId, opts),
    { shouldContinue },
  );
}

export function recordSalesOrderCommunication(
  chapterId: string,
  soId: string,
  payload: RecordSalesOrderCommunicationRequest,
  explicitActionKey?: string,
): Promise<{ data: SalesOrderCommunication; actionKey: string; replayed: boolean }> {
  return s3Mutate<SalesOrderCommunication>(
    'POST',
    `/chapters/${chapterId}/sales-orders/${soId}/communications`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function cancelSalesOrder(
  chapterId: string,
  soId: string,
  payload: CancelSalesOrderRequest,
  explicitActionKey?: string,
): Promise<{ data: SalesOrder; actionKey: string; replayed: boolean }> {
  return s3Mutate<SalesOrder>(
    'POST',
    `/chapters/${chapterId}/sales-orders/${soId}/cancel`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function listSalesOrderHistory(
  chapterId: string,
  soId: string,
  query?: { limit?: number; cursor?: string | null },
): Promise<Stage3PagedResult<SalesOrderHistoryEntry>> {
  return s3GetList<SalesOrderHistoryEntry>(
    `/chapters/${chapterId}/sales-orders/${soId}/history`,
    query ? { ...query } : undefined,
  );
}

export function listSalesOrderRelatedRecords(
  chapterId: string,
  soId: string,
  query?: { limit?: number; cursor?: string | null },
): Promise<Stage3PagedResult<SalesOrderRelatedRecord>> {
  return s3GetList<SalesOrderRelatedRecord>(
    `/chapters/${chapterId}/sales-orders/${soId}/related`,
    query ? { ...query } : undefined,
  );
}

export function printSalesOrder(chapterId: string, soId: string): Promise<string> {
  return s3GetText(`/chapters/${chapterId}/sales-orders/${soId}/print`);
}

export function findSalesOperationByKey(
  chapterId: string,
  operationName: SalesOperationName,
  actionKey: string,
): Promise<SalesOperationReceipt | null> {
  return s3FindByKey<SalesOperationReceipt>(`/chapters/${chapterId}/sales-operations/by-key`, {
    operation_name: operationName,
    action_key: actionKey,
  });
}

export function readSalesOperation(
  chapterId: string,
  operationId: string,
): Promise<SalesOperationReceipt> {
  return s3GetItem<SalesOperationReceipt>(`/chapters/${chapterId}/sales-operations/${operationId}`);
}

/* ==================== Sales Invoices ==================== */

export interface ListSalesInvoicesQuery {
  limit?: number;
  cursor?: string | null;
  so_id?: string | null;
  status?: SalesInvoiceStatus;
  eligible_for?: SalesInvoiceEligibleFor;
  q?: string;
}

export function listSalesInvoices(
  chapterId: string,
  query?: ListSalesInvoicesQuery,
): Promise<Stage3PagedResult<SalesInvoice>> {
  return s3GetList<SalesInvoice>(
    `/chapters/${chapterId}/sales-invoices`,
    query ? { ...query } : undefined,
  );
}

export function listAllSalesInvoices(
  chapterId: string,
  query?: Omit<ListSalesInvoicesQuery, 'limit' | 'cursor'>,
  shouldContinue?: () => boolean,
): Promise<SalesInvoice[]> {
  return listAllStage2Pages((opts) => listSalesInvoices(chapterId, { ...query, ...opts }), {
    shouldContinue,
  });
}

export function issueSalesInvoice(
  chapterId: string,
  soId: string,
  payload: IssueSalesInvoiceRequest,
  explicitActionKey?: string,
): Promise<{ data: SalesInvoice; actionKey: string; replayed: boolean }> {
  return s3Mutate<SalesInvoice>(
    'POST',
    `/chapters/${chapterId}/sales-orders/${soId}/sales-invoices`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function readSalesInvoice(chapterId: string, siId: string): Promise<SalesInvoice> {
  return s3GetItem<SalesInvoice>(`/chapters/${chapterId}/sales-invoices/${siId}`);
}

export function recordSalesInvoiceAdjustment(
  chapterId: string,
  siId: string,
  payload: RecordSalesInvoiceAdjustmentRequest,
  explicitActionKey?: string,
): Promise<{ data: SalesInvoice; actionKey: string; replayed: boolean }> {
  return s3Mutate<SalesInvoice>(
    'POST',
    `/chapters/${chapterId}/sales-invoices/${siId}/adjustments`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function listSalesInvoiceHistory(
  chapterId: string,
  siId: string,
  query?: { limit?: number; cursor?: string | null },
): Promise<Stage3PagedResult<SalesInvoiceHistoryEntry>> {
  return s3GetList<SalesInvoiceHistoryEntry>(
    `/chapters/${chapterId}/sales-invoices/${siId}/history`,
    query ? { ...query } : undefined,
  );
}

export function listSalesInvoiceRelatedRecords(
  chapterId: string,
  siId: string,
  query?: { limit?: number; cursor?: string | null },
): Promise<Stage3PagedResult<SalesInvoiceRelatedRecord>> {
  return s3GetList<SalesInvoiceRelatedRecord>(
    `/chapters/${chapterId}/sales-invoices/${siId}/related`,
    query ? { ...query } : undefined,
  );
}

export function printSalesInvoice(chapterId: string, siId: string): Promise<string> {
  return s3GetText(`/chapters/${chapterId}/sales-invoices/${siId}/print`);
}

/* ==================== Payments, Official Receipts & Cost Gate ==================== */

export interface ListPaymentsQuery {
  limit?: number;
  cursor?: string | null;
  so_id?: string | null;
  status?: PaymentStatus;
  channel?: PaymentAccountChannelFilter;
  eligible_for?: PaymentEligibleFor;
  q?: string;
}

export function listPayments(
  chapterId: string,
  query?: ListPaymentsQuery,
): Promise<Stage3PagedResult<Payment>> {
  return s3GetList<Payment>(`/chapters/${chapterId}/payments`, query ? { ...query } : undefined);
}

export function listAllPayments(
  chapterId: string,
  query?: Omit<ListPaymentsQuery, 'limit' | 'cursor'>,
  shouldContinue?: () => boolean,
): Promise<Payment[]> {
  return listAllStage2Pages((opts) => listPayments(chapterId, { ...query, ...opts }), {
    shouldContinue,
  });
}

export function recordPaymentSubmission(
  chapterId: string,
  payload: RecordPaymentSubmissionRequest,
  explicitActionKey?: string,
): Promise<{ data: Payment; actionKey: string; replayed: boolean }> {
  return s3Mutate<Payment>(
    'POST',
    `/chapters/${chapterId}/payments`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function readPayment(chapterId: string, paymentId: string): Promise<Payment> {
  return s3GetItem<Payment>(`/chapters/${chapterId}/payments/${paymentId}`);
}

export function verifyPaymentAndIssueOr(
  chapterId: string,
  paymentId: string,
  payload: VerifyPaymentAndIssueOrRequest,
  explicitActionKey?: string,
): Promise<{ data: Payment; actionKey: string; replayed: boolean }> {
  return s3Mutate<Payment>(
    'POST',
    `/chapters/${chapterId}/payments/${paymentId}/verify`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function rejectPaymentSubmission(
  chapterId: string,
  paymentId: string,
  payload: RejectPaymentSubmissionRequest,
  explicitActionKey?: string,
): Promise<{ data: Payment; actionKey: string; replayed: boolean }> {
  return s3Mutate<Payment>(
    'POST',
    `/chapters/${chapterId}/payments/${paymentId}/reject`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function allocatePaymentCredit(
  chapterId: string,
  paymentId: string,
  payload: AllocatePaymentCreditRequest,
  explicitActionKey?: string,
): Promise<{ data: Payment; actionKey: string; replayed: boolean }> {
  return s3Mutate<Payment>(
    'POST',
    `/chapters/${chapterId}/payments/${paymentId}/allocations`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function readSalesOrderFinancialSummary(
  chapterId: string,
  soId: string,
): Promise<SalesOrderFinancialSummary> {
  return s3GetItem<SalesOrderFinancialSummary>(
    `/chapters/${chapterId}/sales-orders/${soId}/financial-summary`,
  );
}

export function listPaymentHistory(
  chapterId: string,
  paymentId: string,
  query?: { limit?: number; cursor?: string | null },
): Promise<Stage3PagedResult<PaymentHistoryEntry>> {
  return s3GetList<PaymentHistoryEntry>(
    `/chapters/${chapterId}/payments/${paymentId}/history`,
    query ? { ...query } : undefined,
  );
}

export function listPaymentRelatedRecords(
  chapterId: string,
  paymentId: string,
  query?: { limit?: number; cursor?: string | null },
): Promise<Stage3PagedResult<PaymentRelatedRecord>> {
  return s3GetList<PaymentRelatedRecord>(
    `/chapters/${chapterId}/payments/${paymentId}/related`,
    query ? { ...query } : undefined,
  );
}

export function printPayment(chapterId: string, paymentId: string): Promise<string> {
  return s3GetText(`/chapters/${chapterId}/payments/${paymentId}/print`);
}

export function approveBackorderProcurementCost(
  chapterId: string,
  soId: string,
  payload: ApproveBackorderProcurementCostRequest,
  explicitActionKey?: string,
): Promise<{ data: BackorderCostDecision; actionKey: string; replayed: boolean }> {
  return s3Mutate<BackorderCostDecision>(
    'POST',
    `/chapters/${chapterId}/sales-orders/${soId}/backorder-cost-approvals`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function resolveBackorderCostExceedance(
  chapterId: string,
  soId: string,
  payload: ResolveBackorderCostExceedanceRequest,
  explicitActionKey?: string,
): Promise<{ data: BackorderCostDecision; actionKey: string; replayed: boolean }> {
  return s3Mutate<BackorderCostDecision>(
    'POST',
    `/chapters/${chapterId}/sales-orders/${soId}/backorder-cost-reviews`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function findFinanceOperationByKey(
  chapterId: string,
  operationName: FinanceOperationName,
  actionKey: string,
): Promise<FinanceOperationReceipt | null> {
  return s3FindByKey<FinanceOperationReceipt>(`/chapters/${chapterId}/finance-operations/by-key`, {
    operation_name: operationName,
    action_key: actionKey,
  });
}

export function readFinanceOperation(
  chapterId: string,
  operationId: string,
): Promise<FinanceOperationReceipt> {
  return s3GetItem<FinanceOperationReceipt>(
    `/chapters/${chapterId}/finance-operations/${operationId}`,
  );
}

/* ==================== Covered Signed Customer Releases ==================== */

export interface ListCustomerReleasesQuery {
  limit?: number;
  cursor?: string | null;
  status?: CustomerReleaseStatus;
  eligible_for?: CustomerReleaseEligibleFor;
  q?: string;
}

export function listCustomerReleases(
  chapterId: string,
  soId: string,
  query?: ListCustomerReleasesQuery,
): Promise<Stage3PagedResult<CustomerRelease>> {
  return s3GetList<CustomerRelease>(
    `/chapters/${chapterId}/sales-orders/${soId}/customer-releases`,
    query ? { ...query } : undefined,
  );
}

export function listAllCustomerReleases(
  chapterId: string,
  soId: string,
  query?: Omit<ListCustomerReleasesQuery, 'limit' | 'cursor'>,
  shouldContinue?: () => boolean,
): Promise<CustomerRelease[]> {
  return listAllStage2Pages(
    (opts) => listCustomerReleases(chapterId, soId, { ...query, ...opts }),
    { shouldContinue },
  );
}

export function prepareCustomerRelease(
  chapterId: string,
  soId: string,
  payload: PrepareCustomerReleaseRequest,
  explicitActionKey?: string,
): Promise<{ data: CustomerRelease; actionKey: string; replayed: boolean }> {
  return s3Mutate<CustomerRelease>(
    'POST',
    `/chapters/${chapterId}/sales-orders/${soId}/customer-releases`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function readCustomerRelease(chapterId: string, releaseId: string): Promise<CustomerRelease> {
  return s3GetItem<CustomerRelease>(`/chapters/${chapterId}/customer-releases/${releaseId}`);
}

export function reviseCustomerRelease(
  chapterId: string,
  releaseId: string,
  payload: ReviseCustomerReleaseRequest,
  explicitActionKey?: string,
): Promise<{ data: CustomerRelease; actionKey: string; replayed: boolean }> {
  return s3Mutate<CustomerRelease>(
    'PUT',
    `/chapters/${chapterId}/customer-releases/${releaseId}`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function cancelCustomerRelease(
  chapterId: string,
  releaseId: string,
  payload: CancelCustomerReleaseRequest,
  explicitActionKey?: string,
): Promise<{ data: CustomerRelease; actionKey: string; replayed: boolean }> {
  return s3Mutate<CustomerRelease>(
    'POST',
    `/chapters/${chapterId}/customer-releases/${releaseId}/cancel`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function matchCustomerReleaseAcknowledgment(
  chapterId: string,
  releaseId: string,
  payload: MatchCustomerReleaseAcknowledgmentRequest,
  explicitActionKey?: string,
): Promise<{ data: CustomerRelease; actionKey: string; replayed: boolean }> {
  return s3Mutate<CustomerRelease>(
    'POST',
    `/chapters/${chapterId}/customer-releases/${releaseId}/acknowledgments`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function postCustomerRelease(
  chapterId: string,
  releaseId: string,
  payload: PostCustomerReleaseRequest,
  explicitActionKey?: string,
): Promise<{ data: CustomerRelease; actionKey: string; replayed: boolean }> {
  return s3Mutate<CustomerRelease>(
    'POST',
    `/chapters/${chapterId}/customer-releases/${releaseId}/post`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function readCustomerReleaseReconciliation(
  chapterId: string,
  releaseId: string,
): Promise<CustomerReleaseReconciliationView> {
  return s3GetItem<CustomerReleaseReconciliationView>(
    `/chapters/${chapterId}/customer-releases/${releaseId}/reconciliation`,
  );
}

export function recordCustomerReleaseReconciliation(
  chapterId: string,
  releaseId: string,
  payload: RecordCustomerReleaseReconciliationRequest,
  explicitActionKey?: string,
): Promise<{ data: CustomerRelease; actionKey: string; replayed: boolean }> {
  return s3Mutate<CustomerRelease>(
    'POST',
    `/chapters/${chapterId}/customer-releases/${releaseId}/reconciliations`,
    payload,
    undefined,
    explicitActionKey,
  );
}

export function listCustomerReleaseHistory(
  chapterId: string,
  releaseId: string,
  query?: { limit?: number; cursor?: string | null },
): Promise<Stage3PagedResult<CustomerReleaseHistoryEntry>> {
  return s3GetList<CustomerReleaseHistoryEntry>(
    `/chapters/${chapterId}/customer-releases/${releaseId}/history`,
    query ? { ...query } : undefined,
  );
}

export function listCustomerReleaseMovements(
  chapterId: string,
  releaseId: string,
  query?: { limit?: number; cursor?: string | null },
): Promise<Stage3PagedResult<CustomerReleaseMovement>> {
  return s3GetList<CustomerReleaseMovement>(
    `/chapters/${chapterId}/customer-releases/${releaseId}/movements`,
    query ? { ...query } : undefined,
  );
}

export function listCustomerReleaseRelatedRecords(
  chapterId: string,
  releaseId: string,
  query?: { limit?: number; cursor?: string | null },
): Promise<Stage3PagedResult<CustomerReleaseRelatedRecord>> {
  return s3GetList<CustomerReleaseRelatedRecord>(
    `/chapters/${chapterId}/customer-releases/${releaseId}/related`,
    query ? { ...query } : undefined,
  );
}

export function printCustomerRelease(chapterId: string, releaseId: string): Promise<string> {
  return s3GetText(`/chapters/${chapterId}/customer-releases/${releaseId}/print`);
}

export function findCustomerReleaseOperationByKey(
  chapterId: string,
  operationName: CustomerReleaseOperationName,
  actionKey: string,
): Promise<CustomerReleaseOperationReceipt | null> {
  return s3FindByKey<CustomerReleaseOperationReceipt>(
    `/chapters/${chapterId}/customer-release-operations/by-key`,
    {
      operation_name: operationName,
      action_key: actionKey,
    },
  );
}

export function readCustomerReleaseOperation(
  chapterId: string,
  operationId: string,
): Promise<CustomerReleaseOperationReceipt> {
  return s3GetItem<CustomerReleaseOperationReceipt>(
    `/chapters/${chapterId}/customer-release-operations/${operationId}`,
  );
}

/* ==================== Officer Alerts & Track 1 Finance Report ==================== */

export function listStage3OfficerAlerts(
  chapterId: string,
  query?: {
    limit?: number;
    cursor?: string | null;
    alert_type?: OfficerAlertType;
    severity?: OfficerAlertSeverity;
    responsible_duty?: Stage2Duty;
  },
): Promise<OfficerAlertListResponse> {
  return s3Get<OfficerAlertListResponse>(`/chapters/${chapterId}/alerts`, query);
}

export async function listAllStage3OfficerAlerts(
  chapterId: string,
  query?: {
    alert_type?: OfficerAlertType;
    severity?: OfficerAlertSeverity;
    responsible_duty?: Stage2Duty;
  },
  shouldContinue?: () => boolean,
): Promise<{ rows: OfficerAlertListResponse['data']; callerMatchedDuties: string[] }> {
  const first = await listStage3OfficerAlerts(chapterId, { ...query, limit: 100 });
  const callerMatchedDuties = Array.isArray(first.caller_matched_duties)
    ? first.caller_matched_duties
    : [];
  const rows = [...first.data];
  let cursor = first.page?.next_cursor ?? null;
  const seen = new Set<string>();
  while (cursor && !seen.has(cursor)) {
    if (shouldContinue && !shouldContinue()) break;
    seen.add(cursor);
    const next = await listStage3OfficerAlerts(chapterId, { ...query, limit: 100, cursor });
    rows.push(...next.data);
    cursor = next.page?.next_cursor ?? null;
  }
  return { rows, callerMatchedDuties };
}

function buildFinanceReportQuery(filters: FinanceReportFilters): Record<string, string | null | undefined> {
  return {
    date_from: filters.date_from,
    date_to: filters.date_to,
    buyer_id: filters.buyer_id ?? undefined,
    so_id: filters.so_id ?? undefined,
    payment_account_id: filters.payment_account_id ?? undefined,
    channel: !filters.channel || filters.channel === 'all' ? undefined : filters.channel,
    status: filters.status ?? undefined,
  };
}

export function readFinanceReport(
  chapterId: string,
  filters: FinanceReportFilters,
): Promise<FinanceReport> {
  return s3Get<FinanceReport>(`/chapters/${chapterId}/reports/finance`, buildFinanceReportQuery(filters));
}

export function printFinanceReport(
  chapterId: string,
  filters: FinanceReportFilters,
): Promise<string> {
  return s3GetText(
    `/chapters/${chapterId}/reports/finance/print`,
    buildFinanceReportQuery(filters),
  );
}
