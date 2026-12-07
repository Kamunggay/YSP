import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  actionBlockReason,
  isActionPermitted,
} from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import { formatManilaTime } from '../api/client.ts';
import {
  currentManilaIsoDate,
  localDateTimeToUtcInstant,
  nowUtcInstant,
  openSandboxedPrintableHtml,
  utcInstantToLocalDateTimeInput,
} from '../api/stage2Client.ts';
import {
  cancelCustomerRelease,
  extractStage3Conflict,
  findCustomerReleaseOperationByKey,
  listAllBuyerCandidates,
  listAllCustomerReleases,
  listAllPaymentAccountCandidates,
  listAllSalesOrders,
  listCustomerReleaseHistory,
  listCustomerReleaseMovements,
  listCustomerReleaseRelatedRecords,
  matchCustomerReleaseAcknowledgment,
  postCustomerRelease,
  prepareCustomerRelease,
  printCustomerRelease,
  printFinanceReport,
  readCustomerRelease,
  readCustomerReleaseOperation,
  readCustomerReleaseReconciliation,
  readFinanceReport,
  readSalesOrder,
  recordCustomerReleaseReconciliation,
  reviseCustomerRelease,
  sliceReservationIntervalsForRelease,
  toNullableTrimmed,
  validateCustomerReleaseAckInput,
  validateFinanceReportFilters,
} from '../api/stage3Client.ts';
import type {
  BuyerCandidate,
  CustomerRelease,
  CustomerReleaseAcknowledgmentMode,
  CustomerReleaseAttachmentMediaType,
  CustomerReleaseCanvasStrokeMetadata,
  CustomerReleaseHistoryEntry,
  CustomerReleaseLineSelectionInput,
  CustomerReleaseMovement,
  CustomerReleaseOperationName,
  CustomerReleaseReconciliationFinding,
  CustomerReleaseReconciliationView,
  CustomerReleaseRecipientRelationship,
  CustomerReleaseRelatedRecord,
  FinanceReport,
  PaymentAccountCandidate,
  PaymentAccountChannelFilter,
  SalesOrder,
  SalesOrderStatus,
  SoStockReservation,
  Stage3ConflictPayload,
} from '../api/stage3Types.ts';
import type { Stage2EvidenceByteBinding } from '../api/stage2Types.ts';
import type { ChapterAccessSnapshot, WorkspaceTab } from '../api/types.ts';
import { NavFlowHeader } from '../components/NavFlowHeader.tsx';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { Stage2AuditPanels } from '../components/Stage2AuditPanels.tsx';
import { Stage2EvidenceUploader } from '../components/Stage2EvidenceUploader.tsx';
import { SearchableRecordPicker } from '../components/Stage2RecordPicker.tsx';
import type { SearchablePickerOption } from '../components/Stage2RecordPicker.tsx';
import {
  CustomerDrSignaturePad,
  DirtyMaterialConflictBar,
  Stage3ConflictAlert,
} from '../components/Stage3SharedComponents.tsx';
import { memoryDraftStore } from '../state/memoryDraftStore.ts';

interface SalesCustomerReleaseReportWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  evidenceSignal?: number;
  chapterAccess: ChapterAccessSnapshot | null;
  initialSoId?: string | null;
  initialReleaseId?: string | null;
  onNavigateTab?: (tab: WorkspaceTab, opts?: { soId?: string; paymentId?: string }) => void;
  onBackToDashboard: () => void;
}

export function SalesCustomerReleaseReportWorkspace({
  userId,
  chapterId,
  refreshSignal,
  domainSignal = 0,
  evidenceSignal = 0,
  chapterAccess,
  initialSoId = null,
  initialReleaseId = null,
  onNavigateTab,
  onBackToDashboard,
}: SalesCustomerReleaseReportWorkspaceProps) {
  const [section, setSection] = useState<'releases' | 'finance_report'>('releases');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [conflict, setConflict] = useState<Stage3ConflictPayload<unknown> | null>(null);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const [replayed, setReplayed] = useState(false);
  const [pendingActionKey, setPendingActionKey] = useState<string | null>(null);
  const [lastOpHint, setLastOpHint] = useState<{
    operationName: CustomerReleaseOperationName;
    actionKey: string;
    operationId?: string;
  } | null>(null);

  // Release context
  const [orders, setOrders] = useState<SalesOrder[]>([]);
  const [selectedSoId, setSelectedSoId] = useState<string>(initialSoId ?? '');
  const [selectedSo, setSelectedSo] = useState<SalesOrder | null>(null);
  const [releases, setReleases] = useState<CustomerRelease[]>([]);
  const [selectedReleaseId, setSelectedReleaseId] = useState<string>(initialReleaseId ?? '');
  const [selectedRelease, setSelectedRelease] = useState<CustomerRelease | null>(null);
  const [reconciliation, setReconciliation] =
    useState<CustomerReleaseReconciliationView | null>(null);
  const [relHistory, setRelHistory] = useState<CustomerReleaseHistoryEntry[]>([]);
  const [relMovements, setRelMovements] = useState<CustomerReleaseMovement[]>([]);
  const [relRelated, setRelRelated] = useState<CustomerReleaseRelatedRecord[]>([]);

  // Prepare / Revise DR Form
  const [editingReleaseId, setEditingReleaseId] = useState<string | null>(null);
  const [recipientName, setRecipientName] = useState('');
  const [recipientRel, setRecipientRel] =
    useState<CustomerReleaseRecipientRelationship>('buyer_self');
  const [recipientIdPresented, setRecipientIdPresented] = useState('');
  const [acceptsPartial, setAcceptsPartial] = useState(false);
  const [prepNotes, setPrepNotes] = useState('');
  const [reviseReason, setReviseReason] = useState('');
  const [lineSelectionQtys, setLineSelectionQtys] = useState<Record<string, string>>({});
  const [drDirtyBaseMatVer, setDrDirtyBaseMatVer] = useState<number | null>(null);
  const [drConflictAckVer, setDrConflictAckVer] = useState<number | null>(null);

  // Dual-mode Acknowledgment
  const [ackMode, setAckMode] = useState<CustomerReleaseAcknowledgmentMode>('canvas_signature');
  const [ackBinding, setAckBinding] = useState<Stage2EvidenceByteBinding | null>(null);
  const [ackMediaType, setAckMediaType] =
    useState<CustomerReleaseAttachmentMediaType | null>(null);
  const [ackStrokeMeta, setAckStrokeMeta] =
    useState<CustomerReleaseCanvasStrokeMetadata | null>(null);
  const [ackHandedLocal, setAckHandedLocal] = useState(() =>
    utcInstantToLocalDateTimeInput(nowUtcInstant()),
  );
  const [ackSignedLocal, setAckSignedLocal] = useState(() =>
    utcInstantToLocalDateTimeInput(nowUtcInstant()),
  );
  const [ackProofConfirmed, setAckProofConfirmed] = useState(true);

  // Cancel & Reconcile
  const [cancelReason, setCancelReason] = useState('');
  const [recFinding, setRecFinding] =
    useState<CustomerReleaseReconciliationFinding>('handed_over_unposted');
  const [recReason, setRecReason] = useState('');
  const [recEvidence, setRecEvidence] = useState<Stage2EvidenceByteBinding | null>(null);

  // Finance Reconciliation Report
  const [buyerCandidates, setBuyerCandidates] = useState<BuyerCandidate[]>([]);
  const [paymentAccounts, setPaymentAccounts] = useState<PaymentAccountCandidate[]>([]);
  const [repDateFrom, setRepDateFrom] = useState(() => currentManilaIsoDate());
  const [repDateTo, setRepDateTo] = useState(() => currentManilaIsoDate());
  const [repBuyerId, setRepBuyerId] = useState('');
  const [repSoId, setRepSoId] = useState('');
  const [repAcctId, setRepAcctId] = useState('');
  const [repChannel, setRepChannel] = useState<PaymentAccountChannelFilter>('all');
  const [repStatus, setRepStatus] = useState<'' | SalesOrderStatus>('');
  const [financeReport, setFinanceReport] = useState<FinanceReport | null>(null);

  const drFormKey = `stage3_customer_release::${editingReleaseId ?? 'new'}`;

  const canReadOrders = isActionPermitted(chapterAccess, 'sales_orders.read');
  const canReadReleases = isActionPermitted(chapterAccess, 'customer_releases.read');
  const canReadFinanceReport = isActionPermitted(chapterAccess, 'reports.finance.read');
  const canReadBuyers = isActionPermitted(chapterAccess, 'buyers.read');
  const canReadPaymentAccounts = isActionPermitted(chapterAccess, 'payment_accounts.read');

  const prepareBlock = actionBlockReason(chapterAccess, 'customer_releases.prepare');
  const reviseBlock = actionBlockReason(chapterAccess, 'customer_releases.prepare');
  const cancelBlock = actionBlockReason(chapterAccess, 'customer_releases.prepare');
  const ackBlock = actionBlockReason(chapterAccess, 'customer_releases.acknowledge');
  const postBlock = actionBlockReason(chapterAccess, 'customer_releases.post');
  const recBlock = actionBlockReason(chapterAccess, 'customer_releases.reconcile');

  const protectedReservations: SoStockReservation[] = useMemo(() => {
    if (!selectedSo) return [];
    return selectedSo.reservations.filter(
      (r) =>
        r.status === 'reserved_paid_protected' ||
        r.status === 'backorder_replenished_protected',
    );
  }, [selectedSo]);

  const selectedSoIdRef = useRef(selectedSoId);
  const selectedReleaseIdRef = useRef(selectedReleaseId);
  const lastAutoRecipientSoIdRef = useRef('');
  const activeChapterRef = useRef(chapterId);
  const loadInitGenRef = useRef(0);
  useEffect(() => {
    selectedSoIdRef.current = selectedSoId;
    selectedReleaseIdRef.current = selectedReleaseId;
  }, [selectedReleaseId, selectedSoId]);
  useEffect(() => {
    activeChapterRef.current = chapterId;
    loadInitGenRef.current += 1;
    lastAutoRecipientSoIdRef.current = '';
    setConflict(null);
    setOrders([]);
    setBuyerCandidates([]);
    setPaymentAccounts([]);
    setSelectedSoId('');
    setSelectedSo(null);
    setReleases([]);
    setSelectedReleaseId('');
    setSelectedRelease(null);
    setReconciliation(null);
    setRelHistory([]);
    setRelMovements([]);
    setRelRelated([]);
    setFinanceReport(null);
    setEditingReleaseId(null);
    setRecipientName('');
    setLineSelectionQtys({});
  }, [chapterId]);

  const loadSelectedReleaseDetail = useCallback(
    async (relId: string) => {
      if (!chapterId || !relId || !canReadReleases) {
        setSelectedRelease(null);
        setReconciliation(null);
        setRelHistory([]);
        setRelMovements([]);
        setRelRelated([]);
        return;
      }
      const [rRes, recRes, hRes, mRes, relRes] = await Promise.allSettled([
        readCustomerRelease(chapterId, relId),
        readCustomerReleaseReconciliation(chapterId, relId),
        listCustomerReleaseHistory(chapterId, relId, { limit: 100 }),
        listCustomerReleaseMovements(chapterId, relId, { limit: 100 }),
        listCustomerReleaseRelatedRecords(chapterId, relId, { limit: 100 }),
      ]);
      if (rRes.status === 'fulfilled') setSelectedRelease(rRes.value);
      if (recRes.status === 'fulfilled') setReconciliation(recRes.value);
      if (hRes.status === 'fulfilled') setRelHistory(hRes.value.data);
      if (mRes.status === 'fulfilled') setRelMovements(mRes.value.data);
      if (relRes.status === 'fulfilled') setRelRelated(relRes.value.data);
    },
    [canReadReleases, chapterId],
  );

  const loadSoReleases = useCallback(
    async (soId: string) => {
      if (!chapterId || !soId) {
        setSelectedSo(null);
        setReleases([]);
        setSelectedReleaseId('');
        await loadSelectedReleaseDetail('');
        return;
      }
      const [soRes, listRes] = await Promise.allSettled([
        canReadOrders ? readSalesOrder(chapterId, soId) : Promise.reject(new Error('skipped')),
        canReadReleases ? listAllCustomerReleases(chapterId, soId) : Promise.resolve([]),
      ]);
      if (soRes.status === 'fulfilled') {
        const so = soRes.value;
        setSelectedSo(so);
        const switchedSo = lastAutoRecipientSoIdRef.current !== so.id;
        if (switchedSo) {
          lastAutoRecipientSoIdRef.current = so.id;
          setRecipientName(so.buyer_snapshot.display_name);
        }
        const qtys: Record<string, string> = {};
        for (const r of so.reservations) {
          if (
            r.status === 'reserved_paid_protected' ||
            r.status === 'backorder_replenished_protected'
          ) {
            qtys[r.reservation_id] = r.quantity;
          }
        }
        setLineSelectionQtys((prev) =>
          switchedSo || Object.keys(prev).length === 0 ? qtys : prev,
        );
      }
      if (listRes.status === 'fulfilled') {
        setReleases(listRes.value);
        if (listRes.value.length > 0) {
          const currentSelectedRelId = selectedReleaseIdRef.current;
          const targetId =
            listRes.value.find((r) => r.id === currentSelectedRelId)?.id ?? listRes.value[0].id;
          setSelectedReleaseId(targetId);
          await loadSelectedReleaseDetail(targetId);
        } else {
          setSelectedReleaseId('');
          await loadSelectedReleaseDetail('');
        }
      }
    },
    [canReadOrders, canReadReleases, chapterId, loadSelectedReleaseDetail],
  );

  const loadInitial = useCallback(async () => {
    if (!chapterId) return;
    const targetChapter = chapterId;
    const gen = ++loadInitGenRef.current;
    const guard = () => activeChapterRef.current === targetChapter && loadInitGenRef.current === gen;
    setError(null);
    const [soList, bcList, paList] = await Promise.allSettled([
      canReadOrders ? listAllSalesOrders(targetChapter, undefined, guard) : Promise.resolve([]),
      canReadBuyers ? listAllBuyerCandidates(targetChapter, undefined, guard) : Promise.resolve([]),
      canReadPaymentAccounts
        ? listAllPaymentAccountCandidates(targetChapter, undefined, guard)
        : Promise.resolve([]),
    ]);
    if (!guard()) return;
    if (bcList.status === 'fulfilled') setBuyerCandidates(bcList.value);
    if (paList.status === 'fulfilled') setPaymentAccounts(paList.value);
    if (soList.status === 'fulfilled') {
      setOrders(soList.value);
      const currentSelectedSoId = selectedSoIdRef.current;
      const targetSo =
        (currentSelectedSoId && soList.value.some((o) => o.id === currentSelectedSoId)
          ? currentSelectedSoId
          : initialSoId && soList.value.some((o) => o.id === initialSoId)
            ? initialSoId
            : soList.value[0]?.id) || '';
      if (targetSo) {
        setSelectedSoId(targetSo);
        await loadSoReleases(targetSo);
      } else {
        setSelectedSoId('');
        await loadSoReleases('');
      }
    }
  }, [
    canReadBuyers,
    canReadOrders,
    canReadPaymentAccounts,
    chapterId,
    initialSoId,
    loadSoReleases,
  ]);

  useEffect(() => {
    void loadInitial();
  }, [loadInitial, refreshSignal, domainSignal]);

  // Memory draft restore
  useEffect(() => {
    const entry = memoryDraftStore.getDraft(userId, chapterId, drFormKey);
    if (entry) {
      try {
        const parsed = JSON.parse(entry.payloadJson) as {
          recipientName?: string;
          recipientRel?: CustomerReleaseRecipientRelationship;
          recipientIdPresented?: string;
          acceptsPartial?: boolean;
          prepNotes?: string;
          baseMatVer?: number | null;
        };
        if (parsed.recipientName !== undefined) setRecipientName(parsed.recipientName);
        if (parsed.recipientRel) setRecipientRel(parsed.recipientRel);
        if (parsed.recipientIdPresented !== undefined) {
          setRecipientIdPresented(parsed.recipientIdPresented);
        }
        if (parsed.acceptsPartial !== undefined) setAcceptsPartial(parsed.acceptsPartial);
        if (parsed.prepNotes !== undefined) setPrepNotes(parsed.prepNotes);
        setDrDirtyBaseMatVer(parsed.baseMatVer ?? entry.baseVersion ?? null);
      } catch {
        // Ignore malformed draft entry
      }
    }
  }, [chapterId, drFormKey, userId]);

  function saveDrDraft(
    next: Partial<{
      recipientName: string;
      recipientRel: CustomerReleaseRecipientRelationship;
      recipientIdPresented: string;
      acceptsPartial: boolean;
      prepNotes: string;
      baseMatVer: number | null;
    }>,
  ) {
    const resolvedBase =
      next.baseMatVer !== undefined ? next.baseMatVer : drDirtyBaseMatVer;
    memoryDraftStore.saveDraft({
      userId,
      chapterId,
      formKey: drFormKey,
      label: 'Customer DR Draft',
      baseVersion: resolvedBase,
      pendingActionKey,
      payloadJson: JSON.stringify({
        recipientName: next.recipientName ?? recipientName,
        recipientRel: next.recipientRel ?? recipientRel,
        recipientIdPresented: next.recipientIdPresented ?? recipientIdPresented,
        acceptsPartial: next.acceptsPartial ?? acceptsPartial,
        prepNotes: next.prepNotes ?? prepNotes,
        baseMatVer: resolvedBase,
      }),
    });
  }

  function loadDrIntoEditor(rel: CustomerRelease) {
    setEditingReleaseId(rel.id);
    setRecipientName(rel.material.recipient_name);
    setRecipientRel(rel.material.recipient_relationship);
    setRecipientIdPresented(rel.material.recipient_id_presented ?? '');
    setAcceptsPartial(rel.material.recipient_accepts_partial);
    setPrepNotes(rel.notes ?? '');
    const map: Record<string, string> = {};
    for (const l of rel.material.lines) {
      map[l.reservation_id] = l.release_quantity;
    }
    setLineSelectionQtys(map);
    setDrDirtyBaseMatVer(rel.material_version);
    setDrConflictAckVer(null);
  }

  async function handleSaveCustomerRelease(e: React.FormEvent) {
    e.preventDefault();
    if (!selectedSo) return;
    if (!toNullableTrimmed(recipientName)) {
      setError(new Error('Recipient name is required.'));
      return;
    }
    let lineInputs: CustomerReleaseLineSelectionInput[];
    try {
      lineInputs = protectedReservations
        .filter((r) => {
          const q = Number.parseFloat(lineSelectionQtys[r.reservation_id] ?? '0');
          return Number.isFinite(q) && q > 0;
        })
        .map((r) => {
          const requestedQty = (lineSelectionQtys[r.reservation_id] ?? r.quantity).trim();
          return {
            so_line_id: r.so_line_id,
            reservation_id: r.reservation_id,
            release_quantity: requestedQty,
            intervals: sliceReservationIntervalsForRelease(
              r.intervals,
              requestedQty,
              r.quantity_scale,
            ),
          };
        });
    } catch (sliceErr) {
      setError(sliceErr);
      return;
    }
    if (lineInputs.length === 0) {
      setError(new Error('Select at least one paid/replenishment-protected reservation lot to release.'));
      return;
    }

    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const common = {
        expected_so_version: selectedSo.version,
        expected_so_material_version: selectedSo.material_version,
        recipient_name: recipientName.trim(),
        recipient_relationship: recipientRel,
        recipient_id_presented: toNullableTrimmed(recipientIdPresented),
        handed_over_at: null,
        acknowledged_at: null,
        recipient_accepts_partial: acceptsPartial,
        lines: lineInputs,
        notes: toNullableTrimmed(prepNotes),
      };
      const existing = editingReleaseId
        ? releases.find((r) => r.id === editingReleaseId) ?? selectedRelease
        : null;
      if (existing && editingReleaseId && !toNullableTrimmed(reviseReason)) {
        throw new Error('Provide a revision reason when revising a Customer DR.');
      }
      const res =
        existing && editingReleaseId === existing.id
          ? await reviseCustomerRelease(chapterId, existing.id, {
              ...common,
              expected_version: existing.version,
              expected_material_version: existing.material_version,
              reason: reviseReason.trim(),
            })
          : await prepareCustomerRelease(chapterId, selectedSo.id, common);

      setPendingActionKey(res.actionKey);
      setLastOpHint({
        operationName: existing ? 'reviseCustomerRelease' : 'prepareCustomerRelease',
        actionKey: res.actionKey,
      });
      setReplayed(res.replayed);
      setStatusMessage(
        existing
          ? `Customer DR ${res.data.dr_reference} revised to m${res.data.material_version} (any prior signature must be re-captured).`
          : `Customer DR ${res.data.dr_reference} prepared.`,
      );
      memoryDraftStore.clearDraft(userId, chapterId, drFormKey);
      setEditingReleaseId(null);
      setReviseReason('');
      setDrDirtyBaseMatVer(null);
      setAckBinding(null);
      setAckStrokeMeta(null);
      setSelectedReleaseId(res.data.id);
      await loadSoReleases(selectedSo.id);
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handleMatchAcknowledgment() {
    if (!selectedRelease) return;
    const vErr = validateCustomerReleaseAckInput({
      captureMode: ackMode,
      mediaType: ackMediaType,
      strokeMetadata: ackMode === 'canvas_signature' ? ackStrokeMeta : null,
      recipientProofConfirmed: ackProofConfirmed,
    });
    if (vErr) {
      setError(new Error(vErr));
      return;
    }
    if (!ackBinding || !ackMediaType) {
      setError(new Error('Upload or bind signed recipient proof first.'));
      return;
    }
    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const res = await matchCustomerReleaseAcknowledgment(chapterId, selectedRelease.id, {
        expected_version: selectedRelease.version,
        expected_material_version: selectedRelease.material_version,
        expected_snapshot: selectedRelease.snapshot,
        evidence: ackBinding,
        capture_mode: ackMode,
        attachment_media_type: ackMediaType,
        canvas_stroke_metadata: ackMode === 'canvas_signature' ? ackStrokeMeta : null,
        handed_over_at: localDateTimeToUtcInstant(ackHandedLocal),
        acknowledged_at: localDateTimeToUtcInstant(ackSignedLocal),
        matches_recipient_proof: true,
      });
      setPendingActionKey(res.actionKey);
      setLastOpHint({
        operationName: 'matchCustomerReleaseAcknowledgment',
        actionKey: res.actionKey,
      });
      setReplayed(res.replayed);
      setStatusMessage(
        `Acknowledgment bound to ${res.data.dr_reference} (${res.data.acknowledgment?.capture_mode ?? ackMode}).`,
      );
      await loadSoReleases(selectedSoId);
      await loadSelectedReleaseDetail(res.data.id);
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handlePostCustomerRelease() {
    if (!selectedRelease || !selectedSo || !selectedRelease.acknowledgment) return;
    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const res = await postCustomerRelease(chapterId, selectedRelease.id, {
        expected_version: selectedRelease.version,
        expected_material_version: selectedRelease.material_version,
        expected_so_version: selectedSo.version,
        expected_so_material_version: selectedSo.material_version,
        acknowledgment_id: selectedRelease.acknowledgment.acknowledgment_id,
      });
      setPendingActionKey(res.actionKey);
      setLastOpHint({ operationName: 'postCustomerRelease', actionKey: res.actionKey });
      setReplayed(res.replayed);
      setStatusMessage(
        `Customer DR ${res.data.dr_reference} posted! Stockroom balances deducted and ROP visibility refreshed.`,
      );
      await loadSoReleases(selectedSo.id);
      await loadSelectedReleaseDetail(res.data.id);
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handleRunFinanceReport() {
    const filters = {
      date_from: repDateFrom,
      date_to: repDateTo,
      buyer_id: repBuyerId || null,
      so_id: repSoId || null,
      payment_account_id: repAcctId || null,
      channel: repChannel,
      status: repStatus || null,
    };
    const vErr = validateFinanceReportFilters(filters);
    if (vErr) {
      setError(new Error(vErr));
      return;
    }
    setBusy(true);
    setError(null);
    setStatusMessage(null);
    try {
      const report = await readFinanceReport(chapterId, filters);
      setFinanceReport(report);
      setStatusMessage(
        `Track 1 Finance Report generated (${report.orders.length} SO reconciliation row(s)).`,
      );
    } catch (err) {
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  const soPickerOptions: Array<SearchablePickerOption<SalesOrder>> = useMemo(
    () =>
      orders.map((o) => ({
        id: o.id,
        primaryLabel: `${o.so_reference ?? o.id.slice(0, 8)} — ${o.buyer_snapshot.display_name}`,
        secondaryLabel: `${o.status} · ${o.reservations.length} reservation(s)`,
        badge: o.status,
        badgeTone: 'neutral',
        searchText: `${o.so_reference ?? ''} ${o.buyer_snapshot.display_name} ${o.id}`,
        meta: o,
      })),
    [orders],
  );

  const serverEditingDr = useMemo(
    () => releases.find((r) => r.id === editingReleaseId) ?? null,
    [editingReleaseId, releases],
  );

  return (
    <div className="workspace-stack">
      <NavFlowHeader
        headingId="s3-rel-heading"
        title="Customer DR Releases & Track 1 Finance Report"
        subtitle="Prepare protected Customer DRs, capture dual-mode canvas signature or paper scan acknowledgments, post atomic physical release + ROP updates, and reconcile Track 1 Finance."
        onBack={onBackToDashboard}
      />

      <OperationBanner
        error={error}
        statusMessage={statusMessage}
        replayed={replayed}
        pendingActionKey={pendingActionKey}
      />

      <Stage3ConflictAlert
        conflict={conflict}
        onReloadLatest={() => {
          setConflict(null);
          void loadInitial();
        }}
      />

      <div className="s2-tab-strip">
        <button
          type="button"
          className={`s2-tab-btn ${section === 'releases' ? 'is-active' : ''}`}
          onClick={() => setSection('releases')}
        >
          Customer DRs &amp; Physical Handover ({releases.length})
        </button>
        <button
          type="button"
          className={`s2-tab-btn ${section === 'finance_report' ? 'is-active' : ''}`}
          onClick={() => setSection('finance_report')}
        >
          Track 1 Finance Report &amp; Printout
        </button>
      </div>

      {section === 'releases' && (
        <>
          <section className="surface-card s2-section-card">
            <div className="s2-panel-header">
              <div style={{ flex: 1, maxWidth: '480px' }}>
                <SearchableRecordPicker<SalesOrder>
                  id="s3-dr-so-picker"
                  label="Sales Order for Customer Release"
                  valueId={selectedSoId}
                  options={soPickerOptions}
                  onSelect={(opt) => {
                    const next = opt ? opt.id : '';
                    setSelectedSoId(next);
                    void loadSoReleases(next);
                  }}
                  placeholder="Pick Sales Order..."
                  emptyMessage="No sales orders found."
                />
              </div>
              {selectedSo &&
                onNavigateTab &&
                canEnterWorkflowTab(chapterAccess, 'sales_finance_clocks', chapterId) === 'allowed' && (
                  <div className="s2-btn-row">
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      onClick={() => onNavigateTab('sales_finance_clocks', { soId: selectedSo.id })}
                    >
                      ← Back to Credit &amp; ORs
                    </button>
                  </div>
                )}
            </div>

            {selectedRelease?.status === 'invalidated' && (
              <div className="s2-inline-alert is-warning">
                <strong>Acknowledgment Invalidated:</strong> Customer DR{' '}
                {selectedRelease.dr_reference} was materially revised to m
                {selectedRelease.material_version}. Capture and match a fresh canvas signature or
                signed paper scan before posting.
              </div>
            )}

            <DirtyMaterialConflictBar
              dirtyBaseMaterialVersion={
                drDirtyBaseMatVer !== null && drConflictAckVer === drDirtyBaseMatVer
                  ? null
                  : drDirtyBaseMatVer
              }
              serverMaterialVersion={serverEditingDr?.material_version}
              recordLabel={serverEditingDr?.dr_reference ?? 'Customer DR'}
              onKeepEdits={() => setDrConflictAckVer(drDirtyBaseMatVer)}
              onReloadLatest={() => {
                if (serverEditingDr) {
                  memoryDraftStore.clearDraft(userId, chapterId, drFormKey);
                  loadDrIntoEditor(serverEditingDr);
                }
              }}
            />

            <div className="s2-split-grid">
              <form
                className="s2-panel form-stack"
                onSubmit={(e) => void handleSaveCustomerRelease(e)}
              >
                <h3 className="s2-panel-title">
                  {editingReleaseId ? 'Revise Customer DR' : 'Prepare Customer DR'}
                </h3>
                <div className="s2-grid-2">
                  <input
                    className="form-control"
                    placeholder="Recipient full name *"
                    value={recipientName}
                    onChange={(e) => {
                      setRecipientName(e.target.value);
                      saveDrDraft({ recipientName: e.target.value });
                    }}
                  />
                  <select
                    className="form-control"
                    value={recipientRel}
                    onChange={(e) => {
                      const val = e.target.value as CustomerReleaseRecipientRelationship;
                      setRecipientRel(val);
                      saveDrDraft({ recipientRel: val });
                    }}
                  >
                    <option value="buyer_self">Buyer Self</option>
                    <option value="authorized_representative">Authorized Representative</option>
                  </select>
                </div>
                <div className="s2-grid-2">
                  <input
                    className="form-control"
                    placeholder="Recipient ID presented (optional)"
                    value={recipientIdPresented}
                    onChange={(e) => {
                      setRecipientIdPresented(e.target.value);
                      saveDrDraft({ recipientIdPresented: e.target.value });
                    }}
                  />
                  <label className="s2-check-item">
                    <input
                      type="checkbox"
                      checked={acceptsPartial}
                      onChange={(e) => {
                        setAcceptsPartial(e.target.checked);
                        saveDrDraft({ acceptsPartial: e.target.checked });
                      }}
                    />
                    <span>Recipient accepts partial handover</span>
                  </label>
                </div>

                {protectedReservations.length === 0 ? (
                  <div className="s2-muted-sm">
                    No paid-protected or replenishment-protected stock reservations ready on this SO
                    yet. Verify OR &amp; allocate release coverage first.
                  </div>
                ) : (
                  protectedReservations.map((r) => (
                    <div key={r.reservation_id} className="s2-grid-2">
                      <div>
                        <strong>{r.status}</strong> · max {r.quantity} ({r.intervals.length}{' '}
                        interval(s))
                      </div>
                      <input
                        className="form-control"
                        aria-label={`Release quantity for ${r.reservation_id}`}
                        value={lineSelectionQtys[r.reservation_id] ?? r.quantity}
                        onChange={(e) =>
                          setLineSelectionQtys((prev) => ({
                            ...prev,
                            [r.reservation_id]: e.target.value,
                          }))
                        }
                      />
                    </div>
                  ))
                )}

                {editingReleaseId && (
                  <input
                    className="form-control"
                    placeholder="Revision reason *"
                    value={reviseReason}
                    onChange={(e) => setReviseReason(e.target.value)}
                  />
                )}
                <input
                  className="form-control"
                  placeholder="Preparation notes (optional)"
                  value={prepNotes}
                  onChange={(e) => {
                    setPrepNotes(e.target.value);
                    saveDrDraft({ prepNotes: e.target.value });
                  }}
                />
                <div className="s2-btn-row">
                  {editingReleaseId && (
                    <button
                      type="button"
                      className="btn-batcave-secondary"
                      onClick={() => {
                        setEditingReleaseId(null);
                        setDrDirtyBaseMatVer(null);
                      }}
                    >
                      Switch to New Prepare
                    </button>
                  )}
                  <button
                    type="submit"
                    className="btn-batcave-primary"
                    disabled={
                      busy ||
                      Boolean(editingReleaseId ? reviseBlock : prepareBlock) ||
                      protectedReservations.length === 0
                    }
                    title={(editingReleaseId ? reviseBlock : prepareBlock) ?? undefined}
                  >
                    {editingReleaseId ? 'Revise Customer DR' : 'Prepare Customer DR'}
                  </button>
                </div>
              </form>

              <div className="s2-panel form-stack">
                <h3 className="s2-panel-title">Prepared / Posted Customer DRs</h3>
                <div className="s2-table-wrap">
                  <table className="s2-table">
                    <thead>
                      <tr>
                        <th>DR Ref</th>
                        <th>Recipient</th>
                        <th>Value</th>
                        <th>Status / Fence</th>
                        <th />
                      </tr>
                    </thead>
                    <tbody>
                      {releases.map((rel) => (
                        <tr
                          key={rel.id}
                          className={selectedReleaseId === rel.id ? 'is-selected' : undefined}
                        >
                          <td>
                            <strong>{rel.dr_reference}</strong>
                            <div className="s2-muted-sm">
                              v{rel.version} · m{rel.material_version}
                            </div>
                          </td>
                          <td>{rel.material.recipient_name}</td>
                          <td>₱{rel.total_merchandise_value_php}</td>
                          <td>
                            <span className="s2-badge is-neutral">{rel.status}</span>
                            {rel.handover_fence !== 'none' && (
                              <div className="s2-muted-sm">Fence: {rel.handover_fence}</div>
                            )}
                          </td>
                          <td className="s2-btn-row">
                            <button
                              type="button"
                              className="btn-batcave-secondary p02-compact-btn"
                              onClick={() => {
                                setSelectedReleaseId(rel.id);
                                void loadSelectedReleaseDetail(rel.id);
                              }}
                            >
                              Open
                            </button>
                            {(rel.status === 'prepared' ||
                              rel.status === 'acknowledged' ||
                              rel.status === 'invalidated') && (
                              <button
                                type="button"
                                className="btn-batcave-secondary p02-compact-btn"
                                onClick={() => loadDrIntoEditor(rel)}
                              >
                                Revise
                              </button>
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          </section>

          {selectedRelease && (
            <section className="surface-card s2-section-card">
              <div className="s2-panel-header">
                <div>
                  <h2 className="s2-panel-title">
                    {selectedRelease.dr_reference} — {selectedRelease.status}
                  </h2>
                  <p className="s2-panel-sub">
                    Handover Fence: <strong>{selectedRelease.handover_fence}</strong> · Merchandise
                    Value: ₱{selectedRelease.total_merchandise_value_php} · Consumed Coverage: ₱
                    {selectedRelease.total_consumed_coverage_php}
                  </p>
                </div>
              </div>

              {(selectedRelease.status === 'prepared' || selectedRelease.status === 'invalidated') && (
                <div className="s2-panel form-stack">
                  <h3 className="s2-panel-title">
                    Dual-Mode Recipient Acknowledgment Capture &amp; Match
                  </h3>
                  <div className="s2-tab-strip">
                    <button
                      type="button"
                      className={`s2-tab-btn ${ackMode === 'canvas_signature' ? 'is-active' : ''}`}
                      onClick={() => {
                        setAckMode('canvas_signature');
                        setAckStrokeMeta(null);
                        setAckBinding(null);
                        setAckMediaType(null);
                      }}
                    >
                      In-App Canvas Signature (PNG)
                    </button>
                    <button
                      type="button"
                      className={`s2-tab-btn ${ackMode === 'signed_paper_scan' ? 'is-active' : ''}`}
                      onClick={() => {
                        setAckMode('signed_paper_scan');
                        setAckStrokeMeta(null);
                        setAckBinding(null);
                        setAckMediaType(null);
                      }}
                    >
                      Signed Paper DR Scan (PDF/PNG/JPEG)
                    </button>
                  </div>

                  {ackMode === 'canvas_signature' ? (
                    <CustomerDrSignaturePad
                      chapterId={chapterId}
                      releaseId={selectedRelease.id}
                      recordLabel={selectedRelease.dr_reference}
                      onUploaded={(res) => {
                        setAckBinding(res.binding);
                        setAckMediaType(res.mediaType);
                        setAckStrokeMeta(res.strokeMetadata);
                      }}
                    />
                  ) : (
                    <Stage2EvidenceUploader
                      chapterId={chapterId}
                      purpose="customer_dr_acknowledgment"
                      recordId={selectedRelease.id}
                      recordLabel={selectedRelease.dr_reference}
                      selectedBinding={ackBinding}
                      onSelectBinding={setAckBinding}
                      onSelectCandidateMetadata={(meta) => {
                        setAckMediaType(meta?.mediaType ?? 'application/pdf');
                        setAckStrokeMeta(null);
                      }}
                      accept="application/pdf,image/png,image/jpeg"
                      reloadToken={evidenceSignal}
                      fetchCandidates={selectedRelease.handover_fence !== 'committed'}
                    />
                  )}

                  <div className="s2-grid-3">
                    <div className="form-group">
                      <label className="form-label" htmlFor="s3-ack-handed">
                        Handed Over At (Manila)
                      </label>
                      <input
                        id="s3-ack-handed"
                        type="datetime-local"
                        className="form-control"
                        value={ackHandedLocal}
                        onChange={(e) => setAckHandedLocal(e.target.value)}
                      />
                    </div>
                    <div className="form-group">
                      <label className="form-label" htmlFor="s3-ack-signed">
                        Acknowledged At (Manila)
                      </label>
                      <input
                        id="s3-ack-signed"
                        type="datetime-local"
                        className="form-control"
                        value={ackSignedLocal}
                        onChange={(e) => setAckSignedLocal(e.target.value)}
                      />
                    </div>
                    <label className="s2-check-item">
                      <input
                        type="checkbox"
                        checked={ackProofConfirmed}
                        onChange={(e) => setAckProofConfirmed(e.target.checked)}
                      />
                      <span>Recipient identity &amp; signed bytes match DR m{selectedRelease.material_version}</span>
                    </label>
                  </div>

                  <button
                    type="button"
                    className="btn-batcave-primary"
                    disabled={busy || Boolean(ackBlock) || !ackBinding}
                    title={ackBlock ?? undefined}
                    onClick={() => void handleMatchAcknowledgment()}
                  >
                    Match Acknowledgment ({ackMode})
                  </button>
                </div>
              )}

              {selectedRelease.status === 'acknowledged' && (
                <div className="s2-panel form-stack">
                  <h3 className="s2-panel-title">Post Customer Release (Atomic Physical + Financial)</h3>
                  <p className="s2-panel-sub">
                    Consumes line-isolated verified release coverage, writes lot deductions, and
                    refreshes Stage 2 ROP alert thresholds atomically.
                  </p>
                  <button
                    type="button"
                    className="btn-batcave-primary"
                    disabled={busy || Boolean(postBlock)}
                    title={postBlock ?? undefined}
                    onClick={() => void handlePostCustomerRelease()}
                  >
                    Post Customer Release ({selectedRelease.dr_reference})
                  </button>
                </div>
              )}

              <div className="s2-split-grid">
                <div className="s2-panel form-stack">
                  <h3 className="s2-panel-title">Handover Fence &amp; Reconciliation</h3>
                  {reconciliation && (
                    <div className="s2-muted-sm">
                      Current fence: <strong>{reconciliation.handover_fence}</strong>
                      {reconciliation.latest_reconciliation && (
                        <span>
                          {' '}
                          · Last finding: {reconciliation.latest_reconciliation.finding} by{' '}
                          {reconciliation.latest_reconciliation.observed_by.display_name}
                        </span>
                      )}
                    </div>
                  )}
                  <select
                    className="form-control"
                    value={recFinding}
                    onChange={(e) =>
                      setRecFinding(e.target.value as CustomerReleaseReconciliationFinding)
                    }
                  >
                    <option value="no_handover">No Handover Occurred</option>
                    <option value="handed_over_unposted">Handed Over But Unposted</option>
                    <option value="committed">Already Committed</option>
                    <option value="disputed">Disputed</option>
                  </select>
                  <input
                    className="form-control"
                    placeholder="Reconciliation reason *"
                    value={recReason}
                    onChange={(e) => setRecReason(e.target.value)}
                  />
                  <Stage2EvidenceUploader
                    chapterId={chapterId}
                    purpose="customer_dr_acknowledgment"
                    recordId={selectedRelease.id}
                    recordLabel={`${selectedRelease.dr_reference} Recon`}
                    selectedBinding={recEvidence}
                    onSelectBinding={setRecEvidence}
                    reloadToken={evidenceSignal}
                    fetchCandidates={
                      selectedRelease.status !== 'posted' &&
                      selectedRelease.status !== 'canceled' &&
                      selectedRelease.handover_fence !== 'committed'
                    }
                  />
                  <button
                    type="button"
                    className="btn-batcave-secondary"
                    disabled={busy || Boolean(recBlock) || !toNullableTrimmed(recReason)}
                    title={recBlock ?? undefined}
                    onClick={() => {
                      if (!toNullableTrimmed(recReason)) return;
                      setBusy(true);
                      setError(null);
                      setConflict(null);
                      setStatusMessage(null);
                      void recordCustomerReleaseReconciliation(chapterId, selectedRelease.id, {
                        expected_version: selectedRelease.version,
                        finding: recFinding,
                        reason: recReason.trim(),
                        evidence: recEvidence,
                      })
                        .then(async (res) => {
                          setSelectedRelease(res.data);
                          setPendingActionKey(res.actionKey);
                          setLastOpHint({
                            operationName: 'recordCustomerReleaseReconciliation',
                            actionKey: res.actionKey,
                          });
                          setReplayed(res.replayed);
                          setStatusMessage('Customer release reconciliation recorded.');
                          setRecReason('');
                          await loadSelectedReleaseDetail(res.data.id);
                          return loadSoReleases(selectedSoId);
                        })
                        .catch((err) => {
                          const c = extractStage3Conflict(err);
                          if (c) setConflict(c);
                          setError(err);
                        })
                        .finally(() => setBusy(false));
                    }}
                  >
                    Record Reconciliation Finding
                  </button>
                </div>

                {selectedRelease.status !== 'posted' && selectedRelease.status !== 'canceled' && (
                  <div className="s2-panel form-stack">
                    <h3 className="s2-panel-title">Cancel Unposted Customer DR</h3>
                    <input
                      className="form-control"
                      placeholder="Cancellation reason *"
                      value={cancelReason}
                      onChange={(e) => setCancelReason(e.target.value)}
                    />
                    <button
                      type="button"
                      className="btn-batcave-danger"
                      disabled={busy || Boolean(cancelBlock) || !toNullableTrimmed(cancelReason)}
                      title={cancelBlock ?? undefined}
                      onClick={() => {
                        if (!toNullableTrimmed(cancelReason)) return;
                        setBusy(true);
                        setError(null);
                        setConflict(null);
                        setStatusMessage(null);
                        void cancelCustomerRelease(chapterId, selectedRelease.id, {
                          expected_version: selectedRelease.version,
                          expected_material_version: selectedRelease.material_version,
                          reason: cancelReason.trim(),
                        })
                          .then(async (res) => {
                            setSelectedRelease(res.data);
                            setPendingActionKey(res.actionKey);
                            setLastOpHint({
                              operationName: 'cancelCustomerRelease',
                              actionKey: res.actionKey,
                            });
                            setReplayed(res.replayed);
                            setStatusMessage(`Customer DR ${res.data.dr_reference} canceled.`);
                            setCancelReason('');
                            await loadSelectedReleaseDetail(res.data.id);
                            return loadSoReleases(selectedSoId);
                          })
                          .catch((err) => {
                            const c = extractStage3Conflict(err);
                            if (c) setConflict(c);
                            setError(err);
                          })
                          .finally(() => setBusy(false));
                      }}
                    >
                      Cancel Customer DR
                    </button>
                  </div>
                )}
              </div>

              {selectedRelease.posting && (
                <div className="s2-panel">
                  <h3 className="s2-panel-title">
                    Posted Release Outcomes ({formatManilaTime(selectedRelease.posting.posted_at)})
                  </h3>
                  <div className="s2-table-wrap">
                    <table className="s2-table">
                      <thead>
                        <tr>
                          <th>Line / Qty Released</th>
                          <th>State After</th>
                          <th>Consumed Coverage</th>
                          <th>Lots</th>
                        </tr>
                      </thead>
                      <tbody>
                        {selectedRelease.posting.line_outcomes.map((lo) => (
                          <tr key={`${lo.so_line_id}-${lo.reservation_id}`}>
                            <td>
                              {lo.released_quantity} (rem {lo.so_line_remaining_quantity_after})
                            </td>
                            <td>{lo.to_demand_state}</td>
                            <td>₱{lo.consumed_coverage_php}</td>
                            <td>{lo.stock_lot_ids.length} lot(s)</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </div>
              )}

              <Stage2AuditPanels
                recordId={selectedRelease.id}
                title={selectedRelease.dr_reference}
                recordVersion={selectedRelease.version}
                history={relHistory.map((h) => ({
                  id: h.id,
                  version: h.version,
                  materialVersion: h.material_version,
                  action: h.action,
                  fromStatus: h.from_status,
                  toStatus: h.to_status,
                  actorName: h.actor.display_name,
                  occurredAt: h.occurred_at,
                  reason: h.reason,
                  metaNote: h.dr_reference,
                }))}
                related={relRelated.map((r) => ({
                  kind: r.kind,
                  id: r.id,
                  reference: r.reference,
                  state: r.state,
                  materialVersion: r.material_version,
                }))}
                onLoadPrintHtml={() => printCustomerRelease(chapterId, selectedRelease.id)}
                recoveryOperations={[
                  { value: 'prepareCustomerRelease', label: 'Prepare Customer DR' },
                  { value: 'reviseCustomerRelease', label: 'Revise Customer DR' },
                  {
                    value: 'matchCustomerReleaseAcknowledgment',
                    label: 'Match DR Acknowledgment',
                  },
                  { value: 'postCustomerRelease', label: 'Post Customer Release' },
                  {
                    value: 'recordCustomerReleaseReconciliation',
                    label: 'Record DR Reconciliation',
                  },
                ]}
                onLookupByActionKey={(op, key) =>
                  findCustomerReleaseOperationByKey(
                    chapterId,
                    op as CustomerReleaseOperationName,
                    key,
                  )
                }
                onLookupByOperationId={(opId) => readCustomerReleaseOperation(chapterId, opId)}
                recentOperationHint={lastOpHint}
              />

              {relMovements.length > 0 && (
                <div className="s2-panel">
                  <h4 className="s2-panel-title">Physical Outbound Release Movements</h4>
                  <ul className="s2-compact-list">
                    {relMovements.map((m) => (
                      <li key={m.id}>
                        {formatManilaTime(m.posted_at)} · qty {m.quantity} · {m.intervals.length}{' '}
                        interval(s) by {m.posted_by.display_name}
                      </li>
                    ))}
                  </ul>
                </div>
              )}
            </section>
          )}
        </>
      )}

      {section === 'finance_report' && (
        <section className="surface-card s2-section-card">
          <div className="s2-panel-header">
            <div>
              <h2 className="s2-panel-title">Track 1 Finance Reconciliation Report</h2>
              <p className="s2-panel-sub">
                Authoritative SI → Verified OR → Allocated Credit → Posted Customer DR → Remaining
                Balance &amp; Obligations view (booth transfer deferred to Stage 4).
              </p>
            </div>
            <div className="s2-btn-row">
              <button
                type="button"
                className="btn-batcave-primary p02-compact-btn"
                disabled={busy || !canReadFinanceReport}
                title={actionBlockReason(chapterAccess, 'reports.finance.read') ?? undefined}
                onClick={() => void handleRunFinanceReport()}
              >
                Run Finance Report
              </button>
              <button
                type="button"
                className="btn-batcave-secondary p02-compact-btn"
                disabled={busy || !canReadFinanceReport}
                title={actionBlockReason(chapterAccess, 'reports.finance.read') ?? undefined}
                onClick={() => {
                  const filters = {
                    date_from: repDateFrom,
                    date_to: repDateTo,
                    buyer_id: repBuyerId || null,
                    so_id: repSoId || null,
                    payment_account_id: repAcctId || null,
                    channel: repChannel,
                    status: repStatus || null,
                  };
                  const vErr = validateFinanceReportFilters(filters);
                  if (vErr) {
                    setError(new Error(vErr));
                    return;
                  }
                  void printFinanceReport(chapterId, filters)
                    .then((html) => openSandboxedPrintableHtml(html))
                    .catch((err) => setError(err));
                }}
              >
                Print Sandboxed PDF View
              </button>
            </div>
          </div>

          <div className="s2-grid-3">
            <div className="form-group">
              <label className="form-label" htmlFor="s3-rep-from">
                Date From (max 366d span)
              </label>
              <input
                id="s3-rep-from"
                type="date"
                className="form-control"
                value={repDateFrom}
                onChange={(e) => setRepDateFrom(e.target.value)}
              />
            </div>
            <div className="form-group">
              <label className="form-label" htmlFor="s3-rep-to">
                Date To
              </label>
              <input
                id="s3-rep-to"
                type="date"
                className="form-control"
                value={repDateTo}
                onChange={(e) => setRepDateTo(e.target.value)}
              />
            </div>
            <div className="form-group">
              <label className="form-label" htmlFor="s3-rep-chan">
                Channel
              </label>
              <select
                id="s3-rep-chan"
                className="form-control"
                value={repChannel}
                onChange={(e) => setRepChannel(e.target.value as PaymentAccountChannelFilter)}
              >
                <option value="all">All Channels</option>
                <option value="cash">Cash</option>
                <option value="gcash">GCash</option>
              </select>
            </div>
            <div className="form-group">
              <label className="form-label" htmlFor="s3-rep-buyer">
                Filter Buyer
              </label>
              <select
                id="s3-rep-buyer"
                className="form-control"
                value={repBuyerId}
                onChange={(e) => setRepBuyerId(e.target.value)}
              >
                <option value="">All buyers</option>
                {buyerCandidates.map((b) => (
                  <option key={b.buyer_id} value={b.buyer_id}>
                    {b.display_name}
                  </option>
                ))}
              </select>
            </div>
            <div className="form-group">
              <label className="form-label" htmlFor="s3-rep-acct">
                Filter Payment Account
              </label>
              <select
                id="s3-rep-acct"
                className="form-control"
                value={repAcctId}
                onChange={(e) => setRepAcctId(e.target.value)}
              >
                <option value="">All payment accounts</option>
                {paymentAccounts.map((a) => (
                  <option key={a.payment_account_id} value={a.payment_account_id}>
                    {a.account_code} — {a.label}
                  </option>
                ))}
              </select>
            </div>
            <div className="form-group">
              <label className="form-label" htmlFor="s3-rep-so">
                Filter SO / Status
              </label>
              <div className="s2-grid-2">
                <select
                  id="s3-rep-so"
                  className="form-control"
                  value={repSoId}
                  onChange={(e) => setRepSoId(e.target.value)}
                >
                  <option value="">All SOs</option>
                  {orders.map((o) => (
                    <option key={o.id} value={o.id}>
                      {o.so_reference ?? o.id.slice(0, 8)}
                    </option>
                  ))}
                </select>
                <select
                  className="form-control"
                  value={repStatus}
                  onChange={(e) => setRepStatus(e.target.value as '' | SalesOrderStatus)}
                >
                  <option value="">Any status</option>
                  <option value="approved">Approved</option>
                  <option value="partially_fulfilled">Partially Fulfilled</option>
                  <option value="fulfilled">Fulfilled</option>
                  <option value="canceled">Canceled</option>
                  <option value="closed">Closed</option>
                </select>
              </div>
            </div>
          </div>

          {financeReport && (
            <div className="form-stack">
              <div className="s2-inline-alert is-info">
                Report window {financeReport.date_from} to {financeReport.date_to} · Booth transfer
                reconciliation is deferred to Stage 4 ({financeReport.orders.length} SOs).
              </div>
              <div className="s2-table-wrap">
                <table className="s2-table">
                  <thead>
                    <tr>
                      <th>SO Ref</th>
                      <th>Invoice</th>
                      <th>Verified ORs</th>
                      <th>Posted DRs</th>
                      <th>Remaining Due</th>
                      <th>Stage 4 Obligations</th>
                    </tr>
                  </thead>
                  <tbody>
                    {financeReport.orders.map((row) => (
                      <tr key={row.so_id}>
                        <td>
                          <strong>{row.so_reference ?? row.so_id.slice(0, 8)}</strong> ({row.so_status})
                        </td>
                        <td>
                          {row.sales_invoice
                            ? `${row.sales_invoice.si_reference} (₱${row.sales_invoice.net_invoice_due_php})`
                            : 'None'}
                        </td>
                        <td>{row.verified_official_receipts.length} OR(s)</td>
                        <td>{row.posted_customer_releases.length} DR(s)</td>
                        <td>₱{row.remaining_balance_due_php}</td>
                        <td>{row.financial_resolution_obligations.length}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          )}
        </section>
      )}
    </div>
  );
}
