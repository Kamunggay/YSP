import { formatScaledUnits, parseScaledUnits } from '../api/stage4Client.ts';
import type {
  Adj,
  AdjApprovalRoute,
  AdjApprovalSlot,
  AdjClaimLineInput,
  AdjClaimSourceCandidate,
  AdjInspectionLine,
  AdjRecountLine,
  AdjVarianceLineInput,
  Booth,
  BoothCashReconciliationSummary,
  BoothCheckout,
  BoothClosureBlocker,
  BoothCount,
  BoothReturn,
  PrepareBoothReturnInput,
  Stage4IpcSummary,
  Stage4StockLotEligibility,
  Stage4StockLotSummary,
} from '../api/stage4Types.ts';
import type { WorkspaceTab } from '../api/types.ts';
import type { CandidateStockLot } from '../api/useStage2Candidates.ts';
import type { SearchablePickerOption } from '../components/Stage2RecordPicker.tsx';
import type { RealtimeStatus } from '../realtime/reverbClient.ts';

export function isStage4WriteHeld(realtimeStatus: RealtimeStatus = 'connected'): boolean {
  return realtimeStatus !== 'connected';
}

export function stage4WriteHoldReason(realtimeStatus: RealtimeStatus = 'connected'): string | null {
  if (realtimeStatus === 'connected') {
    return null;
  }
  if (realtimeStatus === 'denied') {
    return 'Live updates are restricted for this chapter. Refresh access before submitting changes.';
  }
  if (realtimeStatus === 'stale_reconnect') {
    return 'Live updates briefly disconnected. Submissions are paused until the connection refreshes.';
  }
  return 'Live updates are reconnecting. Submissions are paused until the latest chapter data syncs.';
}

export function createSelectionGuardController() {
  let generation = 0;
  return {
    invalidate: () => {
      generation += 1;
    },
    capture: () => {
      const started = generation;
      return () => started === generation;
    },
  };
}

export const BTH06_RECONCILIATION_METRICS: ReadonlyArray<{
  key: keyof BoothCashReconciliationSummary;
  label: string;
}> = [
  { key: 'float_issued_php', label: 'Float Issued' },
  { key: 'prior_verified_float_returns_php', label: 'Prior Float Returns' },
  { key: 'float_still_due_php', label: 'Float Still Due' },
  { key: 'verified_cash_sales_php', label: 'Verified Cash Sales' },
  { key: 'executed_booth_cash_refunds_php', label: 'Executed Cash Refunds' },
  { key: 'prior_verified_sales_remittances_php', label: 'Prior Sales Remittances' },
  { key: 'sales_cash_still_due_php', label: 'Sales Cash Still Due' },
  { key: 'expected_cash_due_php', label: 'Expected Cash Due' },
  { key: 'actual_counted_cash_php', label: 'Actual Counted Cash' },
  { key: 'cash_difference_php', label: 'Cash Difference' },
  { key: 'gcash_expected_total_php', label: 'GCash Expected Total' },
  { key: 'gcash_verified_total_php', label: 'GCash Verified Total' },
  { key: 'gcash_difference_php', label: 'GCash Difference' },
];

export type BlockerJumpTarget =
  | { kind: 'adj'; adjId: string }
  | {
      kind: 'tab';
      tab: WorkspaceTab;
      boothSection?: 'setup' | 'checkout' | 'float' | 'history';
      posSection?: 'pos' | 'manual_or' | 'sales';
    }
  | {
      kind: 'closeout_panel';
      panel: 'return' | 'remittance_cash' | 'remittance_gcash' | 'closeout_review';
      variantId?: string;
    };

export function resolveClosureBlockerTarget(
  blocker: BoothClosureBlocker,
  knownVariantIds: ReadonlySet<string> = new Set(),
): BlockerJumpTarget {
  switch (blocker.code) {
    case 'unresolved_damage_adj':
    case 'unresolved_count_variance_adj':
      return { kind: 'adj', adjId: blocker.resource_id };
    case 'manual_or_unreconciled':
    case 'manual_or_missing_numbers':
      return { kind: 'tab', tab: 'booth_pos_manual', posSection: 'manual_or' };
    case 'float_unreconciled':
      return { kind: 'tab', tab: 'booth_setup_checkout', boothSection: 'float' };
    case 'remaining_custody':
      return {
        kind: 'closeout_panel',
        panel: 'return',
        variantId: knownVariantIds.has(blocker.resource_id) ? blocker.resource_id : undefined,
      };
    case 'cash_unreconciled':
      return { kind: 'closeout_panel', panel: 'remittance_cash' };
    case 'gcash_unreconciled':
      return { kind: 'closeout_panel', panel: 'remittance_gcash' };
    case 'independent_review_missing':
      return { kind: 'closeout_panel', panel: 'closeout_review' };
  }
}

export interface ReturnLineAllocationDraft {
  id: string;
  availableQuantity: string;
  variantId: string;
  lotId: string;
  basisSegmentId: string;
  offsetQuantity: string;
  quantity: string;
}

export interface ClaimLineDraft {
  sourceLineId: string;
  selected: boolean;
  quantity: string;
}

export interface VarianceLineDraft {
  source_line_id: string;
  variant_id: string;
  stock_lot_id: string | null;
  expected_quantity: string;
  counted_quantity: string;
}

export interface InspectionLineDraft {
  source_line_id: string;
  resalable_quantity: string;
  unsalable_nondefective_quantity: string;
  defective_quantity: string;
}

export interface ReplacementAllocationDraft {
  source_line_id: string;
  variant_id: string;
  stock_lot_id: string;
  basis_segment_id: string;
  offset_quantity: string;
  quantity: string;
  unit_value_php: string;
}

export interface LotOptionMeta {
  id: string;
  variantId: string;
  custody: string;
  condition: string;
  locationId: string;
  availableQty: string;
  segments: Array<{ basis_segment_id: string; offset_quantity: string; quantity: string }>;
}

export interface SegmentOptionMeta {
  basis_segment_id: string;
  offset_quantity: string;
  quantity: string;
}

function addDecimalStrings(a: string, b: string): string {
  const scale = 6;
  const total = (parseScaledUnits(a || '0', scale) ?? 0n) + (parseScaledUnits(b || '0', scale) ?? 0n);
  const whole = total / 1_000_000n;
  const frac = (total < 0n ? -total : total) % 1_000_000n;
  if (frac === 0n) {
    return whole.toString();
  }
  const fracStr = frac.toString().padStart(scale, '0').replace(/0+$/, '');
  return `${whole.toString()}.${fracStr}`;
}

export function buildLotPickerOptions(params: {
  stockLots: Stage4StockLotSummary[];
  candidateLots: CandidateStockLot[];
  checkouts?: BoothCheckout[];
  lotDetailsById?: Record<string, Stage4StockLotSummary>;
  describeVariant: (variantId: string) => string;
  describeLocation: (locationId: string) => string;
  variantIdFilter?: string;
  custodyFilter?: 'booth' | 'stockroom' | 'quarantine';
}): Array<SearchablePickerOption<LotOptionMeta>> {
  const merged = new Map<string, LotOptionMeta>();

  for (const lot of params.stockLots) {
    const detailed = params.lotDetailsById?.[lot.id];
    const segs =
      detailed?.segments ??
      lot.segments ??
      (lot.basis_segment_id
        ? [
            {
              basis_segment_id: lot.basis_segment_id,
              offset_quantity: '0',
              quantity: lot.available_quantity ?? lot.quantity ?? '0',
            },
          ]
        : []);
    merged.set(lot.id, {
      id: lot.id,
      variantId: lot.variant_id,
      custody: (detailed?.custody ?? lot.custody ?? 'stockroom').toLowerCase(),
      condition: (detailed?.condition ?? lot.condition ?? 'usable').toLowerCase(),
      locationId: detailed?.location_id ?? lot.location_id,
      availableQty: detailed?.available_quantity ?? lot.available_quantity ?? lot.quantity ?? '0',
      segments: segs,
    });
  }

  for (const lot of params.candidateLots) {
    if (!merged.has(lot.id)) {
      merged.set(lot.id, {
        id: lot.id,
        variantId: lot.variant_id,
        custody: (lot.custody ?? 'stockroom').toLowerCase(),
        condition: (lot.condition ?? 'usable').toLowerCase(),
        locationId: lot.location_id,
        availableQty: lot.available_quantity ?? lot.on_hand_quantity ?? '0',
        segments: [],
      });
    }
  }

  for (const co of params.checkouts ?? []) {
    if (co.status !== 'posted') {
      continue;
    }
    for (const line of co.material.lines) {
      const existing = merged.get(line.lot_id);
      if (existing) {
        if (existing.segments.length === 0 && line.ranges.length > 0) {
          existing.segments = line.ranges.map((r) => ({
            basis_segment_id: r.basis_segment_id,
            offset_quantity: r.offset_quantity,
            quantity: r.quantity,
          }));
        }
        continue;
      }
      merged.set(line.lot_id, {
        id: line.lot_id,
        variantId: line.variant_id,
        custody: 'booth',
        condition: 'usable',
        locationId: co.material.booth_id,
        availableQty: line.actual_quantity,
        segments: line.ranges.map((r) => ({
          basis_segment_id: r.basis_segment_id,
          offset_quantity: r.offset_quantity,
          quantity: r.quantity,
        })),
      });
    }
  }

  const rows = [...merged.values()].filter((row) => {
    if (params.variantIdFilter && row.variantId !== params.variantIdFilter) {
      return false;
    }
    if (params.custodyFilter === 'booth') {
      return row.custody === 'booth';
    }
    if (params.custodyFilter === 'quarantine') {
      return (
        row.condition === 'damaged' ||
        row.condition === 'defective' ||
        row.condition === 'quarantined' ||
        row.condition === 'unsalable_nondefective'
      );
    }
    if (params.custodyFilter === 'stockroom') {
      return row.custody !== 'booth' && row.condition === 'usable';
    }
    return true;
  });

  return rows.map((row) => {
    const variantLabel = params.describeVariant(row.variantId);
    const locationLabel = params.describeLocation(row.locationId);
    return {
      id: row.id,
      primaryLabel: `${variantLabel} · ${row.availableQty} units`,
      secondaryLabel: `${locationLabel} · custody: ${row.custody} · condition: ${row.condition}`,
      badge: row.condition,
      badgeTone: row.condition === 'usable' ? 'ready' : 'warning',
      searchText: `${variantLabel} ${locationLabel} ${row.custody} ${row.condition} ${row.availableQty}`,
      meta: row,
    };
  });
}

export function buildSegmentPickerOptions(params: {
  lotId: string;
  checkouts?: BoothCheckout[];
  lotDetailsById?: Record<string, Stage4StockLotSummary>;
  lotEligibilityById?: Record<string, Stage4StockLotEligibility>;
}): Array<SearchablePickerOption<SegmentOptionMeta>> {
  if (!params.lotId) {
    return [];
  }
  const bySeg = new Map<string, SegmentOptionMeta>();

  const elig = params.lotEligibilityById?.[params.lotId];
  for (const fi of elig?.free_intervals ?? []) {
    bySeg.set(`${fi.basis_segment_id}:${fi.offset_quantity}`, {
      basis_segment_id: fi.basis_segment_id,
      offset_quantity: fi.offset_quantity,
      quantity: fi.quantity,
    });
  }

  const detail = params.lotDetailsById?.[params.lotId];
  for (const seg of detail?.segments ?? []) {
    const key = `${seg.basis_segment_id}:${seg.offset_quantity}`;
    if (!bySeg.has(key)) {
      bySeg.set(key, {
        basis_segment_id: seg.basis_segment_id,
        offset_quantity: seg.offset_quantity,
        quantity: seg.quantity,
      });
    }
  }
  if (detail?.basis_segment_id && bySeg.size === 0) {
    bySeg.set(`${detail.basis_segment_id}:0`, {
      basis_segment_id: detail.basis_segment_id,
      offset_quantity: '0',
      quantity: detail.available_quantity ?? detail.quantity ?? '0',
    });
  }

  for (const co of params.checkouts ?? []) {
    if (co.status !== 'posted') {
      continue;
    }
    for (const line of co.material.lines) {
      if (line.lot_id !== params.lotId) {
        continue;
      }
      for (const r of line.ranges) {
        const key = `${r.basis_segment_id}:${r.offset_quantity}`;
        if (!bySeg.has(key)) {
          bySeg.set(key, {
            basis_segment_id: r.basis_segment_id,
            offset_quantity: r.offset_quantity,
            quantity: r.quantity,
          });
        }
      }
    }
  }

  return [...bySeg.values()].map((seg, idx) => ({
    id: seg.basis_segment_id,
    primaryLabel: `Segment ${idx + 1} · offset ${seg.offset_quantity}`,
    secondaryLabel: `${seg.quantity} units available`,
    badge: `${seg.quantity} avail`,
    badgeTone: Number(seg.quantity) > 0 ? 'ready' : 'neutral',
    searchText: `segment ${idx + 1} offset ${seg.offset_quantity} ${seg.quantity}`,
    meta: seg,
  }));
}

function remainingUsableByVariant(count: BoothCount, returns: BoothReturn[]): Map<string, bigint> {
  const remaining = new Map(count.lines.map((line) => [
    line.variant_id, parseScaledUnits(line.usable_quantity, 6) ?? 0n,
  ]));
  for (const ret of returns) {
    if (ret.material.count_id !== count.id || ret.status === 'canceled') {
      continue;
    }
    for (const line of ret.material.lines) {
      const units = parseScaledUnits(line.quantity, 6) ?? 0n;
      remaining.set(line.variant_id, (remaining.get(line.variant_id) ?? 0n) - units);
    }
  }
  return remaining;
}

export function deriveReturnAllocationsFromCount(params: {
  count: BoothCount | null;
  returns: BoothReturn[];
  stockLots: Stage4StockLotSummary[];
  lotEligibilityById: Record<string, Stage4StockLotEligibility>;
}): ReturnLineAllocationDraft[] {
  const { count } = params;
  if (!count) {
    return [];
  }
  const remainingByVariant = remainingUsableByVariant(count, params.returns);
  const drafts: ReturnLineAllocationDraft[] = [];
  for (const [variantId, usable] of remainingByVariant) {
    let remaining = usable;
    if (remaining <= 0n || !variantId) {
      continue;
    }
    for (const lot of params.stockLots.filter((lot) => lot.variant_id === variantId)) {
      for (const range of params.lotEligibilityById[lot.id]?.free_intervals ?? []) {
        const available = parseScaledUnits(range.quantity, 6) ?? 0n;
        if (available <= 0n) {
          continue;
        }
        const quantity = remaining < available ? remaining : available;
        remaining -= quantity;
        drafts.push({
          id: `${count.id}:${lot.id}:${range.basis_segment_id}:${range.offset_quantity}`,
          variantId,
          lotId: lot.id,
          basisSegmentId: range.basis_segment_id,
          offsetQuantity: range.offset_quantity,
          availableQuantity: range.quantity,
          quantity: formatScaledUnits(quantity, 6).replace(/\.?0+$/, ''),
        });
      }
    }
  }
  return drafts;
}

export function buildPrepareBoothReturnPayload(params: {
  booth: Booth | null;
  selectedCount: BoothCount | null;
  stockroomReceiverId: string;
  returns: BoothReturn[];
  allocations: ReturnLineAllocationDraft[];
}):
  | { ok: true; payload: PrepareBoothReturnInput }
  | { ok: false; reason: string } {
  if (!params.booth) {
    return { ok: false, reason: 'Select a booth first.' };
  }
  if (!params.selectedCount) {
    return { ok: false, reason: 'Select a closing count sheet first.' };
  }
  const receiverId = params.stockroomReceiverId.trim();
  if (!receiverId) {
    return { ok: false, reason: 'Select a stockroom receiver officer.' };
  }
  if (params.allocations.length === 0) {
    return { ok: false, reason: 'Selected closing count has no positive usable return quantities.' };
  }
  const lines = new Map<string, PrepareBoothReturnInput['lines'][number]>();
  const remainingByVariant = remainingUsableByVariant(params.selectedCount, params.returns);
  for (const alloc of params.allocations) {
    const qty = alloc.quantity.trim() || '0';
    const units = parseScaledUnits(qty, 6);
    const available = parseScaledUnits(alloc.availableQuantity, 6) ?? 0n;
    if (units === 0n) {
      continue;
    }
    if (units === null || units > available || !alloc.variantId || !alloc.lotId || !alloc.basisSegmentId) {
      return { ok: false, reason: 'Enter a quantity within the available stock range.' };
    }
    const remaining = (remainingByVariant.get(alloc.variantId) ?? 0n) - units;
    if (remaining < 0n) {
      return { ok: false, reason: 'Return quantities cannot exceed the remaining usable closing count.' };
    }
    remainingByVariant.set(alloc.variantId, remaining);
    const line = lines.get(alloc.lotId) ?? {
      variant_id: alloc.variantId, lot_id: alloc.lotId, quantity: '0', ranges: [],
    };
    line.quantity = addDecimalStrings(line.quantity, qty);
    line.ranges.push({
      stock_lot_id: alloc.lotId,
      basis_segment_id: alloc.basisSegmentId,
      offset_quantity: alloc.offsetQuantity,
      quantity: qty,
    });
    lines.set(alloc.lotId, line);
  }
  if (lines.size === 0) {
    return { ok: false, reason: 'Enter at least one positive return quantity.' };
  }
  return {
    ok: true,
    payload: {
      expected_booth_version: params.booth.version,
      count_id: params.selectedCount.id,
      stockroom_receiver_id: receiverId,
      lines: [...lines.values()],
    },
  };
}

export function deriveInitialClaimLineDrafts(
  source: AdjClaimSourceCandidate | null,
  existingLines?: AdjClaimLineInput[],
): Record<string, ClaimLineDraft> {
  if (!source) {
    return {};
  }
  const existingMap = new Map((existingLines ?? []).map((l) => [l.source_line_id, l.claimed_quantity]));
  const result: Record<string, ClaimLineDraft> = {};
  for (const line of source.lines) {
    const priorQty = existingMap.get(line.source_line_id);
    const hasPrior = priorQty !== undefined;
    const defaultSelected = hasPrior || Number(line.remaining_claimable_quantity) > 0;
    result[line.source_line_id] = {
      sourceLineId: line.source_line_id,
      selected: defaultSelected,
      quantity: priorQty ?? line.remaining_claimable_quantity,
    };
  }
  return result;
}

export function deriveVarianceDraftsFromBoothCount(
  count: Pick<BoothCount, 'id' | 'lines'> | null,
  kind: 'booth_count_variance' | 'booth_damage',
): VarianceLineDraft[] {
  if (!count) {
    return [];
  }
  return count.lines.map((line, index) => ({
    source_line_id: line.line_id ?? line.id ?? `${count.id}-line-${index + 1}`,
    variant_id: line.variant_id,
    stock_lot_id: null,
    expected_quantity: line.expected_quantity,
    counted_quantity:
      kind === 'booth_damage'
        ? line.damaged_quantity
        : addDecimalStrings(line.usable_quantity, line.damaged_quantity),
  }));
}

export function deriveVarianceDraftsFromIpc(ipc: Stage4IpcSummary | null): VarianceLineDraft[] {
  if (!ipc || !ipc.lines || ipc.lines.length === 0) {
    return [];
  }
  return ipc.lines.map((line, index) => ({
    source_line_id: line.line_id ?? line.id ?? `${ipc.id}-line-${index + 1}`,
    variant_id: line.variant_id,
    stock_lot_id: null,
    expected_quantity: line.expected_quantity ?? '0',
    counted_quantity: line.counted_quantity ?? '0',
  }));
}

export function deriveInitialInspectionDrafts(adj: Adj | null): Record<string, InspectionLineDraft> {
  if (!adj || !('lines' in adj) || !adj.adj_kind.startsWith('claim_')) {
    return {};
  }
  const existing = new Map<string, AdjInspectionLine>();
  if ('inspection' in adj && adj.inspection) {
    for (const row of adj.inspection.lines) {
      existing.set(row.source_line_id, row);
    }
  }
  const drafts: Record<string, InspectionLineDraft> = {};
  for (const line of adj.lines as AdjClaimLineInput[]) {
    const prior = existing.get(line.source_line_id);
    drafts[line.source_line_id] = {
      source_line_id: line.source_line_id,
      resalable_quantity: prior?.resalable_quantity ?? '0',
      unsalable_nondefective_quantity: prior?.unsalable_nondefective_quantity ?? '0',
      defective_quantity: prior?.defective_quantity ?? line.claimed_quantity,
    };
  }
  return drafts;
}

export function deriveInitialRecountDrafts(adj: Adj | null): Record<string, string> {
  if (!adj || adj.adj_kind.startsWith('claim_')) {
    return {};
  }
  const existing = new Map<string, AdjRecountLine>();
  if ('recount' in adj && adj.recount) {
    for (const row of adj.recount.lines) {
      existing.set(row.source_line_id, row);
    }
  }
  const drafts: Record<string, string> = {};
  for (const line of adj.lines as AdjVarianceLineInput[]) {
    const prior = existing.get(line.source_line_id);
    drafts[line.source_line_id] = prior?.recounted_quantity ?? line.counted_quantity;
  }
  return drafts;
}

export function pickDefaultApprovalSlot(route: AdjApprovalRoute | null | undefined): AdjApprovalSlot {
  if (!route) {
    return 'ordinary_claim';
  }
  const eligibleRemaining = route.eligible_slots_for_actor.find((slot) =>
    route.remaining_slots.includes(slot),
  );
  if (eligibleRemaining) {
    return eligibleRemaining;
  }
  if (route.remaining_slots.length > 0) {
    return route.remaining_slots[0];
  }
  if (route.eligible_slots_for_actor.length > 0) {
    return route.eligible_slots_for_actor[0];
  }
  return route.required_slots[0] ?? 'ordinary_claim';
}

export function pickEffectiveApprovalSlot(
  route: AdjApprovalRoute | null | undefined,
  currentSlot: AdjApprovalSlot,
): AdjApprovalSlot {
  if (!route) {
    return currentSlot;
  }
  const allowedOptions = route.remaining_slots.length > 0 ? route.remaining_slots : route.required_slots;
  if (allowedOptions.includes(currentSlot)) {
    return currentSlot;
  }
  return pickDefaultApprovalSlot(route);
}

export function deriveReplacementAllocationDrafts(params: {
  adj: Adj | null;
  stockLots: Stage4StockLotSummary[];
  lotDetailsById: Record<string, Stage4StockLotSummary>;
  lotEligibilityById: Record<string, Stage4StockLotEligibility>;
}): Record<string, ReplacementAllocationDraft> {
  if (!params.adj || !('replacement_entitlement' in params.adj)) {
    return {};
  }
  const result: Record<string, ReplacementAllocationDraft> = {};
  for (const ent of params.adj.replacement_entitlement) {
    const candidateLot = params.stockLots.find(
      (lot) =>
        lot.variant_id === ent.variant_id &&
        (lot.custody ?? 'stockroom').toLowerCase() !== 'booth' &&
        (lot.condition ?? 'usable').toLowerCase() === 'usable',
    );
    const stockLotId = candidateLot?.id ?? '';
    const segOpts = stockLotId
      ? buildSegmentPickerOptions({
          lotId: stockLotId,
          lotDetailsById: params.lotDetailsById,
          lotEligibilityById: params.lotEligibilityById,
        })
      : [];
    result[ent.source_line_id] = {
      source_line_id: ent.source_line_id,
      variant_id: ent.variant_id,
      stock_lot_id: stockLotId,
      basis_segment_id: segOpts[0]?.meta.basis_segment_id ?? '',
      offset_quantity: segOpts[0]?.meta.offset_quantity ?? '0',
      quantity: ent.quantity,
      unit_value_php: ent.unit_value_php,
    };
  }
  return result;
}
