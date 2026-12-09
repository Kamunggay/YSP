import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  actionBlockReason,
  actionBlockReasonWithContext,
  eitherActionBlockReason,
  isActionPermitted,
  isActionPermittedWithContext,
} from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import { filterPermittedTabs, resolveActivePermittedTab } from '../routing/tabAccess.ts';
import { formatManilaTime, newActionKey } from '../api/client.ts';
import {
  listAllStage2Pages,
  listPurchaseOrders,
  listReceivingReports,
  listRepfs,
  localDateTimeToUtcInstant,
  nowUtcInstant,
  openSandboxedPrintableHtml,
  utcInstantToLocalDateTimeInput,
} from '../api/stage2Client.ts';
import type {
  PurchaseOrder,
  ReceivingReport,
  Repf,
  Stage2EvidenceByteBinding,
} from '../api/stage2Types.ts';
import { listAllSalesOrders } from '../api/stage3Client.ts';
import type { PaymentChannel, SalesOrder } from '../api/stage3Types.ts';
import {
  approveAdj,
  approveFinancialResolution,
  cancelAdj,
  cancelBoothReturn,
  closeBooth,
  collectUnequalExchangePayment,
  computeBoothCashReconciliationSummary,
  computeCanonicalSnapshotSha256,
  createAdj,
  createFinancialResolution,
  createSupplierFollowup,
  extractStage4Conflict,
  listAdjHistory,
  listAdjRelatedRecords,
  listAllAdjs,
  listAllBooths,
  listAllStage4Officers,
  listBoothCheckouts,
  listBoothCounts,
  listBoothRemittances,
  listBoothReturns,
  listAllStage4Pages,
  listClaimSourceCandidates,
  listFinancialObligationCandidates,
  listFinancialResolutionHistory,
  listFinancialResolutionRelatedRecords,
  listFinancialResolutions,
  listStage4Ipcs,
  listStage4OpeningRms,
  listStage4PaymentAccountCandidates,
  listStage4StockLots,
  listSupplierFollowupHistory,
  listSupplierFollowups,
  matchAdjReplacementAcknowledgment,
  matchBoothReturnAcknowledgment,
  postAdj,
  postAdjReplacementHandover,
  postBoothReturn,
  prepareAdjReplacementHandover,
  prepareBoothReturn,
  printAdj,
  printBoothReturn,
  printFinancialResolution,
  readAdj,
  readBooth,
  readStage4ControlReport,
  readStage4StockLot,
  readStage4StockLotEligibility,
  recordAdjInspection,
  recordAdjQuarantineDisposition,
  recordAdjRecount,
  recordBoothClosingCount,
  recordBoothCloseoutReview,
  recordBoothRemittance,
  recordSupplierFollowupContact,
  rejectAdj,
  rejectFinancialResolution,
  replaceAdj,
  resolveSupplierFollowup,
  returnAdjForRevision,
  reviseAdj,
  submitAdj,
  executeFinancialResolution,
} from '../api/stage4Client.ts';
import type {
  Adj,
  AdjApprovalSlot,
  AdjClaimKind,
  AdjClaimSourceCandidate,
  AdjHistoryEntry,
  AdjKind,
  AdjRelatedRecord,
  AdjStatus,
  Booth,
  BoothCashReconciliationSummary,
  BoothCheckout,
  BoothClosureBlocker,
  BoothCount,
  BoothRemittance,
  BoothReturn,
  ControlReportStage4Response,
  FinancialResolution,
  FinancialResolutionHistoryEntry,
  FinancialResolutionMode,
  FinancialResolutionObligationCandidate,
  FinancialResolutionRelatedRecord,
  FinancialResolutionSourceKind,
  OfficerCandidate,
  QuarantineDispositionKind,
  Stage4ConflictPayload,
  Stage4IpcSummary,
  Stage4OpeningRmSummary,
  Stage4StockLotEligibility,
  Stage4StockLotSummary,
  SupplierFollowup,
  SupplierFollowupDisposition,
  SupplierFollowupHistoryEntry,
  SupplierFollowupKind,
} from '../api/stage4Types.ts';
import type { ChapterAccessSnapshot, ChapterContext, WorkspaceTab } from '../api/types.ts';
import { useStage2Candidates } from '../api/useStage2Candidates.ts';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { WorkspaceHeaderCard } from '../components/WorkspaceHeaderCard.tsx';
import { Stage2EvidenceUploader } from '../components/Stage2EvidenceUploader.tsx';
import { SearchableRecordPicker } from '../components/Stage2RecordPicker.tsx';
import { CustomerDrSignaturePad } from '../components/Stage3SharedComponents.tsx';
import {
  BoothClosureBlockersCard,
  Gov06ApprovalRouteCard,
  Stage4ConflictAlert,
  Stage4OperationRecoveryPanel,
  Stage4RealtimeStatusBanner,
  isStage4WriteHeld,
  stage4WriteHoldReason,
} from '../components/Stage4SharedComponents.tsx';
import type { RealtimeStatus } from '../realtime/reverbClient.ts';
import {
  BTH06_RECONCILIATION_METRICS,
  buildLotPickerOptions,
  buildPrepareBoothReturnPayload,
  buildSegmentPickerOptions,
  deriveInitialClaimLineDrafts,
  deriveInitialInspectionDrafts,
  deriveInitialRecountDrafts,
  deriveReplacementAllocationDrafts,
  deriveReturnAllocationsFromCount,
  deriveVarianceDraftsFromBoothCount,
  deriveVarianceDraftsFromIpc,
  pickDefaultApprovalSlot,
  pickEffectiveApprovalSlot,
  resolveClosureBlockerTarget,
  type ClaimLineDraft,
  type InspectionLineDraft,
  type ReplacementAllocationDraft,
  type VarianceLineDraft,
} from './stage4CloseoutHelpers.ts';

interface BoothCloseoutAdjWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  evidenceSignal?: number;
  realtimeStatus?: RealtimeStatus;
  chapterAccess: ChapterAccessSnapshot | null;
  chapterContext?: ChapterContext | null;
  initialSection?: 'closeout' | 'adj' | 'finance' | 'supplier';
  initialBoothId?: string | null;
  initialAdjId?: string | null;
  initialResolutionId?: string | null;
  initialFollowupId?: string | null;
  onResyncRealtime?: () => void;
  onNavigateTab?: (
    tab: WorkspaceTab,
    opts?: {
      boothId?: string;
      soId?: string;
      posSection?: 'pos' | 'manual_or' | 'sales';
      boothSection?: 'setup' | 'checkout' | 'float' | 'history';
    },
  ) => void;
  onBackToDashboard: () => void;
}

function isClaimAdj(adj: Adj): adj is Extract<Adj, { adj_kind: AdjClaimKind }> {
  return (
    adj.adj_kind === 'claim_return_refund' ||
    adj.adj_kind === 'claim_even_exchange' ||
    adj.adj_kind === 'claim_defective_replacement' ||
    adj.adj_kind === 'claim_unequal_exchange'
  );
}

export function BoothCloseoutAdjWorkspace({
  userId,
  chapterId,
  refreshSignal,
  domainSignal = 0,
  evidenceSignal = 0,
  realtimeStatus = 'connected',
  chapterAccess,
  chapterContext = null,
  initialSection = 'closeout',
  initialBoothId = null,
  initialAdjId = null,
  initialResolutionId = null,
  initialFollowupId = null,
  onResyncRealtime,
  onNavigateTab,
  onBackToDashboard,
}: BoothCloseoutAdjWorkspaceProps) {
  const canAckReturn = isActionPermitted(chapterAccess, 'booth_returns.acknowledge');
  const canPostReturn = isActionPermitted(chapterAccess, 'booth_returns.post');
  const canPrepareReturn = isActionPermitted(chapterAccess, 'booth_returns.prepare');
  const canManageRemit = isActionPermitted(chapterAccess, 'booth_remittances.manage');
  const canVerifyRemitIndep = isActionPermitted(chapterAccess, 'booth_remittances.independent_verify');
  const canRecordRemit = canManageRemit || canVerifyRemitIndep;
  const remitBlockReason = eitherActionBlockReason(
    chapterAccess,
    'booth_remittances.manage',
    'booth_remittances.independent_verify',
  ) ?? undefined;
  const canManageAdj = isActionPermitted(chapterAccess, 'adjs.manage');
  const canInspectAdj = isActionPermitted(chapterAccess, 'adjs.inspect');
  const canRecountAdj = isActionPermitted(chapterAccess, 'adjs.recount');
  const canApproveAdj = isActionPermitted(chapterAccess, 'adjs.approve');
  const canPostAdj = isActionPermitted(chapterAccess, 'adjs.post');
  const canHandoverAdj = isActionPermitted(chapterAccess, 'adjs.handover');
  const canDisposeQuarantine = isActionPermitted(chapterAccess, 'adjs.dispose_quarantine');
  const canManageFin = isActionPermitted(chapterAccess, 'financial_resolutions.manage');
  const canApproveFin = isActionPermitted(chapterAccess, 'financial_resolutions.approve');
  const canExecuteFin = isActionPermitted(chapterAccess, 'financial_resolutions.execute');
  const canManageSup = isActionPermittedWithContext(chapterAccess, chapterContext, 'supplier_followups.manage');
  const canResolveSup = isActionPermittedWithContext(chapterAccess, chapterContext, 'supplier_followups.resolve');

  const candidates = useStage2Candidates(chapterId, refreshSignal, chapterAccess);
  const [section, setSection] = useState<'closeout' | 'adj' | 'finance' | 'supplier'>(initialSection);
  const [searchQuery, setSearchQuery] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [conflict, setConflict] = useState<Stage4ConflictPayload<unknown> | null>(null);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const [replayed, setReplayed] = useState(false);
  const [printHtmlPreview, setPrintHtmlPreview] = useState<string | null>(null);
  const [lastKey, setLastKey] = useState<string | null>(null);

  // Closeout state
  const [booths, setBooths] = useState<Booth[]>([]);
  const [selectedBoothId, setSelectedBoothId] = useState(initialBoothId ?? '');
  const [selectedBooth, setSelectedBooth] = useState<Booth | null>(null);
  const [counts, setCounts] = useState<BoothCount[]>([]);
  const [returnsList, setReturnsList] = useState<BoothReturn[]>([]);
  const [remittances, setRemittances] = useState<BoothRemittance[]>([]);
  const [remittanceSummary, setRemittanceSummary] = useState<BoothCashReconciliationSummary | null>(null);
  const [closureBlockers, setClosureBlockers] = useState<BoothClosureBlocker[]>([]);
  const [closeoutReviewSignedBoothIds, setCloseoutReviewSignedBoothIds] = useState<
    Record<string, boolean>
  >({});

  const permittedSections = useMemo(
    () =>
      filterPermittedTabs(
        [
          { id: 'closeout' as const, label: 'Closeout', requiredActions: ['booths.read'] },
          { id: 'adj' as const, label: 'Adjustments', requiredActions: ['adjs.read'] },
          { id: 'finance' as const, label: 'Refunds', requiredActions: ['financial_resolutions.read'] },
          { id: 'supplier' as const, label: 'Suppliers', requiredActions: ['supplier_followups.read'] },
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

  const [countAtLocal, setCountAtLocal] = useState(() => utcInstantToLocalDateTimeInput(nowUtcInstant()));
  const [countVariantId, setCountVariantId] = useState('');
  const [countUsable, setCountUsable] = useState('70');
  const [countDamaged, setCountDamaged] = useState('0');
  const [countUnexplained, setCountUnexplained] = useState('0');
  const [countCondition, setCountCondition] = useState('Verified closing count');
  const [countEvidence, setCountEvidence] = useState<Stage2EvidenceByteBinding | null>(null);

  const [selectedCountId, setSelectedCountId] = useState('');
  const [officers, setOfficers] = useState<OfficerCandidate[]>([]);
  const [returnReceiverId, setReturnReceiverId] = useState(userId);
  const [returnQuantities, setReturnQuantities] = useState<Record<string, string>>({});
  const [returnStockBoothId, setReturnStockBoothId] = useState('');
  const [returnStockLoading, setReturnStockLoading] = useState(false);
  const [returnLots, setReturnLots] = useState<Stage4StockLotSummary[]>([]);
  const [returnEligibility, setReturnEligibility] = useState<Record<string, Stage4StockLotEligibility>>({});
  const [returnCancelReason, setReturnCancelReason] = useState('');
  const [selectedReturnId, setSelectedReturnId] = useState('');
  const [returnAckMode, setReturnAckMode] = useState<'canvas_signature' | 'signed_paper_scan'>('canvas_signature');
  const [returnAckBinding, setReturnAckBinding] = useState<Stage2EvidenceByteBinding | null>(null);

  const [remitChannel, setRemitChannel] = useState<PaymentChannel>('cash');
  const [remitAmountPhp, setRemitAmountPhp] = useState('0.00');
  const [remitRef, setRemitRef] = useState('');
  const [remitAtLocal, setRemitAtLocal] = useState(() => utcInstantToLocalDateTimeInput(nowUtcInstant()));
  const [remitEvidence, setRemitEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [actualCountedCashPhp, setActualCountedCashPhp] = useState('3000.00');

  // Shared Stage 2/3/4 lookup caches for picker-only UI (zero raw internal ID inputs)
  const [boothCheckouts, setBoothCheckouts] = useState<BoothCheckout[]>([]);
  const [stockLots, setStockLots] = useState<Stage4StockLotSummary[]>([]);
  const [lotDetailsById, setLotDetailsById] = useState<Record<string, Stage4StockLotSummary>>({});
  const [lotEligibilityById, setLotEligibilityById] = useState<Record<string, Stage4StockLotEligibility>>({});
  const [ipcs, setIpcs] = useState<Stage4IpcSummary[]>([]);
  const [openingRms, setOpeningRms] = useState<Stage4OpeningRmSummary[]>([]);
  const [controlReport, setControlReport] = useState<ControlReportStage4Response | null>(null);
  const [salesOrders, setSalesOrders] = useState<SalesOrder[]>([]);
  const [purchaseOrders, setPurchaseOrders] = useState<PurchaseOrder[]>([]);
  const [repfs, setRepfs] = useState<Repf[]>([]);
  const [receivingReports, setReceivingReports] = useState<ReceivingReport[]>([]);

  // ADJ state
  const [adjs, setAdjs] = useState<Adj[]>([]);
  const [selectedAdjId, setSelectedAdjId] = useState(initialAdjId ?? '');
  const [selectedAdj, setSelectedAdj] = useState<Adj | null>(null);
  const [editingAdjId, setEditingAdjId] = useState<string | null>(null);
  const [editingAdjVersion, setEditingAdjVersion] = useState<number | null>(null);
  const [adjStatusFilter, setAdjStatusFilter] = useState<AdjStatus | ''>('');
  const [claimSources, setClaimSources] = useState<AdjClaimSourceCandidate[]>([]);
  const [selectedSourceKey, setSelectedSourceKey] = useState('');
  const [adjKind, setAdjKind] = useState<AdjKind>('claim_even_exchange');
  const [adjReason, setAdjReason] = useState('');
  const [claimLineDrafts, setClaimLineDrafts] = useState<Record<string, ClaimLineDraft>>({});
  const [claimEvidence, setClaimEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [varianceBoothId, setVarianceBoothId] = useState(initialBoothId ?? '');
  const [varianceBoothCounts, setVarianceBoothCounts] = useState<BoothCount[]>([]);
  const [varianceClosingCountId, setVarianceClosingCountId] = useState('');
  const [varianceCountKind, setVarianceCountKind] = useState<'routine_count' | 'later_found_after_opening_ipc'>('routine_count');
  const [varianceCountRecordId, setVarianceCountRecordId] = useState('');
  const [varianceOpeningIpcId, setVarianceOpeningIpcId] = useState('');
  const [varianceLineDrafts, setVarianceLineDrafts] = useState<VarianceLineDraft[]>([]);
  const [inspDrafts, setInspDrafts] = useState<Record<string, InspectionLineDraft>>({});
  const [inspEvidence, setInspEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [recountDrafts, setRecountDrafts] = useState<Record<string, string>>({});
  const [recountEvidence, setRecountEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [approvalSlot, setApprovalSlot] = useState<AdjApprovalSlot>('ordinary_claim');
  const [approvalReason, setApprovalReason] = useState('');
  const [replRecipientId, setReplRecipientId] = useState(userId);
  const [replAllocations, setReplAllocations] = useState<Record<string, ReplacementAllocationDraft>>({});
  const [replAckMode, setReplAckMode] = useState<'canvas_signature' | 'signed_paper_scan'>('canvas_signature');
  const [replAckBinding, setReplAckBinding] = useState<Stage2EvidenceByteBinding | null>(null);
  const [quarantineLotId, setQuarantineLotId] = useState('');
  const [quarantineQty, setQuarantineQty] = useState('1');
  const [quarantineDisp, setQuarantineDisp] = useState<QuarantineDispositionKind>('returned_to_supplier');
  const [quarantineReason, setQuarantineReason] = useState('');
  const [quarantineEvidence, setQuarantineEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [adjHistory, setAdjHistory] = useState<AdjHistoryEntry[]>([]);
  const [adjRelated, setAdjRelated] = useState<AdjRelatedRecord[]>([]);
  const [finHistory, setFinHistory] = useState<FinancialResolutionHistoryEntry[]>([]);
  const [finRelated, setFinRelated] = useState<FinancialResolutionRelatedRecord[]>([]);
  const [supHistory, setSupHistory] = useState<SupplierFollowupHistoryEntry[]>([]);

  const returnPanelRef = useRef<HTMLDivElement | null>(null);
  const remittancePanelRef = useRef<HTMLDivElement | null>(null);
  const closeoutReviewPanelRef = useRef<HTMLDivElement | null>(null);

  const writeHeld = isStage4WriteHeld(realtimeStatus);
  const writeHoldReason = stage4WriteHoldReason(realtimeStatus);

  // Finance Resolutions state
  const [resolutions, setResolutions] = useState<FinancialResolution[]>([]);
  const [selectedResolutionId, setSelectedResolutionId] = useState(initialResolutionId ?? '');
  const [obligations, setObligations] = useState<FinancialResolutionObligationCandidate[]>([]);
  const [finSourceKind, setFinSourceKind] = useState<FinancialResolutionSourceKind>('adj');
  const [finAdjId, setFinAdjId] = useState('');
  const [finObligationId, setFinObligationId] = useState('');
  const [finMode, setFinMode] = useState<FinancialResolutionMode>('refund_disbursement');
  const [finAmountPhp, setFinAmountPhp] = useState('500.00');
  const [finReason, setFinReason] = useState('');
  const [execDisbSource, setExecDisbSource] = useState<'chapter_treasury' | 'booth_cash'>('booth_cash');
  const [execChannel, setExecChannel] = useState<PaymentChannel>('cash');
  const [execBoothId, setExecBoothId] = useState('');
  const [execTargetSoId, setExecTargetSoId] = useState('');
  const [execProof, setExecProof] = useState<Stage2EvidenceByteBinding | null>(null);
  const [gcashAccounts, setGcashAccounts] = useState<Array<{ payment_account_id: string; label: string; account_code: string }>>([]);
  const [extraPayChannel, setExtraPayChannel] = useState<PaymentChannel>('cash');
  const [extraPayAcctId, setExtraPayAcctId] = useState('');
  const [extraPayRef, setExtraPayRef] = useState('');

  // Supplier follow-ups state
  const [followups, setFollowups] = useState<SupplierFollowup[]>([]);
  const [selectedFollowupId, setSelectedFollowupId] = useState(initialFollowupId ?? '');
  const [supKind, setSupKind] = useState<SupplierFollowupKind>('defective_return_claim');
  const [supAdjId, setSupAdjId] = useState('');
  const [supLotId, setSupLotId] = useState('');
  const [supObligationId, setSupObligationId] = useState('');
  const [supRepfId, setSupRepfId] = useState('');
  const [supPoId, setSupPoId] = useState('');
  const [supReason, setSupReason] = useState('');
  const [supContactStatus, setSupContactStatus] = useState<'supplier_contacted' | 'under_review'>('supplier_contacted');
  const [supContactNotes, setSupContactNotes] = useState('');
  const [supDisposition, setSupDisposition] = useState<SupplierFollowupDisposition>('po_canceled');
  const [supRmId, setSupRmId] = useState('');
  const [supResolveReason, setSupResolveReason] = useState('');
  const [supEvidence, setSupEvidence] = useState<Stage2EvidenceByteBinding | null>(null);

  const attemptedLotFetchRef = useRef<Set<string>>(new Set());
  useEffect(() => {
    attemptedLotFetchRef.current.clear();
  }, [chapterId, refreshSignal]);

  const ensureLotInspectDetails = useCallback(
    async (lotId: string, intendedUse: 'sale' | 'booth_custody') => {
      if (!chapterId || !lotId || !isActionPermitted(chapterAccess, 'stock.read')) {
        return;
      }
      const cacheKey = `${lotId}:${intendedUse}`;
      if (attemptedLotFetchRef.current.has(cacheKey)) {
        return;
      }
      attemptedLotFetchRef.current.add(cacheKey);
      const [detail, eligibility] = await Promise.all([
        lotDetailsById[lotId]
          ? Promise.resolve(lotDetailsById[lotId])
          : readStage4StockLot(chapterId, lotId).catch(() => null),
        lotEligibilityById[lotId]
          ? Promise.resolve(lotEligibilityById[lotId])
          : readStage4StockLotEligibility(chapterId, lotId, { intended_use: intendedUse }).catch(() => null),
      ]);
      if (detail) {
        setLotDetailsById((prev) => ({ ...prev, [lotId]: detail }));
      }
      if (eligibility) {
        setLotEligibilityById((prev) => ({ ...prev, [lotId]: eligibility }));
      }
    },
    [chapterAccess, chapterId, lotDetailsById, lotEligibilityById],
  );

  const loadGenRef = useRef(0);
  const boothLoadGenRef = useRef(0);
  const selectedBoothIdRef = useRef(selectedBoothId);
  selectedBoothIdRef.current = selectedBoothId;
  const boothsRef = useRef(booths);
  boothsRef.current = booths;
  const stockLotsRef = useRef(stockLots);
  stockLotsRef.current = stockLots;

  const loadSelectedBoothDetail = useCallback(
    async (
      activeBoothId: string,
      lotRowsOverride?: Stage4StockLotSummary[],
      boothRowsOverride?: Booth[],
    ) => {
      const bGen = ++boothLoadGenRef.current;
      if (!chapterId || !activeBoothId || !isActionPermitted(chapterAccess, 'booths.read')) {
        if (boothLoadGenRef.current === bGen) {
          setSelectedBooth(null);
          setCounts([]);
          setBoothCheckouts([]);
          setReturnsList([]);
          setRemittances([]);
          setRemittanceSummary(null);
          setReturnEligibility({});
          setReturnLots([]);
          setReturnStockBoothId('');
          setReturnStockLoading(false);
        }
        return;
      }

      setReturnStockLoading(true);
      try {
        const [bDetail, cList, rList, remList, coList] = await Promise.all([
          readBooth(chapterId, activeBoothId).catch(() => null),
          isActionPermitted(chapterAccess, 'booth_counts.read')
            ? listBoothCounts(chapterId, activeBoothId).then((r) => r.data).catch(() => [])
            : Promise.resolve([]),
          isActionPermitted(chapterAccess, 'booth_returns.read')
            ? listAllStage4Pages((cursor) => listBoothReturns(chapterId, activeBoothId, cursor))
                .then((r) => r.items)
                .catch(() => [])
            : Promise.resolve([]),
          isActionPermitted(chapterAccess, 'booth_remittances.read')
            ? listBoothRemittances(chapterId, activeBoothId).catch(() => null)
            : Promise.resolve(null),
          isActionPermitted(chapterAccess, 'booth_checkouts.read')
            ? listBoothCheckouts(chapterId, activeBoothId).then((r) => r.data).catch(() => [])
            : Promise.resolve([]),
        ]);
        if (boothLoadGenRef.current !== bGen) {
          return;
        }
        const fallbackBooth =
          (boothRowsOverride ?? boothsRef.current).find((b) => b.id === activeBoothId) ?? null;
        const resolvedBooth = bDetail ?? fallbackBooth;
        setSelectedBooth((prev) =>
          bDetail ?? (prev?.id === activeBoothId ? prev : fallbackBooth),
        );
        setCounts(cList);
        setBoothCheckouts(coList);
        setSelectedCountId((id) =>
          cList.some((count) => count.id === id) ? id : (cList[0]?.id ?? ''),
        );
        setReturnsList(rList);
        setSelectedReturnId((id) =>
          rList.some((ret) => ret.id === id) ? id : (rList[0]?.id ?? ''),
        );
        if (remList) {
          setRemittances(remList.data);
          setRemittanceSummary(remList.reconciliation);
        } else {
          setRemittances([]);
          setRemittanceSummary(null);
        }
        const lotRows = lotRowsOverride ?? stockLotsRef.current;
        const countedVariants = new Set(
          cList
            .flatMap((count) => count.lines)
            .filter((line) => Number(line.usable_quantity) > 0)
            .map((line) => line.variant_id),
        );
        const boothLots =
          resolvedBooth &&
          countedVariants.size > 0 &&
          isActionPermitted(chapterAccess, 'booth_returns.prepare')
            ? lotRows.filter(
                (lot) =>
                  lot.location_id === resolvedBooth.setup.location_id &&
                  lot.custody === 'booth' &&
                  lot.condition === 'usable' &&
                  Number(lot.quantity) > 0 &&
                  countedVariants.has(lot.variant_id),
              )
            : [];
        const eligibilityResults = await Promise.all(
          boothLots.map((lot) =>
            readStage4StockLotEligibility(chapterId, lot.id, {
              intended_use: 'booth_custody',
            }).catch(() => null),
          ),
        );
        if (boothLoadGenRef.current === bGen) {
          const validEligibility = eligibilityResults.filter(
            (e): e is Stage4StockLotEligibility => e !== null,
          );
          setReturnEligibility(
            Object.fromEntries(validEligibility.map((el) => [el.stock_lot_id, el])),
          );
          setReturnLots(boothLots);
          setReturnStockBoothId(activeBoothId);
        }
      } catch (err) {
        if (boothLoadGenRef.current === bGen) {
          setReturnStockBoothId('');
          setError(err);
        }
      } finally {
        if (boothLoadGenRef.current === bGen) {
          setReturnStockLoading(false);
        }
      }
    },
    [chapterAccess, chapterId],
  );

  const loadWorkspaceData = useCallback(async () => {
    if (!chapterId) {
      return;
    }
    const gen = ++loadGenRef.current;
    setReturnStockLoading(true);
    const nowMs = Date.now();
    const todayIso = new Date(nowMs).toISOString().slice(0, 10);
    const from360Iso = new Date(nowMs - 360 * 86_400_000).toISOString().slice(0, 10);
    try {
      const [
        boothRows,
        adjRows,
        finRows,
        obRows,
        supRows,
        acctRows,
        csRows,
        officerRows,
        lotRows,
        ipcRows,
        openingRmRows,
        ctrlReport,
        soRows,
        poRows,
        repfRows,
        rmRows,
      ] = await Promise.all([
        isActionPermitted(chapterAccess, 'booths.read')
          ? listAllBooths(chapterId).catch(() => [])
          : Promise.resolve([]),
        isActionPermitted(chapterAccess, 'adjs.read')
          ? listAllAdjs(chapterId, { status: adjStatusFilter || undefined }).catch(() => [])
          : Promise.resolve([]),
        isActionPermitted(chapterAccess, 'financial_resolutions.read')
          ? listFinancialResolutions(chapterId).then((r) => r.data).catch(() => [])
          : Promise.resolve([]),
        isActionPermitted(chapterAccess, 'financial_resolutions.read')
          ? listFinancialObligationCandidates(chapterId).then((r) => r.data).catch(() => [])
          : Promise.resolve([]),
        isActionPermitted(chapterAccess, 'supplier_followups.read')
          ? listSupplierFollowups(chapterId).then((r) => r.data).catch(() => [])
          : Promise.resolve([]),
        isActionPermitted(chapterAccess, 'payment_accounts.read')
          ? listStage4PaymentAccountCandidates(chapterId, 'gcash').catch(() => [])
          : Promise.resolve([]),
        isActionPermitted(chapterAccess, 'adjs.read')
          ? listClaimSourceCandidates(chapterId).then((r) => r.data).catch(() => [])
          : Promise.resolve([]),
        listAllStage4Officers(chapterId).catch(() => [] as OfficerCandidate[]),
        isActionPermitted(chapterAccess, 'stock.read')
          ? listStage4StockLots(chapterId).catch(() => [] as Stage4StockLotSummary[])
          : Promise.resolve([] as Stage4StockLotSummary[]),
        isActionPermitted(chapterAccess, 'ipc.read')
          ? listStage4Ipcs(chapterId).catch(() => [] as Stage4IpcSummary[])
          : Promise.resolve([] as Stage4IpcSummary[]),
        isActionPermitted(chapterAccess, 'opening_rm.read')
          ? listStage4OpeningRms(chapterId).catch(() => [] as Stage4OpeningRmSummary[])
          : Promise.resolve([] as Stage4OpeningRmSummary[]),
        isActionPermitted(chapterAccess, 'reports.control.read')
          ? readStage4ControlReport(chapterId, { date_from: from360Iso, date_to: todayIso, status: 'all' }).catch(
              () => null,
            )
          : Promise.resolve(null),
        isActionPermitted(chapterAccess, 'sales_orders.read')
          ? listAllSalesOrders(chapterId).catch(() => [] as SalesOrder[])
          : Promise.resolve([] as SalesOrder[]),
        isActionPermitted(chapterAccess, 'po.read')
          ? listAllStage2Pages((opts) => listPurchaseOrders(chapterId, opts)).catch(() => [] as PurchaseOrder[])
          : Promise.resolve([] as PurchaseOrder[]),
        isActionPermitted(chapterAccess, 'repf.read')
          ? listAllStage2Pages((opts) => listRepfs(chapterId, opts)).catch(() => [] as Repf[])
          : Promise.resolve([] as Repf[]),
        isActionPermitted(chapterAccess, 'receiving.read')
          ? listAllStage2Pages((opts) => listReceivingReports(chapterId, opts)).catch(
              () => [] as ReceivingReport[],
            )
          : Promise.resolve([] as ReceivingReport[]),
      ]);
      if (loadGenRef.current !== gen) {
        return;
      }
      setBooths(boothRows);
      boothsRef.current = boothRows;
      setAdjs(adjRows);
      setResolutions(finRows);
      setObligations(obRows);
      setFollowups(supRows);
      setGcashAccounts(acctRows);
      setClaimSources(csRows);
      setOfficers(officerRows);
      setStockLots(lotRows);
      stockLotsRef.current = lotRows;
      setIpcs(ipcRows);
      setOpeningRms(openingRmRows);
      setControlReport(ctrlReport);
      setSalesOrders(soRows);
      setPurchaseOrders(poRows);
      setRepfs(repfRows);
      setReceivingReports(rmRows);

      const activeBoothId = selectedBoothIdRef.current || boothRows[0]?.id || '';
      if (!selectedBoothIdRef.current && activeBoothId) {
        selectedBoothIdRef.current = activeBoothId;
        setSelectedBoothId(activeBoothId);
      }
      await loadSelectedBoothDetail(activeBoothId, lotRows, boothRows);
    } catch (err) {
      if (loadGenRef.current === gen) {
        setReturnStockBoothId('');
        setError(err);
        setReturnStockLoading(false);
      }
    }
  }, [
    adjStatusFilter,
    chapterAccess,
    chapterId,
    loadSelectedBoothDetail,
  ]);

  useEffect(() => {
    void (async () => {
      await loadWorkspaceData();
    })();
  }, [loadWorkspaceData, refreshSignal, domainSignal]);

  useEffect(() => {
    if (!chapterId || !selectedAdjId || !isActionPermitted(chapterAccess, 'adjs.read')) {
      return;
    }
    let active = true;
    void readAdj(chapterId, selectedAdjId)
      .then((a) => {
        if (active) {
          setSelectedAdj(a);
        }
      })
      .catch(() => {
        if (active) {
          setSelectedAdj(null);
        }
      });
    return () => {
      active = false;
    };
  }, [chapterAccess, chapterId, selectedAdjId, refreshSignal, domainSignal]);

  const selectedReturn = useMemo(
    () => returnsList.find((r) => r.id === selectedReturnId) ?? returnsList[0] ?? null,
    [returnsList, selectedReturnId],
  );

  const selectedResolution = useMemo(
    () => resolutions.find((r) => r.id === selectedResolutionId) ?? resolutions[0] ?? null,
    [resolutions, selectedResolutionId],
  );

  const selectedFollowup = useMemo(
    () => followups.find((f) => f.id === selectedFollowupId) ?? followups[0] ?? null,
    [followups, selectedFollowupId],
  );

  const selectedClaimSource = useMemo(
    () =>
      claimSources.find((c) =>
        c.source_track === 'track1'
          ? `t1:${c.customer_dr_id}` === selectedSourceKey
          : `t2:${c.booth_sale_id}` === selectedSourceKey,
      ) ?? null,
    [claimSources, selectedSourceKey],
  );

  const selectedCloseoutCount = useMemo(
    () => counts.find((c) => c.id === selectedCountId) ?? counts[0] ?? null,
    [counts, selectedCountId],
  );

  const returnLineAllocations = deriveReturnAllocationsFromCount({
    count: selectedCloseoutCount,
    returns: returnsList,
    stockLots: returnStockBoothId === selectedBooth?.id ? returnLots : [],
    lotEligibilityById: returnEligibility,
  }).map((row) => ({ ...row, quantity: returnQuantities[row.id] ?? row.quantity }));

  const knownVariantIds = useMemo(
    () => new Set(candidates.variants.map((v) => v.id)),
    [candidates.variants],
  );

  const describeOfficer = useCallback(
    (id: string | null | undefined) => {
      if (!id) {
        return 'Unassigned';
      }
      const officer = officers.find((o) => o.user_id === id);
      return officer ? `${officer.display_name} (${officer.public_id})` : 'Authorized Officer';
    },
    [officers],
  );

  const describeBooth = useCallback(
    (boothId: string | null | undefined) => {
      if (!boothId) {
        return '—';
      }
      const found = booths.find((b) => b.id === boothId);
      return found ? `${found.setup.name} (${found.reference ?? 'Draft'})` : 'Selected Booth';
    },
    [booths],
  );

  const describeAdj = useCallback(
    (adjId: string | null | undefined) => {
      if (!adjId) {
        return '—';
      }
      const found = adjs.find((a) => a.id === adjId);
      return found ? `${found.reference_number ?? 'Draft Adjustment'} (${found.adj_kind})` : 'Linked Adjustment';
    },
    [adjs],
  );

  const describeLot = useCallback(
    (lotId: string | null | undefined) => {
      if (!lotId) {
        return '—';
      }
      const fromStage4 = stockLots.find((l) => l.id === lotId);
      if (fromStage4) {
        return `${candidates.describeVariant(fromStage4.variant_id)} · ${fromStage4.custody ?? 'stockroom'} (${fromStage4.condition ?? 'usable'})`;
      }
      const fromCand = candidates.lots.find((l) => l.id === lotId);
      if (fromCand) {
        return `${candidates.describeVariant(fromCand.variant_id)} · ${fromCand.condition}`;
      }
      return 'Selected Stock Lot';
    },
    [candidates, stockLots],
  );

  const describeSo = useCallback(
    (soId: string | null | undefined) => {
      if (!soId) {
        return '—';
      }
      const found = salesOrders.find((so) => so.id === soId);
      return found ? `${found.so_reference ?? 'Draft SO'} — ${found.buyer_snapshot.display_name}` : 'Linked Sales Order';
    },
    [salesOrders],
  );

  const describePo = useCallback(
    (poId: string | null | undefined) => {
      if (!poId) {
        return '—';
      }
      const found = purchaseOrders.find((po) => po.id === poId);
      return found ? `${found.po_reference ?? 'Draft PO'} — ${found.supplier.supplier_name}` : 'Linked Purchase Order';
    },
    [purchaseOrders],
  );

  const describeRepf = useCallback(
    (repfId: string | null | undefined) => {
      if (!repfId) {
        return '—';
      }
      const found = repfs.find((r) => r.id === repfId);
      return found ? `${found.repf_reference ?? 'Draft Purchase Request'} (${found.urgency})` : 'Linked Purchase Request';
    },
    [repfs],
  );

  const describeRm = useCallback(
    (rmId: string | null | undefined) => {
      if (!rmId) {
        return '—';
      }
      const found = receivingReports.find((r) => r.id === rmId);
      return found ? `${found.rm_reference ?? 'Draft RM'} (${found.source_reference})` : 'Linked Receiving Report';
    },
    [receivingReports],
  );

  const activeAdj =
    (selectedAdj?.id === selectedAdjId ? selectedAdj : null) ??
    adjs.find((a) => a.id === selectedAdjId) ??
    (selectedAdjId ? null : (adjs[0] ?? null));

  // Load booth counts for S-18 Booth Variance / Damage picker when selected booth changes
  useEffect(() => {
    const targetBoothId = (varianceBoothId || selectedBoothId).trim();
    if (!chapterId || !targetBoothId || !isActionPermitted(chapterAccess, 'booth_counts.read')) {
      setVarianceBoothCounts([]);
      return;
    }
    if (targetBoothId === selectedBoothId) {
      setVarianceBoothCounts(counts);
      return;
    }
    let active = true;
    void listBoothCounts(chapterId, targetBoothId)
      .then((res) => {
        if (active) {
          setVarianceBoothCounts(res.data);
        }
      })
      .catch(() => {
        if (active) {
          setVarianceBoothCounts([]);
        }
      });
    return () => {
      active = false;
    };
  }, [chapterAccess, chapterId, refreshSignal, domainSignal, selectedBoothId, varianceBoothId, counts]);

  const activeAdjId = activeAdj?.id ?? '';
  const activeAdjMatVersion = activeAdj?.material_version ?? 0;
  const activeAdjStatus = activeAdj?.status ?? '';

  // Sync per-ADJ inspection/recount/replacement/slot state & fetch ADJ history/related records
  useEffect(() => {
    if (!activeAdj || !activeAdjId) {
      setAdjHistory([]);
      setAdjRelated([]);
      return;
    }
    setApprovalSlot(pickDefaultApprovalSlot(activeAdj.approval_route));
    setInspDrafts(deriveInitialInspectionDrafts(activeAdj));
    setRecountDrafts(deriveInitialRecountDrafts(activeAdj));
    setReplAllocations(
      deriveReplacementAllocationDrafts({
        adj: activeAdj,
        stockLots,
        lotDetailsById,
        lotEligibilityById,
      }),
    );

    if (!chapterId || !isActionPermitted(chapterAccess, 'adjs.read')) {
      return;
    }
    let active = true;
    void Promise.all([
      listAdjHistory(chapterId, activeAdjId).then((r) => r.data).catch(() => []),
      listAdjRelatedRecords(chapterId, activeAdjId).then((r) => r.data).catch(() => []),
    ]).then(([hist, rel]) => {
      if (active) {
        setAdjHistory(hist);
        setAdjRelated(rel);
      }
    });
    return () => {
      active = false;
    };
  }, [activeAdjId, activeAdjMatVersion, activeAdjStatus, chapterAccess, chapterId, refreshSignal, domainSignal]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    for (const row of Object.values(replAllocations)) {
      if (row.stock_lot_id) {
        void ensureLotInspectDetails(row.stock_lot_id, 'sale');
      }
    }
    setReplAllocations((prev) => {
      let changed = false;
      const next: typeof prev = {};
      for (const [key, row] of Object.entries(prev)) {
        if (row.stock_lot_id && !row.basis_segment_id) {
          const segOpts = buildSegmentPickerOptions({
            lotId: row.stock_lot_id,
            lotDetailsById,
            lotEligibilityById,
          });
          if (segOpts[0]) {
            changed = true;
            next[key] = {
              ...row,
              basis_segment_id: segOpts[0].meta.basis_segment_id,
              offset_quantity: segOpts[0].meta.offset_quantity,
            };
            continue;
          }
        }
        next[key] = row;
      }
      return changed ? next : prev;
    });
  }, [ensureLotInspectDetails, lotDetailsById, lotEligibilityById, replAllocations]);

  const selectedResolutionIdResolved = selectedResolution?.id ?? '';
  const selectedResolutionVersionResolved = selectedResolution?.version ?? 0;

  // Load Financial Resolution history & related records
  useEffect(() => {
    if (!chapterId || !selectedResolutionIdResolved || !isActionPermitted(chapterAccess, 'financial_resolutions.read')) {
      setFinHistory([]);
      setFinRelated([]);
      return;
    }
    let active = true;
    void Promise.all([
      listFinancialResolutionHistory(chapterId, selectedResolutionIdResolved).then((r) => r.data).catch(() => []),
      listFinancialResolutionRelatedRecords(chapterId, selectedResolutionIdResolved).then((r) => r.data).catch(() => []),
    ]).then(([hist, rel]) => {
      if (active) {
        setFinHistory(hist);
        setFinRelated(rel);
      }
    });
    return () => {
      active = false;
    };
  }, [chapterAccess, chapterId, refreshSignal, domainSignal, selectedResolutionIdResolved, selectedResolutionVersionResolved]);

  const selectedFollowupIdResolved = selectedFollowup?.id ?? '';
  const selectedFollowupVersionResolved = selectedFollowup?.version ?? 0;

  // Load Supplier Follow-up history
  useEffect(() => {
    if (!chapterId || !selectedFollowupIdResolved || !isActionPermitted(chapterAccess, 'supplier_followups.read')) {
      setSupHistory([]);
      return;
    }
    let active = true;
    void listSupplierFollowupHistory(chapterId, selectedFollowupIdResolved)
      .then((r) => {
        if (active) {
          setSupHistory(r.data);
        }
      })
      .catch(() => {
        if (active) {
          setSupHistory([]);
        }
      });
    return () => {
      active = false;
    };
  }, [chapterAccess, chapterId, refreshSignal, domainSignal, selectedFollowupIdResolved, selectedFollowupVersionResolved]);

  async function executeStage4Op<T>(
    op: (key: string) => Promise<{ data: T; actionKey: string; replayed: boolean }>,
    msg: string,
    after?: (data: T) => void,
  ) {
    if (writeHeld) {
      setError(
        new Error(
          writeHoldReason ??
            'Live updates are reconnecting. Please wait until data resyncs before submitting.',
        ),
      );
      return;
    }
    setBusy(true);
    setError(null);
    setConflict(null);
    setReplayed(false);
    const key = newActionKey();
    setLastKey(key);
    try {
      const res = await op(key);
      setReplayed(res.replayed);
      setStatusMessage(msg);
      if (after) {
        after(res.data);
      }
      await loadWorkspaceData();
    } catch (err) {
      const c = extractStage4Conflict(err);
      if (c) {
        setConflict(c);
        if (c.closure_blockers) {
          setClosureBlockers(c.closure_blockers);
        }
      } else {
        setError(err);
      }
    } finally {
      setBusy(false);
    }
  }

  const liveRecon = useMemo(() => {
    if (remittanceSummary) {
      return remittanceSummary;
    }
    return computeBoothCashReconciliationSummary({
      floatIssuedPhp: '0.00',
      verifiedCashSalesPhp: '0.00',
      executedBoothCashRefundsPhp: '0.00',
      priorVerifiedSalesRemittancesPhp: '0.00',
      priorVerifiedFloatReturnsPhp: '0.00',
      actualCountedCashPhp,
      gcashExpectedTotalPhp: '0.00',
      gcashVerifiedTotalPhp: '0.00',
    });
  }, [actualCountedCashPhp, remittanceSummary]);

  async function handlePrint(fetcher: () => Promise<string>) {
    try {
      const html = await fetcher();
      setPrintHtmlPreview(html);
      openSandboxedPrintableHtml(html);
    } catch (err) {
      setError(err);
    }
  }

  function handleJumpToBlocker(blocker: BoothClosureBlocker) {
    const target = resolveClosureBlockerTarget(blocker, knownVariantIds);
    if (target.kind === 'adj') {
      setSelectedAdjId(target.adjId);
      setSection('adj');
      return;
    }
    if (target.kind === 'tab') {
      if (canEnterWorkflowTab(chapterAccess, target.tab, chapterId) === 'allowed') {
        onNavigateTab?.(target.tab, {
          boothId: selectedBoothId,
          posSection: target.posSection,
          boothSection: target.boothSection,
        });
      } else {
        setError(new Error('You do not have permission in this chapter to open that blocker workflow.'));
      }
      return;
    }
    setSection('closeout');
    if (target.panel === 'return') {
      if (target.variantId) {
        setCountVariantId(target.variantId);
      }
      requestAnimationFrame(() => returnPanelRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
      return;
    }
    if (target.panel === 'remittance_cash' || target.panel === 'remittance_gcash') {
      setRemitChannel(target.panel === 'remittance_gcash' ? 'gcash' : 'cash');
      requestAnimationFrame(() => remittancePanelRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
      return;
    }
    requestAnimationFrame(() => closeoutReviewPanelRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
  }

  const effectiveApprovalSlot = activeAdj
    ? pickEffectiveApprovalSlot(activeAdj.approval_route, approvalSlot)
    : approvalSlot;

  const filteredAdjs = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return adjs;
    return adjs.filter((a) =>
      `${a.reference_number ?? ''} ${a.adj_kind} ${a.status} ${a.reason} ${a.prepared_by.display_name}`
        .toLowerCase()
        .includes(q),
    );
  }, [adjs, searchQuery]);

  const filteredResolutions = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return resolutions;
    return resolutions.filter((r) =>
      `${r.resolution_mode} ${r.status} ${r.amount_php} ${r.reason ?? ''}`.toLowerCase().includes(q),
    );
  }, [resolutions, searchQuery]);

  const filteredFollowups = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return followups;
    return followups.filter((f) =>
      `${f.kind} ${f.status} ${f.reason}`.toLowerCase().includes(q),
    );
  }, [followups, searchQuery]);

  return (
    <main className="p03-workspace-shell" data-testid="booth-closeout-adj-workspace">
      <div className="p03-workspace-inner">
        <WorkspaceHeaderCard
          headingId="booth-closeout-adj-heading"
          title="Booth Closeout, Adjustments & Refunds"
          searchId="booth-closeout-top-search"
          searchValue={searchQuery}
          onSearchChange={setSearchQuery}
          searchPlaceholder="Filter adjustments, refunds, or supplier follow-ups..."
          onRefresh={() => void loadWorkspaceData()}
          refreshDisabled={busy}
          tabs={filterPermittedTabs<'closeout' | 'adj' | 'finance' | 'supplier'>(
            [
              { id: 'closeout', label: 'Closeout', requiredActions: ['booths.read'] },
              { id: 'adj', label: `Adjustments (${filteredAdjs.length})`, requiredActions: ['adjs.read'] },
              { id: 'finance', label: `Refunds (${filteredResolutions.length})`, requiredActions: ['financial_resolutions.read'] },
              { id: 'supplier', label: `Suppliers (${filteredFollowups.length})`, requiredActions: ['supplier_followups.read'] },
            ],
            chapterAccess,
            chapterId,
          )}
          activeTab={section}
          onSelectTab={setSection}
          tabsAriaLabel="Booth closeout and adjustment views"
          extraControls={
            onNavigateTab &&
            canEnterWorkflowTab(chapterAccess, 'stage4_alerts_reports', chapterId) === 'allowed' ? (
              <button
                type="button"
                className="btn-batcave-secondary p02-compact-btn p03-shrink-btn"
                onClick={() => onNavigateTab('stage4_alerts_reports')}
              >
                Alerts &amp; Reports →
              </button>
            ) : undefined
          }
          onBack={onBackToDashboard}
        />

        <OperationBanner
          error={error}
          statusMessage={statusMessage}
          replayed={replayed}
          onDismiss={() => setStatusMessage(null)}
        />

        <Stage4RealtimeStatusBanner realtimeStatus={realtimeStatus} onResync={onResyncRealtime} />

        <Stage4ConflictAlert
          conflict={conflict}
          onSyncLatest={() => {
            setConflict(null);
            void loadWorkspaceData();
          }}
        />

        {/* Booth Closeout */}
        {section === 'closeout' && (
          <section className="p03-card surface-card form-stack">
            <SearchableRecordPicker
              id="booth-closeout-booth"
              label="Select Booth for Close-out"
              options={booths.map((b) => ({
                id: b.id,
                primaryLabel: `${b.setup.name} (${b.reference ?? 'Draft'})`,
                secondaryLabel: `${b.status} · v${b.version}`,
                searchText: `${b.setup.name} ${b.reference ?? ''}`,
                meta: b,
              }))}
              valueId={selectedBoothId}
              onSelect={(opt) => {
                const nextId = opt?.id ?? '';
                selectedBoothIdRef.current = nextId;
                setSelectedBoothId(nextId);
                setVarianceBoothId((prev) => prev || nextId);
                setSelectedCountId('');
                setSelectedReturnId('');
                setReturnQuantities({});
                setReturnCancelReason('');
                setCountEvidence(null);
                setReturnAckBinding(null);
                setRemitEvidence(null);
                setClosureBlockers([]);
                if (!nextId) {
                  boothLoadGenRef.current += 1;
                  setSelectedBooth(null);
                  setCounts([]);
                  setReturnsList([]);
                  setRemittances([]);
                  setRemittanceSummary(null);
                  setReturnLots([]);
                  setReturnEligibility({});
                  setReturnStockBoothId('');
                  setReturnStockLoading(false);
                } else {
                  setSelectedBooth(opt?.meta ?? null);
                  void loadSelectedBoothDetail(nextId);
                }
              }}
              placeholder="Choose booth to count, return, reconcile & close"
            />

            {selectedBooth && (
              <>
                <BoothClosureBlockersCard
                  blockers={closureBlockers}
                  onJumpToBlocker={handleJumpToBlocker}
                />

                <div className="s3-metric-strip">
                  {BTH06_RECONCILIATION_METRICS.map((metric) => (
                    <div key={metric.key} className="s2-panel">
                      <span className="form-label">{metric.label}</span>
                      <strong className="s2-mono-pill">₱{liveRecon[metric.key]}</strong>
                    </div>
                  ))}
                </div>

                <div className="p02-members-grid">
                  {/* Independent Closing Count + Return */}
                  <div className="s2-panel form-stack">
                    <h3 className="s2-panel-title">1. Independent Closing Count ({counts.length})</h3>
                    <div className="p03-two-col">
                      <SearchableRecordPicker
                        id="booth-closeout-count-variant"
                        label="Variant Counted"
                        options={candidates.variantOptions}
                        valueId={countVariantId}
                        onSelect={(opt) => setCountVariantId(opt?.id ?? '')}
                      />
                      <label className="form-group">
                        <span className="form-label">Counted At (Asia/Manila)</span>
                        <input
                          type="datetime-local"
                          className="form-control"
                          value={countAtLocal}
                          onChange={(e) => setCountAtLocal(e.target.value)}
                        />
                      </label>
                    </div>
                    <div className="p03-two-col">
                      <label className="form-group">
                        <span className="form-label">Usable Qty</span>
                        <input
                          type="text"
                          className="form-control"
                          value={countUsable}
                          onChange={(e) => setCountUsable(e.target.value)}
                        />
                      </label>
                      <label className="form-group">
                        <span className="form-label">Damaged Qty</span>
                        <input
                          type="text"
                          className="form-control"
                          value={countDamaged}
                          onChange={(e) => setCountDamaged(e.target.value)}
                        />
                      </label>
                    </div>
                    <div className="p03-two-col">
                      <label className="form-group">
                        <span className="form-label">Unexplained Diff</span>
                        <input
                          type="text"
                          className="form-control"
                          value={countUnexplained}
                          onChange={(e) => setCountUnexplained(e.target.value)}
                        />
                      </label>
                      <label className="form-group">
                        <span className="form-label">Condition Note</span>
                        <input
                          type="text"
                          className="form-control"
                          value={countCondition}
                          onChange={(e) => setCountCondition(e.target.value)}
                        />
                      </label>
                    </div>
                    <Stage2EvidenceUploader
                      chapterId={chapterId}
                      purpose="booth_count_sheet"
                      recordId={selectedBooth.id}
                      recordLabel={`Closing Count — ${selectedBooth.setup.name}`}
                      selectedBinding={countEvidence}
                      onSelectBinding={setCountEvidence}
                      reloadToken={evidenceSignal}
                    />
                    <button
                      type="button"
                      className="btn-batcave-primary"
                      disabled={
                        busy ||
                        writeHeld ||
                        !isActionPermitted(chapterAccess, 'booth_counts.record') ||
                        !countVariantId ||
                        !countEvidence
                      }
                      title={actionBlockReason(chapterAccess, 'booth_counts.record') ?? writeHoldReason ?? undefined}
                      onClick={() =>
                        void executeStage4Op(
                          (key) =>
                            recordBoothClosingCount(
                              chapterId,
                              selectedBooth.id,
                              {
                                expected_booth_version: selectedBooth.version,
                                counted_at: localDateTimeToUtcInstant(countAtLocal),
                                lines: [
                                  {
                                    variant_id: countVariantId,
                                    usable_quantity: countUsable.trim(),
                                    damaged_quantity: countDamaged.trim(),
                                    unexplained_quantity: countUnexplained.trim(),
                                    condition: countCondition.trim(),
                                  },
                                ],
                                evidence: countEvidence!,
                              },
                              key,
                            ),
                          'Independent closing count recorded. Any damaged or unexplained items were queued for adjustment review.',
                          (cnt) => setSelectedCountId(cnt.id),
                        )
                      }
                    >
                      Record Independent Closing Count
                    </button>

                    {counts.length > 0 && (
                      <div className="s2-table-scroll">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>Counted</th>
                              <th>Counter</th>
                              <th>Variant</th>
                              <th>Expected</th>
                              <th>Usable</th>
                              <th>Damaged</th>
                              <th>Unexplained</th>
                              <th>Condition</th>
                              <th>Linked Adjustments</th>
                            </tr>
                          </thead>
                          <tbody>
                            {counts.flatMap((c) =>
                              c.lines.map((line, idx) => (
                                <tr key={`${c.id}-${line.variant_id}-${idx}`}>
                                  <td>{formatManilaTime(c.counted_at)}</td>
                                  <td>{describeOfficer(c.recorded_by)}</td>
                                  <td>{candidates.describeVariant(line.variant_id)}</td>
                                  <td>{line.expected_quantity}</td>
                                  <td>{line.usable_quantity}</td>
                                  <td>{line.damaged_quantity}</td>
                                  <td>{line.unexplained_quantity}</td>
                                  <td>{line.condition}</td>
                                  <td>
                                    <div className="p03-chip-wrap">
                                      {line.damage_adj_id ? (
                                        <button
                                          type="button"
                                          className="btn-batcave-secondary p02-compact-btn"
                                          onClick={() => {
                                            setSelectedAdjId(line.damage_adj_id!);
                                            setSection('adj');
                                          }}
                                        >
                                          Damage Adjustment →
                                        </button>
                                      ) : null}
                                      {line.variance_adj_id ? (
                                        <button
                                          type="button"
                                          className="btn-batcave-secondary p02-compact-btn"
                                          onClick={() => {
                                            setSelectedAdjId(line.variance_adj_id!);
                                            setSection('adj');
                                          }}
                                        >
                                          Variance Adjustment →
                                        </button>
                                      ) : null}
                                      {!line.damage_adj_id && !line.variance_adj_id && (
                                        <span className="s2-muted-sm">None</span>
                                      )}
                                    </div>
                                  </td>
                                </tr>
                              )),
                            )}
                          </tbody>
                        </table>
                      </div>
                    )}

                    <hr />
                    <div ref={returnPanelRef} className="form-stack">
                      <h3 className="s2-panel-title">2. Usable Booth-to-Stockroom Return ({returnsList.length})</h3>
                      <div className="p03-two-col">
                        <SearchableRecordPicker
                          id="booth-return-count"
                          label="Closing Count Sheet"
                          options={counts.map((c) => ({
                            id: c.id,
                            primaryLabel: `Closing Count · ${formatManilaTime(c.counted_at)}`,
                            secondaryLabel: `${c.lines.map((l) => `${candidates.describeVariant(l.variant_id)}: ${l.usable_quantity} usable`).join(' | ')} · by ${describeOfficer(c.recorded_by)}`,
                            badge: `${c.lines.length} line(s)`,
                            badgeTone: 'ready' as const,
                            searchText: `${c.counted_at} ${describeOfficer(c.recorded_by)} ${c.lines.map((l) => candidates.describeVariant(l.variant_id)).join(' ')}`,
                            meta: c,
                          }))}
                          valueId={selectedCloseoutCount?.id ?? ''}
                          onSelect={(opt) => setSelectedCountId(opt?.id ?? '')}
                          emptyMessage="Record an independent closing count first."
                          placeholder="Search closing count sheets..."
                        />
                        <SearchableRecordPicker
                          id="return-receiver-officer"
                          label="Stockroom Receiver"
                          options={officers.map((o) => ({
                            id: o.user_id,
                            primaryLabel: o.display_name,
                            secondaryLabel: `${o.public_id} · ${o.duties.join(', ')}`,
                            badge: 'Officer',
                            badgeTone: 'ready' as const,
                            searchText: `${o.display_name} ${o.public_id}`,
                            meta: o,
                          }))}
                          valueId={returnReceiverId}
                          onSelect={(opt) => setReturnReceiverId(opt?.id ?? '')}
                          emptyMessage="No authorized stockroom officers loaded for this chapter."
                          placeholder="Select stockroom receiver officer"
                        />
                      </div>

                      {returnLineAllocations.length === 0 ? (
                        <p className="p03-muted-copy">
                          {returnStockLoading ? 'Loading returnable stock ranges...' : 'No returnable stock ranges available for this closing count.'}
                        </p>
                      ) : (
                        returnLineAllocations.map((alloc) => {
                          const detailLot = lotDetailsById[alloc.lotId] ?? returnLots.find((l) => l.id === alloc.lotId);
                          const locationLabel = detailLot?.location_id
                            ? candidates.describeLocation(detailLot.location_id)
                            : null;
                          const sourceRef = detailLot?.source_reference ?? detailLot?.source?.reference;
                          const lotDisplayLabel = sourceRef
                            ? `${sourceRef}${locationLabel ? ` (${locationLabel})` : ''}`
                            : `${describeLot(alloc.lotId)}${locationLabel ? ` (${locationLabel})` : ''}`;
                          return (
                            <label key={alloc.id} className="s2-panel form-group">
                              <strong>{candidates.describeVariant(alloc.variantId)}</strong>
                              <span className="form-label">
                                {lotDisplayLabel} · Checked out {alloc.offsetQuantity} · {alloc.availableQuantity} returnable
                              </span>
                              <input
                                type="text"
                                inputMode="decimal"
                                className="form-control"
                                value={alloc.quantity}
                                onChange={(event) => {
                                  const quantity = event.target.value;
                                  setReturnQuantities((prev) => ({ ...prev, [alloc.id]: quantity }));
                                }}
                              />
                            </label>
                          );
                        })
                      )}

                      {returnLineAllocations.length > 0 && (() => {
                        const selectedTotal = returnLineAllocations.reduce(
                          (sum, alloc) => sum + (Number.parseFloat(alloc.quantity) || 0),
                          0,
                        );
                        const countedUsableTotal = (selectedCloseoutCount?.lines ?? []).reduce(
                          (sum, line) => sum + (Number.parseFloat(line.usable_quantity) || 0),
                          0,
                        );
                        const matchesCount = Math.abs(selectedTotal - countedUsableTotal) < 0.0001;
                        return (
                          <div className={`s2-inline-alert ${matchesCount ? '' : 'is-warning'}`}>
                            <strong>Selected Return Total:</strong> {selectedTotal} unit(s)
                            {selectedCloseoutCount
                              ? ` · Closing Count Usable: ${countedUsableTotal} unit(s)`
                              : ''}
                          </div>
                        );
                      })()}

                      {(() => {
                        const prep = buildPrepareBoothReturnPayload({
                          booth: selectedBooth,
                          selectedCount: selectedCloseoutCount,
                          stockroomReceiverId: returnReceiverId,
                          returns: returnsList,
                          allocations: returnLineAllocations,
                        });
                        return (
                          <button
                            type="button"
                            className="btn-batcave-secondary"
                            disabled={busy || writeHeld || !canPrepareReturn || returnStockLoading || !prep.ok}
                            title={
                              actionBlockReason(chapterAccess, 'booth_returns.prepare') ??
                              writeHoldReason ??
                              (!prep.ok ? prep.reason : undefined)
                            }
                            onClick={() => {
                              if (!prep.ok) {
                                return;
                              }
                              void executeStage4Op(
                                (key) => prepareBoothReturn(chapterId, selectedBooth.id, prep.payload, key),
                                'Usable booth return form prepared.',
                                (ret) => {
                                  setReturnLots([]);
                                  setReturnQuantities({});
                                  setSelectedReturnId(ret.id);
                                },
                              );
                            }}
                          >
                            Prepare Usable Stock Return
                          </button>
                        );
                      })()}
                    </div>

                    {selectedReturn && (
                      <div className="s2-panel form-stack">
                        <div className="p03-chip-wrap">
                          <strong>{selectedReturn.material.reference}</strong>
                          <span className="s2-badge is-neutral">{selectedReturn.status}</span>
                          <button
                            type="button"
                            className="btn-batcave-secondary p02-compact-btn"
                            onClick={() =>
                              void handlePrint(() =>
                                printBoothReturn(chapterId, selectedBooth.id, selectedReturn.id),
                              )
                            }
                          >
                            Print Return Form
                          </button>
                        </div>
                        {selectedReturn.status === 'prepared' && (
                          <>
                            <div className="p03-filter-pill-bar">
                              <button
                                type="button"
                                className={`p03-filter-pill ${returnAckMode === 'canvas_signature' ? 'is-active' : ''}`}
                                onClick={() => setReturnAckMode('canvas_signature')}
                              >
                                On-Device Signature
                              </button>
                              <button
                                type="button"
                                className={`p03-filter-pill ${returnAckMode === 'signed_paper_scan' ? 'is-active' : ''}`}
                                onClick={() => setReturnAckMode('signed_paper_scan')}
                              >
                                Paper Scan
                              </button>
                            </div>
                            {returnAckMode === 'canvas_signature' ? (
                              <CustomerDrSignaturePad
                                chapterId={chapterId}
                                releaseId={selectedReturn.id}
                                recordLabel={`Return ${selectedReturn.material.reference}`}
                                purpose="booth_return_acknowledgment"
                                onUploaded={(r) => setReturnAckBinding(r.binding)}
                              />
                            ) : (
                              <Stage2EvidenceUploader
                                chapterId={chapterId}
                                purpose="booth_return_acknowledgment"
                                recordId={selectedReturn.id}
                                recordLabel={`Return ${selectedReturn.material.reference}`}
                                selectedBinding={returnAckBinding}
                                onSelectBinding={setReturnAckBinding}
                                reloadToken={evidenceSignal}
                              />
                            )}
                            <button
                              type="button"
                              className="btn-batcave-primary p02-compact-btn"
                              disabled={busy || writeHeld || !canAckReturn || !returnAckBinding}
                              title={actionBlockReason(chapterAccess, 'booth_returns.acknowledge') ?? writeHoldReason ?? undefined}
                              onClick={() =>
                                void executeStage4Op(
                                  (key) =>
                                    matchBoothReturnAcknowledgment(
                                      chapterId,
                                      selectedBooth.id,
                                      selectedReturn.id,
                                      {
                                        expected_version: selectedReturn.version,
                                        mode: returnAckMode,
                                        recipient_id: selectedReturn.material.stockroom_receiver_id,
                                        acknowledged_at: nowUtcInstant(),
                                        snapshot: selectedReturn.snapshot,
                                        bytes: returnAckBinding!,
                                      },
                                      key,
                                    ),
                                  'Return acknowledgment matched.',
                                )
                              }
                            >
                              Match Return Acknowledgment
                            </button>
                          </>
                        )}
                        <div className="s2-btn-row">
                          <button
                            type="button"
                            className="btn-batcave-primary p02-compact-btn"
                            disabled={busy || writeHeld || !canPostReturn || selectedReturn.status !== 'acknowledgment_matched'}
                            title={actionBlockReason(chapterAccess, 'booth_returns.post') ?? writeHoldReason ?? undefined}
                            onClick={() =>
                              void executeStage4Op(
                                (key) =>
                                  postBoothReturn(
                                    chapterId,
                                    selectedBooth.id,
                                    selectedReturn.id,
                                    selectedReturn.version,
                                    key,
                                  ),
                                'Usable return posted: booth custody moved back to stockroom.',
                              )
                            }
                          >
                            Post Return
                          </button>
                        </div>
                        {selectedReturn.status !== 'posted' && selectedReturn.status !== 'canceled' && (
                          <div className="p03-two-col">
                            <input
                              type="text"
                              className="form-control"
                              placeholder="Reason for canceling unposted return..."
                              value={returnCancelReason}
                              onChange={(e) => setReturnCancelReason(e.target.value)}
                            />
                            <button
                              type="button"
                              className="btn-batcave-secondary p02-compact-btn"
                              disabled={busy || writeHeld || !canPrepareReturn || !returnCancelReason.trim()}
                              title={actionBlockReason(chapterAccess, 'booth_returns.prepare') ?? writeHoldReason ?? undefined}
                              onClick={() =>
                                void executeStage4Op(
                                  (key) =>
                                    cancelBoothReturn(
                                      chapterId,
                                      selectedBooth.id,
                                      selectedReturn.id,
                                      selectedReturn.version,
                                      returnCancelReason.trim(),
                                      key,
                                    ),
                                  'Unposted return canceled.',
                                  () => setReturnCancelReason(''),
                                )
                              }
                            >
                              Cancel Return
                            </button>
                          </div>
                        )}
                      </div>
                    )}
                  </div>

                  {/* Remittance + Review + Close */}
                  <div ref={remittancePanelRef} className="s2-panel form-stack">
                    <h3 className="s2-panel-title">3. Sales Remittances &amp; Independent Closeout</h3>
                    {remittances.length > 0 && (
                      <div className="form-stack">
                        {remittances.map((rem) => (
                          <div key={rem.id} className="p03-history-card">
                            <div className="p03-history-head">
                              <span className="s2-badge is-ready">{rem.channel.toUpperCase()}</span>
                              <strong className="s2-mono-pill">₱{rem.amount_php}</strong>
                              <span>Ref: {rem.transfer_reference}</span>
                            </div>
                            <div className="p03-history-meta">
                              <span>{formatManilaTime(rem.verified_at)}</span>
                              <span>Verified by {describeOfficer(rem.verified_by)}</span>
                            </div>
                          </div>
                        ))}
                      </div>
                    )}
                    <div className="p03-two-col">
                      <label className="form-group">
                        <span className="form-label">Channel</span>
                        <select
                          className="form-control"
                          value={remitChannel}
                          onChange={(e) => setRemitChannel(e.target.value as PaymentChannel)}
                        >
                          <option value="cash">Cash Deposit (Sales)</option>
                          <option value="gcash">GCash Statement Verification</option>
                        </select>
                      </label>
                      <label className="form-group">
                        <span className="form-label">Amount (PHP)</span>
                        <input
                          type="text"
                          className="form-control"
                          value={remitAmountPhp}
                          onChange={(e) => setRemitAmountPhp(e.target.value)}
                        />
                      </label>
                    </div>
                    <div className="p03-two-col">
                      <label className="form-group">
                        <span className="form-label">Transfer / Deposit Reference</span>
                        <input
                          type="text"
                          className="form-control"
                          value={remitRef}
                          onChange={(e) => setRemitRef(e.target.value)}
                        />
                      </label>
                      <label className="form-group">
                        <span className="form-label">Verified At (Asia/Manila)</span>
                        <input
                          type="datetime-local"
                          className="form-control"
                          value={remitAtLocal}
                          onChange={(e) => setRemitAtLocal(e.target.value)}
                        />
                      </label>
                    </div>
                    <Stage2EvidenceUploader
                      chapterId={chapterId}
                      purpose="booth_remittance_proof"
                      recordId={selectedBooth.id}
                      recordLabel={`Remittance — ${selectedBooth.setup.name}`}
                      selectedBinding={remitEvidence}
                      onSelectBinding={setRemitEvidence}
                      reloadToken={evidenceSignal}
                    />
                    <button
                      type="button"
                      className="btn-batcave-primary"
                      disabled={busy || writeHeld || !canRecordRemit || !remitEvidence || !remitRef.trim()}
                      title={remitBlockReason ?? writeHoldReason ?? undefined}
                      onClick={() =>
                        void executeStage4Op(
                          (key) =>
                            recordBoothRemittance(
                              chapterId,
                              selectedBooth.id,
                              {
                                expected_booth_version: selectedBooth.version,
                                channel: remitChannel,
                                amount_php: remitAmountPhp.trim(),
                                transfer_reference: remitRef.trim(),
                                verified_at: localDateTimeToUtcInstant(remitAtLocal),
                                evidence: remitEvidence!,
                              },
                              key,
                            ),
                          'Booth remittance verified and committed.',
                        )
                      }
                    >
                      Verify Sales Remittance ({remittances.length} recorded)
                    </button>

                    <hr />
                    {(() => {
                      const hasCount = counts.length > 0;
                      const returnPosted =
                        returnsList.some((r) => r.status === 'posted') ||
                        (hasCount &&
                          !returnStockLoading &&
                          returnLineAllocations.length === 0 &&
                          !closureBlockers.some((b) => b.code === 'remaining_custody'));
                      const cashDue = Number.parseFloat(liveRecon.sales_cash_still_due_php) || 0;
                      const floatDue = Number.parseFloat(liveRecon.float_still_due_php) || 0;
                      const gcashDiff = Math.abs(Number.parseFloat(liveRecon.gcash_difference_php) || 0);
                      const remittanceSatisfied =
                        remittances.length > 0 || (cashDue <= 0.009 && floatDue <= 0.009 && gcashDiff <= 0.009);
                      const reviewSigned =
                        selectedBooth.status === 'closed' ||
                        (Boolean(closeoutReviewSignedBoothIds[selectedBooth.id]) &&
                          !closureBlockers.some((b) => b.code === 'independent_review_missing'));

                      return (
                        <div className="s2-panel form-stack" aria-label="Closure prerequisites checklist">
                          <h4 className="s2-panel-title">Closure Prerequisites Checklist</h4>
                          <ul className="batcave-alert-list">
                            <li>
                              <strong>{hasCount ? 'Ready' : 'Pending'}:</strong> Closing Stock Count recorded ({counts.length})
                            </li>
                            <li>
                              <strong>{returnPosted ? 'Ready' : 'Pending'}:</strong> Unsold Stock Return posted to stockroom
                            </li>
                            <li>
                              <strong>{remittanceSatisfied ? 'Ready' : 'Pending'}:</strong> Sales Remittance verified ({remittances.length} recorded)
                            </li>
                            <li>
                              <strong>{reviewSigned ? 'Ready' : 'Pending'}:</strong> Independent Closeout Review signed
                            </li>
                          </ul>
                        </div>
                      );
                    })()}
                    <div ref={closeoutReviewPanelRef} className="form-stack">
                      <label className="form-group">
                        <span className="form-label">Independent Actual Counted Cash (PHP)</span>
                        <input
                          type="text"
                          className="form-control"
                          value={actualCountedCashPhp}
                          onChange={(e) => setActualCountedCashPhp(e.target.value)}
                        />
                      </label>
                      <div className="s2-btn-row">
                        <button
                          type="button"
                          className="btn-batcave-secondary"
                          disabled={busy || writeHeld || !isActionPermitted(chapterAccess, 'booth_remittances.review')}
                          title={actionBlockReason(chapterAccess, 'booth_remittances.review') ?? writeHoldReason ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) =>
                                recordBoothCloseoutReview(
                                  chapterId,
                                  selectedBooth.id,
                                  {
                                    expected_booth_version: selectedBooth.version,
                                    actual_counted_cash_php: actualCountedCashPhp.trim(),
                                  },
                                  key,
                                ),
                              'Independent closeout review signed.',
                              () => {
                                setCloseoutReviewSignedBoothIds((prev) => ({
                                  ...prev,
                                  [selectedBooth.id]: true,
                                }));
                                setClosureBlockers((prev) =>
                                  prev.filter((b) => b.code !== 'independent_review_missing'),
                                );
                              },
                            )
                          }
                        >
                          Record Closeout Review
                        </button>
                        <button
                          type="button"
                          className="btn-batcave-primary"
                          disabled={busy || writeHeld || !isActionPermitted(chapterAccess, 'booths.close')}
                          title={actionBlockReason(chapterAccess, 'booths.close') ?? writeHoldReason ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) => closeBooth(chapterId, selectedBooth.id, selectedBooth.version, key),
                              'Booth event closed! All stock, adjustment, and cash checks passed.',
                              () => setClosureBlockers([]),
                            )
                          }
                        >
                          Close Booth Event
                        </button>
                      </div>
                    </div>
                  </div>
                </div>
              </>
            )}
            <Stage4OperationRecoveryPanel
              chapterId={chapterId}
              domain="booth"
              defaultOperationName="closeBooth"
              lastActionKey={lastKey}
            />
          </section>
        )}

        {/* Adjustments & Claims */}
        {section === 'adj' && (
          <section className="p03-card surface-card form-stack">
            <div className="p02-members-grid">
              <div className="s2-panel form-stack">
                <div className="p03-card-header-row">
                  <h2 className="p03-section-title">Adjustments &amp; Claims ({filteredAdjs.length})</h2>
                  <select
                    className="form-control"
                    value={adjStatusFilter}
                    onChange={(e) => setAdjStatusFilter((e.target.value || '') as AdjStatus | '')}
                  >
                    <option value="">All statuses</option>
                    <option value="draft">Draft</option>
                    <option value="pending_inspection">Pending Inspection</option>
                    <option value="pending_recount">Pending Recount</option>
                    <option value="pending_approval">Pending Approval</option>
                    <option value="pending_second_approval">Pending Second Approval</option>
                    <option value="approved">Approved</option>
                    <option value="posted_pending_followup">Posted — Follow-up Open</option>
                    <option value="resolved">Resolved</option>
                  </select>
                </div>

                {filteredAdjs.map((a) => (
                  <article
                    key={a.id}
                    className={`p03-history-card ${activeAdj?.id === a.id ? 'is-search-match' : ''}`}
                  >
                    <div className="p03-history-head">
                      <div className="p03-history-title-group">
                        <strong>{a.reference_number ?? 'Draft Adjustment'}</strong>
                        <span className="s2-badge is-neutral">{a.adj_kind}</span>
                        <span className="s2-badge is-warning">{a.status}</span>
                      </div>
                      <button
                        type="button"
                        className="p02-compact-btn"
                        onClick={() => {
                          setSelectedAdjId(a.id);
                          setInspEvidence(null);
                          setRecountEvidence(null);
                          setReplAckBinding(null);
                          setQuarantineEvidence(null);
                        }}
                      >
                        Open
                      </button>
                    </div>
                    <div className="p03-history-meta">
                      <span>Prepared by {a.prepared_by.display_name}</span>
                      <span>Rev. {a.version}</span>
                    </div>
                  </article>
                ))}

                <hr />
                <div className="p03-card-header-row">
                  <h4 className="s2-panel-title">
                    {editingAdjId ? 'Edit Adjustment Draft' : 'Create New Adjustment Draft'}
                  </h4>
                  {editingAdjId && (
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      onClick={() => {
                        setEditingAdjId(null);
                        setEditingAdjVersion(null);
                      }}
                    >
                      Cancel Edit
                    </button>
                  )}
                </div>
                <label className="form-group">
                  <span className="form-label">Adjustment Type</span>
                  <select
                    className="form-control"
                    value={adjKind}
                    disabled={Boolean(editingAdjId)}
                    onChange={(e) => setAdjKind(e.target.value as AdjKind)}
                  >
                    <option value="claim_even_exchange">Customer Claim — Even Exchange</option>
                    <option value="claim_defective_replacement">Customer Claim — Defective Replacement</option>
                    <option value="claim_unequal_exchange">Customer Claim — Unequal Exchange</option>
                    <option value="claim_return_refund">Customer Claim — Return &amp; Refund</option>
                    <option value="booth_count_variance">Booth Count Variance</option>
                    <option value="booth_damage">Booth Stock Damage</option>
                    <option value="stockroom_count_variance">Stockroom Count Variance / Later-Found Stock</option>
                  </select>
                </label>

                {adjKind.startsWith('claim_') ? (
                  <>
                    <SearchableRecordPicker
                      id="adj-claim-source"
                      label="Original Sale or Delivery Receipt"
                      options={claimSources.map((cs) => {
                        const key =
                          cs.source_track === 'track1'
                            ? `t1:${cs.customer_dr_id}`
                            : `t2:${cs.booth_sale_id}`;
                        return {
                          id: key,
                          primaryLabel:
                            cs.source_track === 'track1'
                              ? `Customer Sale ${cs.receipt_reference} / ${cs.customer_dr_reference}`
                              : `Booth Receipt ${cs.receipt_reference}`,
                          secondaryLabel: `${cs.buyer_label ?? 'Walk-in'} · deadline ${formatManilaTime(cs.claim_deadline_at)}`,
                          badge: cs.source_track === 'track1' ? 'Customer Sale' : 'Booth Sale',
                          badgeTone: 'ready' as const,
                          searchText: `${cs.receipt_reference} ${cs.customer_dr_reference ?? ''} ${cs.buyer_label ?? ''}`,
                          meta: cs,
                        };
                      })}
                      valueId={selectedSourceKey}
                      onSelect={(opt) => {
                        setSelectedSourceKey(opt?.id ?? '');
                        setClaimLineDrafts(deriveInitialClaimLineDrafts(opt?.meta ?? null));
                        setClaimEvidence(null);
                      }}
                      emptyMessage="No eligible customer sales or booth receipts available for claims."
                      placeholder="Select verified customer sale or booth receipt..."
                    />
                    {selectedClaimSource && (
                      <>
                        <div className="form-stack">
                          <span className="form-label">Claim Lines (keyed per source line)</span>
                          {selectedClaimSource.lines.map((line) => {
                            const draft = claimLineDrafts[line.source_line_id] ?? {
                              sourceLineId: line.source_line_id,
                              selected: Number(line.remaining_claimable_quantity) > 0,
                              quantity: line.remaining_claimable_quantity,
                            };
                            return (
                              <div key={line.source_line_id} className="s2-panel form-stack">
                                <div className="p03-card-header-row">
                                  <label className="p03-chip-wrap">
                                    <input
                                      type="checkbox"
                                      checked={draft.selected}
                                      onChange={(e) => {
                                        const checked = e.target.checked;
                                        setClaimLineDrafts((prev) => ({
                                          ...prev,
                                          [line.source_line_id]: {
                                            sourceLineId: line.source_line_id,
                                            selected: checked,
                                            quantity: prev[line.source_line_id]?.quantity ?? line.remaining_claimable_quantity,
                                          },
                                        }));
                                      }}
                                    />
                                    <strong>
                                      {line.variant_code} — {line.variant_label}
                                    </strong>
                                  </label>
                                  <span className="s2-muted-sm">
                                    Original: {line.original_actual_quantity} · Remaining Claimable: {line.remaining_claimable_quantity}
                                  </span>
                                </div>
                                <label className="form-group">
                                  <span className="form-label">Claimed Quantity</span>
                                  <input
                                    type="text"
                                    className="form-control"
                                    disabled={!draft.selected}
                                    value={draft.quantity}
                                    onChange={(e) => {
                                      const nextVal = e.target.value;
                                      setClaimLineDrafts((prev) => ({
                                        ...prev,
                                        [line.source_line_id]: {
                                          sourceLineId: line.source_line_id,
                                          selected: prev[line.source_line_id]?.selected ?? true,
                                          quantity: nextVal,
                                        },
                                      }));
                                    }}
                                  />
                                </label>
                              </div>
                            );
                          })}
                        </div>
                        <Stage2EvidenceUploader
                          chapterId={chapterId}
                          purpose="adj_claim_evidence"
                          recordId={
                            selectedClaimSource.source_track === 'track1'
                              ? selectedClaimSource.official_receipt_id
                              : selectedClaimSource.booth_sale_id
                          }
                          recordLabel={`Claim Source ${selectedClaimSource.receipt_reference}`}
                          selectedBinding={claimEvidence}
                          onSelectBinding={setClaimEvidence}
                          reloadToken={evidenceSignal}
                        />
                      </>
                    )}
                  </>
                ) : adjKind === 'booth_count_variance' || adjKind === 'booth_damage' ? (
                  <div className="form-stack">
                    <div className="p03-two-col">
                      <SearchableRecordPicker
                        id="adj-variance-booth"
                        label="Booth"
                        options={booths.map((b) => ({
                          id: b.id,
                          primaryLabel: `${b.setup.name} (${b.reference ?? 'Draft'})`,
                          secondaryLabel: `${b.status} · v${b.version}`,
                          searchText: `${b.setup.name} ${b.reference ?? ''} ${b.status}`,
                          meta: b,
                        }))}
                        valueId={varianceBoothId || selectedBoothId}
                        onSelect={(opt) => {
                          setVarianceBoothId(opt?.id ?? '');
                          setVarianceClosingCountId('');
                          setVarianceLineDrafts([]);
                        }}
                        emptyMessage="No booths found in this chapter."
                        placeholder="Select booth..."
                      />
                      <SearchableRecordPicker
                        id="adj-variance-closing-count"
                        label="Booth Closing Count"
                        options={varianceBoothCounts.map((c) => ({
                          id: c.id,
                          primaryLabel: `Closing Count · ${formatManilaTime(c.counted_at)}`,
                          secondaryLabel: `${c.lines.map((l) => candidates.describeVariant(l.variant_id)).join(', ')} · ${describeOfficer(c.recorded_by)}`,
                          badge: `${c.lines.length} line(s)`,
                          badgeTone: 'ready' as const,
                          searchText: `${c.counted_at} ${c.lines.map((l) => candidates.describeVariant(l.variant_id)).join(' ')}`,
                          meta: c,
                        }))}
                        valueId={varianceClosingCountId || selectedCountId}
                        onSelect={(opt) => {
                          setVarianceClosingCountId(opt?.id ?? '');
                          if (opt?.meta) {
                            setVarianceLineDrafts(
                              deriveVarianceDraftsFromBoothCount(
                                opt.meta,
                                adjKind === 'booth_damage' ? 'booth_damage' : 'booth_count_variance',
                              ),
                            );
                          }
                        }}
                        emptyMessage="No closing counts recorded for this booth yet."
                        placeholder="Select closing count..."
                      />
                    </div>
                  </div>
                ) : (
                  <div className="form-stack">
                    <div className="p03-two-col">
                      <label className="form-group">
                        <span className="form-label">Stockroom Count Kind</span>
                        <select
                          className="form-control"
                          value={varianceCountKind}
                          onChange={(e) => {
                            const nextKind = e.target.value as 'routine_count' | 'later_found_after_opening_ipc';
                            setVarianceCountKind(nextKind);
                            if (nextKind === 'routine_count') {
                              setVarianceOpeningIpcId('');
                            }
                          }}
                        >
                          <option value="routine_count">Routine Stockroom Count</option>
                          <option value="later_found_after_opening_ipc">Later Found After Opening Count</option>
                        </select>
                      </label>
                      <SearchableRecordPicker
                        id="adj-stockroom-count-record"
                        label="Stockroom Count Record"
                        options={(() => {
                            const opts: Array<{
                              id: string;
                              primaryLabel: string;
                              secondaryLabel: string;
                              badge: string;
                              badgeTone: 'ready' | 'neutral';
                              searchText: string;
                              meta: {
                                kind: 'ipc' | 'count' | 'rm';
                                ipc?: Stage4IpcSummary;
                                count?: Pick<BoothCount, 'id' | 'lines'>;
                              };
                            }> = [];
                          const seen = new Set<string>();
                          for (const ipc of ipcs) {
                            seen.add(ipc.id);
                            opts.push({
                              id: ipc.id,
                              primaryLabel: ipc.reference ?? `Opening Count · Rev. ${ipc.revision ?? 1}`,
                              secondaryLabel: `Opening Count (${ipc.state ?? ipc.status ?? 'posted'})`,
                              badge: 'Opening Count',
                              badgeTone: 'ready',
                              searchText: `${ipc.reference ?? ''} opening count ${ipc.state ?? ''}`,
                              meta: { kind: 'ipc', ipc },
                            });
                          }
                          for (const rm of openingRms) {
                            if (seen.has(rm.id)) continue;
                            seen.add(rm.id);
                            opts.push({
                              id: rm.id,
                              primaryLabel: rm.reference ?? `Opening Receipt · Rev. ${rm.revision ?? 1}`,
                              secondaryLabel: `Opening Receipt (${rm.state ?? rm.status ?? 'posted'})`,
                              badge: 'Opening Receipt',
                              badgeTone: 'neutral',
                              searchText: `${rm.reference ?? ''} opening receipt`,
                              meta: { kind: 'rm' },
                            });
                          }
                          for (const pc of controlReport?.physical_counts ?? []) {
                            if (seen.has(pc.id)) continue;
                            seen.add(pc.id);
                            opts.push({
                              id: pc.id,
                              primaryLabel: `Physical Count · ${formatManilaTime(pc.counted_at)}`,
                              secondaryLabel: `${describeBooth(pc.booth_id)} · ${pc.lines.length} line(s)`,
                              badge: 'Count',
                              badgeTone: 'ready',
                              searchText: `${pc.counted_at} ${describeBooth(pc.booth_id)}`,
                              meta: { kind: 'count', count: { id: pc.id, lines: pc.lines } },
                            });
                          }
                          return opts;
                        })()}
                        valueId={varianceCountRecordId}
                        onSelect={(opt) => {
                          const nextId = opt?.id ?? '';
                          setVarianceCountRecordId(nextId);
                          if (opt?.meta.kind === 'ipc' && opt.meta.ipc) {
                            const derived = deriveVarianceDraftsFromIpc(opt.meta.ipc);
                            setVarianceLineDrafts(
                              derived.length > 0
                                ? derived
                                : [
                                    {
                                      source_line_id: nextId || 'line-1',
                                      variant_id: candidates.variantOptions[0]?.id ?? '',
                                      stock_lot_id: null,
                                      expected_quantity: '0',
                                      counted_quantity: '1',
                                    },
                                  ],
                            );
                          } else if (opt?.meta.kind === 'count' && opt.meta.count) {
                            setVarianceLineDrafts(deriveVarianceDraftsFromBoothCount(opt.meta.count, 'booth_count_variance'));
                          } else if (nextId) {
                            setVarianceLineDrafts([
                              {
                                source_line_id: nextId,
                                variant_id: candidates.variantOptions[0]?.id ?? '',
                                stock_lot_id: null,
                                expected_quantity: '0',
                                counted_quantity: '1',
                              },
                            ]);
                          }
                        }}
                        emptyMessage="No opening counts, receipts, or physical count records loaded."
                        placeholder="Search stockroom count record..."
                      />
                    </div>
                    {varianceCountKind === 'later_found_after_opening_ipc' && (
                      <SearchableRecordPicker
                        id="adj-stockroom-opening-ipc"
                        label="Opening Inventory Count Reference"
                        options={ipcs.map((ipc) => ({
                          id: ipc.id,
                          primaryLabel: ipc.reference ?? `Opening Count · Rev. ${ipc.revision ?? 1}`,
                          secondaryLabel: `${ipc.state ?? ipc.status ?? 'posted'}`,
                          badge: 'Opening Count',
                          badgeTone: 'ready' as const,
                          searchText: `${ipc.reference ?? ''} ${ipc.state ?? ''}`,
                          meta: ipc,
                        }))}
                        valueId={varianceOpeningIpcId}
                        onSelect={(opt) => setVarianceOpeningIpcId(opt?.id ?? '')}
                        emptyMessage="No opening inventory counts available."
                        placeholder="Select opening inventory count..."
                      />
                    )}
                  </div>
                )}

                {!adjKind.startsWith('claim_') && (
                  <div className="form-stack">
                    <div className="p03-card-header-row">
                      <span className="form-label">Variance / Damage Lines ({varianceLineDrafts.length})</span>
                      <button
                        type="button"
                        className="btn-batcave-secondary p02-compact-btn"
                        onClick={() =>
                          setVarianceLineDrafts((prev) => [
                            ...prev,
                            {
                              source_line_id: `${varianceClosingCountId || varianceCountRecordId || 'line'}-${prev.length + 1}`,
                              variant_id: candidates.variantOptions[0]?.id ?? '',
                              stock_lot_id: null,
                              expected_quantity: '0',
                              counted_quantity: '1',
                            },
                          ])
                        }
                      >
                        + Add Line
                      </button>
                    </div>
                    {varianceLineDrafts.map((vLine, idx) => (
                      <div key={`${vLine.source_line_id}-${idx}`} className="s2-panel form-stack">
                        <div className="p03-two-col">
                          <SearchableRecordPicker
                            id={`variance-variant-${idx}`}
                            label="Item Variant"
                            options={candidates.variantOptions}
                            valueId={vLine.variant_id}
                            onSelect={(opt) =>
                              setVarianceLineDrafts((prev) =>
                                prev.map((row, i) => (i === idx ? { ...row, variant_id: opt?.id ?? '' } : row)),
                              )
                            }
                            placeholder="Select variant..."
                          />
                          <SearchableRecordPicker
                            id={`variance-lot-${idx}`}
                            label="Affected Stock Lot (optional)"
                            options={buildLotPickerOptions({
                              stockLots,
                              candidateLots: candidates.lots,
                              checkouts: boothCheckouts,
                              lotDetailsById,
                              describeVariant: candidates.describeVariant,
                              describeLocation: candidates.describeLocation,
                              variantIdFilter: vLine.variant_id || undefined,
                            })}
                            valueId={vLine.stock_lot_id ?? ''}
                            onSelect={(opt) =>
                              setVarianceLineDrafts((prev) =>
                                prev.map((row, i) => (i === idx ? { ...row, stock_lot_id: opt?.id ?? null } : row)),
                              )
                            }
                            emptyMessage="Optional: select affected lot if applicable."
                            placeholder="Optional stock lot..."
                          />
                        </div>
                        <div className="p03-two-col">
                          <label className="form-group">
                            <span className="form-label">Expected Qty</span>
                            <input
                              type="text"
                              className="form-control"
                              value={vLine.expected_quantity}
                              onChange={(e) => {
                                const next = e.target.value;
                                setVarianceLineDrafts((prev) =>
                                  prev.map((row, i) => (i === idx ? { ...row, expected_quantity: next } : row)),
                                );
                              }}
                            />
                          </label>
                          <label className="form-group">
                            <span className="form-label">Counted Qty</span>
                            <input
                              type="text"
                              className="form-control"
                              value={vLine.counted_quantity}
                              onChange={(e) => {
                                const next = e.target.value;
                                setVarianceLineDrafts((prev) =>
                                  prev.map((row, i) => (i === idx ? { ...row, counted_quantity: next } : row)),
                                );
                              }}
                            />
                          </label>
                        </div>
                        {varianceLineDrafts.length > 1 && (
                          <button
                            type="button"
                            className="btn-batcave-secondary p02-compact-btn"
                            onClick={() =>
                              setVarianceLineDrafts((prev) => prev.filter((_, i) => i !== idx))
                            }
                          >
                            Remove Line
                          </button>
                        )}
                      </div>
                    ))}
                  </div>
                )}

                <label className="form-group">
                  <span className="form-label">Adjustment Reason</span>
                  <input
                    type="text"
                    className="form-control"
                    value={adjReason}
                    onChange={(e) => setAdjReason(e.target.value)}
                  />
                </label>
                {(() => {
                  const selectedClaimLines = selectedClaimSource
                    ? selectedClaimSource.lines
                        .map((line) => {
                          const d = claimLineDrafts[line.source_line_id];
                          return d && d.selected && Number(d.quantity.trim()) > 0
                            ? { source_line_id: line.source_line_id, claimed_quantity: d.quantity.trim() }
                            : null;
                        })
                        .filter((x): x is { source_line_id: string; claimed_quantity: string } => x !== null)
                    : [];
                  const validVarianceLines = varianceLineDrafts.filter(
                    (l) => l.source_line_id.trim() !== '' && l.variant_id.trim() !== '',
                  );
                  const canSubmitAdjDraft = adjKind.startsWith('claim_')
                    ? Boolean(selectedClaimSource && selectedClaimLines.length > 0 && claimEvidence)
                    : adjKind === 'stockroom_count_variance'
                      ? Boolean(
                          varianceCountRecordId.trim() &&
                            validVarianceLines.length > 0 &&
                            (varianceCountKind !== 'later_found_after_opening_ipc' || varianceOpeningIpcId.trim()),
                        )
                      : Boolean(
                          (varianceBoothId || selectedBoothId).trim() &&
                            (varianceClosingCountId || selectedCountId).trim() &&
                            validVarianceLines.length > 0,
                        );
                  return (
                    <button
                      type="button"
                      className="btn-batcave-primary"
                      disabled={busy || writeHeld || !canManageAdj || !adjReason.trim() || !canSubmitAdjDraft}
                      title={actionBlockReason(chapterAccess, 'adjs.manage') ?? writeHoldReason ?? undefined}
                      onClick={() => {
                        const buildDraftInput = () => {
                          if (adjKind.startsWith('claim_') && selectedClaimSource && claimEvidence) {
                            return {
                              adj_kind: adjKind as AdjClaimKind,
                              source:
                                selectedClaimSource.source_track === 'track1'
                                  ? {
                                      source_track: 'track1' as const,
                                      official_receipt_id: selectedClaimSource.official_receipt_id,
                                      customer_dr_id: selectedClaimSource.customer_dr_id,
                                      signed_customer_dr_evidence_id:
                                        selectedClaimSource.signed_customer_dr_evidence_id,
                                    }
                                  : {
                                      source_track: 'track2' as const,
                                      booth_id: selectedClaimSource.booth_id,
                                      booth_sale_id: selectedClaimSource.booth_sale_id,
                                    },
                              reason: adjReason.trim(),
                              lines: selectedClaimLines,
                              claim_evidence: claimEvidence,
                            };
                          }
                          if (adjKind === 'booth_count_variance' || adjKind === 'booth_damage') {
                            return {
                              adj_kind: adjKind,
                              source: {
                                booth_id: (varianceBoothId || selectedBoothId).trim(),
                                booth_closing_count_id: (varianceClosingCountId || selectedCountId).trim(),
                              },
                              reason: adjReason.trim(),
                              lines: validVarianceLines,
                            };
                          }
                          return {
                            adj_kind: 'stockroom_count_variance' as const,
                            source: {
                              count_kind: varianceCountKind,
                              count_record_id: varianceCountRecordId.trim(),
                              opening_ipc_id:
                                varianceCountKind === 'later_found_after_opening_ipc'
                                  ? varianceOpeningIpcId.trim() || null
                                  : null,
                            },
                            reason: adjReason.trim(),
                            lines: validVarianceLines,
                          };
                        };
                        const draftPayload = buildDraftInput();
                        if (editingAdjId && editingAdjVersion !== null) {
                          void executeStage4Op(
                            (key) =>
                              replaceAdj(
                                chapterId,
                                editingAdjId,
                                { ...draftPayload, expected_version: editingAdjVersion },
                                key,
                              ),
                            'Adjustment draft updated.',
                            (updated) => {
                              setSelectedAdjId(updated.id);
                              setEditingAdjId(null);
                              setEditingAdjVersion(null);
                            },
                          );
                        } else {
                          void executeStage4Op(
                            (key) => createAdj(chapterId, draftPayload, key),
                            'Adjustment draft created.',
                            (created) => setSelectedAdjId(created.id),
                          );
                        }
                      }}
                    >
                      {editingAdjId ? 'Save Draft Changes' : 'Create Adjustment Draft'}
                    </button>
                  );
                })()}
              </div>

              {/* Adjustment Detail & Approvals */}
              <div className="s2-panel form-stack">
                {!activeAdj ? (
                  <p className="p03-muted-copy">Select an adjustment on the left to inspect, approve, post, or handle follow-ups.</p>
                ) : (
                  <>
                    <div className="p03-card-header-row">
                      <div>
                        <h3 className="s2-panel-title">
                          {activeAdj.reference_number ?? 'Draft Adjustment'} · {activeAdj.status}
                        </h3>
                        <p className="s2-panel-sub">
                          Pending follow-ups: Replacement {activeAdj.followups.replacement_pending ? 'Yes' : 'No'} ·
                          Quarantine {activeAdj.followups.quarantine_pending ? 'Yes' : 'No'} ·
                          Refund/Credit {activeAdj.followups.financial_pending ? 'Yes' : 'No'} ·
                          Supplier {activeAdj.followups.supplier_pending ? 'Yes' : 'No'}
                        </p>
                      </div>
                      <button
                        type="button"
                        className="btn-batcave-secondary p02-compact-btn"
                        onClick={() => void handlePrint(() => printAdj(chapterId, activeAdj.id))}
                      >
                        Print Slip
                      </button>
                    </div>

                    <div className="s2-btn-row">
                      {(activeAdj.status === 'draft' || activeAdj.status === 'returned_for_revision') &&
                        canManageAdj && (
                          <button
                            type="button"
                            className="btn-batcave-secondary p02-compact-btn"
                            onClick={() => {
                              setEditingAdjId(activeAdj.id);
                              setEditingAdjVersion(activeAdj.version);
                              setAdjKind(activeAdj.adj_kind);
                              setAdjReason(activeAdj.reason);
                              if (isClaimAdj(activeAdj)) {
                                const srcKey =
                                  activeAdj.source.source_track === 'track1'
                                    ? `t1:${activeAdj.source.customer_dr_id}`
                                    : `t2:${activeAdj.source.booth_sale_id}`;
                                setSelectedSourceKey(srcKey);
                                const matchedSource =
                                  claimSources.find((c) =>
                                    c.source_track === 'track1'
                                      ? `t1:${c.customer_dr_id}` === srcKey
                                      : `t2:${c.booth_sale_id}` === srcKey,
                                  ) ?? null;
                                setClaimLineDrafts(deriveInitialClaimLineDrafts(matchedSource, activeAdj.lines));
                                setClaimEvidence(activeAdj.claim_evidence);
                              } else if (
                                activeAdj.adj_kind === 'booth_count_variance' ||
                                activeAdj.adj_kind === 'booth_damage'
                              ) {
                                setVarianceBoothId(activeAdj.source.booth_id);
                                setVarianceClosingCountId(activeAdj.source.booth_closing_count_id);
                                setVarianceLineDrafts(activeAdj.lines.map((l) => ({ ...l })));
                              } else if (activeAdj.adj_kind === 'stockroom_count_variance') {
                                setVarianceCountKind(activeAdj.source.count_kind);
                                setVarianceCountRecordId(activeAdj.source.count_record_id);
                                setVarianceOpeningIpcId(activeAdj.source.opening_ipc_id ?? '');
                                setVarianceLineDrafts(activeAdj.lines.map((l) => ({ ...l })));
                              }
                            }}
                          >
                            Edit Draft
                          </button>
                        )}
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        disabled={busy || writeHeld || !canManageAdj}
                        title={actionBlockReason(chapterAccess, 'adjs.manage') ?? writeHoldReason ?? undefined}
                        onClick={() =>
                          void executeStage4Op(
                            (key) => submitAdj(chapterId, activeAdj.id, activeAdj.version, key),
                            'Adjustment submitted for inspection/recount and independent approval.',
                          )
                        }
                      >
                        Submit
                      </button>
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        disabled={busy || writeHeld || !canPostAdj || activeAdj.status !== 'approved'}
                        title={actionBlockReason(chapterAccess, 'adjs.post') ?? writeHoldReason ?? undefined}
                        onClick={() =>
                          void executeStage4Op(
                            (key) => postAdj(chapterId, activeAdj.id, activeAdj.version, key),
                            'Approved adjustment posted to inventory.',
                          )
                        }
                      >
                        Post Approved Adjustment
                      </button>
                    </div>

                    {/* Claim Inspection vs Variance Recount */}
                    {isClaimAdj(activeAdj) ? (
                      <div className="s2-panel form-stack">
                        <h4 className="s2-panel-title">Claim Inspection (must add up to claimed quantity)</h4>
                        {activeAdj.lines.map((line, idx) => {
                          const d = inspDrafts[line.source_line_id] ?? {
                            source_line_id: line.source_line_id,
                            resalable_quantity: '0',
                            unsalable_nondefective_quantity: '0',
                            defective_quantity: line.claimed_quantity,
                          };
                          return (
                            <div key={line.source_line_id} className="s2-panel form-stack">
                              <div className="p03-chip-wrap">
                                <strong>Line {idx + 1}</strong>
                                <span className="s2-muted-sm">Claimed Qty: {line.claimed_quantity}</span>
                              </div>
                              <div className="p03-two-col">
                                <label className="form-group">
                                  <span className="form-label">Resalable</span>
                                  <input
                                    type="text"
                                    className="form-control"
                                    value={d.resalable_quantity}
                                    onChange={(e) => {
                                      const val = e.target.value;
                                      setInspDrafts((prev) => ({
                                        ...prev,
                                        [line.source_line_id]: { ...d, resalable_quantity: val },
                                      }));
                                    }}
                                  />
                                </label>
                                <label className="form-group">
                                  <span className="form-label">Unsalable Nondefective</span>
                                  <input
                                    type="text"
                                    className="form-control"
                                    value={d.unsalable_nondefective_quantity}
                                    onChange={(e) => {
                                      const val = e.target.value;
                                      setInspDrafts((prev) => ({
                                        ...prev,
                                        [line.source_line_id]: { ...d, unsalable_nondefective_quantity: val },
                                      }));
                                    }}
                                  />
                                </label>
                              </div>
                              <label className="form-group">
                                <span className="form-label">Defective (Quarantine)</span>
                                <input
                                  type="text"
                                  className="form-control"
                                  value={d.defective_quantity}
                                  onChange={(e) => {
                                    const val = e.target.value;
                                    setInspDrafts((prev) => ({
                                      ...prev,
                                      [line.source_line_id]: { ...d, defective_quantity: val },
                                    }));
                                  }}
                                />
                              </label>
                            </div>
                          );
                        })}
                        <Stage2EvidenceUploader
                          chapterId={chapterId}
                          purpose="adj_inspection_evidence"
                          recordId={activeAdj.id}
                          recordLabel={`Inspection — ${activeAdj.reference_number ?? 'Draft Adjustment'}`}
                          selectedBinding={inspEvidence}
                          onSelectBinding={setInspEvidence}
                          reloadToken={evidenceSignal}
                        />
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || writeHeld || !canInspectAdj || !inspEvidence}
                          title={actionBlockReason(chapterAccess, 'adjs.inspect') ?? writeHoldReason ?? undefined}
                          onClick={() => {
                            if (isClaimAdj(activeAdj)) {
                              const lines = activeAdj.lines.map((l) => {
                                const d = inspDrafts[l.source_line_id];
                                return {
                                  source_line_id: l.source_line_id,
                                  resalable_quantity: (d?.resalable_quantity ?? '0').trim(),
                                  unsalable_nondefective_quantity: (d?.unsalable_nondefective_quantity ?? '0').trim(),
                                  defective_quantity: (d?.defective_quantity ?? l.claimed_quantity).trim(),
                                };
                              });
                              void executeStage4Op(async (key) => {
                                const sha256 = await computeCanonicalSnapshotSha256({
                                  adj_id: activeAdj.id,
                                  material_version: activeAdj.material_version,
                                  lines,
                                });
                                return recordAdjInspection(
                                  chapterId,
                                  activeAdj.id,
                                  {
                                    expected_version: activeAdj.version,
                                    lines,
                                    evidence: {
                                      snapshot: {
                                        target: { purpose: 'adj_inspection_evidence', record_id: activeAdj.id },
                                        material_version: activeAdj.material_version,
                                        sha256,
                                      },
                                      bytes: inspEvidence!,
                                    },
                                  },
                                  key,
                                );
                              }, 'Pre-approval claim inspection recorded.');
                            }
                          }}
                        >
                          Record Inspection
                        </button>
                      </div>
                    ) : (
                      <div className="s2-panel form-stack">
                        <h4 className="s2-panel-title">Independent Recount (Variance / Damage)</h4>
                        {activeAdj.lines.map((line) => (
                          <label key={line.source_line_id} className="form-group">
                            <span className="form-label">
                              {candidates.describeVariant(line.variant_id)} (Expected {line.expected_quantity} · Prior {line.counted_quantity})
                            </span>
                            <input
                              type="text"
                              className="form-control"
                              value={recountDrafts[line.source_line_id] ?? line.counted_quantity}
                              onChange={(e) => {
                                const val = e.target.value;
                                setRecountDrafts((prev) => ({ ...prev, [line.source_line_id]: val }));
                              }}
                            />
                          </label>
                        ))}
                        <Stage2EvidenceUploader
                          chapterId={chapterId}
                          purpose="adj_variance_count_sheet"
                          recordId={activeAdj.id}
                          recordLabel={`Recount — ${activeAdj.reference_number ?? 'Draft Adjustment'}`}
                          selectedBinding={recountEvidence}
                          onSelectBinding={setRecountEvidence}
                          reloadToken={evidenceSignal}
                        />
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || writeHeld || !canRecountAdj || !recountEvidence}
                          title={actionBlockReason(chapterAccess, 'adjs.recount') ?? writeHoldReason ?? undefined}
                          onClick={() => {
                            const lines = activeAdj.lines.map((l) => ({
                              source_line_id: l.source_line_id,
                              recounted_quantity: (recountDrafts[l.source_line_id] ?? l.counted_quantity).trim(),
                            }));
                            void executeStage4Op(async (key) => {
                              const sha256 = await computeCanonicalSnapshotSha256({
                                adj_id: activeAdj.id,
                                material_version: activeAdj.material_version,
                                lines,
                              });
                              return recordAdjRecount(
                                chapterId,
                                activeAdj.id,
                                {
                                  expected_version: activeAdj.version,
                                  lines,
                                  evidence: {
                                    snapshot: {
                                      target: { purpose: 'adj_variance_count_sheet', record_id: activeAdj.id },
                                      material_version: activeAdj.material_version,
                                      sha256,
                                    },
                                    bytes: recountEvidence!,
                                  },
                                },
                                key,
                              );
                            }, 'Independent recount recorded.');
                          }}
                        >
                          Record Independent Recount
                        </button>
                      </div>
                    )}

                    <Gov06ApprovalRouteCard
                      adj={activeAdj}
                      actorUserId={userId}
                      onSelectSlot={(s) => setApprovalSlot(s)}
                    />

                    <div className="s2-panel form-stack">
                      <div className="p03-two-col">
                        <label className="form-group">
                          <span className="form-label">Approval Slot</span>
                          <select
                            className="form-control"
                            value={effectiveApprovalSlot}
                            onChange={(e) => setApprovalSlot(e.target.value as AdjApprovalSlot)}
                          >
                            {activeAdj.approval_route.required_slots.map((s) => (
                              <option key={s} value={s}>
                                {s}
                                {activeAdj.approval_route.remaining_slots.includes(s) ? ' (pending)' : ' (completed)'}
                              </option>
                            ))}
                          </select>
                        </label>
                        <label className="form-group">
                          <span className="form-label">Decision Reason</span>
                          <input
                            type="text"
                            className="form-control"
                            value={approvalReason}
                            onChange={(e) => setApprovalReason(e.target.value)}
                          />
                        </label>
                      </div>
                      <div className="s2-btn-row">
                        <button
                          type="button"
                          className="btn-batcave-primary p02-compact-btn"
                          disabled={busy || writeHeld || !canApproveAdj || !approvalReason.trim()}
                          title={actionBlockReason(chapterAccess, 'adjs.approve') ?? writeHoldReason ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) =>
                                approveAdj(
                                  chapterId,
                                  activeAdj.id,
                                  {
                                    expected_version: activeAdj.version,
                                    slot: effectiveApprovalSlot,
                                    reason: approvalReason.trim(),
                                  },
                                  key,
                                ),
                              `Recorded ${effectiveApprovalSlot} approval.`,
                            )
                          }
                        >
                          Approve Slot
                        </button>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || writeHeld || !canApproveAdj || !approvalReason.trim()}
                          title={actionBlockReason(chapterAccess, 'adjs.approve') ?? writeHoldReason ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) =>
                                returnAdjForRevision(chapterId, activeAdj.id, activeAdj.version, approvalReason.trim(), key),
                              'Adjustment returned for revision.',
                            )
                          }
                        >
                          Return
                        </button>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || writeHeld || !canApproveAdj || !approvalReason.trim()}
                          title={actionBlockReason(chapterAccess, 'adjs.approve') ?? writeHoldReason ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) => rejectAdj(chapterId, activeAdj.id, activeAdj.version, approvalReason.trim(), key),
                              'Adjustment rejected (inventory unchanged).',
                            )
                          }
                        >
                          Reject
                        </button>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || writeHeld || !canManageAdj || !approvalReason.trim()}
                          title={actionBlockReason(chapterAccess, 'adjs.manage') ?? writeHoldReason ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) => reviseAdj(chapterId, activeAdj.id, activeAdj.version, approvalReason.trim(), key),
                              'Adjustment reopened for revision.',
                            )
                          }
                        >
                          Revise
                        </button>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || writeHeld || !canManageAdj || !approvalReason.trim()}
                          title={actionBlockReason(chapterAccess, 'adjs.manage') ?? writeHoldReason ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) => cancelAdj(chapterId, activeAdj.id, activeAdj.version, approvalReason.trim(), key),
                              'Adjustment canceled.',
                            )
                          }
                        >
                          Cancel
                        </button>
                      </div>
                    </div>

                    {/* Replacement Handover & Quarantine Disposition */}
                    {isClaimAdj(activeAdj) && activeAdj.replacement_entitlement.length > 0 && (
                      <div className="s2-panel form-stack">
                        <h4 className="s2-panel-title">Replacement Handover (Dual-Mode Acknowledgment)</h4>
                        <SearchableRecordPicker
                          id="adj-repl-recipient"
                          label="Replacement Recipient"
                          options={officers.map((o) => ({
                            id: o.user_id,
                            primaryLabel: o.display_name,
                            secondaryLabel: `${o.public_id} · ${o.duties.join(', ')}`,
                            badge: 'Officer',
                            badgeTone: 'ready' as const,
                            searchText: `${o.display_name} ${o.public_id}`,
                            meta: o,
                          }))}
                          valueId={replRecipientId}
                          onSelect={(opt) => setReplRecipientId(opt?.id ?? '')}
                          emptyMessage="No authorized officers loaded for this chapter."
                          placeholder="Select officer/custodian recipient"
                        />
                        {!activeAdj.replacement_handover ? (
                          <>
                            {activeAdj.replacement_entitlement.map((ent) => {
                              const alloc = replAllocations[ent.source_line_id] ?? {
                                source_line_id: ent.source_line_id,
                                variant_id: ent.variant_id,
                                stock_lot_id: '',
                                basis_segment_id: '',
                                offset_quantity: '0',
                                quantity: ent.quantity,
                                unit_value_php: ent.unit_value_php,
                              };
                              const lotOpts = buildLotPickerOptions({
                                stockLots,
                                candidateLots: candidates.lots,
                                lotDetailsById,
                                describeVariant: candidates.describeVariant,
                                describeLocation: candidates.describeLocation,
                                variantIdFilter: ent.variant_id,
                                custodyFilter: 'stockroom',
                              });
                              const segOpts = buildSegmentPickerOptions({
                                lotId: alloc.stock_lot_id,
                                lotDetailsById,
                                lotEligibilityById,
                              });
                              return (
                                <div key={ent.source_line_id} className="s2-panel form-stack">
                                  <div className="p03-chip-wrap">
                                    <strong>{candidates.describeVariant(ent.variant_id)}</strong>
                                    <span className="s2-muted-sm">
                                      Entitled Qty: {ent.quantity} · Unit ₱{ent.unit_value_php}
                                    </span>
                                  </div>
                                  <div className="p03-two-col">
                                    <SearchableRecordPicker
                                      id={`adj-repl-lot-${ent.source_line_id}`}
                                      label="Eligible Stockroom Lot"
                                      options={lotOpts}
                                      valueId={alloc.stock_lot_id}
                                      onSelect={(opt) => {
                                        const nextLotId = opt?.id ?? '';
                                        if (nextLotId) {
                                          void ensureLotInspectDetails(nextLotId, 'sale');
                                        }
                                        const nextSegs = nextLotId
                                          ? buildSegmentPickerOptions({
                                              lotId: nextLotId,
                                              lotDetailsById,
                                              lotEligibilityById,
                                            })
                                          : [];
                                        setReplAllocations((prev) => ({
                                          ...prev,
                                          [ent.source_line_id]: {
                                            ...alloc,
                                            stock_lot_id: nextLotId,
                                            basis_segment_id: nextSegs[0]?.meta.basis_segment_id ?? '',
                                            offset_quantity: nextSegs[0]?.meta.offset_quantity ?? '0',
                                          },
                                        }));
                                      }}
                                      emptyMessage="No eligible usable stockroom lots found for this variant."
                                      placeholder="Select usable stockroom lot..."
                                    />
                                    <SearchableRecordPicker
                                      id={`adj-repl-seg-${ent.source_line_id}`}
                                      label="Free Stock Basis Segment"
                                      options={segOpts}
                                      valueId={alloc.basis_segment_id}
                                      onSelect={(opt) =>
                                        setReplAllocations((prev) => ({
                                          ...prev,
                                          [ent.source_line_id]: {
                                            ...alloc,
                                            basis_segment_id: opt?.meta.basis_segment_id ?? '',
                                            offset_quantity: opt?.meta.offset_quantity ?? '0',
                                          },
                                        }))
                                      }
                                      emptyMessage="Select an eligible stockroom lot first."
                                      placeholder="Select stock basis segment..."
                                    />
                                  </div>
                                </div>
                              );
                            })}
                            {(() => {
                              const replLines = activeAdj.replacement_entitlement.map((ent) => {
                                const alloc = replAllocations[ent.source_line_id];
                                return {
                                  source_line_id: ent.source_line_id,
                                  variant_id: ent.variant_id,
                                  stock_lot_id: alloc?.stock_lot_id ?? '',
                                  basis_segment_id: alloc?.basis_segment_id ?? '',
                                  offset_quantity: alloc?.offset_quantity ?? '0',
                                  quantity: ent.quantity,
                                  unit_value_php: ent.unit_value_php,
                                };
                              });
                              const allReady = replLines.every(
                                (l) => l.stock_lot_id.trim() !== '' && l.basis_segment_id.trim() !== '',
                              );
                              return (
                                <button
                                  type="button"
                                  className="btn-batcave-secondary p02-compact-btn"
                                  disabled={busy || writeHeld || !canHandoverAdj || !replRecipientId.trim() || !allReady}
                                  title={actionBlockReason(chapterAccess, 'adjs.handover') ?? writeHoldReason ?? undefined}
                                  onClick={() =>
                                    void executeStage4Op(
                                      (key) =>
                                        prepareAdjReplacementHandover(
                                          chapterId,
                                          activeAdj.id,
                                          {
                                            expected_version: activeAdj.version,
                                            recipient_id: replRecipientId.trim(),
                                            lines: replLines,
                                          },
                                          key,
                                        ),
                                      'Replacement handover prepared.',
                                    )
                                  }
                                >
                                  Prepare Replacement Handover
                                </button>
                              );
                            })()}
                          </>
                        ) : (
                          <>
                            {activeAdj.replacement_handover.status === 'prepared' && (
                              <>
                                <div className="p03-filter-pill-bar">
                                  <button
                                    type="button"
                                    className={`p03-filter-pill ${replAckMode === 'canvas_signature' ? 'is-active' : ''}`}
                                    onClick={() => setReplAckMode('canvas_signature')}
                                  >
                                    On-Device Signature
                                  </button>
                                  <button
                                    type="button"
                                    className={`p03-filter-pill ${replAckMode === 'signed_paper_scan' ? 'is-active' : ''}`}
                                    onClick={() => setReplAckMode('signed_paper_scan')}
                                  >
                                    Paper Scan
                                  </button>
                                </div>
                                {replAckMode === 'canvas_signature' ? (
                                  <CustomerDrSignaturePad
                                    chapterId={chapterId}
                                    releaseId={activeAdj.replacement_handover.id}
                                    recordLabel={`Replacement ${activeAdj.reference_number ?? 'Draft'}`}
                                    purpose="adj_replacement_acknowledgment"
                                    onUploaded={(r) => setReplAckBinding(r.binding)}
                                  />
                                ) : (
                                  <Stage2EvidenceUploader
                                    chapterId={chapterId}
                                    purpose="adj_replacement_acknowledgment"
                                    recordId={activeAdj.replacement_handover.id}
                                    recordLabel="Replacement Handover"
                                    selectedBinding={replAckBinding}
                                    onSelectBinding={setReplAckBinding}
                                    reloadToken={evidenceSignal}
                                  />
                                )}
                                <button
                                  type="button"
                                  className="btn-batcave-primary p02-compact-btn"
                                  disabled={
                                    busy ||
                                    writeHeld ||
                                    !canHandoverAdj ||
                                    !replAckBinding ||
                                    !(
                                      activeAdj.replacement_handover.material.recipient_id ||
                                      replRecipientId.trim()
                                    )
                                  }
                                  title={actionBlockReason(chapterAccess, 'adjs.handover') ?? writeHoldReason ?? undefined}
                                  onClick={() =>
                                    void executeStage4Op(
                                      (key) =>
                                        matchAdjReplacementAcknowledgment(
                                          chapterId,
                                          activeAdj.id,
                                          {
                                            expected_version: activeAdj.version,
                                            mode: replAckMode,
                                            recipient_id:
                                              activeAdj.replacement_handover!.material.recipient_id ||
                                              replRecipientId.trim(),
                                            acknowledged_at: nowUtcInstant(),
                                            snapshot: activeAdj.replacement_handover!.snapshot,
                                            bytes: replAckBinding!,
                                            handover_id: activeAdj.replacement_handover!.id,
                                          },
                                          key,
                                        ),
                                      'Replacement acknowledgment matched.',
                                    )
                                  }
                                >
                                  Match Replacement Acknowledgment
                                </button>
                              </>
                            )}
                            {activeAdj.replacement_handover.status === 'matched' &&
                              activeAdj.replacement_handover.acknowledgment && (
                                <button
                                  type="button"
                                  className="btn-batcave-primary p02-compact-btn"
                                  disabled={busy || writeHeld || !canHandoverAdj}
                                  title={actionBlockReason(chapterAccess, 'adjs.handover') ?? writeHoldReason ?? undefined}
                                  onClick={() =>
                                    void executeStage4Op(
                                      (key) =>
                                        postAdjReplacementHandover(
                                          chapterId,
                                          activeAdj.id,
                                          {
                                            expected_version: activeAdj.version,
                                            handover_id: activeAdj.replacement_handover!.id,
                                            acknowledgment_id:
                                              activeAdj.replacement_handover!.acknowledgment!.acknowledgment_id,
                                          },
                                          key,
                                        ),
                                      'Replacement stock deducted once!',
                                    )
                                  }
                                >
                                  Post Replacement Handover
                                </button>
                              )}
                          </>
                        )}
                      </div>
                    )}

                    <details className="s2-panel">
                      <summary className="s2-panel-title">Quarantine Disposition ({activeAdj.quarantine_dispositions.length})</summary>
                      <div className="form-stack">
                        <div className="p03-two-col">
                          <SearchableRecordPicker
                            id="adj-quarantine-lot"
                            label="Quarantine Lot"
                            options={(() => {
                              const qLots = buildLotPickerOptions({
                                stockLots,
                                candidateLots: candidates.lots,
                                lotDetailsById,
                                describeVariant: candidates.describeVariant,
                                describeLocation: candidates.describeLocation,
                                custodyFilter: 'quarantine',
                              });
                              return qLots.length > 0
                                ? qLots
                                : buildLotPickerOptions({
                                    stockLots,
                                    candidateLots: candidates.lots,
                                    lotDetailsById,
                                    describeVariant: candidates.describeVariant,
                                    describeLocation: candidates.describeLocation,
                                  });
                            })()}
                            valueId={quarantineLotId}
                            onSelect={(opt) => setQuarantineLotId(opt?.id ?? '')}
                            emptyMessage="No quarantine or damaged lots available."
                            placeholder="Search quarantine / damaged stock lot..."
                          />
                          <label className="form-group">
                            <span className="form-label">Disposition</span>
                            <select
                              className="form-control"
                              value={quarantineDisp}
                              onChange={(e) => setQuarantineDisp(e.target.value as QuarantineDispositionKind)}
                            >
                              <option value="cleared_to_usable">Cleared as Usable</option>
                              <option value="returned_to_supplier">Returned to Supplier</option>
                              <option value="disposed">Disposed / Written Off</option>
                            </select>
                          </label>
                        </div>
                        <div className="p03-two-col">
                          <label className="form-group">
                            <span className="form-label">Quantity</span>
                            <input type="text" className="form-control" value={quarantineQty} onChange={(e) => setQuarantineQty(e.target.value)} />
                          </label>
                          <label className="form-group">
                            <span className="form-label">Reason</span>
                            <input type="text" className="form-control" value={quarantineReason} onChange={(e) => setQuarantineReason(e.target.value)} />
                          </label>
                        </div>
                        <Stage2EvidenceUploader
                          chapterId={chapterId}
                          purpose="adj_quarantine_disposition"
                          recordId={activeAdj.id}
                          recordLabel={`Quarantine Disposition — ${activeAdj.reference_number ?? 'Draft Adjustment'}`}
                          selectedBinding={quarantineEvidence}
                          onSelectBinding={setQuarantineEvidence}
                          reloadToken={evidenceSignal}
                        />
                        <button
                          type="button"
                          className="btn-batcave-primary p02-compact-btn"
                          disabled={
                            busy ||
                            writeHeld ||
                            !canDisposeQuarantine ||
                            !quarantineEvidence ||
                            !quarantineLotId.trim() ||
                            !quarantineQty.trim() ||
                            !quarantineReason.trim()
                          }
                          title={actionBlockReason(chapterAccess, 'adjs.dispose_quarantine') ?? writeHoldReason ?? undefined}
                          onClick={() => {
                            void executeStage4Op(async (key) => {
                              const sha256 = await computeCanonicalSnapshotSha256({
                                adj_id: activeAdj.id,
                                material_version: activeAdj.material_version,
                                stock_lot_id: quarantineLotId.trim(),
                                quantity: quarantineQty.trim(),
                                disposition: quarantineDisp,
                                reason: quarantineReason.trim(),
                              });
                              return recordAdjQuarantineDisposition(
                                chapterId,
                                activeAdj.id,
                                {
                                  expected_version: activeAdj.version,
                                  stock_lot_id: quarantineLotId.trim(),
                                  quantity: quarantineQty.trim(),
                                  disposition: quarantineDisp,
                                  reason: quarantineReason.trim(),
                                  evidence: {
                                    snapshot: {
                                      target: { purpose: 'adj_quarantine_disposition', record_id: activeAdj.id },
                                      material_version: activeAdj.material_version,
                                      sha256,
                                    },
                                    bytes: quarantineEvidence!,
                                  },
                                },
                                key,
                              );
                            }, 'Signed quarantine disposition posted.');
                          }}
                        >
                          Post Quarantine Disposition
                        </button>
                      </div>
                    </details>

                    <details className="s2-panel">
                      <summary className="s2-panel-title">Adjustment History ({adjHistory.length}) &amp; Related Records ({adjRelated.length})</summary>
                      <div className="form-stack">
                        {adjHistory.length === 0 ? (
                          <p className="p03-muted-copy">No audit transitions recorded yet.</p>
                        ) : (
                          <div className="form-stack">
                            {adjHistory.map((h, i) => (
                              <div key={`${h.version}-${i}`} className="p03-history-card">
                                <div className="p03-history-head">
                                  <strong>{h.operation_name}</strong>
                                  <span className="s2-badge is-neutral">{h.status}</span>
                                  <span className="s2-muted-sm">v{h.version}</span>
                                </div>
                                <div className="p03-history-meta">
                                  <span>{h.actor.display_name}</span>
                                  <span>{formatManilaTime(h.occurred_at)}</span>
                                  {h.reason && <span>Reason: {h.reason}</span>}
                                </div>
                              </div>
                            ))}
                          </div>
                        )}
                        {adjRelated.length > 0 && (
                          <div className="form-stack">
                            <span className="form-label">Related Linked Records</span>
                            {adjRelated.map((rel) => (
                              <div key={`${rel.kind}-${rel.id}`} className="p03-card-header-row">
                                <span>
                                  <span className="s2-badge is-neutral">{rel.kind}</span>{' '}
                                  {rel.reference_number ?? rel.label}
                                </span>
                                {rel.kind === 'financial_resolution' && (
                                  <button
                                    type="button"
                                    className="btn-batcave-secondary p02-compact-btn"
                                    onClick={() => {
                                      setSelectedResolutionId(rel.id);
                                      setSection('finance');
                                    }}
                                  >
                                    Open Finance →
                                  </button>
                                )}
                                {rel.kind === 'supplier_followup' && (
                                  <button
                                    type="button"
                                    className="btn-batcave-secondary p02-compact-btn"
                                    onClick={() => {
                                      setSelectedFollowupId(rel.id);
                                      setSection('supplier');
                                    }}
                                  >
                                    Open Follow-up →
                                  </button>
                                )}
                                {rel.kind === 'booth_closing_count' && (
                                  <button
                                    type="button"
                                    className="btn-batcave-secondary p02-compact-btn"
                                    onClick={() => {
                                      setSelectedCountId(rel.id);
                                      setSection('closeout');
                                    }}
                                  >
                                    Open Close-out →
                                  </button>
                                )}
                              </div>
                            ))}
                          </div>
                        )}
                      </div>
                    </details>
                  </>
                )}
              </div>
            </div>
            <Stage4OperationRecoveryPanel
              chapterId={chapterId}
              domain="adj"
              defaultOperationName="approveAdj"
              lastActionKey={lastKey}
            />
          </section>
        )}

        {/* Refunds & Credits */}
        {section === 'finance' && (
          <section className="p03-card surface-card form-stack">
            <div className="p02-members-grid">
              <div className="s2-panel form-stack">
                <h2 className="p03-section-title">Open Obligations ({obligations.length}) &amp; Proposals ({filteredResolutions.length})</h2>
                {obligations.map((ob) => (
                  <article key={ob.obligation_id} className="p03-history-card">
                    <div className="p03-history-head">
                      <strong>{ob.so_reference}</strong>
                      <span className="s2-badge is-warning">{ob.kind}</span>
                      <span className="s2-mono-pill">₱{ob.amount_php}</span>
                      <button
                        type="button"
                        className="p02-compact-btn"
                        onClick={() => {
                          setFinSourceKind('financial_obligation');
                          setFinObligationId(ob.obligation_id);
                          setFinAmountPhp(ob.amount_php);
                        }}
                      >
                        Propose Resolution
                      </button>
                    </div>
                  </article>
                ))}

                {filteredResolutions.map((res) => (
                  <article
                    key={res.id}
                    className={`p03-history-card ${selectedResolution?.id === res.id ? 'is-search-match' : ''}`}
                  >
                    <div className="p03-history-head">
                      <strong>{res.resolution_mode}</strong>
                      <span className="s2-mono-pill">₱{res.amount_php}</span>
                      <span className={`s2-badge ${res.status === 'executed' ? 'is-ready' : 'is-warning'}`}>
                        {res.status}
                      </span>
                      <button
                        type="button"
                        className="p02-compact-btn"
                        onClick={() => {
                          setSelectedResolutionId(res.id);
                          setExecProof(null);
                        }}
                      >
                        Inspect
                      </button>
                    </div>
                  </article>
                ))}

                <hr />
                <h4 className="s2-panel-title">Propose Refund, Credit, or Collection</h4>
                <div className="p03-two-col">
                  <label className="form-group">
                    <span className="form-label">Source</span>
                    <select
                      className="form-control"
                      value={finSourceKind}
                      onChange={(e) => setFinSourceKind(e.target.value as FinancialResolutionSourceKind)}
                    >
                      <option value="adj">Customer Claim Adjustment</option>
                      <option value="financial_obligation">Customer Order Obligation</option>
                    </select>
                  </label>
                  <label className="form-group">
                    <span className="form-label">Resolution Type</span>
                    <select
                      className="form-control"
                      value={finMode}
                      onChange={(e) => setFinMode(e.target.value as FinancialResolutionMode)}
                    >
                      <option value="refund_disbursement">Refund Payout</option>
                      <option value="credit_reapplication">Apply Credit to Another Order</option>
                      <option value="additional_payment_collection">Collect Unequal Exchange Balance</option>
                    </select>
                  </label>
                </div>
                <div className="p03-two-col">
                  {finSourceKind === 'adj' ? (
                    <SearchableRecordPicker
                      id="fin-source-adj"
                      label="Source Claim Adjustment"
                      options={adjs.map((a) => ({
                        id: a.id,
                        primaryLabel: `${a.reference_number ?? 'Draft Adjustment'} (${a.adj_kind})`,
                        secondaryLabel: `${a.status} · ${a.prepared_by.display_name}`,
                        badge: a.status,
                        badgeTone: a.status === 'approved' ? ('ready' as const) : ('neutral' as const),
                        searchText: `${a.reference_number ?? ''} ${a.adj_kind} ${a.status} ${a.reason}`,
                        meta: a,
                      }))}
                      valueId={finAdjId}
                      onSelect={(opt) => setFinAdjId(opt?.id ?? '')}
                      emptyMessage="No claim adjustments available."
                      placeholder="Select source adjustment..."
                    />
                  ) : (
                    <SearchableRecordPicker
                      id="fin-source-obligation"
                      label="Customer Order Obligation"
                      options={obligations.map((ob) => ({
                        id: ob.obligation_id,
                        primaryLabel: `${ob.so_reference} — ₱${ob.amount_php}`,
                        secondaryLabel: `${ob.kind} · ${ob.buyer_label}`,
                        badge: ob.kind,
                        badgeTone: 'warning' as const,
                        searchText: `${ob.so_reference} ${ob.kind} ${ob.buyer_label} ${ob.amount_php}`,
                        meta: ob,
                      }))}
                      valueId={finObligationId}
                      onSelect={(opt) => {
                        setFinObligationId(opt?.id ?? '');
                        if (opt?.meta.amount_php) {
                          setFinAmountPhp(opt.meta.amount_php);
                        }
                      }}
                      emptyMessage="No open financial obligations loaded."
                      placeholder="Select customer order obligation..."
                    />
                  )}
                  <label className="form-group">
                    <span className="form-label">Amount (PHP)</span>
                    <input type="text" className="form-control" value={finAmountPhp} onChange={(e) => setFinAmountPhp(e.target.value)} />
                  </label>
                </div>
                <label className="form-group">
                  <span className="form-label">Reason</span>
                  <input type="text" className="form-control" value={finReason} onChange={(e) => setFinReason(e.target.value)} />
                </label>
                <button
                  type="button"
                  className="btn-batcave-primary"
                  disabled={
                    busy ||
                    writeHeld ||
                    !canManageFin ||
                    !finReason.trim() ||
                    !finAmountPhp.trim() ||
                    (finSourceKind === 'adj' ? !finAdjId.trim() : !finObligationId.trim())
                  }
                  title={actionBlockReason(chapterAccess, 'financial_resolutions.manage') ?? writeHoldReason ?? undefined}
                  onClick={() =>
                    void executeStage4Op(
                      (key) =>
                        createFinancialResolution(
                          chapterId,
                          {
                            source_kind: finSourceKind,
                            adj_id: finSourceKind === 'adj' ? finAdjId.trim() : null,
                            obligation_id: finSourceKind === 'financial_obligation' ? finObligationId.trim() : null,
                            resolution_mode: finMode,
                            amount_php: finAmountPhp.trim(),
                            reason: finReason.trim(),
                          },
                          key,
                        ),
                      'Financial resolution proposal created (pending Finance approval).',
                      (r) => setSelectedResolutionId(r.id),
                    )
                  }
                >
                  Create Proposal
                </button>
              </div>

              {/* Approval vs Execution Panel */}
              <div className="s2-panel form-stack">
                {!selectedResolution ? (
                  <p className="p03-muted-copy">Select a financial resolution proposal to approve, reject, execute, or collect.</p>
                ) : (
                  <>
                    <div className="p03-card-header-row">
                      <h3 className="s2-panel-title">
                        {selectedResolution.resolution_mode} · ₱{selectedResolution.amount_php}
                      </h3>
                      <span className={`s2-badge ${selectedResolution.status === 'executed' ? 'is-ready' : 'is-warning'}`}>
                        {selectedResolution.status}
                      </span>
                    </div>
                    <p className="s2-panel-sub">
                      Finance approval and payout execution are separate steps: cash balances and payment records update only after payout is completed.
                    </p>
                    {selectedResolution.refund && (
                      <div className="s2-inline-alert is-ready">
                        <strong>Completed Refund:</strong>{' '}
                        <code>{selectedResolution.refund.refund_reference}</code> · ₱
                        {selectedResolution.refund.material.amount_php} via{' '}
                        {selectedResolution.refund.material.disbursement_source} (
                        {selectedResolution.refund.material.disbursement_channel})
                      </div>
                    )}
                    {selectedResolution.credit && (
                      <div className="s2-inline-alert is-ready">
                        <strong>Credit Reapplied:</strong> Applied toward {describeSo(selectedResolution.credit.target_so_id)}
                      </div>
                    )}
                    {selectedResolution.payment && (
                      <div className="s2-inline-alert is-ready">
                        <strong>Additional Payment Receipt:</strong>{' '}
                        <code>{selectedResolution.payment.official_receipt_reference}</code> (Verified Payment)
                      </div>
                    )}
                    <div className="s2-btn-row">
                      <button
                        type="button"
                        className="btn-batcave-secondary p02-compact-btn"
                        onClick={() => void handlePrint(() => printFinancialResolution(chapterId, selectedResolution.id))}
                      >
                        Print Voucher
                      </button>
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        disabled={busy || writeHeld || !canApproveFin || selectedResolution.status !== 'pending_finance_approval'}
                        title={actionBlockReason(chapterAccess, 'financial_resolutions.approve') ?? writeHoldReason ?? undefined}
                        onClick={() =>
                          void executeStage4Op(
                            (key) => approveFinancialResolution(chapterId, selectedResolution.id, selectedResolution.version, key),
                            'Approved (pending actual execution — cash & payment coverage unchanged until executed).',
                          )
                        }
                      >
                        Approve (Independent Finance)
                      </button>
                      <button
                        type="button"
                        className="btn-batcave-secondary p02-compact-btn"
                        disabled={
                          busy ||
                          writeHeld ||
                          !canApproveFin ||
                          selectedResolution.status !== 'pending_finance_approval' ||
                          !finReason.trim()
                        }
                        title={actionBlockReason(chapterAccess, 'financial_resolutions.approve') ?? writeHoldReason ?? undefined}
                        onClick={() =>
                          void executeStage4Op(
                            (key) => rejectFinancialResolution(chapterId, selectedResolution.id, selectedResolution.version, finReason.trim(), key),
                            'Financial resolution rejected.',
                          )
                        }
                      >
                        Reject
                      </button>
                    </div>

                    {selectedResolution.status === 'approved_pending_execution' &&
                      selectedResolution.resolution_mode === 'refund_disbursement' && (
                        <div className="s2-panel form-stack">
                          <h4 className="s2-panel-title">Complete Approved Refund Payout</h4>
                          <div className="p03-two-col">
                            <label className="form-group">
                              <span className="form-label">Disbursement Source</span>
                              <select
                                className="form-control"
                                value={execDisbSource}
                                onChange={(e) => {
                                  const nextSource = e.target.value as 'chapter_treasury' | 'booth_cash';
                                  setExecDisbSource(nextSource);
                                  if (nextSource === 'booth_cash') {
                                    setExecChannel('cash');
                                  }
                                }}
                              >
                                <option value="booth_cash">Booth Cash Drawer</option>
                                <option value="chapter_treasury">Chapter Treasury</option>
                              </select>
                            </label>
                            <label className="form-group">
                              <span className="form-label">Channel</span>
                              <select
                                className="form-control"
                                value={execDisbSource === 'booth_cash' ? 'cash' : execChannel}
                                onChange={(e) => setExecChannel(e.target.value as PaymentChannel)}
                              >
                                <option value="cash">Cash</option>
                                <option value="gcash" disabled={execDisbSource === 'booth_cash'}>
                                  GCash{execDisbSource === 'booth_cash' ? ' (Chapter Treasury only)' : ''}
                                </option>
                              </select>
                            </label>
                          </div>
                          {execDisbSource === 'booth_cash' && (
                            <SearchableRecordPicker
                              id="fin-exec-booth"
                              label="Open Booth Drawer"
                              options={[...booths]
                                .sort((a, b) =>
                                  a.status === 'trading' || a.status === 'closing_in_progress'
                                    ? -1
                                    : b.status === 'trading' || b.status === 'closing_in_progress'
                                      ? 1
                                      : 0,
                                )
                                .map((b) => ({
                                  id: b.id,
                                  primaryLabel: `${b.setup.name} (${b.reference ?? 'Draft'})`,
                                  secondaryLabel: `Status: ${b.status}`,
                                  badge: b.status,
                                  badgeTone:
                                    b.status === 'trading' || b.status === 'closing_in_progress'
                                      ? ('ready' as const)
                                      : ('neutral' as const),
                                  searchText: `${b.setup.name} ${b.reference ?? ''} ${b.status}`,
                                  meta: b,
                                }))}
                              valueId={execBoothId}
                              onSelect={(opt) => setExecBoothId(opt?.id ?? '')}
                              emptyMessage="No open booths available in this chapter."
                              placeholder="Select open booth drawer..."
                            />
                          )}
                          <Stage2EvidenceUploader
                            chapterId={chapterId}
                            purpose="refund_execution_proof"
                            recordId={selectedResolution.id}
                            recordLabel="Refund Proof"
                            selectedBinding={execProof}
                            onSelectBinding={setExecProof}
                            reloadToken={evidenceSignal}
                          />
                          <button
                            type="button"
                            className="btn-batcave-primary"
                            disabled={
                              busy ||
                              writeHeld ||
                              !canExecuteFin ||
                              !execProof ||
                              (execDisbSource === 'booth_cash' && (!execBoothId.trim() || execChannel !== 'cash'))
                            }
                            title={actionBlockReason(chapterAccess, 'financial_resolutions.execute') ?? writeHoldReason ?? undefined}
                            onClick={() =>
                              void executeStage4Op(
                                (key) =>
                                  executeFinancialResolution(
                                    chapterId,
                                    selectedResolution.id,
                                    {
                                      expected_version: selectedResolution.version,
                                      disbursement_source: execDisbSource,
                                      disbursement_channel: execDisbSource === 'booth_cash' ? 'cash' : execChannel,
                                      booth_id: execDisbSource === 'booth_cash' ? execBoothId.trim() : null,
                                      disbursed_at: nowUtcInstant(),
                                      refund_execution_proof: execProof!,
                                    },
                                    key,
                                  ),
                                'Refund completed! Voucher reference issued and payment credit adjusted.',
                              )
                            }
                          >
                            Execute Refund Disbursement
                          </button>
                        </div>
                      )}

                    {selectedResolution.status === 'approved_pending_execution' &&
                      selectedResolution.resolution_mode === 'credit_reapplication' && (
                        <div className="s2-panel form-stack">
                          <SearchableRecordPicker
                            id="fin-exec-target-so"
                            label="Target Active Sales Order"
                            options={salesOrders.map((so) => ({
                              id: so.id,
                              primaryLabel: `${so.so_reference ?? 'Draft Order'} — ${so.buyer_snapshot.display_name}`,
                              secondaryLabel: `${so.status} · ₱${so.net_total_php ?? '0.00'}`,
                              badge: so.status,
                              badgeTone: 'ready' as const,
                              searchText: `${so.so_reference ?? ''} ${so.buyer_snapshot.display_name} ${so.status}`,
                              meta: so,
                            }))}
                            valueId={execTargetSoId}
                            onSelect={(opt) => setExecTargetSoId(opt?.id ?? '')}
                            emptyMessage="No active sales orders available in this chapter."
                            placeholder="Search target sales order..."
                          />
                          <button
                            type="button"
                            className="btn-batcave-primary"
                            disabled={busy || writeHeld || !canExecuteFin || !execTargetSoId.trim()}
                            title={actionBlockReason(chapterAccess, 'financial_resolutions.execute') ?? writeHoldReason ?? undefined}
                            onClick={() =>
                              void executeStage4Op(
                                (key) =>
                                  executeFinancialResolution(
                                    chapterId,
                                    selectedResolution.id,
                                    { expected_version: selectedResolution.version, target_so_id: execTargetSoId.trim() },
                                    key,
                                  ),
                                'Verified credit applied to target sales order.',
                              )
                            }
                          >
                            Execute Credit Reapplication
                          </button>
                        </div>
                      )}

                    {selectedResolution.status === 'approved_pending_execution' &&
                      selectedResolution.resolution_mode === 'additional_payment_collection' && (
                        <div className="s2-panel form-stack">
                          <h4 className="s2-panel-title">Collect Unequal Exchange Additional Payment</h4>
                          <div className="p03-two-col">
                            <label className="form-group">
                              <span className="form-label">Channel</span>
                              <select
                                className="form-control"
                                value={extraPayChannel}
                                onChange={(e) => setExtraPayChannel(e.target.value as PaymentChannel)}
                              >
                                <option value="cash">Cash</option>
                                <option value="gcash">Official Chapter GCash</option>
                              </select>
                            </label>
                            {extraPayChannel === 'gcash' && (
                              <label className="form-group">
                                <span className="form-label">GCash Account</span>
                                <select
                                  className="form-control"
                                  value={extraPayAcctId}
                                  onChange={(e) => setExtraPayAcctId(e.target.value)}
                                >
                                  <option value="">Select GCash account</option>
                                  {gcashAccounts.map((a) => (
                                    <option key={a.payment_account_id} value={a.payment_account_id}>
                                      {a.account_code} — {a.label}
                                    </option>
                                  ))}
                                </select>
                              </label>
                            )}
                          </div>
                          {extraPayChannel === 'gcash' && (
                            <label className="form-group">
                              <span className="form-label">GCash Transaction Reference</span>
                              <input type="text" className="form-control" value={extraPayRef} onChange={(e) => setExtraPayRef(e.target.value)} />
                            </label>
                          )}
                          <button
                            type="button"
                            className="btn-batcave-primary"
                            disabled={
                              busy ||
                              writeHeld ||
                              !canExecuteFin ||
                              (extraPayChannel === 'gcash' && (!extraPayAcctId.trim() || !extraPayRef.trim()))
                            }
                            title={actionBlockReason(chapterAccess, 'financial_resolutions.execute') ?? writeHoldReason ?? undefined}
                            onClick={() =>
                              void executeStage4Op(
                                (key) =>
                                  collectUnequalExchangePayment(
                                    chapterId,
                                    selectedResolution.id,
                                    {
                                      expected_version: selectedResolution.version,
                                      amount_php: selectedResolution.amount_php,
                                      channel: extraPayChannel,
                                      received_at: nowUtcInstant(),
                                      payment_account_id: extraPayChannel === 'gcash' ? extraPayAcctId : null,
                                      channel_transaction_reference: extraPayChannel === 'gcash' ? extraPayRef.trim() : null,
                                    },
                                    key,
                                  ),
                                'Additional payment verified and official receipt issued; replacement ready.',
                              )
                            }
                          >
                            Collect Additional Payment
                          </button>
                        </div>
                      )}

                    <details className="s2-panel">
                      <summary className="s2-panel-title">
                        Resolution History ({finHistory.length}) &amp; Related Records ({finRelated.length})
                      </summary>
                      <div className="form-stack">
                        {finHistory.length === 0 ? (
                          <p className="p03-muted-copy">No financial transitions recorded yet.</p>
                        ) : (
                          finHistory.map((h, i) => (
                            <div key={`${h.version}-${i}`} className="p03-history-card">
                              <div className="p03-history-head">
                                <strong>{h.action}</strong>
                                <span className="s2-badge is-neutral">{h.status}</span>
                                <span className="s2-muted-sm">v{h.version}</span>
                              </div>
                              <div className="p03-history-meta">
                                <span>{describeOfficer(h.actor_id)}</span>
                                <span>{formatManilaTime(h.recorded_at)}</span>
                                {h.reason && <span>Reason: {h.reason}</span>}
                              </div>
                            </div>
                          ))
                        )}
                        {finRelated.length > 0 && (
                          <div className="form-stack">
                            <span className="form-label">Related Linked Records</span>
                            {finRelated.map((rel) => (
                              <div key={`${rel.kind}-${rel.id}`} className="p03-card-header-row">
                                <span>
                                  <span className="s2-badge is-neutral">{rel.kind}</span> {rel.label}
                                </span>
                                {rel.kind === 'adj' && (
                                  <button
                                    type="button"
                                    className="btn-batcave-secondary p02-compact-btn"
                                    onClick={() => {
                                      setSelectedAdjId(rel.id);
                                      setSection('adj');
                                    }}
                                  >
                                    Open Adjustment →
                                  </button>
                                )}
                                {rel.kind === 'booth' && (
                                  <button
                                    type="button"
                                    className="btn-batcave-secondary p02-compact-btn"
                                    onClick={() => {
                                      setSelectedBoothId(rel.id);
                                      setSection('closeout');
                                    }}
                                  >
                                    Open Booth →
                                  </button>
                                )}
                                {rel.kind === 'supplier_followup' && (
                                  <button
                                    type="button"
                                    className="btn-batcave-secondary p02-compact-btn"
                                    onClick={() => {
                                      setSelectedFollowupId(rel.id);
                                      setSection('supplier');
                                    }}
                                  >
                                    Open Follow-up →
                                  </button>
                                )}
                              </div>
                            ))}
                          </div>
                        )}
                      </div>
                    </details>
                  </>
                )}
              </div>
            </div>
            <Stage4OperationRecoveryPanel
              chapterId={chapterId}
              domain="finance"
              defaultOperationName="executeFinancialResolution"
              lastActionKey={lastKey}
            />
          </section>
        )}

        {/* Supplier Follow-ups */}
        {section === 'supplier' && (
          <section className="p03-card surface-card form-stack">
            <div className="p02-members-grid">
              <div className="s2-panel form-stack">
                <h2 className="p03-section-title">Supplier Follow-ups ({filteredFollowups.length})</h2>
                {filteredFollowups.map((f) => (
                  <article
                    key={f.id}
                    className={`p03-history-card ${selectedFollowup?.id === f.id ? 'is-search-match' : ''}`}
                  >
                    <div className="p03-history-head">
                      <strong>{f.kind}</strong>
                      <span className={`s2-badge ${f.status === 'resolved' ? 'is-ready' : 'is-warning'}`}>{f.status}</span>
                      <button
                        type="button"
                        className="p02-compact-btn"
                        onClick={() => {
                          setSelectedFollowupId(f.id);
                          setSupEvidence(null);
                        }}
                      >
                        Open
                      </button>
                    </div>
                    <div className="p03-history-meta">
                      <span>{f.adj_id ? describeAdj(f.adj_id) : f.po_id ? describePo(f.po_id) : f.repf_id ? describeRepf(f.repf_id) : 'Supplier Commitment'}</span>
                    </div>
                  </article>
                ))}
                <hr />
                <label className="form-group">
                  <span className="form-label">Follow-up Type</span>
                  <select
                    className="form-control"
                    value={supKind}
                    onChange={(e) => setSupKind(e.target.value as SupplierFollowupKind)}
                  >
                    <option value="defective_return_claim">Defective Return Claim (Quarantined Stock)</option>
                    <option value="funded_cancellation_commitment">Canceled Order Supplier Commitment</option>
                  </select>
                </label>
                {supKind === 'defective_return_claim' ? (
                  <div className="p03-two-col">
                    <SearchableRecordPicker
                      id="sup-adj-picker"
                      label="Linked Claim Adjustment"
                      options={adjs.map((a) => ({
                        id: a.id,
                        primaryLabel: `${a.reference_number ?? 'Draft Adjustment'} (${a.adj_kind})`,
                        secondaryLabel: `${a.status} · ${a.prepared_by.display_name}`,
                        badge: a.status,
                        badgeTone: 'neutral' as const,
                        searchText: `${a.reference_number ?? ''} ${a.adj_kind} ${a.reason}`,
                        meta: a,
                      }))}
                      valueId={supAdjId}
                      onSelect={(opt) => setSupAdjId(opt?.id ?? '')}
                      emptyMessage="No claim adjustments available."
                      placeholder="Select claim adjustment..."
                    />
                    <SearchableRecordPicker
                      id="sup-lot-picker"
                      label="Quarantine Stock Lot"
                      options={(() => {
                        const qLots = buildLotPickerOptions({
                          stockLots,
                          candidateLots: candidates.lots,
                          lotDetailsById,
                          describeVariant: candidates.describeVariant,
                          describeLocation: candidates.describeLocation,
                          custodyFilter: 'quarantine',
                        });
                        return qLots.length > 0
                          ? qLots
                          : buildLotPickerOptions({
                              stockLots,
                              candidateLots: candidates.lots,
                              lotDetailsById,
                              describeVariant: candidates.describeVariant,
                              describeLocation: candidates.describeLocation,
                            });
                      })()}
                      valueId={supLotId}
                      onSelect={(opt) => setSupLotId(opt?.id ?? '')}
                      emptyMessage="No quarantine lots available."
                      placeholder="Select quarantine stock lot..."
                    />
                  </div>
                ) : (
                  <div className="form-stack">
                    <SearchableRecordPicker
                      id="sup-obligation-picker"
                      label="Customer Order Obligation"
                      options={obligations.map((ob) => ({
                        id: ob.obligation_id,
                        primaryLabel: `${ob.so_reference} — ₱${ob.amount_php}`,
                        secondaryLabel: `${ob.kind} · ${ob.buyer_label}`,
                        badge: ob.kind,
                        badgeTone: 'warning' as const,
                        searchText: `${ob.so_reference} ${ob.kind} ${ob.buyer_label}`,
                        meta: ob,
                      }))}
                      valueId={supObligationId}
                      onSelect={(opt) => setSupObligationId(opt?.id ?? '')}
                      emptyMessage="No open obligations available."
                      placeholder="Select customer order obligation..."
                    />
                    <div className="p03-two-col">
                      <SearchableRecordPicker
                        id="sup-po-picker"
                        label="Linked Purchase Order"
                        options={purchaseOrders.map((po) => ({
                          id: po.id,
                          primaryLabel: `${po.po_reference ?? 'Draft Order'} — ${po.supplier.supplier_name}`,
                          secondaryLabel: `${po.status} · ₱${po.total_amount_php}`,
                          badge: po.status,
                          badgeTone: 'neutral' as const,
                          searchText: `${po.po_reference ?? ''} ${po.supplier.supplier_name} ${po.status}`,
                          meta: po,
                        }))}
                        valueId={supPoId}
                        onSelect={(opt) => setSupPoId(opt?.id ?? '')}
                        emptyMessage="No purchase orders loaded."
                        placeholder="Select Purchase Order..."
                      />
                      <SearchableRecordPicker
                        id="sup-repf-picker"
                        label="Linked Purchase Request (optional)"
                        options={repfs.map((r) => ({
                          id: r.id,
                          primaryLabel: `${r.repf_reference ?? 'Draft Request'} (${r.urgency})`,
                          secondaryLabel: `${r.status} · est ₱${r.estimated_total_php}`,
                          badge: r.status,
                          badgeTone: 'neutral' as const,
                          searchText: `${r.repf_reference ?? ''} ${r.justification} ${r.status}`,
                          meta: r,
                        }))}
                        valueId={supRepfId}
                        onSelect={(opt) => setSupRepfId(opt?.id ?? '')}
                        emptyMessage="No purchase requests loaded."
                        placeholder="Optional Purchase Request..."
                      />
                    </div>
                  </div>
                )}
                <input type="text" className="form-control" placeholder="Reason" value={supReason} onChange={(e) => setSupReason(e.target.value)} />
                <button
                  type="button"
                  className="btn-batcave-primary"
                  disabled={
                    busy ||
                    writeHeld ||
                    !canManageSup ||
                    !supReason.trim() ||
                    (supKind === 'defective_return_claim'
                      ? !supAdjId.trim() || !supLotId.trim()
                      : !supObligationId.trim() || (!supPoId.trim() && !supRepfId.trim()))
                  }
                  title={actionBlockReasonWithContext(chapterAccess, chapterContext, 'supplier_followups.manage') ?? writeHoldReason ?? undefined}
                  onClick={() =>
                    void executeStage4Op(
                      (key) =>
                        createSupplierFollowup(
                          chapterId,
                          {
                            kind: supKind,
                            adj_id: supKind === 'defective_return_claim' ? supAdjId.trim() : null,
                            quarantine_lot_id: supKind === 'defective_return_claim' ? supLotId.trim() : null,
                            obligation_id: supKind === 'funded_cancellation_commitment' ? supObligationId.trim() : null,
                            repf_id: supRepfId.trim() || null,
                            po_id: supPoId.trim() || null,
                            reason: supReason.trim(),
                          },
                          key,
                        ),
                      'Supplier follow-up opened.',
                      (f) => setSelectedFollowupId(f.id),
                    )
                  }
                >
                  Open Supplier Follow-up
                </button>
              </div>

              <div className="s2-panel form-stack">
                {selectedFollowup && (
                  <>
                    <h4 className="s2-panel-title">Contact &amp; Resolution ({selectedFollowup.status})</h4>
                    <div className="s2-muted-sm">
                      Linked:{' '}
                      {[
                        selectedFollowup.adj_id ? `Adjustment ${describeAdj(selectedFollowup.adj_id)}` : null,
                        selectedFollowup.quarantine_lot_id ? `Lot ${describeLot(selectedFollowup.quarantine_lot_id)}` : null,
                        selectedFollowup.po_id ? `Purchase Order ${describePo(selectedFollowup.po_id)}` : null,
                        selectedFollowup.repf_id ? `Purchase Request ${describeRepf(selectedFollowup.repf_id)}` : null,
                      ]
                        .filter(Boolean)
                        .join(' · ') || selectedFollowup.reason}
                    </div>
                    {selectedFollowup.last_contact && (
                      <div className="s2-muted-sm">
                        Last contact note: {selectedFollowup.last_contact}
                      </div>
                    )}
                    {selectedFollowup.resolution && (
                      <div className="s2-inline-alert is-ready">
                        Resolved via <code>{selectedFollowup.resolution.material.disposition}</code> at{' '}
                        {formatManilaTime(selectedFollowup.resolution.resolved_at)} —{' '}
                        {selectedFollowup.resolution.material.reason}
                        {selectedFollowup.resolution.material.rm_id
                          ? ` (${describeRm(selectedFollowup.resolution.material.rm_id)})`
                          : ''}
                      </div>
                    )}
                    <div className="p03-two-col">
                      <select
                        className="form-control"
                        value={supContactStatus}
                        onChange={(e) => setSupContactStatus(e.target.value as 'supplier_contacted' | 'under_review')}
                      >
                        <option value="supplier_contacted">Supplier Contacted</option>
                        <option value="under_review">Under Review</option>
                      </select>
                      <input type="text" className="form-control" placeholder="Contact notes..." value={supContactNotes} onChange={(e) => setSupContactNotes(e.target.value)} />
                    </div>
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      disabled={busy || writeHeld || !canManageSup || !supContactNotes.trim()}
                      title={actionBlockReasonWithContext(chapterAccess, chapterContext, 'supplier_followups.manage') ?? writeHoldReason ?? undefined}
                      onClick={() =>
                        void executeStage4Op(
                          (key) =>
                            recordSupplierFollowupContact(
                              chapterId,
                              selectedFollowup.id,
                              {
                                expected_version: selectedFollowup.version,
                                status: supContactStatus,
                                notes: supContactNotes.trim(),
                              },
                              key,
                            ),
                          'Supplier contact recorded (obligation remains open until resolved).',
                        )
                      }
                    >
                      Record Supplier Contact
                    </button>
                    <hr />
                    <div className="p03-two-col">
                      <label className="form-group">
                        <span className="form-label">Resolution Disposition</span>
                        <select
                          className="form-control"
                          value={supDisposition}
                          onChange={(e) => setSupDisposition(e.target.value as SupplierFollowupDisposition)}
                        >
                          <option value="po_canceled">Purchase Order Canceled</option>
                          <option value="po_closed_short">Purchase Order Closed Short</option>
                          <option value="reallocated_to_chapter_stock">Reallocated to Chapter Stock</option>
                          <option value="supplier_replacement_received">Supplier Replacement Received</option>
                          <option value="supplier_credit_received">Supplier Credit Received</option>
                          <option value="approved_write_off">Approved Write-Off</option>
                        </select>
                      </label>
                      <SearchableRecordPicker
                        id="sup-rm-picker"
                        label="Replacement Receiving Report (optional)"
                        options={receivingReports.map((rm) => ({
                          id: rm.id,
                          primaryLabel: `${rm.rm_reference ?? 'Draft Report'} (${rm.source_reference})`,
                          secondaryLabel: `${rm.status} · ₱${rm.accepted_total_value_php}`,
                          badge: rm.status,
                          badgeTone: rm.status === 'posted' ? ('ready' as const) : ('neutral' as const),
                          searchText: `${rm.rm_reference ?? ''} ${rm.source_reference} ${rm.supplier_dr_reference ?? ''}`,
                          meta: rm,
                        }))}
                        valueId={supRmId}
                        onSelect={(opt) => setSupRmId(opt?.id ?? '')}
                        emptyMessage="No receiving reports loaded."
                        placeholder="Optional receiving report..."
                      />
                    </div>
                    <input type="text" className="form-control" placeholder="Resolution reason" value={supResolveReason} onChange={(e) => setSupResolveReason(e.target.value)} />
                    <Stage2EvidenceUploader
                      chapterId={chapterId}
                      purpose="supplier_followup_evidence"
                      recordId={selectedFollowup.id}
                      recordLabel="Supplier Resolution"
                      selectedBinding={supEvidence}
                      onSelectBinding={setSupEvidence}
                      reloadToken={evidenceSignal}
                    />
                    <button
                      type="button"
                      className="btn-batcave-primary"
                      disabled={busy || writeHeld || !canResolveSup || !supEvidence || !supResolveReason.trim()}
                      title={actionBlockReasonWithContext(chapterAccess, chapterContext, 'supplier_followups.resolve') ?? writeHoldReason ?? undefined}
                      onClick={() =>
                        void executeStage4Op(
                          (key) =>
                            resolveSupplierFollowup(
                              chapterId,
                              selectedFollowup.id,
                              {
                                expected_version: selectedFollowup.version,
                                disposition: supDisposition,
                                rm_id: supRmId.trim() || null,
                                supplier_followup_evidence: supEvidence!,
                                reason: supResolveReason.trim(),
                              },
                              key,
                            ),
                          'Supplier follow-up resolved and linked order obligations updated.',
                        )
                      }
                    >
                      Resolve Supplier Follow-up
                    </button>

                    <details className="s2-panel">
                      <summary className="s2-panel-title">Follow-up History ({supHistory.length})</summary>
                      <div className="form-stack">
                        {supHistory.length === 0 ? (
                          <p className="p03-muted-copy">No supplier contact or resolution transitions logged yet.</p>
                        ) : (
                          supHistory.map((h, i) => (
                            <div key={`${h.version}-${i}`} className="p03-history-card">
                              <div className="p03-history-head">
                                <strong>{h.action}</strong>
                                <span className="s2-badge is-neutral">{h.status}</span>
                                <span className="s2-muted-sm">v{h.version}</span>
                              </div>
                              <div className="p03-history-meta">
                                <span>{describeOfficer(h.actor_id)}</span>
                                <span>{formatManilaTime(h.recorded_at)}</span>
                                {h.reason && <span>Reason: {h.reason}</span>}
                              </div>
                            </div>
                          ))
                        )}
                      </div>
                    </details>
                  </>
                )}
              </div>
            </div>
            <Stage4OperationRecoveryPanel
              chapterId={chapterId}
              domain="procurement"
              defaultOperationName="resolveSupplierFollowup"
              lastActionKey={lastKey}
            />
          </section>
        )}

        {printHtmlPreview && (
          <section className="p03-card surface-card form-stack">
            <div className="p03-card-header-row">
              <h4 className="s2-panel-title">Printable Preview</h4>
              <button
                type="button"
                className="btn-batcave-secondary p02-compact-btn"
                onClick={() => setPrintHtmlPreview(null)}
              >
                Close
              </button>
            </div>
            <iframe
              title="Printable preview"
              sandbox=""
              srcDoc={printHtmlPreview}
              className="s2-print-frame"
            />
          </section>
        )}
      </div>
    </main>
  );
}
