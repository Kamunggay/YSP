import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { actionBlockReason } from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import { formatManilaTime } from '../api/client.ts';
import {
  cancelReceivingReport,
  createReceivingHold,
  createReceivingReport,
  currentManilaIsoDate,
  findReceivingOperationByKey,
  inspectReceivingReport,
  linkReceivingHoldSource,
  listAllStage2Pages,
  listDonations,
  listPurchaseOrders,
  listReceivingDiscrepancies,
  listReceivingHoldHistory,
  listReceivingHolds,
  listReceivingReportDiscrepancies,
  listReceivingReportHistory,
  listReceivingReportMovements,
  listReceivingReportRelated,
  listReceivingReports,
  matchReceivingReportEvidence,
  notifySupplierOfReceivingDiscrepancy,
  nowUtcInstant,
  postReceivingReport,
  printReceivingReport,
  readReceivingOperation,
  readReceivingReport,
  readReceivingReportVersion,
  rejectReturnReceivingHold,
  replaceReceivingReport,
  resolveReceivingDiscrepancy,
  settleStage2Tuple,
} from '../api/stage2Client.ts';
import type {
  Donation,
  PurchaseOrder,
  QuarantinedLotDisposition,
  ReceivingDiscrepancy,
  ReceivingDiscrepancyResolutionKind,
  ReceivingHold,
  ReceivingHoldHistoryEntry,
  ReceivingHoldItemInput,
  ReceivingMovement,
  ReceivingOperationName,
  ReceivingPostingSummary,
  ReceivingReport,
  ReceivingReportHistoryEntry,
  ReceivingReportLineInput,
  ReceivingReportRelatedRecord,
  ReceivingSourceKind,
  Stage2EvidenceByteBinding,
} from '../api/stage2Types.ts';
import type { ChapterAccessSnapshot, WorkspaceTab } from '../api/types.ts';
import { useStage2Candidates } from '../api/useStage2Candidates.ts';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { SearchableRecordPicker } from '../components/Stage2RecordPicker.tsx';
import type { SearchablePickerOption } from '../components/Stage2RecordPicker.tsx';
import { Stage2AuditPanels } from '../components/Stage2AuditPanels.tsx';
import { Stage2EvidenceUploader } from '../components/Stage2EvidenceUploader.tsx';
import { WorkspaceHeaderCard } from '../components/WorkspaceHeaderCard.tsx';
import { memoryDraftStore } from '../state/memoryDraftStore.ts';

interface ReceivingDiscrepancyHoldWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  chapterAccess: ChapterAccessSnapshot | null;
  initialSubTab?: 'reports' | 'discrepancies' | 'holds';
  onNavigateTab: (tab: WorkspaceTab) => void;
  onBackToDashboard?: () => void;
}

interface EditableRmLine {
  key: string;
  source_line_id: string;
  variant_id: string;
  unit_id: string;
  delivered_quantity: string;
  accepted_quantity: string;
  damaged_quantity: string;
  rejected_quantity: string;
  unit_valuation_php: string;
  discrepancy_notes: string;
  resolves_discrepancy_id: string;
}

export function ReceivingDiscrepancyHoldWorkspace({
  userId,
  chapterId,
  refreshSignal,
  domainSignal = 0,
  chapterAccess,
  initialSubTab = 'reports',
  onNavigateTab,
  onBackToDashboard,
}: ReceivingDiscrepancyHoldWorkspaceProps) {
  const formKey = 'stage2_receiving_editor';
  const candidates = useStage2Candidates(chapterId, refreshSignal, chapterAccess);
  const skipSaveRef = useRef(false);
  const allGenRef = useRef(0);
  const rmDetailGenRef = useRef(0);
  const holdHistGenRef = useRef(0);
  const activeChapterRef = useRef(chapterId);
  useEffect(() => {
    activeChapterRef.current = chapterId;
  }, [chapterId]);

  const savedDraft = useMemo<{
    sourceKind?: ReceivingSourceKind;
    sourceId?: string;
    supplierDrRef?: string;
    supplierDrDate?: string;
    locationId?: string;
    lines?: EditableRmLine[];
  }>(() => {
    const saved = memoryDraftStore.getDraft(userId, chapterId, formKey);
    if (!saved) return {};
    try {
      return JSON.parse(saved.payloadJson) as {
        sourceKind?: ReceivingSourceKind;
        sourceId?: string;
        supplierDrRef?: string;
        supplierDrDate?: string;
        locationId?: string;
        lines?: EditableRmLine[];
      };
    } catch {
      return {};
    }
  }, [chapterId, userId]);

  const [subTab, setSubTab] = useState<'reports' | 'discrepancies' | 'holds'>(initialSubTab);
  const [searchQuery, setSearchQuery] = useState('');

  // Authorized sources & collections
  const [purchaseOrders, setPurchaseOrders] = useState<PurchaseOrder[]>([]);
  const [donations, setDonations] = useState<Donation[]>([]);
  const [reports, setReports] = useState<ReceivingReport[]>([]);
  const [selectedRmId, setSelectedRmId] = useState('');
  const [selectedRm, setSelectedRm] = useState<ReceivingReport | null>(null);
  const [movements, setMovements] = useState<ReceivingMovement[]>([]);
  const [lastPostingSummary, setLastPostingSummary] =
    useState<ReceivingPostingSummary | null>(null);
  const [rmDiscrepancies, setRmDiscrepancies] = useState<ReceivingDiscrepancy[]>([]);
  const [rmHistory, setRmHistory] = useState<ReceivingReportHistoryEntry[]>([]);
  const [rmRelated, setRmRelated] = useState<ReceivingReportRelatedRecord[]>([]);

  // RM Create/Replace Form
  const [editingRmId, setEditingRmId] = useState<string | null>(null);
  const [replaceInvalidateConfirmed, setReplaceInvalidateConfirmed] = useState(false);
  const [sourceKind, setSourceKind] = useState<ReceivingSourceKind>(
    savedDraft.sourceKind ?? 'po',
  );
  const [sourceId, setSourceId] = useState(savedDraft.sourceId ?? '');
  const [originatingHoldId, setOriginatingHoldId] = useState('');
  const [supplierDrRef, setSupplierDrRef] = useState(savedDraft.supplierDrRef ?? '');
  const [supplierDrDate, setSupplierDrDate] = useState(
    savedDraft.supplierDrDate ?? currentManilaIsoDate(),
  );
  const [locationId, setLocationId] = useState(savedDraft.locationId ?? '');
  const [lines, setLines] = useState<EditableRmLine[]>(savedDraft.lines ?? []);

  // Inspection & Evidence Match state
  const [repId, setRepId] = useState('');
  const [inspectionNotes, setInspectionNotes] = useState('');
  const [matchEvidence, setMatchEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [cancelReason, setCancelReason] = useState('');

  // Discrepancy State
  const [discrepancies, setDiscrepancies] = useState<ReceivingDiscrepancy[]>([]);
  const [selectedDiscId, setSelectedDiscId] = useState('');
  const [supplierContact, setSupplierContact] = useState('');
  const [notifyNotes, setNotifyNotes] = useState('');
  const [expectedResDate, setExpectedResDate] = useState('');
  const [reviewNotes, setReviewNotes] = useState('');
  const [resolutionKind, setResolutionKind] =
    useState<ReceivingDiscrepancyResolutionKind>('supplier_replacement_received');
  const [lotDisposition, setLotDisposition] =
    useState<QuarantinedLotDisposition>('returned_to_supplier_physically');
  const [replacementRmId, setReplacementRmId] = useState('');
  const [resolutionReason, setResolutionReason] = useState('');
  const [discEvidence, setDiscEvidence] = useState<Stage2EvidenceByteBinding | null>(null);

  // Holds State
  const [holds, setHolds] = useState<ReceivingHold[]>([]);
  const [selectedHoldId, setSelectedHoldId] = useState('');
  const [holdHistory, setHoldHistory] = useState<ReceivingHoldHistoryEntry[]>([]);
  const [holdLocationId, setHoldLocationId] = useState('');
  const [carrierName, setCarrierName] = useState('');
  const [senderKind, setSenderKind] = useState<'supplier' | 'donor' | 'carrier' | 'unknown'>(
    'carrier',
  );
  const [holdDocRef, setHoldDocRef] = useState('');
  const [holdReason, setHoldReason] = useState('');
  const [holdItemVariantId, setHoldItemVariantId] = useState('');
  const [holdItemUnitId, setHoldItemUnitId] = useState('');
  const [holdItemDesc, setHoldItemDesc] = useState('');
  const [holdItemQty, setHoldItemQty] = useState('10');
  const [holdIntakeEvidence, setHoldIntakeEvidence] =
    useState<Stage2EvidenceByteBinding | null>(null);

  const [linkSourceKind, setLinkSourceKind] = useState<ReceivingSourceKind>('po');
  const [linkSourceId, setLinkSourceId] = useState('');
  const [linkDrRef, setLinkDrRef] = useState('');
  const [linkDrDate, setLinkDrDate] = useState(() => currentManilaIsoDate());
  const [linkNotes, setLinkNotes] = useState('');

  const [rejectReason, setRejectReason] = useState('');
  const [rejectRecipient, setRejectRecipient] = useState('');
  const [rejectEvidence, setRejectEvidence] = useState<Stage2EvidenceByteBinding | null>(null);

  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const [pendingActionKey, setPendingActionKey] = useState<string | null>(null);
  const [lastOpHint, setLastOpHint] = useState<{
    operationName: string;
    actionKey: string;
    operationId?: string;
  } | null>(null);

  const canReadRcv = !actionBlockReason(chapterAccess, 'receiving.read');
  const canReadHistory = !actionBlockReason(chapterAccess, 'history.read');
  const canReadPos = !actionBlockReason(chapterAccess, 'po.read');
  const canReadDas = !actionBlockReason(chapterAccess, 'da.read');
  const canPrepareRm = !actionBlockReason(chapterAccess, 'receiving.draft');
  const canInspectRm = !actionBlockReason(chapterAccess, 'receiving.inspect');
  const canMatchRm = !actionBlockReason(chapterAccess, 'receiving.match_evidence');
  const canPostRm = !actionBlockReason(chapterAccess, 'receiving.post');
  const canCancelRm = !actionBlockReason(chapterAccess, 'receiving.cancel');
  const canManageDisc = !actionBlockReason(chapterAccess, 'discrepancy.manage');
  const canResolveDisc = !actionBlockReason(chapterAccess, 'discrepancy.resolve');
  const canManageHold = !actionBlockReason(chapterAccess, 'receiving.hold_manage');

  const handleSelectRmChange = useCallback((nextRmId: string) => {
    setSelectedRmId((cur) => {
      if (cur === nextRmId) return cur;
      rmDetailGenRef.current += 1;
      setMatchEvidence(null);
      setRepId('');
      setInspectionNotes('');
      setCancelReason('');
      return nextRmId;
    });
  }, []);

  const handleSelectDiscChange = useCallback(
    (nextDiscId: string, sourceList: ReceivingDiscrepancy[] = discrepancies) => {
      const target = sourceList.find((d) => d.id === nextDiscId);
      setSelectedDiscId((cur) => {
        if (cur === nextDiscId) return cur;
        setSupplierContact('');
        setNotifyNotes('');
        setExpectedResDate('');
        setReviewNotes('');
        setReplacementRmId('');
        setResolutionReason('');
        setDiscEvidence(null);
        return nextDiscId;
      });
      if (target) {
        const rejectedOnly =
          (Number.parseFloat(target.rejected_quantity) > 0 &&
            Number.parseFloat(target.damaged_quantity) <= 0) ||
          (!target.quarantined_lot_id && Boolean(target.rejected_lot_id));
        if (rejectedOnly) {
          setResolutionKind('returned_to_supplier');
          setLotDisposition('returned_to_supplier_physically');
        } else {
          setResolutionKind('supplier_replacement_received');
          setLotDisposition('returned_to_supplier_physically');
        }
      }
    },
    [discrepancies],
  );

  const handleSelectHoldChange = useCallback((nextHoldId: string) => {
    setSelectedHoldId((cur) => {
      if (cur === nextHoldId) return cur;
      holdHistGenRef.current += 1;
      setLinkSourceId('');
      setLinkDrRef('');
      setLinkNotes('');
      setRejectReason('');
      setRejectRecipient('');
      setRejectEvidence(null);
      return nextHoldId;
    });
  }, []);

  const loadAll = useCallback(async () => {
    const targetChapter = chapterId;
    const gen = ++allGenRef.current;
    const guard = () =>
      activeChapterRef.current === targetChapter && allGenRef.current === gen;
    const {
      values: [poRows, daRows, rmRows, discRows, holdRows],
      firstError,
    } = await settleStage2Tuple([
      canReadPos
        ? listAllStage2Pages((q) => listPurchaseOrders(targetChapter, q), {
            shouldContinue: guard,
          })
        : Promise.resolve([] as PurchaseOrder[]),
      canReadDas
        ? listAllStage2Pages((q) => listDonations(targetChapter, q), {
            shouldContinue: guard,
          })
        : Promise.resolve([] as Donation[]),
      canReadRcv
        ? listAllStage2Pages((q) => listReceivingReports(targetChapter, q), {
            shouldContinue: guard,
          })
        : Promise.resolve([] as ReceivingReport[]),
      canReadRcv
        ? listAllStage2Pages((q) => listReceivingDiscrepancies(targetChapter, q), {
            shouldContinue: guard,
          })
        : Promise.resolve([] as ReceivingDiscrepancy[]),
      canReadRcv
        ? listAllStage2Pages((q) => listReceivingHolds(targetChapter, q), {
            shouldContinue: guard,
          })
        : Promise.resolve([] as ReceivingHold[]),
    ]);
    if (!guard()) return;
    if (poRows !== undefined) {
      setPurchaseOrders(
        poRows.filter(
          (p) => p.status === 'issued' || p.status === 'partially_received',
        ),
      );
    }
    if (daRows !== undefined) {
      setDonations(
        daRows.filter(
          (d) => d.status === 'acknowledged' || d.status === 'partially_received',
        ),
      );
    }
    if (rmRows !== undefined) {
      setReports(rmRows);
      setSelectedRmId((cur) => {
        const next = cur && rmRows.some((r) => r.id === cur) ? cur : (rmRows[0]?.id ?? '');
        if (next !== cur) setMatchEvidence(null);
        return next;
      });
    }
    if (discRows !== undefined) {
      setDiscrepancies(discRows);
      setSelectedDiscId((cur) => {
        const next =
          cur && discRows.some((d) => d.id === cur) ? cur : (discRows[0]?.id ?? '');
        if (next !== cur) setDiscEvidence(null);
        return next;
      });
    }
    if (holdRows !== undefined) {
      setHolds(holdRows);
      setSelectedHoldId((cur) => {
        const next =
          cur && holdRows.some((h) => h.id === cur) ? cur : (holdRows[0]?.id ?? '');
        if (next !== cur) setRejectEvidence(null);
        return next;
      });
    }
    if (firstError !== null) {
      setError(firstError);
    }
  }, [canReadDas, canReadPos, canReadRcv, chapterId]);

  const loadSelectedRmDetail = useCallback(
    async (rmId: string) => {
      if (!rmId || !canReadRcv) {
        setSelectedRm(null);
        setMovements([]);
        setRmDiscrepancies([]);
        setRmHistory([]);
        setRmRelated([]);
        return;
      }
      const targetChapter = chapterId;
      const gen = ++rmDetailGenRef.current;
      const guard = () =>
        activeChapterRef.current === targetChapter && rmDetailGenRef.current === gen;
      const {
        values: [detail, movRows, discRows, histRows, relRows],
        firstError,
      } = await settleStage2Tuple([
        readReceivingReport(targetChapter, rmId),
        listAllStage2Pages((q) => listReceivingReportMovements(targetChapter, rmId, q), {
          shouldContinue: guard,
        }),
        listAllStage2Pages((q) => listReceivingReportDiscrepancies(targetChapter, rmId, q), {
          shouldContinue: guard,
        }),
        canReadHistory
          ? listAllStage2Pages((q) => listReceivingReportHistory(targetChapter, rmId, q), {
              shouldContinue: guard,
            })
          : Promise.resolve([] as ReceivingReportHistoryEntry[]),
        listAllStage2Pages((q) => listReceivingReportRelated(targetChapter, rmId, q), {
          shouldContinue: guard,
        }),
      ]);
      if (!guard()) return;
      if (detail !== undefined) {
        setSelectedRm(detail);
      }
      if (movRows !== undefined) {
        setMovements(movRows);
      }
      if (discRows !== undefined) {
        setRmDiscrepancies(discRows);
      }
      if (histRows !== undefined) {
        setRmHistory(histRows);
      }
      if (relRows !== undefined) {
        setRmRelated(relRows);
      }
      if (firstError !== null) {
        setError(firstError);
      }
    },
    [canReadHistory, canReadRcv, chapterId],
  );

  useEffect(() => {
    void loadAll();
  }, [loadAll, refreshSignal, domainSignal]);

  useEffect(() => {
    void loadSelectedRmDetail(selectedRmId);
  }, [loadSelectedRmDetail, selectedRmId, refreshSignal, domainSignal]);

  useEffect(() => {
    if (!selectedHoldId || !canReadRcv || !canReadHistory) {
      setHoldHistory([]);
      return;
    }
    const targetChapter = chapterId;
    const gen = ++holdHistGenRef.current;
    const guard = () =>
      activeChapterRef.current === targetChapter && holdHistGenRef.current === gen;
    void listAllStage2Pages((q) => listReceivingHoldHistory(targetChapter, selectedHoldId, q), {
      shouldContinue: guard,
    })
      .then((rows) => {
        if (guard()) setHoldHistory(rows);
      })
      .catch((err) => {
        if (guard()) {
          setHoldHistory([]);
          setError(err);
        }
      });
  }, [canReadHistory, canReadRcv, chapterId, selectedHoldId, refreshSignal, domainSignal]);

  useEffect(() => {
    if (skipSaveRef.current) {
      skipSaveRef.current = false;
      return;
    }
    memoryDraftStore.saveDraft({
      userId,
      chapterId,
      formKey,
      label: 'Receiving Report Draft',
      baseVersion: selectedRm?.version ?? null,
      pendingActionKey,
      payloadJson: JSON.stringify({
        sourceKind,
        sourceId,
        supplierDrRef,
        supplierDrDate,
        locationId,
        lines,
      }),
    });
  }, [chapterId, lines, locationId, sourceId, sourceKind, supplierDrDate, supplierDrRef, userId]);

  const filteredReports = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return reports;
    return reports.filter((r) =>
      `${r.rm_reference ?? ''} ${r.source_reference} ${r.supplier_dr_reference ?? ''} ${r.status}`
        .toLowerCase()
        .includes(q),
    );
  }, [reports, searchQuery]);

  const rmOptions = useMemo<Array<SearchablePickerOption<ReceivingReport>>>(
    () =>
      filteredReports.map((r) => ({
        id: r.id,
        primaryLabel: `${r.rm_reference ?? 'Draft Receipt'} · ${r.source_kind === 'po' ? 'Order' : 'Donation'} ${r.source_reference}`,
        secondaryLabel: `Accepted PHP ${r.accepted_total_value_php} · Delivery Ref ${r.supplier_dr_reference ?? '—'}`,
        badge: r.status.replaceAll('_', ' '),
        badgeTone:
          r.status === 'posted'
            ? 'ready'
            : r.status === 'canceled'
              ? 'danger'
              : 'warning',
        meta: r,
      })),
    [filteredReports],
  );

  const postedPoRmOptions = useMemo(
    () => rmOptions.filter((opt) => opt.meta.status === 'posted' && opt.meta.source_kind === 'po'),
    [rmOptions],
  );

  const poSourceOptions = useMemo<Array<SearchablePickerOption<PurchaseOrder>>>(
    () =>
      purchaseOrders.map((p) => ({
        id: p.id,
        primaryLabel: `${p.po_reference ?? p.id.slice(0, 8)} — ${p.supplier.supplier_name}`,
        secondaryLabel: `Update #${p.material_version} · PHP ${p.total_amount_php}`,
        badge: p.status.replaceAll('_', ' '),
        meta: p,
      })),
    [purchaseOrders],
  );

  const daSourceOptions = useMemo<Array<SearchablePickerOption<Donation>>>(
    () =>
      donations.map((d) => ({
        id: d.da_id,
        primaryLabel: `${d.reference ?? d.da_id.slice(0, 8)} — ${d.donor_name}`,
        secondaryLabel: `Update #${d.material_version} · PHP ${d.pledged_total_value_php}`,
        badge: d.status.replaceAll('_', ' '),
        meta: d,
      })),
    [donations],
  );

  const filteredDiscrepancies = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return discrepancies;
    return discrepancies.filter((d) =>
      `${d.rm_reference} ${d.source_reference} ${d.discrepancy_notes} ${d.status}`
        .toLowerCase()
        .includes(q),
    );
  }, [discrepancies, searchQuery]);

  const openDiscrepancyOptions = useMemo<Array<SearchablePickerOption<ReceivingDiscrepancy>>>(
    () =>
      filteredDiscrepancies.map((d) => ({
        id: d.id,
        primaryLabel: `${d.rm_reference} (${d.source_reference}) — ${d.total_discrepant_quantity} flagged`,
        secondaryLabel: d.discrepancy_notes,
        badge: d.status.replaceAll('_', ' '),
        badgeTone: d.status === 'resolved' ? 'ready' : 'danger',
        meta: d,
      })),
    [filteredDiscrepancies],
  );

  const linkedHoldOptions = useMemo<Array<SearchablePickerOption<ReceivingHold>>>(
    () =>
      holds
        .filter((h) => h.status === 'linked_to_source')
        .map((h) => ({
          id: h.id,
          primaryLabel: `${h.carrier_or_sender_name} — ${h.linked_source?.source_reference ?? h.id.slice(0, 8)}`,
          secondaryLabel: h.hold_reason,
          meta: h,
        })),
    [holds],
  );

  const filteredHolds = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return holds;
    return holds.filter((h) =>
      `${h.carrier_or_sender_name} ${h.delivery_document_reference ?? ''} ${h.hold_reason} ${h.status}`
        .toLowerCase()
        .includes(q),
    );
  }, [holds, searchQuery]);

  const allHoldOptions = useMemo<Array<SearchablePickerOption<ReceivingHold>>>(
    () =>
      filteredHolds.map((h) => ({
        id: h.id,
        primaryLabel: `${h.carrier_or_sender_name} (${h.delivery_document_reference ?? 'No Doc'})`,
        secondaryLabel: h.hold_reason,
        badge: h.status.replaceAll('_', ' '),
        badgeTone: h.status === 'held' ? 'warning' : 'neutral',
        meta: h,
      })),
    [holds],
  );

  const selectedDisc = useMemo(
    () => discrepancies.find((d) => d.id === selectedDiscId) ?? null,
    [discrepancies, selectedDiscId],
  );
  const selectedHold = useMemo(
    () => holds.find((h) => h.id === selectedHoldId) ?? null,
    [holds, selectedHoldId],
  );

  function handleSelectSource(nextKind: ReceivingSourceKind, nextSourceId: string) {
    setSourceKind(nextKind);
    setSourceId(nextSourceId);
    if (!nextSourceId) {
      setLines([]);
      return;
    }
    if (nextKind === 'po') {
      const po = purchaseOrders.find((p) => p.id === nextSourceId);
      setLines(
        (po?.lines ?? [])
          .filter((l) => Number.parseFloat(l.outstanding_quantity) > 0)
          .map((l) => ({
            key: l.id,
            source_line_id: l.id,
            variant_id: l.variant_id,
            unit_id: l.unit_id,
            delivered_quantity: l.outstanding_quantity,
            accepted_quantity: l.outstanding_quantity,
            damaged_quantity: '0',
            rejected_quantity: '0',
            unit_valuation_php: l.unit_price_php,
            discrepancy_notes: '',
            resolves_discrepancy_id: '',
          })),
      );
    } else {
      const da = donations.find((d) => d.da_id === nextSourceId);
      setLines(
        (da?.lines ?? [])
          .filter((l) => Number.parseFloat(l.outstanding_quantity) > 0)
          .map((l) => ({
            key: l.line_id,
            source_line_id: l.line_id,
            variant_id: l.variant_id,
            unit_id: l.unit_id,
            delivered_quantity: l.outstanding_quantity,
            accepted_quantity: l.outstanding_quantity,
            damaged_quantity: '0',
            rejected_quantity: '0',
            unit_valuation_php: l.unit_value_php,
            discrepancy_notes: '',
            resolves_discrepancy_id: '',
          })),
      );
    }
  }

  function buildRmLineInputs(): ReceivingReportLineInput[] {
    return lines.map((l) => ({
      source_line_id: l.source_line_id,
      variant_id: l.variant_id,
      unit_id: l.unit_id,
      delivered_quantity: l.delivered_quantity.trim(),
      accepted_quantity: l.accepted_quantity.trim(),
      damaged_quantity: l.damaged_quantity.trim(),
      rejected_quantity: l.rejected_quantity.trim(),
      unit_valuation_php: l.unit_valuation_php.trim(),
      discrepancy_notes: l.discrepancy_notes.trim() || null,
      resolves_discrepancy_id: l.resolves_discrepancy_id || null,
    }));
  }

  function getSourceMaterialVersion(): number {
    if (sourceKind === 'po') {
      return purchaseOrders.find((p) => p.id === sourceId)?.material_version ?? 1;
    }
    return donations.find((d) => d.da_id === sourceId)?.material_version ?? 1;
  }

  async function handleSaveRm(e: React.FormEvent) {
    e.preventDefault();
    if (
      editingRmId &&
      selectedRm &&
      (selectedRm.status === 'inspected' || selectedRm.status === 'evidence_matched') &&
      !replaceInvalidateConfirmed
    ) {
      setError(
        new Error(
          'Confirm the warning acknowledging that replacing an inspected or evidence-matched RM resets it to draft and clears its matched paper binding.',
        ),
      );
      return;
    }
    setBusy(true);
    setError(null);
    setStatusMessage(null);
    try {
      const payloadLines = buildRmLineInputs();
      if (editingRmId && selectedRm && selectedRm.id === editingRmId) {
        const { data, actionKey } = await replaceReceivingReport(chapterId, editingRmId, {
          expected_version: selectedRm.version,
          expected_material_version: selectedRm.material_version,
          source_material_version: selectedRm.source_material_version,
          supplier_dr_reference:
            sourceKind === 'po' ? supplierDrRef.trim() || null : null,
          supplier_dr_date: sourceKind === 'po' ? supplierDrDate || null : null,
          location_id: locationId,
          lines: payloadLines,
        });
        setPendingActionKey(actionKey);
        setLastOpHint({
          operationName: 'replaceReceivingReport',
          actionKey,
          operationId: data.operation_id,
        });
        setSelectedRmId(data.result.id);
        setStatusMessage(`Replaced RM draft v${data.result.version}.`);
      } else {
        const { data, actionKey } = await createReceivingReport(chapterId, {
          source_kind: sourceKind,
          source_id: sourceId,
          source_material_version: getSourceMaterialVersion(),
          originating_hold_id: originatingHoldId || null,
          supplier_dr_reference: sourceKind === 'po' ? supplierDrRef.trim() || null : null,
          supplier_dr_date: sourceKind === 'po' ? supplierDrDate || null : null,
          location_id: locationId,
          lines: payloadLines,
        });
        setPendingActionKey(actionKey);
        setLastOpHint({
          operationName: 'createReceivingReport',
          actionKey,
          operationId: data.operation_id,
        });
        setSelectedRmId(data.result.id);
        setStatusMessage('Created draft Receiving Report without posting stock yet.');
      }
      setEditingRmId(null);
      setReplaceInvalidateConfirmed(false);
      skipSaveRef.current = true;
      memoryDraftStore.clearDraft(userId, chapterId, formKey);
      await loadAll();
    } catch (err) {
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function runReceivingAction(
    opName: ReceivingOperationName,
    fn: () => Promise<{
      data: {
        operation_id: string;
        posting?: ReceivingPostingSummary | null;
      };
      actionKey: string;
    }>,
    msg: string,
  ) {
    setBusy(true);
    setError(null);
    setStatusMessage(null);
    try {
      const { data, actionKey } = await fn();
      setPendingActionKey(actionKey);
      setLastOpHint({ operationName: opName, actionKey, operationId: data.operation_id });
      if (data.posting) {
        setLastPostingSummary(data.posting);
      }
      setStatusMessage(msg);
      await loadAll();
      if (selectedRmId) {
        await loadSelectedRmDetail(selectedRmId);
      }
    } catch (err) {
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="p03-workspace-shell">
      <div className="p03-workspace-inner">
        <WorkspaceHeaderCard
          headingId="rcv-heading"
          title="Goods Receiving & Discrepancies"
          searchId="rcv-top-search"
          searchValue={searchQuery}
          onSearchChange={setSearchQuery}
          searchPlaceholder="Filter receipts, discrepancies, or holds by reference, sender, or status..."
          onRefresh={() => void loadAll()}
          refreshDisabled={busy}
          tabs={[
            { id: 'reports', label: `Receiving Reports (${filteredReports.length})` },
            { id: 'discrepancies', label: `Discrepancies (${filteredDiscrepancies.length})` },
            { id: 'holds', label: `Missing-Source Holds (${filteredHolds.length})` },
          ]}
          activeTab={subTab}
          onSelectTab={setSubTab}
          tabsAriaLabel="Receiving workspace views"
          onBack={onBackToDashboard}
        />

        <OperationBanner
          error={error}
          statusMessage={statusMessage}
          pendingActionKey={pendingActionKey}
        />

        {subTab === 'reports' && (
          <>
            <section className="p03-card surface-card form-stack">
              <div className="p03-card-header-row">
                <div>
                  <h2 className="p03-section-title">Delivery Receiving Reports</h2>
                  <p className="form-card-subtitle">
                    Inspect incoming purchase order and donation deliveries, attach signed receipts, and post accepted stock.
                  </p>
                </div>
              </div>
              <SearchableRecordPicker
                id="rcv-rm-picker"
                label="Select Receiving Report"
                valueId={selectedRmId}
                options={rmOptions}
                onSelect={(opt) => handleSelectRmChange(opt?.id ?? '')}
                placeholder="Search report reference, order/donation source, or delivery receipt..."
              />

              {selectedRm && (
                <div className="s2-detail-panel">
                  <div className="s2-meta-grid">
                    <div>
                      <span className="s2-muted-sm">Report Reference</span>
                      <div>
                        <strong>{selectedRm.rm_reference ?? 'Draft Receiving Report'}</strong>
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Source</span>
                      <div>
                        {selectedRm.source_kind === 'po' ? 'Purchase Order' : 'Donation'}{' '}
                        {selectedRm.source_reference} (Update #{selectedRm.source_material_version})
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Status</span>
                      <div>
                        <span className="s2-badge">{selectedRm.status.replaceAll('_', ' ')}</span>
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Supplier Delivery Receipt</span>
                      <div>
                        {selectedRm.supplier_dr_reference ?? '—'} (
                        {selectedRm.supplier_dr_date ?? '—'})
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Accepted Value (PHP)</span>
                      <div>PHP {selectedRm.accepted_total_value_php}</div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Stockroom Location</span>
                      <div>{candidates.describeLocation(selectedRm.location_id)}</div>
                    </div>
                  </div>

                  <div className="s2-table-wrap">
                    <table className="s2-table">
                      <thead>
                        <tr>
                          <th>Item</th>
                          <th>Delivered</th>
                          <th>Accepted</th>
                          <th>Damaged</th>
                          <th>Rejected</th>
                          <th>Balance</th>
                          <th>Notes</th>
                        </tr>
                      </thead>
                    <tbody>
                      {selectedRm.lines.map((l) => {
                        const d = Number.parseFloat(l.delivered_quantity) || 0;
                        const sum =
                          (Number.parseFloat(l.accepted_quantity) || 0) +
                          (Number.parseFloat(l.damaged_quantity) || 0) +
                          (Number.parseFloat(l.rejected_quantity) || 0);
                        const balanced = Math.abs(d - sum) < 0.0001;
                        return (
                          <tr key={l.id}>
                            <td>{candidates.describeVariant(l.variant_id)}</td>
                            <td>
                              {l.delivered_quantity} {candidates.describeUnit(l.unit_id)}
                            </td>
                            <td>{l.accepted_quantity}</td>
                            <td>{l.damaged_quantity}</td>
                            <td>{l.rejected_quantity}</td>
                            <td>
                              <span
                                className={`s2-badge ${balanced ? 'is-ready' : 'is-danger'}`}
                              >
                                {balanced ? 'Balanced' : 'Mismatch'}
                              </span>
                            </td>
                            <td>{l.discrepancy_notes ?? '—'}</td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>

                {/* Receiving Stepper Actions */}
                <div className="s2-action-bar">
                  {selectedRm.status !== 'posted' && selectedRm.status !== 'canceled' && (
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      disabled={!canPrepareRm || busy}
                      title={actionBlockReason(chapterAccess, 'receiving.draft') ?? undefined}
                      onClick={() => {
                        setEditingRmId(selectedRm.id);
                        setReplaceInvalidateConfirmed(false);
                        setSourceKind(selectedRm.source_kind);
                        setSourceId(selectedRm.source_id);
                        setSupplierDrRef(selectedRm.supplier_dr_reference ?? '');
                        setSupplierDrDate(selectedRm.supplier_dr_date ?? '');
                        setLocationId(selectedRm.location_id);
                        setLines(
                          selectedRm.lines.map((l) => ({
                            key: l.id,
                            source_line_id: l.source_line_id,
                            variant_id: l.variant_id,
                            unit_id: l.unit_id,
                            delivered_quantity: l.delivered_quantity,
                            accepted_quantity: l.accepted_quantity,
                            damaged_quantity: l.damaged_quantity,
                            rejected_quantity: l.rejected_quantity,
                            unit_valuation_php: l.unit_valuation_php,
                            discrepancy_notes: l.discrepancy_notes ?? '',
                            resolves_discrepancy_id: l.resolves_discrepancy_id ?? '',
                          })),
                        );
                      }}
                    >
                      Load into Editor
                    </button>
                  )}

                  {(selectedRm.status === 'draft' ||
                    selectedRm.status === 'inspected' ||
                    selectedRm.status === 'evidence_matched') && (
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      disabled={!canCancelRm || busy || !cancelReason.trim()}
                      title={actionBlockReason(chapterAccess, 'receiving.cancel') ?? undefined}
                      onClick={() =>
                        void runReceivingAction(
                          'cancelReceivingReport',
                          () =>
                            cancelReceivingReport(chapterId, selectedRm.id, {
                              expected_version: selectedRm.version,
                              expected_material_version: selectedRm.material_version,
                              reason: cancelReason.trim(),
                            }),
                          'Canceled draft Receiving Report.',
                        )
                      }
                    >
                      Cancel Draft Report
                    </button>
                  )}
                </div>

                {selectedRm.status === 'draft' && (
                  <div className="s2-breakdown-box">
                    <h4>Step 1: Physical Inspection</h4>
                    <div className="s2-grid-2">
                      <SearchableRecordPicker
                        id="rcv-rep-picker"
                        label="Technical / Requesting Representative (optional)"
                        valueId={repId}
                        options={candidates.representativeOptions}
                        onSelect={(opt) => setRepId(opt?.id ?? '')}
                        placeholder="Select witness or representative..."
                      />
                      <div className="form-group">
                        <label className="form-label">Inspection Notes</label>
                        <input
                          className="form-control"
                          value={inspectionNotes}
                          onChange={(e) => setInspectionNotes(e.target.value)}
                          placeholder="Counted boxes, QA defects observed..."
                        />
                      </div>
                    </div>
                    <button
                      type="button"
                      className="btn-batcave-primary p02-compact-btn"
                      disabled={!canInspectRm || busy || !inspectionNotes.trim()}
                      title={actionBlockReason(chapterAccess, 'receiving.inspect') ?? undefined}
                      onClick={() =>
                        void runReceivingAction(
                          'inspectReceivingReport',
                          () =>
                            inspectReceivingReport(chapterId, selectedRm.id, {
                              expected_version: selectedRm.version,
                              expected_material_version: selectedRm.material_version,
                              source_material_version: selectedRm.source_material_version,
                              technical_or_requesting_representative_id: repId || null,
                              inspected_at: nowUtcInstant(),
                              inspection_notes: inspectionNotes.trim(),
                              lines: selectedRm.lines.map((l) => ({
                                source_line_id: l.source_line_id,
                                variant_id: l.variant_id,
                                unit_id: l.unit_id,
                                delivered_quantity: l.delivered_quantity,
                                accepted_quantity: l.accepted_quantity,
                                damaged_quantity: l.damaged_quantity,
                                rejected_quantity: l.rejected_quantity,
                                unit_valuation_php: l.unit_valuation_php,
                                discrepancy_notes: l.discrepancy_notes,
                                resolves_discrepancy_id: l.resolves_discrepancy_id,
                              })),
                            }),
                          'Recorded physical inspection results.',
                        )
                      }
                    >
                      Complete Inspection
                    </button>
                  </div>
                )}

                {selectedRm.status === 'inspected' && (
                  <div className="s2-breakdown-box">
                    <h4>Step 2: Attach Signed Delivery Receipt</h4>
                    <Stage2EvidenceUploader
                      chapterId={chapterId}
                      purpose={selectedRm.source_kind === 'po' ? 'po_supplier_dr' : 'da_receipt'}
                      recordId={selectedRm.id}
                      recordLabel={`${selectedRm.source_reference} Receipt`}
                      selectedBinding={matchEvidence}
                      onSelectBinding={setMatchEvidence}
                    />
                    <div className="s2-action-bar">
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        disabled={!canMatchRm || busy || !matchEvidence || !selectedRm.snapshot?.sha256}
                        title={actionBlockReason(chapterAccess, 'receiving.match_evidence') ?? undefined}
                        onClick={() =>
                          void runReceivingAction(
                            'matchReceivingReportEvidence',
                            () =>
                              matchReceivingReportEvidence(chapterId, selectedRm.id, {
                                expected_version: selectedRm.version,
                                expected_material_version: selectedRm.material_version,
                                snapshot_sha256: selectedRm.snapshot!.sha256,
                                evidence: matchEvidence!,
                                acknowledged_at: nowUtcInstant(),
                              }),
                            'Attached signed receipt scan to receiving report.',
                          )
                        }
                      >
                        Verify Signed Receipt
                      </button>
                    </div>
                  </div>
                )}

                {selectedRm.status === 'evidence_matched' && (
                  <div className="s2-breakdown-box">
                    <h4>Step 3: Post Accepted Items to Stock</h4>
                    <p className="s2-muted-sm">
                      Adds accepted items to stockroom inventory, isolates damaged or rejected items for follow-up, and updates remaining order quantities.
                    </p>
                    <button
                      type="button"
                      className="btn-batcave-primary p02-compact-btn"
                      disabled={!canPostRm || busy || !selectedRm.evidence_acknowledgment}
                      title={actionBlockReason(chapterAccess, 'receiving.post') ?? undefined}
                      onClick={() =>
                        void runReceivingAction(
                          'postReceivingReport',
                          () =>
                            postReceivingReport(chapterId, selectedRm.id, {
                              expected_version: selectedRm.version,
                              expected_material_version: selectedRm.material_version,
                              source_material_version: selectedRm.source_material_version,
                              acknowledgment_id:
                                selectedRm.evidence_acknowledgment!.acknowledgment_id,
                            }),
                          'Posted receiving report to stock balances.',
                        )
                      }
                    >
                      Post Receiving Report to Stock
                    </button>
                  </div>
                )}

                {selectedRm.status !== 'posted' && selectedRm.status !== 'canceled' && (
                  <div className="form-group">
                    <label className="form-label">Cancel Reason (for pre-post cancelation)</label>
                    <input
                      className="form-control"
                      value={cancelReason}
                      onChange={(e) => setCancelReason(e.target.value)}
                    />
                  </div>
                )}

                {lastPostingSummary &&
                  ((lastPostingSummary.funded_so_protections?.length ?? 0) > 0 ||
                    (lastPostingSummary.allocations?.length ?? 0) > 0) && (
                    <div className="s2-inline-alert is-info">
                      <strong>Reserved for Funded Customer Orders:</strong>{' '}
                      {(
                        lastPostingSummary.funded_so_protections ??
                        lastPostingSummary.allocations ??
                        []
                      ).map((p, idx) => {
                        const qty =
                          p.protected_so_quantity ??
                          p.protected_quantity ??
                          p.reservation?.quantity ??
                          p.quantity ??
                          '—';
                        const mode = p.to_demand_state ?? p.reservation?.status ?? p.protection_mode;
                        return (
                          <div key={`${p.so_line_id ?? 'line'}-${idx}`} className="s2-muted-sm">
                            {p.so_reference ? `Order ${p.so_reference}` : `Order ${p.so_id?.slice(0, 8) ?? ''}`} ·
                            Line {p.so_line_id?.slice(0, 8) ?? '—'} · Reserved Qty {qty}
                            {p.excess_to_unrestricted_stockroom_quantity
                              ? ` · Remaining to Stockroom ${p.excess_to_unrestricted_stockroom_quantity}`
                              : ''}
                            {mode ? ` (${mode})` : ''}
                          </div>
                        );
                      })}
                    </div>
                  )}

                {movements.length > 0 && (
                  <div className="s2-breakdown-box">
                    <h4>Posted Stock Movements ({movements.length})</h4>
                    <div className="s2-table-wrap">
                      <table className="s2-table">
                        <thead>
                          <tr>
                            <th>Movement</th>
                            <th>Condition</th>
                            <th>Restriction</th>
                            <th>Qty</th>
                            <th>Allocatable Now?</th>
                          </tr>
                        </thead>
                        <tbody>
                          {movements.map((mv) => (
                            <tr key={mv.id}>
                              <td>{mv.kind.replaceAll('_', ' ')}</td>
                              <td>{mv.condition}</td>
                              <td>{mv.restrictions.state}</td>
                              <td>
                                {mv.quantity} {candidates.describeUnit(mv.unit_id)}
                              </td>
                              <td>
                                <span
                                  className={`s2-badge ${
                                    mv.immediately_allocatable ? 'is-ready' : 'is-warning'
                                  }`}
                                >
                                  {mv.immediately_allocatable ? 'Yes' : 'Blocked / Held'}
                                </span>
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  </div>
                )}

                {rmDiscrepancies.length > 0 && (() => {
                  const openRmDiscs = rmDiscrepancies.filter((d) => d.status !== 'resolved');
                  const targetDisc = openRmDiscs[0] ?? rmDiscrepancies[0];
                  return (
                    <div className="s2-inline-alert is-warning">
                      <div className="p03-card-header-row">
                        <span>
                          <strong>Discrepancy Follow-Up Required:</strong> This report created{' '}
                          {rmDiscrepancies.length} discrepancy record(s) ({openRmDiscs.length} open).
                        </span>
                        {targetDisc && (
                          <button
                            type="button"
                            className="btn-batcave-primary p02-compact-btn"
                            onClick={() => {
                              handleSelectDiscChange(targetDisc.id, rmDiscrepancies);
                              setSubTab('discrepancies');
                            }}
                          >
                            Open Discrepancy Resolution →
                          </button>
                        )}
                      </div>
                    </div>
                  );
                })()}
              </div>
            )}
          </section>

          {/* Prepare / Replace Receiving Report Form */}
          <section className="p03-card surface-card form-stack">
            <h3 className="p03-section-title">
              {editingRmId ? 'Update Draft Receiving Report' : 'Prepare New Receiving Report'}
            </h3>
            {editingRmId &&
              selectedRm &&
              (selectedRm.status === 'inspected' || selectedRm.status === 'evidence_matched') && (
                <div className="s2-inline-alert is-warning">
                  <label className="s2-check-row">
                    <input
                      type="checkbox"
                      checked={replaceInvalidateConfirmed}
                      onChange={(e) => setReplaceInvalidateConfirmed(e.target.checked)}
                    />
                    Updating an inspected or verified report resets it to draft and clears its signed receipt match. Check to confirm.
                  </label>
                </div>
              )}

            <form onSubmit={(e) => void handleSaveRm(e)} className="s2-form-stack">
              <div className="s2-grid-3">
                <div className="form-group">
                  <label className="form-label">Delivery Source Type</label>
                  <select
                    className="form-control"
                    disabled={Boolean(editingRmId)}
                    value={sourceKind}
                    onChange={(e) =>
                      handleSelectSource(e.target.value as ReceivingSourceKind, '')
                    }
                  >
                    <option value="po">Purchase Order</option>
                    <option value="da">In-Kind Donation</option>
                  </select>
                </div>

                {sourceKind === 'po' ? (
                  <SearchableRecordPicker
                    id="rcv-po-source-picker"
                    label="Authorized Purchase Order"
                    valueId={sourceId}
                    options={poSourceOptions}
                    onSelect={(opt) => handleSelectSource('po', opt?.id ?? '')}
                    disabled={Boolean(editingRmId)}
                    required
                    placeholder="Select issued or partially received order..."
                  />
                ) : (
                  <SearchableRecordPicker
                    id="rcv-da-source-picker"
                    label="Authorized In-Kind Donation"
                    valueId={sourceId}
                    options={daSourceOptions}
                    onSelect={(opt) => handleSelectSource('da', opt?.id ?? '')}
                    disabled={Boolean(editingRmId)}
                    required
                    placeholder="Select acknowledged donation..."
                  />
                )}

                <SearchableRecordPicker
                  id="rcv-loc-picker"
                  label="Receiving Location"
                  valueId={locationId}
                  options={candidates.locationOptions}
                  onSelect={(opt) => setLocationId(opt?.id ?? '')}
                  required
                  placeholder="Select chapter stockroom..."
                />
              </div>

              <div className="s2-grid-3">
                <div className="form-group">
                  <label className="form-label">
                    Delivery Receipt / Waybill Ref {sourceKind === 'po' ? '(Required)' : '(Not needed for donations)'}
                  </label>
                  <input
                    className="form-control"
                    required={sourceKind === 'po'}
                    disabled={sourceKind === 'da'}
                    value={sourceKind === 'po' ? supplierDrRef : ''}
                    onChange={(e) => setSupplierDrRef(e.target.value)}
                  />
                </div>
                <div className="form-group">
                  <label className="form-label">Delivery Date {sourceKind === 'da' ? '(Not needed for donations)' : ''}</label>
                  <input
                    type="date"
                    className="form-control"
                    required={sourceKind === 'po'}
                    disabled={sourceKind === 'da'}
                    value={sourceKind === 'po' ? supplierDrDate : ''}
                    onChange={(e) => setSupplierDrDate(e.target.value)}
                  />
                </div>
                <SearchableRecordPicker
                  id="rcv-orig-hold-picker"
                  label="Originating Linked Hold (optional)"
                  valueId={originatingHoldId}
                  options={linkedHoldOptions}
                  onSelect={(opt) => setOriginatingHoldId(opt?.id ?? '')}
                  placeholder="Link prior missing-source hold..."
                />
              </div>

              {lines.map((line, i) => {
                const d = Number.parseFloat(line.delivered_quantity) || 0;
                const sum =
                  (Number.parseFloat(line.accepted_quantity) || 0) +
                  (Number.parseFloat(line.damaged_quantity) || 0) +
                  (Number.parseFloat(line.rejected_quantity) || 0);
                const balanced = Math.abs(d - sum) < 0.0001;
                return (
                  <div key={line.key} className="s2-line-card">
                    <div className="s2-line-head">
                      <strong>
                        Line #{i + 1} · {candidates.describeVariant(line.variant_id)}
                      </strong>
                      <span className={`s2-badge ${balanced ? 'is-ready' : 'is-danger'}`}>
                        {balanced
                          ? 'Delivered = Accepted + Damaged + Rejected'
                          : `Mismatch: ${d} vs ${sum}`}
                      </span>
                    </div>
                    <div className="s2-grid-3">
                      <div className="form-group">
                        <label className="form-label">Delivered Qty</label>
                        <input
                          className="form-control"
                          required
                          value={line.delivered_quantity}
                          onChange={(e) =>
                            setLines((prev) =>
                              prev.map((l) =>
                                l.key === line.key ? { ...l, delivered_quantity: e.target.value } : l,
                              ),
                            )
                          }
                        />
                      </div>
                      <div className="form-group">
                        <label className="form-label">Accepted Qty</label>
                        <input
                          className="form-control"
                          required
                          value={line.accepted_quantity}
                          onChange={(e) =>
                            setLines((prev) =>
                              prev.map((l) =>
                                l.key === line.key ? { ...l, accepted_quantity: e.target.value } : l,
                              ),
                            )
                          }
                        />
                      </div>
                      <div className="form-group">
                        <label className="form-label">Damaged / Rejected Qty</label>
                        <div className="s2-grid-2">
                          <input
                            className="form-control"
                            required
                            aria-label="Damaged quantity"
                            value={line.damaged_quantity}
                            onChange={(e) =>
                              setLines((prev) =>
                                prev.map((l) =>
                                  l.key === line.key
                                    ? { ...l, damaged_quantity: e.target.value }
                                    : l,
                                ),
                              )
                            }
                          />
                          <input
                            className="form-control"
                            required
                            aria-label="Rejected quantity"
                            value={line.rejected_quantity}
                            onChange={(e) =>
                              setLines((prev) =>
                                prev.map((l) =>
                                  l.key === line.key
                                    ? { ...l, rejected_quantity: e.target.value }
                                    : l,
                                ),
                              )
                            }
                          />
                        </div>
                      </div>
                    </div>
                    <div className="s2-grid-2">
                      <div className="form-group">
                        <label className="form-label">Discrepancy Notes</label>
                        <input
                          className="form-control"
                          value={line.discrepancy_notes}
                          onChange={(e) =>
                            setLines((prev) =>
                              prev.map((l) =>
                                l.key === line.key
                                  ? { ...l, discrepancy_notes: e.target.value }
                                  : l,
                              ),
                            )
                          }
                        />
                      </div>
                      <SearchableRecordPicker
                        id={`rcv-line-disc-${line.key}`}
                        label="Resolves Open Discrepancy (Replacement Delivery)"
                        valueId={line.resolves_discrepancy_id}
                        options={openDiscrepancyOptions}
                        onSelect={(opt) =>
                          setLines((prev) =>
                            prev.map((l) =>
                              l.key === line.key
                                ? { ...l, resolves_discrepancy_id: opt?.id ?? '' }
                                : l,
                            ),
                          )
                        }
                        placeholder="Optional open discrepancy..."
                      />
                    </div>
                  </div>
                );
              })}

              <div className="s2-action-bar">
                <button
                  type="submit"
                  className="btn-batcave-primary p02-compact-btn"
                  disabled={!canPrepareRm || busy || !sourceId || !locationId || lines.length === 0}
                  title={actionBlockReason(chapterAccess, 'receiving.draft') ?? undefined}
                >
                  {editingRmId ? 'Update Draft Report' : 'Create Draft Receiving Report'}
                </button>
              </div>
            </form>
          </section>

          {selectedRm && (
            <Stage2AuditPanels
              recordId={selectedRm.id}
              title={selectedRm.rm_reference ?? 'Draft Receiving Report'}
              recordVersion={selectedRm.version}
              history={rmHistory.map((h) => ({
                id: h.id,
                version: h.version,
                materialVersion: h.material_version,
                action: h.action,
                fromStatus: h.from_status,
                toStatus: h.to_status,
                actorName: h.actor.display_name,
                occurredAt: h.occurred_at,
                reason: h.reason,
                metaNote: h.evidence_binding_invalidated
                  ? 'Evidence binding invalidated after draft change'
                  : null,
              }))}
              related={rmRelated.map((r) => ({
                kind: r.kind,
                id: r.id,
                reference: r.reference,
                state: r.state,
                materialVersion: r.material_version,
              }))}
              onRefreshAudit={() => loadSelectedRmDetail(selectedRm.id)}
              onLoadVersion={(v) => readReceivingReportVersion(chapterId, selectedRm.id, v)}
              onLoadPrintHtml={() => printReceivingReport(chapterId, selectedRm.id)}
              onOpenRelated={(kind) => {
                if (
                  kind === 'purchase_order' &&
                  canEnterWorkflowTab(chapterAccess, 'quotations_po', chapterId) === 'allowed'
                ) {
                  onNavigateTab('quotations_po');
                } else if (
                  kind === 'donation' &&
                  canEnterWorkflowTab(chapterAccess, 'donations_restrictions', chapterId) === 'allowed'
                ) {
                  onNavigateTab('donations_restrictions');
                } else if (
                  kind === 'stock_lot' &&
                  canEnterWorkflowTab(chapterAccess, 'stock', chapterId) === 'allowed'
                ) {
                  onNavigateTab('stock');
                }
              }}
              recoveryOperations={[
                { value: 'createReceivingReport', label: 'Create Receiving Report Draft' },
                { value: 'replaceReceivingReport', label: 'Update Receiving Report Draft' },
                { value: 'inspectReceivingReport', label: 'Inspect Delivery' },
                { value: 'matchReceivingReportEvidence', label: 'Verify Signed Receipt' },
                { value: 'postReceivingReport', label: 'Post Receiving Report to Stock' },
                { value: 'cancelReceivingReport', label: 'Cancel Draft Report' },
                { value: 'notifySupplierOfReceivingDiscrepancy', label: 'Notify Supplier (Discrepancy)' },
                { value: 'resolveReceivingDiscrepancy', label: 'Resolve Discrepancy' },
                { value: 'createReceivingHold', label: 'Create Missing-Source Hold' },
                { value: 'linkReceivingHoldSource', label: 'Link Missing-Source Hold' },
                { value: 'rejectReturnReceivingHold', label: 'Reject & Return Delivery' },
              ]}
              onLookupByActionKey={(op, key) =>
                findReceivingOperationByKey(chapterId, op as ReceivingOperationName, key)
              }
              onLookupByOperationId={(opId) => readReceivingOperation(chapterId, opId)}
              recentOperationHint={lastOpHint}
            />
          )}
        </>
      )}

      {subTab === 'discrepancies' && (
        <section className="p03-card surface-card form-stack">
          <h2 className="p03-section-title">Receiving Discrepancies &amp; Quarantined Stock</h2>
          <div className="callout-banner" role="note">
            <span className="callout-dot dot-warning" aria-hidden="true" />
            <div>
              <strong>Custody Safeguard:</strong> Closing a Purchase Order or Donation short never automatically clears quarantined or rejected items. Each discrepancy must be explicitly reviewed and resolved.
            </div>
          </div>

          <SearchableRecordPicker
            id="rcv-disc-picker"
            label="Select Discrepancy Record"
            valueId={selectedDiscId}
            options={openDiscrepancyOptions}
            onSelect={(opt) => handleSelectDiscChange(opt?.id ?? '')}
          />

          {selectedDisc && (
            <div className="s2-detail-panel">
              <div className="s2-meta-grid">
                <div>
                  <span className="s2-muted-sm">Receiving Report</span>
                  <div>
                    <strong>{selectedDisc.rm_reference}</strong> ({selectedDisc.source_reference})
                  </div>
                </div>
                <div>
                  <span className="s2-muted-sm">Status</span>
                  <div>
                    <span className="s2-badge">{selectedDisc.status.replaceAll('_', ' ')}</span>
                  </div>
                </div>
                <div>
                  <span className="s2-muted-sm">Damaged / Rejected</span>
                  <div>
                    {selectedDisc.damaged_quantity} damaged + {selectedDisc.rejected_quantity}{' '}
                    rejected ({selectedDisc.total_discrepant_quantity} total)
                  </div>
                </div>
                <div>
                  <span className="s2-muted-sm">Quarantined / Rejected Batches</span>
                  <div className="s2-mono-pill">
                    {selectedDisc.quarantined_lot_id?.slice(0, 8) ?? '—'} /{' '}
                    {selectedDisc.rejected_lot_id?.slice(0, 8) ?? '—'}
                  </div>
                </div>
              </div>

              {selectedDisc.status !== 'resolved' && (
                <>
                  <div className="s2-breakdown-box">
                    <h4>Notify Supplier (Purchase Orders Only)</h4>
                    {selectedDisc.source_kind === 'da' ? (
                      <p className="s2-muted-sm">
                        Disabled for donations — supplier notices apply only to purchase order deliveries.
                      </p>
                    ) : (
                      <div className="s2-grid-3">
                        <div className="form-group">
                          <label className="form-label">Supplier Contact</label>
                          <input
                            className="form-control"
                            value={supplierContact}
                            onChange={(e) => setSupplierContact(e.target.value)}
                          />
                        </div>
                        <div className="form-group">
                          <label className="form-label">Notification Notes</label>
                          <input
                            className="form-control"
                            value={notifyNotes}
                            onChange={(e) => setNotifyNotes(e.target.value)}
                          />
                        </div>
                        <div className="form-group">
                          <label className="form-label">Expected Resolution Date</label>
                          <div className="s2-file-row">
                            <input
                              type="date"
                              className="form-control"
                              value={expectedResDate}
                              onChange={(e) => setExpectedResDate(e.target.value)}
                            />
                            <button
                              type="button"
                              className="btn-batcave-secondary p02-compact-btn"
                              disabled={!canManageDisc || busy || !supplierContact.trim()}
                              title={actionBlockReason(chapterAccess, 'discrepancy.manage') ?? undefined}
                              onClick={() =>
                                void runReceivingAction(
                                  'notifySupplierOfReceivingDiscrepancy',
                                  () =>
                                    notifySupplierOfReceivingDiscrepancy(
                                      chapterId,
                                      selectedDisc.id,
                                      {
                                        expected_version: selectedDisc.version,
                                        expected_material_version: selectedDisc.material_version,
                                        supplier_contact_reference: supplierContact.trim(),
                                        notification_notes: notifyNotes.trim(),
                                        expected_resolution_date: expectedResDate || null,
                                      },
                                    ),
                                  'Recorded supplier discrepancy notification.',
                                )
                              }
                            >
                              Notify Supplier
                            </button>
                          </div>
                        </div>
                      </div>
                    )}
                  </div>

                  <div className="s2-breakdown-box">
                    <h4>Start Review or Resolve Discrepancy</h4>
                    <div className="s2-grid-2">
                      <div className="form-group">
                        <label className="form-label">Review Notes (Start Review)</label>
                        <div className="s2-file-row">
                          <input
                            className="form-control"
                            value={reviewNotes}
                            onChange={(e) => setReviewNotes(e.target.value)}
                          />
                          <button
                            type="button"
                            className="btn-batcave-secondary p02-compact-btn"
                            disabled={!canResolveDisc || busy || !reviewNotes.trim()}
                            title={actionBlockReason(chapterAccess, 'discrepancy.resolve') ?? undefined}
                            onClick={() =>
                              void runReceivingAction(
                                'resolveReceivingDiscrepancy',
                                () =>
                                  resolveReceivingDiscrepancy(chapterId, selectedDisc.id, {
                                    action: 'start_review',
                                    expected_version: selectedDisc.version,
                                    expected_material_version: selectedDisc.material_version,
                                    review_notes: reviewNotes.trim(),
                                  }),
                                'Discrepancy moved to under review.',
                              )
                            }
                          >
                            Start Review
                          </button>
                        </div>
                      </div>
                    </div>

                    <div className="s2-grid-3">
                      <div className="form-group">
                        <label className="form-label">Resolution Outcome</label>
                        <select
                          className="form-control"
                          value={resolutionKind}
                          onChange={(e) =>
                            setResolutionKind(e.target.value as ReceivingDiscrepancyResolutionKind)
                          }
                        >
                          <option value="supplier_replacement_received">
                            Supplier Replacement Received
                          </option>
                          <option value="returned_to_supplier">Returned to Supplier</option>
                          <option value="credit_or_short_closed">Credit / Short Closed</option>
                          <option value="donated_declined_or_disposed">
                            Donated Declined or Disposed
                          </option>
                        </select>
                      </div>
                      <div className="form-group">
                        <label className="form-label">Quarantined Lot Disposition</label>
                        <select
                          className="form-control"
                          value={lotDisposition}
                          onChange={(e) =>
                            setLotDisposition(e.target.value as QuarantinedLotDisposition)
                          }
                        >
                          <option value="retained_in_quarantine">Retained in Quarantine</option>
                          <option value="returned_to_supplier_physically">
                            Returned to Supplier Physically
                          </option>
                          <option value="disposed_per_policy">Disposed per Policy</option>
                        </select>
                      </div>
                      {resolutionKind === 'supplier_replacement_received' && (
                        <SearchableRecordPicker
                          id="rcv-disc-repl-picker"
                          label="Replacement Receiving Report (Posted Order Receipt)"
                          valueId={replacementRmId}
                          options={postedPoRmOptions}
                          onSelect={(opt) => setReplacementRmId(opt?.id ?? '')}
                          required
                        />
                      )}
                    </div>

                    <div className="form-group">
                      <label className="form-label">Signed Resolution Reason</label>
                      <input
                        className="form-control"
                        value={resolutionReason}
                        onChange={(e) => setResolutionReason(e.target.value)}
                      />
                    </div>

                    <Stage2EvidenceUploader
                      chapterId={chapterId}
                      purpose="receiving_discrepancy"
                      recordId={selectedDisc.id}
                      recordLabel={`${selectedDisc.rm_reference} Discrepancy Resolution`}
                      selectedBinding={discEvidence}
                      onSelectBinding={setDiscEvidence}
                    />

                    <div className="s2-action-bar">
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        disabled={
                          !canResolveDisc ||
                          busy ||
                          !resolutionReason.trim() ||
                          !discEvidence ||
                          (resolutionKind === 'supplier_replacement_received' && !replacementRmId)
                        }
                        title={actionBlockReason(chapterAccess, 'discrepancy.resolve') ?? undefined}
                        onClick={() =>
                          void runReceivingAction(
                            'resolveReceivingDiscrepancy',
                            () =>
                              resolveReceivingDiscrepancy(chapterId, selectedDisc.id, {
                                action: 'resolve',
                                expected_version: selectedDisc.version,
                                expected_material_version: selectedDisc.material_version,
                                resolution_kind: resolutionKind,
                                reason: resolutionReason.trim(),
                                replacement_rm_id:
                                  resolutionKind === 'supplier_replacement_received'
                                    ? replacementRmId
                                    : null,
                                quarantined_lot_disposition: lotDisposition,
                                evidence: discEvidence!,
                                signed_at: nowUtcInstant(),
                              }),
                            'Resolved receiving discrepancy and updated quarantined stock status.',
                          )
                        }
                      >
                        Resolve Discrepancy
                      </button>
                    </div>
                  </div>
                </>
              )}
            </div>
          )}
        </section>
      )}

      {subTab === 'holds' && (
        <>
          <section className="p03-card surface-card form-stack">
            <h2 className="p03-section-title">Missing-Source Receiving Holds</h2>
            <div className="callout-banner" role="note">
              <span className="callout-dot dot-warning" aria-hidden="true" />
              <div>
                <strong>Quarantine Safeguard:</strong> Deliveries without a matching order or donation are held outside usable inventory until linked to an authorized Purchase Order or Donation, or rejected and returned.
              </div>
            </div>

            <SearchableRecordPicker
              id="rcv-hold-picker"
              label="Select Receiving Hold"
              valueId={selectedHoldId}
              options={allHoldOptions}
              onSelect={(opt) => handleSelectHoldChange(opt?.id ?? '')}
            />

            {selectedHold && (
              <div className="s2-detail-panel">
                <div className="s2-meta-grid">
                  <div>
                    <span className="s2-muted-sm">Carrier / Sender</span>
                    <div>
                      <strong>{selectedHold.carrier_or_sender_name}</strong> ({selectedHold.sender_kind})
                    </div>
                  </div>
                  <div>
                    <span className="s2-muted-sm">Status</span>
                    <div>
                      <span className="s2-badge">{selectedHold.status.replaceAll('_', ' ')}</span>
                    </div>
                  </div>
                  <div>
                    <span className="s2-muted-sm">Inventory Status</span>
                    <div>Held Outside Usable Stock</div>
                  </div>
                  <div>
                    <span className="s2-muted-sm">Holding Location</span>
                    <div>{candidates.describeLocation(selectedHold.holding_location_id)}</div>
                  </div>
                </div>

                {selectedHold.status === 'held' && (
                  <div className="s2-grid-2">
                    <div className="s2-breakdown-box">
                      <h4>Link Hold to Authorized Source</h4>
                      <div className="form-group">
                        <label className="form-label">Source Kind</label>
                        <select
                          className="form-control"
                          value={linkSourceKind}
                          onChange={(e) => {
                            setLinkSourceKind(e.target.value as ReceivingSourceKind);
                            setLinkSourceId('');
                          }}
                        >
                          <option value="po">Purchase Order</option>
                          <option value="da">Donation Acknowledgment</option>
                        </select>
                      </div>
                      {linkSourceKind === 'po' ? (
                        <SearchableRecordPicker<PurchaseOrder>
                          id="rcv-hold-link-po"
                          label="Purchase Order"
                          valueId={linkSourceId}
                          options={poSourceOptions}
                          onSelect={(opt) => setLinkSourceId(opt?.id ?? '')}
                        />
                      ) : (
                        <SearchableRecordPicker<Donation>
                          id="rcv-hold-link-da"
                          label="Donation"
                          valueId={linkSourceId}
                          options={daSourceOptions}
                          onSelect={(opt) => setLinkSourceId(opt?.id ?? '')}
                        />
                      )}
                      {linkSourceKind === 'po' && (
                        <div className="s2-grid-2">
                          <div className="form-group">
                            <label className="form-label">Supplier Delivery Receipt Ref</label>
                            <input
                              className="form-control"
                              value={linkDrRef}
                              onChange={(e) => setLinkDrRef(e.target.value)}
                            />
                          </div>
                          <div className="form-group">
                            <label className="form-label">Delivery Receipt Date</label>
                            <input
                              type="date"
                              className="form-control"
                              value={linkDrDate}
                              onChange={(e) => setLinkDrDate(e.target.value)}
                            />
                          </div>
                        </div>
                      )}
                      <div className="form-group">
                        <label className="form-label">Link Verification Notes</label>
                        <input
                          className="form-control"
                          value={linkNotes}
                          onChange={(e) => setLinkNotes(e.target.value)}
                        />
                      </div>
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        disabled={!canManageHold || busy || !linkSourceId || !linkNotes.trim()}
                        title={actionBlockReason(chapterAccess, 'receiving.hold_manage') ?? undefined}
                        onClick={() =>
                          void runReceivingAction(
                            'linkReceivingHoldSource',
                            () =>
                              linkReceivingHoldSource(chapterId, selectedHold.id, {
                                expected_version: selectedHold.version,
                                expected_material_version: selectedHold.material_version,
                                source_kind: linkSourceKind,
                                source_id: linkSourceId,
                                supplier_dr_reference:
                                  linkSourceKind === 'po' ? linkDrRef.trim() || null : null,
                                supplier_dr_date: linkSourceKind === 'po' ? linkDrDate || null : null,
                                link_notes: linkNotes.trim(),
                              }),
                            'Linked hold to authorized order or donation.',
                          )
                        }
                      >
                        Link Source
                      </button>
                    </div>

                    <div className="s2-breakdown-box">
                      <h4>Reject &amp; Return Delivery</h4>
                      <div className="form-group">
                        <label className="form-label">Carrier / Recipient Name</label>
                        <input
                          className="form-control"
                          value={rejectRecipient}
                          onChange={(e) => setRejectRecipient(e.target.value)}
                        />
                      </div>
                      <div className="form-group">
                        <label className="form-label">Rejection Reason</label>
                        <input
                          className="form-control"
                          value={rejectReason}
                          onChange={(e) => setRejectReason(e.target.value)}
                        />
                      </div>
                      <Stage2EvidenceUploader
                        chapterId={chapterId}
                        purpose="missing_source_hold"
                        recordId={selectedHold.id}
                        recordLabel="Hold Return Signed Receipt"
                        selectedBinding={rejectEvidence}
                        onSelectBinding={setRejectEvidence}
                      />
                      <button
                        type="button"
                        className="btn-batcave-secondary p02-compact-btn"
                        disabled={
                          !canManageHold ||
                          busy ||
                          !rejectReason.trim() ||
                          !rejectRecipient.trim() ||
                          !rejectEvidence
                        }
                        title={actionBlockReason(chapterAccess, 'receiving.hold_manage') ?? undefined}
                        onClick={() =>
                          void runReceivingAction(
                            'rejectReturnReceivingHold',
                            () =>
                              rejectReturnReceivingHold(chapterId, selectedHold.id, {
                                expected_version: selectedHold.version,
                                expected_material_version: selectedHold.material_version,
                                reason: rejectReason.trim(),
                                recipient_or_carrier_name: rejectRecipient.trim(),
                                evidence: rejectEvidence!,
                                signed_at: nowUtcInstant(),
                              }),
                            'Recorded signed rejection and physical return.',
                          )
                        }
                      >
                        Reject &amp; Return
                      </button>
                    </div>
                  </div>
                )}

                {holdHistory.length > 0 && (
                  <div className="s2-table-wrap">
                    <table className="s2-table">
                      <thead>
                        <tr>
                          <th>Action</th>
                          <th>State</th>
                          <th>Actor</th>
                          <th>Time</th>
                          <th>Reason</th>
                        </tr>
                      </thead>
                      <tbody>
                        {holdHistory.map((hh) => (
                          <tr key={hh.id}>
                            <td>{hh.action}</td>
                            <td>{hh.to_status}</td>
                            <td>{hh.actor.display_name}</td>
                            <td>{formatManilaTime(hh.occurred_at)}</td>
                            <td>{hh.reason}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </div>
            )}
          </section>

          <section className="p03-card surface-card form-stack">
            <h3 className="p03-section-title">Log Undocumented Delivery into Hold</h3>
            <div className="s2-form-stack">
              <div className="s2-grid-3">
                <SearchableRecordPicker
                  id="rcv-hold-loc"
                  label="Holding Location"
                  valueId={holdLocationId}
                  options={candidates.locationOptions}
                  onSelect={(opt) => setHoldLocationId(opt?.id ?? '')}
                  required
                />
                <div className="form-group">
                  <label className="form-label">Sender / Carrier Name</label>
                  <input
                    className="form-control"
                    value={carrierName}
                    onChange={(e) => setCarrierName(e.target.value)}
                  />
                </div>
                <div className="form-group">
                  <label className="form-label">Sender Kind</label>
                  <select
                    className="form-control"
                    value={senderKind}
                    onChange={(e) =>
                      setSenderKind(
                        e.target.value as 'supplier' | 'donor' | 'carrier' | 'unknown',
                      )
                    }
                  >
                    <option value="carrier">Courier / Carrier</option>
                    <option value="supplier">Supplier</option>
                    <option value="donor">Donor</option>
                    <option value="unknown">Unknown</option>
                  </select>
                </div>
              </div>
              <div className="s2-grid-2">
                <div className="form-group">
                  <label className="form-label">Waybill / Delivery Doc Reference</label>
                  <input
                    className="form-control"
                    value={holdDocRef}
                    onChange={(e) => setHoldDocRef(e.target.value)}
                  />
                </div>
                <div className="form-group">
                  <label className="form-label">Hold Reason</label>
                  <input
                    className="form-control"
                    value={holdReason}
                    onChange={(e) => setHoldReason(e.target.value)}
                  />
                </div>
              </div>
              <div className="s2-grid-3">
                <SearchableRecordPicker
                  id="rcv-hold-var"
                  label="Item Variant (if identifiable)"
                  valueId={holdItemVariantId}
                  options={candidates.variantOptions}
                  onSelect={(opt) => {
                    setHoldItemVariantId(opt?.id ?? '');
                    setHoldItemUnitId(opt?.meta.default_unit_id ?? holdItemUnitId);
                  }}
                />
                <div className="form-group">
                  <label className="form-label">Item Description</label>
                  <input
                    className="form-control"
                    value={holdItemDesc}
                    onChange={(e) => setHoldItemDesc(e.target.value)}
                    placeholder="e.g. 2 sealed cartons labeled Medium Shirts"
                  />
                </div>
                <div className="form-group">
                  <label className="form-label">Arrived Quantity</label>
                  <input
                    className="form-control"
                    value={holdItemQty}
                    onChange={(e) => setHoldItemQty(e.target.value)}
                  />
                </div>
              </div>
              <Stage2EvidenceUploader
                chapterId={chapterId}
                purpose="missing_source_hold"
                recordId={holdLocationId || chapterId}
                recordLabel="Intake Photo / Waybill Scan"
                selectedBinding={holdIntakeEvidence}
                onSelectBinding={setHoldIntakeEvidence}
              />
              <div className="s2-action-bar">
                <button
                  type="button"
                  className="btn-batcave-primary p02-compact-btn"
                  disabled={
                    !canManageHold ||
                    busy ||
                    !holdLocationId ||
                    !carrierName.trim() ||
                    !holdReason.trim() ||
                    !holdItemDesc.trim()
                  }
                  title={actionBlockReason(chapterAccess, 'receiving.hold_manage') ?? undefined}
                  onClick={() => {
                    const items: ReceivingHoldItemInput[] = [
                      {
                        variant_id: holdItemVariantId || null,
                        unit_id: holdItemUnitId || null,
                        item_description: holdItemDesc.trim(),
                        arrived_quantity: holdItemQty.trim(),
                        condition_notes: 'Held outside usable stock pending verification.',
                      },
                    ];
                    void runReceivingAction(
                      'createReceivingHold',
                      () =>
                        createReceivingHold(chapterId, {
                          arrived_at: nowUtcInstant(),
                          holding_location_id: holdLocationId,
                          carrier_or_sender_name: carrierName.trim(),
                          sender_kind: senderKind,
                          delivery_document_reference: holdDocRef.trim() || null,
                          hold_reason: holdReason.trim(),
                          items,
                          intake_evidence: holdIntakeEvidence,
                        }),
                      'Placed undocumented delivery on hold.',
                    );
                  }}
                >
                  Create Missing-Source Hold
                </button>
              </div>
            </div>
          </section>
        </>
      )}
      </div>
    </main>
  );
}
