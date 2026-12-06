import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { actionBlockReason, isActionPermitted } from '../api/access.ts';
import { formatManilaTime, newActionKey } from '../api/client.ts';
import {
  localDateTimeToUtcInstant,
  nowUtcInstant,
  openSandboxedPrintableHtml,
  utcInstantToLocalDateTimeInput,
} from '../api/stage2Client.ts';
import type { Stage2EvidenceByteBinding } from '../api/stage2Types.ts';
import type { PaymentChannel } from '../api/stage3Types.ts';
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
  listAllAdjs,
  listAllBooths,
  listAllStage4Officers,
  listBoothCheckouts,
  listBoothCounts,
  listBoothRemittances,
  listBoothReturns,
  listClaimSourceCandidates,
  listFinancialObligationCandidates,
  listFinancialResolutions,
  listStage4PaymentAccountCandidates,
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
  recordAdjInspection,
  recordAdjQuarantineDisposition,
  recordAdjRecount,
  recordBoothClosingCount,
  recordBoothCloseoutReview,
  recordBoothRemittance,
  recordSupplierFollowupContact,
  rejectAdj,
  rejectFinancialResolution,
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
  AdjKind,
  AdjStatus,
  Booth,
  BoothClosureBlocker,
  BoothCount,
  BoothRemittance,
  BoothReturn,
  BoothCashReconciliationSummary,
  FinancialResolution,
  FinancialResolutionMode,
  FinancialResolutionObligationCandidate,
  FinancialResolutionSourceKind,
  OfficerCandidate,
  QuarantineDispositionKind,
  Stage4ConflictPayload,
  SupplierFollowup,
  SupplierFollowupDisposition,
  SupplierFollowupKind,
} from '../api/stage4Types.ts';
import type { ChapterAccessSnapshot, WorkspaceTab } from '../api/types.ts';
import { useStage2Candidates } from '../api/useStage2Candidates.ts';
import { NavFlowHeader } from '../components/NavFlowHeader.tsx';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { Stage2EvidenceUploader } from '../components/Stage2EvidenceUploader.tsx';
import { SearchableRecordPicker } from '../components/Stage2RecordPicker.tsx';
import { CustomerDrSignaturePad } from '../components/Stage3SharedComponents.tsx';
import {
  BoothClosureBlockersCard,
  Gov06ApprovalRouteCard,
  Stage4ConflictAlert,
  Stage4OperationRecoveryPanel,
  Stage4RealtimeStatusBanner,
} from '../components/Stage4SharedComponents.tsx';
import type { RealtimeStatus } from '../realtime/reverbClient.ts';

interface BoothCloseoutAdjWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  evidenceSignal?: number;
  realtimeStatus?: RealtimeStatus;
  chapterAccess: ChapterAccessSnapshot | null;
  initialSection?: 'closeout' | 'adj' | 'finance' | 'supplier';
  initialBoothId?: string | null;
  initialAdjId?: string | null;
  initialResolutionId?: string | null;
  initialFollowupId?: string | null;
  onNavigateTab?: (
    tab: WorkspaceTab,
    opts?: { boothId?: string; soId?: string; posSection?: 'pos' | 'manual_or' | 'sales' },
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
  initialSection = 'closeout',
  initialBoothId = null,
  initialAdjId = null,
  initialResolutionId = null,
  initialFollowupId = null,
  onNavigateTab,
  onBackToDashboard,
}: BoothCloseoutAdjWorkspaceProps) {
  const canAckReturn = isActionPermitted(chapterAccess, 'booth_returns.acknowledge');
  const canPostReturn = isActionPermitted(chapterAccess, 'booth_returns.post');
  const canPrepareReturn = isActionPermitted(chapterAccess, 'booth_returns.prepare');
  const canManageRemit = isActionPermitted(chapterAccess, 'booth_remittances.manage');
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
  const canManageSup = isActionPermitted(chapterAccess, 'supplier_followups.manage');
  const canResolveSup = isActionPermitted(chapterAccess, 'supplier_followups.resolve');

  const candidates = useStage2Candidates(chapterId, refreshSignal, chapterAccess);
  const [section, setSection] = useState<'closeout' | 'adj' | 'finance' | 'supplier'>(initialSection);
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
  const [returnLotId, setReturnLotId] = useState('');
  const [returnBasisSegmentId, setReturnBasisSegmentId] = useState('');
  const [returnQty, setReturnQty] = useState('70');
  const [selectedReturnId, setSelectedReturnId] = useState('');
  const [returnAckMode, setReturnAckMode] = useState<'canvas_signature' | 'signed_paper_scan'>('canvas_signature');
  const [returnAckBinding, setReturnAckBinding] = useState<Stage2EvidenceByteBinding | null>(null);

  const [remitChannel, setRemitChannel] = useState<PaymentChannel>('cash');
  const [remitAmountPhp, setRemitAmountPhp] = useState('0.00');
  const [remitRef, setRemitRef] = useState('');
  const [remitAtLocal, setRemitAtLocal] = useState(() => utcInstantToLocalDateTimeInput(nowUtcInstant()));
  const [remitEvidence, setRemitEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [actualCountedCashPhp, setActualCountedCashPhp] = useState('3000.00');

  // ADJ state
  const [adjs, setAdjs] = useState<Adj[]>([]);
  const [selectedAdjId, setSelectedAdjId] = useState(initialAdjId ?? '');
  const [selectedAdj, setSelectedAdj] = useState<Adj | null>(null);
  const [adjStatusFilter, setAdjStatusFilter] = useState<AdjStatus | ''>('');
  const [claimSources, setClaimSources] = useState<AdjClaimSourceCandidate[]>([]);
  const [selectedSourceKey, setSelectedSourceKey] = useState('');
  const [adjKind, setAdjKind] = useState<AdjKind>('claim_even_exchange');
  const [adjReason, setAdjReason] = useState('');
  const [claimLineQty, setClaimLineQty] = useState('1');
  const [claimEvidence, setClaimEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [varianceBoothId, setVarianceBoothId] = useState(initialBoothId ?? '');
  const [varianceClosingCountId, setVarianceClosingCountId] = useState('');
  const [varianceCountRecordId, setVarianceCountRecordId] = useState('');
  const [varianceOpeningIpcId, setVarianceOpeningIpcId] = useState('');
  const [varianceExpectedQty, setVarianceExpectedQty] = useState('0');
  const [varianceCountedQty, setVarianceCountedQty] = useState('1');
  const [inspResalable, setInspResalable] = useState('0');
  const [inspUnsalable, setInspUnsalable] = useState('0');
  const [inspDefective, setInspDefective] = useState('1');
  const [inspEvidence, setInspEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [recountQty, setRecountQty] = useState('1');
  const [recountEvidence, setRecountEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [approvalSlot, setApprovalSlot] = useState<AdjApprovalSlot>('ordinary_claim');
  const [approvalReason, setApprovalReason] = useState('');
  const [replRecipientId, setReplRecipientId] = useState(userId);
  const [replLotId, setReplLotId] = useState('');
  const [replBasisSegmentId, setReplBasisSegmentId] = useState('');
  const [replAckMode, setReplAckMode] = useState<'canvas_signature' | 'signed_paper_scan'>('canvas_signature');
  const [replAckBinding, setReplAckBinding] = useState<Stage2EvidenceByteBinding | null>(null);
  const [quarantineLotId, setQuarantineLotId] = useState('');
  const [quarantineQty, setQuarantineQty] = useState('1');
  const [quarantineDisp, setQuarantineDisp] = useState<QuarantineDispositionKind>('returned_to_supplier');
  const [quarantineReason, setQuarantineReason] = useState('');
  const [quarantineEvidence, setQuarantineEvidence] = useState<Stage2EvidenceByteBinding | null>(null);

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

  const loadGenRef = useRef(0);

  const loadWorkspaceData = useCallback(async () => {
    if (!chapterId) {
      return;
    }
    const gen = ++loadGenRef.current;
    try {
      const [boothRows, adjRows, finRows, obRows, supRows, acctRows, csRows, officerRows] = await Promise.all([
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
      ]);
      if (loadGenRef.current !== gen) {
        return;
      }
      setBooths(boothRows);
      setAdjs(adjRows);
      setResolutions(finRows);
      setObligations(obRows);
      setFollowups(supRows);
      setGcashAccounts(acctRows);
      setClaimSources(csRows);
      setOfficers(officerRows);

      const activeBoothId = selectedBoothId || boothRows[0]?.id || '';
      if (!selectedBoothId && activeBoothId) {
        setSelectedBoothId(activeBoothId);
      }
      if (activeBoothId && isActionPermitted(chapterAccess, 'booths.read')) {
        const [bDetail, cList, rList, remList, coList] = await Promise.all([
          readBooth(chapterId, activeBoothId).catch(() => null),
          isActionPermitted(chapterAccess, 'booth_counts.read')
            ? listBoothCounts(chapterId, activeBoothId).then((r) => r.data).catch(() => [])
            : Promise.resolve([]),
          isActionPermitted(chapterAccess, 'booth_returns.read')
            ? listBoothReturns(chapterId, activeBoothId).then((r) => r.data).catch(() => [])
            : Promise.resolve([]),
          isActionPermitted(chapterAccess, 'booth_remittances.read')
            ? listBoothRemittances(chapterId, activeBoothId).catch(() => null)
            : Promise.resolve(null),
          isActionPermitted(chapterAccess, 'booth_checkouts.read')
            ? listBoothCheckouts(chapterId, activeBoothId).then((r) => r.data).catch(() => [])
            : Promise.resolve([]),
        ]);
        if (loadGenRef.current !== gen) {
          return;
        }
        setSelectedBooth(bDetail);
        setCounts(cList);
        if (cList.length > 0 && (!selectedCountId || !cList.some((c) => c.id === selectedCountId))) {
          setSelectedCountId(cList[0].id);
        }
        setReturnsList(rList);
        if (rList.length > 0 && (!selectedReturnId || !rList.some((r) => r.id === selectedReturnId))) {
          setSelectedReturnId(rList[0].id);
        }
        if (remList) {
          setRemittances(remList.data);
          setRemittanceSummary(remList.reconciliation);
        } else {
          setRemittances([]);
          setRemittanceSummary(null);
        }
        const firstPostedLine = coList.find((c) => c.status === 'posted')?.material.lines[0];
        if (firstPostedLine) {
          setReturnLotId((prev) => prev || firstPostedLine.lot_id);
          const firstSegId = firstPostedLine.ranges[0]?.basis_segment_id;
          if (firstSegId) {
            setReturnBasisSegmentId((prev) => prev || firstSegId);
          }
        }
      }
    } catch (err) {
      if (loadGenRef.current === gen) {
        setError(err);
      }
    }
  }, [
    adjStatusFilter,
    chapterAccess,
    chapterId,
    selectedBoothId,
    selectedCountId,
    selectedReturnId,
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

  async function executeStage4Op<T>(
    op: (key: string) => Promise<{ data: T; actionKey: string; replayed: boolean }>,
    msg: string,
    after?: (data: T) => void,
  ) {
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
    if (blocker.code === 'unresolved_damage_adj' || blocker.code === 'unresolved_count_variance_adj') {
      setSelectedAdjId(blocker.resource_id);
      setSection('adj');
      return;
    }
    if (blocker.code === 'manual_or_unreconciled' || blocker.code === 'manual_or_missing_numbers') {
      onNavigateTab?.('booth_pos_manual', { boothId: selectedBoothId, posSection: 'manual_or' });
      return;
    }
  }

  const activeAdj =
    (selectedAdj?.id === selectedAdjId ? selectedAdj : null) ??
    adjs.find((a) => a.id === selectedAdjId) ??
    (selectedAdjId ? null : (adjs[0] ?? null));

  return (
    <main className="p03-workspace-shell" data-testid="booth-closeout-adj-workspace">
      <div className="p03-workspace-inner">
        <div className="p03-header-nav-row">
          <NavFlowHeader
            headingId="booth-closeout-adj-heading"
            title="Booth Close-out, ADJ, Financial Resolutions & Supplier Follow-ups"
            subtitle="S-17 / S-18 / S-19 — Independent closing counts, usable booth returns, float & cash/GCash reconciliation, Track 1 & 2 ADJs with GOV-06 fallback, separate refund approval vs execution, and supplier commitments."
            onBack={onBackToDashboard}
          />
          {onNavigateTab && (
            <button
              type="button"
              className="btn-batcave-secondary p02-compact-btn p03-shrink-btn"
              onClick={() => onNavigateTab('stage4_alerts_reports')}
            >
              Open Stage 4 Alerts &amp; Reports →
            </button>
          )}
        </div>

        <OperationBanner
          error={error}
          statusMessage={statusMessage}
          replayed={replayed}
          onDismiss={() => setStatusMessage(null)}
        />

        <Stage4RealtimeStatusBanner realtimeStatus={realtimeStatus} />

        <Stage4ConflictAlert
          conflict={conflict}
          onSyncLatest={() => {
            setConflict(null);
            void loadWorkspaceData();
          }}
        />

        <div className="p03-filter-pill-bar" role="tablist" aria-label="Stage 4 closeout and ADJ sections">
          {[
            { id: 'closeout', label: 'S-17 Booth Close-out' },
            { id: 'adj', label: `S-18 ADJ & Variances (${adjs.length})` },
            { id: 'finance', label: `S-19 Financial Resolutions (${resolutions.length})` },
            { id: 'supplier', label: `Supplier Follow-ups (${followups.length})` },
          ].map((t) => (
            <button
              key={t.id}
              type="button"
              role="tab"
              aria-selected={section === t.id}
              className={`p03-filter-pill ${section === t.id ? 'is-active' : ''}`}
              onClick={() => setSection(t.id as typeof section)}
            >
              {t.label}
            </button>
          ))}
        </div>

        {/* S-17 BOOTH CLOSEOUT */}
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
                setSelectedBoothId(nextId);
                setVarianceBoothId((prev) => prev || nextId);
                setSelectedBooth(null);
                setCounts([]);
                setReturnsList([]);
                setRemittances([]);
                setRemittanceSummary(null);
                setSelectedCountId('');
                setSelectedReturnId('');
                setReturnLotId('');
                setReturnBasisSegmentId('');
                setCountEvidence(null);
                setReturnAckBinding(null);
                setRemitEvidence(null);
                setClosureBlockers([]);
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
                  <div className="s2-panel">
                    <span className="form-label">Float Still Due</span>
                    <strong className="s2-mono-pill">₱{liveRecon.float_still_due_php}</strong>
                  </div>
                  <div className="s2-panel">
                    <span className="form-label">Sales Cash Still Due</span>
                    <strong className="s2-mono-pill">₱{liveRecon.sales_cash_still_due_php}</strong>
                  </div>
                  <div className="s2-panel">
                    <span className="form-label">Expected Cash Due (Cash - Refunds - Transfers)</span>
                    <strong className="s2-mono-pill">₱{liveRecon.expected_cash_due_php}</strong>
                  </div>
                  <div className="s2-panel">
                    <span className="form-label">GCash Expected vs Verified (Diff)</span>
                    <strong className="s2-mono-pill">
                      ₱{liveRecon.gcash_verified_total_php} / ₱{liveRecon.gcash_expected_total_php} (₱
                      {liveRecon.gcash_difference_php})
                    </strong>
                  </div>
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
                        !isActionPermitted(chapterAccess, 'booth_counts.record') ||
                        !countVariantId ||
                        !countEvidence
                      }
                      title={actionBlockReason(chapterAccess, 'booth_counts.record') ?? undefined}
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
                          'Independent closing count recorded. Any damaged/unexplained quantities routed to ADJ drafts.',
                          (cnt) => setSelectedCountId(cnt.id),
                        )
                      }
                    >
                      Record Independent Closing Count
                    </button>

                    <hr />
                    <h3 className="s2-panel-title">2. Usable Booth-to-Stockroom Return ({returnsList.length})</h3>
                    <div className="p03-two-col">
                      <label className="form-group">
                        <span className="form-label">Count Sheet Reference</span>
                        <select
                          className="form-control"
                          value={selectedCountId}
                          onChange={(e) => setSelectedCountId(e.target.value)}
                        >
                          <option value="">Select closing count</option>
                          {counts.map((c) => (
                            <option key={c.id} value={c.id}>
                              Count {c.id.slice(0, 8)}… · {formatManilaTime(c.counted_at)}
                            </option>
                          ))}
                        </select>
                      </label>
                      {officers.length > 0 ? (
                        <SearchableRecordPicker
                          id="return-receiver-officer"
                          label="Stockroom Receiver"
                          options={officers.map((o) => ({
                            id: o.user_id,
                            primaryLabel: o.display_name,
                            secondaryLabel: `${o.public_id} · ${o.duties.join(', ')}`,
                            badge: 'Officer',
                            badgeTone: 'ready',
                            searchText: `${o.display_name} ${o.public_id} ${o.user_id}`,
                            meta: o,
                          }))}
                          valueId={returnReceiverId}
                          onSelect={(opt) => setReturnReceiverId(opt?.id ?? '')}
                          placeholder="Select stockroom receiver officer"
                        />
                      ) : (
                        <label className="form-group">
                          <span className="form-label">Stockroom Receiver User ID</span>
                          <input
                            type="text"
                            className="form-control"
                            value={returnReceiverId}
                            onChange={(e) => setReturnReceiverId(e.target.value)}
                          />
                        </label>
                      )}
                    </div>
                    <div className="p03-two-col">
                      <label className="form-group">
                        <span className="form-label">Usable Booth Lot ID</span>
                        <input
                          type="text"
                          className="form-control"
                          value={returnLotId}
                          onChange={(e) => setReturnLotId(e.target.value)}
                          placeholder="Verified BOOTH USABLE lot UUID"
                        />
                      </label>
                      <label className="form-group">
                        <span className="form-label">Basis Segment ID</span>
                        <input
                          type="text"
                          className="form-control"
                          value={returnBasisSegmentId}
                          onChange={(e) => setReturnBasisSegmentId(e.target.value)}
                          placeholder="Verified StockRange basis_segment_id UUID"
                        />
                      </label>
                    </div>
                    <label className="form-group">
                      <span className="form-label">Verified Return Qty</span>
                      <input
                        type="text"
                        className="form-control"
                        value={returnQty}
                        onChange={(e) => setReturnQty(e.target.value)}
                      />
                    </label>
                    <button
                      type="button"
                      className="btn-batcave-secondary"
                      disabled={
                        busy ||
                        !isActionPermitted(chapterAccess, 'booth_returns.prepare') ||
                        !selectedCountId ||
                        !returnReceiverId.trim() ||
                        !returnLotId.trim() ||
                        !returnBasisSegmentId.trim()
                      }
                      onClick={() =>
                        void executeStage4Op(
                          (key) =>
                            prepareBoothReturn(
                              chapterId,
                              selectedBooth.id,
                              {
                                expected_booth_version: selectedBooth.version,
                                count_id: selectedCountId,
                                stockroom_receiver_id: returnReceiverId.trim(),
                                lines: [
                                  {
                                    variant_id: countVariantId,
                                    lot_id: returnLotId.trim(),
                                    quantity: returnQty.trim(),
                                    ranges: [
                                      {
                                        stock_lot_id: returnLotId.trim(),
                                        basis_segment_id: returnBasisSegmentId.trim(),
                                        offset_quantity: '0',
                                        quantity: returnQty.trim(),
                                      },
                                    ],
                                  },
                                ],
                              },
                              key,
                            ),
                          'Usable booth return IS_AR prepared.',
                          (ret) => setSelectedReturnId(ret.id),
                        )
                      }
                    >
                      Prepare Usable Return (IS_AR)
                    </button>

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
                            Print Return IS/AR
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
                                Canvas Signature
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
                              disabled={busy || !canAckReturn || !returnAckBinding}
                              title={actionBlockReason(chapterAccess, 'booth_returns.acknowledge') ?? undefined}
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
                            disabled={busy || !canPostReturn || selectedReturn.status !== 'acknowledgment_matched'}
                            title={actionBlockReason(chapterAccess, 'booth_returns.post') ?? undefined}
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
                          {selectedReturn.status !== 'posted' && selectedReturn.status !== 'canceled' && (
                            <button
                              type="button"
                              className="btn-batcave-secondary p02-compact-btn"
                              disabled={busy || !canPrepareReturn}
                              title={actionBlockReason(chapterAccess, 'booth_returns.prepare') ?? undefined}
                              onClick={() =>
                                void executeStage4Op(
                                  (key) =>
                                    cancelBoothReturn(
                                      chapterId,
                                      selectedBooth.id,
                                      selectedReturn.id,
                                      selectedReturn.version,
                                      'Canceled before post',
                                      key,
                                    ),
                                  'Unposted return canceled.',
                                )
                              }
                            >
                              Cancel Return
                            </button>
                          )}
                        </div>
                      </div>
                    )}
                  </div>

                  {/* Remittance + Review + Close */}
                  <div className="s2-panel form-stack">
                    <h3 className="s2-panel-title">3. Sales Remittances &amp; Independent Closeout</h3>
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
                      disabled={busy || !canManageRemit || !remitEvidence || !remitRef.trim()}
                      title={actionBlockReason(chapterAccess, 'booth_remittances.manage') ?? undefined}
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
                        disabled={busy || !isActionPermitted(chapterAccess, 'booth_remittances.review')}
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
                          )
                        }
                      >
                        Record Closeout Review
                      </button>
                      <button
                        type="button"
                        className="btn-batcave-primary"
                        disabled={busy || !isActionPermitted(chapterAccess, 'booths.close')}
                        onClick={() =>
                          void executeStage4Op(
                            (key) => closeBooth(chapterId, selectedBooth.id, selectedBooth.version, key),
                            'Booth event closed cleanly! All custody, ADJ, and financial gates passed.',
                            () => setClosureBlockers([]),
                          )
                        }
                      >
                        Close Booth Event
                      </button>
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

        {/* S-18 UNIFIED ADJ REGISTER */}
        {section === 'adj' && (
          <section className="p03-card surface-card form-stack">
            <div className="p02-members-grid">
              <div className="s2-panel form-stack">
                <div className="p03-card-header-row">
                  <h3 className="s2-panel-title">ADJ Register ({adjs.length})</h3>
                  <select
                    className="form-control"
                    value={adjStatusFilter}
                    onChange={(e) => setAdjStatusFilter((e.target.value || '') as AdjStatus | '')}
                  >
                    <option value="">All statuses</option>
                    <option value="draft">draft</option>
                    <option value="pending_inspection">pending_inspection</option>
                    <option value="pending_recount">pending_recount</option>
                    <option value="pending_approval">pending_approval</option>
                    <option value="pending_second_approval">pending_second_approval</option>
                    <option value="approved">approved</option>
                    <option value="posted_pending_followup">posted_pending_followup</option>
                    <option value="resolved">resolved</option>
                  </select>
                </div>

                {adjs.map((a) => (
                  <article
                    key={a.id}
                    className={`p03-history-card ${activeAdj?.id === a.id ? 'is-search-match' : ''}`}
                  >
                    <div className="p03-history-head">
                      <div className="p03-history-title-group">
                        <strong>{a.reference_number ?? a.id.slice(0, 8)}</strong>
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
                      <span>v{a.version} · mat v{a.material_version}</span>
                    </div>
                  </article>
                ))}

                <hr />
                <h4 className="s2-panel-title">Create Source-Linked ADJ Draft</h4>
                <label className="form-group">
                  <span className="form-label">ADJ Kind</span>
                  <select
                    className="form-control"
                    value={adjKind}
                    onChange={(e) => setAdjKind(e.target.value as AdjKind)}
                  >
                    <option value="claim_even_exchange">Claim — Even Exchange</option>
                    <option value="claim_defective_replacement">Claim — Defective Replacement</option>
                    <option value="claim_unequal_exchange">Claim — Unequal Exchange</option>
                    <option value="claim_return_refund">Claim — Return &amp; Refund</option>
                    <option value="booth_count_variance">Booth Count Variance</option>
                    <option value="booth_damage">Booth Damage</option>
                    <option value="stockroom_count_variance">Stockroom Count Variance / Later Found IPC</option>
                  </select>
                </label>

                {adjKind.startsWith('claim_') ? (
                  <>
                    <SearchableRecordPicker
                      id="adj-claim-source"
                      label="Genuine Sale / Customer DR Source"
                      options={claimSources.map((cs) => {
                        const key =
                          cs.source_track === 'track1'
                            ? `t1:${cs.customer_dr_id}`
                            : `t2:${cs.booth_sale_id}`;
                        return {
                          id: key,
                          primaryLabel:
                            cs.source_track === 'track1'
                              ? `Track 1 ${cs.receipt_reference} / ${cs.customer_dr_reference}`
                              : `Track 2 Booth OR ${cs.receipt_reference}`,
                          secondaryLabel: `${cs.buyer_label ?? 'Walk-in'} · deadline ${formatManilaTime(cs.claim_deadline_at)}`,
                          badge: cs.source_track,
                          badgeTone: 'ready' as const,
                          searchText: `${cs.receipt_reference} ${cs.customer_dr_reference ?? ''} ${cs.buyer_label ?? ''}`,
                          meta: cs,
                        };
                      })}
                      valueId={selectedSourceKey}
                      onSelect={(opt) => {
                        setSelectedSourceKey(opt?.id ?? '');
                        setClaimEvidence(null);
                      }}
                      placeholder="Select verified Track 1 DR+OR or Track 2 booth OR"
                    />
                    <label className="form-group">
                      <span className="form-label">Claimed Quantity</span>
                      <input
                        type="text"
                        className="form-control"
                        value={claimLineQty}
                        onChange={(e) => setClaimLineQty(e.target.value)}
                      />
                    </label>
                    {selectedClaimSource && (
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
                    )}
                  </>
                ) : adjKind === 'booth_count_variance' || adjKind === 'booth_damage' ? (
                  <div className="p03-two-col">
                    <label className="form-group">
                      <span className="form-label">Booth ID</span>
                      <input
                        type="text"
                        className="form-control"
                        value={varianceBoothId || selectedBoothId}
                        onChange={(e) => setVarianceBoothId(e.target.value)}
                      />
                    </label>
                    <label className="form-group">
                      <span className="form-label">Booth Closing Count ID</span>
                      <input
                        type="text"
                        className="form-control"
                        value={varianceClosingCountId || selectedCountId}
                        onChange={(e) => setVarianceClosingCountId(e.target.value)}
                      />
                    </label>
                    <label className="form-group">
                      <span className="form-label">Expected Qty</span>
                      <input
                        type="text"
                        className="form-control"
                        value={varianceExpectedQty}
                        onChange={(e) => setVarianceExpectedQty(e.target.value)}
                      />
                    </label>
                    <label className="form-group">
                      <span className="form-label">Counted Qty</span>
                      <input
                        type="text"
                        className="form-control"
                        value={varianceCountedQty}
                        onChange={(e) => setVarianceCountedQty(e.target.value)}
                      />
                    </label>
                  </div>
                ) : (
                  <div className="p03-two-col">
                    <label className="form-group">
                      <span className="form-label">Count Record ID</span>
                      <input
                        type="text"
                        className="form-control"
                        value={varianceCountRecordId}
                        onChange={(e) => setVarianceCountRecordId(e.target.value)}
                      />
                    </label>
                    <label className="form-group">
                      <span className="form-label">Opening IPC ID (for later-found stock)</span>
                      <input
                        type="text"
                        className="form-control"
                        value={varianceOpeningIpcId}
                        onChange={(e) => setVarianceOpeningIpcId(e.target.value)}
                      />
                    </label>
                    <label className="form-group">
                      <span className="form-label">Expected Qty</span>
                      <input
                        type="text"
                        className="form-control"
                        value={varianceExpectedQty}
                        onChange={(e) => setVarianceExpectedQty(e.target.value)}
                      />
                    </label>
                    <label className="form-group">
                      <span className="form-label">Counted Qty</span>
                      <input
                        type="text"
                        className="form-control"
                        value={varianceCountedQty}
                        onChange={(e) => setVarianceCountedQty(e.target.value)}
                      />
                    </label>
                  </div>
                )}

                <label className="form-group">
                  <span className="form-label">ADJ Reason</span>
                  <input
                    type="text"
                    className="form-control"
                    value={adjReason}
                    onChange={(e) => setAdjReason(e.target.value)}
                  />
                </label>
                <button
                  type="button"
                  className="btn-batcave-primary"
                  disabled={
                    busy ||
                    !canManageAdj ||
                    !adjReason.trim() ||
                    (adjKind.startsWith('claim_')
                      ? !selectedClaimSource || !selectedClaimSource.lines[0] || !claimEvidence
                      : adjKind === 'stockroom_count_variance'
                        ? !varianceCountRecordId.trim() || !(countVariantId || candidates.variantOptions[0]?.id)
                        : !(varianceBoothId || selectedBoothId).trim() ||
                          !(varianceClosingCountId || selectedCountId).trim() ||
                          !(countVariantId || candidates.variantOptions[0]?.id))
                  }
                  title={actionBlockReason(chapterAccess, 'adjs.manage') ?? undefined}
                  onClick={() => {
                    if (adjKind.startsWith('claim_') && selectedClaimSource && claimEvidence) {
                      const firstLine = selectedClaimSource.lines[0];
                      if (!firstLine) {
                        return;
                      }
                      void executeStage4Op(
                        (key) =>
                          createAdj(
                            chapterId,
                            {
                              adj_kind: adjKind as 'claim_even_exchange',
                              source:
                                selectedClaimSource.source_track === 'track1'
                                  ? {
                                      source_track: 'track1',
                                      official_receipt_id: selectedClaimSource.official_receipt_id,
                                      customer_dr_id: selectedClaimSource.customer_dr_id,
                                      signed_customer_dr_evidence_id:
                                        selectedClaimSource.signed_customer_dr_evidence_id,
                                    }
                                  : {
                                      source_track: 'track2',
                                      booth_id: selectedClaimSource.booth_id,
                                      booth_sale_id: selectedClaimSource.booth_sale_id,
                                    },
                              reason: adjReason.trim(),
                              lines: [{ source_line_id: firstLine.source_line_id, claimed_quantity: claimLineQty.trim() }],
                              claim_evidence: claimEvidence,
                            },
                            key,
                          ),
                        'Source-linked ADJ draft created.',
                        (created) => setSelectedAdjId(created.id),
                      );
                    } else if (adjKind === 'booth_count_variance' || adjKind === 'booth_damage') {
                      const bId = (varianceBoothId || selectedBoothId).trim();
                      const cId = (varianceClosingCountId || selectedCountId).trim();
                      const vId = countVariantId || candidates.variantOptions[0]?.id || '';
                      if (!bId || !cId || !vId) {
                        return;
                      }
                      void executeStage4Op(
                        (key) =>
                          createAdj(
                            chapterId,
                            {
                              adj_kind: adjKind,
                              source: {
                                booth_id: bId,
                                booth_closing_count_id: cId,
                              },
                              reason: adjReason.trim(),
                              lines: [
                                {
                                  source_line_id: cId,
                                  variant_id: vId,
                                  stock_lot_id: null,
                                  expected_quantity: varianceExpectedQty.trim(),
                                  counted_quantity: varianceCountedQty.trim(),
                                },
                              ],
                            },
                            key,
                          ),
                        `Booth ${adjKind} ADJ draft created.`,
                        (created) => setSelectedAdjId(created.id),
                      );
                    } else if (adjKind === 'stockroom_count_variance' && varianceCountRecordId.trim()) {
                      void executeStage4Op(
                        (key) =>
                          createAdj(
                            chapterId,
                            {
                              adj_kind: 'stockroom_count_variance',
                              source: {
                                count_kind: varianceOpeningIpcId.trim()
                                  ? 'later_found_after_opening_ipc'
                                  : 'routine_count',
                                count_record_id: varianceCountRecordId.trim(),
                                opening_ipc_id: varianceOpeningIpcId.trim() || null,
                              },
                              reason: adjReason.trim(),
                              lines: [
                                {
                                  source_line_id: varianceCountRecordId.trim(),
                                  variant_id: countVariantId || candidates.variantOptions[0]?.id || '',
                                  stock_lot_id: null,
                                  expected_quantity: varianceExpectedQty.trim(),
                                  counted_quantity: varianceCountedQty.trim(),
                                },
                              ],
                            },
                            key,
                          ),
                        'Stockroom variance ADJ draft created.',
                        (created) => setSelectedAdjId(created.id),
                      );
                    }
                  }}
                >
                  Create ADJ Draft
                </button>
              </div>

              {/* ADJ Detail + GOV-06 */}
              <div className="s2-panel form-stack">
                {!activeAdj ? (
                  <p className="p03-muted-copy">Select an ADJ slip on the left to inspect, approve, post, or handle follow-ups.</p>
                ) : (
                  <>
                    <div className="p03-card-header-row">
                      <div>
                        <h3 className="s2-panel-title">
                          {activeAdj.reference_number ?? activeAdj.id} · {activeAdj.status}
                        </h3>
                        <p className="s2-panel-sub">
                          Follow-ups pending: replacement={String(activeAdj.followups.replacement_pending)},
                          quarantine={String(activeAdj.followups.quarantine_pending)},
                          financial={String(activeAdj.followups.financial_pending)},
                          supplier={String(activeAdj.followups.supplier_pending)}
                        </p>
                      </div>
                      <button
                        type="button"
                        className="btn-batcave-secondary p02-compact-btn"
                        onClick={() => void handlePrint(() => printAdj(chapterId, activeAdj.id))}
                      >
                        Print ADJ
                      </button>
                    </div>

                    <div className="s2-btn-row">
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        disabled={busy || !canManageAdj}
                        title={actionBlockReason(chapterAccess, 'adjs.manage') ?? undefined}
                        onClick={() =>
                          void executeStage4Op(
                            (key) => submitAdj(chapterId, activeAdj.id, activeAdj.version, key),
                            'ADJ submitted for inspection/recount & GOV-06 routing.',
                          )
                        }
                      >
                        Submit
                      </button>
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        disabled={busy || !canPostAdj || activeAdj.status !== 'approved'}
                        title={actionBlockReason(chapterAccess, 'adjs.post') ?? undefined}
                        onClick={() =>
                          void executeStage4Op(
                            (key) => postAdj(chapterId, activeAdj.id, activeAdj.version, key),
                            'Approved ADJ stock/variance effect posted once.',
                          )
                        }
                      >
                        Post Approved ADJ
                      </button>
                    </div>

                    {/* Claim Inspection vs Variance Recount */}
                    {activeAdj.adj_kind.startsWith('claim_') ? (
                      <div className="s2-panel form-stack">
                        <h4 className="s2-panel-title">Claim Inspection (resalable + unsalable + defective == claimed)</h4>
                        <div className="p03-two-col">
                          <label className="form-group">
                            <span className="form-label">Resalable</span>
                            <input type="text" className="form-control" value={inspResalable} onChange={(e) => setInspResalable(e.target.value)} />
                          </label>
                          <label className="form-group">
                            <span className="form-label">Unsalable Nondefective</span>
                            <input type="text" className="form-control" value={inspUnsalable} onChange={(e) => setInspUnsalable(e.target.value)} />
                          </label>
                        </div>
                        <label className="form-group">
                          <span className="form-label">Defective (Quarantine)</span>
                          <input type="text" className="form-control" value={inspDefective} onChange={(e) => setInspDefective(e.target.value)} />
                        </label>
                        <Stage2EvidenceUploader
                          chapterId={chapterId}
                          purpose="adj_inspection_evidence"
                          recordId={activeAdj.id}
                          recordLabel={`Inspection — ${activeAdj.reference_number ?? activeAdj.id}`}
                          selectedBinding={inspEvidence}
                          onSelectBinding={setInspEvidence}
                          reloadToken={evidenceSignal}
                        />
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || !canInspectAdj || !inspEvidence}
                          title={actionBlockReason(chapterAccess, 'adjs.inspect') ?? undefined}
                          onClick={() => {
                            if (activeAdj.adj_kind.startsWith('claim_')) {
                              const lines = activeAdj.lines.map((l) => ({
                                source_line_id: l.source_line_id,
                                resalable_quantity: inspResalable.trim(),
                                unsalable_nondefective_quantity: inspUnsalable.trim(),
                                defective_quantity: inspDefective.trim(),
                              }));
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
                        <label className="form-group">
                          <span className="form-label">Recounted Quantity</span>
                          <input type="text" className="form-control" value={recountQty} onChange={(e) => setRecountQty(e.target.value)} />
                        </label>
                        <Stage2EvidenceUploader
                          chapterId={chapterId}
                          purpose="adj_variance_count_sheet"
                          recordId={activeAdj.id}
                          recordLabel={`Recount — ${activeAdj.reference_number ?? activeAdj.id}`}
                          selectedBinding={recountEvidence}
                          onSelectBinding={setRecountEvidence}
                          reloadToken={evidenceSignal}
                        />
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || !canRecountAdj || !recountEvidence}
                          title={actionBlockReason(chapterAccess, 'adjs.recount') ?? undefined}
                          onClick={() => {
                            const lines = activeAdj.lines.map((l) => ({
                              source_line_id: l.source_line_id,
                              recounted_quantity: recountQty.trim(),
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
                            value={approvalSlot}
                            onChange={(e) => setApprovalSlot(e.target.value as AdjApprovalSlot)}
                          >
                            {activeAdj.approval_route.required_slots.map((s) => (
                              <option key={s} value={s}>
                                {s}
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
                          disabled={busy || !canApproveAdj || !approvalReason.trim()}
                          title={actionBlockReason(chapterAccess, 'adjs.approve') ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) =>
                                approveAdj(
                                  chapterId,
                                  activeAdj.id,
                                  {
                                    expected_version: activeAdj.version,
                                    slot: approvalSlot,
                                    reason: approvalReason.trim(),
                                  },
                                  key,
                                ),
                              `Recorded ${approvalSlot} approval.`,
                            )
                          }
                        >
                          Approve Slot
                        </button>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || !canApproveAdj || !approvalReason.trim()}
                          title={actionBlockReason(chapterAccess, 'adjs.approve') ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) =>
                                returnAdjForRevision(chapterId, activeAdj.id, activeAdj.version, approvalReason.trim(), key),
                              'ADJ returned for revision.',
                            )
                          }
                        >
                          Return
                        </button>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || !canApproveAdj || !approvalReason.trim()}
                          title={actionBlockReason(chapterAccess, 'adjs.approve') ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) => rejectAdj(chapterId, activeAdj.id, activeAdj.version, approvalReason.trim(), key),
                              'ADJ rejected (ledger unchanged).',
                            )
                          }
                        >
                          Reject
                        </button>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || !canManageAdj || !approvalReason.trim()}
                          title={actionBlockReason(chapterAccess, 'adjs.manage') ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) => reviseAdj(chapterId, activeAdj.id, activeAdj.version, approvalReason.trim(), key),
                              'ADJ reopened for revision.',
                            )
                          }
                        >
                          Revise
                        </button>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || !canManageAdj || !approvalReason.trim()}
                          title={actionBlockReason(chapterAccess, 'adjs.manage') ?? undefined}
                          onClick={() =>
                            void executeStage4Op(
                              (key) => cancelAdj(chapterId, activeAdj.id, activeAdj.version, approvalReason.trim(), key),
                              'ADJ canceled.',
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
                        {officers.length > 0 ? (
                          <SearchableRecordPicker
                            id="adj-repl-recipient"
                            label="Replacement Recipient"
                            options={officers.map((o) => ({
                              id: o.user_id,
                              primaryLabel: o.display_name,
                              secondaryLabel: `${o.public_id} · ${o.duties.join(', ')}`,
                              badge: 'Officer',
                              badgeTone: 'ready',
                              searchText: `${o.display_name} ${o.public_id} ${o.user_id}`,
                              meta: o,
                            }))}
                            valueId={replRecipientId}
                            onSelect={(opt) => setReplRecipientId(opt?.id ?? '')}
                            placeholder="Select officer/custodian recipient"
                          />
                        ) : (
                          <label className="form-group">
                            <span className="form-label">Recipient ID</span>
                            <input
                              type="text"
                              className="form-control"
                              value={replRecipientId}
                              onChange={(e) => setReplRecipientId(e.target.value)}
                            />
                          </label>
                        )}
                        {!activeAdj.replacement_handover ? (
                          <>
                            <div className="p03-two-col">
                              <label className="form-group">
                                <span className="form-label">Eligible Stockroom Lot ID</span>
                                <input
                                  type="text"
                                  className="form-control"
                                  value={replLotId}
                                  onChange={(e) => setReplLotId(e.target.value)}
                                  placeholder="Verified STOCKROOM USABLE lot UUID"
                                />
                              </label>
                              <label className="form-group">
                                <span className="form-label">Stock Basis Segment ID</span>
                                <input
                                  type="text"
                                  className="form-control"
                                  value={replBasisSegmentId}
                                  onChange={(e) => setReplBasisSegmentId(e.target.value)}
                                  placeholder="Verified StockRange basis_segment_id UUID"
                                />
                              </label>
                            </div>
                            <button
                              type="button"
                              className="btn-batcave-secondary p02-compact-btn"
                              disabled={
                                busy ||
                                !canHandoverAdj ||
                                !replRecipientId.trim() ||
                                !replLotId.trim() ||
                                !replBasisSegmentId.trim()
                              }
                              title={actionBlockReason(chapterAccess, 'adjs.handover') ?? undefined}
                              onClick={() =>
                                void executeStage4Op(
                                  (key) =>
                                    prepareAdjReplacementHandover(
                                      chapterId,
                                      activeAdj.id,
                                      {
                                        expected_version: activeAdj.version,
                                        recipient_id: replRecipientId.trim(),
                                        lines: activeAdj.replacement_entitlement.map((ent) => ({
                                          source_line_id: ent.source_line_id,
                                          variant_id: ent.variant_id,
                                          stock_lot_id: replLotId.trim(),
                                          basis_segment_id: replBasisSegmentId.trim(),
                                          offset_quantity: '0',
                                          quantity: ent.quantity,
                                          unit_value_php: ent.unit_value_php,
                                        })),
                                      },
                                      key,
                                    ),
                                  'Replacement handover prepared.',
                                )
                              }
                            >
                              Prepare Replacement Handover
                            </button>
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
                                    Canvas Pad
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
                                    recordLabel={`ADJ Replacement ${activeAdj.reference_number ?? activeAdj.id}`}
                                    purpose="adj_replacement_acknowledgment"
                                    onUploaded={(r) => setReplAckBinding(r.binding)}
                                  />
                                ) : (
                                  <Stage2EvidenceUploader
                                    chapterId={chapterId}
                                    purpose="adj_replacement_acknowledgment"
                                    recordId={activeAdj.replacement_handover.id}
                                    recordLabel={`ADJ Replacement`}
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
                                    !canHandoverAdj ||
                                    !replAckBinding ||
                                    !(
                                      activeAdj.replacement_handover.material.recipient_id ||
                                      replRecipientId.trim()
                                    )
                                  }
                                  title={actionBlockReason(chapterAccess, 'adjs.handover') ?? undefined}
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
                                  disabled={busy || !canHandoverAdj}
                                  title={actionBlockReason(chapterAccess, 'adjs.handover') ?? undefined}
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
                          <label className="form-group">
                            <span className="form-label">Quarantine Lot ID</span>
                            <input type="text" className="form-control" value={quarantineLotId} onChange={(e) => setQuarantineLotId(e.target.value)} />
                          </label>
                          <label className="form-group">
                            <span className="form-label">Disposition</span>
                            <select
                              className="form-control"
                              value={quarantineDisp}
                              onChange={(e) => setQuarantineDisp(e.target.value as QuarantineDispositionKind)}
                            >
                              <option value="cleared_to_usable">cleared_to_usable</option>
                              <option value="returned_to_supplier">returned_to_supplier</option>
                              <option value="disposed">disposed</option>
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
                          recordLabel={`Quarantine Disposition — ${activeAdj.reference_number ?? activeAdj.id}`}
                          selectedBinding={quarantineEvidence}
                          onSelectBinding={setQuarantineEvidence}
                          reloadToken={evidenceSignal}
                        />
                        <button
                          type="button"
                          className="btn-batcave-primary p02-compact-btn"
                          disabled={
                            busy ||
                            !canDisposeQuarantine ||
                            !quarantineEvidence ||
                            !quarantineLotId.trim() ||
                            !quarantineQty.trim() ||
                            !quarantineReason.trim()
                          }
                          title={actionBlockReason(chapterAccess, 'adjs.dispose_quarantine') ?? undefined}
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

        {/* S-19 FINANCIAL RESOLUTIONS */}
        {section === 'finance' && (
          <section className="p03-card surface-card form-stack">
            <div className="p02-members-grid">
              <div className="s2-panel form-stack">
                <h3 className="s2-panel-title">Open Financial Obligations ({obligations.length}) &amp; Proposals ({resolutions.length})</h3>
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

                {resolutions.map((res) => (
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
                <h4 className="s2-panel-title">Propose New Financial Resolution</h4>
                <div className="p03-two-col">
                  <label className="form-group">
                    <span className="form-label">Source Kind</span>
                    <select
                      className="form-control"
                      value={finSourceKind}
                      onChange={(e) => setFinSourceKind(e.target.value as FinancialResolutionSourceKind)}
                    >
                      <option value="adj">ADJ Claim</option>
                      <option value="financial_obligation">Stage 3 SO Financial Obligation</option>
                    </select>
                  </label>
                  <label className="form-group">
                    <span className="form-label">Mode</span>
                    <select
                      className="form-control"
                      value={finMode}
                      onChange={(e) => setFinMode(e.target.value as FinancialResolutionMode)}
                    >
                      <option value="refund_disbursement">Refund Disbursement</option>
                      <option value="credit_reapplication">Credit Reapplication to SO</option>
                      <option value="additional_payment_collection">Unequal Exchange Extra Collection</option>
                    </select>
                  </label>
                </div>
                <div className="p03-two-col">
                  <label className="form-group">
                    <span className="form-label">{finSourceKind === 'adj' ? 'ADJ ID' : 'Obligation ID'}</span>
                    <input
                      type="text"
                      className="form-control"
                      value={finSourceKind === 'adj' ? finAdjId : finObligationId}
                      onChange={(e) =>
                        finSourceKind === 'adj' ? setFinAdjId(e.target.value) : setFinObligationId(e.target.value)
                      }
                    />
                  </label>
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
                    !canManageFin ||
                    !finReason.trim() ||
                    !finAmountPhp.trim() ||
                    (finSourceKind === 'adj' ? !finAdjId.trim() : !finObligationId.trim())
                  }
                  title={actionBlockReason(chapterAccess, 'financial_resolutions.manage') ?? undefined}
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
                      Finance approval (`approved_pending_execution`) is strictly distinct from actual refund execution (`executed` + RFND receipt + payment coverage adjustment).
                    </p>
                    {selectedResolution.refund && (
                      <div className="s2-inline-alert is-ready">
                        <strong>Executed Refund:</strong>{' '}
                        <code>{selectedResolution.refund.refund_reference}</code> · ₱
                        {selectedResolution.refund.material.amount_php} via{' '}
                        {selectedResolution.refund.material.disbursement_source} (
                        {selectedResolution.refund.material.disbursement_channel})
                      </div>
                    )}
                    {selectedResolution.credit && (
                      <div className="s2-inline-alert is-ready">
                        <strong>Credit Reapplied:</strong> Allocation{' '}
                        <code>{selectedResolution.credit.credit_allocation_id}</code> → SO{' '}
                        <code>{selectedResolution.credit.target_so_id}</code>
                      </div>
                    )}
                    {selectedResolution.payment && (
                      <div className="s2-inline-alert is-ready">
                        <strong>Additional Payment OR:</strong>{' '}
                        <code>{selectedResolution.payment.official_receipt_reference}</code> (Payment{' '}
                        <code>{selectedResolution.payment.payment_id.slice(0, 8)}…</code>)
                      </div>
                    )}
                    <div className="s2-btn-row">
                      <button
                        type="button"
                        className="btn-batcave-secondary p02-compact-btn"
                        onClick={() => void handlePrint(() => printFinancialResolution(chapterId, selectedResolution.id))}
                      >
                        Print Voucher HTML
                      </button>
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        disabled={busy || !canApproveFin || selectedResolution.status !== 'pending_finance_approval'}
                        title={actionBlockReason(chapterAccess, 'financial_resolutions.approve') ?? undefined}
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
                        disabled={busy || !canApproveFin || selectedResolution.status !== 'pending_finance_approval' || !finReason.trim()}
                        title={actionBlockReason(chapterAccess, 'financial_resolutions.approve') ?? undefined}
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
                          <h4 className="s2-panel-title">Execute Approved Refund (Issues RFND + Adjusts Credit)</h4>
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
                            <label className="form-group">
                              <span className="form-label">Open Booth ID</span>
                              <input type="text" className="form-control" value={execBoothId} onChange={(e) => setExecBoothId(e.target.value)} />
                            </label>
                          )}
                          <Stage2EvidenceUploader
                            chapterId={chapterId}
                            purpose="refund_execution_proof"
                            recordId={selectedResolution.id}
                            recordLabel={`Refund Proof`}
                            selectedBinding={execProof}
                            onSelectBinding={setExecProof}
                            reloadToken={evidenceSignal}
                          />
                          <button
                            type="button"
                            className="btn-batcave-primary"
                            disabled={
                              busy ||
                              !canExecuteFin ||
                              !execProof ||
                              (execDisbSource === 'booth_cash' && (!execBoothId.trim() || execChannel !== 'cash'))
                            }
                            title={actionBlockReason(chapterAccess, 'financial_resolutions.execute') ?? undefined}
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
                                'Refund executed! RFND reference allocated and payment coverage adjusted.',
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
                          <label className="form-group">
                            <span className="form-label">Target Active SO ID</span>
                            <input type="text" className="form-control" value={execTargetSoId} onChange={(e) => setExecTargetSoId(e.target.value)} />
                          </label>
                          <button
                            type="button"
                            className="btn-batcave-primary"
                            disabled={busy || !canExecuteFin || !execTargetSoId.trim()}
                            title={actionBlockReason(chapterAccess, 'financial_resolutions.execute') ?? undefined}
                            onClick={() =>
                              void executeStage4Op(
                                (key) =>
                                  executeFinancialResolution(
                                    chapterId,
                                    selectedResolution.id,
                                    { expected_version: selectedResolution.version, target_so_id: execTargetSoId.trim() },
                                    key,
                                  ),
                                'Verified credit reapplied to target SO.',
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
                              !canExecuteFin ||
                              (extraPayChannel === 'gcash' && (!extraPayAcctId.trim() || !extraPayRef.trim()))
                            }
                            title={actionBlockReason(chapterAccess, 'financial_resolutions.execute') ?? undefined}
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
                                'Additional payment verified and OR allocated; replacement gate cleared.',
                              )
                            }
                          >
                            Collect Additional Payment
                          </button>
                        </div>
                      )}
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

        {/* SUPPLIER FOLLOWUPS */}
        {section === 'supplier' && (
          <section className="p03-card surface-card form-stack">
            <div className="p02-members-grid">
              <div className="s2-panel form-stack">
                <h3 className="s2-panel-title">Supplier Follow-ups ({followups.length})</h3>
                {followups.map((f) => (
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
                  </article>
                ))}
                <hr />
                <label className="form-group">
                  <span className="form-label">Follow-up Kind</span>
                  <select
                    className="form-control"
                    value={supKind}
                    onChange={(e) => setSupKind(e.target.value as SupplierFollowupKind)}
                  >
                    <option value="defective_return_claim">Defective Return Claim (ADJ + Quarantine)</option>
                    <option value="funded_cancellation_commitment">Funded Cancellation PO/RepF Commitment</option>
                  </select>
                </label>
                {supKind === 'defective_return_claim' ? (
                  <div className="p03-two-col">
                    <input type="text" className="form-control" placeholder="ADJ ID" value={supAdjId} onChange={(e) => setSupAdjId(e.target.value)} />
                    <input type="text" className="form-control" placeholder="Quarantine Lot ID" value={supLotId} onChange={(e) => setSupLotId(e.target.value)} />
                  </div>
                ) : (
                  <div className="p03-two-col">
                    <input type="text" className="form-control" placeholder="Obligation ID" value={supObligationId} onChange={(e) => setSupObligationId(e.target.value)} />
                    <input type="text" className="form-control" placeholder="PO ID (or RepF)" value={supPoId} onChange={(e) => setSupPoId(e.target.value)} />
                    <input type="text" className="form-control" placeholder="RepF ID (optional)" value={supRepfId} onChange={(e) => setSupRepfId(e.target.value)} />
                  </div>
                )}
                <input type="text" className="form-control" placeholder="Reason" value={supReason} onChange={(e) => setSupReason(e.target.value)} />
                <button
                  type="button"
                  className="btn-batcave-primary"
                  disabled={
                    busy ||
                    !canManageSup ||
                    !supReason.trim() ||
                    (supKind === 'defective_return_claim'
                      ? !supAdjId.trim() || !supLotId.trim()
                      : !supObligationId.trim() || (!supPoId.trim() && !supRepfId.trim()))
                  }
                  title={actionBlockReason(chapterAccess, 'supplier_followups.manage') ?? undefined}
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
                      </div>
                    )}
                    <div className="p03-two-col">
                      <select
                        className="form-control"
                        value={supContactStatus}
                        onChange={(e) => setSupContactStatus(e.target.value as 'supplier_contacted' | 'under_review')}
                      >
                        <option value="supplier_contacted">supplier_contacted</option>
                        <option value="under_review">under_review</option>
                      </select>
                      <input type="text" className="form-control" placeholder="Contact notes..." value={supContactNotes} onChange={(e) => setSupContactNotes(e.target.value)} />
                    </div>
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      disabled={busy || !canManageSup || !supContactNotes.trim()}
                      title={actionBlockReason(chapterAccess, 'supplier_followups.manage') ?? undefined}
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
                      <select
                        className="form-control"
                        value={supDisposition}
                        onChange={(e) => setSupDisposition(e.target.value as SupplierFollowupDisposition)}
                      >
                        <option value="po_canceled">po_canceled</option>
                        <option value="po_closed_short">po_closed_short</option>
                        <option value="reallocated_to_chapter_stock">reallocated_to_chapter_stock</option>
                        <option value="supplier_replacement_received">supplier_replacement_received</option>
                        <option value="supplier_credit_received">supplier_credit_received</option>
                        <option value="approved_write_off">approved_write_off</option>
                      </select>
                      <input type="text" className="form-control" placeholder="RM ID (when replacement received)" value={supRmId} onChange={(e) => setSupRmId(e.target.value)} />
                    </div>
                    <input type="text" className="form-control" placeholder="Resolution reason" value={supResolveReason} onChange={(e) => setSupResolveReason(e.target.value)} />
                    <Stage2EvidenceUploader
                      chapterId={chapterId}
                      purpose="supplier_followup_evidence"
                      recordId={selectedFollowup.id}
                      recordLabel={`Supplier Resolution`}
                      selectedBinding={supEvidence}
                      onSelectBinding={setSupEvidence}
                      reloadToken={evidenceSignal}
                    />
                    <button
                      type="button"
                      className="btn-batcave-primary"
                      disabled={busy || !canResolveSup || !supEvidence || !supResolveReason.trim()}
                      title={actionBlockReason(chapterAccess, 'supplier_followups.resolve') ?? undefined}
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
                          'Supplier follow-up resolved and linked PO/SO obligations updated.',
                        )
                      }
                    >
                      Resolve Supplier Follow-up
                    </button>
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
              <h4 className="s2-panel-title">Printable HTML Preview</h4>
              <button
                type="button"
                className="btn-batcave-secondary p02-compact-btn"
                onClick={() => setPrintHtmlPreview(null)}
              >
                Close
              </button>
            </div>
            <iframe
              title="Stage 4 printable preview"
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
