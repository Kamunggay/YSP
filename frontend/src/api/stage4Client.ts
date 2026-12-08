import {
  ContractApiError,
  apiGetRaw,
  apiGetText,
  apiMutate,
  buildQuery,
  newActionKey,
} from './client.ts';
import { validateReportDateRange } from './stage2Client.ts';
import type {
  AllEvidencePurpose,
  ControlReportStatus,
  OfficerAlertListResponse,
  OfficerAlertSeverity,
  OfficerAlertType,
  Stage2Duty,
  Stage2EvidenceSnapshot,
} from './stage2Types.ts';
import type { FinanceReport, PaymentAccountCandidate, SalesOrderStatus } from './stage3Types.ts';
import type {
  Adj,
  AdjApprovalSlot,
  AdjClaimSourceCandidate,
  AdjDraftInput,
  AdjEligibleFor,
  AdjHistoryEntry,
  AdjInspectionLine,
  AdjKind,
  AdjOperationName,
  AdjOperationReceipt,
  AdjQuarantineDisposition,
  AdjRecountLine,
  AdjRelatedRecord,
  AdjReplacementLineInput,
  AdjSourceTrack,
  AdjStatus,
  Booth,
  BoothCandidate,
  BoothCashReconciliationSummary,
  BoothCheckout,
  BoothCloseoutReview,
  BoothCount,
  BoothEligibleFor,
  BoothEligibleStockItem,
  BoothFloatInput,
  BoothFloatMovement,
  BoothHistoryEntry,
  BoothLiveSaleInput,
  BoothManualOrBook,
  BoothManualOrBookInput,
  BoothManualOrReconciliationInput,
  BoothManualOrVoidInput,
  BoothManualSaleInput,
  BoothOperationName,
  BoothOperationReceipt,
  BoothRelatedRecord,
  ChapterEventCandidate,
  CreateStage4InternalRfInput,
  EvidenceCandidate,
  FinanceOperationName,
  FinanceOperationReceipt,
  FinancialObligationKind,
  FinancialResolutionMode,
  FinancialResolutionSourceKind,
  OfficerCandidate,
  PaymentChannel,
  ProcurementOperationName,
  ProcurementOperationReceipt,
  ReplaceStage4InternalRfDraftInput,
  Stage4InternalRfRecord,
  BoothRemittance,
  BoothRemittanceListResult,
  BoothReturn,
  BoothSale,
  BoothSaleEntryMode,
  BoothSetupInput,
  BoothStatus,
  BoothsReport,
  BoundEvidenceRecord,
  CollectUnequalExchangePaymentInput,
  ControlReportStage4Response,
  CreateFinancialResolutionInput,
  CreateSupplierFollowupInput,
  ExecuteFinancialResolutionInput,
  FinancialResolution,
  FinancialResolutionHistoryEntry,
  FinancialResolutionObligationCandidate,
  FinancialResolutionRelatedRecord,
  FinancialResolutionStatus,
  MatchBoothAcknowledgmentInput,
  PrepareBoothCheckoutInput,
  PrepareBoothReturnInput,
  QuarantineDispositionKind,
  RecordBoothClosingCountInput,
  RecordBoothCloseoutReviewInput,
  RecordBoothRemittanceInput,
  RecordSupplierFollowupContactInput,
  ReplaceBoothInput,
  ResolveSupplierFollowupInput,
  Stage4ConflictPayload,
  Stage4FinanceReportExtension,
  Stage4IpcSummary,
  Stage4OpeningRmSummary,
  Stage4PagedResult,
  Stage4RequestingUnitCandidate,
  Stage4StockLotEligibility,
  Stage4StockLotSummary,
  SupplierFollowup,
  SupplierFollowupHistoryEntry,
  SupplierFollowupKind,
  SupplierFollowupStatus,
} from './stage4Types.ts';
import type { SettingBlocker } from './types.ts';

export interface Stage4PreviewRequest {
  method: 'GET' | 'POST' | 'PUT' | 'DELETE';
  path: string;
  body: unknown | null;
  actionKey?: string;
}

export interface Stage4PreviewAdapter {
  isEnabled(): boolean;
  handleJson<T>(request: Stage4PreviewRequest): Promise<T | null>;
  handleText(path: string): Promise<string | null>;
}

let stage4PreviewAdapter: Stage4PreviewAdapter | null = null;

/**
 * Registers an injectable request adapter strictly for automated Stage 4 contract tests.
 * Production components in `src/` never register fixtures here.
 */
export function registerStage4PreviewAdapter(adapter: Stage4PreviewAdapter | null): void {
  stage4PreviewAdapter = adapter;
}

function normalizeStage4Path(basePath: string): string {
  return basePath.startsWith('/api/v1') ? basePath : `/api/v1${basePath}`;
}

async function s4Get<T>(
  basePath: string,
  query?: Record<string, string | number | boolean | null | undefined>,
): Promise<T> {
  const fullPath = `${normalizeStage4Path(basePath)}${buildQuery(query ?? {})}`;
  if (stage4PreviewAdapter?.isEnabled()) {
    const handled = await stage4PreviewAdapter.handleJson<T>({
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

async function s4GetText(
  basePath: string,
  query?: Record<string, string | number | boolean | null | undefined>,
): Promise<string> {
  const fullPath = `${normalizeStage4Path(basePath)}${buildQuery(query ?? {})}`;
  if (stage4PreviewAdapter?.isEnabled()) {
    const handled = await stage4PreviewAdapter.handleText(fullPath);
    if (handled !== null) {
      return handled;
    }
  }
  return apiGetText(fullPath, 'text/html');
}

async function s4Mutate<T>(
  method: 'POST' | 'PUT' | 'DELETE',
  basePath: string,
  body: unknown | null,
  explicitActionKey?: string,
): Promise<{ data: T; actionKey: string; replayed: boolean }> {
  const fullPath = normalizeStage4Path(basePath);
  const actionKey = explicitActionKey ?? newActionKey();
  if (stage4PreviewAdapter?.isEnabled()) {
    const handled = await stage4PreviewAdapter.handleJson<{
      data: T;
      replayed?: boolean;
    }>({
      method,
      path: fullPath,
      body,
      actionKey,
    });
    if (handled !== null) {
      return {
        data: handled.data,
        actionKey,
        replayed: Boolean(handled.replayed),
      };
    }
  }
  const { result, actionKey: key } = await apiMutate<T>(
    method,
    fullPath,
    body,
    actionKey,
  );
  return { data: result.data, actionKey: key, replayed: result.replayed };
}

/**
 * Iterates through paginated GET responses up to `maxPages`, automatically restarting
 * from page 1 once if the server returns `409 snapshot_stale` mid-pagination.
 */
export async function listAllStage4Pages<T>(
  fetchPage: (cursor?: string) => Promise<Stage4PagedResult<T>>,
  maxPages = 20,
): Promise<{ items: T[]; snapshotVersion: number | string | undefined }> {
  for (let attempt = 0; attempt < 2; attempt++) {
    const collected: T[] = [];
    let cursor: string | undefined;
    let snapshotVersion: number | string | undefined;
    try {
      for (let page = 0; page < maxPages; page++) {
        const res = await fetchPage(cursor);
        snapshotVersion = res.page?.snapshot_version ?? snapshotVersion;
        collected.push(...res.data);
        if (!res.page?.next_cursor) {
          return { items: collected, snapshotVersion };
        }
        cursor = res.page.next_cursor;
      }
      return { items: collected, snapshotVersion };
    } catch (err) {
      if (err instanceof ContractApiError && err.code === 'snapshot_stale' && attempt === 0) {
        continue;
      }
      throw err;
    }
  }
  return { items: [], snapshotVersion: undefined };
}

/* ==================== Pure Precision, Math & Validation Helpers ==================== */

const SCALE_DECIMAL_RE = /^(0|[1-9]\d{0,11})(?:\.\d+)?$/;
const PHP_AMOUNT_RE = /^(0|[1-9]\d{0,11})\.\d{2}$/;
const SIGNED_PHP_RE = /^-?(0|[1-9]\d{0,11})\.\d{2}$/;

/**
 * Parses a decimal string into BigInt scaled integer units (`quantity_scale` 0..6).
 */
export function parseScaledUnits(raw: string, scale: number): bigint | null {
  if (!Number.isInteger(scale) || scale < 0 || scale > 6) {
    return null;
  }
  const trimmed = raw.trim();
  if (!SCALE_DECIMAL_RE.test(trimmed)) {
    return null;
  }
  const [wholePart, fracPart = ''] = trimmed.split('.');
  if (fracPart.length > scale) {
    return null;
  }
  const padded = fracPart.padEnd(scale, '0');
  return BigInt(`${wholePart}${padded}`);
}

export function formatScaledUnits(units: bigint, scale: number): string {
  const safeScale = Math.max(0, Math.min(6, Math.trunc(scale)));
  const neg = units < 0n;
  const abs = neg ? -units : units;
  if (safeScale === 0) {
    return `${neg ? '-' : ''}${abs.toString()}`;
  }
  const factor = 10n ** BigInt(safeScale);
  const whole = abs / factor;
  const frac = (abs % factor).toString().padStart(safeScale, '0');
  return `${neg ? '-' : ''}${whole}.${frac}`;
}

export function stepScaledQuantity(raw: string, deltaSteps: number, scale: number): string {
  const safeScale = Math.max(0, Math.min(6, Math.trunc(scale)));
  const parsed = parseScaledUnits(raw || '0', safeScale) ?? 0n;
  const stepUnit = safeScale === 0 ? 1n : 10n ** BigInt(safeScale - 1);
  const next = parsed + BigInt(Math.trunc(deltaSteps)) * stepUnit;
  return formatScaledUnits(next < 0n ? 0n : next, safeScale);
}

export function parsePhpCentavos(raw: string): bigint | null {
  const trimmed = raw.trim();
  if (!SIGNED_PHP_RE.test(trimmed)) {
    return null;
  }
  const neg = trimmed.startsWith('-');
  const unsigned = neg ? trimmed.slice(1) : trimmed;
  const [peso, cents] = unsigned.split('.');
  const val = BigInt(peso) * 100n + BigInt(cents);
  return neg ? -val : val;
}

export function formatPhpCentavos(centavos: bigint): string {
  const neg = centavos < 0n;
  const abs = neg ? -centavos : centavos;
  const peso = abs / 100n;
  const cents = (abs % 100n).toString().padStart(2, '0');
  return `${neg ? '-' : ''}${peso}.${cents}`;
}

/**
 * Exact half-up PHP line total: `(qty_units * unit_price_centavos)` divided by `10^scale`.
 */
export function computeBoothLineTotalPhp(
  quantity: string,
  unitPricePhp: string,
  scale: number,
): string | null {
  if (!Number.isInteger(scale) || scale < 0 || scale > 6) {
    return null;
  }
  const units = parseScaledUnits(quantity, scale);
  const priceCents = PHP_AMOUNT_RE.test(unitPricePhp.trim())
    ? parsePhpCentavos(unitPricePhp)
    : null;
  if (units === null || priceCents === null) {
    return null;
  }
  const divisor = 10n ** BigInt(scale);
  const numerator = units * priceCents;
  const half = divisor / 2n;
  const rounded = (numerator + half) / divisor;
  return formatPhpCentavos(rounded);
}

export function sumPhpAmounts(amounts: string[]): string {
  let total = 0n;
  for (const amt of amounts) {
    const cents = parsePhpCentavos(amt);
    if (cents !== null) {
      total += cents;
    }
  }
  return formatPhpCentavos(total);
}

/**
 * BTH-06 / ADD-AC-10 live reconciliation math helper:
 * - float_still_due = float_issued - prior_verified_float_returns
 * - sales_cash_still_due = verified_cash_sales - executed_booth_cash_refunds - prior_verified_sales_remittances
 * - expected_cash_due = float_still_due + sales_cash_still_due
 * - cash_difference = actual_counted_cash - expected_cash_due
 * - gcash_difference = gcash_verified_total - gcash_expected_total
 */
export function computeBoothCashReconciliationSummary(input: {
  floatIssuedPhp: string;
  verifiedCashSalesPhp: string;
  executedBoothCashRefundsPhp: string;
  priorVerifiedSalesRemittancesPhp: string;
  priorVerifiedFloatReturnsPhp: string;
  actualCountedCashPhp: string;
  gcashExpectedTotalPhp: string;
  gcashVerifiedTotalPhp: string;
}): BoothCashReconciliationSummary {
  const floatIssued = parsePhpCentavos(input.floatIssuedPhp) ?? 0n;
  const cashSales = parsePhpCentavos(input.verifiedCashSalesPhp) ?? 0n;
  const boothCashRefunds = parsePhpCentavos(input.executedBoothCashRefundsPhp) ?? 0n;
  const priorSalesRem = parsePhpCentavos(input.priorVerifiedSalesRemittancesPhp) ?? 0n;
  const priorFloatRet = parsePhpCentavos(input.priorVerifiedFloatReturnsPhp) ?? 0n;
  const actualCash = parsePhpCentavos(input.actualCountedCashPhp) ?? 0n;
  const gcashExpected = parsePhpCentavos(input.gcashExpectedTotalPhp) ?? 0n;
  const gcashVerified = parsePhpCentavos(input.gcashVerifiedTotalPhp) ?? 0n;

  const floatStillDue = floatIssued - priorFloatRet;
  const salesCashStillDue = cashSales - boothCashRefunds - priorSalesRem;
  const expectedCashDue = floatStillDue + salesCashStillDue;
  const cashDifference = actualCash - expectedCashDue;
  const gcashDifference = gcashVerified - gcashExpected;

  return {
    float_issued_php: formatPhpCentavos(floatIssued),
    verified_cash_sales_php: formatPhpCentavos(cashSales),
    executed_booth_cash_refunds_php: formatPhpCentavos(boothCashRefunds),
    prior_verified_sales_remittances_php: formatPhpCentavos(priorSalesRem),
    prior_verified_float_returns_php: formatPhpCentavos(priorFloatRet),
    float_still_due_php: formatPhpCentavos(floatStillDue),
    sales_cash_still_due_php: formatPhpCentavos(salesCashStillDue),
    actual_counted_cash_php: formatPhpCentavos(actualCash),
    gcash_expected_total_php: formatPhpCentavos(gcashExpected),
    gcash_verified_total_php: formatPhpCentavos(gcashVerified),
    expected_cash_due_php: formatPhpCentavos(expectedCashDue),
    cash_difference_php: formatPhpCentavos(cashDifference),
    gcash_difference_php: formatPhpCentavos(gcashDifference),
  };
}

/**
 * Advisory client-side check for GOV-06 dual variance approval & exclusion of preparer / custodian.
 * Authoritative enforcement always comes from the server's `approval_route`.
 */
export function evaluateAdjActorIndependence(
  adj: Pick<Adj, 'prepared_by' | 'affected_custodian_user_ids' | 'approval_route'>,
  actorUserId: string,
): {
  barredAsPreparerOrCustodian: boolean;
  eligibleSlots: AdjApprovalSlot[];
  missingSlots: AdjApprovalSlot[];
  requiresCoApprover: boolean;
} {
  const isPreparer = adj.prepared_by.user_id === actorUserId;
  const isAffectedCustodian = adj.affected_custodian_user_ids.includes(actorUserId);
  const alreadyApproved = adj.approval_route.approvals.some((a) => {
    const approverId =
      a.actor?.user_id ?? (a as unknown as { actor_user_id?: string }).actor_user_id;
    return approverId === actorUserId;
  });

  const eligible =
    isPreparer || isAffectedCustodian || alreadyApproved
      ? []
      : adj.approval_route.eligible_slots_for_actor.filter((slot) =>
          adj.approval_route.remaining_slots.includes(slot),
        );

  return {
    barredAsPreparerOrCustodian: isPreparer || isAffectedCustodian,
    eligibleSlots: eligible,
    missingSlots: adj.approval_route.remaining_slots,
    requiresCoApprover: adj.approval_route.requires_independent_co_approver,
  };
}

/**
 * Canonical sorted-key UTF-8 JSON encoding + SHA-256 hex digest helper for client-side
 * EvidenceSnapshot generation (matches `CanonicalJson::encode` / RFC 8785 key order).
 */
export function encodeCanonicalJson(value: unknown): string {
  if (value === null || typeof value !== 'object') {
    return JSON.stringify(value);
  }
  if (Array.isArray(value)) {
    return `[${value.map((item) => encodeCanonicalJson(item)).join(',')}]`;
  }
  const obj = value as Record<string, unknown>;
  const sortedKeys = Object.keys(obj).sort();
  return `{${sortedKeys
    .filter((k) => obj[k] !== undefined)
    .map((k) => `${JSON.stringify(k)}:${encodeCanonicalJson(obj[k])}`)
    .join(',')}}`;
}

export async function computeCanonicalSnapshotSha256(material: unknown): Promise<string> {
  const canonical = encodeCanonicalJson(material);
  const bytes = new TextEncoder().encode(canonical);
  const digest = await crypto.subtle.digest('SHA-256', bytes);
  return Array.from(new Uint8Array(digest))
    .map((b) => b.toString(16).padStart(2, '0'))
    .join('');
}

export function detectStage4DirtyMaterialConflict(
  dirtyBaseMaterialVersion: number | null,
  serverMaterialVersion: number | null | undefined,
): boolean {
  if (dirtyBaseMaterialVersion === null || serverMaterialVersion === null || serverMaterialVersion === undefined) {
    return false;
  }
  return serverMaterialVersion !== dirtyBaseMaterialVersion;
}

export function extractStage4Conflict<T = unknown>(err: unknown): Stage4ConflictPayload<T> | null {
  if (!(err instanceof ContractApiError) || err.status !== 409) {
    return null;
  }
  const extra = err.extra as
    | {
        request_id?: string;
        failed_intent_committed?: boolean;
        current?: T | null;
        setup_blockers?: SettingBlocker[];
        closure_blockers?: Stage4ConflictPayload<T>['closure_blockers'];
        error?: { blockers?: SettingBlocker[] };
      }
    | undefined;
  return {
    request_id: err.requestId ?? extra?.request_id ?? '',
    error: {
      code: err.code,
      message: err.message,
    },
    failed_intent_committed: false,
    current: (extra?.current ?? null) as T | null,
    setup_blockers: extra?.setup_blockers ?? extra?.error?.blockers ?? [],
    closure_blockers: extra?.closure_blockers,
  };
}

export function validateStage4ReportDateRange(dateFrom: string, dateTo: string): string | null {
  return validateReportDateRange(dateFrom, dateTo);
}

/* ==================== 0. Stage 4 Candidate & Booth-Linked RF Helpers ==================== */

export async function listStage4Events(
  chapterId: string,
  params: { q?: string; status?: 'planned' | 'active'; limit?: number; cursor?: string } = {},
): Promise<Stage4PagedResult<ChapterEventCandidate>> {
  return s4Get<Stage4PagedResult<ChapterEventCandidate>>(
    `/chapters/${chapterId}/candidates/events`,
    params,
  );
}

export async function listAllStage4Events(
  chapterId: string,
  params: { q?: string; status?: 'planned' | 'active' } = {},
): Promise<ChapterEventCandidate[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    listStage4Events(chapterId, { ...params, limit: 100, cursor }),
  );
  return items;
}

export async function listStage4Officers(
  chapterId: string,
  params: {
    q?: string;
    duty?: Stage2Duty;
    requesting_unit_id?: string;
    exclude_user_id?: string;
    limit?: number;
    cursor?: string;
  } = {},
): Promise<Stage4PagedResult<OfficerCandidate>> {
  return s4Get<Stage4PagedResult<OfficerCandidate>>(
    `/chapters/${chapterId}/candidates/officers`,
    params,
  );
}

export async function listAllStage4Officers(
  chapterId: string,
  params: {
    q?: string;
    duty?: Stage2Duty;
    requesting_unit_id?: string;
    exclude_user_id?: string;
  } = {},
): Promise<OfficerCandidate[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    listStage4Officers(chapterId, { ...params, limit: 100, cursor }),
  );
  return items;
}

export async function listStage4EvidenceCandidates(
  chapterId: string,
  params: {
    purpose: AllEvidencePurpose;
    record_id: string;
    q?: string;
    limit?: number;
    cursor?: string;
  },
): Promise<Stage4PagedResult<EvidenceCandidate>> {
  return s4Get<Stage4PagedResult<EvidenceCandidate>>(
    `/chapters/${chapterId}/candidates/evidence`,
    params,
  );
}

export async function listStage4InternalRfs(
  chapterId: string,
  params: {
    status?: string;
    requesting_unit_id?: string;
    purpose?: 'internal_use' | 'booth_checkout';
    booth_id?: string;
    event_id?: string;
    limit?: number;
    cursor?: string;
  } = {},
): Promise<Stage4PagedResult<Stage4InternalRfRecord>> {
  return s4Get<Stage4PagedResult<Stage4InternalRfRecord>>(
    `/chapters/${chapterId}/internal-rfs`,
    params,
  );
}

export async function listAllStage4InternalRfs(
  chapterId: string,
  params: {
    status?: string;
    requesting_unit_id?: string;
    purpose?: 'internal_use' | 'booth_checkout';
    booth_id?: string;
    event_id?: string;
  } = {},
): Promise<Stage4InternalRfRecord[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    listStage4InternalRfs(chapterId, { ...params, limit: 100, cursor }),
  );
  return items;
}

export async function createStage4InternalRf(
  chapterId: string,
  input: CreateStage4InternalRfInput,
  actionKey?: string,
) {
  const { booth_id: boothId, lines, ...rest } = input;
  const normalized = {
    ...rest,
    lines: lines.map((line) => ({ line_id: line.line_id ?? null, ...line })),
  };
  const payload = input.purpose === 'booth_checkout' ? { ...normalized, booth_id: boothId } : normalized;
  return s4Mutate<Stage4InternalRfRecord>('POST', `/chapters/${chapterId}/internal-rfs`, payload, actionKey);
}

export async function replaceStage4InternalRfDraft(
  chapterId: string,
  rfId: string,
  input: ReplaceStage4InternalRfDraftInput,
  actionKey?: string,
) {
  const { booth_id: boothId, lines, ...rest } = input;
  const normalized = {
    ...rest,
    lines: lines.map((line) => ({ line_id: line.line_id ?? null, ...line })),
  };
  const payload = input.purpose === 'booth_checkout' ? { ...normalized, booth_id: boothId } : normalized;
  return s4Mutate<Stage4InternalRfRecord>(
    'PUT',
    `/chapters/${chapterId}/internal-rfs/${rfId}`,
    payload,
    actionKey,
  );
}

/* ==================== 1. Booths, Checkouts & Float HTTP Client ==================== */

export async function listBooths(
  chapterId: string,
  params: {
    status?: BoothStatus;
    event_id?: string;
    eligible_for?: BoothEligibleFor;
    q?: string;
    limit?: number;
    cursor?: string;
  } = {},
): Promise<Stage4PagedResult<Booth>> {
  return s4Get<Stage4PagedResult<Booth>>(`/chapters/${chapterId}/booths`, params);
}

export async function listAllBooths(
  chapterId: string,
  params: {
    status?: BoothStatus;
    event_id?: string;
    eligible_for?: BoothEligibleFor;
    q?: string;
  } = {},
): Promise<Booth[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    listBooths(chapterId, { ...params, limit: 100, cursor }),
  );
  return items;
}

export async function listBoothCandidates(
  chapterId: string,
  params: {
    status?: BoothStatus;
    event_id?: string;
    eligible_for?: BoothEligibleFor;
    q?: string;
    limit?: number;
    cursor?: string;
  } = {},
): Promise<Stage4PagedResult<BoothCandidate>> {
  return s4Get<Stage4PagedResult<BoothCandidate>>(
    `/chapters/${chapterId}/candidates/booths`,
    params,
  );
}

export async function listAllBoothCandidates(
  chapterId: string,
  params: {
    status?: BoothStatus;
    event_id?: string;
    eligible_for?: BoothEligibleFor;
    q?: string;
  } = {},
): Promise<BoothCandidate[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    listBoothCandidates(chapterId, { ...params, limit: 100, cursor }),
  );
  return items;
}

export async function readBooth(chapterId: string, boothId: string): Promise<Booth> {
  const res = await s4Get<{ data: Booth }>(`/chapters/${chapterId}/booths/${boothId}`);
  return res.data;
}

export async function createBooth(
  chapterId: string,
  input: BoothSetupInput,
  actionKey?: string,
) {
  return s4Mutate<Booth>('POST', `/chapters/${chapterId}/booths`, input, actionKey);
}

export async function replaceBooth(
  chapterId: string,
  boothId: string,
  input: ReplaceBoothInput,
  actionKey?: string,
) {
  return s4Mutate<Booth>('PUT', `/chapters/${chapterId}/booths/${boothId}`, input, actionKey);
}

export async function submitBooth(
  chapterId: string,
  boothId: string,
  expectedVersion: number,
  actionKey?: string,
) {
  return s4Mutate<Booth>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/submit`,
    { expected_version: expectedVersion },
    actionKey,
  );
}

export async function approveBoothOperational(
  chapterId: string,
  boothId: string,
  expectedVersion: number,
  actionKey?: string,
) {
  return s4Mutate<Booth>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/approve-operational`,
    { expected_version: expectedVersion },
    actionKey,
  );
}

export async function approveBoothFinancial(
  chapterId: string,
  boothId: string,
  expectedVersion: number,
  actionKey?: string,
) {
  return s4Mutate<Booth>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/approve-financial`,
    { expected_version: expectedVersion },
    actionKey,
  );
}

export async function returnBoothForRevision(
  chapterId: string,
  boothId: string,
  expectedVersion: number,
  reason: string,
  actionKey?: string,
) {
  return s4Mutate<Booth>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/return`,
    { expected_version: expectedVersion, reason },
    actionKey,
  );
}

export async function reviseBooth(
  chapterId: string,
  boothId: string,
  expectedVersion: number,
  reason: string,
  actionKey?: string,
) {
  return s4Mutate<Booth>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/revise`,
    { expected_version: expectedVersion, reason },
    actionKey,
  );
}

export async function cancelBooth(
  chapterId: string,
  boothId: string,
  expectedVersion: number,
  reason: string,
  actionKey?: string,
) {
  return s4Mutate<Booth>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/cancel`,
    { expected_version: expectedVersion, reason },
    actionKey,
  );
}

export async function closeBooth(
  chapterId: string,
  boothId: string,
  expectedVersion: number,
  actionKey?: string,
) {
  return s4Mutate<Booth>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/close`,
    { expected_version: expectedVersion },
    actionKey,
  );
}

function toPageParams(cursorOrParams?: string | { limit?: number; cursor?: string }): {
  limit: number;
  cursor?: string;
} {
  if (typeof cursorOrParams === 'string' || cursorOrParams === undefined) {
    return { limit: 50, cursor: cursorOrParams };
  }
  return { limit: cursorOrParams.limit ?? 50, cursor: cursorOrParams.cursor };
}

export async function listBoothHistory(
  chapterId: string,
  boothId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<Stage4PagedResult<BoothHistoryEntry>> {
  return s4Get<Stage4PagedResult<BoothHistoryEntry>>(
    `/chapters/${chapterId}/booths/${boothId}/history`,
    toPageParams(cursorOrParams),
  );
}

export async function listBoothRelatedRecords(
  chapterId: string,
  boothId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<Stage4PagedResult<BoothRelatedRecord>> {
  return s4Get<Stage4PagedResult<BoothRelatedRecord>>(
    `/chapters/${chapterId}/booths/${boothId}/related`,
    toPageParams(cursorOrParams),
  );
}

export async function printBooth(chapterId: string, boothId: string): Promise<string> {
  return s4GetText(`/chapters/${chapterId}/booths/${boothId}/print`);
}

export async function listBoothCheckouts(
  chapterId: string,
  boothId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<Stage4PagedResult<BoothCheckout>> {
  return s4Get<Stage4PagedResult<BoothCheckout>>(
    `/chapters/${chapterId}/booths/${boothId}/checkouts`,
    toPageParams(cursorOrParams),
  );
}

export async function readBoothCheckout(
  chapterId: string,
  boothId: string,
  checkoutId: string,
): Promise<BoothCheckout> {
  const res = await s4Get<{ data: BoothCheckout }>(
    `/chapters/${chapterId}/booths/${boothId}/checkouts/${checkoutId}`,
  );
  return res.data;
}

export async function prepareBoothCheckout(
  chapterId: string,
  boothId: string,
  input: PrepareBoothCheckoutInput,
  actionKey?: string,
) {
  return s4Mutate<BoothCheckout>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/checkouts`,
    input,
    actionKey,
  );
}

export async function matchBoothCheckoutAcknowledgment(
  chapterId: string,
  boothId: string,
  checkoutId: string,
  input: MatchBoothAcknowledgmentInput,
  actionKey?: string,
) {
  return s4Mutate<BoothCheckout>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/checkouts/${checkoutId}/acknowledgments`,
    input,
    actionKey,
  );
}

export async function postBoothCheckout(
  chapterId: string,
  boothId: string,
  checkoutId: string,
  expectedVersion: number,
  actionKey?: string,
) {
  return s4Mutate<BoothCheckout>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/checkouts/${checkoutId}/post`,
    { expected_version: expectedVersion },
    actionKey,
  );
}

export async function cancelBoothCheckout(
  chapterId: string,
  boothId: string,
  checkoutId: string,
  expectedVersion: number,
  reason: string,
  actionKey?: string,
) {
  return s4Mutate<BoothCheckout>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/checkouts/${checkoutId}/cancel`,
    { expected_version: expectedVersion, reason },
    actionKey,
  );
}

export async function printBoothCheckout(
  chapterId: string,
  boothId: string,
  checkoutId: string,
): Promise<string> {
  return s4GetText(`/chapters/${chapterId}/booths/${boothId}/checkouts/${checkoutId}/print`);
}

export async function listBoothFloatMovements(
  chapterId: string,
  boothId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<Stage4PagedResult<BoothFloatMovement>> {
  return s4Get<Stage4PagedResult<BoothFloatMovement>>(
    `/chapters/${chapterId}/booths/${boothId}/float-movements`,
    toPageParams(cursorOrParams),
  );
}

export async function recordBoothFloatMovement(
  chapterId: string,
  boothId: string,
  input: BoothFloatInput,
  actionKey?: string,
) {
  return s4Mutate<BoothFloatMovement>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/float-movements`,
    input,
    actionKey,
  );
}

/* ==================== 2. Eligible Stock, POS Sales & Manual OR Books ==================== */

export async function listBoothEligibleStock(
  chapterId: string,
  boothId: string,
  params: { q?: string; limit?: number; cursor?: string } = {},
): Promise<Stage4PagedResult<BoothEligibleStockItem>> {
  return s4Get<Stage4PagedResult<BoothEligibleStockItem>>(
    `/chapters/${chapterId}/booths/${boothId}/eligible-stock`,
    params,
  );
}

export async function listAllBoothEligibleStock(
  chapterId: string,
  boothId: string,
  q?: string,
): Promise<BoothEligibleStockItem[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    listBoothEligibleStock(chapterId, boothId, { q, limit: 100, cursor }),
  );
  return items;
}

export async function listBoothSales(
  chapterId: string,
  boothId: string,
  params: {
    entry_mode?: BoothSaleEntryMode;
    channel?: 'cash' | 'gcash';
    q?: string;
    limit?: number;
    cursor?: string;
  } = {},
): Promise<Stage4PagedResult<BoothSale>> {
  return s4Get<Stage4PagedResult<BoothSale>>(
    `/chapters/${chapterId}/booths/${boothId}/sales`,
    params,
  );
}

export async function readBoothSale(
  chapterId: string,
  boothId: string,
  saleId: string,
): Promise<BoothSale> {
  const res = await s4Get<{ data: BoothSale }>(
    `/chapters/${chapterId}/booths/${boothId}/sales/${saleId}`,
  );
  return res.data;
}

export async function recordBoothLiveSale(
  chapterId: string,
  boothId: string,
  input: BoothLiveSaleInput,
  actionKey?: string,
) {
  return s4Mutate<BoothSale>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/sales`,
    input,
    actionKey,
  );
}

export async function printBoothSale(
  chapterId: string,
  boothId: string,
  saleId: string,
): Promise<string> {
  return s4GetText(`/chapters/${chapterId}/booths/${boothId}/sales/${saleId}/print`);
}

export async function listBoothManualOrBooks(
  chapterId: string,
  boothId: string,
  cursor?: string,
): Promise<Stage4PagedResult<BoothManualOrBook>> {
  return s4Get<Stage4PagedResult<BoothManualOrBook>>(
    `/chapters/${chapterId}/booths/${boothId}/manual-or-books`,
    { limit: 50, cursor },
  );
}

export async function allocateBoothManualOrBook(
  chapterId: string,
  boothId: string,
  input: BoothManualOrBookInput,
  actionKey?: string,
) {
  return s4Mutate<BoothManualOrBook>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/manual-or-books`,
    input,
    actionKey,
  );
}

export async function voidBoothManualOrReceipt(
  chapterId: string,
  boothId: string,
  bookId: string,
  input: BoothManualOrVoidInput,
  actionKey?: string,
) {
  return s4Mutate<BoothManualOrBook>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/manual-or-books/${bookId}/void-receipt`,
    input,
    actionKey,
  );
}

export async function reconcileBoothManualOrBook(
  chapterId: string,
  boothId: string,
  bookId: string,
  input: BoothManualOrReconciliationInput,
  actionKey?: string,
) {
  return s4Mutate<BoothManualOrBook>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/manual-or-books/${bookId}/reconcile`,
    input,
    actionKey,
  );
}

export async function recordBoothManualSale(
  chapterId: string,
  boothId: string,
  input: BoothManualSaleInput,
  actionKey?: string,
) {
  return s4Mutate<BoothSale>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/manual-sales`,
    input,
    actionKey,
  );
}

/* ==================== 3. Counts, Returns, Remittances & Closeout ==================== */

export async function listBoothCounts(
  chapterId: string,
  boothId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<Stage4PagedResult<BoothCount>> {
  return s4Get<Stage4PagedResult<BoothCount>>(
    `/chapters/${chapterId}/booths/${boothId}/counts`,
    toPageParams(cursorOrParams),
  );
}

export async function recordBoothClosingCount(
  chapterId: string,
  boothId: string,
  input: RecordBoothClosingCountInput,
  actionKey?: string,
) {
  return s4Mutate<BoothCount>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/counts`,
    input,
    actionKey,
  );
}

export async function listBoothReturns(
  chapterId: string,
  boothId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<Stage4PagedResult<BoothReturn>> {
  return s4Get<Stage4PagedResult<BoothReturn>>(
    `/chapters/${chapterId}/booths/${boothId}/returns`,
    toPageParams(cursorOrParams),
  );
}

export async function prepareBoothReturn(
  chapterId: string,
  boothId: string,
  input: PrepareBoothReturnInput,
  actionKey?: string,
) {
  return s4Mutate<BoothReturn>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/returns`,
    input,
    actionKey,
  );
}

export async function matchBoothReturnAcknowledgment(
  chapterId: string,
  boothId: string,
  returnId: string,
  input: MatchBoothAcknowledgmentInput,
  actionKey?: string,
) {
  return s4Mutate<BoothReturn>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/returns/${returnId}/acknowledgments`,
    input,
    actionKey,
  );
}

export async function postBoothReturn(
  chapterId: string,
  boothId: string,
  returnId: string,
  expectedVersion: number,
  actionKey?: string,
) {
  return s4Mutate<BoothReturn>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/returns/${returnId}/post`,
    { expected_version: expectedVersion },
    actionKey,
  );
}

export async function cancelBoothReturn(
  chapterId: string,
  boothId: string,
  returnId: string,
  expectedVersion: number,
  reason: string,
  actionKey?: string,
) {
  return s4Mutate<BoothReturn>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/returns/${returnId}/cancel`,
    { expected_version: expectedVersion, reason },
    actionKey,
  );
}

export async function printBoothReturn(
  chapterId: string,
  boothId: string,
  returnId: string,
): Promise<string> {
  return s4GetText(`/chapters/${chapterId}/booths/${boothId}/returns/${returnId}/print`);
}

export async function listBoothRemittances(
  chapterId: string,
  boothId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<BoothRemittanceListResult> {
  return s4Get<BoothRemittanceListResult>(
    `/chapters/${chapterId}/booths/${boothId}/remittances`,
    toPageParams(cursorOrParams),
  );
}

export async function recordBoothRemittance(
  chapterId: string,
  boothId: string,
  input: RecordBoothRemittanceInput,
  actionKey?: string,
) {
  return s4Mutate<BoothRemittance>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/remittances`,
    input,
    actionKey,
  );
}

export async function recordBoothCloseoutReview(
  chapterId: string,
  boothId: string,
  input: RecordBoothCloseoutReviewInput,
  actionKey?: string,
) {
  return s4Mutate<BoothCloseoutReview>(
    'POST',
    `/chapters/${chapterId}/booths/${boothId}/closeout-review`,
    input,
    actionKey,
  );
}

/* ==================== 4. Unified ADJ Register ==================== */

export async function listClaimSourceCandidates(
  chapterId: string,
  params: {
    source_track?: AdjSourceTrack;
    booth_id?: string;
    buyer_id?: string;
    q?: string;
    limit?: number;
    cursor?: string;
  } = {},
): Promise<Stage4PagedResult<AdjClaimSourceCandidate>> {
  return s4Get<Stage4PagedResult<AdjClaimSourceCandidate>>(
    `/chapters/${chapterId}/candidates/claim-sources`,
    params,
  );
}

export async function listAdjs(
  chapterId: string,
  params: {
    status?: AdjStatus;
    adj_kind?: AdjKind;
    source_track?: AdjSourceTrack;
    booth_id?: string;
    eligible_for?: AdjEligibleFor;
    q?: string;
    limit?: number;
    cursor?: string;
  } = {},
): Promise<Stage4PagedResult<Adj>> {
  return s4Get<Stage4PagedResult<Adj>>(`/chapters/${chapterId}/adjs`, params);
}

export async function listAllAdjs(
  chapterId: string,
  params: {
    status?: AdjStatus;
    adj_kind?: AdjKind;
    source_track?: AdjSourceTrack;
    booth_id?: string;
    eligible_for?: AdjEligibleFor;
    q?: string;
  } = {},
): Promise<Adj[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    listAdjs(chapterId, { ...params, limit: 100, cursor }),
  );
  return items;
}

export async function readAdj(chapterId: string, adjId: string): Promise<Adj> {
  const res = await s4Get<{ data: Adj }>(`/chapters/${chapterId}/adjs/${adjId}`);
  return res.data;
}

export async function readAdjVersion(
  chapterId: string,
  adjId: string,
  version: number,
): Promise<Adj> {
  const res = await s4Get<{ data: Adj }>(
    `/chapters/${chapterId}/adjs/${adjId}/versions/${version}`,
  );
  return res.data;
}

export async function createAdj(
  chapterId: string,
  input: AdjDraftInput,
  actionKey?: string,
) {
  return s4Mutate<Adj>('POST', `/chapters/${chapterId}/adjs`, input, actionKey);
}

export async function replaceAdj(
  chapterId: string,
  adjId: string,
  input: AdjDraftInput & { expected_version: number },
  actionKey?: string,
) {
  return s4Mutate<Adj>('PUT', `/chapters/${chapterId}/adjs/${adjId}`, input, actionKey);
}

export async function submitAdj(
  chapterId: string,
  adjId: string,
  expectedVersion: number,
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/submit`,
    { expected_version: expectedVersion },
    actionKey,
  );
}

export async function recordAdjInspection(
  chapterId: string,
  adjId: string,
  input: {
    expected_version: number;
    lines: AdjInspectionLine[];
    evidence: BoundEvidenceRecord;
  },
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/inspection`,
    input,
    actionKey,
  );
}

export async function recordAdjRecount(
  chapterId: string,
  adjId: string,
  input: {
    expected_version: number;
    lines: AdjRecountLine[];
    evidence: BoundEvidenceRecord;
  },
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/recount`,
    input,
    actionKey,
  );
}

export async function approveAdj(
  chapterId: string,
  adjId: string,
  input: { expected_version: number; slot: AdjApprovalSlot; reason: string },
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/approvals`,
    input,
    actionKey,
  );
}

export async function returnAdjForRevision(
  chapterId: string,
  adjId: string,
  expectedVersion: number,
  reason: string,
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/return`,
    { expected_version: expectedVersion, reason },
    actionKey,
  );
}

export async function rejectAdj(
  chapterId: string,
  adjId: string,
  expectedVersion: number,
  reason: string,
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/reject`,
    { expected_version: expectedVersion, reason },
    actionKey,
  );
}

export async function reviseAdj(
  chapterId: string,
  adjId: string,
  expectedVersion: number,
  reason: string,
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/revise`,
    { expected_version: expectedVersion, reason },
    actionKey,
  );
}

export async function cancelAdj(
  chapterId: string,
  adjId: string,
  expectedVersion: number,
  reason: string,
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/cancel`,
    { expected_version: expectedVersion, reason },
    actionKey,
  );
}

export async function postAdj(
  chapterId: string,
  adjId: string,
  expectedVersion: number,
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/post`,
    { expected_version: expectedVersion },
    actionKey,
  );
}

export async function prepareAdjReplacementHandover(
  chapterId: string,
  adjId: string,
  input: {
    expected_version: number;
    recipient_id: string;
    lines: AdjReplacementLineInput[];
  },
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/replacement-handover/prepare`,
    input,
    actionKey,
  );
}

export async function matchAdjReplacementAcknowledgment(
  chapterId: string,
  adjId: string,
  input: {
    expected_version: number;
    mode: 'canvas_signature' | 'signed_paper_scan';
    recipient_id: string;
    acknowledged_at: string;
    snapshot: Stage2EvidenceSnapshot;
    bytes: BoundEvidenceRecord['bytes'];
    handover_id: string;
  },
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/replacement-handover/acknowledgments`,
    input,
    actionKey,
  );
}

export async function postAdjReplacementHandover(
  chapterId: string,
  adjId: string,
  input: {
    expected_version: number;
    handover_id: string;
    acknowledgment_id: string;
  },
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/replacement-handover/post`,
    input,
    actionKey,
  );
}

export async function recordAdjQuarantineDisposition(
  chapterId: string,
  adjId: string,
  input: {
    expected_version: number;
    stock_lot_id: string;
    quantity: string;
    disposition: QuarantineDispositionKind;
    reason: string;
    evidence: BoundEvidenceRecord;
  },
  actionKey?: string,
) {
  return s4Mutate<Adj>(
    'POST',
    `/chapters/${chapterId}/adjs/${adjId}/quarantine-dispositions`,
    input,
    actionKey,
  );
}

export async function listAdjHistory(
  chapterId: string,
  adjId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<Stage4PagedResult<AdjHistoryEntry>> {
  return s4Get<Stage4PagedResult<AdjHistoryEntry>>(
    `/chapters/${chapterId}/adjs/${adjId}/history`,
    toPageParams(cursorOrParams),
  );
}

export async function listAdjRelatedRecords(
  chapterId: string,
  adjId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<Stage4PagedResult<AdjRelatedRecord>> {
  return s4Get<Stage4PagedResult<AdjRelatedRecord>>(
    `/chapters/${chapterId}/adjs/${adjId}/related`,
    toPageParams(cursorOrParams),
  );
}

export async function printAdj(chapterId: string, adjId: string): Promise<string> {
  return s4GetText(`/chapters/${chapterId}/adjs/${adjId}/print`);
}

/* ==================== 5. Financial Resolutions & Supplier Follow-ups ==================== */

export async function listFinancialObligationCandidates(
  chapterId: string,
  cursorOrParams?:
    | string
    | {
        q?: string;
        kind?: FinancialObligationKind;
        so_id?: string;
        limit?: number;
        cursor?: string;
      },
): Promise<Stage4PagedResult<FinancialResolutionObligationCandidate>> {
  const query =
    typeof cursorOrParams === 'string' || cursorOrParams === undefined
      ? { limit: 50, cursor: cursorOrParams }
      : { limit: cursorOrParams.limit ?? 50, ...cursorOrParams };
  return s4Get<Stage4PagedResult<FinancialResolutionObligationCandidate>>(
    `/chapters/${chapterId}/candidates/financial-obligations`,
    query,
  );
}

export async function listFinancialResolutions(
  chapterId: string,
  params: {
    q?: string;
    source_kind?: FinancialResolutionSourceKind;
    resolution_mode?: FinancialResolutionMode;
    status?: FinancialResolutionStatus;
    so_id?: string;
    adj_id?: string;
    booth_id?: string;
    limit?: number;
    cursor?: string;
  } = {},
): Promise<Stage4PagedResult<FinancialResolution>> {
  return s4Get<Stage4PagedResult<FinancialResolution>>(
    `/chapters/${chapterId}/financial-resolutions`,
    params,
  );
}

export async function readFinancialResolution(
  chapterId: string,
  resolutionId: string,
): Promise<FinancialResolution> {
  const res = await s4Get<{ data: FinancialResolution }>(
    `/chapters/${chapterId}/financial-resolutions/${resolutionId}`,
  );
  return res.data;
}

export async function createFinancialResolution(
  chapterId: string,
  input: CreateFinancialResolutionInput,
  actionKey?: string,
) {
  return s4Mutate<FinancialResolution>(
    'POST',
    `/chapters/${chapterId}/financial-resolutions`,
    input,
    actionKey,
  );
}

export async function approveFinancialResolution(
  chapterId: string,
  resolutionId: string,
  expectedVersion: number,
  actionKey?: string,
) {
  return s4Mutate<FinancialResolution>(
    'POST',
    `/chapters/${chapterId}/financial-resolutions/${resolutionId}/approve`,
    { expected_version: expectedVersion },
    actionKey,
  );
}

export async function rejectFinancialResolution(
  chapterId: string,
  resolutionId: string,
  expectedVersion: number,
  reason: string,
  actionKey?: string,
) {
  return s4Mutate<FinancialResolution>(
    'POST',
    `/chapters/${chapterId}/financial-resolutions/${resolutionId}/reject`,
    { expected_version: expectedVersion, reason },
    actionKey,
  );
}

export async function executeFinancialResolution(
  chapterId: string,
  resolutionId: string,
  input: ExecuteFinancialResolutionInput,
  actionKey?: string,
) {
  return s4Mutate<FinancialResolution>(
    'POST',
    `/chapters/${chapterId}/financial-resolutions/${resolutionId}/execute`,
    input,
    actionKey,
  );
}

export async function collectUnequalExchangePayment(
  chapterId: string,
  resolutionId: string,
  input: CollectUnequalExchangePaymentInput,
  actionKey?: string,
) {
  return s4Mutate<FinancialResolution>(
    'POST',
    `/chapters/${chapterId}/financial-resolutions/${resolutionId}/collect-additional-payment`,
    input,
    actionKey,
  );
}

export async function listFinancialResolutionHistory(
  chapterId: string,
  resolutionId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<Stage4PagedResult<FinancialResolutionHistoryEntry>> {
  return s4Get<Stage4PagedResult<FinancialResolutionHistoryEntry>>(
    `/chapters/${chapterId}/financial-resolutions/${resolutionId}/history`,
    toPageParams(cursorOrParams),
  );
}

export async function listFinancialResolutionRelatedRecords(
  chapterId: string,
  resolutionId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<Stage4PagedResult<FinancialResolutionRelatedRecord>> {
  return s4Get<Stage4PagedResult<FinancialResolutionRelatedRecord>>(
    `/chapters/${chapterId}/financial-resolutions/${resolutionId}/related`,
    toPageParams(cursorOrParams),
  );
}

export async function printFinancialResolution(
  chapterId: string,
  resolutionId: string,
): Promise<string> {
  return s4GetText(`/chapters/${chapterId}/financial-resolutions/${resolutionId}/print`);
}

export async function listSupplierFollowups(
  chapterId: string,
  params: {
    q?: string;
    kind?: SupplierFollowupKind;
    status?: SupplierFollowupStatus;
    po_id?: string;
    adj_id?: string;
    obligation_id?: string;
    limit?: number;
    cursor?: string;
  } = {},
): Promise<Stage4PagedResult<SupplierFollowup>> {
  return s4Get<Stage4PagedResult<SupplierFollowup>>(
    `/chapters/${chapterId}/supplier-followups`,
    params,
  );
}

export async function readSupplierFollowup(
  chapterId: string,
  followupId: string,
): Promise<SupplierFollowup> {
  const res = await s4Get<{ data: SupplierFollowup }>(
    `/chapters/${chapterId}/supplier-followups/${followupId}`,
  );
  return res.data;
}

export async function createSupplierFollowup(
  chapterId: string,
  input: CreateSupplierFollowupInput,
  actionKey?: string,
) {
  return s4Mutate<SupplierFollowup>(
    'POST',
    `/chapters/${chapterId}/supplier-followups`,
    input,
    actionKey,
  );
}

export async function recordSupplierFollowupContact(
  chapterId: string,
  followupId: string,
  input: RecordSupplierFollowupContactInput,
  actionKey?: string,
) {
  return s4Mutate<SupplierFollowup>(
    'POST',
    `/chapters/${chapterId}/supplier-followups/${followupId}/contact`,
    input,
    actionKey,
  );
}

export async function resolveSupplierFollowup(
  chapterId: string,
  followupId: string,
  input: ResolveSupplierFollowupInput,
  actionKey?: string,
) {
  return s4Mutate<SupplierFollowup>(
    'POST',
    `/chapters/${chapterId}/supplier-followups/${followupId}/resolve`,
    input,
    actionKey,
  );
}

export async function listSupplierFollowupHistory(
  chapterId: string,
  followupId: string,
  cursorOrParams?: string | { limit?: number; cursor?: string },
): Promise<Stage4PagedResult<SupplierFollowupHistoryEntry>> {
  return s4Get<Stage4PagedResult<SupplierFollowupHistoryEntry>>(
    `/chapters/${chapterId}/supplier-followups/${followupId}/history`,
    toPageParams(cursorOrParams),
  );
}

/* ==================== 6. Alerts, Reports & Operation Receipt Recovery ==================== */

export async function listStage4OfficerAlerts(
  chapterId: string,
  params: {
    alert_type?: OfficerAlertType;
    severity?: OfficerAlertSeverity;
    responsible_duty?: Stage2Duty;
    limit?: number;
    cursor?: string;
  } = {},
): Promise<OfficerAlertListResponse> {
  return s4Get<OfficerAlertListResponse>(`/chapters/${chapterId}/alerts`, params);
}

export async function readBoothsReport(
  chapterId: string,
  params: {
    date_from: string;
    date_to: string;
    booth_id?: string;
  },
): Promise<BoothsReport> {
  const errMsg = validateReportDateRange(params.date_from, params.date_to);
  if (errMsg) {
    throw new ContractApiError(400, 'invalid_selector', errMsg);
  }
  return s4Get<BoothsReport>(`/chapters/${chapterId}/reports/booths`, params);
}

export async function printBoothsReport(
  chapterId: string,
  params: {
    date_from: string;
    date_to: string;
    booth_id?: string;
  },
): Promise<string> {
  const errMsg = validateReportDateRange(params.date_from, params.date_to);
  if (errMsg) {
    throw new ContractApiError(400, 'invalid_selector', errMsg);
  }
  return s4GetText(`/chapters/${chapterId}/reports/booths/print`, params);
}

export type Stage4FinanceReport = Omit<FinanceReport, 'booth_reconciliation_deferred_to_stage4'> &
  Stage4FinanceReportExtension;

export interface Stage4FinanceReportFilters {
  date_from: string;
  date_to: string;
  buyer_id?: string;
  so_id?: string;
  status?: SalesOrderStatus;
  payment_account_id?: string;
  channel?: 'all' | PaymentChannel;
}

function toStage4FinanceReportQuery(params: Stage4FinanceReportFilters) {
  return {
    date_from: params.date_from,
    date_to: params.date_to,
    buyer_id: params.buyer_id,
    so_id: params.so_id,
    status: params.status,
    payment_account_id: params.payment_account_id,
    channel: !params.channel || params.channel === 'all' ? undefined : params.channel,
  };
}

export async function readStage4FinanceReport(
  chapterId: string,
  params: Stage4FinanceReportFilters,
): Promise<Stage4FinanceReport> {
  const errMsg = validateReportDateRange(params.date_from, params.date_to);
  if (errMsg) {
    throw new ContractApiError(400, 'invalid_selector', errMsg);
  }
  return s4Get<Stage4FinanceReport>(
    `/chapters/${chapterId}/reports/finance`,
    toStage4FinanceReportQuery(params),
  );
}

export async function printStage4FinanceReport(
  chapterId: string,
  params: Stage4FinanceReportFilters,
): Promise<string> {
  const errMsg = validateReportDateRange(params.date_from, params.date_to);
  if (errMsg) {
    throw new ContractApiError(400, 'invalid_selector', errMsg);
  }
  return s4GetText(
    `/chapters/${chapterId}/reports/finance/print`,
    toStage4FinanceReportQuery(params),
  );
}

export async function readStage4ControlReport(
  chapterId: string,
  params: {
    date_from: string;
    date_to: string;
    item_id?: string;
    variant_id?: string;
    location_id?: string;
    status?: ControlReportStatus;
    limit?: number;
    cursor?: string;
  },
): Promise<ControlReportStage4Response> {
  const errMsg = validateReportDateRange(params.date_from, params.date_to);
  if (errMsg) {
    throw new ContractApiError(400, 'invalid_selector', errMsg);
  }
  return s4Get<ControlReportStage4Response>(`/chapters/${chapterId}/reports/control`, params);
}

export async function printStage4ControlReport(
  chapterId: string,
  params: {
    date_from: string;
    date_to: string;
    item_id?: string;
    variant_id?: string;
    location_id?: string;
    status?: ControlReportStatus;
  },
): Promise<string> {
  const errMsg = validateReportDateRange(params.date_from, params.date_to);
  if (errMsg) {
    throw new ContractApiError(400, 'invalid_selector', errMsg);
  }
  return s4GetText(`/chapters/${chapterId}/reports/control/print`, params);
}

export async function findBoothOperationByKey(
  chapterId: string,
  operationName: BoothOperationName,
  actionKey: string,
): Promise<BoothOperationReceipt | null> {
  try {
    const res = await s4Get<{ data: BoothOperationReceipt }>(
      `/chapters/${chapterId}/booth-operations/by-key`,
      { operation_name: operationName, action_key: actionKey },
    );
    return res.data;
  } catch (err) {
    if (err instanceof ContractApiError && err.code === 'operation_not_found') {
      return null;
    }
    throw err;
  }
}

export async function readBoothOperation(
  chapterId: string,
  operationId: string,
): Promise<BoothOperationReceipt | null> {
  try {
    const res = await s4Get<{ data: BoothOperationReceipt }>(
      `/chapters/${chapterId}/booth-operations/${operationId}`,
    );
    return res.data;
  } catch (err) {
    if (err instanceof ContractApiError && err.code === 'operation_not_found') {
      return null;
    }
    throw err;
  }
}

export async function findAdjOperationByKey(
  chapterId: string,
  operationName: AdjOperationName,
  actionKey: string,
): Promise<AdjOperationReceipt | null> {
  try {
    const res = await s4Get<{ data: AdjOperationReceipt }>(
      `/chapters/${chapterId}/adj-operations/by-key`,
      { operation_name: operationName, action_key: actionKey },
    );
    return res.data;
  } catch (err) {
    if (err instanceof ContractApiError && err.code === 'operation_not_found') {
      return null;
    }
    throw err;
  }
}

export async function readAdjOperation(
  chapterId: string,
  operationId: string,
): Promise<AdjOperationReceipt | null> {
  try {
    const res = await s4Get<{ data: AdjOperationReceipt }>(
      `/chapters/${chapterId}/adj-operations/${operationId}`,
    );
    return res.data;
  } catch (err) {
    if (err instanceof ContractApiError && err.code === 'operation_not_found') {
      return null;
    }
    throw err;
  }
}

export async function findStage4FinanceOperationByKey(
  chapterId: string,
  operationName: FinanceOperationName,
  actionKey: string,
): Promise<FinanceOperationReceipt | null> {
  try {
    const res = await s4Get<{ data: FinanceOperationReceipt }>(
      `/chapters/${chapterId}/finance-operations/by-key`,
      { operation_name: operationName, action_key: actionKey },
    );
    return res.data;
  } catch (err) {
    if (err instanceof ContractApiError && err.code === 'operation_not_found') {
      return null;
    }
    throw err;
  }
}

export async function readStage4FinanceOperation(
  chapterId: string,
  operationId: string,
): Promise<FinanceOperationReceipt | null> {
  try {
    const res = await s4Get<{ data: FinanceOperationReceipt }>(
      `/chapters/${chapterId}/finance-operations/${operationId}`,
    );
    return res.data;
  } catch (err) {
    if (err instanceof ContractApiError && err.code === 'operation_not_found') {
      return null;
    }
    throw err;
  }
}

export async function findStage4ProcurementOperationByKey(
  chapterId: string,
  operationName: ProcurementOperationName,
  actionKey: string,
): Promise<ProcurementOperationReceipt | null> {
  try {
    const res = await s4Get<{ data: ProcurementOperationReceipt }>(
      `/chapters/${chapterId}/procurement-operations/by-key`,
      { operation_name: operationName, action_key: actionKey },
    );
    return res.data;
  } catch (err) {
    if (err instanceof ContractApiError && err.code === 'operation_not_found') {
      return null;
    }
    throw err;
  }
}

export async function readStage4ProcurementOperation(
  chapterId: string,
  operationId: string,
): Promise<ProcurementOperationReceipt | null> {
  try {
    const res = await s4Get<{ data: ProcurementOperationReceipt }>(
      `/chapters/${chapterId}/procurement-operations/${operationId}`,
    );
    return res.data;
  } catch (err) {
    if (err instanceof ContractApiError && err.code === 'operation_not_found') {
      return null;
    }
    throw err;
  }
}

export async function listStage4PaymentAccountCandidates(
  chapterId: string,
  channel: 'all' | 'cash' | 'gcash' = 'all',
  q?: string,
): Promise<PaymentAccountCandidate[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    s4Get<Stage4PagedResult<PaymentAccountCandidate>>(
      `/chapters/${chapterId}/candidates/payment-accounts`,
      { channel, q, limit: 100, cursor },
    ),
  );
  return items;
}

export async function listStage4StockLots(
  chapterId: string,
  params: { variant_id?: string; location_id?: string } = {},
): Promise<Stage4StockLotSummary[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    s4Get<Stage4PagedResult<Stage4StockLotSummary>>(
      `/chapters/${chapterId}/stock/lots`,
      { ...params, limit: 100, cursor },
    ),
  );
  return items;
}

export async function readStage4StockLot(
  chapterId: string,
  stockLotId: string,
): Promise<Stage4StockLotSummary> {
  const res = await s4Get<{ data: Stage4StockLotSummary }>(
    `/chapters/${chapterId}/stock/lots/${stockLotId}`,
  );
  return res.data;
}

export async function readStage4StockLotEligibility(
  chapterId: string,
  stockLotId: string,
  params: {
    intended_use?: 'internal_use' | 'sale' | 'booth_custody';
    event_id?: string;
    unit_id?: string;
    quantity?: string;
  } = {},
): Promise<Stage4StockLotEligibility> {
  const res = await s4Get<{ data: Stage4StockLotEligibility }>(
    `/chapters/${chapterId}/stock/lots/${stockLotId}/eligibility`,
    params,
  );
  return res.data;
}

export async function listStage4Ipcs(chapterId: string): Promise<Stage4IpcSummary[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    s4Get<Stage4PagedResult<Stage4IpcSummary>>(`/chapters/${chapterId}/ipcs`, {
      limit: 100,
      cursor,
    }),
  );
  return items;
}

export async function listStage4OpeningRms(chapterId: string): Promise<Stage4OpeningRmSummary[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    s4Get<Stage4PagedResult<Stage4OpeningRmSummary>>(`/chapters/${chapterId}/opening-rms`, {
      limit: 100,
      cursor,
    }),
  );
  return items;
}

export async function listStage4RequestingUnits(
  chapterId: string,
  q?: string,
): Promise<Stage4RequestingUnitCandidate[]> {
  const { items } = await listAllStage4Pages((cursor) =>
    s4Get<Stage4PagedResult<Stage4RequestingUnitCandidate>>(
      `/chapters/${chapterId}/candidates/requesting-units`,
      { q, limit: 100, cursor },
    ),
  );
  return items;
}

export type Stage4PurposeSupport = AllEvidencePurpose;
export type Stage4QuarantineDispositionType = AdjQuarantineDisposition;
export type { SettingBlocker };
