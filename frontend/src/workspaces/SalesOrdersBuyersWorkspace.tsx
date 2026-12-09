import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  actionBlockReason,
  isActionPermitted,
} from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import {
  filterPermittedTabs,
  isBuyersDirectoryReadOnly,
  resolveActivePermittedTab,
} from '../routing/tabAccess.ts';
import { formatManilaTime } from '../api/client.ts';
import {
  localDateTimeToUtcInstant,
  nowUtcInstant,
  utcInstantToLocalDateTimeInput,
} from '../api/stage2Client.ts';
import {
  cancelSalesOrder,
  createBuyer,
  createSalesOrder,
  extractStage3Conflict,
  findSalesOperationByKey,
  listAllBuyerCandidates,
  listAllBuyers,
  listAllSalesOrderCommunications,
  listAllSalesOrders,
  listSalesOrderHistory,
  listSalesOrderRelatedRecords,
  normalizeDiscountPercent,
  parseDecimalScaled,
  printSalesOrder,
  readSalesOperation,
  readSalesOrder,
  readSalesOrderVersion,
  recordSalesOrderAcceptance,
  recordSalesOrderCommunication,
  replaceBuyer,
  replaceSalesOrder,
  reserveSalesOrderStock,
  reviewSalesOrder,
  reviseSalesOrder,
  submitSalesOrder,
  toNullableTrimmed,
  validateSoAcceptanceQuantities,
} from '../api/stage3Client.ts';
import type {
  Buyer,
  BuyerCandidate,
  BuyerStatus,
  BuyerType,
  ReserveSalesOrderStockRequest,
  SalesOperationName,
  SalesOrder,
  SalesOrderCommunication,
  SalesOrderEligibleFor,
  SalesOrderHistoryEntry,
  SalesOrderLine,
  SalesOrderRelatedRecord,
  SalesOrderStatus,
  SoAcceptanceDecision,
  SoCommunicationChannel,
  SoCommunicationOutcome,
  SoCommunicationPurpose,
  SoLineAcceptanceDecision,
  Stage3ConflictPayload,
} from '../api/stage3Types.ts';
import type { Stage2EvidenceByteBinding } from '../api/stage2Types.ts';
import type { Stage4ToSoHandoff } from '../api/stage4Types.ts';
import { useStage2Candidates } from '../api/useStage2Candidates.ts';
import type { ChapterAccessSnapshot, WorkspaceTab } from '../api/types.ts';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { Stage2AuditPanels } from '../components/Stage2AuditPanels.tsx';
import { Stage2EvidenceUploader } from '../components/Stage2EvidenceUploader.tsx';
import { SearchableRecordPicker } from '../components/Stage2RecordPicker.tsx';
import type { SearchablePickerOption } from '../components/Stage2RecordPicker.tsx';
import { WorkspaceHeaderCard } from '../components/WorkspaceHeaderCard.tsx';
import {
  DirtyMaterialConflictBar,
  LineDemandBreakdown,
  ObligationsPanel,
  Stage3ConflictAlert,
  TwoClocksPanel,
} from '../components/Stage3SharedComponents.tsx';
import { memoryDraftStore } from '../state/memoryDraftStore.ts';

interface SalesOrdersBuyersWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  evidenceSignal?: number;
  chapterAccess: ChapterAccessSnapshot | null;
  initialBuyerId?: string | null;
  initialSoId?: string | null;
  initialHandoff?: Stage4ToSoHandoff | null;
  onNavigateTab?: (tab: WorkspaceTab, opts?: { soId?: string; paymentId?: string }) => void;
  onBackToDashboard: () => void;
}

interface SoDraftLine {
  key: string;
  variant_id: string;
  unit_id: string;
  ordered_quantity: string;
  discount_percent: string;
  discount_reason: string;
  notes: string;
}

interface BuyerFormState {
  buyer_type: BuyerType;
  status: BuyerStatus;
  display_name: string;
  organization_name: string;
  contact_person: string;
  phone: string;
  email: string;
  address: string;
  member_reference: string;
  notes: string;
}

function emptyBuyerForm(): BuyerFormState {
  return {
    buyer_type: 'member',
    status: 'active',
    display_name: '',
    organization_name: '',
    contact_person: '',
    phone: '',
    email: '',
    address: '',
    member_reference: '',
    notes: '',
  };
}

function newDraftLine(): SoDraftLine {
  return {
    key: `${Date.now()}-${Math.random().toString(16).slice(2)}`,
    variant_id: '',
    unit_id: '',
    ordered_quantity: '1',
    discount_percent: '0.00',
    discount_reason: '',
    notes: '',
  };
}

function buildDefaultLineDecision(
  line: SalesOrderLine,
  decision: SoAcceptanceDecision,
): SoLineAcceptanceDecision {
  if (decision === 'full') {
    return {
      so_line_id: line.id,
      accepted_available_quantity: line.reserved_quantity,
      accepted_backorder_quantity: line.shortage_quantity,
      declined_quantity: '0',
    };
  }
  if (decision === 'partial') {
    return {
      so_line_id: line.id,
      accepted_available_quantity: line.reserved_quantity,
      accepted_backorder_quantity: '0',
      declined_quantity: line.shortage_quantity,
    };
  }
  if (decision === 'backorder') {
    return {
      so_line_id: line.id,
      accepted_available_quantity: line.reserved_quantity,
      accepted_backorder_quantity: line.shortage_quantity,
      declined_quantity: '0',
    };
  }
  return {
    so_line_id: line.id,
    accepted_available_quantity: '0',
    accepted_backorder_quantity: '0',
    declined_quantity: line.ordered_quantity,
  };
}

export function SalesOrdersBuyersWorkspace({
  userId,
  chapterId,
  refreshSignal,
  domainSignal = 0,
  evidenceSignal = 0,
  chapterAccess,
  initialBuyerId = null,
  initialSoId = null,
  initialHandoff = null,
  onNavigateTab,
  onBackToDashboard,
}: SalesOrdersBuyersWorkspaceProps) {
  const candidates = useStage2Candidates(chapterId, refreshSignal, chapterAccess);

  const [section, setSection] = useState<'orders' | 'buyers'>('orders');

  const permittedSections = useMemo(
    () =>
      filterPermittedTabs(
        [
          { id: 'orders' as const, label: 'Sales Orders', requiredActions: ['sales_orders.read'] },
          { id: 'buyers' as const, label: 'Buyers', requiredActions: ['buyers.read'] },
        ],
        chapterAccess,
        chapterId,
      ),
    [chapterAccess, chapterId],
  );

  useEffect(() => {
    const resolved = resolveActivePermittedTab(section, permittedSections);
    if (resolved && resolved !== section) {
      setSection(resolved);
    }
  }, [permittedSections, section]);

  const buyersReadOnly = isBuyersDirectoryReadOnly(chapterAccess, chapterId);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [conflict, setConflict] = useState<Stage3ConflictPayload<unknown> | null>(null);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const [replayed, setReplayed] = useState(false);
  const [pendingActionKey, setPendingActionKey] = useState<string | null>(null);
  const [lastOpHint, setLastOpHint] = useState<{
    operationName: SalesOperationName;
    actionKey: string;
    operationId?: string;
  } | null>(null);

  // Buyers state
  const [buyers, setBuyers] = useState<Buyer[]>([]);
  const [buyerCandidates, setBuyerCandidates] = useState<BuyerCandidate[]>([]);
  const [buyerStatusFilter, setBuyerStatusFilter] = useState<'all' | BuyerStatus>('all');
  const [buyerTypeFilter, setBuyerTypeFilter] = useState<'all' | BuyerType>('all');
  const [buyerSearch, setBuyerSearch] = useState('');
  const [editingBuyerId, setEditingBuyerId] = useState<string | null>(initialBuyerId);
  const [buyerForm, setBuyerForm] = useState<BuyerFormState>(() => emptyBuyerForm());
  const [buyerDirtyBaseMatVer, setBuyerDirtyBaseMatVer] = useState<number | null>(null);
  const [buyerConflictAckVer, setBuyerConflictAckVer] = useState<number | null>(null);

  // Sales Orders state
  const [orders, setOrders] = useState<SalesOrder[]>([]);
  const [soStatusFilter, setSoStatusFilter] = useState<'all' | SalesOrderStatus>('all');
  const [soEligibleFilter, setSoEligibleFilter] = useState<'all' | SalesOrderEligibleFor>('all');
  const [soSearch, setSoSearch] = useState('');
  const [selectedSoId, setSelectedSoId] = useState<string>(initialSoId ?? '');
  const [selectedSo, setSelectedSo] = useState<SalesOrder | null>(null);
  const [comms, setComms] = useState<SalesOrderCommunication[]>([]);
  const [history, setHistory] = useState<SalesOrderHistoryEntry[]>([]);
  const [related, setRelated] = useState<SalesOrderRelatedRecord[]>([]);

  // SO Create / Edit draft state
  const [editingSoId, setEditingSoId] = useState<string | null>(null);
  const [soBuyerId, setSoBuyerId] = useState('');
  const [soKind, setSoKind] = useState<'standard' | 'preorder'>('standard');
  const [soPickupLocal, setSoPickupLocal] = useState('');
  const [soNotes, setSoNotes] = useState('');
  const [soLines, setSoLines] = useState<SoDraftLine[]>(() => [newDraftLine()]);
  const [soDirtyBaseMatVer, setSoDirtyBaseMatVer] = useState<number | null>(null);
  const [soConflictAckVer, setSoConflictAckVer] = useState<number | null>(null);

  // SO Workflow Action panels
  const [submitNotes, setSubmitNotes] = useState('');
  const [reviewDecision, setReviewDecision] = useState<'approve' | 'return'>('approve');
  const [reviewReason, setReviewReason] = useState('');
  const [reviseReason, setReviseReason] = useState('');
  const [reserveMode, setReserveMode] = useState<'deterministic' | 'targeted'>('deterministic');
  const [preferredLotsByLine, setPreferredLotsByLine] = useState<Record<string, string[]>>({});
  const [accDecision, setAccDecision] = useState<SoAcceptanceDecision>('full');
  const [accChannel, setAccChannel] = useState<SoCommunicationChannel>('in_person');
  const [accAtLocal, setAccAtLocal] = useState(() => utcInstantToLocalDateTimeInput(nowUtcInstant()));
  const [accNotes, setAccNotes] = useState('');
  const [accEvidence, setAccEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [accLineSplits, setAccLineSplits] = useState<Record<string, SoLineAcceptanceDecision>>({});

  // Communications
  const [commChannel, setCommChannel] = useState<SoCommunicationChannel>('phone');
  const [commPurpose, setCommPurpose] = useState<SoCommunicationPurpose>('general_followup');
  const [commOutcome, setCommOutcome] = useState<SoCommunicationOutcome>('reached_confirmed');
  const [commAtLocal, setCommAtLocal] = useState(() =>
    utcInstantToLocalDateTimeInput(nowUtcInstant()),
  );
  const [commNextLocal, setCommNextLocal] = useState('');
  const [commSummary, setCommSummary] = useState('');

  // Cancel SO
  const [cancelReason, setCancelReason] = useState('');
  const [cancelPartialIds, setCancelPartialIds] = useState<string[]>([]);

  const buyerFormKey = `stage3_buyer::${editingBuyerId ?? 'new'}`;
  const soFormKey = `stage3_sales_order::${editingSoId ?? 'new'}`;

  const canReadBuyers = isActionPermitted(chapterAccess, 'buyers.read');
  const canReadOrders = isActionPermitted(chapterAccess, 'sales_orders.read');

  const createBuyerBlock = actionBlockReason(chapterAccess, 'buyers.manage');
  const updateBuyerBlock = actionBlockReason(chapterAccess, 'buyers.manage');
  const createSoBlock = actionBlockReason(chapterAccess, 'sales_orders.manage');
  const updateSoBlock = actionBlockReason(chapterAccess, 'sales_orders.manage');
  const submitSoBlock = actionBlockReason(chapterAccess, 'sales_orders.manage');
  const reviewSoBlock = actionBlockReason(chapterAccess, 'sales_orders.review');
  const reviseSoBlock = actionBlockReason(chapterAccess, 'sales_orders.manage');
  const reserveSoBlock = actionBlockReason(chapterAccess, 'sales_orders.reserve');
  const acceptSoBlock = actionBlockReason(chapterAccess, 'sales_orders.manage');
  const commSoBlock = actionBlockReason(chapterAccess, 'sales_orders.manage');
  const cancelSoBlock = actionBlockReason(chapterAccess, 'sales_orders.cancel');

  const variantLabels = useMemo(() => {
    const m = new Map<string, string>();
    for (const v of candidates.variants) {
      const label = v.label || v.name || v.display_name || v.code;
      m.set(v.id, label === v.code ? v.code : `${v.code} — ${label}`);
    }
    return m;
  }, [candidates.variants]);

  const unitCodes = useMemo(() => {
    const m = new Map<string, string>();
    for (const u of candidates.units) {
      m.set(u.id, u.code);
    }
    return m;
  }, [candidates.units]);

  const unitScales = useMemo(() => {
    const m = new Map<string, number>();
    for (const u of candidates.units) {
      if (typeof u.quantity_scale === 'number') {
        m.set(u.id, u.quantity_scale);
      }
    }
    return m;
  }, [candidates.units]);

  const accDecisionRef = useRef(accDecision);
  const selectedSoIdRef = useRef(selectedSoId);
  const activeChapterRef = useRef(chapterId);
  const listsGenRef = useRef(0);
  useEffect(() => {
    accDecisionRef.current = accDecision;
    selectedSoIdRef.current = selectedSoId;
  }, [accDecision, selectedSoId]);
  useEffect(() => {
    activeChapterRef.current = chapterId;
    listsGenRef.current += 1;
    lastHydratedSplitsSoIdRef.current = '';
    initialBuyerHydratedRef.current = false;
    setEditingBuyerId(null);
    setEditingSoId(null);
    setSelectedSoId('');
    setSelectedSo(null);
    setBuyers([]);
    setBuyerCandidates([]);
    setOrders([]);
    setComms([]);
    setHistory([]);
    setRelated([]);
  }, [chapterId]);
  const lastHydratedSplitsSoIdRef = useRef<string>('');
  const initialBuyerHydratedRef = useRef(false);

  const loadSelectedSoDetail = useCallback(
    async (soId: string) => {
      if (!chapterId || !soId || !canReadOrders) {
        setSelectedSo(null);
        setComms([]);
        setHistory([]);
        setRelated([]);
        return;
      }
      const [detailRes, commsRes, histRes, relRes] = await Promise.allSettled([
        readSalesOrder(chapterId, soId),
        listAllSalesOrderCommunications(chapterId, soId),
        listSalesOrderHistory(chapterId, soId, { limit: 100 }),
        listSalesOrderRelatedRecords(chapterId, soId, { limit: 100 }),
      ]);
      if (detailRes.status === 'fulfilled') {
        const so = detailRes.value;
        setSelectedSo(so);
        if (lastHydratedSplitsSoIdRef.current !== so.id) {
          lastHydratedSplitsSoIdRef.current = so.id;
          setAccLineSplits(() => {
            const map: Record<string, SoLineAcceptanceDecision> = {};
            for (const line of so.lines) {
              map[line.id] = buildDefaultLineDecision(line, accDecisionRef.current);
            }
            return map;
          });
        }
      }
      if (commsRes.status === 'fulfilled') setComms(commsRes.value);
      if (histRes.status === 'fulfilled') setHistory(histRes.value.data);
      if (relRes.status === 'fulfilled') setRelated(relRes.value.data);
    },
    [canReadOrders, chapterId],
  );

  const loadLists = useCallback(async () => {
    if (!chapterId) return;
    const targetChapter = chapterId;
    const gen = ++listsGenRef.current;
    const guard = () => activeChapterRef.current === targetChapter && listsGenRef.current === gen;
    setError(null);
    const [bRes, bcRes, soRes] = await Promise.allSettled([
      canReadBuyers
        ? listAllBuyers(
            targetChapter,
            {
              status: buyerStatusFilter === 'all' ? undefined : buyerStatusFilter,
              buyer_type: buyerTypeFilter === 'all' ? undefined : buyerTypeFilter,
              q: toNullableTrimmed(buyerSearch) ?? undefined,
            },
            guard,
          )
        : Promise.resolve([]),
      canReadBuyers || canReadOrders
        ? listAllBuyerCandidates(targetChapter, undefined, guard)
        : Promise.resolve([]),
      canReadOrders
        ? listAllSalesOrders(
            targetChapter,
            {
              status: soStatusFilter === 'all' ? undefined : soStatusFilter,
              eligible_for: soEligibleFilter === 'all' ? undefined : soEligibleFilter,
              q: toNullableTrimmed(soSearch) ?? undefined,
            },
            guard,
          )
        : Promise.resolve([]),
    ]);
    if (!guard()) return;
    if (bRes.status === 'fulfilled') {
      setBuyers(bRes.value);
      if (initialBuyerId && !initialBuyerHydratedRef.current) {
        const targetBuyer = bRes.value.find((b) => b.id === initialBuyerId);
        if (targetBuyer && !memoryDraftStore.getDraft(userId, chapterId, `stage3_buyer::${initialBuyerId}`)) {
          initialBuyerHydratedRef.current = true;
          setEditingBuyerId(targetBuyer.id);
          setBuyerForm({
            buyer_type: targetBuyer.buyer_type,
            status: targetBuyer.status,
            display_name: targetBuyer.display_name,
            organization_name: targetBuyer.organization_name ?? '',
            contact_person: targetBuyer.contact_person ?? '',
            phone: targetBuyer.phone ?? '',
            email: targetBuyer.email ?? '',
            address: targetBuyer.address ?? '',
            member_reference: targetBuyer.member_reference ?? '',
            notes: targetBuyer.notes ?? '',
          });
          setBuyerDirtyBaseMatVer(targetBuyer.material_version);
          setSection('buyers');
        }
      }
    }
    if (bcRes.status === 'fulfilled') setBuyerCandidates(bcRes.value);
    if (soRes.status === 'fulfilled') {
      setOrders(soRes.value);
      const currentSelectedSoId = selectedSoIdRef.current;
      const targetSo =
        (currentSelectedSoId && soRes.value.some((o) => o.id === currentSelectedSoId)
          ? currentSelectedSoId
          : initialSoId && soRes.value.some((o) => o.id === initialSoId)
            ? initialSoId
            : soRes.value[0]?.id) || '';
      if (targetSo) {
        setSelectedSoId(targetSo);
        await loadSelectedSoDetail(targetSo);
      } else {
        setSelectedSoId('');
        await loadSelectedSoDetail('');
      }
    }
  }, [
    buyerSearch,
    buyerStatusFilter,
    buyerTypeFilter,
    canReadBuyers,
    canReadOrders,
    chapterId,
    initialBuyerId,
    initialSoId,
    loadSelectedSoDetail,
    soEligibleFilter,
    soSearch,
    soStatusFilter,
    userId,
  ]);

  useEffect(() => {
    void loadLists();
  }, [loadLists, refreshSignal, domainSignal]);

  // Hydrate unsaved memory draft if any
  useEffect(() => {
    const entry = memoryDraftStore.getDraft(userId, chapterId, buyerFormKey);
    if (entry) {
      try {
        const parsed = JSON.parse(entry.payloadJson) as {
          form?: BuyerFormState;
          baseMatVer?: number | null;
        };
        if (parsed.form) setBuyerForm(parsed.form);
        setBuyerDirtyBaseMatVer(parsed.baseMatVer ?? entry.baseVersion ?? null);
      } catch {
        // Ignore malformed memory payload
      }
    }
  }, [buyerFormKey, chapterId, userId]);

  useEffect(() => {
    const entry = memoryDraftStore.getDraft(userId, chapterId, soFormKey);
    if (entry) {
      try {
        const parsed = JSON.parse(entry.payloadJson) as {
          buyerId?: string;
          kind?: 'standard' | 'preorder';
          pickupLocal?: string;
          notes?: string;
          lines?: SoDraftLine[];
          baseMatVer?: number | null;
        };
        if (parsed.buyerId !== undefined) setSoBuyerId(parsed.buyerId);
        if (parsed.kind) setSoKind(parsed.kind);
        if (parsed.pickupLocal !== undefined) setSoPickupLocal(parsed.pickupLocal);
        if (parsed.notes !== undefined) setSoNotes(parsed.notes);
        if (parsed.lines && parsed.lines.length > 0) setSoLines(parsed.lines);
        setSoDirtyBaseMatVer(parsed.baseMatVer ?? entry.baseVersion ?? null);
      } catch {
        // Ignore malformed memory payload
      }
    }
  }, [chapterId, soFormKey, userId]);

  const appliedHandoffKeyRef = useRef<string>('');
  useEffect(() => {
    if (!initialHandoff || editingSoId !== null || memoryDraftStore.getDraft(userId, chapterId, soFormKey)) {
      return;
    }
    const key = `${chapterId}::${initialHandoff.boothId ?? ''}::${initialHandoff.items.map((i) => `${i.variantId}:${i.quantity}`).join(',')}`;
    if (appliedHandoffKeyRef.current === key) {
      return;
    }
    appliedHandoffKeyRef.current = key;
    setSection('orders');
    setSoNotes(
      `Out-of-stock / custom sales order handoff from ${initialHandoff.boothName ?? 'Booth'}${
        initialHandoff.searchQuery ? ` (search: ${initialHandoff.searchQuery})` : ''
      }. No booth custody transferred.`,
    );
    if (initialHandoff.items.length > 0) {
      setSoLines(
        initialHandoff.items.map((item, idx) => {
          const vMeta = candidates.variants.find((v) => v.id === item.variantId);
          return {
            key: `handoff-${idx}-${item.variantId}`,
            variant_id: item.variantId,
            unit_id: vMeta?.unit_id ?? vMeta?.default_unit_id ?? '',
            ordered_quantity: item.quantity || '1',
            discount_percent: '0.00',
            discount_reason: '',
            notes: 'Booth out-of-stock / custom sales order handoff',
          };
        }),
      );
    }
  }, [candidates.variants, chapterId, editingSoId, initialHandoff, soFormKey, userId]);

  const buyerCandidateOptions: Array<SearchablePickerOption<BuyerCandidate>> = useMemo(
    () =>
      buyerCandidates.map((bc) => ({
        id: bc.buyer_id,
        primaryLabel: bc.display_name,
        secondaryLabel: `${bc.buyer_type} · mat v${bc.material_version}${bc.organization_name ? ` · ${bc.organization_name}` : ''}`,
        badge: bc.member_reference ?? bc.buyer_type,
        badgeTone: 'ready',
        searchText: `${bc.display_name} ${bc.organization_name ?? ''} ${bc.member_reference ?? ''} ${bc.buyer_id}`,
        meta: bc,
      })),
    [buyerCandidates],
  );

  const selectedServerBuyer = useMemo(
    () => buyers.find((b) => b.id === editingBuyerId) ?? null,
    [buyers, editingBuyerId],
  );

  const selectedServerEditingSo = useMemo(
    () => orders.find((o) => o.id === editingSoId) ?? null,
    [editingSoId, orders],
  );

  function saveBuyerDraftToMemory(form: BuyerFormState, baseMatVer: number | null) {
    memoryDraftStore.saveDraft({
      userId,
      chapterId,
      formKey: buyerFormKey,
      label: 'Buyer Draft',
      baseVersion: baseMatVer,
      pendingActionKey,
      payloadJson: JSON.stringify({ form, baseMatVer }),
    });
  }

  function saveSoDraftToMemory(
    next: Partial<{
      buyerId: string;
      kind: 'standard' | 'preorder';
      pickupLocal: string;
      notes: string;
      lines: SoDraftLine[];
      baseMatVer: number | null;
    }>,
  ) {
    const resolvedBase =
      next.baseMatVer !== undefined ? next.baseMatVer : soDirtyBaseMatVer;
    memoryDraftStore.saveDraft({
      userId,
      chapterId,
      formKey: soFormKey,
      label: 'Sales Order Draft',
      baseVersion: resolvedBase,
      pendingActionKey,
      payloadJson: JSON.stringify({
        buyerId: next.buyerId ?? soBuyerId,
        kind: next.kind ?? soKind,
        pickupLocal: next.pickupLocal ?? soPickupLocal,
        notes: next.notes ?? soNotes,
        lines: next.lines ?? soLines,
        baseMatVer: resolvedBase,
      }),
    });
  }

  function loadBuyerIntoEditor(buyer: Buyer) {
    setEditingBuyerId(buyer.id);
    const form: BuyerFormState = {
      buyer_type: buyer.buyer_type,
      status: buyer.status,
      display_name: buyer.display_name,
      organization_name: buyer.organization_name ?? '',
      contact_person: buyer.contact_person ?? '',
      phone: buyer.phone ?? '',
      email: buyer.email ?? '',
      address: buyer.address ?? '',
      member_reference: buyer.member_reference ?? '',
      notes: buyer.notes ?? '',
    };
    setBuyerForm(form);
    setBuyerDirtyBaseMatVer(buyer.material_version);
    setBuyerConflictAckVer(null);
    setSection('buyers');
  }

  function resetBuyerEditor() {
    memoryDraftStore.clearDraft(userId, chapterId, buyerFormKey);
    setEditingBuyerId(null);
    setBuyerForm(emptyBuyerForm());
    setBuyerDirtyBaseMatVer(null);
    setBuyerConflictAckVer(null);
  }

  async function handleSaveBuyer(e: React.FormEvent) {
    e.preventDefault();
    if (!toNullableTrimmed(buyerForm.display_name)) {
      setError(new Error('Buyer display name cannot be blank.'));
      return;
    }
    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const payload = {
        buyer_type: buyerForm.buyer_type,
        display_name: buyerForm.display_name.trim(),
        organization_name: toNullableTrimmed(buyerForm.organization_name),
        contact_person: toNullableTrimmed(buyerForm.contact_person),
        phone: toNullableTrimmed(buyerForm.phone),
        email: toNullableTrimmed(buyerForm.email),
        address: toNullableTrimmed(buyerForm.address),
        member_reference: toNullableTrimmed(buyerForm.member_reference),
        notes: toNullableTrimmed(buyerForm.notes),
      };
      const existing = editingBuyerId ? buyers.find((b) => b.id === editingBuyerId) ?? null : null;
      const res = existing
        ? await replaceBuyer(chapterId, existing.id, {
            ...payload,
            status: buyerForm.status,
            expected_version: existing.version,
            expected_material_version: existing.material_version,
          })
        : await createBuyer(chapterId, payload);

      setPendingActionKey(res.actionKey);
      setLastOpHint({
        operationName: existing ? 'replaceBuyer' : 'createBuyer',
        actionKey: res.actionKey,
      });
      setReplayed(res.replayed);
      setStatusMessage(
        existing ? `Buyer ${res.data.display_name} updated.` : `Buyer ${res.data.display_name} registered.`,
      );
      memoryDraftStore.clearDraft(userId, chapterId, buyerFormKey);
      setBuyerDirtyBaseMatVer(res.data.material_version);
      setEditingBuyerId(res.data.id);
      await loadLists();
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  function loadSoIntoEditor(so: SalesOrder) {
    setEditingSoId(so.id);
    setSoBuyerId(so.buyer_id);
    setSoKind(so.order_kind);
    setSoPickupLocal(utcInstantToLocalDateTimeInput(so.pickup_deadline_at));
    setSoNotes(so.notes ?? '');
    setSoLines(
      so.lines.map((l) => ({
        key: l.id,
        variant_id: l.variant_id,
        unit_id: l.unit_id,
        ordered_quantity: l.ordered_quantity,
        discount_percent: l.discount_percent,
        discount_reason: l.discount_reason ?? '',
        notes: l.notes ?? '',
      })),
    );
    setSoDirtyBaseMatVer(so.material_version);
    setSoConflictAckVer(null);
    setSection('orders');
  }

  function resetSoEditor() {
    memoryDraftStore.clearDraft(userId, chapterId, soFormKey);
    setEditingSoId(null);
    setSoBuyerId('');
    setSoKind('standard');
    setSoPickupLocal('');
    setSoNotes('');
    setSoLines([newDraftLine()]);
    setSoDirtyBaseMatVer(null);
    setSoConflictAckVer(null);
  }

  async function handleSaveSalesOrder(e: React.FormEvent) {
    e.preventDefault();
    const candidate = buyerCandidates.find((bc) => bc.buyer_id === soBuyerId);
    if (!candidate) {
      setError(new Error('Select an active Buyer from the buyer picker before saving.'));
      return;
    }
    if (soLines.length === 0 || soLines.some((l) => !l.variant_id || !l.unit_id)) {
      setError(new Error('Every SO line requires a valid variant and unit from pickers.'));
      return;
    }
    let normalizedLines: Array<{
      variant_id: string;
      unit_id: string;
      ordered_quantity: string;
      discount_percent: string;
      discount_reason: string | null;
      notes: string | null;
    }>;
    try {
      normalizedLines = soLines.map((l) => {
        const scale = unitScales.get(l.unit_id) ?? 0;
        const qty = parseDecimalScaled(l.ordered_quantity, scale);
        if (qty === null || qty <= 0n) {
          throw new Error(`Invalid ordered quantity "${l.ordered_quantity}" for scale ${scale}.`);
        }
        return {
          variant_id: l.variant_id,
          unit_id: l.unit_id,
          ordered_quantity: l.ordered_quantity.trim(),
          discount_percent: normalizeDiscountPercent(l.discount_percent),
          discount_reason: toNullableTrimmed(l.discount_reason),
          notes: toNullableTrimmed(l.notes),
        };
      });
    } catch (lineErr) {
      setError(lineErr);
      return;
    }

    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const payload = {
        buyer_id: candidate.buyer_id,
        buyer_material_version: candidate.material_version,
        order_kind: soKind,
        pickup_deadline_at: toNullableTrimmed(soPickupLocal)
          ? localDateTimeToUtcInstant(soPickupLocal)
          : null,
        notes: toNullableTrimmed(soNotes),
        lines: normalizedLines,
      };

      const existing = editingSoId
        ? orders.find((o) => o.id === editingSoId) ?? selectedSo
        : null;
      const res =
        existing && editingSoId === existing.id
          ? await replaceSalesOrder(chapterId, existing.id, {
              ...payload,
              expected_version: existing.version,
              expected_material_version: existing.material_version,
            })
          : await createSalesOrder(chapterId, payload);

      setPendingActionKey(res.actionKey);
      setLastOpHint({
        operationName: existing ? 'replaceSalesOrder' : 'createSalesOrder',
        actionKey: res.actionKey,
      });
      setReplayed(res.replayed);
      setStatusMessage(
        existing
          ? `Sales Order ${res.data.so_reference ?? res.data.id.slice(0, 8)} updated.`
          : `Sales Order ${res.data.so_reference ?? res.data.id.slice(0, 8)} created.`,
      );
      memoryDraftStore.clearDraft(userId, chapterId, soFormKey);
      setEditingSoId(null);
      setSelectedSoId(res.data.id);
      setSoDirtyBaseMatVer(null);
      await loadLists();
      await loadSelectedSoDetail(res.data.id);
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function runSoMutation(
    opName: SalesOperationName,
    fn: () => Promise<{ data: SalesOrder; actionKey: string; replayed: boolean }>,
    msg: string,
  ) {
    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const res = await fn();
      setPendingActionKey(res.actionKey);
      setLastOpHint({ operationName: opName, actionKey: res.actionKey });
      setReplayed(res.replayed);
      setStatusMessage(msg);
      setSelectedSo(res.data);
      setSelectedSoId(res.data.id);
      await loadLists();
      await loadSelectedSoDetail(res.data.id);
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handleRecordAcceptance() {
    if (!selectedSo) return;
    const decisions: SoLineAcceptanceDecision[] = selectedSo.lines.map(
      (line) => accLineSplits[line.id] ?? buildDefaultLineDecision(line, accDecision),
    );
    for (const line of selectedSo.lines) {
      const d = accLineSplits[line.id] ?? buildDefaultLineDecision(line, accDecision);
      const errMsg = validateSoAcceptanceQuantities({
        decision: accDecision,
        orderedQuantity: line.ordered_quantity,
        reservedQuantity: line.reserved_quantity,
        acceptedAvailableQuantity: d.accepted_available_quantity,
        acceptedBackorderQuantity: d.accepted_backorder_quantity,
        declinedQuantity: d.declined_quantity,
        quantityScale: line.quantity_scale,
      });
      if (errMsg) {
        setError(new Error(`Line ${line.line_number}: ${errMsg}`));
        return;
      }
    }
    await runSoMutation(
      'recordSalesOrderAcceptance',
      () =>
        recordSalesOrderAcceptance(chapterId, selectedSo.id, {
          expected_version: selectedSo.version,
          expected_material_version: selectedSo.material_version,
          decision: accDecision,
          accepted_at: localDateTimeToUtcInstant(accAtLocal),
          channel: accChannel,
          evidence_id: accEvidence?.evidence_id ?? null,
          evidence_version_id: accEvidence?.version_id ?? null,
          evidence_sha256: accEvidence?.attachments[0]?.sha256 ?? null,
          line_decisions: decisions,
          notes: toNullableTrimmed(accNotes),
        }),
      `Recorded buyer ${accDecision} acceptance on SO ${selectedSo.so_reference ?? selectedSo.id.slice(0, 8)}.`,
    );
  }

  async function handleRecordCommunication() {
    if (!selectedSo) return;
    if (!toNullableTrimmed(commSummary)) {
      setError(new Error('Communication summary cannot be blank.'));
      return;
    }
    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const res = await recordSalesOrderCommunication(chapterId, selectedSo.id, {
        expected_so_version: selectedSo.version,
        channel: commChannel,
        purpose: commPurpose,
        outcome: commOutcome,
        communicated_at: localDateTimeToUtcInstant(commAtLocal),
        summary: commSummary.trim(),
        next_follow_up_at: toNullableTrimmed(commNextLocal)
          ? localDateTimeToUtcInstant(commNextLocal)
          : null,
      });
      setPendingActionKey(res.actionKey);
      setLastOpHint({
        operationName: 'recordSalesOrderCommunication',
        actionKey: res.actionKey,
      });
      setReplayed(res.replayed);
      setStatusMessage(
        res.data.clears_expiry_alert
          ? 'Buyer communication logged and expiry follow-up alert cleared.'
          : 'Buyer communication logged.',
      );
      setCommSummary('');
      await loadSelectedSoDetail(selectedSo.id);
      await loadLists();
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  const auditHistory = useMemo(
    () =>
      history.map((h) => ({
        id: h.id,
        version: h.version,
        materialVersion: h.material_version,
        action: h.action,
        fromStatus: h.from_status,
        toStatus: h.to_status,
        actorName: h.actor.display_name,
        occurredAt: h.occurred_at,
        reason: h.reason,
        metaNote: h.so_reference,
      })),
    [history],
  );

  const auditRelated = useMemo(
    () =>
      related.map((r) => ({
        kind: r.kind,
        id: r.id,
        reference: r.reference,
        state: r.state,
        materialVersion: r.material_version,
        lineRef: r.so_line_id,
        warning: r.linked_demand_canceled ? 'Linked demand canceled' : null,
      })),
    [related],
  );

  return (
    <main className="p03-workspace-shell">
      <div className="p03-workspace-inner">
        <WorkspaceHeaderCard
          headingId="s3-so-heading"
          title="Buyers & Sales Orders"
          searchId="s3-so-top-search"
          searchValue={section === 'buyers' ? buyerSearch : soSearch}
          onSearchChange={(val) => {
            if (section === 'buyers') {
              setBuyerSearch(val);
            } else {
              setSoSearch(val);
            }
          }}
          searchPlaceholder={
            section === 'buyers'
              ? 'Filter buyers by name, contact, or reference...'
              : 'Filter sales orders by reference or buyer name...'
          }
          onRefresh={() => void loadLists()}
          refreshDisabled={busy}
          tabs={filterPermittedTabs<'orders' | 'buyers'>(
            [
              { id: 'orders', label: `Sales Orders (${orders.length})`, requiredActions: ['sales_orders.read'] },
              { id: 'buyers', label: `Buyers (${buyers.length})`, requiredActions: ['buyers.read'] },
            ],
            chapterAccess,
            chapterId,
          )}
          activeTab={section}
          onSelectTab={setSection}
          tabsAriaLabel="Sales workspace views"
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
            void loadLists();
          }}
        />

        {section === 'buyers' && (
          <section className="p03-card surface-card form-stack">
            <div className="p03-card-header-row">
              <div>
                <h2 className="p03-section-title">Customer &amp; Member Directory</h2>
                <p className="form-card-subtitle">
                  Maintain buyer profiles used on sales orders and invoices.
                </p>
              </div>
              {!buyersReadOnly.readOnly && (
                <button
                  type="button"
                  className="btn-batcave-secondary p02-compact-btn"
                  onClick={resetBuyerEditor}
                >
                  New Buyer Form
                </button>
              )}
            </div>

            {buyersReadOnly.readOnly && (
              <div className="s2-inline-alert" role="status">
                <strong>Read-only buyer directory:</strong>{' '}
                {buyersReadOnly.reason ?? 'Creating or editing buyer profiles is restricted to Sales Officers.'}
              </div>
            )}

          <DirtyMaterialConflictBar
            dirtyBaseMaterialVersion={
              buyerDirtyBaseMatVer !== null && buyerConflictAckVer === buyerDirtyBaseMatVer
                ? null
                : buyerDirtyBaseMatVer
            }
            serverMaterialVersion={selectedServerBuyer?.material_version}
            recordLabel={selectedServerBuyer?.display_name ?? 'Buyer'}
            onKeepEdits={() => setBuyerConflictAckVer(buyerDirtyBaseMatVer)}
            onReloadLatest={() => {
              if (selectedServerBuyer) {
                memoryDraftStore.clearDraft(userId, chapterId, buyerFormKey);
                loadBuyerIntoEditor(selectedServerBuyer);
              }
            }}
          />

          <div className="s2-grid-3">
            <div className="form-group">
              <label className="form-label" htmlFor="s3-buyer-status-filter">
                Status
              </label>
              <select
                id="s3-buyer-status-filter"
                className="form-control"
                value={buyerStatusFilter}
                onChange={(e) => setBuyerStatusFilter(e.target.value as 'all' | BuyerStatus)}
              >
                <option value="all">All statuses</option>
                <option value="active">Active</option>
                <option value="archived">Archived</option>
              </select>
            </div>
            <div className="form-group">
              <label className="form-label" htmlFor="s3-buyer-type-filter">
                Buyer Type
              </label>
              <select
                id="s3-buyer-type-filter"
                className="form-control"
                value={buyerTypeFilter}
                onChange={(e) => setBuyerTypeFilter(e.target.value as 'all' | BuyerType)}
              >
                <option value="all">All types</option>
                <option value="member">Member</option>
                <option value="external">External</option>
              </select>
            </div>
            <div className="form-group">
              <label className="form-label" htmlFor="s3-buyer-search">
                Search Buyers
              </label>
              <input
                id="s3-buyer-search"
                className="form-control"
                value={buyerSearch}
                onChange={(e) => setBuyerSearch(e.target.value)}
                placeholder="Name, org, member ref..."
              />
            </div>
          </div>

          <div className="s2-split-grid">
            <div className="s2-table-wrap">
              <table className="s2-table">
                <thead>
                  <tr>
                    <th>Buyer</th>
                    <th>Type</th>
                    <th>Status</th>
                    <th>Contact</th>
                    <th>Ver</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {buyers.length === 0 ? (
                    <tr>
                      <td colSpan={6} className="s2-muted-sm">
                        No buyers match filters.
                      </td>
                    </tr>
                  ) : (
                    buyers.map((b) => (
                      <tr key={b.id}>
                        <td>
                          <strong>{b.display_name}</strong>
                          {b.organization_name && (
                            <div className="s2-muted-sm">{b.organization_name}</div>
                          )}
                        </td>
                        <td>{b.buyer_type}</td>
                        <td>
                          <span
                            className={`s2-badge ${b.status === 'active' ? 'is-ready' : 'is-neutral'}`}
                          >
                            {b.status}
                          </span>
                        </td>
                        <td>{b.phone ?? b.email ?? b.member_reference ?? '—'}</td>
                        <td>
                          v{b.version} (m{b.material_version})
                        </td>
                        <td>
                          {updateBuyerBlock === null ? (
                            <button
                              type="button"
                              className="btn-batcave-secondary p02-compact-btn"
                              onClick={() => loadBuyerIntoEditor(b)}
                            >
                              Edit
                            </button>
                          ) : (
                            <span className="s2-muted-sm">View only</span>
                          )}
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>

            {!buyersReadOnly.readOnly && (
              <form className="s2-panel form-stack" onSubmit={(e) => void handleSaveBuyer(e)}>
              <h3 className="s2-panel-title">
                {editingBuyerId ? 'Edit Buyer' : 'Register New Buyer'}
              </h3>
              <div className="s2-grid-2">
                <div className="form-group">
                  <label className="form-label" htmlFor="s3-b-type">
                    Buyer Type
                  </label>
                  <select
                    id="s3-b-type"
                    className="form-control"
                    value={buyerForm.buyer_type}
                    onChange={(e) => {
                      const next = { ...buyerForm, buyer_type: e.target.value as BuyerType };
                      setBuyerForm(next);
                      saveBuyerDraftToMemory(next, buyerDirtyBaseMatVer);
                    }}
                  >
                    <option value="member">Member</option>
                    <option value="external">External</option>
                  </select>
                </div>
                {editingBuyerId && (
                  <div className="form-group">
                    <label className="form-label" htmlFor="s3-b-status">
                      Status
                    </label>
                    <select
                      id="s3-b-status"
                      className="form-control"
                      value={buyerForm.status}
                      onChange={(e) => {
                        const next = { ...buyerForm, status: e.target.value as BuyerStatus };
                        setBuyerForm(next);
                        saveBuyerDraftToMemory(next, buyerDirtyBaseMatVer);
                      }}
                    >
                      <option value="active">Active</option>
                      <option value="archived">Archived</option>
                    </select>
                  </div>
                )}
              </div>

              <div className="form-group">
                <label className="form-label" htmlFor="s3-b-name">
                  Display Name *
                </label>
                <input
                  id="s3-b-name"
                  className="form-control"
                  value={buyerForm.display_name}
                  onChange={(e) => {
                    const next = { ...buyerForm, display_name: e.target.value };
                    setBuyerForm(next);
                    saveBuyerDraftToMemory(next, buyerDirtyBaseMatVer);
                  }}
                />
              </div>

              <div className="s2-grid-2">
                <div className="form-group">
                  <label className="form-label" htmlFor="s3-b-org">
                    Organization
                  </label>
                  <input
                    id="s3-b-org"
                    className="form-control"
                    value={buyerForm.organization_name}
                    onChange={(e) => {
                      const next = { ...buyerForm, organization_name: e.target.value };
                      setBuyerForm(next);
                      saveBuyerDraftToMemory(next, buyerDirtyBaseMatVer);
                    }}
                  />
                </div>
                <div className="form-group">
                  <label className="form-label" htmlFor="s3-b-contact">
                    Contact Person
                  </label>
                  <input
                    id="s3-b-contact"
                    className="form-control"
                    value={buyerForm.contact_person}
                    onChange={(e) => {
                      const next = { ...buyerForm, contact_person: e.target.value };
                      setBuyerForm(next);
                      saveBuyerDraftToMemory(next, buyerDirtyBaseMatVer);
                    }}
                  />
                </div>
                <div className="form-group">
                  <label className="form-label" htmlFor="s3-b-phone">
                    Phone
                  </label>
                  <input
                    id="s3-b-phone"
                    className="form-control"
                    value={buyerForm.phone}
                    onChange={(e) => {
                      const next = { ...buyerForm, phone: e.target.value };
                      setBuyerForm(next);
                      saveBuyerDraftToMemory(next, buyerDirtyBaseMatVer);
                    }}
                  />
                </div>
                <div className="form-group">
                  <label className="form-label" htmlFor="s3-b-email">
                    Email
                  </label>
                  <input
                    id="s3-b-email"
                    className="form-control"
                    value={buyerForm.email}
                    onChange={(e) => {
                      const next = { ...buyerForm, email: e.target.value };
                      setBuyerForm(next);
                      saveBuyerDraftToMemory(next, buyerDirtyBaseMatVer);
                    }}
                  />
                </div>
              </div>

              <div className="s2-grid-2">
                <div className="form-group">
                  <label className="form-label" htmlFor="s3-b-member-ref">
                    Member Reference
                  </label>
                  <input
                    id="s3-b-member-ref"
                    className="form-control"
                    value={buyerForm.member_reference}
                    onChange={(e) => {
                      const next = { ...buyerForm, member_reference: e.target.value };
                      setBuyerForm(next);
                      saveBuyerDraftToMemory(next, buyerDirtyBaseMatVer);
                    }}
                  />
                </div>
                <div className="form-group">
                  <label className="form-label" htmlFor="s3-b-address">
                    Address
                  </label>
                  <input
                    id="s3-b-address"
                    className="form-control"
                    value={buyerForm.address}
                    onChange={(e) => {
                      const next = { ...buyerForm, address: e.target.value };
                      setBuyerForm(next);
                      saveBuyerDraftToMemory(next, buyerDirtyBaseMatVer);
                    }}
                  />
                </div>
              </div>

              <div className="form-group">
                <label className="form-label" htmlFor="s3-b-notes">
                  Notes
                </label>
                <textarea
                  id="s3-b-notes"
                  className="form-control"
                  rows={2}
                  value={buyerForm.notes}
                  onChange={(e) => {
                    const next = { ...buyerForm, notes: e.target.value };
                    setBuyerForm(next);
                    saveBuyerDraftToMemory(next, buyerDirtyBaseMatVer);
                  }}
                />
              </div>

              <button
                type="submit"
                className="btn-batcave-primary"
                disabled={busy || Boolean(editingBuyerId ? updateBuyerBlock : createBuyerBlock)}
                title={(editingBuyerId ? updateBuyerBlock : createBuyerBlock) ?? undefined}
              >
                {editingBuyerId ? 'Update Buyer' : 'Save New Buyer'}
              </button>
            </form>
            )}
          </div>
        </section>
      )}

      {section === 'orders' && (
        <>
          <section className="p03-card surface-card form-stack">
            <div className="p03-card-header-row">
              <div>
                <h2 className="p03-section-title">Sales Orders</h2>
                <p className="form-card-subtitle">
                  Open an existing sales order to review, reserve stock, or start a new draft below.
                </p>
              </div>
              <div className="s2-btn-row">
                <button
                  type="button"
                  className="btn-batcave-primary p02-compact-btn"
                  onClick={resetSoEditor}
                >
                  + New Sales Order
                </button>
              </div>
            </div>

            <div className="p03-two-col">
              <div className="form-group">
                <label className="form-label" htmlFor="s3-so-status">
                  Status
                </label>
                <select
                  id="s3-so-status"
                  className="form-control"
                  value={soStatusFilter}
                  onChange={(e) => setSoStatusFilter(e.target.value as 'all' | SalesOrderStatus)}
                >
                  <option value="all">All statuses</option>
                  <option value="draft">Draft</option>
                  <option value="pending_review">Pending Review</option>
                  <option value="returned_for_revision">Returned</option>
                  <option value="approved">Approved</option>
                  <option value="partially_fulfilled">Partially Fulfilled</option>
                  <option value="fulfilled">Fulfilled</option>
                  <option value="canceled">Canceled</option>
                  <option value="closed">Closed</option>
                </select>
              </div>
              <div className="form-group">
                <label className="form-label" htmlFor="s3-so-eligible">
                  Next Step Filter
                </label>
                <select
                  id="s3-so-eligible"
                  className="form-control"
                  value={soEligibleFilter}
                  onChange={(e) =>
                    setSoEligibleFilter(e.target.value as 'all' | SalesOrderEligibleFor)
                  }
                >
                  <option value="all">All orders</option>
                  <option value="review">Ready for Review</option>
                  <option value="reserve">Ready for Stock Reservation</option>
                  <option value="acceptance">Ready for Buyer Confirmation</option>
                  <option value="invoice">Ready for Sales Invoice</option>
                  <option value="payment">Ready for Payment</option>
                </select>
              </div>
            </div>

            <div className="s2-table-wrap">
              <table className="s2-table">
                <thead>
                  <tr>
                    <th>Reference</th>
                    <th>Buyer</th>
                    <th>Kind</th>
                    <th>Status</th>
                    <th>Net Total</th>
                    <th>Items / Obligations</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {orders.length === 0 ? (
                    <tr>
                      <td colSpan={7} className="s2-muted-sm">
                        No sales orders found.
                      </td>
                    </tr>
                  ) : (
                    orders.map((so) => (
                      <tr key={so.id} className={selectedSoId === so.id ? 'is-selected' : undefined}>
                        <td>
                          <strong>{so.so_reference ?? `Draft (${so.id.slice(0, 8)})`}</strong>
                          <div className="s2-muted-sm">
                            Rev. {so.version} · Update #{so.material_version}
                          </div>
                        </td>
                        <td>{so.buyer_snapshot.display_name}</td>
                        <td>{so.order_kind}</td>
                        <td>
                          <span className="s2-badge is-neutral">{so.status.replaceAll('_', ' ')}</span>
                        </td>
                        <td>{so.net_total_php ? `₱${so.net_total_php}` : 'Unpriced'}</td>
                        <td>
                          {so.blocks_so_closure ? (
                            <span className="s2-badge is-warning">
                              {so.financial_resolution_obligations.length} Pending Refund / Credit
                            </span>
                          ) : (
                            <span className="s2-muted-sm">{so.lines.length} line(s)</span>
                          )}
                        </td>
                        <td className="s2-btn-row">
                          <button
                            type="button"
                            className="btn-batcave-secondary p02-compact-btn"
                            onClick={() => {
                              setSelectedSoId(so.id);
                              void loadSelectedSoDetail(so.id);
                            }}
                          >
                            Open
                          </button>
                          {(so.status === 'draft' || so.status === 'returned_for_revision') && (
                            <button
                              type="button"
                              className="btn-batcave-secondary p02-compact-btn"
                              onClick={() => loadSoIntoEditor(so)}
                            >
                              Edit
                            </button>
                          )}
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </section>

          {/* Draft / Replace Sales Order Editor */}
          <section className="p03-card surface-card form-stack">
            <DirtyMaterialConflictBar
              dirtyBaseMaterialVersion={
                soDirtyBaseMatVer !== null && soConflictAckVer === soDirtyBaseMatVer
                  ? null
                  : soDirtyBaseMatVer
              }
              serverMaterialVersion={selectedServerEditingSo?.material_version}
              recordLabel={selectedServerEditingSo?.so_reference ?? 'Sales Order Draft'}
              onKeepEdits={() => setSoConflictAckVer(soDirtyBaseMatVer)}
              onReloadLatest={() => {
                if (selectedServerEditingSo) {
                  memoryDraftStore.clearDraft(userId, chapterId, soFormKey);
                  loadSoIntoEditor(selectedServerEditingSo);
                }
              }}
            />

            <form className="form-stack" onSubmit={(e) => void handleSaveSalesOrder(e)}>
              <h2 className="s2-panel-title">
                {editingSoId ? 'Edit Sales Order Draft' : 'Create New Sales Order Draft'}
              </h2>
              <div className="s2-grid-3">
                <SearchableRecordPicker<BuyerCandidate>
                  id="s3-so-buyer-picker"
                  label="Buyer *"
                  valueId={soBuyerId}
                  options={buyerCandidateOptions}
                  onSelect={(opt) => {
                    const bid = opt ? opt.id : '';
                    setSoBuyerId(bid);
                    saveSoDraftToMemory({ buyerId: bid });
                  }}
                  placeholder="Search active buyers..."
                  emptyMessage="Create an active Buyer first."
                />
                <div className="form-group">
                  <label className="form-label" htmlFor="s3-so-kind">
                    Order Kind
                  </label>
                  <select
                    id="s3-so-kind"
                    className="form-control"
                    value={soKind}
                    onChange={(e) => {
                      const nextKind = e.target.value as 'standard' | 'preorder';
                      setSoKind(nextKind);
                      saveSoDraftToMemory({ kind: nextKind });
                    }}
                  >
                    <option value="standard">Standard</option>
                    <option value="preorder">Preorder</option>
                  </select>
                </div>
                <div className="form-group">
                  <label className="form-label" htmlFor="s3-so-pickup">
                    Target Pickup Deadline (Manila)
                  </label>
                  <input
                    id="s3-so-pickup"
                    type="datetime-local"
                    className="form-control"
                    value={soPickupLocal}
                    onChange={(e) => {
                      setSoPickupLocal(e.target.value);
                      saveSoDraftToMemory({ pickupLocal: e.target.value });
                    }}
                  />
                </div>
              </div>

              <div className="form-group">
                <label className="form-label" htmlFor="s3-so-notes">
                  Order Notes
                </label>
                <input
                  id="s3-so-notes"
                  className="form-control"
                  value={soNotes}
                  onChange={(e) => {
                    setSoNotes(e.target.value);
                    saveSoDraftToMemory({ notes: e.target.value });
                  }}
                  placeholder="Optional delivery or pickup instructions"
                />
              </div>

              {soLines.map((line, idx) => (
                <div key={line.key} className="s2-panel">
                  <div className="s2-panel-header">
                    <strong>Line {idx + 1}</strong>
                    {soLines.length > 1 && (
                      <button
                        type="button"
                        className="btn-batcave-secondary p02-compact-btn"
                        onClick={() => {
                          const next = soLines.filter((l) => l.key !== line.key);
                          setSoLines(next);
                          saveSoDraftToMemory({ lines: next });
                        }}
                      >
                        Remove Line
                      </button>
                    )}
                  </div>
                  <div className="s2-grid-3">
                    <SearchableRecordPicker
                      id={`s3-sol-var-${line.key}`}
                      label="Catalogue Variant *"
                      valueId={line.variant_id}
                      options={candidates.variantOptions}
                      onSelect={(opt) => {
                        const next = soLines.map((l) =>
                          l.key === line.key
                            ? {
                                ...l,
                                variant_id: opt ? opt.id : '',
                                unit_id:
                                  l.unit_id ||
                                  opt?.meta.default_unit_id ||
                                  opt?.meta.unit_id ||
                                  candidates.units[0]?.id ||
                                  '',
                              }
                            : l,
                        );
                        setSoLines(next);
                        saveSoDraftToMemory({ lines: next });
                      }}
                      placeholder="Select item variant..."
                      emptyMessage="No catalogue variants loaded."
                    />
                    <SearchableRecordPicker
                      id={`s3-sol-unit-${line.key}`}
                      label="Selling Unit *"
                      valueId={line.unit_id}
                      options={candidates.unitOptions}
                      onSelect={(opt) => {
                        const next = soLines.map((l) =>
                          l.key === line.key ? { ...l, unit_id: opt ? opt.id : '' } : l,
                        );
                        setSoLines(next);
                        saveSoDraftToMemory({ lines: next });
                      }}
                      placeholder="Select unit..."
                      emptyMessage="No catalogue units loaded."
                    />
                    <div className="form-group">
                      <label className="form-label" htmlFor={`s3-sol-qty-${line.key}`}>
                        Ordered Quantity
                      </label>
                      <input
                        id={`s3-sol-qty-${line.key}`}
                        className="form-control"
                        value={line.ordered_quantity}
                        onChange={(e) => {
                          const next = soLines.map((l) =>
                            l.key === line.key ? { ...l, ordered_quantity: e.target.value } : l,
                          );
                          setSoLines(next);
                          saveSoDraftToMemory({ lines: next });
                        }}
                      />
                    </div>
                  </div>
                  <div className="s2-grid-3">
                    <div className="form-group">
                      <label className="form-label" htmlFor={`s3-sol-disc-${line.key}`}>
                        Discount %
                      </label>
                      <input
                        id={`s3-sol-disc-${line.key}`}
                        className="form-control"
                        value={line.discount_percent}
                        onChange={(e) => {
                          const next = soLines.map((l) =>
                            l.key === line.key ? { ...l, discount_percent: e.target.value } : l,
                          );
                          setSoLines(next);
                          saveSoDraftToMemory({ lines: next });
                        }}
                      />
                    </div>
                    <div className="form-group">
                      <label className="form-label" htmlFor={`s3-sol-dr-${line.key}`}>
                        Discount Reason
                      </label>
                      <input
                        id={`s3-sol-dr-${line.key}`}
                        className="form-control"
                        value={line.discount_reason}
                        onChange={(e) => {
                          const next = soLines.map((l) =>
                            l.key === line.key ? { ...l, discount_reason: e.target.value } : l,
                          );
                          setSoLines(next);
                          saveSoDraftToMemory({ lines: next });
                        }}
                      />
                    </div>
                    <div className="form-group">
                      <label className="form-label" htmlFor={`s3-sol-notes-${line.key}`}>
                        Line Notes
                      </label>
                      <input
                        id={`s3-sol-notes-${line.key}`}
                        className="form-control"
                        value={line.notes}
                        onChange={(e) => {
                          const next = soLines.map((l) =>
                            l.key === line.key ? { ...l, notes: e.target.value } : l,
                          );
                          setSoLines(next);
                          saveSoDraftToMemory({ lines: next });
                        }}
                      />
                    </div>
                  </div>
                </div>
              ))}

              <div className="s2-btn-row">
                <button
                  type="button"
                  className="btn-batcave-secondary"
                  onClick={() => {
                    const next = [...soLines, newDraftLine()];
                    setSoLines(next);
                    saveSoDraftToMemory({ lines: next });
                  }}
                >
                  + Add Line
                </button>
                <button
                  type="submit"
                  className="btn-batcave-primary"
                  disabled={busy || Boolean(editingSoId ? updateSoBlock : createSoBlock)}
                  title={(editingSoId ? updateSoBlock : createSoBlock) ?? undefined}
                >
                  {editingSoId ? 'Save Draft Revision' : 'Create Sales Order Draft'}
                </button>
              </div>
            </form>
          </section>

          {/* Selected Sales Order Workspace */}
          {selectedSo && (
            <section className="p03-card surface-card form-stack">
              <div className="p03-card-header-row">
                <div>
                  <h2 className="p03-section-title">
                    {selectedSo.so_reference ?? `Order Draft (${selectedSo.id.slice(0, 8)})`} —{' '}
                    {selectedSo.buyer_snapshot.display_name}
                  </h2>
                  <p className="form-card-subtitle">
                    Status: <strong>{selectedSo.status.replaceAll('_', ' ')}</strong> · Rev. {selectedSo.version} (Update #
                    {selectedSo.material_version}) · Pricing: {selectedSo.price_policy_status.replaceAll('_', ' ')}
                  </p>
                </div>
                {onNavigateTab &&
                  (canEnterWorkflowTab(chapterAccess, 'sales_finance_clocks', chapterId) === 'allowed' ||
                    canEnterWorkflowTab(chapterAccess, 'sales_customer_releases', chapterId) === 'allowed') && (
                    <div className="s2-btn-row">
                      {canEnterWorkflowTab(chapterAccess, 'sales_finance_clocks', chapterId) === 'allowed' && (
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          onClick={() => onNavigateTab('sales_finance_clocks', { soId: selectedSo.id })}
                        >
                          Open Invoices &amp; Payments →
                        </button>
                      )}
                      {canEnterWorkflowTab(chapterAccess, 'sales_customer_releases', chapterId) === 'allowed' && (
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          onClick={() =>
                            onNavigateTab('sales_customer_releases', { soId: selectedSo.id })
                          }
                        >
                          Open Customer Releases →
                        </button>
                      )}
                    </div>
                  )}
              </div>

              <ObligationsPanel
                obligations={selectedSo.financial_resolution_obligations}
                blocksClosure={selectedSo.blocks_so_closure}
              />

              <LineDemandBreakdown
                order={selectedSo}
                variantLabels={variantLabels}
                unitCodes={unitCodes}
              />

              <TwoClocksPanel order={selectedSo} />

              {/* Lifecycle Controls: Submit / Review / Revise */}
              <div className="s2-split-grid">
                {(selectedSo.status === 'draft' || selectedSo.status === 'returned_for_revision') && (
                  <div className="s2-panel form-stack">
                    <h3 className="s2-panel-title">Submit Sales Order for Review</h3>
                    <input
                      className="form-control"
                      placeholder="Submission notes (optional)"
                      value={submitNotes}
                      onChange={(e) => setSubmitNotes(e.target.value)}
                    />
                    <button
                      type="button"
                      className="btn-batcave-primary p02-compact-btn"
                      disabled={busy || Boolean(submitSoBlock)}
                      title={submitSoBlock ?? undefined}
                      onClick={() =>
                        void runSoMutation(
                          'submitSalesOrder',
                          () =>
                            submitSalesOrder(chapterId, selectedSo.id, {
                              expected_version: selectedSo.version,
                              expected_material_version: selectedSo.material_version,
                              notes: toNullableTrimmed(submitNotes),
                            }),
                          'Sales order submitted for review.',
                        )
                      }
                    >
                      Submit Sales Order
                    </button>
                  </div>
                )}

                {selectedSo.status === 'pending_review' && (
                  <div className="s2-panel form-stack">
                    <h3 className="s2-panel-title">Sales Order Review</h3>
                    {selectedSo.prepared_by.user_id === userId && (
                      <div className="s2-inline-alert is-warning">
                        Independent review required: because you prepared this sales order, another officer must approve or return it.
                      </div>
                    )}
                    <div className="s2-grid-2">
                      <select
                        className="form-control"
                        value={reviewDecision}
                        onChange={(e) => setReviewDecision(e.target.value as 'approve' | 'return')}
                      >
                        <option value="approve">Approve</option>
                        <option value="return">Return for Revision</option>
                      </select>
                      <input
                        className="form-control"
                        placeholder="Review reason"
                        value={reviewReason}
                        onChange={(e) => setReviewReason(e.target.value)}
                      />
                    </div>
                    <button
                      type="button"
                      className="btn-batcave-primary"
                      disabled={
                        busy ||
                        Boolean(reviewSoBlock) ||
                        selectedSo.prepared_by.user_id === userId
                      }
                      title={reviewSoBlock ?? undefined}
                      onClick={() => {
                        if (reviewDecision === 'return' && !toNullableTrimmed(reviewReason)) {
                          setError(new Error('Provide a review reason when returning a Sales Order.'));
                          return;
                        }
                        void runSoMutation(
                          'reviewSalesOrder',
                          () =>
                            reviewSalesOrder(chapterId, selectedSo.id, {
                              expected_version: selectedSo.version,
                              expected_material_version: selectedSo.material_version,
                              decision: reviewDecision,
                              reason: toNullableTrimmed(reviewReason),
                            }),
                          `Sales order review (${reviewDecision}) committed.`,
                        );
                      }}
                    >
                      Commit Review Decision
                    </button>
                  </div>
                )}

                {selectedSo.status === 'approved' && (
                  <div className="s2-panel form-stack">
                    <h3 className="s2-panel-title">Revise Approved Order Before Delivery</h3>
                    <input
                      className="form-control"
                      placeholder="Revision reason (optional)"
                      value={reviseReason}
                      onChange={(e) => setReviseReason(e.target.value)}
                    />
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      disabled={busy || Boolean(reviseSoBlock)}
                      title={reviseSoBlock ?? undefined}
                      onClick={() =>
                        void runSoMutation(
                          'reviseSalesOrder',
                          () =>
                            reviseSalesOrder(chapterId, selectedSo.id, {
                              expected_version: selectedSo.version,
                              expected_material_version: selectedSo.material_version,
                              reason: toNullableTrimmed(reviseReason),
                            }),
                          'Sales order reopened as a draft for editing.',
                        )
                      }
                    >
                      Reopen for Revision
                    </button>
                  </div>
                )}
              </div>

              {/* Stock Reservation & Buyer Acceptance */}
              {selectedSo.status === 'approved' && (
                <div className="s2-split-grid">
                  <div className="s2-panel form-stack">
                    <h3 className="s2-panel-title">Reserve Stockroom Inventory</h3>
                    <select
                      className="form-control"
                      value={reserveMode}
                      onChange={(e) =>
                        setReserveMode(e.target.value as 'deterministic' | 'targeted')
                      }
                    >
                      <option value="deterministic">Automatic (Oldest &amp; Expiring First)</option>
                      <option value="targeted">Choose Specific Stock Batches</option>
                    </select>
                    {reserveMode === 'targeted' &&
                      selectedSo.lines.map((line) => (
                        <SearchableRecordPicker
                          key={line.id}
                          id={`s3-lot-target-${line.id}`}
                          label={`Preferred Lot for L${line.line_number}`}
                          valueId={preferredLotsByLine[line.id]?.[0] ?? ''}
                          options={candidates.lotOptions.filter(
                            (opt) => opt.meta.variant_id === line.variant_id,
                          )}
                          onSelect={(opt) =>
                            setPreferredLotsByLine((prev) => ({
                              ...prev,
                              [line.id]: opt ? [opt.id] : [],
                            }))
                          }
                          placeholder="Pick usable stockroom lot..."
                          emptyMessage="No matching stockroom lots."
                        />
                      ))}
                    <button
                      type="button"
                      className="btn-batcave-primary"
                      disabled={busy || Boolean(reserveSoBlock)}
                      title={reserveSoBlock ?? undefined}
                      onClick={() => {
                        const targets: ReserveSalesOrderStockRequest['targets'] =
                          reserveMode === 'targeted'
                            ? selectedSo.lines.map((l) => ({
                                so_line_id: l.id,
                                preferred_lot_ids: preferredLotsByLine[l.id] ?? [],
                              }))
                            : [];
                        void runSoMutation(
                          'reserveSalesOrderStock',
                          () =>
                            reserveSalesOrderStock(chapterId, selectedSo.id, {
                              expected_version: selectedSo.version,
                              expected_material_version: selectedSo.material_version,
                              mode: reserveMode,
                              targets,
                            }),
                          'Stockroom split reservation executed.',
                        );
                      }}
                    >
                      Reserve &amp; Split Shortage
                    </button>
                  </div>

                  <div className="s2-panel form-stack">
                    <h3 className="s2-panel-title">Record Buyer Acceptance / Split Decision</h3>
                    <div className="s2-grid-3">
                      <select
                        className="form-control"
                        value={accDecision}
                        onChange={(e) => {
                          const nextDec = e.target.value as SoAcceptanceDecision;
                          setAccDecision(nextDec);
                          const map: Record<string, SoLineAcceptanceDecision> = {};
                          for (const l of selectedSo.lines) {
                            map[l.id] = buildDefaultLineDecision(l, nextDec);
                          }
                          setAccLineSplits(map);
                        }}
                      >
                        <option value="full">Full Acceptance</option>
                        <option value="partial">Partial (Avail Only)</option>
                        <option value="backorder">Backorder</option>
                        <option value="decline">Decline</option>
                      </select>
                      <select
                        className="form-control"
                        value={accChannel}
                        onChange={(e) => setAccChannel(e.target.value as SoCommunicationChannel)}
                      >
                        <option value="in_person">In Person</option>
                        <option value="phone">Phone</option>
                        <option value="sms">SMS</option>
                        <option value="email">Email</option>
                        <option value="chat">Chat</option>
                      </select>
                      <input
                        type="datetime-local"
                        className="form-control"
                        value={accAtLocal}
                        onChange={(e) => setAccAtLocal(e.target.value)}
                      />
                    </div>
                    {selectedSo.lines.map((line) => {
                      const split =
                        accLineSplits[line.id] ?? buildDefaultLineDecision(line, accDecision);
                      return (
                        <div key={line.id} className="s2-grid-3">
                          <input
                            className="form-control"
                            aria-label={`L${line.line_number} accepted available`}
                            value={split.accepted_available_quantity}
                            onChange={(e) =>
                              setAccLineSplits((prev) => ({
                                ...prev,
                                [line.id]: { ...split, accepted_available_quantity: e.target.value },
                              }))
                            }
                            placeholder="Avail qty"
                          />
                          <input
                            className="form-control"
                            aria-label={`L${line.line_number} accepted backorder`}
                            value={split.accepted_backorder_quantity}
                            onChange={(e) =>
                              setAccLineSplits((prev) => ({
                                ...prev,
                                [line.id]: { ...split, accepted_backorder_quantity: e.target.value },
                              }))
                            }
                            placeholder="Backorder qty"
                          />
                          <input
                            className="form-control"
                            aria-label={`L${line.line_number} declined`}
                            value={split.declined_quantity}
                            onChange={(e) =>
                              setAccLineSplits((prev) => ({
                                ...prev,
                                [line.id]: { ...split, declined_quantity: e.target.value },
                              }))
                            }
                            placeholder="Declined qty"
                          />
                        </div>
                      );
                    })}
                    <Stage2EvidenceUploader
                      chapterId={chapterId}
                      purpose="so_buyer_acceptance_evidence"
                      recordId={selectedSo.id}
                      recordLabel={selectedSo.so_reference ?? selectedSo.id}
                      selectedBinding={accEvidence}
                      onSelectBinding={setAccEvidence}
                      reloadToken={evidenceSignal}
                      fetchCandidates={
                        (selectedSo.status === 'approved' ||
                          selectedSo.status === 'partially_fulfilled') &&
                        selectedSo.lines.some(
                          (l) =>
                            ![
                              'reserved_paid_protected',
                              'backorder_funded',
                              'backorder_replenished_protected',
                              'fulfilled',
                              'canceled',
                            ].includes(l.demand_state),
                        )
                      }
                      helperText="Optional buyer acceptance confirmation scan (if uploaded)."
                    />
                    <input
                      className="form-control"
                      placeholder="Acceptance notes"
                      value={accNotes}
                      onChange={(e) => setAccNotes(e.target.value)}
                    />
                    <button
                      type="button"
                      className="btn-batcave-primary"
                      disabled={busy || Boolean(acceptSoBlock)}
                      title={acceptSoBlock ?? undefined}
                      onClick={() => void handleRecordAcceptance()}
                    >
                      Record Buyer Acceptance
                    </button>
                  </div>
                </div>
              )}

              {/* Communications & Cancellation */}
              <div className="s2-split-grid">
                <div className="s2-panel form-stack">
                  <h3 className="s2-panel-title">Buyer Communications &amp; Expiry Follow-Up</h3>
                  <div className="s2-grid-3">
                    <select
                      className="form-control"
                      value={commPurpose}
                      onChange={(e) => setCommPurpose(e.target.value as SoCommunicationPurpose)}
                    >
                      <option value="general_followup">General Follow-Up</option>
                      <option value="shortage_lead_time_notice">Shortage Lead-Time Notice</option>
                      <option value="payment_hold_notice">Payment Hold Notice</option>
                      <option value="reservation_expiry_notice">
                        Reservation Expiry Notice (Clears Alert)
                      </option>
                      <option value="overdue_pickup_followup">Overdue Pickup Follow-Up</option>
                    </select>
                    <select
                      className="form-control"
                      value={commChannel}
                      onChange={(e) => setCommChannel(e.target.value as SoCommunicationChannel)}
                    >
                      <option value="phone">Phone</option>
                      <option value="sms">SMS</option>
                      <option value="email">Email</option>
                      <option value="chat">Chat</option>
                      <option value="in_person">In Person</option>
                    </select>
                    <select
                      className="form-control"
                      value={commOutcome}
                      onChange={(e) => setCommOutcome(e.target.value as SoCommunicationOutcome)}
                    >
                      <option value="reached_confirmed">Reached &amp; Confirmed</option>
                      <option value="reached_pending_decision">Reached (Pending)</option>
                      <option value="unreachable_no_answer">Unreachable / No Answer</option>
                      <option value="message_sent">Message Sent</option>
                    </select>
                  </div>
                  <div className="s2-grid-2">
                    <input
                      type="datetime-local"
                      className="form-control"
                      value={commAtLocal}
                      onChange={(e) => setCommAtLocal(e.target.value)}
                    />
                    <input
                      type="datetime-local"
                      className="form-control"
                      aria-label="Next follow up"
                      value={commNextLocal}
                      onChange={(e) => setCommNextLocal(e.target.value)}
                    />
                  </div>
                  <textarea
                    className="form-control"
                    rows={2}
                    placeholder="Summary of buyer outreach..."
                    value={commSummary}
                    onChange={(e) => setCommSummary(e.target.value)}
                  />
                  <button
                    type="button"
                    className="btn-batcave-primary"
                    disabled={busy || Boolean(commSoBlock)}
                    title={commSoBlock ?? undefined}
                    onClick={() => void handleRecordCommunication()}
                  >
                    Log Buyer Communication
                  </button>
                  {comms.length > 0 && (
                    <ul className="s2-compact-list">
                      {comms.slice(0, 5).map((c) => (
                        <li key={c.id}>
                          <strong>{formatManilaTime(c.communicated_at)}</strong> · {c.purpose} (
                          {c.outcome}): {c.summary}
                        </li>
                      ))}
                    </ul>
                  )}
                </div>

                {selectedSo.status !== 'canceled' && selectedSo.status !== 'closed' && (
                  <div className="s2-panel form-stack">
                    <h3 className="s2-panel-title">Cancel Sales Order or Specific Lines</h3>
                    <div className="s2-muted-sm">
                      Leave line checkboxes unchecked to cancel all remaining items. Any unused verified payment credit is automatically queued for refund or credit resolution.
                    </div>
                    <div className="s2-check-list">
                      {selectedSo.lines
                        .filter((l) => l.demand_state !== 'canceled' && l.demand_state !== 'fulfilled')
                        .map((l) => (
                          <label key={l.id} className="s2-check-item">
                            <input
                              type="checkbox"
                              checked={cancelPartialIds.includes(l.id)}
                              onChange={(e) =>
                                setCancelPartialIds((prev) =>
                                  e.target.checked
                                    ? [...prev, l.id]
                                    : prev.filter((id) => id !== l.id),
                                )
                              }
                            />
                            <span>
                              L{l.line_number}: {l.ordered_quantity} ({l.demand_state})
                            </span>
                          </label>
                        ))}
                    </div>
                    <input
                      className="form-control"
                      placeholder="Mandatory cancellation reason *"
                      value={cancelReason}
                      onChange={(e) => setCancelReason(e.target.value)}
                    />
                    <button
                      type="button"
                      className="btn-batcave-danger"
                      disabled={
                        busy || Boolean(cancelSoBlock) || !toNullableTrimmed(cancelReason)
                      }
                      title={cancelSoBlock ?? undefined}
                      onClick={() =>
                        void runSoMutation(
                          'cancelSalesOrder',
                          () =>
                            cancelSalesOrder(chapterId, selectedSo.id, {
                              expected_version: selectedSo.version,
                              expected_material_version: selectedSo.material_version,
                              reason: cancelReason.trim(),
                              cancel_line_ids:
                                cancelPartialIds.length > 0 ? cancelPartialIds : null,
                            }),
                          'Sales order cancellation committed.',
                        )
                      }
                    >
                      {cancelPartialIds.length > 0
                        ? `Cancel ${cancelPartialIds.length} Selected Line(s)`
                        : 'Cancel Live Sales Order'}
                    </button>
                  </div>
                )}
              </div>

              <Stage2AuditPanels
                recordId={selectedSo.id}
                title={selectedSo.so_reference ?? selectedSo.id}
                recordVersion={selectedSo.version}
                history={auditHistory}
                related={auditRelated}
                onRefreshAudit={() => loadSelectedSoDetail(selectedSo.id)}
                onLoadVersion={(ver) => readSalesOrderVersion(chapterId, selectedSo.id, ver)}
                onLoadPrintHtml={() => printSalesOrder(chapterId, selectedSo.id)}
                onOpenRelated={(kind, id) => {
                  if (
                    (kind === 'sales_invoice' ||
                      kind === 'payment' ||
                      kind === 'official_receipt') &&
                    canEnterWorkflowTab(chapterAccess, 'sales_finance_clocks', chapterId) === 'allowed'
                  ) {
                    onNavigateTab?.('sales_finance_clocks', {
                      soId: selectedSo.id,
                      paymentId: kind === 'payment' ? id : undefined,
                    });
                  } else if (
                    kind === 'customer_release' &&
                    canEnterWorkflowTab(chapterAccess, 'sales_customer_releases', chapterId) === 'allowed'
                  ) {
                    onNavigateTab?.('sales_customer_releases', { soId: selectedSo.id });
                  }
                }}
                recoveryOperations={[
                  { value: 'createSalesOrder', label: 'Create Sales Order' },
                  { value: 'replaceSalesOrder', label: 'Update Sales Order' },
                  { value: 'submitSalesOrder', label: 'Submit Sales Order' },
                  { value: 'reviewSalesOrder', label: 'Review Sales Order' },
                  { value: 'reserveSalesOrderStock', label: 'Reserve Sales Order Stock' },
                  { value: 'recordSalesOrderAcceptance', label: 'Record Buyer Acceptance' },
                  { value: 'recordSalesOrderCommunication', label: 'Record Buyer Follow-up' },
                  { value: 'cancelSalesOrder', label: 'Cancel Sales Order' },
                ]}
                onLookupByActionKey={(op, key) =>
                  findSalesOperationByKey(chapterId, op as SalesOperationName, key)
                }
                onLookupByOperationId={(opId) => readSalesOperation(chapterId, opId)}
                recentOperationHint={lastOpHint}
              />
            </section>
          )}
        </>
      )}
      </div>
    </main>
  );
}
