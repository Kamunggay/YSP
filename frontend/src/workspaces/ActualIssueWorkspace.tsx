import { useEffect, useEffectEvent, useState } from 'react';
import { actionBlockReason, isActionPermitted, unwrapMutationData } from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import { apiGet, apiGetText, apiMutate, buildQuery, ContractApiError, formatManilaTime, newActionKey } from '../api/client.ts';
import type { ChapterAccessSnapshot, WorkspaceTab } from '../api/types.ts';
import { readAuthorizedPages } from '../api/pagination.ts';
import { SearchableRecordPicker } from '../components/SearchableRecordPicker.tsx';
import { useSelectionGuard } from '../state/useSelectionGuard.ts';
import { OperationBanner } from '../components/OperationBanner.tsx';
import {
  emptyEvidenceBinding,
  emptyStockTarget,
  toWireEvidenceBinding,
  toWireTargets,
  type EvidenceBindingValue,
  type StockRangeInput,
  type StockTargetInput,
} from '../components/structuredInputHelpers.ts';
import { EvidenceBindingFields } from '../components/StructuredInputRows.tsx';
import { memoryDraftStore } from '../state/memoryDraftStore.ts';

interface IssueLineSelectionInput {
  rf_line_id: string;
  reservation_id: string;
  expected_reservation_material_version: string;
  targets: StockTargetInput[];
}

interface Versions {
  version: number;
  material_version: number;
}

interface Rf extends Versions {
  id: string;
  reference: string;
  status: string;
  purpose?: string | null;
  booth_id?: string | null;
  justification: string;
  requesting_unit_id: string | null;
  progress_version: number;
  lines: { id: string; identity_at_approval: { variant_code?: string; variant_label?: string; unit_code?: string } | null }[];
}

interface Reservation extends Versions {
  id: string;
  rf_id: string;
  rf_line_id: string;
  active_hold_ids: string[];
  allocations: StockRangeInput[];
}

interface Issue extends Versions {
  id: string;
  rf_id: string;
  reference: string;
  status: string;
  recipient_id: string;
  recipient_name: string;
  created_by: string;
  snapshot: { target: { purpose: 'actual_issue'; record_id: string }; material_version: number; sha256: string };
  acknowledgment: { acknowledgment_id: string } | null;
  lines: (StockRangeInput & { reservation_id: string })[];
}

interface IssueWire extends Omit<Issue, 'created_by' | 'recipient_id' | 'recipient_name' | 'lines'> {
  chapter_id: string;
  created_by: string | { user_id: string };
  recipient_id?: string;
  recipient_name?: string;
  lines?: (Omit<StockRangeInput, 'quantity'> & { reservation_id: string; issued_quantity: string })[];
  material?: {
    recipient: { user_id?: string; display_name?: string };
    lines: { reservation_id: string; ranges?: StockRangeInput[] }[];
  };
}

function readIssue(data: IssueWire): Issue {
  const material = data.material;
  return {
    ...data,
    created_by: typeof data.created_by === 'string' ? data.created_by : data.created_by.user_id,
    recipient_id: material?.recipient?.user_id ?? data.recipient_id ?? '',
    recipient_name: material?.recipient?.display_name ?? data.recipient_name ?? '',
    lines: typeof data.created_by === 'string'
      ? (data.lines ?? []).map(({ issued_quantity, ...range }) => ({ ...range, quantity: issued_quantity }))
      : (material?.lines ?? []).flatMap((line) => (line.ranges ?? []).map((range) => ({ ...range, reservation_id: line.reservation_id }))),
  };
}

interface Officer {
  user_id: string;
  display_name: string;
  public_id: string;
}

interface UploadedEvidence extends EvidenceBindingValue {
  chapter_id: string;
  target: { purpose: string; record_id: string };
  technical_state: string;
  uploaded_at: string;
  uploaded_by_name?: string;
  version: number;
}

interface StockLot {
  id: string;
  material_version: number;
  stock_version: number;
  source: { reference: string };
}

interface SignedEvidence extends UploadedEvidence {
  snapshotSha: string;
}

interface IssueDraft {
  rfId?: string;
  issueId?: string;
  opKind?: IssueOpKind;
  recipientId?: string;
  handedOverAt?: string;
  acknowledgedAt?: string;
  acceptsPartial?: boolean;
  issueLines?: IssueLineSelectionInput[];
  reviseReason?: string;
  reconcileReason?: string;
  finding?: 'no_handover' | 'handed_over_unposted' | 'committed' | 'disputed';
}

interface StockHold {
  id: string;
  ranges: StockRangeInput[];
}

function units(value: string): bigint {
  const [whole, fraction = ''] = value.split('.');
  return BigInt(whole + fraction.padEnd(6, '0'));
}

function quantity(value: bigint): string {
  const fraction = String(value % 1000000n).padStart(6, '0').replace(/0+$/, '');
  return String(value / 1000000n) + (fraction ? '.' + fraction : '');
}

function unheldRanges(range: StockRangeInput, holds: StockRangeInput[]): StockRangeInput[] {
  const start = units(range.offset_quantity);
  const end = start + units(range.quantity);
  const blocked = holds.filter((hold) => hold.stock_lot_id === range.stock_lot_id).map((hold) => {
    const from = units(hold.offset_quantity);
    return { from, to: from + units(hold.quantity) };
  }).filter(({ from, to }) => from < end && to > start)
    .sort((left, right) => left.from < right.from ? -1 : Number(left.from > right.from));
  if (!blocked.length) return [range];
  const available: StockRangeInput[] = [];
  let cursor = start;
  const add = (to: bigint) => available.push({
    ...range, offset_quantity: quantity(cursor), quantity: quantity(to - cursor),
  });
  for (const hold of blocked) {
    if (hold.from > cursor) add(hold.from);
    if (hold.to > cursor) cursor = hold.to;
  }
  if (cursor < end) add(end);
  return available;
}

type IssueOpKind = 'prepare' | 'revise' | 'ack' | 'post' | 'reconcile';

interface ActualIssueWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  chapterAccess: ChapterAccessSnapshot | null;
  initialRfId?: string | null;
  initialRfLineId?: string | null;
  onNavigateTab?: (tab: WorkspaceTab, opts?: { boothId?: string }) => void;
  onBackToDashboard?: () => void;
}

const ISSUE_REQUIRED_ACTIONS: Record<IssueOpKind, string[]> = {
  prepare: ['issue.prepare', 'rf.read', 'stock.read', 'evidence.read'],
  revise: ['issue.prepare', 'rf.read', 'stock.read', 'evidence.read'],
  ack: ['issue.prepare', 'rf.read', 'stock.read', 'evidence.read', 'issue.post'],
  post: ['issue.post', 'rf.read', 'stock.read', 'evidence.read'],
  reconcile: ['issue.post', 'rf.read', 'stock.read', 'evidence.read'],
};

function isBatchEvidence(record: UploadedEvidence, chapterId: string, issueId: string) {
  return record.technical_state === 'ready' && record.chapter_id === chapterId
    && record.target.purpose === 'actual_issue' && record.target.record_id === issueId;
}

function matchesLotPins(lot: StockLot, target: StockTargetInput) {
  return lot.id === target.stock_lot_id && String(lot.material_version) === target.expected_lot_material_version
    && String(lot.stock_version) === target.expected_stock_version;
}

function rangeMatches(available: StockRangeInput, target: StockRangeInput) {
  return available.stock_lot_id === target.stock_lot_id && available.basis_segment_id === target.basis_segment_id
    && available.offset_quantity === target.offset_quantity;
}

function compareRanges(left: StockRangeInput, right: StockRangeInput) {
  const byLot = left.stock_lot_id.localeCompare(right.stock_lot_id);
  const byBasis = left.basis_segment_id.localeCompare(right.basis_segment_id);
  const offset = units(left.offset_quantity) - units(right.offset_quantity);
  return byLot || byBasis || (offset < 0n ? -1 : Number(offset > 0n));
}

function fitsRange(available: StockRangeInput, target: StockRangeInput) {
  return /^(0|[1-9]\d*)(\.\d{1,6})?$/.test(target.quantity)
    && units(target.quantity) > 0n && units(target.quantity) <= units(available.quantity);
}

function clearIssueLine(row: IssueLineSelectionInput): IssueLineSelectionInput {
  return { ...emptyIssueLine(), targets: row.targets.map(({ quantity }) => ({ ...emptyStockTarget(), quantity })) };
}

function emptyIssueLine(): IssueLineSelectionInput {
  return {
    rf_line_id: '',
    reservation_id: '',
    expected_reservation_material_version: '1',
    targets: [emptyStockTarget()],
  };
}

export function ActualIssueWorkspace({
  userId,
  chapterId,
  refreshSignal,
  chapterAccess,
  initialRfId = null,
  initialRfLineId = null,
  onNavigateTab,
  onBackToDashboard,
}: ActualIssueWorkspaceProps) {
  const [viewTab, setViewTab] = useState<'workflow' | 'inspect' | 'status'>('workflow');
  const formKey = 'actual_issue_editor';

  const [initialDraft] = useState<IssueDraft>(() => {
    const saved = memoryDraftStore.getDraft(userId, chapterId, formKey);
    return saved ? JSON.parse(saved.payloadJson) as IssueDraft : {};
  });
  const matchesInitialRf = !initialRfId || !initialDraft.rfId || initialDraft.rfId === initialRfId;
  const [dirty, setDirty] = useState(() => Boolean(memoryDraftStore.getDraft(userId, chapterId, formKey)));
  const [rfId, setRfId] = useState(initialRfId ?? initialDraft.rfId ?? '');
  const [issueId, setIssueId] = useState(matchesInitialRf ? (initialDraft.issueId ?? '') : '');
  const [opKind, setOpKind] = useState<IssueOpKind>(initialDraft.opKind ?? 'prepare');

  const [recipientId, setRecipientId] = useState(matchesInitialRf ? (initialDraft.recipientId ?? '') : '');
  const [handedOverAt, setHandedOverAt] = useState(initialDraft.handedOverAt ?? '');
  const [acknowledgedAt, setAcknowledgedAt] = useState(initialDraft.acknowledgedAt ?? '');
  const [acceptsPartial, setAcceptsPartial] = useState(initialDraft.acceptsPartial ?? false);
  const [reviseReason, setReviseReason] = useState(initialDraft.reviseReason ?? '');
  const [issueLines, setIssueLines] = useState(() => {
    if (matchesInitialRf && initialDraft.issueLines && initialDraft.issueLines.length > 0) {
      return initialDraft.issueLines;
    }
    return [{ ...emptyIssueLine(), rf_line_id: initialRfLineId ?? '' }];
  });
  const [matchesPaper, setMatchesPaper] = useState(false);
  const [rfs, setRfs] = useState<Rf[]>([]);
  const [workflow, setWorkflow] = useState<{ rf: Rf; issues: Issue[]; reservations: Reservation[] }>();
  const [issueDetail, setIssueDetail] = useState<Issue>();
  const [lots, setLots] = useState<StockLot[]>([]);
  const [evidenceChoices, setEvidenceChoices] = useState<UploadedEvidence[]>([]);
  const [candidateResult, setCandidateResult] = useState<{ rfId: string; unitId: string; rows: Officer[] }>();
  const [signedEvidence, setSignedEvidence] = useState<SignedEvidence>();
  const [reload, setReload] = useState(0);
  const { capture, invalidate } = useSelectionGuard();
  const base = '/api/v1/chapters/' + chapterId;

  const [finding, setFinding] = useState<'no_handover' | 'handed_over_unposted' | 'committed' | 'disputed'>(
    initialDraft.finding ?? 'no_handover',
  );
  const [reconcileReason, setReconcileReason] = useState(initialDraft.reconcileReason ?? '');
  const [attachReconcileEvidence, setAttachReconcileEvidence] = useState(false);
  const [evidenceBinding, setEvidenceBinding] = useState(emptyEvidenceBinding);

  const [detailJson, setDetailJson] = useState<unknown>(null);
  const [printHtml, setPrintHtml] = useState<string | null>(null);
  const [lookupKey, setLookupKey] = useState('');
  const [lookupOpId, setLookupOpId] = useState('');

  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const [replayed, setReplayed] = useState(false);

  const rf = workflow?.rf.id === rfId ? workflow.rf : undefined;
  const isBoothCheckoutRf = rf?.purpose === 'booth_checkout';
  const boothIssueBlockReason =
    isBoothCheckoutRf && opKind !== 'reconcile'
      ? 'Booth checkout requisitions must be prepared, signed, and posted in Booth Setup & Checkout (generic Actual Issue handover actions are disabled for booth_checkout RFs).'
      : null;
  const opBlockReason =
    boothIssueBlockReason ?? actionBlockReason(chapterAccess, ...ISSUE_REQUIRED_ACTIONS[opKind]);

  const canReadIssues = isActionPermitted(chapterAccess, ...ISSUE_REQUIRED_ACTIONS.prepare);
  const issues = rf && canReadIssues ? workflow?.issues ?? [] : [];
  const reservations = rf ? workflow?.reservations ?? [] : [];
  const selectedIssue = canReadIssues && rf && issueDetail?.rf_id === rf.id && issueDetail.id === issueId ? issueDetail : undefined;
  const officers = rf && candidateResult?.rfId === rf.id && candidateResult.unitId === rf.requesting_unit_id
    ? candidateResult.rows : [];
  const recipientOptions = opKind === 'prepare' ? officers
    : selectedIssue ? officers.filter((officer) => officer.user_id !== selectedIssue.created_by) : [];

  useEffect(() => {
    if (!dirty) {
      memoryDraftStore.clearDraft(userId, chapterId, formKey);
      return;
    }
    const payloadJson = JSON.stringify({
      rfId, issueId, opKind, recipientId, handedOverAt, acknowledgedAt, acceptsPartial, issueLines,
      reviseReason, reconcileReason, finding,
    } satisfies IssueDraft);
    memoryDraftStore.saveDraft({
      userId, chapterId, formKey, label: 'Actual issue', baseVersion: null, pendingActionKey: null, payloadJson,
    });
  }, [dirty, userId, chapterId, formKey, rfId, issueId, opKind, recipientId, handedOverAt, acknowledgedAt,
    acceptsPartial, issueLines, reviseReason, reconcileReason, finding]);

  const revalidateRf = useEffectEvent((approved: Rf[]) => {
    if (rfId && !approved.some((row) => row.id === rfId)) changeSelection('', 'rf');
  });
  const revalidateBatch = useEffectEvent((batches: Issue[]) => {
    if (issueId && !batches.some((batch) => batch.id === issueId)) changeSelection('', 'issue');
  });
  const revalidateRecipient = useEffectEvent((eligible: Officer[]) => {
    if (recipientId && !eligible.some((row) => row.user_id === recipientId)) {
      invalidate();
      setBusy(false);
      setRecipientId('');
    }
  });

  useEffect(() => {
    if (!isActionPermitted(chapterAccess, 'rf.read')) {
      setRfs([]);
      return undefined;
    }
    let active = true;
    void readAuthorizedPages<Rf>(base + '/internal-rfs', () => active)
      .then((rows) => {
        if (!active) return;
        const approvedOrClosed = rows.filter(
          (row) => row.status === 'approved' || row.status === 'closed',
        );
        setRfs(approvedOrClosed);
        revalidateRf(approvedOrClosed);
      })
      .catch((failure: unknown) => {
        if (!active) return;
        setRfs([]);
        revalidateRf([]);
        setError(failure);
      });
    return () => { active = false; };
  }, [base, chapterAccess, refreshSignal, reload]);

  useEffect(() => {
    if (!rfId || !isActionPermitted(chapterAccess, 'rf.read')) return undefined;
    let active = true;
    const current = () => active;
    const record = base + '/internal-rfs/' + rfId;
    const canReadStock = isActionPermitted(chapterAccess, 'stock.read');
    void Promise.all([
      apiGet<Rf>(record),
      canReadIssues
        ? readAuthorizedPages<IssueWire>(record + '/actual-issues', current)
        : Promise.resolve([] as IssueWire[]),
      canReadStock
        ? readAuthorizedPages<Reservation>(record + '/reservations', current)
        : Promise.resolve([] as Reservation[]),
    ]).then(async ([{ data }, batches, stock]) => {
      if (!active) return;
      if (data.id !== rfId || !['approved', 'closed'].includes(data.status)) {
        throw new Error('The selected requisition is no longer available.');
      }
      const scopedStock = stock.filter((row) => row.rf_id === rfId);
      try {
        if (canReadStock && scopedStock.some((row) => row.active_hold_ids.length > 0)) {
          const holds = await readAuthorizedPages<StockHold>(base + '/stock-holds', current, { status: 'active' });
          if (!active) return;
          const byId = new Map(holds.map((hold) => [hold.id, hold.ranges]));
          for (const reservation of scopedStock) {
            if (!reservation.active_hold_ids.length) continue;
            const ranges = reservation.active_hold_ids.flatMap((id) => byId.get(id) ?? []);
            reservation.allocations = reservation.active_hold_ids.every((id) => byId.has(id))
              ? reservation.allocations.flatMap((range) => unheldRanges(range, ranges)) : [];
          }
        }
      } catch (failure) {
        if (!active) return;
        setError(failure);
        for (const reservation of scopedStock) {
          if (reservation.active_hold_ids.length) reservation.allocations = [];
        }
      }
      const scopedBatches = batches.filter((issue) => issue.rf_id === rfId && issue.chapter_id === chapterId).map(readIssue);
      setWorkflow({ rf: data, issues: scopedBatches, reservations: scopedStock });
      revalidateBatch(scopedBatches);
      setIssueLines((rows) => rows.map((row) => {
        const reservation = scopedStock.find((candidate) => candidate.id === row.reservation_id && candidate.allocations.length > 0);
        return reservation && String(reservation.material_version) === row.expected_reservation_material_version
          ? { ...row, targets: row.targets.map((target) => reservation.allocations.some((range) => rangeMatches(range, target))
            ? target : { ...emptyStockTarget(), quantity: target.quantity }) }
          : clearIssueLine(row);
      }));
    }).catch((failure: unknown) => {
      if (!active) return;
      revalidateRf([]);
      setError(failure);
    });
    return () => { active = false; };
  }, [base, canReadIssues, chapterAccess, chapterId, rfId, refreshSignal, reload]);

  const selectedReservations = issueLines.map((line) => line.reservation_id).join(',');
  useEffect(() => {
    if (!workflow) return;
    let active = true;
    const selection = new Set(selectedReservations.split(','));
    const lotIds = new Set([
      ...workflow.reservations.filter((reservation) => selection.has(reservation.id)).flatMap((reservation) =>
        reservation.allocations.map((range) => range.stock_lot_id)),
      ...(selectedIssue?.lines ?? []).map((line) => line.stock_lot_id),
    ]);
    void Promise.allSettled([...lotIds].map(async (id) => {
      const { data } = await apiGet<StockLot>(base + '/stock/lots/' + id);
      return data;
    })).then((results) => {
      if (!active) return;
      const rows = results.flatMap((result) => result.status === 'fulfilled' ? [result.value] : []);
      setLots(rows);
      setIssueLines((lines) => lines.map((line) => {
        const targets = line.targets.map((target) => !target.stock_lot_id || rows.some((lot) => matchesLotPins(lot, target))
          ? target : { ...emptyStockTarget(), quantity: target.quantity });
        return targets.every((target, index) => target === line.targets[index]) ? line : { ...line, targets };
      }));
      const failure = results.find((result) => result.status === 'rejected');
      if (failure) setError(failure.reason);
    });
    return () => { active = false; };
  }, [base, workflow, selectedIssue, selectedReservations]);

  const unitId = rf?.requesting_unit_id;
  useEffect(() => {
    if (!unitId) return;
    let active = true;
    void readAuthorizedPages<Officer>(base + '/candidates/officers', () => active, {
      duty: 'COMMITTEE_REQUESTER', requesting_unit_id: unitId, exclude_user_id: userId,
    }).then((rows) => {
      if (!active) return;
      setCandidateResult({ rfId, unitId, rows });
      revalidateRecipient(rows);
    }).catch((failure: unknown) => {
      if (!active) return;
      setCandidateResult(undefined);
      revalidateRecipient([]);
      setError(failure);
    });
    return () => { active = false; };
  }, [base, rfId, unitId, userId, refreshSignal, reload]);

  useEffect(() => {
    if (!canReadIssues || !issueId || !rfId) return;
    let active = true;
    void apiGet<IssueWire>(base + '/actual-issues/' + issueId).then(({ data }) => {
      if (!active) return;
      if (data.id !== issueId || data.rf_id !== rfId || data.chapter_id !== chapterId
        || data.snapshot.target.record_id !== issueId || data.snapshot.target.purpose !== 'actual_issue') {
        throw new Error('This handover is unavailable for the selected requisition.');
      }
      setIssueDetail(readIssue(data));
      setSignedEvidence((value) => value?.snapshotSha === data.snapshot.sha256
        && value.target.record_id === issueId ? value : undefined);
    }).catch((failure: unknown) => {
      if (!active) return;
      revalidateBatch([]);
      setError(failure);
    });
    return () => { active = false; };
  }, [base, canReadIssues, chapterId, rfId, issueId, refreshSignal, reload]);

  const snapshotSha = selectedIssue?.snapshot.sha256;
  useEffect(() => {
    if (!snapshotSha || opKind !== 'ack') return;
    let active = true;
    const current = capture();
    void readAuthorizedPages<UploadedEvidence>(base + '/candidates/evidence', () => active && current(), {
      purpose: 'actual_issue', record_id: issueId,
    }).then((rows) => {
      if (!active || !current()) return;
      const eligible = rows.filter((row) => isBatchEvidence(row, chapterId, issueId));
      setEvidenceChoices(eligible);
      setSignedEvidence((value) => eligible.some((candidate) => candidate.version_id === value?.version_id) ? value : undefined);
    }).catch((failure: unknown) => {
      if (!active || !current()) return;
      setEvidenceChoices([]);
      setSignedEvidence(undefined);
      setError(failure);
    });
    return () => { active = false; };
  }, [base, capture, chapterId, issueId, opKind, snapshotSha, refreshSignal, reload]);

  function changeSelection(id: string, parent: 'rf' | 'issue') {
    if (id === (parent === 'rf' ? rfId : issueId)) return;
    invalidate();
    setBusy(false);
    setError(null);
    setStatusMessage(null);
    setDetailJson(null);
    setPrintHtml(null);
    setIssueDetail(undefined);
    setLots([]);
    setSignedEvidence(undefined);
    setEvidenceChoices([]);
    setEvidenceBinding(emptyEvidenceBinding());
    setMatchesPaper(false);
    setIssueLines((rows) => rows.map(clearIssueLine));
    if (parent === 'rf') {
      setWorkflow(undefined);
      setCandidateResult(undefined);
      setRecipientId('');
      setRfId(id);
      setIssueId('');
      setOpKind('prepare');
    } else {
      const batch = issues.find((issue) => issue.id === id);
      setIssueId(id);
      setRecipientId(officers.some((officer) => officer.user_id === batch?.recipient_id && officer.user_id !== batch.created_by)
        ? batch?.recipient_id ?? '' : '');
      setOpKind(batch ? batch.acknowledgment ? 'post' : 'ack' : 'prepare');
    }
  }

  async function readIssuePart(part: 'detail' | 'history' | 'movements' | 'related' | 'reconciliation' | 'print') {
    if (!issueId.trim()) {
      return;
    }
    const current = capture();
    setError(null);
    const prefix = `/api/v1/chapters/${chapterId}/actual-issues/${issueId.trim()}`;
    try {
      if (part === 'print') {
        const html = await apiGetText(`${prefix}/print`);
        if (current()) setPrintHtml(html);
      } else {
        const suffix = part === 'detail' ? '' : `/${part}${part === 'reconciliation' ? '' : '?limit=25'}`;
        const res = await apiGet<unknown>(`${prefix}${suffix}`);
        if (current()) setDetailJson(res.data);
      }
    } catch (err) {
      if (current()) setError(err);
    }
  }

  const sourcePins = [...new Set(selectedIssue?.lines.map((line) => line.reservation_id))].flatMap((id) => {
    const reservation = reservations.find((row) => row.id === id);
    if (!reservation) return [];
    const targets = selectedIssue?.lines.filter((line) => line.reservation_id === id).flatMap((line) => {
      const lot = lots.find((row) => row.id === line.stock_lot_id);
      return lot ? [{
        stock_lot_id: line.stock_lot_id,
        basis_segment_id: line.basis_segment_id,
        offset_quantity: line.offset_quantity,
        quantity: line.quantity,
        expected_lot_material_version: lot.material_version,
        expected_stock_version: lot.stock_version,
      }] : [];
    }) ?? [];
    return [{ reservation_id: id, expected_version: reservation.version, expected_material_version: reservation.material_version, targets: targets.sort(compareRanges) }];
  });
  const eligibleReservations = reservations.filter((row) => row.allocations.length > 0);
  const isEditing = opKind === 'prepare' || opKind === 'revise';
  const selectedRecipient = recipientOptions.find((officer) => officer.user_id === recipientId);
  const batchRecipient = recipientOptions.find((officer) => officer.user_id === selectedIssue?.recipient_id);
  const canEdit = selectedRecipient && Boolean(handedOverAt.trim()) === Boolean(acknowledgedAt.trim()) && issueLines.length > 0 && issueLines.every((row) => {
    const reservation = eligibleReservations.find((item) => item.id === row.reservation_id);
    return reservation && row.targets.length > 0 && row.targets.every((target) =>
      lots.some((lot) => matchesLotPins(lot, target)) && reservation.allocations.some((range) => rangeMatches(range, target) && fitsRange(range, target)));
  });
  const canPost = batchRecipient && selectedIssue?.acknowledgment && selectedIssue.lines.length > 0
    && sourcePins.reduce((sum, source) => sum + source.targets.length, 0) === selectedIssue.lines.length;
  const canSubmit = !busy && !opBlockReason && rf && (opKind === 'prepare' || selectedIssue)
    && (!isEditing || canEdit)
    && (opKind !== 'ack' || (batchRecipient && signedEvidence && signedEvidence.snapshotSha === snapshotSha && matchesPaper))
    && (opKind !== 'post' || canPost);

  function rangeLabel(range: StockRangeInput, unit?: string) {
    const lot = lots.find((row) => row.id === range.stock_lot_id);
    return [lot?.source.reference, range.quantity + (unit ? ' ' + unit : '') + ' reserved at offset ' + range.offset_quantity]
      .filter(Boolean).join(' / ');
  }

  async function uploadSignedEvidence(fileList: FileList | null) {
    if (!fileList?.length || !selectedIssue || busy) return;
    invalidate();
    const current = capture();
    setBusy(true);
    setError(null);
    setSignedEvidence(undefined);
    setMatchesPaper(false);
    const data = new FormData();
    data.append('purpose', 'actual_issue');
    data.append('record_id', selectedIssue.id);
    for (const file of Array.from(fileList)) data.append('attachments', file, file.name);
    try {
      const { result } = await apiMutate<UploadedEvidence>('POST', base + '/evidence', data, newActionKey());
      if (!current()) return;
      if (!isBatchEvidence(result.data, chapterId, selectedIssue.id)) throw new Error('The uploaded document is unavailable. Attach a readable signed copy.');
      setEvidenceChoices((rows) => [...rows.filter((row) => row.evidence_id !== result.data.evidence_id), result.data]);
      setSignedEvidence({ ...result.data, snapshotSha: selectedIssue.snapshot.sha256 });
    } catch (failure) {
      if (current()) setError(failure);
    } finally {
      if (current()) setBusy(false);
    }
  }

  async function executeIssueOp(e: React.FormEvent) {
    e.preventDefault();
    if (!canSubmit || !rf) return;
    const current = capture();
    const rfPins = { expected_rf_version: rf.version, expected_rf_material_version: rf.material_version, expected_rf_progress_version: rf.progress_version };
    const issuePins = { expected_version: selectedIssue?.version, expected_material_version: selectedIssue?.material_version };
    const editable = {
      ...rfPins,
      recipient_id: recipientId,
      handed_over_at: handedOverAt.trim() || null,
      acknowledged_at: acknowledgedAt.trim() || null,
      recipient_accepts_partial: acceptsPartial,
      lines: isEditing ? issueLines.map((row) => {
        const reservation = eligibleReservations.find((item) => item.id === row.reservation_id);
        if (!reservation) throw new Error('The selected reservation is no longer available.');
        return {
          rf_line_id: reservation.rf_line_id,
          reservation_id: reservation.id,
          expected_reservation_version: reservation.version,
          expected_reservation_material_version: reservation.material_version,
          targets: toWireTargets(row.targets).sort(compareRanges),
        };
      }).sort((left, right) => left.rf_line_id.localeCompare(right.rf_line_id)) : [],
    };
    const batch = base + '/actual-issues/' + issueId;
    const targets = {
      prepare: { method: 'POST', path: base + '/internal-rfs/' + rfId + '/actual-issues', body: editable, message: 'Issue handover prepared.' },
      revise: { method: 'PUT', path: batch, body: { ...editable, ...issuePins, reason: reviseReason.trim() }, message: 'Prepared issue updated.' },
      ack: { method: 'POST', path: batch + '/acknowledgments', body: {
        ...issuePins, expected_snapshot: selectedIssue?.snapshot,
        evidence: signedEvidence ? toWireEvidenceBinding(signedEvidence) : undefined, matches_paper: matchesPaper,
      }, message: 'Signed paper acknowledgment recorded.' },
      post: { method: 'POST', path: batch + '/post', body: {
        ...issuePins, ...rfPins, acknowledgment_id: selectedIssue?.acknowledgment?.acknowledgment_id, current_sources: sourcePins,
      }, message: 'Stock issue completed.' },
      reconcile: { method: 'POST', path: batch + '/reconciliations', body: {
        expected_version: selectedIssue?.version, finding, reason: reconcileReason.trim(),
        evidence: attachReconcileEvidence ? toWireEvidenceBinding(evidenceBinding) : null,
      }, message: 'Verification note recorded.' },
    } as const;
    const target = targets[opKind];
    const key = newActionKey();
    setBusy(true);
    setError(null);
    setReplayed(false);
    try {
      const { result } = await apiMutate<Record<string, unknown>>(target.method, target.path, target.body, key);
      if (!current()) return;
      const { record, operationId } = unwrapMutationData<Record<string, unknown>>(result.data);
      setReplayed(result.replayed);
      setDetailJson(result.data);
      setLookupKey(key);
      if (operationId) setLookupOpId(operationId);
      const created = record.id ?? record.issue_id;
      if (opKind === 'prepare' && typeof created === 'string') {
        setIssueId(created);
        setOpKind('ack');
      }
      if (opKind === 'ack') setOpKind('post');
      if (opKind === 'revise') setOpKind('ack');
      if (opKind === 'post' || opKind === 'reconcile') setDirty(false);
      setSignedEvidence(undefined);
      setEvidenceChoices([]);
      setMatchesPaper(false);
      setIssueDetail(undefined);
      setLots([]);
      setReload((revision) => revision + 1);
      setStatusMessage(target.message);
    } catch (failure) {
      if (!current()) return;
      setError(failure);
      if (failure instanceof ContractApiError && [403, 404, 409, 422].includes(failure.status)) {
        setIssueDetail(undefined);
        setWorkflow(undefined);
        setLots([]);
        setCandidateResult(undefined);
        setSignedEvidence(undefined);
        setEvidenceChoices([]);
        setMatchesPaper(false);
        setIssueLines((rows) => rows.map(clearIssueLine));
        setReload((revision) => revision + 1);
        setStatusMessage('Availability or access changed. Review the refreshed handover choices and try again.');
      }
    } finally {
      if (current()) setBusy(false);
    }
  }

  async function lookupByKey(e: React.FormEvent) {
    e.preventDefault();
    const current = capture();
    setError(null);
    try {
      const res = await apiGet<unknown>(
        `/api/v1/chapters/${chapterId}/actual-issue-operations/by-key${buildQuery({ action_key: lookupKey.trim() })}`,
      );
      if (current()) setDetailJson(res.data);
    } catch (err) {
      if (current()) setError(err);
    }
  }

  async function lookupByOpId(e: React.FormEvent) {
    e.preventDefault();
    const current = capture();
    if (!lookupOpId.trim()) {
      return;
    }
    setError(null);
    try {
      const res = await apiGet<unknown>(`/api/v1/chapters/${chapterId}/actual-issue-operations/${lookupOpId.trim()}`);
      if (current()) setDetailJson(res.data);
    } catch (err) {
      if (current()) setError(err);
    }
  }

  return (
    <main className="p03-workspace-shell" onChange={(event) => { if (!(event.target instanceof HTMLInputElement) || event.target.type !== 'search') setDirty(true); }}>
      <div className="p03-workspace-inner">
        <header className="p03-top-header surface-card">
          <SearchableRecordPicker
            label="Approved Requisition"
            value={rfId}
            options={rfs.map((row) => ({ id: row.id, label: [row.reference, row.justification].filter(Boolean).join(' / ') }))}
            onSelect={(id) => changeSelection(id, 'rf')}
          />

          <div className="p03-header-nav-row">
            <div className="p03-header-left">
              <h1 className="p03-main-title">Stock Issue Handovers</h1>
            </div>
            <div className="p03-header-controls">
              <div className="p03-filter-pill-bar" role="tablist" aria-label="Issue handover views">
                <button
                  type="button"
                  role="tab"
                  aria-selected={viewTab === 'workflow'}
                  className={`p03-filter-pill ${viewTab === 'workflow' ? 'is-active' : ''}`}
                  onClick={() => setViewTab('workflow')}
                >
                  Record Handover
                </button>
                <button
                  type="button"
                  role="tab"
                  aria-selected={viewTab === 'inspect'}
                  className={`p03-filter-pill ${viewTab === 'inspect' ? 'is-active' : ''}`}
                  onClick={() => setViewTab('inspect')}
                >
                  Inspect &amp; Movements
                </button>
                <button
                  type="button"
                  role="tab"
                  aria-selected={viewTab === 'status'}
                  className={`p03-filter-pill ${viewTab === 'status' ? 'is-active' : ''}`}
                  onClick={() => setViewTab('status')}
                >
                  Status &amp; Print
                </button>
              </div>
              {onBackToDashboard && (
                <button
                  type="button"
                  className="btn-batcave-secondary p03-shrink-btn p04-back-btn"
                  onClick={onBackToDashboard}
                >
                  ← Back to My Work
                </button>
              )}
            </div>
          </div>
        </header>

        <section className="p03-card surface-card form-stack" aria-label="Stock issue handover overview">
          <div className="p03-card-header-row">
            <div>
              <h2 className="p03-section-title">Issue Handover Execution</h2>
              <p className="form-card-subtitle">
                Prepare batch releases, bind signed paper handovers, and deduct chapter inventory.
              </p>
            </div>
            <div className="p03-chip-wrap">
              {rfId.trim() && (
                <span className="p03-version-pill p03-mono-inline">Requisition Loaded</span>
              )}
              {issueId.trim() && (
                <span className="p03-version-pill p03-mono-inline">Handover Selected</span>
              )}
            </div>
          </div>
          <OperationBanner
            error={error}
            statusMessage={statusMessage}
            replayed={replayed}
            onDismiss={() => setStatusMessage(null)}
          />
          {rf?.purpose === 'booth_checkout' && (
            <div className="p02-callout" role="note">
              <div className="p03-card-header-row">
                <div>
                  <strong>Event Booth Checkout:</strong>{' '}
                  This requisition is tagged for booth checkout. After stock reservation, continue in{' '}
                  <strong>Booth Setup &amp; Stock Checkouts</strong> rather than regular internal issue handover.
                </div>
                {onNavigateTab &&
                  canEnterWorkflowTab(chapterAccess, 'booth_setup_checkout', chapterId) === 'allowed' && (
                    <button
                      type="button"
                      className="btn-batcave-secondary p03-shrink-btn"
                      onClick={() =>
                        onNavigateTab('booth_setup_checkout', {
                          boothId: rf.booth_id ?? undefined,
                        })
                      }
                    >
                      Open Booth Setup &amp; Checkouts →
                    </button>
                  )}
              </div>
            </div>
          )}
        </section>

        {viewTab === 'workflow' && (
          <div className="p02-members-grid">
            <section className="p03-card surface-card form-stack" aria-label="Issue handover context references">
              <h2 className="p03-section-title">
                Handover References &amp; Actions
              </h2>
              <div className="form-stack">
                <SearchableRecordPicker
                  key={rfId}
                  label="Issue handover batch"
                  value={issueId}
                  options={issues.map((issue) => ({ id: issue.id, label: [issue.reference, issue.status, officers.find((officer) => officer.user_id === issue.recipient_id)?.display_name
                    ?? (issue.recipient_name === issue.recipient_id ? '' : issue.recipient_name)].filter(Boolean).join(' / ') }))}
                  onSelect={(id) => changeSelection(id, 'issue')}
                />

                <div className="p02-compact-btn-group">
                  {(() => {
                    const issueReadReason = actionBlockReason(chapterAccess, ...ISSUE_REQUIRED_ACTIONS.prepare);
                    const issueHistoryReason = actionBlockReason(chapterAccess, ...ISSUE_REQUIRED_ACTIONS.prepare, 'history.read');
                    const issueReconciliationReason = actionBlockReason(chapterAccess, ...ISSUE_REQUIRED_ACTIONS.post);
                    return (
                      <>
                        <button
                          type="button"
                          className="p02-compact-btn"
                          onClick={() => {
                            void readIssuePart('detail');
                            setViewTab('status');
                          }}
                          disabled={!issueId.trim() || issueReadReason !== null}
                          title={issueReadReason ?? undefined}
                        >
                          Read Detail
                        </button>
                        <button
                          type="button"
                          className="p02-compact-btn"
                          onClick={() => {
                            void readIssuePart('history');
                            setViewTab('inspect');
                          }}
                          disabled={!issueId.trim() || issueHistoryReason !== null}
                          title={issueHistoryReason ?? undefined}
                        >
                          History
                        </button>
                        <button
                          type="button"
                          className="p02-compact-btn"
                          onClick={() => {
                            void readIssuePart('movements');
                            setViewTab('inspect');
                          }}
                          disabled={!issueId.trim() || issueReadReason !== null}
                          title={issueReadReason ?? undefined}
                        >
                          Movements
                        </button>
                        <button
                          type="button"
                          className="p02-compact-btn"
                          onClick={() => {
                            void readIssuePart('related');
                            setViewTab('inspect');
                          }}
                          disabled={!issueId.trim() || issueReadReason !== null}
                          title={issueReadReason ?? undefined}
                        >
                          Related
                        </button>
                        <button
                          type="button"
                          className="p02-compact-btn"
                          onClick={() => {
                            void readIssuePart('reconciliation');
                            setViewTab('inspect');
                          }}
                          disabled={!issueId.trim() || issueReconciliationReason !== null}
                          title={issueReconciliationReason ?? undefined}
                        >
                          Reconciliation
                        </button>
                        <button
                          type="button"
                          className="p02-compact-btn"
                          onClick={() => {
                            void readIssuePart('print');
                            setViewTab('status');
                          }}
                          disabled={!issueId.trim() || issueReadReason !== null}
                          title={issueReadReason ?? undefined}
                        >
                          Print Sheet
                        </button>
                      </>
                    );
                  })()}
                </div>
              </div>
            </section>

            <section className="p03-card surface-card form-stack" aria-label="Record or update issue handover">
              <h2 className="p03-section-title">
                Record or Update Issue Handover
              </h2>

              {opBlockReason && (
                <div className="callout-banner is-warning">
                  <span className="callout-dot dot-warning" aria-hidden="true" />
                  <span>{opBlockReason}</span>
                </div>
              )}

              <form onSubmit={executeIssueOp} className="form-stack">
                <div className="form-group">
                  <label className="form-label" htmlFor="iss-op">
                    Workflow Step
                  </label>
                  <select
                    id="iss-op"
                    className="form-control"
                    value={opKind}
                    onChange={(e) => {
                      invalidate();
                      setBusy(false);
                      setError(null);
                      setOpKind(e.target.value as IssueOpKind);
                    }}
                  >
                    <option value="prepare">1. Prepare Issue Handover</option>
                    <option value="revise">Update Prepared Issue</option>
                    <option value="ack">2. Confirm Signed Paper Handover</option>
                    <option value="post">3. Complete &amp; Deduct Stock</option>
                    <option value="reconcile">Record Verification Note</option>
                  </select>
                </div>

                {(opKind === 'prepare' || opKind === 'revise') && (
                  <>
                    <div className="p02-three-col-grid">
                      <SearchableRecordPicker
                        key={rfId + issueId}
                        label="Recipient officer"
                        value={recipientId}
                        options={recipientOptions.map((officer) => ({
                          id: officer.user_id, label: officer.display_name + ' / ' + officer.public_id,
                        }))}
                        onSelect={(id) => {
                          invalidate();
                          setBusy(false);
                          setError(null);
                          setRecipientId(id);
                        }}
                      />
                      <div className="form-group">
                        <label className="form-label" htmlFor="issue-handed-over">Date &amp; Time Handed Over (UTC)</label>
                        <input
                          className="form-control"
                          id="issue-handed-over"
                          disabled={busy}
                          value={handedOverAt}
                          onChange={(e) => setHandedOverAt(e.target.value)}
                        />
                      </div>
                      <div className="form-group">
                        <label className="form-label" htmlFor="issue-acknowledged">Date &amp; Time Acknowledged (UTC)</label>
                        <input
                          className="form-control"
                          id="issue-acknowledged"
                          disabled={busy}
                          value={acknowledgedAt}
                          onChange={(e) => setAcknowledgedAt(e.target.value)}
                        />
                      </div>
                    </div>

                    <label className={`p03-checkbox-row ${acceptsPartial ? 'is-checked' : ''}`}>
                      <input
                        type="checkbox"
                        className="p03-sr-checkbox"
                        disabled={busy}
                        checked={acceptsPartial}
                        onChange={(e) => setAcceptsPartial(e.target.checked)}
                      />
                      <span className={`p03-check-indicator ${acceptsPartial ? 'is-checked' : ''}`} aria-hidden="true">
                        ✓
                      </span>
                      <span className="p03-checkbox-main">Recipient agrees to partial handover</span>
                    </label>

                    {opKind === 'revise' && (
                      <div className="form-group">
                        <label className="form-label">Revision Reason</label>
                        <input
                          className="form-control"
                          required
                          disabled={busy}
                          value={reviseReason}
                          onChange={(e) => setReviseReason(e.target.value)}
                        />
                      </div>
                    )}

                    <div className="form-stack">
                      {issueLines.map((row, index) => {
                        const reservation = eligibleReservations.find((item) => item.id === row.reservation_id);
                        const update = (next: IssueLineSelectionInput) => {
                          invalidate();
                          setBusy(false);
                          setError(null);
                          setIssueLines((rows) => rows.map((item, position) => position === index ? next : item));
                        };
                        const ranges = reservation?.allocations.filter((range) => lots.some((lot) => lot.id === range.stock_lot_id)) ?? [];
                        const rangeId = (range: StockRangeInput) =>
                          [range.stock_lot_id, range.basis_segment_id, range.offset_quantity].join(':');
                        return (
                          <fieldset key={index} className="form-stack">
                            <legend>Handover line {index + 1}</legend>
                            <SearchableRecordPicker
                              key={rfId + issueId}
                              label="Active reservation"
                              value={row.reservation_id}
                              options={eligibleReservations.filter((item) => row.reservation_id === item.id
                                || !issueLines.some((other) => other.rf_line_id === item.rf_line_id)).map((item) => {
                                const identity = rf?.lines.find((line) => line.id === item.rf_line_id)?.identity_at_approval;
                                return { id: item.id, label: [identity?.variant_code, identity?.variant_label,
                                  item.allocations.map((range) => range.quantity + ' ' + (identity?.unit_code ?? '') + ' at ' + range.offset_quantity).join(', ')].filter(Boolean).join(' / ') };
                              })}
                              onSelect={(id) => {
                                const choice = eligibleReservations.find((item) => item.id === id);
                                update({ ...clearIssueLine(row), rf_line_id: choice?.rf_line_id ?? '', reservation_id: id,
                                  expected_reservation_material_version: String(choice?.material_version ?? 1) });
                              }}
                            />
                            {row.targets.map((target, position) => {
                              const available = ranges.find((range) => rangeMatches(range, target));
                              const invalidQuantity = available && !fitsRange(available, target);
                              return (
                              <div key={position} className="form-stack">
                                <SearchableRecordPicker
                                  key={row.reservation_id}
                                  label="Reserved range"
                                  disabled={!reservation}
                                  value={rangeId(target)}
                                  options={ranges.map((range) => ({ id: rangeId(range), label: rangeLabel(range) }))}
                                  onSelect={(id) => {
                                    const choice = ranges.find((range) => rangeId(range) === id);
                                    const lot = lots.find((item) => item.id === choice?.stock_lot_id);
                                    const pinned = choice && lot ? {
                                      ...choice,
                                      expected_lot_material_version: String(lot.material_version),
                                      expected_stock_version: String(lot.stock_version),
                                    } : emptyStockTarget();
                                    update({ ...row, targets: row.targets.map((item, i) => i === position
                                      ? { ...pinned, quantity: item.quantity } : item) });
                                  }}
                                />
                                <label className="form-group">
                                  <span className="form-label">Handover quantity</span>
                                  <input className="form-control" inputMode="decimal" required disabled={busy} value={target.quantity} aria-invalid={Boolean(invalidQuantity)}
                                    onChange={(event) => setIssueLines((rows) => rows.map((item, i) => i !== index ? item : {
                                      ...item, targets: item.targets.map((range, j) => j !== position ? range : { ...range, quantity: event.target.value }),
                                    }))}
                                  />
                                </label>
                                {invalidQuantity && <p role="status">Enter a positive quantity within the selected range.</p>}
                                {row.targets.length > 1 && (
                                  <button type="button" onClick={() => update({ ...row, targets: row.targets.filter((_, i) => i !== position) })}>Remove range</button>
                                )}
                              </div>
                              );
                            })}
                            {row.targets.length < ranges.length && (
                              <button type="button" onClick={() => update({ ...row, targets: [...row.targets, emptyStockTarget()] })}>Add range</button>
                            )}
                            {issueLines.length > 1 && (
                              <button type="button" onClick={() => {
                                invalidate();
                                setBusy(false);
                                setIssueLines((rows) => rows.filter((_, i) => i !== index));
                              }}>Remove line</button>
                            )}
                          </fieldset>
                        );
                      })}
                      <button type="button" onClick={() => {
                        invalidate();
                        setBusy(false);
                        setIssueLines((rows) => [...rows, emptyIssueLine()]);
                      }}>Add handover line</button>
                    </div>
                  </>
                )}

                {opKind === 'ack' && selectedIssue && (
                  <fieldset key={issueId} className="form-stack">
                    <legend>Signed handover for {selectedIssue.reference}</legend>
                    <label className="form-group">
                      <span className="form-label">Upload signed handover</span>
                      <input type="file" multiple accept="image/jpeg,image/png,application/pdf" disabled={busy}
                        onChange={(event) => {
                          void uploadSignedEvidence(event.currentTarget.files);
                          event.currentTarget.value = '';
                        }}
                      />
                    </label>
                    <SearchableRecordPicker
                      label="Signed document"
                      value={signedEvidence?.version_id ?? ''}
                      options={evidenceChoices.map((record) => ({
                        id: record.version_id,
                        label: [record.uploaded_by_name, formatManilaTime(record.uploaded_at), 'revision ' + record.version].filter(Boolean).join(' / '),
                      }))}
                      onSelect={(id) => {
                        invalidate();
                        setBusy(false);
                        setMatchesPaper(false);
                        const choice = evidenceChoices.find((record) => record.version_id === id);
                        setSignedEvidence(choice ? { ...choice, snapshotSha: selectedIssue.snapshot.sha256 } : undefined);
                      }}
                    />
                    {signedEvidence && <p role="status">Signed document attached to {selectedIssue.reference}.</p>}
                    <label>
                      <input type="checkbox" checked={matchesPaper} disabled={!signedEvidence}
                        onChange={(event) => setMatchesPaper(event.target.checked)} />
                      The signed paper matches the selected handover
                    </label>
                  </fieldset>
                )}

                {opKind === 'post' && selectedIssue && (
                  <p>{[selectedIssue.reference, batchRecipient?.display_name].filter(Boolean).join(' / ')}</p>
                )}

                {opKind === 'reconcile' && (
                  <>
                    <div className="p03-two-col">
                      <div className="form-group">
                        <label className="form-label">Verification Result</label>
                        <select
                          className="form-control"
                          value={finding}
                          onChange={(e) =>
                            setFinding(e.target.value as 'no_handover' | 'handed_over_unposted' | 'committed' | 'disputed')
                          }
                        >
                          <option value="no_handover">No Handover Occurred</option>
                          <option value="handed_over_unposted">Handed Over (Not Yet Recorded)</option>
                          <option value="committed">Completed &amp; Confirmed</option>
                          <option value="disputed">Disputed / Needs Review</option>
                        </select>
                      </div>
                      <div className="form-group">
                        <label className="form-label">Reason</label>
                        <input
                          className="form-control"
                          required
                          value={reconcileReason}
                          onChange={(e) => setReconcileReason(e.target.value)}
                        />
                      </div>
                    </div>
                    <label className={`p03-checkbox-row ${attachReconcileEvidence ? 'is-checked' : ''}`}>
                      <input
                        type="checkbox"
                        className="p03-sr-checkbox"
                        checked={attachReconcileEvidence}
                        onChange={(e) => setAttachReconcileEvidence(e.target.checked)}
                      />
                      <span
                        className={`p03-check-indicator ${attachReconcileEvidence ? 'is-checked' : ''}`}
                        aria-hidden="true"
                      >
                        ✓
                      </span>
                      <span className="p03-checkbox-main">Include signed document attachment</span>
                    </label>
                    {attachReconcileEvidence && (
                      <EvidenceBindingFields
                        label="Reconciliation Signed Document Binding"
                        value={evidenceBinding}
                        onChange={setEvidenceBinding}
                      />
                    )}
                  </>
                )}

                <div className="p03-guard-buttons">
                  <button
                    className="btn-batcave-primary"
                    type="submit"
                    disabled={!canSubmit}
                    title={opBlockReason ?? undefined}
                  >
                    Submit Issue Action
                  </button>
                  <button
                    className="btn-batcave-secondary"
                    type="button"
                    onClick={() => { setDirty(true); setStatusMessage('Draft saved for this chapter.'); }}
                  >
                    Save Temporary Draft
                  </button>
                </div>
              </form>
            </section>
          </div>
        )}

        {viewTab === 'inspect' && (
          <section className="p03-card surface-card form-stack" aria-label="Handovers and movement records">
            <h2 className="p03-section-title">
              Handover List, History &amp; Movements
            </h2>
            {!rf ? (
              <p className="p03-muted-copy">
                No handover records loaded. Enter a requisition reference in the search bar above and click “Load Handovers”.
              </p>
            ) : (
              <pre className="json-box">{JSON.stringify(issues, null, 2)}</pre>
            )}
          </section>
        )}

        {viewTab === 'status' && (
          <div className="p02-members-grid">
            <section className="p03-card surface-card form-stack" aria-label="Status lookup">
              <h2 className="p03-section-title">
                Check Handover Submission Status
              </h2>
              <div className="form-stack">
                <form onSubmit={lookupByKey} className="form-group">
                  <label className="form-label" htmlFor="iss-lkp">
                    Submission Reference
                  </label>
                  <div className="p03-input-action-row">
                    <input
                      id="iss-lkp"
                      className="form-control"
                      required
                      value={lookupKey}
                      onChange={(e) => setLookupKey(e.target.value)}
                    />
                    <button className="btn-batcave-secondary p03-shrink-btn" type="submit">
                      Check Status
                    </button>
                  </div>
                </form>

                <form onSubmit={lookupByOpId} className="form-group">
                  <label className="form-label" htmlFor="iss-opid">
                    Change Record Reference
                  </label>
                  <div className="p03-input-action-row">
                    <input
                      id="iss-opid"
                      className="form-control"
                      required
                      value={lookupOpId}
                      onChange={(e) => setLookupOpId(e.target.value)}
                    />
                    <button className="btn-batcave-secondary p03-shrink-btn" type="submit">
                      View Record
                    </button>
                  </div>
                </form>
              </div>
            </section>

            <section className="p03-card surface-card form-stack" aria-label="Detail and printable form">
              <h2 className="p03-section-title">
                Detail &amp; Printable Form
              </h2>
              {detailJson === null && printHtml === null ? (
                <p className="p03-muted-copy">
                  No result loaded. Inspect a handover detail or check a submission reference on the left.
                </p>
              ) : (
                <div className="form-stack">
                  {detailJson !== null && <pre className="json-box">{JSON.stringify(detailJson, null, 2)}</pre>}
                  {printHtml !== null && (
                    <iframe title="Actual Issue Printout" sandbox="" srcDoc={printHtml} className="stage1-print-frame" />
                  )}
                </div>
              )}
            </section>
          </div>
        )}
      </div>
    </main>
  );
}
