import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { actionBlockReason } from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import { ContractApiError, formatManilaTime } from '../api/client.ts';
import {
  cancelRepf,
  createRepf,
  findProcurementOperationByKey,
  listAllStage2Pages,
  listRepfHistory,
  listRepfRelatedRecords,
  listRepfs,
  listReplenishmentNeeds,
  printRepf,
  readProcurementOperation,
  readRepf,
  readRepfVersion,
  replaceRepf,
  resumeRepfReview,
  reviewRepfBudget,
  reviseRepf,
  settleStage2Tuple,
  submitRepf,
} from '../api/stage2Client.ts';
import type {
  AdditionalPurchaseReason,
  ProcurementOperationName,
  Repf,
  RepfBudgetDecision,
  RepfFundingSource,
  RepfHistoryEntry,
  RepfLineInput,
  RepfRelatedRecord,
  RepfStatus,
  RepfTriggerKind,
  RepfUrgency,
  ReplenishmentNeedItem,
  ReplenishmentTriggerFilter,
} from '../api/stage2Types.ts';
import {
  extractFundedSoDesignationIds,
  listAllSalesOrders,
} from '../api/stage3Client.ts';
import type { SalesOrder } from '../api/stage3Types.ts';
import type { ChapterAccessSnapshot, WorkspaceTab } from '../api/types.ts';
import { useStage2Candidates } from '../api/useStage2Candidates.ts';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { SearchableRecordPicker } from '../components/Stage2RecordPicker.tsx';
import type { SearchablePickerOption } from '../components/Stage2RecordPicker.tsx';
import { Stage2AuditPanels } from '../components/Stage2AuditPanels.tsx';
import { WorkspaceHeaderCard } from '../components/WorkspaceHeaderCard.tsx';
import { memoryDraftStore } from '../state/memoryDraftStore.ts';

interface ReplenishmentRepfWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  chapterAccess: ChapterAccessSnapshot | null;
  initialRepfId?: string | null;
  onNavigateTab: (tab: WorkspaceTab, opts?: { repfId?: string }) => void;
  onBackToDashboard?: () => void;
}

interface EditableRepfLine {
  key: string;
  trigger_kind: RepfTriggerKind;
  variant_id: string;
  unit_id: string;
  rf_id: string;
  rf_line_id: string;
  so_id: string;
  so_line_id: string;
  funding_designation_ids: string[];
  requested_quantity: string;
  estimated_unit_cost_php: string;
  needed_by: string;
  overrideEnabled: boolean;
  overrideCategory: AdditionalPurchaseReason['category'];
  overrideSourceIds: string[];
  overrideExplanation: string;
  notes: string;
}

interface SavedRepfDraft {
  editingRepfId?: string | null;
  fundingSource?: RepfFundingSource;
  urgency?: RepfUrgency;
  justification?: string;
  lines?: EditableRepfLine[];
}

function emptyLine(seed?: Partial<EditableRepfLine>): EditableRepfLine {
  return {
    key: `${Date.now()}-${Math.random().toString(16).slice(2)}`,
    trigger_kind: 'rop_replenishment',
    variant_id: '',
    unit_id: '',
    rf_id: '',
    rf_line_id: '',
    so_id: '',
    so_line_id: '',
    funding_designation_ids: [],
    requested_quantity: '10',
    estimated_unit_cost_php: '100.00',
    needed_by: '',
    overrideEnabled: false,
    overrideCategory: 'late_supply',
    overrideSourceIds: [],
    overrideExplanation: '',
    notes: '',
    ...seed,
  };
}

export function ReplenishmentRepfWorkspace({
  userId,
  chapterId,
  refreshSignal,
  domainSignal = 0,
  chapterAccess,
  initialRepfId = null,
  onNavigateTab,
  onBackToDashboard,
}: ReplenishmentRepfWorkspaceProps) {
  const formKey = 'stage2_repf_editor';
  const candidates = useStage2Candidates(chapterId, refreshSignal, chapterAccess);
  const skipDraftSaveRef = useRef(false);
  const dataGenRef = useRef(0);
  const detailGenRef = useRef(0);
  const activeChapterRef = useRef(chapterId);
  useEffect(() => {
    activeChapterRef.current = chapterId;
  }, [chapterId]);

  const initialDraft = useMemo<SavedRepfDraft>(() => {
    const saved = memoryDraftStore.getDraft(userId, chapterId, formKey);
    if (!saved) return {};
    try {
      return JSON.parse(saved.payloadJson) as SavedRepfDraft;
    } catch {
      return {};
    }
  }, [chapterId, userId]);

  const [viewTab, setViewTab] = useState<'shortages' | 'requests' | 'draft'>(
    initialRepfId ? 'requests' : 'shortages',
  );
  const [triggerFilter, setTriggerFilter] = useState<ReplenishmentTriggerFilter>('all');
  const [variantFilter, setVariantFilter] = useState('');
  const [searchQuery, setSearchQuery] = useState('');
  const [needs, setNeeds] = useState<ReplenishmentNeedItem[]>([]);
  const [salesOrders, setSalesOrders] = useState<SalesOrder[]>([]);
  const [expandedNeedId, setExpandedNeedId] = useState<string | null>(null);

  const [repfStatusFilter, setRepfStatusFilter] = useState<string>('');
  const [repfTriggerFilter, setRepfTriggerFilter] = useState<'' | RepfTriggerKind>('');
  const [repfs, setRepfs] = useState<Repf[]>([]);
  const [selectedRepfId, setSelectedRepfId] = useState<string>(initialRepfId ?? '');
  const [selectedRepf, setSelectedRepf] = useState<Repf | null>(null);
  const [history, setHistory] = useState<RepfHistoryEntry[]>([]);
  const [related, setRelated] = useState<RepfRelatedRecord[]>([]);

  const [editingRepfId, setEditingRepfId] = useState<string | null>(
    initialDraft.editingRepfId ?? null,
  );
  const [fundingSource, setFundingSource] = useState<RepfFundingSource>(
    initialDraft.fundingSource ?? 'chapter_funds',
  );
  const [urgency, setUrgency] = useState<RepfUrgency>(initialDraft.urgency ?? 'normal');
  const [justification, setJustification] = useState<string>(initialDraft.justification ?? '');
  const [lines, setLines] = useState<EditableRepfLine[]>(
    initialDraft.lines && initialDraft.lines.length > 0 ? initialDraft.lines : [emptyLine()],
  );
  const [duplicateConflictHint, setDuplicateConflictHint] = useState<string | null>(null);

  const [budgetDecision, setBudgetDecision] = useState<RepfBudgetDecision>('approve');
  const [transitionReason, setTransitionReason] = useState('');

  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const [replayed, setReplayed] = useState(false);
  const [pendingActionKey, setPendingActionKey] = useState<string | null>(null);
  const [lastOpHint, setLastOpHint] = useState<{
    operationName: string;
    actionKey: string;
    operationId?: string;
  } | null>(null);

  const canReadNeeds = !actionBlockReason(chapterAccess, 'replenishment.read');
  const canReadRepfs = !actionBlockReason(chapterAccess, 'repf.read');
  const canReadHistory = !actionBlockReason(chapterAccess, 'history.read');
  const canDraft = !actionBlockReason(chapterAccess, 'repf.draft');
  const canSubmit = !actionBlockReason(chapterAccess, 'repf.submit');
  const canReview = !actionBlockReason(chapterAccess, 'repf.budget_review');
  const canCancel = !actionBlockReason(chapterAccess, 'repf.cancel');

  const loadData = useCallback(
    async (opts?: { preserveError?: boolean }) => {
      const targetChapter = chapterId;
      const gen = ++dataGenRef.current;
      const guard = () =>
        activeChapterRef.current === targetChapter && dataGenRef.current === gen;
      if (!opts?.preserveError) {
        setError(null);
      }
      const [soRows, settled] = await Promise.all([
        listAllSalesOrders(targetChapter, { status: 'approved' }).catch(() => [] as SalesOrder[]),
        settleStage2Tuple([
        canReadNeeds
          ? listAllStage2Pages(
              (q) =>
                listReplenishmentNeeds(targetChapter, {
                  ...q,
                  trigger_filter: triggerFilter,
                  variant_id: variantFilter || undefined,
                  q: searchQuery.trim() || undefined,
                }),
              { shouldContinue: guard },
            )
          : Promise.resolve([] as ReplenishmentNeedItem[]),
        canReadRepfs
          ? listAllStage2Pages(
              (q) =>
                listRepfs(targetChapter, {
                  ...q,
                  status: (repfStatusFilter || undefined) as RepfStatus | undefined,
                  trigger_kind: repfTriggerFilter || undefined,
                  q: searchQuery.trim() || undefined,
                }),
              { shouldContinue: guard },
            )
          : Promise.resolve([] as Repf[]),
      ]),
      ]);
      const {
        values: [needRows, repfRows],
        firstError,
      } = settled;
      if (!guard()) {
        return;
      }
      setSalesOrders(soRows);
      if (needRows !== undefined) {
        setNeeds(needRows);
      }
      if (repfRows !== undefined) {
        setRepfs(repfRows);
        setSelectedRepfId((cur) => {
          if (initialRepfId && repfRows.some((r) => r.id === initialRepfId)) {
            return initialRepfId;
          }
          if (cur && repfRows.some((r) => r.id === cur)) {
            return cur;
          }
          return repfRows[0]?.id ?? '';
        });
      }
      if (firstError !== null) {
        setError(firstError);
      }
    },
    [
      canReadNeeds,
      canReadRepfs,
      chapterId,
      initialRepfId,
      repfStatusFilter,
      repfTriggerFilter,
      searchQuery,
      triggerFilter,
      variantFilter,
    ],
  );

  const loadSelectedDetail = useCallback(
    async (repfId: string) => {
      if (!repfId || !canReadRepfs) {
        setSelectedRepf(null);
        setHistory([]);
        setRelated([]);
        return;
      }
      const targetChapter = chapterId;
      const gen = ++detailGenRef.current;
      const guard = () =>
        activeChapterRef.current === targetChapter && detailGenRef.current === gen;
      const {
        values: [detail, histRows, relRows],
        firstError,
      } = await settleStage2Tuple([
        readRepf(targetChapter, repfId),
        canReadHistory
          ? listAllStage2Pages((q) => listRepfHistory(targetChapter, repfId, q), {
              shouldContinue: guard,
            })
          : Promise.resolve([] as RepfHistoryEntry[]),
        listAllStage2Pages((q) => listRepfRelatedRecords(targetChapter, repfId, q), {
          shouldContinue: guard,
        }),
      ]);
      if (!guard()) {
        return;
      }
      if (detail !== undefined) {
        setSelectedRepf(detail);
      }
      if (histRows !== undefined) {
        setHistory(histRows);
      }
      if (relRows !== undefined) {
        setRelated(relRows);
      }
      if (firstError !== null) {
        setError(firstError);
      }
    },
    [canReadHistory, canReadRepfs, chapterId],
  );

  useEffect(() => {
    void loadData({ preserveError: true });
  }, [loadData, refreshSignal, domainSignal]);

  useEffect(() => {
    void loadSelectedDetail(selectedRepfId);
  }, [loadSelectedDetail, selectedRepfId, refreshSignal, domainSignal]);

  useEffect(() => {
    if (skipDraftSaveRef.current) {
      skipDraftSaveRef.current = false;
      return;
    }
    const payload: SavedRepfDraft = { editingRepfId, fundingSource, urgency, justification, lines };
    memoryDraftStore.saveDraft({
      userId,
      chapterId,
      formKey,
      label: 'Purchase Request Draft',
      baseVersion: selectedRepf?.version ?? null,
      pendingActionKey,
      payloadJson: JSON.stringify(payload),
    });
  }, [chapterId, editingRepfId, fundingSource, justification, lines, urgency, userId]);

  const repfOptions = useMemo<Array<SearchablePickerOption<Repf>>>(
    () =>
      repfs.map((r) => ({
        id: r.id,
        primaryLabel: `${r.repf_reference ?? 'Draft Purchase Request'} · PHP ${r.estimated_total_php}`,
        secondaryLabel: `${r.trigger_kinds.map((k) => (k === 'rf_shortage' ? 'Internal Request Shortage' : k === 'so_shortage' ? 'Customer Order Shortage' : 'Low-Stock Restock')).join(' + ')} · ${r.justification.slice(0, 72)}`,
        badge: r.linked_demand_canceled
          ? 'Demand Changed'
          : r.status.replaceAll('_', ' '),
        badgeTone: r.linked_demand_canceled
          ? 'danger'
          : r.status === 'approved' || r.status === 'partially_ordered'
            ? 'ready'
            : r.status === 'held' || r.status === 'returned_for_revision'
              ? 'warning'
              : 'neutral',
        searchText: `${r.repf_reference ?? ''} ${r.justification} ${r.lines.map((l) => l.variant_code).join(' ')}`,
        meta: r,
      })),
    [repfs],
  );

  const needsByVariant = useMemo(() => new Map(needs.map((n) => [n.variant_id, n])), [needs]);

  function handleSeedFromNeed(need: ReplenishmentNeedItem) {
    const nextLines: EditableRepfLine[] = [];
    const rfShort = Number.parseFloat(need.uncovered_rf_shortage_quantity);
    const soShort = Number.parseFloat(need.uncovered_funded_so_shortage_quantity ?? '0');
    const ropShort = Number.parseFloat(need.uncovered_rop_replenishment_quantity);
    if (rfShort > 0) {
      const topRf = need.contributing_rf_lines[0];
      nextLines.push(
        emptyLine({
          trigger_kind: 'rf_shortage',
          variant_id: need.variant_id,
          unit_id: need.unit_id,
          rf_id: topRf?.rf_id ?? '',
          rf_line_id: topRf?.rf_line_id ?? '',
          requested_quantity: need.uncovered_rf_shortage_quantity,
          needed_by: topRf?.needed_at?.slice(0, 10) ?? '',
          notes: `Internal request shortage for ${need.variant_code}`,
        }),
      );
    }
    if (soShort > 0) {
      const topSo = need.contributing_funded_so_lines?.[0];
      nextLines.push(
        emptyLine({
          trigger_kind: 'so_shortage',
          variant_id: need.variant_id,
          unit_id: need.unit_id,
          so_id: topSo?.so_id ?? '',
          so_line_id: topSo?.so_line_id ?? '',
          funding_designation_ids: extractFundedSoDesignationIds(topSo),
          requested_quantity: need.uncovered_funded_so_shortage_quantity ?? '0',
          notes: `Funded customer order shortage for ${need.variant_code}`,
        }),
      );
    }
    if (ropShort > 0 || nextLines.length === 0) {
      nextLines.push(
        emptyLine({
          trigger_kind: 'rop_replenishment',
          variant_id: need.variant_id,
          unit_id: need.unit_id,
          requested_quantity:
            ropShort > 0 ? need.uncovered_rop_replenishment_quantity : '10',
          notes: `Restock up to target level ${need.approved_target_level ?? '—'}`,
        }),
      );
    }
    setEditingRepfId(null);
    setFundingSource(
      soShort > 0
        ? rfShort > 0 || ropShort > 0
          ? 'mixed'
          : 'buyer_or_deposit'
        : 'chapter_funds',
    );
    setUrgency(rfShort > 0 || soShort > 0 ? 'urgent' : 'normal');
    setJustification(
      `Restock ${need.variant_code} (${need.display_name}) covering ${need.proposed_uncovered_quantity} ${need.unit_code} net shortage.`,
    );
    setLines(nextLines);
    setDuplicateConflictHint(null);
    setViewTab('draft');
    setStatusMessage(`Pre-filled purchase request lines for ${need.variant_code}.`);
  }

  function handleLoadSelectedForEdit(repf: Repf) {
    setEditingRepfId(repf.id);
    setFundingSource(repf.funding_source);
    setUrgency(repf.urgency);
    setJustification(repf.justification);
    setLines(
      repf.lines.map((l) => ({
        key: l.id,
        trigger_kind: l.trigger_kind,
        variant_id: l.variant_id,
        unit_id: l.unit_id,
        rf_id: l.rf_id ?? '',
        rf_line_id: l.rf_line_id ?? '',
        so_id: l.so_id ?? '',
        so_line_id: l.so_line_id ?? '',
        funding_designation_ids: l.funding_designation_ids ?? [],
        requested_quantity: l.requested_quantity,
        estimated_unit_cost_php: l.estimated_unit_cost_php,
        needed_by: l.needed_by ? l.needed_by.slice(0, 10) : '',
        overrideEnabled: Boolean(l.additional_purchase_reason),
        overrideCategory: l.additional_purchase_reason?.category ?? 'late_supply',
        overrideSourceIds: l.additional_purchase_reason?.referenced_source_ids ?? [],
        overrideExplanation: l.additional_purchase_reason?.explanation ?? '',
        notes: l.notes ?? '',
      })),
    );
    setDuplicateConflictHint(null);
    setViewTab('draft');
  }

  function updateLine(key: string, patch: Partial<EditableRepfLine>) {
    setLines((prev) => prev.map((l) => (l.key === key ? { ...l, ...patch } : l)));
  }

  function buildLineInputs(): RepfLineInput[] {
    return lines.map((l) => ({
      trigger_kind: l.trigger_kind,
      variant_id: l.variant_id,
      unit_id: l.unit_id,
      rf_id: l.trigger_kind === 'rf_shortage' && l.rf_id ? l.rf_id : null,
      rf_line_id: l.trigger_kind === 'rf_shortage' && l.rf_line_id ? l.rf_line_id : null,
      ...(l.trigger_kind === 'so_shortage'
        ? {
            so_id: l.so_id || null,
            so_line_id: l.so_line_id || null,
            funding_designation_ids: l.funding_designation_ids,
          }
        : {}),
      requested_quantity: l.requested_quantity.trim(),
      estimated_unit_cost_php: l.estimated_unit_cost_php.trim(),
      needed_by: l.needed_by.trim() ? `${l.needed_by.trim()}T00:00:00.000000Z` : null,
      additional_purchase_reason: l.overrideEnabled
        ? {
            category: l.overrideCategory,
            referenced_source_ids: l.overrideSourceIds,
            explanation: l.overrideExplanation.trim(),
          }
        : null,
      notes: l.notes.trim() || null,
    }));
  }

  async function handleSaveDraft(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    setStatusMessage(null);
    setDuplicateConflictHint(null);
    try {
      const payloadLines = buildLineInputs();
      if (editingRepfId && selectedRepf && selectedRepf.id === editingRepfId) {
        const { data, actionKey, replayed: wasReplayed } = await replaceRepf(chapterId, editingRepfId, {
          expected_version: selectedRepf.version,
          expected_material_version: selectedRepf.material_version,
          funding_source: fundingSource,
          urgency,
          justification: justification.trim(),
          lines: payloadLines,
        });
        setPendingActionKey(actionKey);
        setLastOpHint({
          operationName: 'replaceRepf',
          actionKey,
          operationId: data.operation_id,
        });
        setStatusMessage(`Updated purchase request (Revision ${data.result.version}).`);
        setSelectedRepfId(data.result.id);
        setReplayed(wasReplayed);
        setViewTab('requests');
      } else {
        const { data, actionKey, replayed: wasReplayed } = await createRepf(chapterId, {
          funding_source: fundingSource,
          urgency,
          justification: justification.trim(),
          lines: payloadLines,
        });
        setPendingActionKey(actionKey);
        setLastOpHint({
          operationName: 'createRepf',
          actionKey,
          operationId: data.operation_id,
        });
        setEditingRepfId(data.result.id);
        setSelectedRepfId(data.result.id);
        setStatusMessage('Saved new purchase request draft.');
        setReplayed(wasReplayed);
        setViewTab('requests');
      }
      skipDraftSaveRef.current = true;
      memoryDraftStore.clearDraft(userId, chapterId, formKey);
      await loadData();
    } catch (err) {
      if (err instanceof ContractApiError && err.code === 'duplicate_supply_coverage') {
        setDuplicateConflictHint(
          'Requested quantity exceeds uncovered need because incoming orders already cover part of it. Check "Additional Purchase Reason" on the line if existing orders are late or disputed — your draft edits are kept.',
        );
      } else if (err instanceof ContractApiError && err.code === 'so_funding_gate_unmet') {
        setDuplicateConflictHint(
          'Customer order funding requirements are incomplete: funded order shortage lines need approved estimated cost, an active funding deadline, and allocated buyer payment first.',
        );
      }
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function runLifecycleAction(
    opName: ProcurementOperationName,
    fn: () => Promise<{ data: { operation_id: string; result: Repf }; actionKey: string; replayed: boolean }>,
    msg: string,
  ) {
    setBusy(true);
    setError(null);
    setStatusMessage(null);
    setDuplicateConflictHint(null);
    try {
      const { data, actionKey, replayed: wasReplayed } = await fn();
      setPendingActionKey(actionKey);
      setLastOpHint({ operationName: opName, actionKey, operationId: data.operation_id });
      setStatusMessage(msg);
      setReplayed(wasReplayed);
      setTransitionReason('');
      await loadData();
      await loadSelectedDetail(data.result.id);
    } catch (err) {
      if (err instanceof ContractApiError && err.code === 'duplicate_supply_coverage') {
        setDuplicateConflictHint(
          'Submission blocked because open incoming orders already cover this item. Edit the request line to add an Additional Purchase Reason (late, disputed, or restricted stock) and save before resubmitting.',
        );
        if (selectedRepf && editingRepfId !== selectedRepf.id) {
          handleLoadSelectedForEdit(selectedRepf);
          setLines((prev) => prev.map((line) => ({ ...line, overrideEnabled: true })));
        }
      }
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  const estimatedDraftTotal = useMemo(
    () =>
      lines
        .reduce((acc, l) => {
          const q = Number.parseFloat(l.requested_quantity) || 0;
          const p = Number.parseFloat(l.estimated_unit_cost_php) || 0;
          return acc + q * p;
        }, 0)
        .toFixed(2),
    [lines],
  );

  return (
    <main className="p03-workspace-shell">
      <div className="p03-workspace-inner">
        <WorkspaceHeaderCard
          headingId="repf-heading"
          title="Restock & Purchase Requests"
          searchId="repf-top-search"
          searchValue={searchQuery}
          onSearchChange={setSearchQuery}
          searchPlaceholder="Filter shortages or purchase requests by code, item, or reference..."
          onRefresh={() => void loadData()}
          refreshDisabled={busy}
          tabs={[
            { id: 'shortages', label: `Shortages (${needs.length})` },
            { id: 'requests', label: `Requests (${repfs.length})` },
            { id: 'draft', label: editingRepfId ? 'Edit Draft' : 'New Draft' },
          ]}
          activeTab={viewTab}
          onSelectTab={setViewTab}
          tabsAriaLabel="Restock workspace views"
          onBack={onBackToDashboard}
        />

        <OperationBanner
          error={error}
          statusMessage={statusMessage}
          replayed={replayed}
          pendingActionKey={pendingActionKey}
        />

        {duplicateConflictHint && (
          <div className="s2-inline-alert is-warning" role="alert">
            <strong>Existing Incoming Supply Detected:</strong> {duplicateConflictHint}
          </div>
        )}

        {/* Tab 1: Stock Shortages & Reorder Needs */}
        {viewTab === 'shortages' && (
          <section className="p03-card surface-card form-stack">
            <div className="p03-card-header-row">
              <div>
                <h2 className="p03-section-title">Live Stock Shortages &amp; Restock Needs</h2>
                <p className="form-card-subtitle">
                  Combines unreserved internal requests and low-stock items while accounting for incoming orders already on the way.
                </p>
              </div>
              <div className="p03-chip-wrap">
                <span className="p03-version-pill">{needs.length} Items</span>
                <button
                  type="button"
                  className="btn-batcave-primary p02-compact-btn"
                  disabled={!canDraft}
                  title={actionBlockReason(chapterAccess, 'repf.draft') ?? undefined}
                  onClick={() => setViewTab('draft')}
                >
                  + New Purchase Request
                </button>
              </div>
            </div>

            <div className="p03-two-col">
              <div className="form-group">
                <label className="form-label" htmlFor="need-trig">
                  Shortage Reason
                </label>
                <select
                  id="need-trig"
                  className="form-control"
                  value={triggerFilter}
                  onChange={(e) => setTriggerFilter(e.target.value as ReplenishmentTriggerFilter)}
                >
                  <option value="all">All tracked items</option>
                  <option value="uncovered_only">Unmet shortages only</option>
                  <option value="rf_shortage">Approved request shortages</option>
                  <option value="rop_breach">Below low-stock threshold</option>
                </select>
              </div>
              <SearchableRecordPicker
                id="repf-need-variant-picker"
                label="Filter by Item"
                valueId={variantFilter}
                options={candidates.variantOptions}
                onSelect={(opt) => setVariantFilter(opt?.id ?? '')}
                placeholder="All items..."
              />
            </div>

            {needs.length === 0 ? (
              <p className="p03-muted-copy">
                No restock needs match the current filter. Items appear here whenever an approved stock request lacks inventory or stock drops below its reorder level.
              </p>
            ) : (
              <div className="s2-table-wrap">
                <table className="s2-table">
                  <thead>
                    <tr>
                      <th>Item</th>
                      <th>On Hand / Available</th>
                      <th>Reorder / Target</th>
                      <th>Request Shortage</th>
                      <th>Incoming (Counted / Excluded)</th>
                      <th>Net Needed</th>
                      <th>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {needs.map((need) => (
                      <tr key={need.variant_id}>
                        <td>
                          <strong>{need.variant_code}</strong>
                          <div className="s2-muted-sm">{need.display_name}</div>
                          {need.setup_blockers.length > 0 && (
                            <span className="s2-badge is-warning">Setup required</span>
                          )}
                        </td>
                        <td>
                          {need.usable_stockroom_on_hand} / {need.eligible_available_to_allocate}{' '}
                          {need.unit_code}
                        </td>
                        <td>
                          {need.approved_rop ?? '—'} / {need.approved_target_level ?? '—'}
                        </td>
                        <td>{need.unreserved_approved_rf_shortage}</td>
                        <td>
                          {need.total_open_inbound_coverage} / {need.excluded_inbound_quantity}
                        </td>
                        <td>
                          <span
                            className={`s2-badge ${
                              Number.parseFloat(need.proposed_uncovered_quantity) > 0
                                ? 'is-warning'
                                : 'is-ready'
                            }`}
                          >
                            {need.proposed_uncovered_quantity} {need.unit_code}
                          </span>
                          <div className="s2-muted-sm">
                            Requests {need.uncovered_rf_shortage_quantity} + Restock{' '}
                            {need.uncovered_rop_replenishment_quantity}
                            {need.uncovered_funded_so_shortage_quantity &&
                            Number.parseFloat(need.uncovered_funded_so_shortage_quantity) > 0
                              ? ` · Customer Orders ${need.uncovered_funded_so_shortage_quantity}`
                              : ''}
                            {need.unfunded_so_shortage_excluded &&
                            Number.parseFloat(need.unfunded_so_shortage_excluded) > 0
                              ? ` (Unfunded orders ${need.unfunded_so_shortage_excluded} excluded)`
                              : ''}
                          </div>
                        </td>
                        <td>
                          <div className="s2-inline-actions">
                            <button
                              type="button"
                              className="btn-batcave-primary p02-compact-btn"
                              disabled={!canDraft}
                              title={actionBlockReason(chapterAccess, 'repf.draft') ?? undefined}
                              onClick={() => handleSeedFromNeed(need)}
                            >
                              Draft Request
                            </button>
                            <button
                              type="button"
                              className="btn-batcave-secondary p02-compact-btn"
                              onClick={() =>
                                setExpandedNeedId((cur) =>
                                  cur === need.variant_id ? null : need.variant_id,
                                )
                              }
                            >
                              {expandedNeedId === need.variant_id ? 'Hide Details' : 'Breakdown'}
                            </button>
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}

            {expandedNeedId && needsByVariant.get(expandedNeedId) && (
              <div className="s2-breakdown-box">
                {(() => {
                  const n = needsByVariant.get(expandedNeedId)!;
                  return (
                    <>
                      <h4>{n.variant_code} — Contributing Requests &amp; Incoming Orders</h4>
                      <div className="s2-grid-2">
                        <div>
                          <strong>Contributing Stock Requests ({n.contributing_rf_lines.length})</strong>
                          {n.contributing_rf_lines.length === 0 ? (
                            <p className="s2-muted-sm">No unreserved approved stock request shortages.</p>
                          ) : (
                            <ul className="s2-compact-list">
                              {n.contributing_rf_lines.map((rl) => (
                                <li key={rl.rf_line_id}>
                                  <strong>{rl.rf_reference}</strong> · Need{' '}
                                  {rl.unreserved_outstanding_quantity} (Due{' '}
                                  {formatManilaTime(rl.needed_at)})
                                </li>
                              ))}
                            </ul>
                          )}
                        </div>
                        <div>
                          <strong>Incoming Orders ({n.inbound_sources.length})</strong>
                          {n.inbound_sources.length === 0 ? (
                            <p className="s2-muted-sm">No open purchase requests or purchase orders on the way.</p>
                          ) : (
                            <ul className="s2-compact-list">
                              {n.inbound_sources.map((src) => (
                                <li key={src.source_id}>
                                  <span
                                    className={`s2-badge ${
                                      src.coverage_state === 'counted' ? 'is-ready' : 'is-warning'
                                    }`}
                                  >
                                    {src.coverage_state}
                                  </span>{' '}
                                  <strong>{src.source_reference}</strong> ({src.open_quantity} {n.unit_code})
                                  {src.exclusion_reason ? ` — ${src.exclusion_reason}` : ''}
                                </li>
                              ))}
                            </ul>
                          )}
                        </div>
                      </div>
                    </>
                  );
                })()}
              </div>
            )}
          </section>
        )}

        {/* Tab 2: Purchase Requests & Budget Review */}
        {viewTab === 'requests' && (
          <>
            <section className="p03-card surface-card form-stack">
              <div className="p03-card-header-row">
                <div>
                  <h2 className="p03-section-title">Chapter Purchase Requests</h2>
                  <p className="form-card-subtitle">
                    Review active requests, check linked demand alerts, and record budget approval decisions.
                  </p>
                </div>
                <div className="p03-chip-wrap">
                  {selectedRepf &&
                    (selectedRepf.status === 'approved' || selectedRepf.status === 'partially_ordered') &&
                    canEnterWorkflowTab(chapterAccess, 'quotations_po', chapterId) === 'allowed' && (
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        onClick={() => onNavigateTab('quotations_po', { repfId: selectedRepf.id })}
                      >
                        Open Quotes &amp; Purchase Orders →
                      </button>
                    )}
                </div>
              </div>

              <div className="s2-grid-3">
                <SearchableRecordPicker
                  id="repf-record-picker"
                  label="Select Purchase Request"
                  valueId={selectedRepfId}
                  options={repfOptions}
                  onSelect={(opt) => setSelectedRepfId(opt?.id ?? '')}
                  placeholder="Pick by reference, status, or reason..."
                />
                <div className="form-group">
                  <label className="form-label" htmlFor="repf-status-filter">
                    Status Filter
                  </label>
                  <select
                    id="repf-status-filter"
                    className="form-control"
                    value={repfStatusFilter}
                    onChange={(e) => setRepfStatusFilter(e.target.value)}
                  >
                    <option value="">All statuses</option>
                    <option value="draft">Draft</option>
                    <option value="pending_budget_review">Pending Budget Review</option>
                    <option value="held">On Hold</option>
                    <option value="returned_for_revision">Returned for Revision</option>
                    <option value="approved">Approved</option>
                    <option value="partially_ordered">Partially Ordered</option>
                    <option value="ordered">Fully Ordered</option>
                    <option value="rejected">Rejected</option>
                    <option value="canceled">Canceled</option>
                  </select>
                </div>
                <div className="form-group">
                  <label className="form-label" htmlFor="repf-trigger-filter">
                    Request Trigger Filter
                  </label>
                  <select
                    id="repf-trigger-filter"
                    className="form-control"
                    value={repfTriggerFilter}
                    onChange={(e) => setRepfTriggerFilter((e.target.value || '') as '' | RepfTriggerKind)}
                  >
                    <option value="">All request triggers</option>
                    <option value="rf_shortage">Approved Internal Request Shortage (Chapter Funds)</option>
                    <option value="rop_replenishment">Low-Stock Restock / ROP (Chapter Funds)</option>
                    <option value="so_shortage">Funded Customer Order Shortage (Customer Deposit)</option>
                  </select>
                </div>
              </div>

              {!selectedRepf ? (
                <p className="p03-muted-copy">
                  No purchase requests found yet. Check Shortages or open the New Draft tab to create one.
                </p>
              ) : (
                <div className="s2-detail-panel">
                  {selectedRepf.linked_demand_canceled && (
                    <div className="s2-inline-alert is-danger" role="alert">
                      <strong>Linked Request Canceled:</strong> An originating stock request linked to one or more items here was canceled. Review before ordering or cancel the unordered remainder.
                    </div>
                  )}

                  <div className="s2-meta-grid">
                    <div>
                      <span className="s2-muted-sm">Reference</span>
                      <div>
                        <strong>{selectedRepf.repf_reference ?? 'Unnumbered Draft'}</strong>
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Status</span>
                      <div>
                        <span className="s2-badge">{selectedRepf.status.replaceAll('_', ' ')}</span>
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Urgency &amp; Funding</span>
                      <div>
                        {selectedRepf.urgency} ·{' '}
                        {selectedRepf.funding_source === 'buyer_or_deposit'
                          ? 'Customer Payment Deposit'
                          : selectedRepf.funding_source === 'mixed'
                            ? 'Mixed (Chapter + Customer Deposit)'
                            : 'Chapter Funds'}
                        {selectedRepf.so_funding_gate_verified && (
                          <span className="s2-badge is-ready" style={{ marginLeft: '0.4rem' }}>
                            Funding Verified
                          </span>
                        )}
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Estimated / Approved Budget</span>
                      <div>
                        PHP {selectedRepf.estimated_total_php} /{' '}
                        {selectedRepf.approved_budget_php ? `PHP ${selectedRepf.approved_budget_php}` : '—'}
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Revision</span>
                      <div>
                        Rev. {selectedRepf.version} (Update #{selectedRepf.material_version})
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Preparer / Reviewer</span>
                      <div>
                        {selectedRepf.preparer.display_name}
                        {selectedRepf.budget_reviewer
                          ? ` → ${selectedRepf.budget_reviewer.display_name}`
                          : ''}
                      </div>
                    </div>
                  </div>

                  <div className="s2-table-wrap">
                    <table className="s2-table">
                      <thead>
                        <tr>
                          <th>#</th>
                          <th>Source / Reason</th>
                          <th>Item</th>
                          <th>Requested</th>
                          <th>Ordered</th>
                          <th>Remaining</th>
                          <th>Est. PHP</th>
                          <th>Exception</th>
                        </tr>
                      </thead>
                      <tbody>
                        {selectedRepf.lines.map((line) => (
                          <tr key={line.id}>
                            <td>{line.line_number}</td>
                            <td>
                              {line.trigger_kind === 'rf_shortage'
                                ? 'Internal Request Shortage'
                                : line.trigger_kind === 'so_shortage'
                                  ? 'Customer Order Shortage'
                                  : 'Low-Stock Restock'}
                              {line.rf_reference && <div className="s2-muted-sm">{line.rf_reference}</div>}
                              {line.so_reference && (
                                <div className="s2-muted-sm">Order {line.so_reference}</div>
                              )}
                              {line.linked_demand_canceled && (
                                <span className="s2-badge is-danger">Demand Canceled</span>
                              )}
                            </td>
                            <td>
                              <strong>{line.variant_code}</strong>
                              <div className="s2-muted-sm">{line.display_name}</div>
                            </td>
                            <td>
                              {line.requested_quantity} {line.unit_code}
                            </td>
                            <td>{line.ordered_quantity}</td>
                            <td>{line.remaining_to_order_quantity}</td>
                            <td>PHP {line.estimated_line_total_php}</td>
                            <td>
                              {line.additional_purchase_reason
                                ? line.additional_purchase_reason.category.replaceAll('_', ' ')
                                : '—'}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>

                  {/* Workflow transitions */}
                  <div className="s2-action-bar">
                    {(selectedRepf.status === 'draft' ||
                      selectedRepf.status === 'returned_for_revision') && (
                      <>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={!canDraft || busy}
                          title={actionBlockReason(chapterAccess, 'repf.draft') ?? undefined}
                          onClick={() => handleLoadSelectedForEdit(selectedRepf)}
                        >
                          Edit Draft
                        </button>
                        {selectedRepf.status === 'draft' && (
                          <button
                            type="button"
                            className="btn-batcave-primary p02-compact-btn"
                            disabled={!canSubmit || busy}
                            title={actionBlockReason(chapterAccess, 'repf.submit') ?? undefined}
                            onClick={() =>
                              void runLifecycleAction(
                                'submitRepf',
                                () =>
                                  submitRepf(chapterId, selectedRepf.id, {
                                    expected_version: selectedRepf.version,
                                    expected_material_version: selectedRepf.material_version,
                                  }),
                                'Submitted purchase request for budget review.',
                              )
                            }
                          >
                            Submit for Budget Review
                          </button>
                        )}
                        {selectedRepf.status === 'returned_for_revision' && (
                          <button
                            type="button"
                            className="btn-batcave-primary p02-compact-btn"
                            disabled={!canDraft || busy}
                            title={actionBlockReason(chapterAccess, 'repf.draft') ?? undefined}
                            onClick={() =>
                              void runLifecycleAction(
                                'reviseRepf',
                                () =>
                                  reviseRepf(chapterId, selectedRepf.id, {
                                    expected_version: selectedRepf.version,
                                    expected_material_version: selectedRepf.material_version,
                                    reason: transitionReason.trim() || 'Revising returned purchase request.',
                                  }),
                                'Moved purchase request back to Draft for editing.',
                              )
                            }
                          >
                            Move to Draft for Revision
                          </button>
                        )}
                      </>
                    )}

                    {selectedRepf.status === 'held' && (
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        disabled={!canReview || busy || !transitionReason.trim()}
                        title={actionBlockReason(chapterAccess, 'repf.budget_review') ?? undefined}
                        onClick={() =>
                          void runLifecycleAction(
                            'resumeRepfReview',
                            () =>
                              resumeRepfReview(chapterId, selectedRepf.id, {
                                expected_version: selectedRepf.version,
                                expected_material_version: selectedRepf.material_version,
                                reason: transitionReason.trim(),
                              }),
                            'Resumed budget review on held request.',
                          )
                        }
                      >
                        Resume Review
                      </button>
                    )}

                    {selectedRepf.status !== 'canceled' &&
                      selectedRepf.status !== 'rejected' &&
                      selectedRepf.status !== 'ordered' && (
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={!canCancel || busy || !transitionReason.trim()}
                          title={actionBlockReason(chapterAccess, 'repf.cancel') ?? undefined}
                          onClick={() =>
                            void runLifecycleAction(
                              'cancelRepf',
                              () =>
                                cancelRepf(chapterId, selectedRepf.id, {
                                  expected_version: selectedRepf.version,
                                  expected_material_version: selectedRepf.material_version,
                                  reason: transitionReason.trim(),
                                }),
                              'Canceled unordered remainder on purchase request.',
                            )
                          }
                        >
                          Cancel Unordered Remainder
                        </button>
                      )}
                  </div>

                  <div className="s2-review-strip">
                    <div className="form-group">
                      <label className="form-label" htmlFor="repf-action-reason">
                        Decision, Revision, or Cancellation Reason
                      </label>
                      <input
                        id="repf-action-reason"
                        className="form-control"
                        value={transitionReason}
                        onChange={(e) => setTransitionReason(e.target.value)}
                        placeholder="Required for hold, return, reject, resume, revise, or cancel..."
                      />
                    </div>

                    {selectedRepf.status === 'pending_budget_review' && (
                      <>
                        <div className="form-group">
                          <label className="form-label" htmlFor="repf-decision">
                            Budget Review Decision
                          </label>
                          <select
                            id="repf-decision"
                            className="form-control"
                            value={budgetDecision}
                            onChange={(e) => setBudgetDecision(e.target.value as RepfBudgetDecision)}
                          >
                            <option value="approve">Approve Budget</option>
                            <option value="hold">Place on Hold</option>
                            <option value="return">Return for Revision</option>
                            <option value="reject">Reject Request</option>
                          </select>
                        </div>
                        <div className="s2-align-end">
                          <button
                            type="button"
                            className="btn-batcave-primary p02-compact-btn"
                            disabled={
                              !canReview ||
                              busy ||
                              (budgetDecision !== 'approve' && !transitionReason.trim())
                            }
                            title={actionBlockReason(chapterAccess, 'repf.budget_review') ?? undefined}
                            onClick={() =>
                              void runLifecycleAction(
                                'reviewRepfBudget',
                                () =>
                                  reviewRepfBudget(chapterId, selectedRepf.id, {
                                    expected_version: selectedRepf.version,
                                    expected_material_version: selectedRepf.material_version,
                                    decision: budgetDecision,
                                    reason: transitionReason.trim() || null,
                                  }),
                                `Recorded budget decision: ${budgetDecision}.`,
                              )
                            }
                          >
                            Record Budget Decision
                          </button>
                        </div>
                      </>
                    )}
                  </div>
                </div>
              )}
            </section>

            {selectedRepf && (
              <Stage2AuditPanels
                recordId={selectedRepf.id}
                title={selectedRepf.repf_reference ?? 'Draft Purchase Request'}
                recordVersion={selectedRepf.version}
                history={history.map((h) => ({
                  id: h.id,
                  version: h.version,
                  materialVersion: h.material_version,
                  action: h.action,
                  fromStatus: h.from_status,
                  toStatus: h.to_status,
                  actorName: h.actor.display_name,
                  occurredAt: h.occurred_at,
                  reason: h.reason,
                }))}
                related={related.map((r) => ({
                  kind: r.kind,
                  id: r.id,
                  reference: r.reference,
                  state: r.state,
                  materialVersion: r.material_version,
                  lineRef: r.repf_line_id,
                  warning: r.linked_demand_canceled ? 'Demand Canceled' : null,
                }))}
                onRefreshAudit={() => loadSelectedDetail(selectedRepf.id)}
                onLoadVersion={(ver) => readRepfVersion(chapterId, selectedRepf.id, ver)}
                onLoadPrintHtml={() => printRepf(chapterId, selectedRepf.id)}
                onOpenRelated={(kind) => {
                  if (
                    (kind === 'quotation' || kind === 'purchase_order') &&
                    canEnterWorkflowTab(chapterAccess, 'quotations_po', chapterId) === 'allowed'
                  ) {
                    onNavigateTab('quotations_po', { repfId: selectedRepf.id });
                  }
                }}
                recoveryOperations={[
                  { value: 'createRepf', label: 'Create Purchase Request Draft' },
                  { value: 'replaceRepf', label: 'Update Purchase Request Draft' },
                  { value: 'submitRepf', label: 'Submit Purchase Request' },
                  { value: 'reviewRepfBudget', label: 'Budget Review Decision' },
                  { value: 'resumeRepfReview', label: 'Resume Held Review' },
                  { value: 'reviseRepf', label: 'Move Request to Draft' },
                  { value: 'cancelRepf', label: 'Cancel Purchase Request' },
                ]}
                onLookupByActionKey={(op, key) =>
                  findProcurementOperationByKey(chapterId, op as ProcurementOperationName, key)
                }
                onLookupByOperationId={(opId) => readProcurementOperation(chapterId, opId)}
                recentOperationHint={lastOpHint}
              />
            )}
          </>
        )}

        {/* Tab 3: Draft Builder */}
        {viewTab === 'draft' && (
          <section className="p03-card surface-card form-stack">
            <div className="p03-card-header-row">
              <div>
                <h2 className="p03-section-title">
                  {editingRepfId ? 'Edit Purchase Request Draft' : 'Create Purchase Request'}
                </h2>
                <p className="form-card-subtitle">
                  Estimated total: <strong>PHP {estimatedDraftTotal}</strong> · Unsaved edits stay safe while this page is open.
                </p>
              </div>
              <button
                type="button"
                className="btn-batcave-secondary p02-compact-btn"
                onClick={() => {
                  setEditingRepfId(null);
                  setUrgency('normal');
                  setJustification('');
                  setLines([emptyLine()]);
                  setDuplicateConflictHint(null);
                  memoryDraftStore.clearDraft(userId, chapterId, formKey);
                }}
              >
                New Blank Draft
              </button>
            </div>

            <form onSubmit={(e) => void handleSaveDraft(e)} className="s2-form-stack">
              <div className="s2-grid-3">
                <div className="form-group">
                  <label className="form-label" htmlFor="repf-funding-source">
                    Funding Source
                  </label>
                  <select
                    id="repf-funding-source"
                    className="form-control"
                    value={fundingSource}
                    onChange={(e) => setFundingSource(e.target.value as RepfFundingSource)}
                  >
                    <option value="chapter_funds">Chapter Funds</option>
                    <option value="buyer_or_deposit">Customer Payment Deposit</option>
                    <option value="mixed">Mixed (Chapter + Customer Deposit)</option>
                  </select>
                </div>
                <div className="form-group">
                  <label className="form-label" htmlFor="repf-urgency">
                    Urgency
                  </label>
                  <select
                    id="repf-urgency"
                    className="form-control"
                    value={urgency}
                    onChange={(e) => setUrgency(e.target.value as RepfUrgency)}
                  >
                    <option value="normal">Normal</option>
                    <option value="urgent">Urgent</option>
                    <option value="critical">Critical</option>
                  </select>
                </div>
                <div className="form-group">
                  <label className="form-label" htmlFor="repf-just">
                    Justification
                  </label>
                  <input
                    id="repf-just"
                    className="form-control"
                    required
                    value={justification}
                    onChange={(e) => setJustification(e.target.value)}
                    placeholder="Explain why these items need to be purchased..."
                  />
                </div>
              </div>

              {lines.map((line, index) => {
                const matchedNeed = line.variant_id ? needsByVariant.get(line.variant_id) : undefined;
                const rfRecord = candidates.rfs.find((r) => r.id === line.rf_id);
                const rfLineOptions: Array<SearchablePickerOption<string>> = (rfRecord?.lines ?? []).map(
                  (rl) => ({
                    id: rl.id,
                    primaryLabel: `${candidates.describeVariant(rl.variant_id)} (${rl.unreserved_outstanding_quantity ?? rl.approved_quantity ?? '?'} open)`,
                    secondaryLabel: rl.id,
                    meta: rl.id,
                  }),
                );
                const sourceOptions: Array<SearchablePickerOption<string>> = (
                  matchedNeed?.inbound_sources ?? []
                ).map((s) => ({
                  id: s.source_id,
                  primaryLabel: `${s.source_reference} (${s.open_quantity}, ${s.coverage_state})`,
                  secondaryLabel: s.exclusion_reason ?? s.status,
                  meta: s.source_id,
                }));

                return (
                  <div key={line.key} className="s2-line-card">
                    <div className="s2-line-head">
                      <strong>Line #{index + 1}</strong>
                      {matchedNeed && (
                        <span className="s2-muted-sm">
                          Net shortage: {matchedNeed.proposed_uncovered_quantity}{' '}
                          {matchedNeed.unit_code}
                        </span>
                      )}
                      {lines.length > 1 && (
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          onClick={() =>
                            setLines((prev) => prev.filter((item) => item.key !== line.key))
                          }
                        >
                          Remove
                        </button>
                      )}
                    </div>

                    <div className="s2-grid-3">
                      <div className="form-group">
                        <label className="form-label">Request Reason</label>
                        <select
                          className="form-control"
                          value={line.trigger_kind}
                          onChange={(e) =>
                            updateLine(line.key, {
                              trigger_kind: e.target.value as RepfTriggerKind,
                              rf_id: '',
                              rf_line_id: '',
                              so_id: '',
                              so_line_id: '',
                            })
                          }
                        >
                          <option value="rf_shortage">Approved Internal Request Shortage</option>
                          <option value="rop_replenishment">Low-Stock Restock</option>
                          <option value="so_shortage">Funded Customer Order Shortage</option>
                        </select>
                      </div>

                      <SearchableRecordPicker
                        id={`repf-line-var-${line.key}`}
                        label="Item Variant"
                        valueId={line.variant_id}
                        options={candidates.variantOptions}
                        onSelect={(opt) =>
                          updateLine(line.key, {
                            variant_id: opt?.id ?? '',
                            unit_id: opt?.meta.default_unit_id ?? line.unit_id,
                          })
                        }
                        required
                        placeholder="Select item variant..."
                      />

                      <SearchableRecordPicker
                        id={`repf-line-unit-${line.key}`}
                        label="Unit"
                        valueId={line.unit_id}
                        options={candidates.unitOptions}
                        onSelect={(opt) => updateLine(line.key, { unit_id: opt?.id ?? '' })}
                        required
                        placeholder="Select unit..."
                      />
                    </div>

                    {line.trigger_kind === 'rf_shortage' && (
                      <div className="s2-grid-2">
                        <SearchableRecordPicker
                          id={`repf-line-rf-${line.key}`}
                          label="Linked Internal Request"
                          valueId={line.rf_id}
                          options={candidates.rfOptions}
                          onSelect={(opt) =>
                            updateLine(line.key, { rf_id: opt?.id ?? '', rf_line_id: '' })
                          }
                          placeholder="Select approved internal request..."
                        />
                        <SearchableRecordPicker
                          id={`repf-line-rfline-${line.key}`}
                          label="Linked Request Line"
                          valueId={line.rf_line_id}
                          options={rfLineOptions}
                          onSelect={(opt) =>
                            updateLine(line.key, { rf_line_id: opt?.id ?? '' })
                          }
                          disabled={!line.rf_id}
                          placeholder="Select request line..."
                        />
                      </div>
                    )}

                    {line.trigger_kind === 'so_shortage' && (
                      <div className="s2-form-stack">
                        <div className="s2-grid-2">
                          <SearchableRecordPicker<SalesOrder>
                            id={`repf-line-so-${line.key}`}
                            label="Linked Customer Sales Order"
                            valueId={line.so_id}
                            options={salesOrders.map((o) => ({
                              id: o.id,
                              primaryLabel: `${o.so_reference ?? o.id.slice(0, 8)} — ${o.buyer_snapshot.display_name}`,
                              secondaryLabel: `${o.status} · ${o.lines.length} line(s)`,
                              meta: o,
                            }))}
                            onSelect={(opt) =>
                              updateLine(line.key, {
                                so_id: opt?.id ?? '',
                                so_line_id: '',
                                funding_designation_ids: [],
                              })
                            }
                            placeholder="Select funded sales order..."
                          />
                          <SearchableRecordPicker<string>
                            id={`repf-line-soline-${line.key}`}
                            label="Linked Sales Order Line"
                            valueId={line.so_line_id}
                            options={(
                              salesOrders.find((o) => o.id === line.so_id)?.lines ?? []
                            ).map((sl) => ({
                              id: sl.id,
                              primaryLabel: `Line #${sl.line_number} — ${sl.shortage_quantity} shortage (${sl.demand_state})`,
                              secondaryLabel: sl.id,
                              meta: sl.id,
                            }))}
                            onSelect={(opt) => {
                              const selectedLineId = opt?.id ?? '';
                              const matchedNeedLine = needs
                                .flatMap((n) => n.contributing_funded_so_lines ?? [])
                                .find(
                                  (cf) => cf.so_id === line.so_id && cf.so_line_id === selectedLineId,
                                );
                              const autoDesignations = extractFundedSoDesignationIds(matchedNeedLine);
                              const chosenOrderLine = salesOrders
                                .find((o) => o.id === line.so_id)
                                ?.lines.find((sl) => sl.id === selectedLineId);
                              updateLine(line.key, {
                                so_line_id: selectedLineId,
                                ...(chosenOrderLine
                                  ? {
                                      variant_id: chosenOrderLine.variant_id,
                                      unit_id: chosenOrderLine.unit_id,
                                    }
                                  : {}),
                                funding_designation_ids: autoDesignations,
                              });
                            }}
                            disabled={!line.so_id}
                            placeholder="Select sales order line..."
                          />
                        </div>
                        <div className="form-group">
                          <label className="form-label">
                            Verified Payment Allocation References (comma-separated)
                          </label>
                          <input
                            className="form-control"
                            placeholder="Auto-filled from funded order shortage..."
                            value={line.funding_designation_ids.join(', ')}
                            onChange={(e) =>
                              updateLine(line.key, {
                                funding_designation_ids: e.target.value
                                  .split(',')
                                  .map((part) => part.trim())
                                  .filter((part) => part.length > 0),
                              })
                            }
                          />
                        </div>
                      </div>
                    )}

                    <div className="s2-grid-3">
                      <div className="form-group">
                        <label className="form-label">Requested Quantity</label>
                        <input
                          className="form-control"
                          required
                          value={line.requested_quantity}
                          onChange={(e) =>
                            updateLine(line.key, { requested_quantity: e.target.value })
                          }
                        />
                      </div>
                      <div className="form-group">
                        <label className="form-label">Est. Unit Cost (PHP)</label>
                        <input
                          className="form-control"
                          required
                          value={line.estimated_unit_cost_php}
                          onChange={(e) =>
                            updateLine(line.key, { estimated_unit_cost_php: e.target.value })
                          }
                        />
                      </div>
                      <div className="form-group">
                        <label className="form-label">Needed By (Date)</label>
                        <input
                          type="date"
                          className="form-control"
                          value={line.needed_by}
                          onChange={(e) => updateLine(line.key, { needed_by: e.target.value })}
                        />
                      </div>
                    </div>

                    <label className="s2-check-row">
                      <input
                        type="checkbox"
                        checked={line.overrideEnabled}
                        onChange={(e) =>
                          updateLine(line.key, { overrideEnabled: e.target.checked })
                        }
                      />
                      Add Additional Purchase Reason (if an existing incoming order is late or disputed)
                    </label>

                    {line.overrideEnabled && (
                      <div className="s2-override-box">
                        <div className="s2-grid-2">
                          <div className="form-group">
                            <label className="form-label">Reason Category</label>
                            <select
                              className="form-control"
                              value={line.overrideCategory}
                              onChange={(e) =>
                                updateLine(line.key, {
                                  overrideCategory: e.target
                                    .value as AdditionalPurchaseReason['category'],
                                })
                              }
                            >
                              <option value="late_supply">Late Incoming Delivery</option>
                              <option value="disputed_supply">Disputed / Quarantined Stock</option>
                              <option value="ineligible_supply">Restricted Stock Not Usable Here</option>
                            </select>
                          </div>
                          <SearchableRecordPicker
                            id={`repf-line-src-${line.key}`}
                            label="Affected Incoming Order (optional)"
                            valueId={line.overrideSourceIds[0] ?? ''}
                            options={sourceOptions}
                            onSelect={(opt) =>
                              updateLine(line.key, {
                                overrideSourceIds: opt?.id ? [opt.id] : [],
                              })
                            }
                            placeholder="Select incoming order..."
                          />
                        </div>
                        <div className="form-group">
                          <label className="form-label">Explanation</label>
                          <input
                            className="form-control"
                            required
                            value={line.overrideExplanation}
                            onChange={(e) =>
                              updateLine(line.key, { overrideExplanation: e.target.value })
                            }
                            placeholder="Explain why an additional purchase is needed..."
                          />
                        </div>
                      </div>
                    )}
                  </div>
                );
              })}

              <div className="s2-action-bar">
                <button
                  type="button"
                  className="btn-batcave-secondary p02-compact-btn"
                  onClick={() => setLines((prev) => [...prev, emptyLine()])}
                >
                  + Add Item Line
                </button>
                <button
                  type="submit"
                  className="btn-batcave-primary p02-compact-btn"
                  disabled={!canDraft || busy}
                  title={actionBlockReason(chapterAccess, 'repf.draft') ?? undefined}
                >
                  {busy ? 'Saving...' : editingRepfId ? 'Update Draft Request' : 'Save Purchase Request Draft'}
                </button>
              </div>
            </form>
          </section>
        )}
      </div>
    </main>
  );
}
