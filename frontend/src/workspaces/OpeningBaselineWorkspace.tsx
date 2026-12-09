import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { actionBlockReason, formatDutyName, isActionPermitted, unwrapMutationData } from '../api/access.ts';
import { apiGet, apiGetText, apiMutate, buildQuery, ContractApiError, formatManilaTime, newActionKey } from '../api/client.ts';
import { readAuthorizedPages } from '../api/pagination.ts';
import { createReadQueue } from '../api/readQueue.ts';
import type { OfficerCandidate } from '../api/stage4Types.ts';
import type { ChapterAccessSnapshot } from '../api/types.ts';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { formatSetupStateLabel } from '../components/setupBlockerFormat.ts';
import { SearchableRecordPicker } from '../components/SearchableRecordPicker.tsx';
import { Stage2EvidenceUploader } from '../components/Stage2EvidenceUploader.tsx';
import {
  emptyEvidenceBinding,
  toWireEvidenceBinding,
} from '../components/structuredInputHelpers.ts';
import { EvidenceBindingFields } from '../components/StructuredInputRows.tsx';
import type { RealtimeStatus } from '../realtime/reverbClient.ts';
import { memoryDraftStore } from '../state/memoryDraftStore.ts';
import {
  autoBindEffectivePolicies,
  eligibleCountingOfficers,
  EMPTY_COUNTER,
  emptyIpcLine,
  evaluatePinnedPolicy,
  savedIpcInput,
  toIpcMaterial,
  type ChapterOpeningSetup,
  type IpcDraftInput,
  type IpcDraftRecord,
  type IpcLineInput,
  type IpcPolicyBindingInput,
  type IpcTeamMemberInput,
} from './openingIpcDraft.ts';

interface OpeningRecord {
  id: string;
  reference?: string | null;
  state?: string;
  status?: string;
  revision?: number;
  material_version?: number;
  ipc_id?: string;
  material?: IpcDraftRecord['material'] | { ipc_material_version: number; lines: RmLineInput[]; notes?: string | null };
  snapshot_sha256?: string | null;
  acknowledgment?: { acknowledgment_id: string } | null;
}

interface CatOption {
  id: string;
  code: string;
  material_version: number;
  description?: string;
  label?: string;
  name?: string;
  item_id?: string;
  unit_id?: string;
  quantity_scale?: number;
  custodian_id?: string | null;
}

interface IpcCountEntryInput {
  ipc_line_id: string;
  quantity: string;
  condition: 'usable' | 'damaged' | 'rejected';
  notes: string;
}

interface RmLineInput {
  ipc_line_id: string;
  accepted_quantity: string;
  damaged_quantity: string;
  rejected_quantity: string;
  accepted_value: string;
  finding_reason: string;
}

type OpeningEndpoint =
  | 'createIpc'
  | 'replaceIpc'
  | 'saveCount'
  | 'submitIpc'
  | 'authorizeIpc'
  | 'createRm'
  | 'replaceRm'
  | 'inspectRm'
  | 'matchRm'
  | 'postRm';

interface OpeningBaselineWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  notices: Readonly<Record<string, number>>;
  realtimeStatus: RealtimeStatus;
  chapterAccess: ChapterAccessSnapshot | null;
  onBackToDashboard?: () => void;
}

const OPENING_REQUIRED_ACTIONS: Record<OpeningEndpoint, string[]> = {
  createIpc: ['ipc.draft'],
  replaceIpc: ['ipc.draft'],
  saveCount: ['ipc.count'],
  submitIpc: ['ipc.draft'],
  authorizeIpc: ['ipc.authorize'],
  createRm: ['opening_rm.prepare'],
  replaceRm: ['opening_rm.prepare'],
  inspectRm: ['opening_rm.prepare'],
  matchRm: ['opening_rm.prepare', 'evidence.read'],
  postRm: ['opening_rm.post'],
};

const localTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone;

function nowLocal(): string {
  const now = new Date();
  return new Date(now.getTime() - now.getTimezoneOffset() * 60_000).toISOString().slice(0, 19);
}

function localInstant(value: string): string | null {
  return value ? new Date(value).toISOString().replace(/\.\d+Z$/, '.000000Z') : null;
}

function utcToLocalInput(value: string): string {
  if (!value) {
    return '';
  }
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) {
    return value.slice(0, 19);
  }
  return new Date(parsed.getTime() - parsed.getTimezoneOffset() * 60_000).toISOString().slice(0, 19);
}

async function readData<T>(path: string): Promise<T> {
  return (await apiGet<T>(path)).data;
}

function readOfficers(path: string) {
  return readAuthorizedPages<OfficerCandidate>(path, () => true);
}

function readCatalogue(path: string) {
  return readAuthorizedPages<CatOption>(path, () => true, { state: 'all' });
}

function useOpeningRead<T>(
  read: ReturnType<typeof createReadQueue>,
  path: string | false,
  version: number,
  load: (path: string) => Promise<T>,
) {
  const [result, setResult] = useState<{ path: string; version: number; data?: T; error?: unknown }>();

  useEffect(() => {
    if (!path) return;
    let active = true;
    void read(path, version, () => load(path)).then(
      (data) => { if (active) setResult({ path, version, data }); },
      (error: unknown) => { if (active) setResult({ path, version, error }); },
    );
    return () => { active = false; };
  }, [load, path, read, version]);

  const current = path !== false && result?.path === path ? result : undefined;
  return { data: current?.data, error: current?.error, ready: !path || (current?.version === version && !current.error) };
}

export function OpeningBaselineWorkspace({
  userId,
  chapterId,
  refreshSignal,
  notices,
  realtimeStatus,
  chapterAccess,
  onBackToDashboard,
}: OpeningBaselineWorkspaceProps) {
  const [viewTab, setViewTab] = useState<'workflow' | 'records' | 'status'>('workflow');
  const [searchQuery, setSearchQuery] = useState('');
  const formKey = 'opening_baseline_editor';

  function readSavedDraft(): {
    selectedIpcId?: string;
    selectedRmId?: string;
    actionEndpoint?: OpeningEndpoint;
    cutoffAt?: string;
    notes?: string;
    reason?: string;
    inspectionNotes?: string;
  } {
    const saved = memoryDraftStore.getDraft(userId, chapterId, formKey);
    if (!saved) {
      return {};
    }
    try {
      return JSON.parse(saved.payloadJson) as {
        selectedIpcId?: string;
        selectedRmId?: string;
        actionEndpoint?: OpeningEndpoint;
        cutoffAt?: string;
        notes?: string;
        reason?: string;
        inspectionNotes?: string;
      };
    } catch {
      return {};
    }
  }

  const initialDraft = readSavedDraft();
  const [read] = useState(() => createReadQueue());
  const [manualRefresh, setManualRefresh] = useState(0);
  const [ipcSelection, setSelectedIpcId] = useState(initialDraft.selectedIpcId);
  const [rmSelection, setSelectedRmId] = useState(initialDraft.selectedRmId);

  const [actionEndpoint, setActionEndpoint] = useState<OpeningEndpoint>(initialDraft.actionEndpoint ?? 'createIpc');
  const [reason, setReason] = useState(initialDraft.reason ?? '');

  // IPC material fields
  const [newIpc, setNewIpc] = useState<IpcDraftInput>(() => ({
    cutoffAt: initialDraft.cutoffAt ?? '',
    suspended: true,
    team: [EMPTY_COUNTER],
    policies: [],
    ipcLines: [emptyIpcLine()],
    notes: initialDraft.notes ?? '',
  }));
  const [ipcEdit, setIpcEdit] = useState<{ id: string; revision: number; draft: IpcDraftInput } | null>(null);
  const [ipcLoadAttempt, setIpcLoadAttempt] = useState(0);

  // Count / Submit / Authorize
  const [countedAt, setCountedAt] = useState(nowLocal);
  const [countCompleted, setCountCompleted] = useState(true);
  const [signedAt, setSignedAt] = useState(nowLocal);
  const [countEntries, setCountEntries] = useState<IpcCountEntryInput[]>([
    { ipc_line_id: '', quantity: '1', condition: 'usable', notes: '' },
  ]);
  const [authDuty, setAuthDuty] = useState<'CHAPTER_HEAD' | 'FINANCE'>('CHAPTER_HEAD');

  // RM fields
  const [rmDraft, setRmDraft] = useState<{ key: string; revision?: number; sourceVersion?: number; lines: RmLineInput[] }>();
  const [inspectedAt, setInspectedAt] = useState(nowLocal);
  const [techRepId, setTechRepId] = useState('');
  const [inspectionNotes, setInspectionNotes] = useState(initialDraft.inspectionNotes ?? '');
  const [acknowledgedAt, setAcknowledgedAt] = useState(nowLocal);
  const [evidenceBinding, setEvidenceBinding] = useState(emptyEvidenceBinding);

  const [exactRev, setExactRev] = useState('1');
  const [printHtml, setPrintHtml] = useState<string | null>(null);
  const [detailJson, setDetailJson] = useState<unknown>(null);
  const [opName, setOpName] = useState('postOpeningRm');
  const [lookupKey, setLookupKey] = useState('');
  const [lookupOpId, setLookupOpId] = useState('');

  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const [replayed, setReplayed] = useState(false);

  const [readsStarted, setReadsStarted] = useState(false);
  const connected = realtimeStatus === 'connected';
  const readableAccess = chapterAccess?.chapter_id !== chapterId || (realtimeStatus === 'connecting' && !readsStarted) ? null : chapterAccess;
  if (readableAccess && !readsStarted) setReadsStarted(true);
  const base = `/api/v1/chapters/${chapterId}`;
  const version = (resource: string) => refreshSignal + manualRefresh + (notices[`stage1.${resource}.changed.v1`] ?? 0);
  const canReadIpc = isActionPermitted(readableAccess, 'ipc.read');
  const canReadRm = isActionPermitted(readableAccess, 'opening_rm.read');
  const canReadCatalogue = isActionPermitted(readableAccess, 'catalogue.read');
  const baselineRead = useOpeningRead(read, isActionPermitted(readableAccess, 'stock.read') && `${base}/opening-baseline`, version('opening-baseline'), readData<unknown>);
  const ipcList = useOpeningRead(read, canReadIpc && `${base}/ipcs?limit=25`, version('ipc'), readData<OpeningRecord[]>);
  const rmList = useOpeningRead(read, canReadRm && `${base}/opening-rms?limit=25`, version('opening-rm'), readData<OpeningRecord[]>);
  const baseline = baselineRead.data;
  const ipcs = ipcList.data ?? [];
  const rms = rmList.data ?? [];
  const selectedIpcId = ipcSelection ?? ipcs[0]?.id ?? '';
  const selectedRmId = rmSelection ?? rms[0]?.id ?? '';
  if (ipcSelection === undefined && selectedIpcId) setSelectedIpcId(selectedIpcId);
  if (rmSelection === undefined && selectedRmId) setSelectedRmId(selectedRmId);

  const officers = useOpeningRead(read, isActionPermitted(readableAccess, 'candidates.read') && (actionEndpoint === 'inspectRm' || isActionPermitted(readableAccess, 'ipc.draft')) && `${base}/candidates/officers`, version('chapter-setup'), readOfficers);
  const openingSetupPath = canReadIpc
    ? actionEndpoint === 'replaceIpc' && selectedIpcId
      ? `${base}/opening-setup${buildQuery({ ipc_id: selectedIpcId })}`
      : `${base}/opening-setup`
    : false;
  const openingSetupRead = useOpeningRead(read, openingSetupPath, version('chapter-setup'), readData<ChapterOpeningSetup>);
  const rawOpeningSetup = openingSetupRead.data;
  const openingSetup = rawOpeningSetup && !Array.isArray(rawOpeningSetup) && Array.isArray(rawOpeningSetup.prerequisites)
    ? rawOpeningSetup
    : null;
  const items = useOpeningRead(read, canReadCatalogue && `${base}/catalogue/items`, version('catalogue-item'), readCatalogue);
  const variants = useOpeningRead(read, canReadCatalogue && `${base}/catalogue/variants`, version('catalogue-variant'), readCatalogue);
  const units = useOpeningRead(read, canReadCatalogue && `${base}/catalogue/units`, version('catalogue-unit'), readCatalogue);
  const locations = useOpeningRead(read, canReadCatalogue && `${base}/catalogue/locations`, version('catalogue-location'), readCatalogue);
  const catItems = items.data ?? [];
  const catVariants = variants.data ?? [];
  const catUnits = units.data ?? [];
  const catLocations = locations.data ?? [];
  const ipcDetailPath = canReadIpc && selectedIpcId ? `${base}/ipcs/${selectedIpcId}` : false;
  const rmDetailPath = canReadRm && selectedRmId ? `${base}/opening-rms/${selectedRmId}` : false;
  const ipcDetailVersion = version('ipc') + ipcLoadAttempt;
  const rmDetailVersion = version('opening-rm');
  const ipcDetail = useOpeningRead(read, ipcDetailPath, ipcDetailVersion, readData<IpcDraftRecord & OpeningRecord>);
  const rmDetail = useOpeningRead(read, rmDetailPath, rmDetailVersion, readData<OpeningRecord>);

  const isRmAction = ['replaceRm', 'inspectRm', 'matchRm', 'postRm'].includes(actionEndpoint);
  const selectedRm = rmDetail.data ?? rms.find(({ id }) => id === selectedRmId);
  const sourceIpcId = isRmAction ? selectedRm?.ipc_id : selectedIpcId;
  const listedIpc = ipcDetail.data?.id === sourceIpcId ? ipcDetail.data : ipcs.find(({ id }) => id === sourceIpcId);
  const linkedIpc = useOpeningRead(read, canReadIpc && isRmAction && Boolean(sourceIpcId) && !listedIpc
    ? `${base}/ipcs/${sourceIpcId}` : false, version('ipc'), readData<OpeningRecord>);
  const sourceIpc = canReadIpc ? listedIpc ?? linkedIpc.data : undefined;
  const currentRecord = isRmAction ? selectedRm : sourceIpc;
  const expectedRevision = currentRecord?.revision;
  const materialVersion = currentRecord?.material_version;
  const ipcMaterialVersion = sourceIpc?.material_version;
  const snapshotSha256 = selectedRm?.snapshot_sha256;
  const acknowledgmentId = selectedRm?.acknowledgment?.acknowledgment_id;
  const sourceLines = sourceIpc?.material && 'count_team' in sourceIpc.material ? sourceIpc.material.lines : [];
  const rmDraftKey = actionEndpoint === 'replaceRm' ? selectedRmId : selectedIpcId;
  const savedRmMaterial = actionEndpoint === 'replaceRm' ? selectedRm?.material : undefined;
  const savedReceipt = savedRmMaterial && 'ipc_material_version' in savedRmMaterial ? savedRmMaterial : undefined;
  const currentRmDraft = rmDraft?.key === rmDraftKey ? rmDraft : undefined;
  const savedRmLines = currentRmDraft?.lines ?? savedReceipt?.lines ?? [];
  const savedRmByLine = new Map(savedRmLines.map((line) => [line.ipc_line_id, line]));
  const rmLines = actionEndpoint === 'createRm' || actionEndpoint === 'replaceRm' ? sourceLines.map(({ line_id }) => {
    const saved = savedRmByLine.get(line_id);
    return {
      ipc_line_id: line_id,
      accepted_quantity: saved?.accepted_quantity ?? '0',
      damaged_quantity: saved?.damaged_quantity ?? '0',
      rejected_quantity: saved?.rejected_quantity ?? '0',
      accepted_value: saved?.accepted_value ?? '0.00',
      finding_reason: saved?.finding_reason ?? '',
    };
  }) : [];
  const catalogueItems = new Map(catItems.map((item) => [item.id, item]));
  const catalogueVariants = new Map(catVariants.map((variant) => [variant.id, variant]));
  const catalogueLocations = new Map(catLocations.map((location) => [location.id, location]));
  const printedLocations = useOpeningRead(read, canReadIpc && !canReadCatalogue && sourceIpc
    ? `${base}/ipcs/${sourceIpc.id}/print` : false, version('ipc'), apiGetText);
  const printedLocationNames = useMemo(() => {
    if (!printedLocations.data) return new Map<string, string>();
    const document = new DOMParser().parseFromString(printedLocations.data, 'text/html');
    return new Map(Array.from(document.querySelectorAll<HTMLTableCellElement>('td[data-location-id]'),
      (cell) => [cell.dataset.locationId ?? '', cell.textContent?.trim() ?? '']));
  }, [printedLocations.data]);
  const lineOptions = sourceLines.map((line) => {
    const variant = catalogueVariants.get(line.variant_id);
    const location = catalogueLocations.get(line.location_id);
    return {
      id: line.line_id,
      quantity: line.counted_quantity,
      label: [catalogueItems.get(line.item_id)?.description,
        variant?.label || variant?.code || line.historical_variant_label || 'Item',
        location?.name || location?.code || printedLocationNames?.get(line.location_id) || 'Saved location', line.condition, line.provenance_reference]
        .filter(Boolean).join(' / '),
    };
  });
  const lineLabels = new Map(lineOptions.map(({ id, label }) => [id, label]));
  const postingAttempt = useRef<{ path: string; body: Record<string, unknown>; key: string }>(null);
  const [reviewedRecord, setReviewedRecord] = useState<OpeningRecord>();
  const [editedRevision, setEditedRevision] = useState<{ id: string; revision: number }>();
  const changedWhileEditing = editedRevision?.id === currentRecord?.id
    && editedRevision?.revision !== undefined && editedRevision.revision !== expectedRevision;
  const receiptChangedWhileEditing = actionEndpoint === 'replaceRm' && currentRmDraft
    && (currentRmDraft.revision !== expectedRevision || currentRmDraft.sourceVersion !== ipcMaterialVersion);
  const stale = changedWhileEditing || receiptChangedWhileEditing
    || (actionEndpoint === 'replaceIpc' && ipcEdit?.id === selectedIpcId && ipcDetail.ready && ipcDetail.data?.revision !== ipcEdit.revision)
    || error instanceof ContractApiError && ['version_conflict', 'snapshot_stale'].includes(error.code);

  const reads = [baselineRead, ipcList, rmList, officers, openingSetupRead, items, variants, units, locations, ipcDetail, rmDetail, linkedIpc, printedLocations];

  const editingIpc = actionEndpoint === 'replaceIpc';
  const preparingIpc = actionEndpoint === 'createIpc' || editingIpc;
  const loadedIpc = editingIpc && canReadIpc && ipcEdit?.id === selectedIpcId ? ipcEdit : null;
  const ipcDraft = loadedIpc?.draft ?? newIpc;
  const { cutoffAt, suspended, team, policies, ipcLines } = ipcDraft;
  const cutoffDirtyRef = useRef(false);
  useEffect(() => {
    cutoffDirtyRef.current = false;
  }, [chapterId]);
  useEffect(() => {
    if (!openingSetup || actionEndpoint !== 'createIpc') {
      return;
    }
    const autoPolicies = autoBindEffectivePolicies(openingSetup);
    setNewIpc((current) => {
      let nextPolicies = current.policies;
      for (const candidate of autoPolicies) {
        if (!nextPolicies.some((p) => p.setting_key === candidate.setting_key && p.policy_id.trim() !== '')) {
          nextPolicies = [...nextPolicies, candidate];
        }
      }
      const nextCutoff = !cutoffDirtyRef.current && openingSetup.approved_cutoff_at
        ? openingSetup.approved_cutoff_at
        : current.cutoffAt;
      if (nextPolicies === current.policies && nextCutoff === current.cutoffAt) {
        return current;
      }
      return { ...current, policies: nextPolicies, cutoffAt: nextCutoff };
    });
  }, [actionEndpoint, openingSetup]);
  const ipcLoadFailure = ipcDetail.error ? { id: selectedIpcId, error: ipcDetail.error } : null;
  const usesIpc = actionEndpoint !== 'createIpc' && !isRmAction;
  const evidenceRecordId = actionEndpoint === 'submitIpc' ? selectedIpcId :
    actionEndpoint === 'matchRm' ? selectedRmId : '';
  const evidenceVersion = version('paper-evidence');
  const evidenceReadKey = `${evidenceRecordId}:${evidenceVersion}`;
  const [reconciledEvidence, setReconciledEvidence] = useState('');
  const markEvidenceReady = useCallback(() => setReconciledEvidence(evidenceReadKey), [evidenceReadKey]);
  const pendingRead = reads.some((result) => !result.ready && !result.error);
  const requiredReadFailed =
    (usesIpc && (ipcList.error || ipcDetail.error)) ||
    (isRmAction && (rmList.error || rmDetail.error || linkedIpc.error)) ||
    (actionEndpoint === 'postRm' && baselineRead.error);
  const opBlockReason = actionBlockReason(chapterAccess, ...OPENING_REQUIRED_ACTIONS[actionEndpoint]) ??
    (!connected ? 'Waiting for the connection and chapter permissions to recover.' : null) ??
    (pendingRead || requiredReadFailed ? 'Waiting for current opening inventory data. Use Refresh to retry a failed read.' : null) ??
    (evidenceRecordId && reconciledEvidence !== evidenceReadKey ? 'Waiting for current evidence choices. Use Refresh to retry a failed read.' : null);
  const officerOptions = officers.data?.map((officer) => ({
    id: officer.user_id,
    label: officer.display_name + ' / ' + officer.public_id,
  })) ?? [];
  const officerLabels = new Map(officerOptions.map(({ id, label }) => [id, label]));
  const eligibleCounters = eligibleCountingOfficers(openingSetup, policies);
  const counterOptions = openingSetup
    ? eligibleCounters.map((officer) => ({
        id: officer.user_id,
        label: `${officer.display_name} (${officer.duties.map(formatDutyName).join(', ')}) / ${officer.public_id}`,
      }))
    : officerOptions;
  const counterLabels = new Map(counterOptions.map(({ id, label }) => [id, label]));
  const missingOfficer = (id: string) => Boolean(officers.data && id && !officerLabels.has(id));
  const ineligibleCounter = (id: string) => Boolean(id && ((openingSetup && !counterLabels.has(id)) || missingOfficer(id)));
  const policyEvaluations = openingSetup
    ? openingSetup.prerequisites.map((prereq) => ({
        prereq,
        evaluation: evaluatePinnedPolicy(policies, prereq),
      }))
    : [];
  const missingLocationCustodian = (line: IpcLineInput) => {
    if (!line.location_id) return false;
    const loc = catLocations.find((l) => l.id === line.location_id);
    return Boolean(loc?.custodian_id && !line.regular_custodian_ids.includes(loc.custodian_id));
  };
  const ipcBlockReason = (() => {
    if (!preparingIpc) return null;
    if (editingIpc && !loadedIpc) return 'Load the selected count form before saving.';
    if (!officers.data) return 'Chapter officer choices are unavailable.';
    if (policyEvaluations.some(({ evaluation }) => evaluation.status === 'pinned_invalid')) {
      return 'Review and replace or remove invalid pinned policy bindings before saving.';
    }
    if (team.some((member) => ineligibleCounter(member.user_id))) {
      return 'Replace or remove ineligible count team members before saving.';
    }
    if (ipcLines.some((line) => line.regular_custodian_ids.some(missingOfficer))) {
      return 'Replace or remove unavailable custodians before saving.';
    }
    if (ipcLines.some(missingLocationCustodian)) {
      return 'Each line at a custodial location must include its approved location custodian.';
    }
    return null;
  })();
  const recordBlockReason = (() => {
    if (reviewedRecord && (editingIpc || actionEndpoint === 'replaceRm')) return 'Load the current material before making a replacement.';
    if (stale) return 'Review the current record before trying again.';
    if (!preparingIpc && !currentRecord) return 'Select the record for this action.';
    if (isRmAction && !sourceIpc) return 'The linked count form is unavailable.';
    if ((actionEndpoint === 'createRm' || actionEndpoint === 'replaceRm') && !rmLines.length) {
      return 'Add count lines to the linked count form before preparing the receipt.';
    }
    if (actionEndpoint === 'inspectRm' && missingOfficer(techRepId)) return 'Select a current chapter officer.';
    if (actionEndpoint === 'matchRm' && !snapshotSha256) return 'Record the physical inspection before matching evidence.';
    if (actionEndpoint === 'postRm' && !acknowledgmentId) return 'Match the signed inspection document before posting.';
    if ((actionEndpoint === 'submitIpc' || actionEndpoint === 'matchRm') && !evidenceBinding.evidence_id) {
      return 'Select the signed document to continue.';
    }
    return null;
  })();
  const submitBlockReason = opBlockReason ?? ipcBlockReason ?? recordBlockReason;

  const currentIpc = ipcDetail.data;
  if (editingIpc && ipcDetail.ready && currentIpc && ipcEdit?.id !== currentIpc.id) {
    setIpcEdit({ id: currentIpc.id, revision: currentIpc.revision, draft: savedIpcInput(currentIpc.material) });
  }

  function updateIpcDraft(update: (draft: IpcDraftInput) => Partial<IpcDraftInput>) {
    if (editingIpc) {
      setIpcEdit((current) => current && { ...current, draft: { ...current.draft, ...update(current.draft) } });
    } else {
      setNewIpc((current) => ({ ...current, ...update(current) }));
    }
  }

  function resetIpcEdit() {
    setIpcEdit(null);
  }

  function selectIpc(id: string) {
    if (id === selectedIpcId) return;
    resetIpcEdit();
    if (!isRmAction) {
      setEvidenceBinding(emptyEvidenceBinding());
      setEditedRevision(undefined);
      setReviewedRecord(undefined);
      setError(null);
    }
    setCountEntries([{ ipc_line_id: '', quantity: '1', condition: 'usable', notes: '' }]);
    setSelectedIpcId(id);
  }

  function selectRm(id: string) {
    if (id === selectedRmId) return;
    if (isRmAction) {
      setEvidenceBinding(emptyEvidenceBinding());
      setEditedRevision(undefined);
      setReviewedRecord(undefined);
      setError(null);
    }
    setSelectedRmId(id);
  }

  function updateRmLines(update: (lines: RmLineInput[]) => RmLineInput[]) {
    setRmDraft({
      key: rmDraftKey,
      revision: currentRmDraft ? currentRmDraft.revision : expectedRevision,
      sourceVersion: currentRmDraft ? currentRmDraft.sourceVersion : ipcMaterialVersion,
      lines: update(rmLines),
    });
  }

  function updateTeamMember(idx: number, patch: Partial<IpcTeamMemberInput>) {
    updateIpcDraft((draft) => ({
      team: draft.team.map((member, i) => i === idx ? { ...member, ...patch } : member),
    }));
  }

  function parkDraftInMemory() {
    memoryDraftStore.saveDraft({
      userId,
      chapterId,
      formKey,
      label: `Opening (${actionEndpoint})`,
      baseVersion: expectedRevision ?? null,
      pendingActionKey: null,
      payloadJson: JSON.stringify({
        selectedIpcId,
        selectedRmId,
        actionEndpoint,
        cutoffAt,
        notes: ipcDraft.notes,
        reason,
        inspectionNotes,
      }),
    });
    setStatusMessage('Opening inventory changes saved as a temporary draft for this session.');
  }

  function bindOrReplacePolicy(settingKey: IpcPolicyBindingInput['setting_key'], binding: IpcPolicyBindingInput | null) {
    updateIpcDraft((draft) => {
      const remaining = draft.policies.filter((p) => p.setting_key !== settingKey);
      return {
        policies: binding ? [...remaining, binding] : remaining,
      };
    });
  }

  function updateIpcLine(idx: number, patch: Partial<IpcLineInput>) {
    updateIpcDraft((draft) => {
      let autoCustodianId: string | null = null;
      const nextLines = draft.ipcLines.map((row, i) => {
        if (i !== idx) {
          return row;
        }
        const next = { ...row, ...patch };
        if (patch.variant_id) {
          const v = catVariants.find((x) => x.id === patch.variant_id);
          if (v) {
            next.variant_material_version = String(v.material_version);
            if (v.item_id) {
              next.item_id = v.item_id;
            }
            if (v.unit_id) {
              next.unit_id = v.unit_id;
              const u = catUnits.find((ux) => ux.id === v.unit_id);
              if (u) {
                next.unit_material_version = String(u.material_version);
                next.quantity_scale = String(u.quantity_scale ?? v.quantity_scale ?? 0);
              }
            }
            if (!next.historical_variant_label && v.label) {
              next.historical_variant_label = v.label;
            }
          }
        }
        if (patch.location_id !== undefined) {
          const prevLoc = catLocations.find((l) => l.id === row.location_id);
          const loc = catLocations.find((l) => l.id === patch.location_id);
          if (loc) {
            next.location_material_version = String(loc.material_version);
            const prevCustodian = prevLoc?.custodian_id ?? null;
            if (loc.custodian_id) {
              autoCustodianId = loc.custodian_id;
              const retained = row.regular_custodian_ids.filter(
                (id) => id !== loc.custodian_id && id !== prevCustodian,
              );
              next.regular_custodian_ids = [loc.custodian_id, ...retained];
            } else if (prevCustodian) {
              next.regular_custodian_ids = row.regular_custodian_ids.filter((id) => id !== prevCustodian);
            }
          }
        }
        return next;
      });
      const nextTeam = autoCustodianId
        ? draft.team.map((member) =>
            member.user_id === autoCustodianId ? { ...member, regular_custodian: true } : member,
          )
        : draft.team;
      return { ipcLines: nextLines, team: nextTeam };
    });
  }

  function buildRmMaterialPayload() {
    return {
      ipc_material_version: ipcMaterialVersion,
      lines: rmLines.map((l) => ({
        ipc_line_id: l.ipc_line_id.trim(),
        accepted_quantity: l.accepted_quantity.trim() || null,
        damaged_quantity: l.damaged_quantity.trim() || null,
        rejected_quantity: l.rejected_quantity.trim() || null,
        accepted_value: l.accepted_value.trim() || null,
        finding_reason: l.finding_reason.trim() || null,
      })),
      notes: savedReceipt?.notes ?? null,
    };
  }

  function buildOpeningBody(): Record<string, unknown> {
    const rev = expectedRevision;
    const matVer = materialVersion;
    const ipcMatVer = ipcMaterialVersion;

    const preparedIpcMaterial = () => {
      const nonEmptyLines = ipcDraft.ipcLines.filter(
        (l) => l.item_id || l.variant_id || l.location_id || l.counted_quantity || l.unit_value || l.valuation_basis,
      );
      return toIpcMaterial({ ...ipcDraft, ipcLines: nonEmptyLines });
    };

    switch (actionEndpoint) {
      case 'createIpc':
        return { material: preparedIpcMaterial() };
      case 'replaceIpc':
        return { expected_revision: loadedIpc?.revision, reason: reason.trim() || null, material: preparedIpcMaterial() };
      case 'saveCount':
        return {
          expected_revision: rev,
          material_version: matVer,
          counted_at: localInstant(countedAt),
          completed: countCompleted,
          signed_at: countCompleted ? localInstant(signedAt) : null,
          entries: countEntries.map((e) => ({
            ipc_line_id: e.ipc_line_id.trim(),
            quantity: e.quantity.trim() || null,
            condition: e.condition,
            notes: e.notes.trim() || null,
          })),
        };
      case 'submitIpc':
        return { expected_revision: rev, material_version: matVer, signed_ipc: toWireEvidenceBinding(evidenceBinding) };
      case 'authorizeIpc':
        return { expected_revision: rev, material_version: matVer, duty: authDuty, signed_at: localInstant(signedAt) };
      case 'createRm':
        return { ipc_id: selectedIpcId.trim(), material: buildRmMaterialPayload() };
      case 'replaceRm':
        return { expected_revision: rev, reason: reason.trim() || null, material: buildRmMaterialPayload() };
      case 'inspectRm':
        return {
          expected_revision: rev,
          ipc_material_version: ipcMatVer,
          inspected_at: localInstant(inspectedAt),
          technical_representative_id: techRepId.trim() || null,
          inspection_notes: inspectionNotes.trim(),
        };
      case 'matchRm':
        return {
          expected_revision: rev,
          material_version: matVer,
          snapshot_sha256: snapshotSha256,
          bytes: toWireEvidenceBinding(evidenceBinding),
          acknowledged_at: localInstant(acknowledgedAt),
        };
      case 'postRm':
        return {
          expected_revision: rev,
          material_version: matVer,
          ipc_material_version: ipcMatVer,
          acknowledgment_id: acknowledgmentId,
        };
    }
  }

  async function runOpeningAction(e: React.FormEvent) {
    e.preventDefault();
    if (busy || submitBlockReason) return;
    setBusy(true);
    setError(null);
    setReplayed(false);
    setStatusMessage(null);

    const base = `/api/v1/chapters/${chapterId}`;
    const targetMap: Record<OpeningEndpoint, { method: 'POST' | 'PUT'; path: string }> = {
      createIpc: { method: 'POST', path: `${base}/ipcs` },
      replaceIpc: { method: 'PUT', path: `${base}/ipcs/${selectedIpcId}` },
      saveCount: { method: 'PUT', path: `${base}/ipcs/${selectedIpcId}/my-count` },
      submitIpc: { method: 'POST', path: `${base}/ipcs/${selectedIpcId}/submit` },
      authorizeIpc: { method: 'POST', path: `${base}/ipcs/${selectedIpcId}/authorizations` },
      createRm: { method: 'POST', path: `${base}/opening-rms` },
      replaceRm: { method: 'PUT', path: `${base}/opening-rms/${selectedRmId}` },
      inspectRm: { method: 'POST', path: `${base}/opening-rms/${selectedRmId}/inspection` },
      matchRm: { method: 'POST', path: `${base}/opening-rms/${selectedRmId}/evidence-match` },
      postRm: { method: 'POST', path: `${base}/opening-rms/${selectedRmId}/post` },
    };

    const target = targetMap[actionEndpoint];
    try {
      const posting = actionEndpoint === 'postRm';
      const pending = posting && postingAttempt.current?.path === target.path ? postingAttempt.current : null;
      const body = pending?.body ?? buildOpeningBody();
      const key = pending?.key ?? newActionKey();
      if (posting) postingAttempt.current = { path: target.path, body, key };
      const { result } = await apiMutate<Record<string, unknown>>(target.method, target.path, body, key);
      if (posting) postingAttempt.current = null;
      const { record, operationId } = unwrapMutationData<Partial<IpcDraftRecord> & Record<string, unknown>>(result.data);
      memoryDraftStore.clearDraft(userId, chapterId, formKey);
      setReplayed(result.replayed);
      setDetailJson(result.data);
      setLookupKey(key);
      if (operationId) {
        setLookupOpId(operationId);
      }
      if (typeof record.id === 'string' && actionEndpoint === 'createIpc') {
        setSelectedIpcId(record.id);
      }
      if (typeof record.id === 'string' && actionEndpoint === 'createRm') {
        setSelectedRmId(record.id);
      }
      if (actionEndpoint === 'replaceIpc' && record.id === selectedIpcId && record.material &&
          typeof record.revision === 'number') {
        setIpcEdit({ id: record.id, revision: record.revision, draft: savedIpcInput(record.material) });
      }
      setEditedRevision(undefined);
      setReviewedRecord(undefined);
      if (actionEndpoint === 'createRm' || actionEndpoint === 'replaceRm') setRmDraft(undefined);
      const openingActionLabels: Record<OpeningEndpoint, string> = {
        createIpc: 'Opening inventory count created',
        replaceIpc: 'Opening inventory count updated',
        saveCount: 'Physical count quantities saved',
        submitIpc: 'Opening inventory count submitted',
        authorizeIpc: 'Opening inventory count authorized',
        createRm: 'Opening receipt memo prepared',
        replaceRm: 'Opening receipt memo updated',
        inspectRm: 'Physical inspection recorded',
        matchRm: 'Signed paper receipt matched',
        postRm: 'Opening stock balances posted',
      };
      setStatusMessage(`${openingActionLabels[actionEndpoint]}. Reference: ${key}`);
      setManualRefresh((attempt) => attempt + 1);
    } catch (err) {
      if (actionEndpoint === 'postRm' && err instanceof ContractApiError && err.status < 500) {
        postingAttempt.current = null;
      }
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function reviewCurrentRecord() {
    if (!currentRecord) return;
    setBusy(true);
    try {
      const resource = isRmAction ? 'opening-rms' : 'ipcs';
      const path = `${base}/${resource}/${currentRecord.id}`;
      const reviewVersion = (isRmAction ? rmDetailVersion : ipcDetailVersion) + 1;
      const result = read(path, reviewVersion, () => readData<OpeningRecord>(path));
      setManualRefresh((attempt) => attempt + 1);
      const data = await result;
      setEditedRevision(undefined);
      setReviewedRecord(data);
      setError(null);
    } catch (err) {
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function loadOpeningRead(kind: 'ipc' | 'rm', mode: 'detail' | 'history' | 'related' | 'movements' | 'findings' | 'version' | 'print') {
    const id = kind === 'ipc' ? selectedIpcId : selectedRmId;
    if (!id) {
      return;
    }
    setError(null);
    const prefix = `/api/v1/chapters/${chapterId}/${kind === 'ipc' ? 'ipcs' : 'opening-rms'}/${id}`;
    try {
      if (mode === 'print') {
        const printPath = `${prefix}/print`;
        const html = await read(printPath, version(kind === 'ipc' ? 'ipc' : 'opening-rm'), () => apiGetText(printPath));
        setPrintHtml(html);
      } else {
        const suffix =
          mode === 'detail'
            ? ''
            : mode === 'version'
              ? `/versions/${Number.parseInt(exactRev, 10) || 1}`
              : mode === 'related'
                ? '/related'
                : `/${mode}?limit=25`;
        if (mode === 'detail') {
          const detail = kind === 'ipc' ? ipcDetail : rmDetail;
          const currentVersion = kind === 'ipc' ? ipcDetailVersion : rmDetailVersion;
          const data = detail.ready && detail.data !== undefined
            ? detail.data
            : await read(prefix, currentVersion, () => readData<unknown>(prefix));
          setDetailJson(data);
          return;
        }
        const res = await apiGet<unknown>(`${prefix}${suffix}`);
        setDetailJson(res.data);
      }
    } catch (err) {
      setError(err);
    }
  }

  async function lookupByKey(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    try {
      const res = await apiGet<unknown>(
        `/api/v1/chapters/${chapterId}/opening-actions/by-key${buildQuery({ operation_name: opName })}`,
        { 'X-Action-Key': lookupKey.trim() },
      );
      setDetailJson(res.data);
    } catch (err) {
      setError(err);
    }
  }

  async function lookupByOpId(e: React.FormEvent) {
    e.preventDefault();
    if (!lookupOpId.trim()) {
      return;
    }
    setError(null);
    try {
      const res = await apiGet<unknown>(`/api/v1/chapters/${chapterId}/opening-actions/${lookupOpId.trim()}`);
      setDetailJson(res.data);
    } catch (err) {
      setError(err);
    }
  }

  const searchNeedle = searchQuery.trim().toLowerCase();
  const filteredIpcs = searchNeedle
    ? ipcs.filter(
        (i) =>
          (i.reference ?? '').toLowerCase().includes(searchNeedle) ||
          (i.state ?? i.status ?? '').toLowerCase().includes(searchNeedle) ||
          i.id.toLowerCase().includes(searchNeedle),
      )
    : ipcs;
  const filteredRms = searchNeedle
    ? rms.filter(
        (r) =>
          (r.reference ?? '').toLowerCase().includes(searchNeedle) ||
          (r.state ?? r.status ?? '').toLowerCase().includes(searchNeedle) ||
          r.id.toLowerCase().includes(searchNeedle),
      )
    : rms;

  return (
    <main className="p03-workspace-shell">
      <div className="p03-workspace-inner">
        <header className="p03-top-header surface-card">
          <div className="p03-header-search-row">
            <div className="p03-search-input-wrap">
              <svg
                className="p03-search-icon"
                width="15"
                height="15"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
                aria-hidden="true"
              >
                <circle cx="11" cy="11" r="8" />
                <path d="m21 21-4.3-4.3" strokeLinecap="round" />
              </svg>
              <input
                id="op-search"
                className="form-control p03-search-input"
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                placeholder="Filter opening counts or receipt memos by reference or state..."
                aria-label="Filter opening counts or receipt memos"
              />
            </div>

            <div className="p03-search-meta">
              {searchQuery.trim().length > 0 && (
                <button
                  type="button"
                  className="p03-search-clear-btn"
                  onClick={() => setSearchQuery('')}
                >
                  Clear
                </button>
              )}
              <button
                type="button"
                className="p03-search-action-btn"
                onClick={() => {
                  setManualRefresh((attempt) => attempt + 1);
                }}
                disabled={pendingRead}
              >
                Refresh
              </button>
            </div>
          </div>

          <div className="p03-header-nav-row">
            <div className="p03-header-left">
              <h1 className="p03-main-title">Opening Inventory Count &amp; Receipt</h1>
            </div>
            <div className="p03-header-controls">
              <div className="p03-filter-pill-bar" role="tablist" aria-label="Opening workspace views">
                <button
                  type="button"
                  role="tab"
                  aria-selected={viewTab === 'workflow'}
                  className={`p03-filter-pill ${viewTab === 'workflow' ? 'is-active' : ''}`}
                  onClick={() => setViewTab('workflow')}
                >
                  Workflow
                </button>
                <button
                  type="button"
                  role="tab"
                  aria-selected={viewTab === 'records'}
                  className={`p03-filter-pill ${viewTab === 'records' ? 'is-active' : ''}`}
                  onClick={() => setViewTab('records')}
                >
                  Baseline &amp; Forms ({filteredIpcs.length + filteredRms.length})
                </button>
                <button
                  type="button"
                  role="tab"
                  aria-selected={viewTab === 'status'}
                  className={`p03-filter-pill ${viewTab === 'status' ? 'is-active' : ''}`}
                  onClick={() => setViewTab('status')}
                >
                  History &amp; Print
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

        <section className="p03-card surface-card form-stack" aria-label="Opening inventory context selectors">
          <div className="p03-card-header-row">
            <div>
              <h2 className="p03-section-title">Active Opening Context</h2>
              <p className="form-card-subtitle">
                Choose the opening count form and receipt memo to work with across steps.
              </p>
            </div>
            <div className="p03-chip-wrap">
              <span className="p03-version-pill">{baseline ? 'Baseline Active' : 'Pending Baseline'}</span>
            </div>
          </div>

          <div className="p03-two-col">
            <div className="form-group">
              <label className="form-label" htmlFor="ipc-sel">
                Selected Count Form ({ipcs.length})
              </label>
              <select
                id="ipc-sel"
                className="form-control"
                value={selectedIpcId}
                disabled={busy}
                onChange={(e) => selectIpc(e.target.value)}
              >
                <option value="">-- Select Count Form ({ipcs.length}) --</option>
                {ipcs.map((i) => (
                  <option key={i.id} value={i.id}>
                    {i.reference ?? 'Count Form'} ({i.state ?? i.status ?? '?'} · rev. {i.revision ?? '?'}, content v{i.material_version ?? '?'})
                  </option>
                ))}
              </select>
            </div>

            <div className="form-group">
              <label className="form-label" htmlFor="rm-sel">
                Selected Receipt Memo ({rms.length})
              </label>
              <select
                id="rm-sel"
                className="form-control"
                value={selectedRmId}
                onChange={(e) => selectRm(e.target.value)}
              >
                <option value="">-- Select Opening Receipt ({rms.length}) --</option>
                {rms.map((r) => (
                  <option key={r.id} value={r.id}>
                    {r.reference ?? 'Opening Receipt'} ({r.state ?? r.status ?? '?'} · rev. {r.revision ?? '?'}, content v{r.material_version ?? '?'})
                  </option>
                ))}
              </select>
            </div>
          </div>

          <OperationBanner
            error={error ?? reads.find((result) => result.error)?.error}
            statusMessage={statusMessage}
            replayed={replayed}
            onDismiss={() => setStatusMessage(null)}
          />
        </section>

        {viewTab === 'workflow' && (
          <div className="p02-members-grid">
            <section className="p03-card surface-card form-stack" aria-label="Record or update opening inventory">
              <h2 className="p03-section-title">
                Record or Update Opening Inventory
              </h2>

              {opBlockReason && (
                <div className="callout-banner is-warning">
                  <span className="callout-dot dot-warning" aria-hidden="true" />
                  <span>{opBlockReason}</span>
                  {loadedIpc && ipcDetail.data && ipcDetail.data.revision !== loadedIpc.revision && (
                    <button type="button" onClick={resetIpcEdit}>Replace edits with current count form</button>
                  )}
                </div>
              )}

              <form onSubmit={runOpeningAction} className="form-stack" onChange={(event) => {
                if (event.target instanceof HTMLElement && event.target.id === 'op-act') return;
                const revision = currentRecord?.revision;
                if (currentRecord && revision !== undefined) setEditedRevision((edited) => edited ?? { id: currentRecord.id, revision });
              }}>
                <div className="p03-two-col">
                  <div className="form-group">
                    <label className="form-label" htmlFor="op-act">
                      Workflow Step
                    </label>
                    <select
                      id="op-act"
                      className="form-control"
                      value={actionEndpoint}
                      disabled={busy}
                      onChange={(e) => {
                        resetIpcEdit();
                        setEvidenceBinding(emptyEvidenceBinding());
                        setEditedRevision(undefined);
                        setReviewedRecord(undefined);
                        setError(null);
                        const step = e.target.value as OpeningEndpoint;
                        if (step === 'authorizeIpc') setSignedAt(nowLocal());
                        if (step === 'inspectRm') setInspectedAt(nowLocal());
                        if (step === 'matchRm') setAcknowledgedAt(nowLocal());
                        setActionEndpoint(step);
                      }}
                    >
                      <option value="createIpc">1. Start Opening Inventory Count</option>
                      <option value="replaceIpc">Edit Opening Count Form</option>
                      <option value="saveCount">2. Enter Physical Count Quantities</option>
                      <option value="submitIpc">3. Submit Signed Count Form</option>
                      <option value="authorizeIpc">4. Authorize Count Form</option>
                      <option value="createRm">5. Prepare Opening Receipt Memo</option>
                      <option value="replaceRm">Edit Opening Receipt Memo</option>
                      <option value="inspectRm">6. Record Physical Inspection</option>
                      <option value="matchRm">7. Match Signed Receipt Document</option>
                      <option value="postRm">8. Post Opening Stock Balances</option>
                    </select>
                  </div>

                </div>

                {stale && !reviewedRecord && (
                  <button type="button" className="p02-compact-btn" disabled={busy}
                    onClick={() => void reviewCurrentRecord()}>Review current record</button>
                )}
                {recordBlockReason && <p role="status">{recordBlockReason}</p>}
                {(reviewedRecord || actionEndpoint === 'authorizeIpc') && sourceIpc && !isRmAction && (
                  <details open>
                    <summary>{sourceIpc.reference ?? 'Opening count'} (version {sourceIpc.material_version})</summary>
                    <ul>
                      {lineOptions.map(({ id, label, quantity }) => (
                        <li key={id}>{label} &middot; {quantity}</li>
                      ))}
                    </ul>
                  </details>
                )}

                {reviewedRecord && isRmAction && (
                  <details open>
                    <summary>{reviewedRecord.reference ?? 'Opening receipt'} (version {reviewedRecord.material_version})</summary>
                    <p>State: {reviewedRecord.state}</p>
                    {reviewedRecord.material && 'ipc_material_version' in reviewedRecord.material && (
                      <ul>
                        {reviewedRecord.material.lines.map((line) => (
                          <li key={line.ipc_line_id}>
                            {lineLabels.get(line.ipc_line_id)} &middot; {line.accepted_quantity} accepted, {line.damaged_quantity} damaged, {line.rejected_quantity} rejected
                          </li>
                        ))}
                      </ul>
                    )}
                  </details>
                )}
                {reviewedRecord && (editingIpc || actionEndpoint === 'replaceRm') && (
                  <button type="button" className="p02-compact-btn" onClick={() => {
                    const { id, material, revision } = reviewedRecord;
                    if (editingIpc && material && 'count_team' in material && revision !== undefined) {
                      setIpcEdit({ id, revision, draft: savedIpcInput(material) });
                    } else {
                      setRmDraft(undefined);
                    }
                    setReviewedRecord(undefined);
                  }}>Load current material and discard this record's edits</button>
                )}

                {(actionEndpoint === 'replaceIpc' || actionEndpoint === 'replaceRm') && (
                  <div className="form-group">
                    <label className="form-label" htmlFor="opening-edit-reason">Reason for Edit</label>
                    <input
                      id="opening-edit-reason"
                      className="form-control"
                      required={editingIpc}
                      value={reason}
                      onChange={(e) => setReason(e.target.value)}
                    />
                  </div>
                )}

                {editingIpc && !loadedIpc && (
                  !selectedIpcId ? <p role="status">Select the count form to edit.</p>
                    : !canReadIpc ? <p role="status">Chapter access is required to load the count form.</p>
                      : ipcLoadFailure?.id === selectedIpcId ? (
                        <>
                          <OperationBanner error={ipcLoadFailure.error} />
                          <button type="button" className="p02-compact-btn" onClick={() => {
                                                    setIpcLoadAttempt((attempt) => attempt + 1);
                          }}>Retry loading count form</button>
                        </>
                      ) : <p role="status">Loading count form…</p>
                )}

                {preparingIpc && (!editingIpc || loadedIpc) && (
                  <fieldset className="form-stack" disabled={busy} style={{ border: 0, margin: 0, minWidth: 0, padding: 0 }}>
                    {openingSetup && (
                      <div className="s2-panel form-stack" aria-label="Chapter opening setup prerequisites">
                        <div className="p04-line-top">
                          <div>
                            <strong>Opening Count Setup &amp; Prerequisites</strong>
                            <div className="s2-muted-sm">
                              {openingSetup.approved_cutoff_at
                                ? `Approved cutoff: ${formatManilaTime(openingSetup.approved_cutoff_at)} (${localTimezone})`
                                : 'No approved count cutoff configured yet. Incomplete drafts can still be saved.'}
                            </div>
                          </div>
                          {openingSetup.ready_to_submit ? (
                            <span className="s2-badge is-ready">Ready to Submit</span>
                          ) : (
                            <span className="s2-badge is-warning">Setup Incomplete (Draft Allowed)</span>
                          )}
                        </div>
                        <div className="p04-lines-list">
                          {policyEvaluations.map(({ prereq, evaluation }) => (
                            <div key={prereq.setting_key} className="p04-line-card">
                              <div className="p04-line-top">
                                <div>
                                  <strong>{prereq.label}</strong>{' '}
                                  <span className="s2-muted-sm">
                                    · Approving duty: {formatDutyName(prereq.approval_owner)}
                                  </span>
                                  <div className="s2-muted-sm">
                                    {evaluation.status === 'bound_effective' && prereq.effective
                                      ? `Bound v${prereq.effective.version} · ${prereq.effective.summary}`
                                      : evaluation.status === 'pinned_invalid'
                                        ? `${evaluation.invalidReason}. Review and replace before saving.`
                                        : evaluation.status === 'unbound_effective' && prereq.effective
                                          ? `Approved v${prereq.effective.version} available · ${prereq.effective.summary}`
                                          : `${formatSetupStateLabel(prereq.state)} — ask ${formatDutyName(prereq.approval_owner)} to record or approve before submission.`}
                                  </div>
                                </div>
                                <div className="p03-chip-wrap">
                                  <span
                                    className={`s2-badge ${
                                      evaluation.status === 'bound_effective'
                                        ? 'is-ready'
                                        : evaluation.status === 'pinned_invalid'
                                          ? 'is-danger'
                                          : 'is-warning'
                                    }`}
                                  >
                                    {evaluation.status === 'bound_effective'
                                      ? `Active v${evaluation.pinned?.version}`
                                      : evaluation.status === 'pinned_invalid'
                                        ? 'Invalid Pinned Rule'
                                        : evaluation.status === 'unbound_effective'
                                          ? 'Not Bound'
                                          : formatSetupStateLabel(prereq.state)}
                                  </span>
                                  {evaluation.status === 'pinned_invalid' && evaluation.replacement && (
                                    <button
                                      type="button"
                                      className="p02-compact-btn"
                                      onClick={() => {
                                        const rep = evaluation.replacement!;
                                        bindOrReplacePolicy(prereq.setting_key, {
                                          setting_key: prereq.setting_key,
                                          policy_id: rep.policy_id,
                                          version: String(rep.version),
                                        });
                                        if (prereq.setting_key === 'ipc_authorization' && rep.details?.cutoff_at) {
                                          cutoffDirtyRef.current = false;
                                          updateIpcDraft(() => ({ cutoffAt: rep.details.cutoff_at ?? '' }));
                                        }
                                      }}
                                    >
                                      Replace with Approved v{evaluation.replacement.version}
                                    </button>
                                  )}
                                  {evaluation.status === 'pinned_invalid' && (
                                    <button
                                      type="button"
                                      className="p02-compact-btn is-subtle-danger"
                                      onClick={() => bindOrReplacePolicy(prereq.setting_key, null)}
                                    >
                                      Clear Invalid Binding
                                    </button>
                                  )}
                                  {evaluation.status === 'unbound_effective' && prereq.effective && (
                                    <button
                                      type="button"
                                      className="p02-compact-btn"
                                      onClick={() => {
                                        const eff = prereq.effective!;
                                        bindOrReplacePolicy(prereq.setting_key, {
                                          setting_key: prereq.setting_key,
                                          policy_id: eff.policy_id,
                                          version: String(eff.version),
                                        });
                                        if (prereq.setting_key === 'ipc_authorization' && eff.details?.cutoff_at) {
                                          cutoffDirtyRef.current = false;
                                          updateIpcDraft(() => ({ cutoffAt: eff.details.cutoff_at ?? '' }));
                                        }
                                      }}
                                    >
                                      Bind Approved v{prereq.effective.version}
                                    </button>
                                  )}
                                </div>
                              </div>
                            </div>
                          ))}
                        </div>
                      </div>
                    )}

                    <div className="form-group">
                      <label className="form-label" htmlFor="opening-cutoff">
                        Count Cutoff Date &amp; Time ({localTimezone})
                      </label>
                      <input
                        id="opening-cutoff"
                        type="datetime-local"
                        step={1}
                        className="form-control"
                        value={utcToLocalInput(cutoffAt)}
                        onChange={({ target: { value } }) => {
                          cutoffDirtyRef.current = true;
                          updateIpcDraft(() => ({ cutoffAt: localInstant(value) ?? '' }));
                        }}
                      />
                    </div>
                    <label className={`p03-checkbox-row ${suspended ? 'is-checked' : ''}`}>
                      <input
                        type="checkbox"
                        className="p03-sr-checkbox"
                        checked={suspended}
                        onChange={({ target: { checked } }) => updateIpcDraft(() => ({ suspended: checked }))}
                      />
                      <span className={`p03-check-indicator ${suspended ? 'is-checked' : ''}`} aria-hidden="true">
                        ✓
                      </span>
                      <span className="p03-checkbox-main">Informal movements suspended</span>
                    </label>

                    <div className="form-stack">
                      <div className="p04-line-top">
                        <div>
                          <span className="form-label">
                            Count Team (Eligible Opening Counters)
                          </span>
                          <div className="s2-muted-sm">
                            {openingSetup?.prerequisites.find((p) => p.setting_key === 'ipc_authorization')?.effective
                              ? 'Filtered to officers with counting authority named in the active Count Authorization Rule.'
                              : 'Showing officers with opening count authority. Final team approval awaits Count Authorization Rule.'}
                          </div>
                        </div>
                        <button
                          type="button"
                          className="p02-compact-btn"
                          onClick={() => updateIpcDraft((draft) => ({ team: [...draft.team, EMPTY_COUNTER] }))}
                        >
                          + Counter
                        </button>
                      </div>
                      <div className="p04-lines-list">
                        {team.map((t, idx) => {
                          const isInvalidCounter = ineligibleCounter(t.user_id);
                          return (
                            <div key={idx} className="p04-line-card">
                              <div className="p03-two-col">
                                <div className="form-stack">
                                  {isInvalidCounter && (
                                    <div className="s2-inline-alert is-warning" role="status">
                                      <span>
                                        Counter {idx + 1} ({officerLabels.get(t.user_id) ?? 'unavailable officer'}) is not authorized for this opening count. Choose an eligible replacement or remove.
                                      </span>
                                      <button
                                        type="button"
                                        className="p02-compact-btn"
                                        onClick={() =>
                                          updateIpcDraft((draft) => ({
                                            team: draft.team.length > 1
                                              ? draft.team.filter((_, i) => i !== idx)
                                              : [EMPTY_COUNTER],
                                          }))
                                        }
                                      >
                                        Remove counter {idx + 1}
                                      </button>
                                    </div>
                                  )}
                                  <SearchableRecordPicker
                                    label={`Counter ${idx + 1}`}
                                    options={counterOptions.filter(({ id }) =>
                                      id === t.user_id || !team.some((member) => member.user_id === id))}
                                    value={counterLabels.has(t.user_id) ? t.user_id : ''}
                                    disabled={busy || (!officers.data && !openingSetup)}
                                    onSelect={(userId) => {
                                      const isCustodianOnLine = Boolean(
                                        userId && ipcLines.some((ln) => ln.regular_custodian_ids.includes(userId)),
                                      );
                                      updateTeamMember(
                                        idx,
                                        userId
                                          ? { user_id: userId, regular_custodian: isCustodianOnLine }
                                          : EMPTY_COUNTER,
                                      );
                                    }}
                                  />
                                </div>
                                <div className="form-stack">
                                  <label className={`p03-checkbox-row ${t.regular_custodian ? 'is-checked' : ''}`}>
                                    <input
                                      type="checkbox"
                                      className="p03-sr-checkbox"
                                      checked={t.regular_custodian}
                                      disabled={!t.user_id || busy}
                                      onChange={(e) => updateTeamMember(idx, { regular_custodian: e.target.checked })}
                                    />
                                    <span
                                      className={`p03-check-indicator ${t.regular_custodian ? 'is-checked' : ''}`}
                                      aria-hidden="true"
                                    >
                                      ✓
                                    </span>
                                    <span className="p03-checkbox-main">Regular Stock Custodian</span>
                                  </label>
                                  {team.length > 1 && !isInvalidCounter && (
                                    <button
                                      type="button"
                                      className="p02-compact-btn is-subtle-danger"
                                      onClick={() =>
                                        updateIpcDraft((draft) => ({
                                          team: draft.team.filter((_, i) => i !== idx),
                                        }))
                                      }
                                    >
                                      Remove Counter {idx + 1}
                                    </button>
                                  )}
                                </div>
                              </div>
                            </div>
                          );
                        })}
                      </div>
                    </div>

                    <div className="form-stack">
                      <div className="p04-line-top">
                        <span className="form-label">
                          Inventory Count Lines
                        </span>
                        <button
                          type="button"
                          className="p02-compact-btn"
                          onClick={() => {
                            const line = emptyIpcLine();
                            updateIpcDraft((draft) => ({ ipcLines: [...draft.ipcLines, line] }));
                          }}
                        >
                          + Add Count Line
                        </button>
                      </div>
                      <div className="p04-lines-list">
                        {ipcLines.map((ln, idx) => {
                          const selectedLoc = catLocations.find((l) => l.id === ln.location_id);
                          const requiredLocCustodianId = selectedLoc?.custodian_id ?? null;
                          return (
                            <div key={ln.line_id || idx} className="p04-line-card">
                              <div className="p04-line-top">
                                <span className="p03-version-pill">Count Line #{idx + 1}</span>
                                <button
                                  type="button"
                                  className="p02-compact-btn is-subtle-danger"
                                  onClick={() =>
                                    updateIpcDraft((draft) => ({
                                      ipcLines: draft.ipcLines.filter((_, i) => i !== idx),
                                    }))
                                  }
                                >
                                  Remove Line #{idx + 1}
                                </button>
                              </div>
                              <div className="p02-three-col-grid">
                                <div className="form-group">
                                  <label className="form-label">Item Variant</label>
                                  {catVariants.length > 0 ? (
                                    <select
                                      className="form-control"
                                      value={ln.variant_id}
                                      onChange={(e) => updateIpcLine(idx, { variant_id: e.target.value })}
                                    >
                                      <option value="">-- Select Variant --</option>
                                      {catVariants.map((v) => (
                                        <option key={v.id} value={v.id}>
                                          {v.code} — {v.label} (v{v.material_version})
                                        </option>
                                      ))}
                                    </select>
                                  ) : (
                                    <input
                                      className="form-control"
                                      value={ln.variant_id}
                                      onChange={(e) => updateIpcLine(idx, { variant_id: e.target.value })}
                                    />
                                  )}
                                </div>
                                <div className="form-group">
                                  <label className="form-label">Item</label>
                                  {catItems.length > 0 ? (
                                    <select
                                      className="form-control"
                                      value={ln.item_id}
                                      onChange={(e) => updateIpcLine(idx, { item_id: e.target.value })}
                                    >
                                      <option value="">-- Select Item --</option>
                                      {catItems.map((it) => (
                                        <option key={it.id} value={it.id}>
                                          {it.code} — {it.description}
                                        </option>
                                      ))}
                                    </select>
                                  ) : (
                                    <input
                                      className="form-control"
                                      value={ln.item_id}
                                      onChange={(e) => updateIpcLine(idx, { item_id: e.target.value })}
                                    />
                                  )}
                                </div>
                                <div className="form-group">
                                  <label className="form-label">Location</label>
                                  {catLocations.length > 0 ? (
                                    <select
                                      className="form-control"
                                      value={ln.location_id}
                                      onChange={(e) => updateIpcLine(idx, { location_id: e.target.value })}
                                    >
                                      <option value="">-- Select Location --</option>
                                      {catLocations.map((loc) => (
                                        <option key={loc.id} value={loc.id}>
                                          {loc.code} — {loc.name} (v{loc.material_version})
                                        </option>
                                      ))}
                                    </select>
                                  ) : (
                                    <input
                                      className="form-control"
                                      value={ln.location_id}
                                      onChange={(e) => updateIpcLine(idx, { location_id: e.target.value })}
                                    />
                                  )}
                                </div>
                              </div>

                              <div className="form-group">
                                <label className="form-label">Recorded Item Description</label>
                                <input
                                  className="form-control"
                                  placeholder="Optional description or label on paper sheet"
                                  value={ln.historical_variant_label}
                                  onChange={(e) => updateIpcLine(idx, { historical_variant_label: e.target.value })}
                                />
                              </div>

                              <div className="form-stack">
                                {requiredLocCustodianId && !ln.regular_custodian_ids.includes(requiredLocCustodianId) && (
                                  <div className="s2-inline-alert is-warning" role="status">
                                    <span>
                                      Location custodian {officerLabels.get(requiredLocCustodianId) ?? 'officer'} is required for {selectedLoc?.name}.
                                    </span>
                                    <button
                                      type="button"
                                      className="p02-compact-btn"
                                      onClick={() =>
                                        updateIpcLine(idx, {
                                          regular_custodian_ids: [requiredLocCustodianId, ...ln.regular_custodian_ids],
                                        })
                                      }
                                    >
                                      Restore Location Custodian
                                    </button>
                                  </div>
                                )}
                                <SearchableRecordPicker
                                  label={`Custodian for line ${idx + 1}`}
                                  options={officerOptions.filter(({ id }) => !ln.regular_custodian_ids.includes(id))}
                                  value=""
                                  disabled={busy || !officers.data}
                                  onSelect={(id) => {
                                    if (id) updateIpcLine(idx, { regular_custodian_ids: [...ln.regular_custodian_ids, id] });
                                  }}
                                />
                                {officers.data && ln.regular_custodian_ids.map((id, custodianIdx) => {
                                  const isUnavailable = missingOfficer(id);
                                  const label = officerLabels.get(id) ?? `Unavailable custodian ${custodianIdx + 1}`;
                                  const isLocCustodian = id === requiredLocCustodianId;
                                  return (
                                    <div className="p04-line-top" key={id}>
                                      <span>
                                        {label}
                                        {isLocCustodian ? ' (Approved Location Custodian)' : ''}
                                        {isUnavailable ? ' — unavailable in chapter, remove before saving' : ''}
                                      </span>
                                      <button
                                        type="button"
                                        className="p02-compact-btn"
                                        disabled={busy || isLocCustodian}
                                        title={isLocCustodian ? 'Approved custodian for the selected location' : undefined}
                                        aria-label={`Remove ${label} from line ${idx + 1}`}
                                        onClick={() => updateIpcLine(idx, {
                                          regular_custodian_ids: ln.regular_custodian_ids.filter((custodian) => custodian !== id),
                                        })}
                                      >
                                        {isLocCustodian ? 'Location Custodian' : 'Remove'}
                                      </button>
                                    </div>
                                  );
                                })}
                              </div>

                              <div className="p02-three-col-grid">
                                <div className="form-group">
                                  <label className="form-label">Item Condition</label>
                                  <select
                                    className="form-control"
                                    value={ln.condition}
                                    onChange={(e) =>
                                      updateIpcLine(idx, { condition: e.target.value as 'usable' | 'damaged' | 'rejected' })
                                    }
                                  >
                                    <option value="usable">Usable</option>
                                    <option value="damaged">Damaged</option>
                                    <option value="rejected">Rejected</option>
                                  </select>
                                </div>
                                <div className="form-group">
                                  <label className="form-label">Counted Quantity</label>
                                  <input
                                    className="form-control"
                                    value={ln.counted_quantity}
                                    placeholder="Optional in incomplete draft"
                                    onChange={(e) => updateIpcLine(idx, { counted_quantity: e.target.value })}
                                  />
                                </div>
                                <div className="form-group">
                                  <label className="form-label">Unit Value (PHP)</label>
                                  <input
                                    className="form-control"
                                    value={ln.unit_value}
                                    placeholder="25.00"
                                    onChange={(e) => updateIpcLine(idx, { unit_value: e.target.value })}
                                  />
                                </div>
                              </div>

                              <div className="p03-two-col">
                                <div className="form-group">
                                  <label className="form-label">Valuation Basis</label>
                                  <input
                                    className="form-control"
                                    placeholder="Optional in incomplete draft"
                                    value={ln.valuation_basis}
                                    onChange={(e) => updateIpcLine(idx, { valuation_basis: e.target.value })}
                                  />
                                </div>
                                <div className="form-group">
                                  <label className="form-label">Usage Restriction</label>
                                  <select
                                    className="form-control"
                                    value={ln.restrictions.state}
                                    onChange={(e) =>
                                      updateIpcLine(idx, {
                                        restrictions: { ...ln.restrictions, state: e.target.value as IpcLineInput['restrictions']['state'] },
                                      })
                                    }
                                  >
                                    <option value="unrestricted">Unrestricted</option>
                                    <option value="bounded">Restricted</option>
                                    <option value="uninterpreted">Pending Review</option>
                                  </select>
                                </div>
                              </div>
                            </div>
                          );
                        })}
                      </div>
                    </div>

                    <div className="form-group">
                      <label className="form-label" htmlFor="opening-ipc-notes">Notes (optional)</label>
                      <input
                        id="opening-ipc-notes"
                        className="form-control"
                        value={ipcDraft.notes}
                        onChange={({ target: { value } }) => updateIpcDraft(() => ({ notes: value }))}
                      />
                    </div>
                  </fieldset>
                )}

                {actionEndpoint === 'saveCount' && (
                  <div className="form-stack">
                    <div className="p03-two-col">
                      <div className="form-group">
                        <label className="form-label" htmlFor="opening-counted">Date &amp; Time Counted ({localTimezone})</label>
                        <input
                          id="opening-counted"
                          step={1}
                          type="datetime-local"
                          className="form-control"
                          value={countedAt}
                          onChange={(e) => setCountedAt(e.target.value)}
                        />
                      </div>
                      <div className="form-group">
                        <label className="form-label" htmlFor="opening-signed">Date &amp; Time Signed ({localTimezone})</label>
                        <input
                          id="opening-signed"
                          step={1}
                          type="datetime-local"
                          className="form-control"
                          value={signedAt}
                          onChange={(e) => setSignedAt(e.target.value)}
                        />
                      </div>
                    </div>

                    <label className={`p03-checkbox-row ${countCompleted ? 'is-checked' : ''}`}>
                      <input
                        type="checkbox"
                        className="p03-sr-checkbox"
                        checked={countCompleted}
                        onChange={(e) => setCountCompleted(e.target.checked)}
                      />
                      <span className={`p03-check-indicator ${countCompleted ? 'is-checked' : ''}`} aria-hidden="true">
                        ✓
                      </span>
                      <span className="p03-checkbox-main">Physical count completed</span>
                    </label>

                    <div className="p04-line-top">
                      <span className="form-label">
                        Count Entries
                      </span>
                      <button
                        type="button"
                        className="p02-compact-btn"
                        onClick={() =>
                          setCountEntries((p) => [...p, { ipc_line_id: '', quantity: '1', condition: 'usable', notes: '' }])
                        }
                      >
                        + Entry
                      </button>
                    </div>
                    <div className="p04-lines-list">
                      {countEntries.map((ce, idx) => (
                        <div key={idx} className="p04-line-card">
                          <div className="p02-three-col-grid">
                            <div className="form-group">
                              <label className="form-label">Count line</label>
                              <select aria-label="Count line"
                                className="form-control"
                                required
                                value={ce.ipc_line_id}
                                onChange={(e) => {
                                  const line = sourceLines.find(({ line_id }) => line_id === e.target.value);
                                  setCountEntries((entries) => entries.map((entry, index) => index === idx
                                    ? { ...entry, ipc_line_id: e.target.value, condition: line?.condition ?? entry.condition }
                                    : entry));
                                }}
                              >
                                <option value="">Select a count line</option>
                                {lineOptions.map(({ id, label }) => <option key={id} value={id}>{label}</option>)}
                              </select>
                            </div>
                            <div className="form-group">
                              <label className="form-label" htmlFor={`opening-count-quantity-${idx}`}>Quantity</label>
                              <input
                                className="form-control"
                                id={`opening-count-quantity-${idx}`}
                                value={ce.quantity}
                                onChange={(e) =>
                                  setCountEntries((p) => p.map((x, i) => (i === idx ? { ...x, quantity: e.target.value } : x)))
                                }
                              />
                            </div>
                            <div className="form-group">
                              <label className="form-label">Condition</label>
                              <select
                                className="form-control"
                                value={ce.condition}
                                onChange={(e) =>
                                  setCountEntries((p) =>
                                    p.map((x, i) =>
                                      i === idx
                                        ? { ...x, condition: e.target.value as 'usable' | 'damaged' | 'rejected' }
                                        : x,
                                    ),
                                  )
                                }
                              >
                                <option value="usable">Usable</option>
                                <option value="damaged">Damaged</option>
                                <option value="rejected">Rejected</option>
                              </select>
                            </div>
                          </div>
                        </div>
                      ))}
                    </div>
                  </div>
                )}

                {(actionEndpoint === 'submitIpc' || actionEndpoint === 'matchRm') && (
                  <>
                    {actionEndpoint === 'matchRm' && (
                      <div className="p03-two-col">
                        <div className="form-group">
                          <label className="form-label" htmlFor="opening-acknowledged">Date &amp; Time Acknowledged ({localTimezone})</label>
                          <input
                            id="opening-acknowledged"
                            step={1}
                            type="datetime-local"
                            className="form-control"
                            required
                            value={acknowledgedAt}
                            onChange={(e) => setAcknowledgedAt(e.target.value)}
                          />
                        </div>
                      </div>
                    )}
                    <Stage2EvidenceUploader
                      key={actionEndpoint === 'submitIpc' ? selectedIpcId : selectedRmId}
                      chapterId={chapterId}
                      purpose="opening_receipt"
                      recordId={actionEndpoint === 'submitIpc' ? selectedIpcId : selectedRmId}
                      recordLabel={
                        actionEndpoint === 'submitIpc'
                          ? (ipcs.find((i) => i.id === selectedIpcId)?.reference || 'Opening Count (IPC)')
                          : (rms.find((r) => r.id === selectedRmId)?.reference || 'Opening RM')
                      }
                      selectedBinding={
                        evidenceBinding.evidence_id &&
                        evidenceBinding.version_id &&
                        evidenceBinding.attachments.length > 0 &&
                        evidenceBinding.attachments.every((a) => a.attachment_id && a.sha256)
                          ? evidenceBinding
                          : null
                      }
                      onSelectBinding={(binding) => setEvidenceBinding(binding ?? emptyEvidenceBinding())}
                      disabled={busy || !connected}
                      reloadToken={evidenceVersion}
                      onCandidatesReconciled={markEvidenceReady}
                      fetchCandidates={Boolean((actionEndpoint === 'submitIpc' ? selectedIpcId : selectedRmId).trim())}
                    />
                    <details>
                      <summary>Enter an evidence binding manually</summary>
                      <EvidenceBindingFields
                        label={actionEndpoint === 'submitIpc' ? 'Signed count sheet' : 'Signed inspection document'}
                        value={evidenceBinding}
                        onChange={setEvidenceBinding}
                      />
                    </details>
                  </>
                )}

                {actionEndpoint === 'authorizeIpc' && (
                  <div className="p03-two-col">
                    <div className="form-group">
                      <label className="form-label">Authorizing Role</label>
                      <select
                        className="form-control"
                        value={authDuty}
                        onChange={(e) => setAuthDuty(e.target.value as 'CHAPTER_HEAD' | 'FINANCE')}
                      >
                        <option value="CHAPTER_HEAD">Chapter Head</option>
                        <option value="FINANCE">Finance Officer</option>
                      </select>
                    </div>
                    <div className="form-group">
                      <label className="form-label" htmlFor="opening-signed">Date &amp; Time Signed ({localTimezone})</label>
                      <input
                        id="opening-signed"
                        step={1}
                        type="datetime-local"
                        className="form-control"
                        required
                        value={signedAt}
                        onChange={(e) => setSignedAt(e.target.value)}
                      />
                    </div>
                  </div>
                )}

                {(actionEndpoint === 'createRm' || actionEndpoint === 'replaceRm') && (
                  <div className="form-stack">
                    <div className="p04-lines-list">
                      {rmLines.map((rl, idx) => (
                        <div key={idx} className="p04-line-card">
                          <div className="p03-two-col">
                            <div className="form-group">
                              <strong>{lineLabels.get(rl.ipc_line_id) ?? 'Count line unavailable'}</strong>
                            </div>
                            <div className="form-group">
                              <label className="form-label">Finding / Notes</label>
                              <input
                                className="form-control"
                                value={rl.finding_reason}
                                onChange={(e) =>
                                  updateRmLines((p) =>
                                    p.map((x, i) => (i === idx ? { ...x, finding_reason: e.target.value } : x)),
                                  )
                                }
                              />
                            </div>
                          </div>
                          <div className="p02-three-col-grid">
                            <div className="form-group">
                              <label className="form-label">Accepted Qty</label>
                              <input
                                className="form-control"
                                value={rl.accepted_quantity}
                                onChange={(e) =>
                                  updateRmLines((p) =>
                                    p.map((x, i) => (i === idx ? { ...x, accepted_quantity: e.target.value } : x)),
                                  )
                                }
                              />
                            </div>
                            <div className="form-group">
                              <label className="form-label">Damaged Qty</label>
                              <input
                                className="form-control"
                                value={rl.damaged_quantity}
                                onChange={(e) =>
                                  updateRmLines((p) =>
                                    p.map((x, i) => (i === idx ? { ...x, damaged_quantity: e.target.value } : x)),
                                  )
                                }
                              />
                            </div>
                            <div className="form-group">
                              <label className="form-label">Rejected Qty</label>
                              <input
                                className="form-control"
                                value={rl.rejected_quantity}
                                onChange={(e) =>
                                  updateRmLines((p) =>
                                    p.map((x, i) => (i === idx ? { ...x, rejected_quantity: e.target.value } : x)),
                                  )
                                }
                              />
                            </div>
                          </div>
                          <div className="form-group">
                            <label className="form-label">Accepted Value</label>
                            <input
                              className="form-control"
                              value={rl.accepted_value}
                              onChange={(e) =>
                                updateRmLines((p) =>
                                  p.map((x, i) => (i === idx ? { ...x, accepted_value: e.target.value } : x)),
                                )
                              }
                            />
                          </div>
                        </div>
                      ))}
                    </div>
                  </div>
                )}

                {actionEndpoint === 'inspectRm' && (
                  <div className="p02-three-col-grid">
                    <div className="form-group">
                      <label className="form-label" htmlFor="opening-inspected">Date &amp; Time Inspected ({localTimezone})</label>
                      <input
                        id="opening-inspected"
                        step={1}
                        type="datetime-local"
                        className="form-control"
                        required
                        value={inspectedAt}
                        onChange={(e) => setInspectedAt(e.target.value)}
                      />
                    </div>
                    <div className="form-group">
                      <label className="form-label">Technical Representative (optional)</label>
                      <select
                        aria-label="Technical representative"
                        className="form-control"
                        value={techRepId}
                        onChange={(e) => setTechRepId(e.target.value)}
                      >
                        <option value="">None</option>
                        {officerOptions.map(({ id, label }) => <option key={id} value={id}>{label}</option>)}
                      </select>
                    </div>
                    <div className="form-group">
                      <label className="form-label" htmlFor="opening-inspection-notes">Inspection Notes</label>
                      <input
                        className="form-control"
                        required
                        id="opening-inspection-notes"
                        value={inspectionNotes}
                        onChange={(e) => setInspectionNotes(e.target.value)}
                      />
                    </div>
                  </div>
                )}

                {actionEndpoint === 'postRm' && acknowledgmentId && (
                  <p>Signed inspection document matched.</p>
                )}

                {preparingIpc && !opBlockReason && ipcBlockReason && (!editingIpc || loadedIpc) && (
                  <p role="status">{ipcBlockReason}</p>
                )}
                <div className="p03-guard-buttons">
                  <button
                    className="btn-batcave-primary"
                    type="submit"
                    disabled={busy || submitBlockReason !== null}
                    title={submitBlockReason ?? undefined}
                  >
                    Submit Opening Action
                  </button>
                  <button
                    className="btn-batcave-secondary"
                    type="button"
                    onClick={parkDraftInMemory}
                  >
                    Save Temporary Draft
                  </button>
                </div>
              </form>
            </section>

            <section className="p03-card surface-card form-stack" aria-label="Opening inspection actions">
              <h2 className="p03-section-title">
                Quick Read &amp; Print Controls
              </h2>
              {(() => {
                const ipcReadReason = actionBlockReason(chapterAccess, 'ipc.read');
                const ipcHistoryReason = actionBlockReason(chapterAccess, 'ipc.read', 'history.read');
                const rmReadReason = actionBlockReason(chapterAccess, 'opening_rm.read');
                const rmHistoryReason = actionBlockReason(chapterAccess, 'opening_rm.read', 'history.read');
                const stockHistoryReason = actionBlockReason(chapterAccess, 'stock.read', 'history.read');
                return (
              <div className="form-stack">
                <div className="form-group">
                  <span className="form-label">Inventory Count Form ({ipcs.length})</span>
                  <div className="p02-compact-btn-group">
                    <button
                      type="button"
                      className="p02-compact-btn"
                      onClick={() => {
                        void loadOpeningRead('ipc', 'detail');
                        setViewTab('status');
                      }}
                      disabled={!selectedIpcId || ipcReadReason !== null}
                      title={ipcReadReason ?? undefined}
                    >
                      Details
                    </button>
                    <button
                      type="button"
                      className="p02-compact-btn"
                      onClick={() => {
                        void loadOpeningRead('ipc', 'history');
                        setViewTab('status');
                      }}
                      disabled={!selectedIpcId || ipcHistoryReason !== null}
                      title={ipcHistoryReason ?? undefined}
                    >
                      History
                    </button>
                    <button
                      type="button"
                      className="p02-compact-btn"
                      onClick={() => {
                        void loadOpeningRead('ipc', 'related');
                        setViewTab('status');
                      }}
                      disabled={!selectedIpcId || ipcHistoryReason !== null}
                      title={ipcHistoryReason ?? undefined}
                    >
                      Related
                    </button>
                    <button
                      type="button"
                      className="p02-compact-btn"
                      onClick={() => {
                        void loadOpeningRead('ipc', 'version');
                        setViewTab('status');
                      }}
                      disabled={!selectedIpcId || ipcHistoryReason !== null}
                      title={ipcHistoryReason ?? undefined}
                    >
                      Revision #{exactRev}
                    </button>
                    <button
                      type="button"
                      className="p02-compact-btn"
                      onClick={() => {
                        void loadOpeningRead('ipc', 'print');
                        setViewTab('status');
                      }}
                      disabled={!selectedIpcId || ipcReadReason !== null}
                      title={ipcReadReason ?? undefined}
                    >
                      Print Preview
                    </button>
                  </div>
                </div>

                <div className="form-group">
                  <span className="form-label">Opening Receipt Memo ({rms.length})</span>
                  <div className="p02-compact-btn-group">
                    <button
                      type="button"
                      className="p02-compact-btn"
                      onClick={() => {
                        void loadOpeningRead('rm', 'detail');
                        setViewTab('status');
                      }}
                      disabled={!selectedRmId || rmReadReason !== null}
                      title={rmReadReason ?? undefined}
                    >
                      Details
                    </button>
                    <button
                      type="button"
                      className="p02-compact-btn"
                      onClick={() => {
                        void loadOpeningRead('rm', 'history');
                        setViewTab('status');
                      }}
                      disabled={!selectedRmId || rmHistoryReason !== null}
                      title={rmHistoryReason ?? undefined}
                    >
                      History
                    </button>
                    <button
                      type="button"
                      className="p02-compact-btn"
                      onClick={() => {
                        void loadOpeningRead('rm', 'movements');
                        setViewTab('status');
                      }}
                      disabled={!selectedRmId || stockHistoryReason !== null}
                      title={stockHistoryReason ?? undefined}
                    >
                      Movements
                    </button>
                    <button
                      type="button"
                      className="p02-compact-btn"
                      onClick={() => {
                        void loadOpeningRead('rm', 'findings');
                        setViewTab('status');
                      }}
                      disabled={!selectedRmId || stockHistoryReason !== null}
                      title={stockHistoryReason ?? undefined}
                    >
                      Findings
                    </button>
                    <button
                      type="button"
                      className="p02-compact-btn"
                      onClick={() => {
                        void loadOpeningRead('rm', 'print');
                        setViewTab('status');
                      }}
                      disabled={!selectedRmId || rmReadReason !== null}
                      title={rmReadReason ?? undefined}
                    >
                      Print Preview
                    </button>
                  </div>
                </div>
              </div>
                );
              })()}
            </section>
          </div>
        )}

        {viewTab === 'records' && (
          <div className="p02-members-grid">
            <section className="p03-card surface-card form-stack" aria-label="Opening baseline summary">
              <h2 className="p03-section-title">
                Current Opening Baseline Summary
              </h2>
              {baseline === null ? (
                <p className="p03-muted-copy">
                  No opening baseline posted. Complete and post an opening count and receipt memo to establish the chapter opening balance.
                </p>
              ) : (
                <pre className="json-box">{JSON.stringify(baseline, null, 2)}</pre>
              )}
            </section>

            <section className="p03-card surface-card form-stack" aria-label="Opening counts and receipts">
              <h2 className="p03-section-title">
                Counts ({filteredIpcs.length}) &amp; Receipts ({filteredRms.length})
              </h2>
              {filteredIpcs.length === 0 && filteredRms.length === 0 ? (
                <p className="p03-muted-copy">
                  {searchNeedle
                    ? 'No opening records match your current search filter.'
                    : 'No opening records yet. Start an opening inventory count from the Workflow tab.'}
                </p>
              ) : (
                <div className="p03-history-list">
                  {filteredIpcs.map((i) => (
                    <article key={i.id} className={`p03-history-card ${selectedIpcId === i.id ? 'is-search-match' : ''}`}>
                      <div className="p03-history-head">
                        <div className="p03-history-title-group">
                          <span className="p03-version-pill p03-id-pill p03-mono-inline">{i.reference ?? 'Count'}</span>
                          <span className="s02-status-tag">{i.state ?? i.status ?? 'draft'}</span>
                          <span className="p03-version-pill">rev. {i.revision ?? '?'}</span>
                        </div>
                        <button type="button" className="p02-compact-btn" disabled={busy} onClick={() => selectIpc(i.id)}>
                          Select
                        </button>
                      </div>
                    </article>
                  ))}
                  {filteredRms.map((r) => (
                    <article key={r.id} className={`p03-history-card ${selectedRmId === r.id ? 'is-search-match' : ''}`}>
                      <div className="p03-history-head">
                        <div className="p03-history-title-group">
                          <span className="p03-version-pill p03-id-pill p03-mono-inline">{r.reference ?? 'Receipt'}</span>
                          <span className="s02-status-tag">{r.state ?? r.status ?? 'draft'}</span>
                          <span className="p03-version-pill">rev. {r.revision ?? '?'}</span>
                        </div>
                        <button type="button" className="p02-compact-btn" onClick={() => selectRm(r.id)}>
                          Select
                        </button>
                      </div>
                    </article>
                  ))}
                </div>
              )}
            </section>
          </div>
        )}

        {viewTab === 'status' && (
          <div className="p02-members-grid">
            <section className="p03-card surface-card form-stack" aria-label="Check status and past revisions">
              <h2 className="p03-section-title">
                Check Status &amp; Revisions
              </h2>
              <div className="form-stack">
                <div className="form-group">
                  <label className="form-label" htmlFor="op-rev-n">
                    Revision Number
                  </label>
                  <div className="p03-input-action-row">
                    <input
                      id="op-rev-n"
                      className="form-control"
                      type="number"
                      min={1}
                      value={exactRev}
                      onChange={(e) => setExactRev(e.target.value)}
                    />
                    <button
                      type="button"
                      className="btn-batcave-secondary p03-shrink-btn"
                      disabled={!selectedRmId}
                      onClick={() => void loadOpeningRead('rm', 'version')}
                    >
                      View Receipt Revision
                    </button>
                  </div>
                </div>

                <form onSubmit={lookupByKey} className="form-stack">
                  <div className="form-group">
                    <label className="form-label" htmlFor="op-lkp-name">
                      Action Type
                    </label>
                    <select
                      id="op-lkp-name"
                      className="form-control"
                      value={opName}
                      onChange={(e) => setOpName(e.target.value)}
                    >
                      <option value="createIpc">Start Opening Inventory Count</option>
                      <option value="replaceIpc">Edit Opening Count Form</option>
                      <option value="saveMyIpcCount">Enter Physical Count Quantities</option>
                      <option value="submitIpc">Submit Signed Count Form</option>
                      <option value="authorizeIpc">Authorize Count Form</option>
                      <option value="createOpeningRm">Prepare Opening Receipt Memo</option>
                      <option value="replaceOpeningRm">Edit Opening Receipt Memo</option>
                      <option value="inspectOpeningRm">Record Physical Inspection</option>
                      <option value="matchOpeningRmEvidence">Match Signed Receipt Document</option>
                      <option value="postOpeningRm">Post Opening Stock Balances</option>
                    </select>
                  </div>
                  <div className="form-group">
                    <label className="form-label" htmlFor="op-lkp-key">
                      Submission Reference
                    </label>
                    <div className="p03-input-action-row">
                      <input
                        id="op-lkp-key"
                        className="form-control"
                        value={lookupKey}
                        onChange={(e) => setLookupKey(e.target.value)}
                        required
                      />
                      <button className="btn-batcave-secondary p03-shrink-btn" type="submit">
                        Check Reference
                      </button>
                    </div>
                  </div>
                </form>

                <form onSubmit={lookupByOpId} className="form-group">
                  <label className="form-label" htmlFor="op-lkp-id">
                    Change Record Reference
                  </label>
                  <div className="p03-input-action-row">
                    <input
                      id="op-lkp-id"
                      className="form-control"
                      value={lookupOpId}
                      onChange={(e) => setLookupOpId(e.target.value)}
                      required
                    />
                    <button className="btn-batcave-secondary p03-shrink-btn" type="submit">
                      View Record
                    </button>
                  </div>
                </form>
              </div>
            </section>

            <section className="p03-card surface-card form-stack" aria-label="Details and printable preview">
              <h2 className="p03-section-title">
                Inspection &amp; Printable Form
              </h2>
              {detailJson === null && printHtml === null ? (
                <p className="p03-muted-copy">
                  No opening record inspected. Choose Details, History, or Print Preview on a selected count form or opening receipt.
                </p>
              ) : (
                <div className="form-stack">
                  {detailJson !== null && <pre className="json-box">{JSON.stringify(detailJson, null, 2)}</pre>}
                  {printHtml !== null && (
                    <iframe title="Opening Print Preview" sandbox="" srcDoc={printHtml} className="stage1-print-frame" />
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
