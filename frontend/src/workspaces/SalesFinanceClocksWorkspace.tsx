import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  actionBlockReason,
  isActionPermitted,
} from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import {
  localDateTimeToUtcInstant,
  nowUtcInstant,
  utcInstantToLocalDateTimeInput,
} from '../api/stage2Client.ts';
import {
  allocatePaymentCredit,
  approveBackorderProcurementCost,
  buildAccessSetupConflict,
  computePaymentAllocationSplit,
  extractDuplicateReferenceConflict,
  extractStage3Conflict,
  findFinanceOperationByKey,
  issueSalesInvoice,
  listAllPaymentAccountCandidates,
  listAllPayments,
  listAllSalesInvoices,
  listAllSalesOrders,
  listPaymentHistory,
  listPaymentRelatedRecords,
  listSalesInvoiceHistory,
  listSalesInvoiceRelatedRecords,
  normalizeNegativeAdjustmentPhp,
  parseDecimalScaled,
  printPayment,
  printSalesInvoice,
  readFinanceOperation,
  readPayment,
  readSalesInvoice,
  readSalesOrder,
  readSalesOrderFinancialSummary,
  recordPaymentSubmission,
  recordSalesInvoiceAdjustment,
  rejectPaymentSubmission,
  resolveBackorderCostExceedance,
  toNullableTrimmed,
  validateCostExceedanceResolutionInput,
  validatePaymentSubmissionInput,
  verifyPaymentAndIssueOr,
} from '../api/stage3Client.ts';
import type {
  BackorderCostExceedanceDecision,
  FinanceOperationName,
  Payment,
  PaymentAccountCandidate,
  PaymentAllocationPurpose,
  PaymentChannel,
  PaymentHistoryEntry,
  PaymentRelatedRecord,
  SalesInvoice,
  SalesInvoiceAdjustmentKind,
  SalesInvoiceHistoryEntry,
  SalesInvoiceRelatedRecord,
  SalesOrder,
  SalesOrderFinancialSummary,
  Stage3ConflictPayload,
} from '../api/stage3Types.ts';
import type { Stage2EvidenceByteBinding } from '../api/stage2Types.ts';
import type { ChapterAccessSnapshot, WorkspaceTab } from '../api/types.ts';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { Stage2AuditPanels } from '../components/Stage2AuditPanels.tsx';
import { Stage2EvidenceUploader } from '../components/Stage2EvidenceUploader.tsx';
import { SearchableRecordPicker } from '../components/Stage2RecordPicker.tsx';
import type { SearchablePickerOption } from '../components/Stage2RecordPicker.tsx';
import { WorkspaceHeaderCard } from '../components/WorkspaceHeaderCard.tsx';
import {
  ObligationsPanel,
  Stage3ConflictAlert,
  TwoClocksPanel,
} from '../components/Stage3SharedComponents.tsx';

interface SalesFinanceClocksWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  evidenceSignal?: number;
  chapterAccess: ChapterAccessSnapshot | null;
  initialSoId?: string | null;
  initialPaymentId?: string | null;
  onNavigateTab?: (tab: WorkspaceTab, opts?: { soId?: string; paymentId?: string }) => void;
  onBackToDashboard: () => void;
}

export function SalesFinanceClocksWorkspace({
  userId: _userId,
  chapterId,
  refreshSignal,
  domainSignal = 0,
  evidenceSignal = 0,
  chapterAccess,
  initialSoId = null,
  initialPaymentId = null,
  onNavigateTab,
  onBackToDashboard,
}: SalesFinanceClocksWorkspaceProps) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [viewTab, setViewTab] = useState<'payments' | 'invoices' | 'cost_review'>('payments');
  const [searchQuery, setSearchQuery] = useState('');
  const [conflict, setConflict] = useState<Stage3ConflictPayload<unknown> | null>(null);
  const [duplicateRefError, setDuplicateRefError] = useState<string | null>(null);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const [replayed, setReplayed] = useState(false);
  const [pendingActionKey, setPendingActionKey] = useState<string | null>(null);
  const [lastOpHint, setLastOpHint] = useState<{
    operationName: FinanceOperationName;
    actionKey: string;
    operationId?: string;
  } | null>(null);

  // Loaded projections
  const [orders, setOrders] = useState<SalesOrder[]>([]);
  const [selectedSoId, setSelectedSoId] = useState<string>(initialSoId ?? '');
  const [selectedSo, setSelectedSo] = useState<SalesOrder | null>(null);
  const [financialSummary, setFinancialSummary] = useState<SalesOrderFinancialSummary | null>(null);
  const [invoices, setInvoices] = useState<SalesInvoice[]>([]);
  const [selectedSiId, setSelectedSiId] = useState<string>('');
  const [selectedSi, setSelectedSi] = useState<SalesInvoice | null>(null);
  const [siHistory, setSiHistory] = useState<SalesInvoiceHistoryEntry[]>([]);
  const [siRelated, setSiRelated] = useState<SalesInvoiceRelatedRecord[]>([]);

  const [paymentAccounts, setPaymentAccounts] = useState<PaymentAccountCandidate[]>([]);
  const [payments, setPayments] = useState<Payment[]>([]);
  const [selectedPaymentId, setSelectedPaymentId] = useState<string>(initialPaymentId ?? '');
  const [selectedPayment, setSelectedPayment] = useState<Payment | null>(null);
  const [paymentHistory, setPaymentHistory] = useState<PaymentHistoryEntry[]>([]);
  const [paymentRelated, setPaymentRelated] = useState<PaymentRelatedRecord[]>([]);

  // SI forms
  const [issueSiNotes, setIssueSiNotes] = useState('');
  const [adjKind, setAdjKind] = useState<SalesInvoiceAdjustmentKind>('partial_cancellation');
  const [adjReason, setAdjReason] = useState('');
  const [adjLines, setAdjLines] = useState<
    Record<string, { quantity_reduced: string; adjustment_amount_php: string }>
  >({});

  // Payment submission form (strictly preserved across duplicate_payment_reference 409)
  const [subAccountId, setSubAccountId] = useState('');
  const [subChannel, setSubChannel] = useState<PaymentChannel>('gcash');
  const [subAmountPhp, setSubAmountPhp] = useState('');
  const [subChannelRef, setSubChannelRef] = useState('');
  const [subPaidAtLocal, setSubPaidAtLocal] = useState(() =>
    utcInstantToLocalDateTimeInput(nowUtcInstant()),
  );
  const [subDirectCash, setSubDirectCash] = useState(false);
  const [subEvidence, setSubEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [subNotes, setSubNotes] = useState('');

  // Verify / Reject Payment form
  const [verAccountId, setVerAccountId] = useState('');
  const [verChannel, setVerChannel] = useState<PaymentChannel>('gcash');
  const [verAmountPhp, setVerAmountPhp] = useState('');
  const [verChannelRef, setVerChannelRef] = useState('');
  const [verReceivedLocal, setVerReceivedLocal] = useState(() =>
    utcInstantToLocalDateTimeInput(nowUtcInstant()),
  );
  const [verSelfCash, setVerSelfCash] = useState(false);
  const [verEvidence, setVerEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [verNotes, setVerNotes] = useState('');
  const [rejectReason, setRejectReason] = useState('');

  // PAY-06 Multi-Line Credit Allocation form
  const [allocRows, setAllocRows] = useState<
    Array<{ so_line_id: string; purpose: PaymentAllocationPurpose; amount_php: string; notes: string }>
  >([]);

  // Backorder Cost Gate & Exceedance form
  const [costLineId, setCostLineId] = useState('');
  const [costAmountPhp, setCostAmountPhp] = useState('');
  const [costQuoteRef, setCostQuoteRef] = useState('');
  const [costNotes, setCostNotes] = useState('');
  const [excLineId, setExcLineId] = useState('');
  const [excDecision, setExcDecision] = useState<BackorderCostExceedanceDecision>(
    'revise_terms_require_fresh_buyer_acceptance',
  );
  const [excRevisedUnitPrice, setExcRevisedUnitPrice] = useState('');
  const [excReason, setExcReason] = useState('');

  const canReadOrders = isActionPermitted(chapterAccess, 'sales_orders.read');
  const canReadInvoices = isActionPermitted(chapterAccess, 'sales_invoices.read');
  const canReadPayments = isActionPermitted(chapterAccess, 'payments.read');
  const canReadPaymentAccounts = isActionPermitted(chapterAccess, 'payment_accounts.read');
  const canReadSummary = isActionPermitted(chapterAccess, 'payments.read');

  const issueSiBlock = actionBlockReason(chapterAccess, 'sales_invoices.manage');
  const adjSiBlock = actionBlockReason(chapterAccess, 'sales_invoices.adjust');
  const submitPayBlock = actionBlockReason(chapterAccess, 'payments.submit');
  const verifyPayBlock = actionBlockReason(chapterAccess, 'payments.verify');
  const rejectPayBlock = actionBlockReason(chapterAccess, 'payments.verify');
  const allocPayBlock = actionBlockReason(chapterAccess, 'payments.allocate');
  const costApproveBlock = actionBlockReason(chapterAccess, 'sales_orders.approve_backorder_cost');
  const costExceedBlock = actionBlockReason(chapterAccess, 'sales_orders.resolve_backorder_cost');

  const selectedSoIdRef = useRef(selectedSoId);
  const selectedSiIdRef = useRef(selectedSiId);
  const selectedPaymentIdRef = useRef(selectedPaymentId);
  const lastPrefilledPaymentIdRef = useRef<string>('');
  const subAccountIdRef = useRef(subAccountId);
  const costLineIdRef = useRef(costLineId);
  const excLineIdRef = useRef(excLineId);
  const allocRowsLenRef = useRef(allocRows.length);
  const activeChapterRef = useRef(chapterId);
  const loadAllGenRef = useRef(0);
  useEffect(() => {
    activeChapterRef.current = chapterId;
    loadAllGenRef.current += 1;
    lastPrefilledPaymentIdRef.current = '';
    setConflict(null);
    setDuplicateRefError(null);
    setOrders([]);
    setSelectedSoId('');
    setSelectedSo(null);
    setFinancialSummary(null);
    setInvoices([]);
    setSelectedSiId('');
    setSelectedSi(null);
    setSiHistory([]);
    setSiRelated([]);
    setPaymentAccounts([]);
    setPayments([]);
    setSelectedPaymentId('');
    setSelectedPayment(null);
    setPaymentHistory([]);
    setPaymentRelated([]);
  }, [chapterId]);
  useEffect(() => {
    selectedSoIdRef.current = selectedSoId;
    selectedSiIdRef.current = selectedSiId;
    selectedPaymentIdRef.current = selectedPaymentId;
    subAccountIdRef.current = subAccountId;
    costLineIdRef.current = costLineId;
    excLineIdRef.current = excLineId;
    allocRowsLenRef.current = allocRows.length;
  }, [
    allocRows.length,
    costLineId,
    excLineId,
    selectedPaymentId,
    selectedSiId,
    selectedSoId,
    subAccountId,
  ]);

  const loadSelectedPaymentDetail = useCallback(
    async (payId: string) => {
      if (!chapterId || !payId || !canReadPayments) {
        setSelectedPayment(null);
        setPaymentHistory([]);
        setPaymentRelated([]);
        return;
      }
      const [pRes, hRes, rRes] = await Promise.allSettled([
        readPayment(chapterId, payId),
        listPaymentHistory(chapterId, payId, { limit: 100 }),
        listPaymentRelatedRecords(chapterId, payId, { limit: 100 }),
      ]);
      if (pRes.status === 'fulfilled') {
        const p = pRes.value;
        setSelectedPayment(p);
        if (lastPrefilledPaymentIdRef.current !== p.id) {
          lastPrefilledPaymentIdRef.current = p.id;
          setVerAccountId(p.payment_account_snapshot.payment_account_id);
          setVerChannel(p.channel);
          setVerAmountPhp(p.amount_php);
          setVerChannelRef(p.channel_transaction_reference ?? '');
        }
      }
      if (hRes.status === 'fulfilled') setPaymentHistory(hRes.value.data);
      if (rRes.status === 'fulfilled') setPaymentRelated(rRes.value.data);
    },
    [canReadPayments, chapterId],
  );

  const loadSelectedSiDetail = useCallback(
    async (siId: string) => {
      if (!chapterId || !siId || !canReadInvoices) {
        setSelectedSi(null);
        setSiHistory([]);
        setSiRelated([]);
        return;
      }
      const [sRes, hRes, rRes] = await Promise.allSettled([
        readSalesInvoice(chapterId, siId),
        listSalesInvoiceHistory(chapterId, siId, { limit: 100 }),
        listSalesInvoiceRelatedRecords(chapterId, siId, { limit: 100 }),
      ]);
      if (sRes.status === 'fulfilled') {
        setSelectedSi(sRes.value);
      }
      if (hRes.status === 'fulfilled') setSiHistory(hRes.value.data);
      if (rRes.status === 'fulfilled') setSiRelated(rRes.value.data);
    },
    [canReadInvoices, chapterId],
  );

  const loadSoContext = useCallback(
    async (soId: string) => {
      if (!chapterId || !soId) {
        setSelectedSo(null);
        setFinancialSummary(null);
        setInvoices([]);
        setSelectedSiId('');
        setSelectedSi(null);
        setSiHistory([]);
        setSiRelated([]);
        setPayments([]);
        setSelectedPaymentId('');
        setSelectedPayment(null);
        setPaymentHistory([]);
        setPaymentRelated([]);
        return;
      }
      const [soRes, sumRes, invRes, payRes] = await Promise.allSettled([
        canReadOrders ? readSalesOrder(chapterId, soId) : Promise.reject(new Error('skipped')),
        canReadSummary
          ? readSalesOrderFinancialSummary(chapterId, soId)
          : Promise.reject(new Error('skipped')),
        canReadInvoices ? listAllSalesInvoices(chapterId, { so_id: soId }) : Promise.resolve([]),
        canReadPayments ? listAllPayments(chapterId, { so_id: soId }) : Promise.resolve([]),
      ]);
      if (soRes.status === 'fulfilled') {
        const so = soRes.value;
        setSelectedSo(so);
        const pendingCostLine = so.lines.find((l) => l.demand_state === 'backorder_pending_cost');
        if (pendingCostLine && !costLineIdRef.current) setCostLineId(pendingCostLine.id);
        const exceedLine = so.lines.find(
          (l) => l.demand_state === 'backorder_cost_review_required',
        );
        if (exceedLine && !excLineIdRef.current) setExcLineId(exceedLine.id);
        if (allocRowsLenRef.current === 0 && so.lines.length > 0) {
          setAllocRows([
            {
              so_line_id: so.lines[0].id,
              purpose: 'release_coverage',
              amount_php: '0.00',
              notes: '',
            },
          ]);
        }
      }
      if (sumRes.status === 'fulfilled') {
        setFinancialSummary(sumRes.value);
      } else {
        setFinancialSummary(null);
      }
      if (invRes.status === 'fulfilled') {
        setInvoices(invRes.value);
        if (invRes.value.length > 0) {
          const targetSi =
            invRes.value.find((s) => s.id === selectedSiIdRef.current)?.id ?? invRes.value[0].id;
          setSelectedSiId(targetSi);
          await loadSelectedSiDetail(targetSi);
        } else {
          setSelectedSiId('');
          await loadSelectedSiDetail('');
        }
      }
      if (payRes.status === 'fulfilled') {
        setPayments(payRes.value);
        if (payRes.value.length > 0) {
          const targetPay =
            payRes.value.find((p) => p.id === selectedPaymentIdRef.current)?.id ??
            payRes.value[0].id;
          setSelectedPaymentId(targetPay);
          await loadSelectedPaymentDetail(targetPay);
        } else {
          setSelectedPaymentId('');
          await loadSelectedPaymentDetail('');
        }
      }
    },
    [
      canReadInvoices,
      canReadOrders,
      canReadPayments,
      canReadSummary,
      chapterId,
      loadSelectedPaymentDetail,
      loadSelectedSiDetail,
    ],
  );

  const loadAll = useCallback(async () => {
    if (!chapterId) return;
    const targetChapter = chapterId;
    const gen = ++loadAllGenRef.current;
    const guard = () => activeChapterRef.current === targetChapter && loadAllGenRef.current === gen;
    setError(null);
    const [soListRes, acctRes] = await Promise.allSettled([
      canReadOrders ? listAllSalesOrders(targetChapter, undefined, guard) : Promise.resolve([]),
      canReadPaymentAccounts
        ? listAllPaymentAccountCandidates(targetChapter, undefined, guard)
        : Promise.resolve([]),
    ]);
    if (!guard()) return;
    if (soListRes.status === 'fulfilled') {
      setOrders(soListRes.value);
      const currentSelectedSoId = selectedSoIdRef.current;
      const targetSo =
        (currentSelectedSoId && soListRes.value.some((o) => o.id === currentSelectedSoId)
          ? currentSelectedSoId
          : initialSoId && soListRes.value.some((o) => o.id === initialSoId)
            ? initialSoId
            : soListRes.value[0]?.id) || '';
      if (targetSo) {
        setSelectedSoId(targetSo);
        await loadSoContext(targetSo);
      } else {
        setSelectedSoId('');
        await loadSoContext('');
      }
    }
    if (acctRes.status === 'fulfilled') {
      setPaymentAccounts(acctRes.value);
      if (!subAccountIdRef.current && acctRes.value.length > 0) {
        setSubAccountId(acctRes.value[0].payment_account_id);
        setSubChannel(acctRes.value[0].channel);
      }
    } else {
      setPaymentAccounts([]);
      const acctConflict = extractStage3Conflict(acctRes.reason);
      if (acctConflict) {
        setConflict(acctConflict);
      }
    }
  }, [
    canReadOrders,
    canReadPaymentAccounts,
    chapterId,
    initialSoId,
    loadSoContext,
  ]);

  useEffect(() => {
    void loadAll();
  }, [loadAll, refreshSignal, domainSignal]);

  const soPickerOptions: Array<SearchablePickerOption<SalesOrder>> = useMemo(
    () =>
      orders
        .filter((o) => {
          const q = searchQuery.trim().toLowerCase();
          if (!q) return true;
          return `${o.so_reference ?? ''} ${o.buyer_snapshot.display_name} ${o.status}`
            .toLowerCase()
            .includes(q);
        })
        .map((o) => ({
          id: o.id,
          primaryLabel: `${o.so_reference ?? o.id.slice(0, 8)} — ${o.buyer_snapshot.display_name}`,
          secondaryLabel: `${o.status.replaceAll('_', ' ')} · ${o.net_total_php ? `₱${o.net_total_php}` : 'Unpriced'} · ${o.lines.length} line(s)`,
          badge: o.status.replaceAll('_', ' '),
          badgeTone: o.status === 'approved' ? 'ready' : 'neutral',
          searchText: `${o.so_reference ?? ''} ${o.buyer_snapshot.display_name} ${o.id}`,
          meta: o,
        })),
    [orders, searchQuery],
  );

  const accountOptions: Array<SearchablePickerOption<PaymentAccountCandidate>> = useMemo(
    () =>
      paymentAccounts.map((a) => ({
        id: a.payment_account_id,
        primaryLabel: `${a.account_code} — ${a.label}`,
        secondaryLabel: `${a.channel.toUpperCase()} · ${a.treasury_or_account_holder}${a.masked_account_number ? ` · ${a.masked_account_number}` : ''}`,
        badge: a.channel,
        badgeTone: 'ready',
        searchText: `${a.account_code} ${a.label} ${a.treasury_or_account_holder} ${a.payment_account_id}`,
        meta: a,
      })),
    [paymentAccounts],
  );

  const splitSummary = useMemo(() => {
    if (!selectedPayment) return null;
    return computePaymentAllocationSplit(
      selectedPayment.unallocated_credit_php,
      allocRows.filter((r) => parseDecimalScaled(r.amount_php, 2) !== 0n),
    );
  }, [allocRows, selectedPayment]);

  async function handleIssueSi() {
    if (!selectedSo) return;
    setBusy(true);
    setError(null);
    setConflict(null);
    setDuplicateRefError(null);
    setStatusMessage(null);
    try {
      const res = await issueSalesInvoice(chapterId, selectedSo.id, {
        expected_so_version: selectedSo.version,
        expected_so_material_version: selectedSo.material_version,
        notes: toNullableTrimmed(issueSiNotes),
      });
      setPendingActionKey(res.actionKey);
      setLastOpHint({ operationName: 'issueSalesInvoice', actionKey: res.actionKey });
      setReplayed(res.replayed);
      setStatusMessage(`Sales Invoice ${res.data.si_reference} issued.`);
      setIssueSiNotes('');
      setSelectedSiId(res.data.id);
      await loadSoContext(selectedSo.id);
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handleRecordSiAdjustment() {
    if (!selectedSi || !toNullableTrimmed(adjReason)) {
      setError(new Error('Provide an adjustment reason.'));
      return;
    }
    let linePayloads: Array<{
      si_line_id: string;
      quantity_reduced: string;
      adjustment_amount_php: string;
    }>;
    try {
      linePayloads = selectedSi.lines
        .map((line) => {
          const vals = adjLines[line.id];
          if (!vals || (!vals.quantity_reduced.trim() && !vals.adjustment_amount_php.trim())) {
            return null;
          }
          const qtyScaled = parseDecimalScaled(vals.quantity_reduced.trim(), line.quantity_scale);
          if (qtyScaled === null || qtyScaled <= 0n) {
            throw new Error(
              `Line ${line.line_number} reduced quantity must be positive at scale ${line.quantity_scale}.`,
            );
          }
          return {
            si_line_id: line.id,
            quantity_reduced: vals.quantity_reduced.trim(),
            adjustment_amount_php: normalizeNegativeAdjustmentPhp(vals.adjustment_amount_php),
          };
        })
        .filter((x): x is NonNullable<typeof x> => x !== null);
    } catch (adjErr) {
      setError(adjErr);
      return;
    }

    if (linePayloads.length === 0) {
      setError(new Error('Specify reduced quantity and PHP adjustment on at least one SI line.'));
      return;
    }
    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const res = await recordSalesInvoiceAdjustment(chapterId, selectedSi.id, {
        expected_version: selectedSi.version,
        expected_material_version: selectedSi.material_version,
        kind: adjKind,
        reason: adjReason.trim(),
        lines: linePayloads,
      });
      setPendingActionKey(res.actionKey);
      setLastOpHint({ operationName: 'recordSalesInvoiceAdjustment', actionKey: res.actionKey });
      setReplayed(res.replayed);
      setStatusMessage(`Immutable SI adjustment #${res.data.adjustments.length} recorded.`);
      setAdjReason('');
      setAdjLines({});
      await loadSoContext(selectedSoId);
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handleSubmitPayment(e: React.FormEvent) {
    e.preventDefault();
    if (!selectedSo) return;
    if (!subAccountId) {
      setError(new Error('Select an approved chapter payment account before submitting payment proof.'));
      return;
    }
    setDuplicateRefError(null);
    const valErr = validatePaymentSubmissionInput({
      channel: subChannel,
      amountPhp: subAmountPhp,
      channelTransactionReference: subChannelRef,
      directFinanceCashCollection: subDirectCash,
      evidenceId: subEvidence?.evidence_id ?? null,
    });
    if (valErr) {
      setError(new Error(valErr));
      return;
    }
    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const res = await recordPaymentSubmission(chapterId, {
        so_id: selectedSo.id,
        payment_account_id: subAccountId,
        channel: subChannel,
        amount_php: subAmountPhp.trim(),
        channel_transaction_reference: toNullableTrimmed(subChannelRef),
        buyer_paid_at: localDateTimeToUtcInstant(subPaidAtLocal),
        direct_finance_cash_collection: subDirectCash,
        evidence_id: subEvidence?.evidence_id ?? null,
        evidence_version_id: subEvidence?.version_id ?? null,
        evidence_sha256: subEvidence?.attachments[0]?.sha256 ?? null,
        notes: toNullableTrimmed(subNotes),
      });
      setPendingActionKey(res.actionKey);
      setLastOpHint({ operationName: 'recordPaymentSubmission', actionKey: res.actionKey });
      setReplayed(res.replayed);
      setStatusMessage(
        `Payment submission ${res.data.id.slice(0, 8)} recorded (pending verification — not release authority yet).`,
      );
      setSubAmountPhp('');
      setSubChannelRef('');
      setSubNotes('');
      setSelectedPaymentId(res.data.id);
      await loadSoContext(selectedSo.id);
    } catch (err) {
      const dup = extractDuplicateReferenceConflict(err);
      if (dup.isDuplicate) {
        // Strictly preserve all user form inputs while spotlighting payment_account_id & channel_transaction_reference!
        setDuplicateRefError(dup.message);
      }
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handleVerifyPayment(e: React.FormEvent) {
    e.preventDefault();
    if (!selectedPayment) return;
    setDuplicateRefError(null);
    const amt = parseDecimalScaled(verAmountPhp, 2);
    if (amt === null || amt <= 0n) {
      setError(new Error('Verified PHP amount must be positive.'));
      return;
    }
    if (verChannel === 'gcash' && !toNullableTrimmed(verChannelRef)) {
      setError(new Error('GCash verification requires channel transaction reference.'));
      return;
    }
    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const res = await verifyPaymentAndIssueOr(chapterId, selectedPayment.id, {
        expected_version: selectedPayment.version,
        expected_material_version: selectedPayment.material_version,
        payment_account_id: verAccountId,
        channel: verChannel,
        verified_amount_php: verAmountPhp.trim(),
        channel_transaction_reference: toNullableTrimmed(verChannelRef),
        actual_received_at: localDateTimeToUtcInstant(verReceivedLocal),
        direct_finance_cash_self_verification: verSelfCash,
        evidence_id: verEvidence?.evidence_id ?? null,
        evidence_version_id: verEvidence?.version_id ?? null,
        evidence_sha256: verEvidence?.attachments[0]?.sha256 ?? null,
        verification_notes: toNullableTrimmed(verNotes),
      });
      setPendingActionKey(res.actionKey);
      setLastOpHint({ operationName: 'verifyPaymentAndIssueOr', actionKey: res.actionKey });
      setReplayed(res.replayed);
      setStatusMessage(
        `Official Receipt ${res.data.or_reference ?? 'OR'} verified and issued (${res.data.unallocated_credit_php} PHP ready to allocate).`,
      );
      await loadSoContext(selectedSoId);
      await loadSelectedPaymentDetail(res.data.id);
    } catch (err) {
      const dup = extractDuplicateReferenceConflict(err);
      if (dup.isDuplicate) {
        setDuplicateRefError(dup.message);
      }
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handleAllocateCredit() {
    if (!selectedPayment || !selectedSo) return;
    const validRows = allocRows.filter((r) => {
      const p = parseDecimalScaled(r.amount_php, 2);
      return p !== null && p > 0n;
    });
    const split = computePaymentAllocationSplit(
      selectedPayment.unallocated_credit_php,
      validRows,
    );
    if (!split.valid) {
      setError(new Error(split.error ?? 'Invalid credit allocation split.'));
      return;
    }
    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const res = await allocatePaymentCredit(chapterId, selectedPayment.id, {
        expected_version: selectedPayment.version,
        expected_material_version: selectedPayment.material_version,
        so_id: selectedSo.id,
        allocations: validRows.map((r) => ({
          so_line_id: r.so_line_id,
          purpose: r.purpose,
          amount_php: r.amount_php.trim(),
          notes: toNullableTrimmed(r.notes),
        })),
      });
      setPendingActionKey(res.actionKey);
      setLastOpHint({ operationName: 'allocatePaymentCredit', actionKey: res.actionKey });
      setReplayed(res.replayed);
      setStatusMessage(
        `Allocated ₱${split.plannedTotalPhp} on ${res.data.or_reference ?? 'OR'}. Remaining unallocated: ₱${res.data.unallocated_credit_php}.`,
      );
      await loadSoContext(selectedSo.id);
      await loadSelectedPaymentDetail(res.data.id);
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handleApproveBackorderCost() {
    if (!selectedSo || !costLineId) return;
    if (!toNullableTrimmed(costNotes)) {
      setError(new Error('Provide procurement cost basis notes.'));
      return;
    }
    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const res = await approveBackorderProcurementCost(chapterId, selectedSo.id, {
        expected_version: selectedSo.version,
        expected_material_version: selectedSo.material_version,
        so_line_id: costLineId,
        estimated_procurement_cost_php: costAmountPhp.trim(),
        cost_basis_notes: costNotes.trim(),
        supplier_quote_reference: toNullableTrimmed(costQuoteRef),
      });
      setPendingActionKey(res.actionKey);
      setLastOpHint({
        operationName: 'approveBackorderProcurementCost',
        actionKey: res.actionKey,
      });
      setReplayed(res.replayed);
      setStatusMessage(
        res.data.cost_exceeds_agreed_selling_amount
          ? 'Estimated cost exceeds the agreed selling price — escalated for Chapter Head review before taking deposits.'
          : 'Estimated cost approved. Buyer deposits and funding deadlines are now open.',
      );
      setCostNotes('');
      await loadSoContext(selectedSo.id);
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handleResolveCostExceedance() {
    if (!selectedSo || !excLineId) return;
    const targetLine = selectedSo.lines.find((l) => l.id === excLineId) ?? null;
    const payload =
      excDecision === 'cancel_backorder_line'
        ? {
            expected_version: selectedSo.version,
            expected_material_version: selectedSo.material_version,
            so_line_id: excLineId,
            decision: excDecision,
            revised_unit_price_php: null,
            revised_price_policy_id: null,
            revised_price_policy_version: null,
            reason: excReason.trim(),
          }
        : {
            expected_version: selectedSo.version,
            expected_material_version: selectedSo.material_version,
            so_line_id: excLineId,
            decision: excDecision,
            revised_unit_price_php: excRevisedUnitPrice.trim(),
            revised_price_policy_id: targetLine?.price_policy_id ?? null,
            revised_price_policy_version: targetLine?.price_policy_version ?? null,
            reason: excReason.trim(),
          };
    const vErr = validateCostExceedanceResolutionInput(payload);
    if (vErr) {
      setError(new Error(vErr));
      return;
    }
    setBusy(true);
    setError(null);
    setConflict(null);
    setStatusMessage(null);
    try {
      const res = await resolveBackorderCostExceedance(chapterId, selectedSo.id, payload);
      setPendingActionKey(res.actionKey);
      setLastOpHint({
        operationName: 'resolveBackorderCostExceedance',
        actionKey: res.actionKey,
      });
      setReplayed(res.replayed);
      setStatusMessage(
        excDecision === 'cancel_backorder_line'
          ? 'Exceeding backorder line canceled cleanly.'
          : 'Revised terms saved — fresh buyer acceptance is required before deposit collection.',
      );
      setExcReason('');
      await loadSoContext(selectedSo.id);
    } catch (err) {
      const c = extractStage3Conflict(err);
      if (c) setConflict(c);
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  const accessSetupConflict = useMemo(
    () =>
      buildAccessSetupConflict(
        chapterAccess,
        [
          'payment_accounts.read',
          'payments.submit',
          'payments.verify',
          'sales_invoices.manage',
          'sales_orders.approve_backorder_cost',
        ],
        'Required sales finance policies are missing or not active for this chapter.',
      ),
    [chapterAccess],
  );

  return (
    <main className="p03-workspace-shell">
      <div className="p03-workspace-inner">
        <WorkspaceHeaderCard
          headingId="s3-fin-heading"
          title="Invoices, Payments & Deadlines"
          searchId="s3-fin-top-search"
          searchValue={searchQuery}
          onSearchChange={setSearchQuery}
          searchPlaceholder="Filter sales orders by reference, buyer name, or status..."
          onRefresh={() => void loadAll()}
          refreshDisabled={busy}
          tabs={[
            { id: 'payments', label: `Payments & Receipts (${payments.length})` },
            { id: 'invoices', label: `Sales Invoices (${invoices.length})` },
            { id: 'cost_review', label: 'Backorder Cost Review' },
          ]}
          activeTab={viewTab}
          onSelectTab={setViewTab}
          tabsAriaLabel="Sales finance sections"
          onBack={onBackToDashboard}
        />

        <OperationBanner
          error={error}
          statusMessage={statusMessage}
          replayed={replayed}
          pendingActionKey={pendingActionKey}
        />

        <Stage3ConflictAlert
          conflict={conflict ?? accessSetupConflict}
          onReloadLatest={() => {
            setConflict(null);
            void loadAll();
          }}
        />

        <section className="p03-card surface-card form-stack">
          <div className="p03-card-header-row">
            <div style={{ flex: 1, maxWidth: '520px' }}>
              <SearchableRecordPicker<SalesOrder>
                id="s3-fin-so-picker"
                label="Active Sales Order"
                valueId={selectedSoId}
                options={soPickerOptions}
                onSelect={(opt) => {
                  const nextId = opt ? opt.id : '';
                  setSelectedSoId(nextId);
                  void loadSoContext(nextId);
                }}
                placeholder="Pick sales order..."
                emptyMessage="No sales orders available in this chapter."
              />
            </div>
            {selectedSo &&
              onNavigateTab &&
              (canEnterWorkflowTab(chapterAccess, 'sales_buyers_orders', chapterId) === 'allowed' ||
                canEnterWorkflowTab(chapterAccess, 'sales_customer_releases', chapterId) === 'allowed') && (
                <div className="s2-btn-row">
                  {canEnterWorkflowTab(chapterAccess, 'sales_buyers_orders', chapterId) === 'allowed' && (
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      onClick={() => onNavigateTab('sales_buyers_orders', { soId: selectedSo.id })}
                    >
                      ← Order Details
                    </button>
                  )}
                  {canEnterWorkflowTab(chapterAccess, 'sales_customer_releases', chapterId) === 'allowed' && (
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      onClick={() => onNavigateTab('sales_customer_releases', { soId: selectedSo.id })}
                    >
                      Customer Releases →
                    </button>
                  )}
                </div>
              )}
          </div>

          {financialSummary && (
            <div className="s3-metric-strip">
              <div className="s2-stat-chip">
                <span>Net Invoice Due</span>
                <strong>₱{financialSummary.net_invoice_due_php}</strong>
              </div>
              <div className="s2-stat-chip">
                <span>Pending Verification</span>
                <strong>₱{financialSummary.pending_unverified_amount_php}</strong>
              </div>
              <div className="s2-stat-chip">
                <span>Verified Receipts</span>
                <strong>₱{financialSummary.total_verified_received_php}</strong>
              </div>
              <div className="s2-stat-chip">
                <span>Unallocated Credit</span>
                <strong>₱{financialSummary.total_unallocated_credit_php}</strong>
              </div>
              <div className="s2-stat-chip">
                <span>Ready for Release</span>
                <strong>₱{financialSummary.total_release_coverage_available_php}</strong>
              </div>
              <div className="s2-stat-chip">
                <span>Remaining Due</span>
                <strong>₱{financialSummary.remaining_balance_due_php}</strong>
              </div>
            </div>
          )}
        </section>

        {selectedSo && (
          <>
            <ObligationsPanel
              obligations={selectedSo.financial_resolution_obligations}
              blocksClosure={selectedSo.blocks_so_closure}
            />
            <TwoClocksPanel order={selectedSo} />
          </>
        )}

        {/* Tab: Sales Invoices & Adjustments */}
        {selectedSo && viewTab === 'invoices' && (
          <section className="p03-card surface-card form-stack">
            <div className="p03-card-header-row">
              <div>
                <h2 className="p03-section-title">Sales Invoice &amp; Billing Adjustments</h2>
                <p className="form-card-subtitle">
                  Invoices record the amount due — payments and release approvals are verified separately.
                </p>
              </div>
              <div className="s2-btn-row">
                <input
                  className="form-control"
                  style={{ minWidth: '220px' }}
                  placeholder="Invoice notes (optional)"
                  value={issueSiNotes}
                  onChange={(e) => setIssueSiNotes(e.target.value)}
                />
                <button
                  type="button"
                  className="btn-batcave-primary p02-compact-btn"
                  disabled={busy || Boolean(issueSiBlock) || invoices.length > 0}
                  title={issueSiBlock ?? undefined}
                  onClick={() => void handleIssueSi()}
                >
                  Issue Sales Invoice
                </button>
              </div>
            </div>

            {selectedSi ? (
              <div className="s2-split-grid">
                <div className="s2-panel">
                  <h3 className="s2-panel-title">
                    {selectedSi.si_reference} ({selectedSi.status.replaceAll('_', ' ')})
                  </h3>
                  <p className="s2-panel-sub">
                    Original: ₱{selectedSi.original_invoice_total_php} · Adjustments: ₱
                    {selectedSi.adjustments_total_php} · Net Due: ₱{selectedSi.net_invoice_due_php}
                  </p>
                  <div className="s2-table-wrap">
                    <table className="s2-table">
                      <thead>
                        <tr>
                          <th>Line</th>
                          <th>Available / Backorder</th>
                          <th>Unit Price</th>
                          <th>Line Total</th>
                        </tr>
                      </thead>
                      <tbody>
                        {selectedSi.lines.map((l) => (
                          <tr key={l.id}>
                            <td>Line {l.line_number}</td>
                            <td>
                              {l.available_quantity} ready · {l.backordered_quantity} backordered
                            </td>
                            <td>₱{l.effective_unit_price_php}</td>
                            <td>₱{l.line_net_php}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </div>

                <div className="s2-panel form-stack">
                  <h3 className="s2-panel-title">Record Invoice Adjustment</h3>
                <div className="s2-grid-2">
                  <select
                    className="form-control"
                    value={adjKind}
                    onChange={(e) => setAdjKind(e.target.value as SalesInvoiceAdjustmentKind)}
                  >
                    <option value="partial_cancellation">Partial Cancellation</option>
                    <option value="full_cancellation">Full Cancellation</option>
                    <option value="unfunded_backorder_lapse">Unfunded Backorder Lapse</option>
                  </select>
                  <input
                    className="form-control"
                    placeholder="Adjustment reason *"
                    value={adjReason}
                    onChange={(e) => setAdjReason(e.target.value)}
                  />
                </div>
                {selectedSi.lines.map((line) => (
                  <div key={line.id} className="s2-grid-2">
                    <input
                      className="form-control"
                      placeholder={`L${line.line_number} qty reduced`}
                      value={adjLines[line.id]?.quantity_reduced ?? ''}
                      onChange={(e) =>
                        setAdjLines((prev) => ({
                          ...prev,
                          [line.id]: {
                            quantity_reduced: e.target.value,
                            adjustment_amount_php: prev[line.id]?.adjustment_amount_php ?? '',
                          },
                        }))
                      }
                    />
                    <input
                      className="form-control"
                      placeholder={`L${line.line_number} adj amount PHP`}
                      value={adjLines[line.id]?.adjustment_amount_php ?? ''}
                      onChange={(e) =>
                        setAdjLines((prev) => ({
                          ...prev,
                          [line.id]: {
                            quantity_reduced: prev[line.id]?.quantity_reduced ?? '',
                            adjustment_amount_php: e.target.value,
                          },
                        }))
                      }
                    />
                  </div>
                ))}
                <button
                  type="button"
                  className="btn-batcave-primary p02-compact-btn"
                  disabled={busy || Boolean(adjSiBlock)}
                  title={adjSiBlock ?? undefined}
                  onClick={() => void handleRecordSiAdjustment()}
                >
                  Save Invoice Adjustment
                </button>
              </div>
            </div>
          ) : (
            <div className="s2-muted-sm">No Sales Invoice has been issued for this order yet.</div>
          )}

          {selectedSi && (
            <Stage2AuditPanels
              recordId={selectedSi.id}
              title={selectedSi.si_reference}
              recordVersion={selectedSi.version}
              history={siHistory.map((h) => ({
                id: h.id,
                version: h.version,
                materialVersion: h.material_version,
                action: h.action,
                fromStatus: h.from_status,
                toStatus: h.to_status,
                actorName: h.actor.display_name,
                occurredAt: h.occurred_at,
                reason: h.reason,
                metaNote: h.si_reference,
              }))}
              related={siRelated.map((r) => ({
                kind: r.kind,
                id: r.id,
                reference: r.reference,
                state: r.state,
                materialVersion: r.material_version,
              }))}
              onLoadPrintHtml={() => printSalesInvoice(chapterId, selectedSi.id)}
              recoveryOperations={[
                { value: 'issueSalesInvoice', label: 'Issue Sales Invoice' },
                { value: 'recordSalesInvoiceAdjustment', label: 'Record Invoice Adjustment' },
              ]}
              onLookupByActionKey={(op, key) =>
                findFinanceOperationByKey(chapterId, op as FinanceOperationName, key)
              }
              onLookupByOperationId={(opId) => readFinanceOperation(chapterId, opId)}
              recentOperationHint={lastOpHint}
            />
          )}
        </section>
      )}

      {/* Tab: Payments, Proof & Official Receipt Verification */}
      {selectedSo && viewTab === 'payments' && (
        <section className="p03-card surface-card form-stack">
          <h2 className="p03-section-title">Payments, Proof &amp; Official Receipt Verification</h2>

          {duplicateRefError && (
            <div className="s2-inline-alert is-danger" role="alert">
              <strong>Duplicate Payment Reference:</strong> {duplicateRefError} Your entered amount,
              account, proof scan, and notes are kept intact — correct the Payment Account
              or Transaction Reference and try again.
            </div>
          )}

          <div className="s2-split-grid">
            <form className="s2-panel form-stack" onSubmit={(e) => void handleSubmitPayment(e)}>
              <h3 className="s2-panel-title">Record Payment Submission</h3>
              <div className={duplicateRefError ? 's3-field-highlight' : ''}>
                <SearchableRecordPicker<PaymentAccountCandidate>
                  id="s3-pay-sub-acct"
                  label="Approved Chapter Payment Account *"
                  valueId={subAccountId}
                  options={accountOptions}
                  onSelect={(opt) => {
                    if (opt) {
                      setSubAccountId(opt.id);
                      setSubChannel(opt.meta.channel);
                      if (opt.meta.channel === 'gcash') setSubDirectCash(false);
                    } else {
                      setSubAccountId('');
                    }
                    setDuplicateRefError(null);
                  }}
                  placeholder="Pick cash treasury or GCash account..."
                  emptyMessage="No active payment accounts configured in Chapter Setup."
                />
              </div>
              <div className="s2-grid-2">
                <div className="form-group">
                  <label className="form-label" htmlFor="s3-sub-amt">
                    Amount Paid (PHP) *
                  </label>
                  <input
                    id="s3-sub-amt"
                    className="form-control"
                    value={subAmountPhp}
                    onChange={(e) => setSubAmountPhp(e.target.value)}
                    placeholder="e.g. 500.00"
                  />
                </div>
                <div className={`form-group ${duplicateRefError ? 's3-field-highlight' : ''}`}>
                  <label className="form-label" htmlFor="s3-sub-ref">
                    {subChannel === 'gcash' ? 'GCash Reference *' : 'Reference (optional)'}
                  </label>
                  <input
                    id="s3-sub-ref"
                    className="form-control"
                    value={subChannelRef}
                    onChange={(e) => {
                      setSubChannelRef(e.target.value);
                      setDuplicateRefError(null);
                    }}
                    placeholder={subChannel === 'gcash' ? 'GCash TXN reference' : 'Optional cash slip ref'}
                  />
                </div>
              </div>
              <div className="s2-grid-2">
                <input
                  type="datetime-local"
                  className="form-control"
                  value={subPaidAtLocal}
                  onChange={(e) => setSubPaidAtLocal(e.target.value)}
                />
                {subChannel === 'cash' && (
                  <label className="s2-check-item">
                    <input
                      type="checkbox"
                      checked={subDirectCash}
                      onChange={(e) => setSubDirectCash(e.target.checked)}
                    />
                    <span>Direct Finance cash collection</span>
                  </label>
                )}
              </div>
              <Stage2EvidenceUploader
                chapterId={chapterId}
                purpose="payment_submission_proof"
                recordId={selectedSo.id}
                recordLabel={selectedSo.so_reference ?? selectedSo.id}
                selectedBinding={subEvidence}
                onSelectBinding={setSubEvidence}
                reloadToken={evidenceSignal}
                fetchCandidates={
                  selectedSo.status === 'approved' ||
                  selectedSo.status === 'partially_fulfilled' ||
                  selectedSo.status === 'fulfilled'
                }
              />
              <input
                className="form-control"
                placeholder="Submission notes"
                value={subNotes}
                onChange={(e) => setSubNotes(e.target.value)}
              />
              <button
                type="submit"
                className="btn-batcave-primary"
                disabled={busy || Boolean(submitPayBlock)}
                title={submitPayBlock ?? undefined}
              >
                Submit Payment Proof
              </button>
            </form>

            <div className="s2-panel form-stack">
              <h3 className="s2-panel-title">Payments on This Order ({payments.length})</h3>
              <div className="s2-table-wrap">
                <table className="s2-table">
                  <thead>
                    <tr>
                      <th>Channel / Receipt</th>
                      <th>Amount</th>
                      <th>Status</th>
                      <th>Unallocated</th>
                      <th />
                    </tr>
                  </thead>
                  <tbody>
                    {payments.map((p) => (
                      <tr
                        key={p.id}
                        className={selectedPaymentId === p.id ? 'is-selected' : undefined}
                      >
                        <td>
                          <strong>{p.or_reference ?? `Pending (${p.channel})`}</strong>
                          {p.channel_transaction_reference && (
                            <div className="s2-muted-sm">{p.channel_transaction_reference}</div>
                          )}
                        </td>
                        <td>₱{p.amount_php}</td>
                        <td>
                          <span className="s2-badge is-neutral">{p.status}</span>
                        </td>
                        <td>₱{p.unallocated_credit_php}</td>
                        <td>
                          <button
                            type="button"
                            className="btn-batcave-secondary p02-compact-btn"
                            onClick={() => {
                              setSelectedPaymentId(p.id);
                              void loadSelectedPaymentDetail(p.id);
                            }}
                          >
                            Select
                          </button>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>

              {selectedPayment && selectedPayment.status === 'pending_verification' && (
                <form className="form-stack" onSubmit={(e) => void handleVerifyPayment(e)}>
                  <h4 className="s2-panel-title">Verify &amp; Issue Official Receipt</h4>
                  <SearchableRecordPicker<PaymentAccountCandidate>
                    id="s3-pay-ver-acct"
                    label="Verified Receiving Account *"
                    valueId={verAccountId}
                    options={accountOptions}
                    onSelect={(opt) => {
                      if (opt) {
                        setVerAccountId(opt.id);
                        setVerChannel(opt.meta.channel);
                        if (opt.meta.channel === 'gcash') setVerSelfCash(false);
                      }
                      setDuplicateRefError(null);
                    }}
                    placeholder="Pick verified account..."
                    emptyMessage="No active payment accounts."
                  />
                  <div className="s2-grid-2">
                    <input
                      className="form-control"
                      aria-label="Verified amount PHP"
                      value={verAmountPhp}
                      onChange={(e) => setVerAmountPhp(e.target.value)}
                    />
                    <input
                      className="form-control"
                      aria-label="Verified channel ref"
                      value={verChannelRef}
                      onChange={(e) => setVerChannelRef(e.target.value)}
                      placeholder="Verified TXN ref"
                    />
                  </div>
                  <div className="s2-grid-2">
                    <input
                      type="datetime-local"
                      className="form-control"
                      value={verReceivedLocal}
                      onChange={(e) => setVerReceivedLocal(e.target.value)}
                    />
                    {verChannel === 'cash' && (
                      <label className="s2-check-item">
                        <input
                          type="checkbox"
                          checked={verSelfCash}
                          onChange={(e) => setVerSelfCash(e.target.checked)}
                        />
                        <span>Cash self-verification (independent reconciliation flagged)</span>
                      </label>
                    )}
                  </div>
                  <Stage2EvidenceUploader
                    chapterId={chapterId}
                    purpose="payment_verification_proof"
                    recordId={selectedPayment.id}
                    recordLabel={selectedPayment.id}
                    selectedBinding={verEvidence}
                    onSelectBinding={setVerEvidence}
                    reloadToken={evidenceSignal}
                    fetchCandidates={selectedPayment.status === 'pending_verification'}
                  />
                  <input
                    className="form-control"
                    placeholder="Verification notes"
                    value={verNotes}
                    onChange={(e) => setVerNotes(e.target.value)}
                  />
                  <div className="s2-btn-row">
                    <button
                      type="submit"
                      className="btn-batcave-primary p02-compact-btn"
                      disabled={busy || Boolean(verifyPayBlock)}
                      title={verifyPayBlock ?? undefined}
                    >
                      Verify &amp; Issue Official Receipt
                    </button>
                  </div>
                  <div className="s2-grid-2">
                    <input
                      className="form-control"
                      placeholder="Rejection reason if mismatched..."
                      value={rejectReason}
                      onChange={(e) => setRejectReason(e.target.value)}
                    />
                    <button
                      type="button"
                      className="btn-batcave-danger p02-compact-btn"
                      disabled={busy || Boolean(rejectPayBlock) || !toNullableTrimmed(rejectReason)}
                      title={rejectPayBlock ?? undefined}
                      onClick={() => {
                        if (!toNullableTrimmed(rejectReason)) return;
                        void rejectPaymentSubmission(chapterId, selectedPayment.id, {
                          expected_version: selectedPayment.version,
                          expected_material_version: selectedPayment.material_version,
                          reason: rejectReason.trim(),
                        })
                          .then((res) => {
                            setPendingActionKey(res.actionKey);
                            setStatusMessage('Payment submission rejected.');
                            return loadSoContext(selectedSoId);
                          })
                          .catch((err) => setError(err));
                      }}
                    >
                      Reject Payment
                    </button>
                  </div>
                </form>
              )}

              {selectedPayment && selectedPayment.status === 'verified' && (
                <div className="form-stack">
                  <h4 className="s2-panel-title">
                    Allocate Verified Receipt Credit ({selectedPayment.or_reference}) — Unallocated ₱
                    {selectedPayment.unallocated_credit_php}
                  </h4>
                  {allocRows.map((row, idx) => (
                    <div key={`${row.so_line_id}-${idx}`} className="s2-grid-3">
                      <select
                        className="form-control"
                        value={row.so_line_id}
                        onChange={(e) =>
                          setAllocRows((prev) =>
                            prev.map((r, i) => (i === idx ? { ...r, so_line_id: e.target.value } : r)),
                          )
                        }
                      >
                        {selectedSo.lines.map((l) => (
                          <option key={l.id} value={l.id}>
                            L{l.line_number} ({l.demand_state})
                          </option>
                        ))}
                      </select>
                      <select
                        className="form-control"
                        value={row.purpose}
                        onChange={(e) =>
                          setAllocRows((prev) =>
                            prev.map((r, i) =>
                              i === idx
                                ? { ...r, purpose: e.target.value as PaymentAllocationPurpose }
                                : r,
                            ),
                          )
                        }
                      >
                        <option value="release_coverage">Release Coverage</option>
                        <option value="procurement_funding">Backorder Procurement Funding</option>
                      </select>
                      <input
                        className="form-control"
                        value={row.amount_php}
                        onChange={(e) =>
                          setAllocRows((prev) =>
                            prev.map((r, i) => (i === idx ? { ...r, amount_php: e.target.value } : r)),
                          )
                        }
                        placeholder="0.00"
                      />
                    </div>
                  ))}
                  {splitSummary && (
                    <div className="s2-muted-sm">
                      Planned split: ₱{splitSummary.plannedTotalPhp} · Remaining on receipt: ₱
                      {splitSummary.remainingUnallocatedPhp}
                      {splitSummary.error ? ` (${splitSummary.error})` : ''}
                    </div>
                  )}
                  <div className="s2-btn-row">
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      onClick={() =>
                        setAllocRows((prev) => [
                          ...prev,
                          {
                            so_line_id: selectedSo.lines[0]?.id ?? '',
                            purpose: 'release_coverage',
                            amount_php: '0.00',
                            notes: '',
                          },
                        ])
                      }
                    >
                      + Split Another Line
                    </button>
                    <button
                      type="button"
                      className="btn-batcave-primary p02-compact-btn"
                      disabled={busy || Boolean(allocPayBlock) || !splitSummary?.valid}
                      title={allocPayBlock ?? undefined}
                      onClick={() => void handleAllocateCredit()}
                    >
                      Save Credit Allocation
                    </button>
                  </div>
                </div>
              )}
            </div>
          </div>

          {selectedPayment && (
            <Stage2AuditPanels
              recordId={selectedPayment.id}
              title={selectedPayment.or_reference ?? selectedPayment.id}
              recordVersion={selectedPayment.version}
              history={paymentHistory.map((h) => ({
                id: h.id,
                version: h.version,
                materialVersion: h.material_version,
                action: h.action,
                fromStatus: h.from_status,
                toStatus: h.to_status,
                actorName: h.actor.display_name,
                occurredAt: h.occurred_at,
                reason: h.reason,
                metaNote: h.or_reference,
              }))}
              related={paymentRelated.map((r) => ({
                kind: r.kind,
                id: r.id,
                reference: r.reference,
                state: r.state,
                materialVersion: r.material_version,
              }))}
              onLoadPrintHtml={() => printPayment(chapterId, selectedPayment.id)}
              recoveryOperations={[
                { value: 'recordPaymentSubmission', label: 'Record Payment Submission' },
                { value: 'verifyPaymentAndIssueOr', label: 'Verify Payment & Issue Receipt' },
                { value: 'rejectPaymentSubmission', label: 'Reject Payment Submission' },
                { value: 'allocatePaymentCredit', label: 'Allocate Payment Credit' },
                { value: 'approveBackorderProcurementCost', label: 'Approve Backorder Cost' },
                { value: 'resolveBackorderCostExceedance', label: 'Resolve Cost Overrun' },
              ]}
              onLookupByActionKey={(op, key) =>
                findFinanceOperationByKey(chapterId, op as FinanceOperationName, key)
              }
              onLookupByOperationId={(opId) => readFinanceOperation(chapterId, opId)}
              recentOperationHint={lastOpHint}
            />
          )}
        </section>
      )}

      {/* Tab: Backorder Cost Review */}
      {selectedSo && viewTab === 'cost_review' && (
        <section className="p03-card surface-card form-stack">
          <h2 className="p03-section-title">Backorder Cost Approval &amp; Overrun Review</h2>
          <p className="form-card-subtitle">
            Approve estimated purchasing costs for backordered items. If cost exceeds the agreed selling price, Chapter Head approval is required before taking deposits.
          </p>
          <div className="s2-split-grid">
            <div className="s2-panel form-stack">
              <h3 className="s2-panel-title">Approve Estimated Purchasing Cost</h3>
              <select
                className="form-control"
                value={costLineId}
                onChange={(e) => setCostLineId(e.target.value)}
              >
                <option value="">Select backorder line...</option>
                {selectedSo.lines.map((l) => (
                  <option key={l.id} value={l.id}>
                    L{l.line_number} ({l.demand_state.replaceAll('_', ' ')}) — Net ₱{l.line_net_php ?? '—'}
                  </option>
                ))}
              </select>
              <div className="s2-grid-2">
                <input
                  className="form-control"
                  placeholder="Estimated cost PHP"
                  value={costAmountPhp}
                  onChange={(e) => setCostAmountPhp(e.target.value)}
                />
                <input
                  className="form-control"
                  placeholder="Supplier quote ref (optional)"
                  value={costQuoteRef}
                  onChange={(e) => setCostQuoteRef(e.target.value)}
                />
              </div>
              <input
                className="form-control"
                placeholder="Cost basis notes *"
                value={costNotes}
                onChange={(e) => setCostNotes(e.target.value)}
              />
              <button
                type="button"
                className="btn-batcave-primary p02-compact-btn"
                disabled={busy || Boolean(costApproveBlock) || !costLineId}
                title={costApproveBlock ?? undefined}
                onClick={() => void handleApproveBackorderCost()}
              >
                Approve Estimated Cost
              </button>
            </div>

            <div className="s2-panel form-stack">
              <h3 className="s2-panel-title">Resolve Cost Overrun (Chapter Head)</h3>
              <select
                className="form-control"
                value={excLineId}
                onChange={(e) => setExcLineId(e.target.value)}
              >
                <option value="">Select cost-review line...</option>
                {selectedSo.lines.map((l) => (
                  <option key={l.id} value={l.id}>
                    L{l.line_number} ({l.demand_state.replaceAll('_', ' ')})
                  </option>
                ))}
              </select>
              <select
                className="form-control"
                value={excDecision}
                onChange={(e) =>
                  setExcDecision(e.target.value as BackorderCostExceedanceDecision)
                }
              >
                <option value="revise_terms_require_fresh_buyer_acceptance">
                  Revise Price &amp; Request Fresh Buyer Confirmation
                </option>
                <option value="cancel_backorder_line">Cancel Backorder Line</option>
              </select>
              {excDecision === 'revise_terms_require_fresh_buyer_acceptance' && (
                <input
                  className="form-control"
                  placeholder="Revised approved unit price PHP"
                  value={excRevisedUnitPrice}
                  onChange={(e) => setExcRevisedUnitPrice(e.target.value)}
                />
              )}
              <input
                className="form-control"
                placeholder="Decision reason *"
                value={excReason}
                onChange={(e) => setExcReason(e.target.value)}
              />
              <button
                type="button"
                className="btn-batcave-primary p02-compact-btn"
                disabled={busy || Boolean(costExceedBlock) || !excLineId}
                title={costExceedBlock ?? undefined}
                onClick={() => void handleResolveCostExceedance()}
              >
                Save Overrun Decision
              </button>
            </div>
          </div>
        </section>
      )}
      </div>
    </main>
  );
}
