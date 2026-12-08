import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { actionBlockReason } from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import { ContractApiError, formatManilaTime, newActionKey } from '../api/client.ts';
import {
  acknowledgeDonation,
  cancelDonation,
  closeShortDonation,
  createDonation,
  declineDonation,
  findDonationOperation,
  listAllStage2Pages,
  listDonationHistory,
  listDonationRelated,
  listDonations,
  nowUtcInstant,
  printDonation,
  readDonation,
  readDonationOperation,
  readDonationVersion,
  replaceDonation,
  resolveDonationRestriction,
  returnDonation,
  reviseDonation,
  settleStage2Tuple,
  submitDonation,
} from '../api/stage2Client.ts';
import type {
  BoundedRestriction,
  Donation,
  DonationHistoryEntry,
  DonationLineInput,
  DonationMutationName,
  DonationRelatedEntry,
  DonationStatus,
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

interface DonationRestrictionWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  chapterAccess: ChapterAccessSnapshot | null;
  initialDaId?: string | null;
  onNavigateTab: (tab: WorkspaceTab) => void;
  onBackToDashboard?: () => void;
}

interface EditableDonationLine {
  key: string;
  variant_id: string;
  unit_id: string;
  pledged_quantity: string;
  condition_notes: string;
  valuation_kind: 'declared' | 'estimated';
  unit_value_php: string;
  valuation_basis: string;
  restrictions: BoundedRestriction;
}

const ALLOWED_USE_CHOICES = [
  { value: 'internal_use', label: 'Internal Use / Distribution' },
  { value: 'booth_custody', label: 'Booth Custody / Event Issue' },
  { value: 'sale', label: 'Authorized Sale Eligible' },
] as const;

function emptyRestriction(): BoundedRestriction {
  return {
    state: 'unrestricted',
    allowed_uses: [],
    event_ids: [],
    requesting_unit_ids: [],
    effective_from: null,
    effective_until: null,
    interpretation_id: null,
    source_condition_reference: null,
  };
}

function normalizeDonationRestriction(
  r: BoundedRestriction,
  requireInterpretationUuid = false,
): BoundedRestriction {
  if (r.state === 'unrestricted') {
    return emptyRestriction();
  }
  return {
    state: r.state,
    allowed_uses: r.state === 'bounded' ? Array.from(new Set(r.allowed_uses)) : [],
    event_ids: r.state === 'bounded' ? Array.from(new Set(r.event_ids)) : [],
    requesting_unit_ids: r.state === 'bounded' ? Array.from(new Set(r.requesting_unit_ids)) : [],
    effective_from: r.effective_from ?? null,
    effective_until: r.effective_until ?? null,
    interpretation_id:
      r.state === 'bounded' && requireInterpretationUuid
        ? (r.interpretation_id ?? newActionKey())
        : (r.interpretation_id ?? null),
    source_condition_reference: r.source_condition_reference?.trim() || null,
  };
}

function emptyDaLine(seed?: Partial<EditableDonationLine>): EditableDonationLine {
  return {
    key: `${Date.now()}-${Math.random().toString(16).slice(2)}`,
    variant_id: '',
    unit_id: '',
    pledged_quantity: '10',
    condition_notes: 'New, sealed',
    valuation_kind: 'declared',
    unit_value_php: '150.00',
    valuation_basis: 'Chapter comparative valuation',
    restrictions: emptyRestriction(),
    ...seed,
  };
}

export function DonationRestrictionWorkspace({
  userId,
  chapterId,
  refreshSignal,
  domainSignal = 0,
  chapterAccess,
  initialDaId = null,
  onNavigateTab,
  onBackToDashboard,
}: DonationRestrictionWorkspaceProps) {
  const formKey = 'stage2_da_editor';
  const candidates = useStage2Candidates(chapterId, refreshSignal, chapterAccess);
  const skipSaveRef = useRef(false);
  const listGenRef = useRef(0);
  const detailGenRef = useRef(0);
  const activeChapterRef = useRef(chapterId);
  useEffect(() => {
    activeChapterRef.current = chapterId;
  }, [chapterId]);
  const initializedResolutionForDaRef = useRef<string>('');

  const savedDraft = useMemo<{
    editingDaId?: string | null;
    donorName?: string;
    lines?: EditableDonationLine[];
  }>(() => {
    const saved = memoryDraftStore.getDraft(userId, chapterId, formKey);
    if (!saved) return {};
    try {
      return JSON.parse(saved.payloadJson) as {
        editingDaId?: string | null;
        donorName?: string;
        lines?: EditableDonationLine[];
      };
    } catch {
      return {};
    }
  }, [chapterId, userId]);

  const [viewTab, setViewTab] = useState<'records' | 'draft'>('records');
  const [searchQuery, setSearchQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [donations, setDonations] = useState<Donation[]>([]);
  const [selectedDaId, setSelectedDaId] = useState<string>(initialDaId ?? '');
  const [selectedDa, setSelectedDa] = useState<Donation | null>(null);
  const [history, setHistory] = useState<DonationHistoryEntry[]>([]);
  const [related, setRelated] = useState<DonationRelatedEntry[]>([]);

  // Draft Editor State
  const [editingDaId, setEditingDaId] = useState<string | null>(savedDraft.editingDaId ?? null);
  const [donorName, setDonorName] = useState(savedDraft.donorName ?? '');
  const [lines, setLines] = useState<EditableDonationLine[]>(
    savedDraft.lines && savedDraft.lines.length > 0 ? savedDraft.lines : [emptyDaLine()],
  );

  // Sign-off & Transition State
  const [ackEvidence, setAckEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [ackConfirmed, setAckConfirmed] = useState(false);
  const [reasonInput, setReasonInput] = useState('');

  // ADR 0004 Restriction Resolution State
  const [resLineId, setResLineId] = useState('');
  const [resKind, setResKind] = useState<'apply' | 'audit_review'>('apply');
  const [resTargetRestriction, setResTargetRestriction] =
    useState<BoundedRestriction>(emptyRestriction());
  const [resReason, setResReason] = useState('');
  const [resEvidence, setResEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [resConfirmed, setResConfirmed] = useState(false);

  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const [pendingActionKey, setPendingActionKey] = useState<string | null>(null);
  const [lastOpHint, setLastOpHint] = useState<{
    operationName: string;
    actionKey: string;
    operationId?: string;
  } | null>(null);

  const canReadDa = !actionBlockReason(chapterAccess, 'da.read');
  const canReadDaHistory = !actionBlockReason(chapterAccess, 'da.history_read', 'history.read');
  const canDraft = !actionBlockReason(chapterAccess, 'da.draft');
  const canSubmit = !actionBlockReason(chapterAccess, 'da.submit');
  const canAck = !actionBlockReason(chapterAccess, 'da.acknowledge');
  const canCancel = !actionBlockReason(chapterAccess, 'da.cancel');
  const canResolveRestriction = !actionBlockReason(
    chapterAccess,
    'da.restriction_resolve',
  );

  const handleSelectDaChange = useCallback((nextDaId: string) => {
    setSelectedDaId((cur) => {
      if (cur === nextDaId) {
        return cur;
      }
      detailGenRef.current += 1;
      initializedResolutionForDaRef.current = '';
      setAckEvidence(null);
      setAckConfirmed(false);
      setReasonInput('');
      setResLineId('');
      setResKind('apply');
      setResTargetRestriction(emptyRestriction());
      setResReason('');
      setResEvidence(null);
      setResConfirmed(false);
      return nextDaId;
    });
  }, []);

  const loadList = useCallback(async () => {
    if (!canReadDa) {
      setDonations([]);
      return;
    }
    const targetChapter = chapterId;
    const gen = ++listGenRef.current;
    const guard = () =>
      activeChapterRef.current === targetChapter && listGenRef.current === gen;
    try {
      const rows = await listAllStage2Pages(
        (q) =>
          listDonations(targetChapter, {
            ...q,
            status: (statusFilter || undefined) as DonationStatus | undefined,
          }),
        { shouldContinue: guard },
      );
      if (!guard()) return;
      setDonations(rows);
      setSelectedDaId((cur) => {
        const nextId =
          initialDaId && rows.some((d) => d.da_id === initialDaId)
            ? initialDaId
            : cur && rows.some((d) => d.da_id === cur)
              ? cur
              : (rows[0]?.da_id ?? '');
        if (nextId !== cur) {
          initializedResolutionForDaRef.current = '';
          setAckEvidence(null);
          setAckConfirmed(false);
          setResEvidence(null);
          setResConfirmed(false);
        }
        return nextId;
      });
    } catch (err) {
      if (guard()) {
        setError(err);
      }
    }
  }, [canReadDa, chapterId, initialDaId, statusFilter]);

  const loadDetail = useCallback(
    async (daId: string) => {
      if (!daId || !canReadDa) {
        setSelectedDa(null);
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
        readDonation(targetChapter, daId),
        canReadDaHistory
          ? listAllStage2Pages((q) => listDonationHistory(targetChapter, daId, q), {
              shouldContinue: guard,
            })
          : Promise.resolve([] as DonationHistoryEntry[]),
        listAllStage2Pages((q) => listDonationRelated(targetChapter, daId, q), {
          shouldContinue: guard,
        }),
      ]);
      if (!guard()) return;
      if (histRows !== undefined) {
        setHistory(histRows);
      }
      if (relRows !== undefined) {
        setRelated(relRows);
      }
      if (detail !== undefined) {
        setSelectedDa(detail);
        if (initializedResolutionForDaRef.current !== detail.da_id) {
          initializedResolutionForDaRef.current = detail.da_id;
          const uninterpreted = detail.lines.find(
            (l) => l.restrictions.state === 'uninterpreted',
          );
          const targetLine = uninterpreted ?? detail.lines[0];
          if (targetLine) {
            setResLineId(targetLine.line_id);
            setResTargetRestriction({
              ...targetLine.restrictions,
              state:
                targetLine.restrictions.state === 'uninterpreted'
                  ? 'bounded'
                  : targetLine.restrictions.state,
            });
          }
        }
      }
      if (firstError !== null) {
        setError(firstError);
      }
    },
    [canReadDa, canReadDaHistory, chapterId],
  );

  useEffect(() => {
    void loadList();
  }, [loadList, refreshSignal, domainSignal]);

  useEffect(() => {
    void loadDetail(selectedDaId);
  }, [loadDetail, selectedDaId, refreshSignal, domainSignal]);

  useEffect(() => {
    if (skipSaveRef.current) {
      skipSaveRef.current = false;
      return;
    }
    memoryDraftStore.saveDraft({
      userId,
      chapterId,
      formKey,
      label: 'Donation Draft',
      baseVersion: selectedDa?.version ?? null,
      pendingActionKey,
      payloadJson: JSON.stringify({ editingDaId, donorName, lines }),
    });
  }, [chapterId, donorName, editingDaId, lines, userId]);

  const filteredDonations = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return donations;
    return donations.filter((d) =>
      `${d.reference ?? ''} ${d.donor_name} ${d.status}`.toLowerCase().includes(q),
    );
  }, [donations, searchQuery]);

  const daOptions = useMemo<Array<SearchablePickerOption<Donation>>>(
    () =>
      filteredDonations.map((d) => ({
        id: d.da_id,
        primaryLabel: `${d.reference ?? 'Draft Donation'} — ${d.donor_name}`,
        secondaryLabel: `PHP ${d.pledged_total_value_php} · ${d.lines.length} line(s)`,
        badge: d.status.replaceAll('_', ' '),
        badgeTone:
          d.status === 'acknowledged' || d.status === 'received'
            ? 'ready'
            : d.status === 'returned_for_revision'
              ? 'warning'
              : 'neutral',
        meta: d,
      })),
    [filteredDonations],
  );

  const selectedDaLineOptions = useMemo<Array<SearchablePickerOption<string>>>(
    () =>
      (selectedDa?.lines ?? []).map((l, idx) => ({
        id: l.line_id,
        primaryLabel: `#${idx + 1} ${candidates.describeVariant(l.variant_id)} — ${l.pledged_quantity} ${candidates.describeUnit(l.unit_id)}`,
        secondaryLabel: `${l.restrictions.state} · ${l.restrictions.source_condition_reference ?? 'General use'}`,
        badge: l.restrictions.state,
        badgeTone:
          l.restrictions.state === 'uninterpreted'
            ? 'danger'
            : l.restrictions.state === 'bounded'
              ? 'warning'
              : 'ready',
        meta: l.line_id,
      })),
    [candidates, selectedDa],
  );

  const skuBreakdown = useMemo(() => {
    if (!selectedDa) return [];
    const bySku = new Map<
      string,
      { variant: string; unrestricted: number; bounded: number; uninterpreted: number }
    >();
    for (const l of selectedDa.lines) {
      const existing = bySku.get(l.variant_id) ?? {
        variant: candidates.describeVariant(l.variant_id),
        unrestricted: 0,
        bounded: 0,
        uninterpreted: 0,
      };
      const qty = Number.parseFloat(l.pledged_quantity) || 0;
      if (l.restrictions.state === 'unrestricted') existing.unrestricted += qty;
      else if (l.restrictions.state === 'bounded') existing.bounded += qty;
      else existing.uninterpreted += qty;
      bySku.set(l.variant_id, existing);
    }
    return Array.from(bySku.values());
  }, [candidates, selectedDa]);

  async function handleSaveDraft(e: React.FormEvent) {
    e.preventDefault();
    setBusy(true);
    setError(null);
    setStatusMessage(null);
    try {
      const lineInputs: DonationLineInput[] = lines.map((l) => ({
        variant_id: l.variant_id,
        unit_id: l.unit_id,
        pledged_quantity: l.pledged_quantity.trim(),
        condition_notes: l.condition_notes.trim(),
        valuation_kind: l.valuation_kind,
        unit_value_php: l.unit_value_php.trim(),
        valuation_basis: l.valuation_basis.trim(),
        restrictions: normalizeDonationRestriction(l.restrictions, false),
      }));
      if (editingDaId && selectedDa && selectedDa.da_id === editingDaId) {
        const { data, actionKey } = await replaceDonation(chapterId, editingDaId, {
          expected_version: selectedDa.version,
          expected_material_version: selectedDa.material_version,
          donor_name: donorName.trim(),
          lines: lineInputs,
        });
        setPendingActionKey(actionKey);
        setLastOpHint({
          operationName: 'replaceDonation',
          actionKey,
          operationId: data.operation_id,
        });
        setSelectedDaId(data.result.da_id);
        setStatusMessage(`Updated Donation Acknowledgment v${data.result.version}.`);
      } else {
        const { data, actionKey } = await createDonation(chapterId, {
          donor_name: donorName.trim(),
          lines: lineInputs,
        });
        setPendingActionKey(actionKey);
        setLastOpHint({
          operationName: 'createDonation',
          actionKey,
          operationId: data.operation_id,
        });
        setEditingDaId(data.result.da_id);
        setSelectedDaId(data.result.da_id);
        setStatusMessage('Created draft Donation Acknowledgment.');
      }
      skipSaveRef.current = true;
      memoryDraftStore.clearDraft(userId, chapterId, formKey);
      await loadList();
    } catch (err) {
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function runDaAction(
    opName: DonationMutationName,
    fn: () => Promise<{ data: { operation_id: string }; actionKey: string }>,
    msg: string,
  ) {
    setBusy(true);
    setError(null);
    setStatusMessage(null);
    try {
      const { data, actionKey } = await fn();
      setPendingActionKey(actionKey);
      setLastOpHint({ operationName: opName, actionKey, operationId: data.operation_id });
      setStatusMessage(msg);
      setReasonInput('');
      await loadList();
      if (selectedDaId) {
        await loadDetail(selectedDaId);
      }
    } catch (err) {
      if (err instanceof ContractApiError && err.code === 'audit_unblock_forbidden') {
        setStatusMessage(null);
      }
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  return (
    <main className="p03-workspace-shell">
      <div className="p03-workspace-inner">
        <WorkspaceHeaderCard
          headingId="da-heading"
          title="In-Kind Donations & Donor Conditions"
          searchId="da-top-search"
          searchValue={searchQuery}
          onSearchChange={setSearchQuery}
          searchPlaceholder="Filter donations by reference, donor name, or status..."
          onRefresh={() => void loadList()}
          refreshDisabled={busy}
          tabs={[
            { id: 'records', label: `Donations (${filteredDonations.length})` },
            { id: 'draft', label: editingDaId ? 'Edit Draft' : 'New Donation' },
          ]}
          activeTab={viewTab}
          onSelectTab={setViewTab}
          tabsAriaLabel="Donation workspace sections"
          onBack={onBackToDashboard}
        />

        <div className="callout-banner" role="note">
          <span className="callout-dot dot-info" aria-hidden="true" />
          <div>
            <strong>In-Kind Goods Only:</strong> No cash receipts or Official Receipts are issued here. Items with unreviewed donor conditions remain held from stock allocation until a signed resolution is recorded.
          </div>
        </div>

        <OperationBanner
          error={error}
          statusMessage={statusMessage}
          pendingActionKey={pendingActionKey}
        />

        {viewTab === 'records' && (
          <>
            {/* Selection & Detail */}
            <section className="p03-card surface-card form-stack">
              <div className="p03-card-header-row">
                <div>
                  <h2 className="p03-section-title">In-Kind Donation Records</h2>
                  <p className="form-card-subtitle">
                    Review pledged goods, donor usage conditions, and signed acknowledgments.
                  </p>
                </div>
                <div className="p03-chip-wrap">
                  {selectedDa &&
                    (selectedDa.status === 'acknowledged' ||
                      selectedDa.status === 'partially_received') &&
                    canEnterWorkflowTab(chapterAccess, 'receiving_discrepancies', chapterId) === 'allowed' && (
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        onClick={() => onNavigateTab('receiving_discrepancies')}
                      >
                        Receive Donation Delivery →
                      </button>
                    )}
                </div>
              </div>

              <div className="p03-two-col">
                <SearchableRecordPicker
                  id="da-record-picker"
                  label="Select Donation Record"
                  valueId={selectedDaId}
                  options={daOptions}
                  onSelect={(opt) => handleSelectDaChange(opt?.id ?? '')}
                  placeholder="Search reference or donor name..."
                />
                <div className="form-group">
                  <label className="form-label">Status Filter</label>
                  <select
                    className="form-control"
                    value={statusFilter}
                    onChange={(e) => setStatusFilter(e.target.value)}
                  >
                    <option value="">All statuses</option>
                    <option value="draft">Draft</option>
                    <option value="pending_acknowledgment">Pending Acknowledgment</option>
                    <option value="returned_for_revision">Returned for Revision</option>
                    <option value="acknowledged">Acknowledged</option>
                    <option value="partially_received">Partially Received</option>
                    <option value="received">Received</option>
                    <option value="closed_short">Closed Short</option>
                    <option value="declined">Declined</option>
                    <option value="canceled">Canceled</option>
                  </select>
                </div>
              </div>

              {!selectedDa ? (
                <p className="p03-muted-copy">
                  No donation records found yet. Switch to New Donation to record an in-kind pledge.
                </p>
              ) : (
                <div className="s2-detail-panel">
                  <div className="s2-meta-grid">
                    <div>
                      <span className="s2-muted-sm">Reference</span>
                      <div>
                        <strong>{selectedDa.reference ?? 'Draft (Pending Sign-off)'}</strong>
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Donor</span>
                      <div>{selectedDa.donor_name}</div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Status</span>
                      <div>
                        <span className="s2-badge">{selectedDa.status.replaceAll('_', ' ')}</span>
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Pledged Total (In-Kind)</span>
                      <div>PHP {selectedDa.pledged_total_value_php}</div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Revision</span>
                      <div>
                        Rev. {selectedDa.version} (Update #{selectedDa.material_version})
                      </div>
                    </div>
                    <div>
                      <span className="s2-muted-sm">Signed Acknowledgment</span>
                      <div>
                        {selectedDa.acknowledgment
                          ? formatManilaTime(selectedDa.acknowledgment.signed_at)
                          : 'Not yet signed'}
                      </div>
                    </div>
                  </div>

                  {skuBreakdown.length > 0 && (
                    <div className="s2-kpi-strip">
                      {skuBreakdown.map((b) => (
                        <div key={b.variant} className="s2-kpi-chip">
                          <strong>{b.variant}</strong>
                          <span className="s2-badge is-ready">Unrestricted: {b.unrestricted}</span>
                          <span className="s2-badge is-warning">Scoped: {b.bounded}</span>
                          <span className="s2-badge is-danger">Pending Review: {b.uninterpreted}</span>
                        </div>
                      ))}
                    </div>
                  )}

                  <div className="s2-table-wrap">
                    <table className="s2-table">
                      <thead>
                        <tr>
                          <th>Item</th>
                          <th>Pledged / Received / Open</th>
                          <th>Valuation (PHP)</th>
                          <th>Donor Conditions</th>
                          <th>Condition &amp; Basis</th>
                        </tr>
                      </thead>
                <tbody>
                  {selectedDa.lines.map((l) => (
                    <tr key={l.line_id}>
                      <td>{candidates.describeVariant(l.variant_id)}</td>
                      <td>
                        {l.pledged_quantity} / {l.received_quantity} / {l.outstanding_quantity}{' '}
                        {candidates.describeUnit(l.unit_id)}
                      </td>
                      <td>
                        PHP {l.pledged_value_php}
                        <div className="s2-muted-sm">
                          {l.valuation_kind} @ PHP {l.unit_value_php}
                        </div>
                      </td>
                      <td>
                        <span
                          className={`s2-badge ${
                            l.restrictions.state === 'uninterpreted'
                              ? 'is-danger'
                              : l.restrictions.state === 'bounded'
                                ? 'is-warning'
                                : 'is-ready'
                          }`}
                        >
                          {l.restrictions.state}
                        </span>
                        {l.restrictions.source_condition_reference && (
                          <div className="s2-muted-sm">
                            {l.restrictions.source_condition_reference}
                          </div>
                        )}
                      </td>
                      <td>
                        {l.condition_notes}
                        <div className="s2-muted-sm">{l.valuation_basis}</div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            {/* Transitions */}
            <div className="s2-action-bar">
              {(selectedDa.status === 'draft' ||
                selectedDa.status === 'returned_for_revision') && (
                <>
                  <button
                    type="button"
                    className="btn-batcave-secondary p02-compact-btn"
                    disabled={!canDraft || busy}
                    title={actionBlockReason(chapterAccess, 'da.draft') ?? undefined}
                    onClick={() => {
                      setEditingDaId(selectedDa.da_id);
                      setDonorName(selectedDa.donor_name);
                      setLines(
                        selectedDa.lines.map((l) => ({
                          key: l.line_id,
                          variant_id: l.variant_id,
                          unit_id: l.unit_id,
                          pledged_quantity: l.pledged_quantity,
                          condition_notes: l.condition_notes,
                          valuation_kind: l.valuation_kind,
                          unit_value_php: l.unit_value_php,
                          valuation_basis: l.valuation_basis,
                          restrictions: l.restrictions,
                        })),
                      );
                      setViewTab('draft');
                    }}
                  >
                    Edit Draft
                  </button>
                  {selectedDa.status === 'draft' && (
                    <button
                      type="button"
                      className="btn-batcave-primary p02-compact-btn"
                      disabled={!canSubmit || busy}
                      title={actionBlockReason(chapterAccess, 'da.submit') ?? undefined}
                      onClick={() =>
                        void runDaAction(
                          'submitDonation',
                          () =>
                            submitDonation(chapterId, selectedDa.da_id, {
                              expected_version: selectedDa.version,
                              expected_material_version: selectedDa.material_version,
                            }),
                          'Submitted donation record for chapter review.',
                        )
                      }
                    >
                      Submit Donation
                    </button>
                  )}
                  {selectedDa.status === 'returned_for_revision' && (
                    <button
                      type="button"
                      className="btn-batcave-primary p02-compact-btn"
                      disabled={!canDraft || busy}
                      title={actionBlockReason(chapterAccess, 'da.draft') ?? undefined}
                      onClick={() =>
                        void runDaAction(
                          'reviseDonation',
                          () =>
                            reviseDonation(chapterId, selectedDa.da_id, {
                              expected_version: selectedDa.version,
                              expected_material_version: selectedDa.material_version,
                            }),
                          'Moved donation record back to editable Draft status.',
                        )
                      }
                    >
                      Move to Draft
                    </button>
                  )}
                </>
              )}
              {selectedDa.status === 'pending_acknowledgment' && (
                <>
                  <button
                    type="button"
                    className="btn-batcave-secondary p02-compact-btn"
                    disabled={!canAck || busy || !reasonInput.trim()}
                    title={actionBlockReason(chapterAccess, 'da.acknowledge') ?? undefined}
                    onClick={() =>
                      void runDaAction(
                        'returnDonation',
                        () =>
                          returnDonation(chapterId, selectedDa.da_id, {
                            expected_version: selectedDa.version,
                            expected_material_version: selectedDa.material_version,
                            reason: reasonInput.trim(),
                          }),
                        'Returned DA for revision.',
                      )
                    }
                  >
                    Return
                  </button>
                  <button
                    type="button"
                    className="btn-batcave-secondary p02-compact-btn"
                    disabled={!canAck || busy || !reasonInput.trim()}
                    title={actionBlockReason(chapterAccess, 'da.acknowledge') ?? undefined}
                    onClick={() =>
                      void runDaAction(
                        'declineDonation',
                        () =>
                          declineDonation(chapterId, selectedDa.da_id, {
                            expected_version: selectedDa.version,
                            expected_material_version: selectedDa.material_version,
                            reason: reasonInput.trim(),
                          }),
                        'Declined donation.',
                      )
                    }
                  >
                    Decline
                  </button>
                </>
              )}
              {(selectedDa.status === 'acknowledged' ||
                selectedDa.status === 'partially_received') && (
                <button
                  type="button"
                  className="btn-batcave-secondary p02-compact-btn"
                  disabled={!canAck || busy || !reasonInput.trim()}
                  title={actionBlockReason(chapterAccess, 'da.acknowledge') ?? undefined}
                  onClick={() =>
                    void runDaAction(
                      'closeShortDonation',
                      () =>
                        closeShortDonation(chapterId, selectedDa.da_id, {
                          expected_version: selectedDa.version,
                          expected_material_version: selectedDa.material_version,
                          reason: reasonInput.trim(),
                        }),
                      'Closed DA short for undelivered remainder.',
                    )
                  }
                >
                  Close Short
                </button>
              )}
              {(selectedDa.status === 'draft' ||
                selectedDa.status === 'pending_acknowledgment' ||
                selectedDa.status === 'returned_for_revision' ||
                selectedDa.status === 'acknowledged') && (
                  <button
                    type="button"
                    className="btn-batcave-secondary p02-compact-btn"
                    disabled={!canCancel || busy || !reasonInput.trim()}
                    title={actionBlockReason(chapterAccess, 'da.cancel') ?? undefined}
                    onClick={() =>
                      void runDaAction(
                        'cancelDonation',
                        () =>
                          cancelDonation(chapterId, selectedDa.da_id, {
                            expected_version: selectedDa.version,
                            expected_material_version: selectedDa.material_version,
                            reason: reasonInput.trim(),
                          }),
                        'Canceled donation record.',
                      )
                    }
                  >
                    Cancel Donation
                  </button>
                )}
            </div>

            <div className="form-group">
              <label className="form-label">Transition Reason (Return / Decline / Close-Short / Cancel)</label>
              <input
                className="form-control"
                value={reasonInput}
                onChange={(e) => setReasonInput(e.target.value)}
              />
            </div>

            {/* Signed Paper Acknowledgment Box */}
            {selectedDa.status === 'pending_acknowledgment' && (
              <div className="s2-breakdown-box">
                <h4>Signed Paper Acknowledgment</h4>
                <Stage2EvidenceUploader
                  chapterId={chapterId}
                  purpose="da_acknowledgment"
                  recordId={selectedDa.da_id}
                  recordLabel={selectedDa.donor_name}
                  selectedBinding={ackEvidence}
                  onSelectBinding={setAckEvidence}
                />
                <label className="s2-check-row">
                  <input
                    type="checkbox"
                    checked={ackConfirmed}
                    onChange={(e) => setAckConfirmed(e.target.checked)}
                  />
                  I confirm the uploaded signed paper matches the pledged items and donor terms.
                </label>
                <div className="s2-action-bar">
                  <button
                    type="button"
                    className="btn-batcave-primary p02-compact-btn"
                    disabled={!canAck || busy || !ackEvidence || !ackConfirmed}
                    title={actionBlockReason(chapterAccess, 'da.acknowledge') ?? undefined}
                    onClick={() =>
                      void runDaAction(
                        'acknowledgeDonation',
                        () =>
                          acknowledgeDonation(chapterId, selectedDa.da_id, {
                            expected_version: selectedDa.version,
                            expected_material_version: selectedDa.material_version,
                            evidence: ackEvidence!,
                            signed_at: nowUtcInstant(),
                            confirm_paper_matches: true,
                          }),
                        'Signed and acknowledged donation record.',
                      )
                    }
                  >
                    Sign &amp; Acknowledge
                  </button>
                </div>
              </div>
            )}

            {/* Donor Condition Resolution (acknowledged post-ack states only) */}
            {(selectedDa.status === 'acknowledged' ||
              selectedDa.status === 'partially_received' ||
              selectedDa.status === 'received' ||
              selectedDa.status === 'closed_short') && (
              <div className="s2-breakdown-box">
                <h4>Signed Donor Condition Resolution</h4>
                <div className="s2-grid-2">
                  <SearchableRecordPicker
                    id="da-res-line-picker"
                    label="Donated Item Line"
                    valueId={resLineId}
                    options={selectedDaLineOptions}
                    onSelect={(opt) => setResLineId(opt?.id ?? '')}
                    placeholder="Select donated item line..."
                  />
                  <div className="form-group">
                    <label className="form-label">Resolution Action</label>
                    <select
                      className="form-control"
                      value={resKind}
                      onChange={(e) => {
                        const next = e.target.value as 'apply' | 'audit_review';
                        setResKind(next);
                        if (next === 'audit_review') {
                          setResTargetRestriction((prev) => ({
                            ...prev,
                            state: 'uninterpreted',
                          }));
                        } else if (resTargetRestriction.state === 'uninterpreted') {
                          setResTargetRestriction((prev) => ({
                            ...prev,
                            state: 'bounded',
                            interpretation_id: prev.interpretation_id ?? newActionKey(),
                          }));
                        }
                      }}
                    >
                      <option value="apply">Apply Interpreted Rules (Unblock Eligible Lots)</option>
                      <option value="audit_review">
                        Audit Review Only (Keep Uninterpreted &amp; Blocked)
                      </option>
                    </select>
                  </div>
                </div>

                {resKind === 'apply' && (
                  <>
                    <div className="s2-grid-2">
                      <div className="form-group">
                        <label className="form-label">Resolved State</label>
                        <select
                          className="form-control"
                          value={resTargetRestriction.state}
                          onChange={(e) => {
                            const nextState = e.target.value as BoundedRestriction['state'];
                            setResTargetRestriction((prev) =>
                              nextState === 'unrestricted'
                                ? emptyRestriction()
                                : {
                                    ...prev,
                                    state: nextState,
                                    interpretation_id: prev.interpretation_id ?? newActionKey(),
                                  },
                            );
                          }}
                        >
                          <option value="unrestricted">Unrestricted (General Pool)</option>
                          <option value="bounded">Bounded (Scoped by Event / Unit / Use)</option>
                        </select>
                      </div>
                      {resTargetRestriction.state === 'bounded' && (
                        <div className="form-group">
                          <label className="form-label">Source Condition Reference</label>
                          <input
                            className="form-control"
                            value={resTargetRestriction.source_condition_reference ?? ''}
                            onChange={(e) =>
                              setResTargetRestriction((prev) => ({
                                ...prev,
                                source_condition_reference: e.target.value || null,
                              }))
                            }
                          />
                        </div>
                      )}
                    </div>

                    {resTargetRestriction.state === 'bounded' && (
                      <div className="s2-override-box">
                        <div className="s2-kpi-strip">
                          {ALLOWED_USE_CHOICES.map((choice) => {
                            const active = resTargetRestriction.allowed_uses.includes(choice.value);
                            return (
                              <label key={choice.value} className="s2-check-row">
                                <input
                                  type="checkbox"
                                  checked={active}
                                  onChange={(e) =>
                                    setResTargetRestriction((prev) => ({
                                      ...prev,
                                      allowed_uses: e.target.checked
                                        ? [...prev.allowed_uses, choice.value]
                                        : prev.allowed_uses.filter((u) => u !== choice.value),
                                    }))
                                  }
                                />
                                {choice.label}
                              </label>
                            );
                          })}
                        </div>
                        <div className="s2-grid-2">
                          <SearchableRecordPicker
                            id="da-res-ev-picker"
                            label="Scoped Event (optional)"
                            valueId={resTargetRestriction.event_ids[0] ?? ''}
                            options={candidates.eventOptions}
                            onSelect={(opt) =>
                              setResTargetRestriction((prev) => ({
                                ...prev,
                                event_ids: opt?.id ? [opt.id] : [],
                              }))
                            }
                          />
                          <SearchableRecordPicker
                            id="da-res-unit-picker"
                            label="Scoped Requesting Unit (optional)"
                            valueId={resTargetRestriction.requesting_unit_ids[0] ?? ''}
                            options={candidates.requestingUnitOptions}
                            onSelect={(opt) =>
                              setResTargetRestriction((prev) => ({
                                ...prev,
                                requesting_unit_ids: opt?.id ? [opt.id] : [],
                              }))
                            }
                          />
                        </div>
                      </div>
                    )}
                  </>
                )}

                <div className="form-group">
                  <label className="form-label">Signed Resolution Justification</label>
                  <input
                    className="form-control"
                    value={resReason}
                    onChange={(e) => setResReason(e.target.value)}
                    placeholder="Document chapter legal/coordinator sign-off..."
                  />
                </div>

                <Stage2EvidenceUploader
                  chapterId={chapterId}
                  purpose="donor_restriction_resolution"
                  recordId={selectedDa.da_id}
                  recordLabel={`${selectedDa.reference ?? selectedDa.donor_name} Resolution`}
                  selectedBinding={resEvidence}
                  onSelectBinding={setResEvidence}
                />

                <label className="s2-check-row">
                  <input
                    type="checkbox"
                    checked={resConfirmed}
                    onChange={(e) => setResConfirmed(e.target.checked)}
                  />
                  I confirm the signed restriction interpretation paper matches this resolution.
                </label>

                <div className="s2-action-bar">
                  <button
                    type="button"
                    className="btn-batcave-primary p02-compact-btn"
                    disabled={
                      !canResolveRestriction ||
                      busy ||
                      !resLineId ||
                      !resReason.trim() ||
                      !resEvidence ||
                      !resConfirmed
                    }
                    title={actionBlockReason(chapterAccess, 'da.restriction_resolve') ?? undefined}
                    onClick={() =>
                      void runDaAction(
                        'resolveDonationRestriction',
                        () =>
                          resolveDonationRestriction(chapterId, selectedDa.da_id, {
                            expected_version: selectedDa.version,
                            expected_material_version: selectedDa.material_version,
                            da_line_id: resLineId,
                            resolution_kind: resKind,
                            reason: resReason.trim(),
                            restrictions:
                              resKind === 'audit_review'
                                ? {
                                    ...emptyRestriction(),
                                    state: 'uninterpreted',
                                    source_condition_reference:
                                      resTargetRestriction.source_condition_reference?.trim() ||
                                      selectedDa.lines.find((l) => l.line_id === resLineId)
                                        ?.restrictions.source_condition_reference ||
                                      'Uninterpreted donor condition under review',
                                  }
                                : normalizeDonationRestriction(resTargetRestriction, true),
                            evidence: resEvidence!,
                            signed_at: nowUtcInstant(),
                            confirm_paper_matches: true,
                          }),
                        'Recorded signed donor condition resolution.',
                      )
                    }
                  >
                    Save Condition Resolution
                  </button>
                </div>
              </div>
            )}
          </div>
        )}
            </section>

            {selectedDa && (
              <Stage2AuditPanels
                recordId={selectedDa.da_id}
                title={selectedDa.reference ?? 'Draft Donation Record'}
                recordVersion={selectedDa.version}
                history={history.map((h, i) => ({
                  id: `${h.version}-${i}`,
                  version: h.version,
                  materialVersion: h.material_version,
                  action: h.action,
                  fromStatus: null,
                  toStatus: h.status,
                  actorName: h.actor_id.slice(0, 8),
                  occurredAt: h.committed_at,
                  reason: h.reason,
                }))}
                related={related.map((r) => ({
                  kind: r.resource_kind,
                  id: r.resource_id,
                  reference: r.resource_id.slice(0, 12),
                  state: 'linked',
                  lineRef: r.da_line_id,
                }))}
                onRefreshAudit={() => loadDetail(selectedDa.da_id)}
                onLoadVersion={(v) => readDonationVersion(chapterId, selectedDa.da_id, v)}
                onLoadPrintHtml={() => printDonation(chapterId, selectedDa.da_id)}
                onOpenRelated={(kind) => {
                  if (
                    (kind === 'receiving_report' || kind === 'receiving_discrepancy') &&
                    canEnterWorkflowTab(chapterAccess, 'receiving_discrepancies', chapterId) === 'allowed'
                  ) {
                    onNavigateTab('receiving_discrepancies');
                  } else if (
                    kind === 'stock_lot' &&
                    canEnterWorkflowTab(chapterAccess, 'stock', chapterId) === 'allowed'
                  ) {
                    onNavigateTab('stock');
                  }
                }}
                recoveryOperations={[
                  { value: 'createDonation', label: 'Create Donation Draft' },
                  { value: 'acknowledgeDonation', label: 'Sign & Acknowledge Donation' },
                  { value: 'resolveDonationRestriction', label: 'Resolve Donor Conditions' },
                ]}
                onLookupByActionKey={(op, key) =>
                  findDonationOperation(chapterId, op as DonationMutationName, key)
                }
                onLookupByOperationId={(opId) => readDonationOperation(chapterId, opId)}
                recentOperationHint={lastOpHint}
              />
            )}
          </>
        )}

        {/* Tab 2: Draft Donation Form */}
        {viewTab === 'draft' && (
          <section className="p03-card surface-card form-stack">
            <div className="p03-card-header-row">
              <h3 className="p03-section-title">
                {editingDaId ? 'Edit Draft Donation' : 'Create In-Kind Donation Draft'}
              </h3>
              <button
                type="button"
                className="btn-batcave-secondary p02-compact-btn"
                onClick={() => {
                  setEditingDaId(null);
                  setDonorName('');
                  setLines([emptyDaLine()]);
                  memoryDraftStore.clearDraft(userId, chapterId, formKey);
                }}
              >
                New Blank Draft
              </button>
            </div>

        <form onSubmit={(e) => void handleSaveDraft(e)} className="s2-form-stack">
          <div className="form-group">
            <label className="form-label">Donor / Sponsor Name</label>
            <input
              className="form-control"
              required
              value={donorName}
              onChange={(e) => setDonorName(e.target.value)}
            />
          </div>

          {lines.map((line, idx) => (
            <div key={line.key} className="s2-line-card">
              <div className="s2-line-head">
                <strong>Donation Line #{idx + 1}</strong>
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
                <SearchableRecordPicker
                  id={`da-line-var-${line.key}`}
                  label="Variant"
                  valueId={line.variant_id}
                  options={candidates.variantOptions}
                  onSelect={(opt) =>
                    setLines((prev) =>
                      prev.map((l) =>
                        l.key === line.key
                          ? {
                              ...l,
                              variant_id: opt?.id ?? '',
                              unit_id: opt?.meta.default_unit_id ?? l.unit_id,
                            }
                          : l,
                      ),
                    )
                  }
                  required
                />
                <SearchableRecordPicker
                  id={`da-line-unit-${line.key}`}
                  label="Unit"
                  valueId={line.unit_id}
                  options={candidates.unitOptions}
                  onSelect={(opt) =>
                    setLines((prev) =>
                      prev.map((l) => (l.key === line.key ? { ...l, unit_id: opt?.id ?? '' } : l)),
                    )
                  }
                  required
                />
                <div className="form-group">
                  <label className="form-label">Pledged Quantity</label>
                  <input
                    className="form-control"
                    required
                    value={line.pledged_quantity}
                    onChange={(e) =>
                      setLines((prev) =>
                        prev.map((l) =>
                          l.key === line.key ? { ...l, pledged_quantity: e.target.value } : l,
                        ),
                      )
                    }
                  />
                </div>
              </div>

              <div className="s2-grid-3">
                <div className="form-group">
                  <label className="form-label">Valuation Kind</label>
                  <select
                    className="form-control"
                    value={line.valuation_kind}
                    onChange={(e) =>
                      setLines((prev) =>
                        prev.map((l) =>
                          l.key === line.key
                            ? { ...l, valuation_kind: e.target.value as 'declared' | 'estimated' }
                            : l,
                        ),
                      )
                    }
                  >
                    <option value="declared">Donor Declared Value</option>
                    <option value="estimated">Chapter Estimated Value</option>
                  </select>
                </div>
                <div className="form-group">
                  <label className="form-label">Unit Value (PHP)</label>
                  <input
                    className="form-control"
                    required
                    value={line.unit_value_php}
                    onChange={(e) =>
                      setLines((prev) =>
                        prev.map((l) =>
                          l.key === line.key ? { ...l, unit_value_php: e.target.value } : l,
                        ),
                      )
                    }
                  />
                </div>
                <div className="form-group">
                  <label className="form-label">Donor Usage Condition</label>
                  <select
                    className="form-control"
                    value={line.restrictions.state}
                    onChange={(e) =>
                      setLines((prev) =>
                        prev.map((l) =>
                          l.key === line.key
                            ? {
                                ...l,
                                restrictions: {
                                  ...l.restrictions,
                                  state: e.target.value as BoundedRestriction['state'],
                                },
                              }
                            : l,
                        ),
                      )
                    }
                  >
                    <option value="unrestricted">Unrestricted (General Use)</option>
                    <option value="bounded">Scoped to Specific Use / Event</option>
                    <option value="uninterpreted">
                      Needs Review (Hold Stock Until Signed Resolution)
                    </option>
                  </select>
                </div>
              </div>

              <div className="s2-grid-2">
                <div className="form-group">
                  <label className="form-label">Condition Notes</label>
                  <input
                    className="form-control"
                    required
                    value={line.condition_notes}
                    onChange={(e) =>
                      setLines((prev) =>
                        prev.map((l) =>
                          l.key === line.key ? { ...l, condition_notes: e.target.value } : l,
                        ),
                      )
                    }
                  />
                </div>
                <div className="form-group">
                  <label className="form-label">Valuation Basis</label>
                  <input
                    className="form-control"
                    required
                    value={line.valuation_basis}
                    onChange={(e) =>
                      setLines((prev) =>
                        prev.map((l) =>
                          l.key === line.key ? { ...l, valuation_basis: e.target.value } : l,
                        ),
                      )
                    }
                  />
                </div>
              </div>

              {line.restrictions.state === 'bounded' && (
                <div className="s2-override-box">
                  <div className="s2-kpi-strip">
                    {ALLOWED_USE_CHOICES.map((choice) => {
                      const active = line.restrictions.allowed_uses.includes(choice.value);
                      return (
                        <label key={choice.value} className="s2-check-row">
                          <input
                            type="checkbox"
                            checked={active}
                            onChange={(e) =>
                              setLines((prev) =>
                                prev.map((l) =>
                                  l.key === line.key
                                    ? {
                                        ...l,
                                        restrictions: {
                                          ...l.restrictions,
                                          allowed_uses: e.target.checked
                                            ? [...l.restrictions.allowed_uses, choice.value]
                                            : l.restrictions.allowed_uses.filter(
                                                (u) => u !== choice.value,
                                              ),
                                        },
                                      }
                                    : l,
                                ),
                              )
                            }
                          />
                          {choice.label}
                        </label>
                      );
                    })}
                  </div>
                  <div className="s2-grid-2">
                    <SearchableRecordPicker
                      id={`da-line-ev-${line.key}`}
                      label="Scoped Event (optional)"
                      valueId={line.restrictions.event_ids[0] ?? ''}
                      options={candidates.eventOptions}
                      onSelect={(opt) =>
                        setLines((prev) =>
                          prev.map((l) =>
                            l.key === line.key
                              ? {
                                  ...l,
                                  restrictions: {
                                    ...l.restrictions,
                                    event_ids: opt?.id ? [opt.id] : [],
                                  },
                                }
                              : l,
                          ),
                        )
                      }
                    />
                    <SearchableRecordPicker
                      id={`da-line-unit-${line.key}`}
                      label="Scoped Requesting Unit (optional)"
                      valueId={line.restrictions.requesting_unit_ids[0] ?? ''}
                      options={candidates.requestingUnitOptions}
                      onSelect={(opt) =>
                        setLines((prev) =>
                          prev.map((l) =>
                            l.key === line.key
                              ? {
                                  ...l,
                                  restrictions: {
                                    ...l.restrictions,
                                    requesting_unit_ids: opt?.id ? [opt.id] : [],
                                  },
                                }
                              : l,
                          ),
                        )
                      }
                    />
                  </div>
                </div>
              )}

              {line.restrictions.state !== 'unrestricted' && (
                <div className="form-group">
                  <label className="form-label">Donor Condition Clause / Note</label>
                  <input
                    className="form-control"
                    value={line.restrictions.source_condition_reference ?? ''}
                    onChange={(e) =>
                      setLines((prev) =>
                        prev.map((l) =>
                          l.key === line.key
                            ? {
                                ...l,
                                restrictions: {
                                  ...l.restrictions,
                                  source_condition_reference: e.target.value || null,
                                },
                              }
                            : l,
                        ),
                      )
                    }
                  />
                </div>
              )}
            </div>
          ))}

          <div className="s2-action-bar">
            <button
              type="button"
              className="btn-batcave-secondary p02-compact-btn"
              onClick={() => setLines((prev) => [...prev, emptyDaLine()])}
            >
              + Add Donated Item
            </button>
            <button
              type="submit"
              className="btn-batcave-primary p02-compact-btn"
              disabled={!canDraft || busy}
              title={actionBlockReason(chapterAccess, 'da.draft') ?? undefined}
            >
              {editingDaId ? 'Update Draft Donation' : 'Save Draft Donation'}
            </button>
          </div>
        </form>
      </section>
        )}
      </div>
    </main>
  );
}
