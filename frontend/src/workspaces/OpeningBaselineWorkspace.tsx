import { useCallback, useEffect, useState } from 'react';
import { actionBlockReason, isActionPermitted, unwrapMutationData } from '../api/access.ts';
import { apiGet, apiGetText, apiMutate, buildQuery, newActionKey } from '../api/client.ts';
import { readAuthorizedPages } from '../api/pagination.ts';
import { createReadQueue } from '../api/readQueue.ts';
import type { OfficerCandidate } from '../api/stage4Types.ts';
import type { ChapterAccessSnapshot } from '../api/types.ts';
import { OperationBanner } from '../components/OperationBanner.tsx';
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
  EMPTY_COUNTER,
  emptyIpcLine,
  savedIpcInput,
  toIpcMaterial,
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

function nowUtcMicro(): string {
  return new Date().toISOString().replace(/\.\d+Z$/, '.000000Z');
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
    snapshotSha256?: string;
    acknowledgmentId?: string;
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
        snapshotSha256?: string;
        acknowledgmentId?: string;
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
  const [expectedRevision, setExpectedRevision] = useState('1');
  const [materialVersion, setMaterialVersion] = useState('1');
  const [ipcMaterialVersion, setIpcMaterialVersion] = useState('1');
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
  const [countedAt, setCountedAt] = useState(nowUtcMicro);
  const [countCompleted, setCountCompleted] = useState(true);
  const [signedAt, setSignedAt] = useState(nowUtcMicro);
  const [countEntries, setCountEntries] = useState<IpcCountEntryInput[]>([
    { ipc_line_id: '', quantity: '1', condition: 'usable', notes: '' },
  ]);
  const [authDuty, setAuthDuty] = useState<'CHAPTER_HEAD' | 'FINANCE'>('CHAPTER_HEAD');

  // RM fields
  const [rmLines, setRmLines] = useState<RmLineInput[]>([
    { ipc_line_id: '', accepted_quantity: '0', damaged_quantity: '0', rejected_quantity: '0', accepted_value: '0.00', finding_reason: '' },
  ]);
  const [inspectedAt, setInspectedAt] = useState(nowUtcMicro);
  const [techRepId, setTechRepId] = useState('');
  const [inspectionNotes, setInspectionNotes] = useState(initialDraft.inspectionNotes ?? '');
  const [snapshotSha256, setSnapshotSha256] = useState(initialDraft.snapshotSha256 ?? '');
  const [acknowledgedAt, setAcknowledgedAt] = useState(nowUtcMicro);
  const [acknowledgmentId, setAcknowledgmentId] = useState(initialDraft.acknowledgmentId ?? '');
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
  const readableAccess = realtimeStatus === 'connecting' && !readsStarted ? null : chapterAccess;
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

  const officers = useOpeningRead(read, isActionPermitted(readableAccess, 'ipc.draft', 'candidates.read') && `${base}/candidates/officers`, version('chapter-setup'), readOfficers);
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
  const ipcDetail = useOpeningRead(read, ipcDetailPath, ipcDetailVersion, readData<IpcDraftRecord>);
  const rmDetail = useOpeningRead(read, rmDetailPath, rmDetailVersion, readData<OpeningRecord>);
  const reads = [baselineRead, ipcList, rmList, officers, items, variants, units, locations, ipcDetail, rmDetail];

  const editingIpc = actionEndpoint === 'replaceIpc';
  const preparingIpc = actionEndpoint === 'createIpc' || editingIpc;
  const loadedIpc = editingIpc && canReadIpc && ipcEdit?.id === selectedIpcId ? ipcEdit : null;
  const ipcDraft = loadedIpc?.draft ?? newIpc;
  const { cutoffAt, suspended, team, policies, ipcLines } = ipcDraft;
  const ipcLoadFailure = ipcDetail.error ? { id: selectedIpcId, error: ipcDetail.error } : null;
  const usesRm = actionEndpoint === 'replaceRm' || actionEndpoint === 'inspectRm' ||
    actionEndpoint === 'matchRm' || actionEndpoint === 'postRm';
  const usesIpc = actionEndpoint !== 'createIpc' && !usesRm;
  const evidenceRecordId = actionEndpoint === 'submitIpc' ? selectedIpcId :
    actionEndpoint === 'matchRm' ? selectedRmId : '';
  const evidenceVersion = version('paper-evidence');
  const evidenceReadKey = `${evidenceRecordId}:${evidenceVersion}`;
  const [reconciledEvidence, setReconciledEvidence] = useState('');
  const markEvidenceReady = useCallback(() => setReconciledEvidence(evidenceReadKey), [evidenceReadKey]);
  const pendingRead = reads.some((result) => !result.ready && !result.error);
  const requiredReadFailed =
    (usesIpc && (ipcList.error || ipcDetail.error)) ||
    (usesRm && (rmList.error || rmDetail.error)) ||
    (actionEndpoint === 'postRm' && baselineRead.error);
  const opBlockReason = actionBlockReason(chapterAccess, ...OPENING_REQUIRED_ACTIONS[actionEndpoint]) ??
    (!connected ? 'Waiting for the connection and chapter permissions to recover.' : null) ??
    (pendingRead || requiredReadFailed ? 'Waiting for current opening inventory data. Use Refresh to retry a failed read.' : null) ??
    (evidenceRecordId && reconciledEvidence !== evidenceReadKey ? 'Waiting for current evidence choices. Use Refresh to retry a failed read.' : null) ??
    (loadedIpc && ipcDetail.data?.revision !== loadedIpc.revision ? 'The selected count changed. Review the current record before replacing your draft.' : null);
  const officerOptions = officers.data?.map((officer) => ({
    id: officer.user_id,
    label: officer.display_name + ' / ' + officer.public_id,
  })) ?? [];
  const officerLabels = new Map(officerOptions.map(({ id, label }) => [id, label]));
  const missingOfficer = (id: string) => Boolean(officers.data && id && !officerLabels.has(id));
  const ipcBlockReason = (() => {
    if (!preparingIpc) return null;
    if (editingIpc && !loadedIpc) return 'Load the selected count form before saving.';
    if (!officers.data) return 'Chapter officer choices are unavailable.';
    if (team.some((member) => missingOfficer(member.user_id)) ||
      ipcLines.some((line) => line.regular_custodian_ids.some(missingOfficer))) {
      return 'Replace or remove unavailable officers before saving.';
    }
    if (ipcLines.some((line) => line.regular_custodian_ids.length === 0)) {
      return 'Select at least one custodian for each count line.';
    }
    return null;
  })();
  const submitBlockReason = opBlockReason ?? ipcBlockReason;

  const currentIpc = ipcDetail.data;
  if (editingIpc && ipcDetail.ready && currentIpc && ipcEdit?.id !== currentIpc.id) {
    setIpcEdit({ id: currentIpc.id, revision: currentIpc.revision, draft: savedIpcInput(currentIpc.material) });
    setExpectedRevision(String(currentIpc.revision));
    setMaterialVersion(String(currentIpc.material_version));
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
    setSelectedIpcId(id);
  }

  function updateTeamMember(idx: number, patch: Partial<IpcTeamMemberInput>) {
    updateIpcDraft((draft) => ({
      team: draft.team.map((member, i) => i === idx ? { ...member, ...patch } : member),
    }));
  }

  function updatePolicy(idx: number, patch: Partial<IpcPolicyBindingInput>) {
    updateIpcDraft((draft) => ({
      policies: draft.policies.map((policy, i) => i === idx ? { ...policy, ...patch } : policy),
    }));
  }

  function parkDraftInMemory() {
    memoryDraftStore.saveDraft({
      userId,
      chapterId,
      formKey,
      label: `Opening (${actionEndpoint})`,
      baseVersion: Number.parseInt(expectedRevision, 10) || null,
      pendingActionKey: null,
      payloadJson: JSON.stringify({
        selectedIpcId,
        selectedRmId,
        actionEndpoint,
        cutoffAt,
        notes: ipcDraft.notes,
        reason,
        inspectionNotes,
        snapshotSha256,
        acknowledgmentId,
      }),
    });
    setStatusMessage('Opening inventory changes saved as a temporary draft for this session.');
  }

  function updateIpcLine(idx: number, patch: Partial<IpcLineInput>) {
    updateIpcDraft((draft) => ({
      ipcLines: draft.ipcLines.map((row, i) => {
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
        if (patch.location_id) {
          const loc = catLocations.find((l) => l.id === patch.location_id);
          if (loc) {
            next.location_material_version = String(loc.material_version);
          }
        }
        return next;
      }),
    }));
  }

  function buildRmMaterialPayload() {
    return {
      ipc_material_version: Number.parseInt(ipcMaterialVersion, 10) || 1,
      lines: rmLines.map((l) => ({
        ipc_line_id: l.ipc_line_id.trim(),
        accepted_quantity: l.accepted_quantity.trim() || null,
        damaged_quantity: l.damaged_quantity.trim() || null,
        rejected_quantity: l.rejected_quantity.trim() || null,
        accepted_value: l.accepted_value.trim() || null,
        finding_reason: l.finding_reason.trim() || null,
      })),
      notes: newIpc.notes.trim() || null,
    };
  }

  function buildOpeningBody(): Record<string, unknown> {
    const rev = Number.parseInt(expectedRevision, 10) || 1;
    const matVer = Number.parseInt(materialVersion, 10) || 1;
    const ipcMatVer = Number.parseInt(ipcMaterialVersion, 10) || 1;

    switch (actionEndpoint) {
      case 'createIpc':
        return { material: toIpcMaterial(ipcDraft) };
      case 'replaceIpc':
        return { expected_revision: loadedIpc?.revision, reason: reason.trim() || null, material: toIpcMaterial(ipcDraft) };
      case 'saveCount':
        return {
          expected_revision: rev,
          material_version: matVer,
          counted_at: countedAt.trim() || null,
          completed: countCompleted,
          signed_at: countCompleted ? signedAt.trim() || null : null,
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
        return { expected_revision: rev, material_version: matVer, duty: authDuty, signed_at: signedAt.trim() };
      case 'createRm':
        return { ipc_id: selectedIpcId.trim(), material: buildRmMaterialPayload() };
      case 'replaceRm':
        return { expected_revision: rev, reason: reason.trim() || null, material: buildRmMaterialPayload() };
      case 'inspectRm':
        return {
          expected_revision: rev,
          ipc_material_version: ipcMatVer,
          inspected_at: inspectedAt.trim(),
          technical_representative_id: techRepId.trim() || null,
          inspection_notes: inspectionNotes.trim(),
        };
      case 'matchRm':
        return {
          expected_revision: rev,
          material_version: matVer,
          snapshot_sha256: snapshotSha256.trim(),
          bytes: toWireEvidenceBinding(evidenceBinding),
          acknowledged_at: acknowledgedAt.trim(),
        };
      case 'postRm':
        return {
          expected_revision: rev,
          material_version: matVer,
          ipc_material_version: ipcMatVer,
          acknowledgment_id: acknowledgmentId.trim(),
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
    const key = newActionKey();
    try {
      const { result } = await apiMutate<Record<string, unknown>>(target.method, target.path, buildOpeningBody(), key);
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
      if (typeof record.revision === 'number') {
        setExpectedRevision(String(record.revision));
        if (actionEndpoint === 'replaceIpc' && record.id === selectedIpcId && record.material) {
          setIpcEdit({ id: record.id, revision: record.revision, draft: savedIpcInput(record.material) });
        }
      }
      if (typeof record.material_version === 'number') {
        setMaterialVersion(String(record.material_version));
      }
      if (typeof record.snapshot_sha256 === 'string') {
        setSnapshotSha256(record.snapshot_sha256);
      }
      const ack =
        record.acknowledgment && typeof record.acknowledgment === 'object'
          ? (record.acknowledgment as Record<string, unknown>)
          : null;
      const ackId =
        ack && typeof ack.acknowledgment_id === 'string'
          ? ack.acknowledgment_id
          : ack && typeof ack.id === 'string'
            ? ack.id
            : undefined;
      if (ackId) {
        setAcknowledgmentId(ackId);
      }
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
        const html = await apiGetText(`${prefix}/print`);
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
                onChange={(e) => setSelectedRmId(e.target.value)}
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

              <form onSubmit={runOpeningAction} className="form-stack">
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
                        setActionEndpoint(e.target.value as OpeningEndpoint);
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

                  {actionEndpoint !== 'createIpc' && actionEndpoint !== 'createRm' && (
                    <div className="form-group">
                      <label className="form-label" htmlFor="opening-revision">Current Revision</label>
                      <input
                        id="opening-revision"
                        className="form-control"
                        type="number"
                        min={1}
                        required
                        readOnly={editingIpc}
                        value={editingIpc ? loadedIpc?.revision ?? '' : expectedRevision}
                        onChange={(e) => setExpectedRevision(e.target.value)}
                      />
                    </div>
                  )}
                </div>

                {(actionEndpoint === 'saveCount' ||
                  actionEndpoint === 'submitIpc' ||
                  actionEndpoint === 'authorizeIpc' ||
                  actionEndpoint === 'matchRm' ||
                  actionEndpoint === 'postRm' ||
                  actionEndpoint === 'createRm' ||
                  actionEndpoint === 'replaceRm' ||
                  actionEndpoint === 'inspectRm') && (
                  <div className="p03-two-col">
                    {(actionEndpoint === 'saveCount' ||
                      actionEndpoint === 'submitIpc' ||
                      actionEndpoint === 'authorizeIpc' ||
                      actionEndpoint === 'matchRm' ||
                      actionEndpoint === 'postRm') && (
                      <div className="form-group">
                        <label className="form-label">Content Version</label>
                        <input
                          className="form-control"
                          type="number"
                          min={1}
                          required
                          value={materialVersion}
                          onChange={(e) => setMaterialVersion(e.target.value)}
                        />
                      </div>
                    )}
                    {(actionEndpoint === 'createRm' ||
                      actionEndpoint === 'replaceRm' ||
                      actionEndpoint === 'inspectRm' ||
                      actionEndpoint === 'postRm') && (
                      <div className="form-group">
                        <label className="form-label">Count Form Content Version</label>
                        <input
                          className="form-control"
                          type="number"
                          min={1}
                          required
                          value={ipcMaterialVersion}
                          onChange={(e) => setIpcMaterialVersion(e.target.value)}
                        />
                      </div>
                    )}
                  </div>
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
                    <div className="form-group">
                      <label className="form-label" htmlFor="opening-cutoff">Count Cutoff Date &amp; Time (optional)</label>
                      <input
                        id="opening-cutoff"
                        className="form-control"
                        value={cutoffAt}
                        placeholder="2026-11-26T00:00:00.000000Z"
                        onChange={({ target: { value } }) => updateIpcDraft(() => ({ cutoffAt: value }))}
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
                        <span className="form-label">
                          Count Team
                        </span>
                        <button
                          type="button"
                          className="p02-compact-btn"
                          onClick={() => updateIpcDraft((draft) => ({ team: [...draft.team, EMPTY_COUNTER] }))}
                        >
                          + Counter
                        </button>
                      </div>
                      <div className="p04-lines-list">
                        {team.map((t, idx) => (
                          <div key={idx} className="p04-line-card">
                            <div className="p03-two-col">
                              <div className="form-stack">
                                {missingOfficer(t.user_id) && (
                                  <div className="form-stack">
                                    <p role="status">Counter {idx + 1} is unavailable. Choose a replacement or remove this counter.</p>
                                    <button type="button" className="p02-compact-btn" onClick={() => updateTeamMember(idx, EMPTY_COUNTER)}>
                                      Remove counter {idx + 1}
                                    </button>
                                  </div>
                                )}
                                <SearchableRecordPicker
                                  label={`Counter ${idx + 1}`}
                                  options={officerOptions.filter(({ id }) =>
                                    id === t.user_id || !team.some((member) => member.user_id === id))}
                                  value={officerLabels.has(t.user_id) ? t.user_id : ''}
                                  disabled={busy || !officers.data}
                                  onSelect={(userId) => updateTeamMember(idx, userId ? { user_id: userId } : EMPTY_COUNTER)}
                                />
                              </div>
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
                            </div>
                          </div>
                        ))}
                      </div>
                    </div>

                    <div className="form-stack">
                      <div className="p04-line-top">
                        <span className="form-label">
                          Pinned Policies (optional in draft)
                        </span>
                        <button
                          type="button"
                          className="p02-compact-btn"
                          onClick={() =>
                            updateIpcDraft((draft) => ({
                              policies: [...draft.policies, { setting_key: 'ipc_authorization', policy_id: '', version: '1' }],
                            }))
                          }
                        >
                          + Policy Binding
                        </button>
                      </div>
                      {policies.length > 0 && (
                        <div className="p04-lines-list">
                          {policies.map((p, idx) => (
                            <div key={idx} className="p04-line-card">
                              <div className="p02-three-col-grid">
                                <select
                                  className="form-control"
                                  value={p.setting_key}
                                  onChange={(e) => updatePolicy(idx, { setting_key: e.target.value })}
                                >
                                  <option value="ipc_authorization">Count Authorization Rule</option>
                                  <option value="reference_series">Reference Numbering Rule</option>
                                  <option value="valuation_rounding">Valuation Rounding Rule</option>
                                  <option value="quantity_scale">Quantity Decimal Precision Rule</option>
                                </select>
                                <input
                                  className="form-control"
                                  placeholder="Policy Reference"
                                  value={p.policy_id}
                                  onChange={(e) => updatePolicy(idx, { policy_id: e.target.value })}
                                />
                                <input
                                  className="form-control"
                                  type="number"
                                  min={1}
                                  value={p.version}
                                  onChange={(e) => updatePolicy(idx, { version: e.target.value })}
                                />
                              </div>
                            </div>
                          ))}
                        </div>
                      )}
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
                        {ipcLines.map((ln, idx) => (
                          <div key={idx} className="p04-line-card">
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

                            <div className="p02-three-col-grid">
                              <div className="form-group">
                                <label className="form-label">Count Line Reference</label>
                                <input
                                  className="form-control"
                                  required
                                  value={ln.line_id}
                                  onChange={(e) => updateIpcLine(idx, { line_id: e.target.value })}
                                />
                              </div>
                              <div className="form-group">
                                <label className="form-label">Recorded Item Description</label>
                                <input
                                  className="form-control"
                                  required
                                  value={ln.historical_variant_label}
                                  onChange={(e) => updateIpcLine(idx, { historical_variant_label: e.target.value })}
                                />
                              </div>
                            </div>

                            <div className="form-stack">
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
                                const label = officerLabels.get(id) ?? `Unavailable custodian ${custodianIdx + 1}`;
                                return (
                                  <div className="p04-line-top" key={id}>
                                    <span>{label}</span>
                                    <button
                                      type="button"
                                      className="p02-compact-btn"
                                      disabled={busy}
                                      aria-label={`Remove ${label} from line ${idx + 1}`}
                                      onClick={() => updateIpcLine(idx, {
                                        regular_custodian_ids: ln.regular_custodian_ids.filter((custodian) => custodian !== id),
                                      })}
                                    >
                                      Remove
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
                                  placeholder="e.g. 15"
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
                        ))}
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
                        <label className="form-label">Date &amp; Time Counted</label>
                        <input
                          className="form-control"
                          value={countedAt}
                          onChange={(e) => setCountedAt(e.target.value)}
                        />
                      </div>
                      <div className="form-group">
                        <label className="form-label">Date &amp; Time Signed</label>
                        <input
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
                              <label className="form-label">Count Line Reference</label>
                              <input
                                className="form-control"
                                required
                                value={ce.ipc_line_id}
                                onChange={(e) =>
                                  setCountEntries((p) =>
                                    p.map((x, i) => (i === idx ? { ...x, ipc_line_id: e.target.value } : x)),
                                  )
                                }
                              />
                            </div>
                            <div className="form-group">
                              <label className="form-label">Quantity</label>
                              <input
                                className="form-control"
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
                          <label className="form-label">Signed Document Verification Tag</label>
                          <input
                            className="form-control"
                            required
                            value={snapshotSha256}
                            onChange={(e) => setSnapshotSha256(e.target.value)}
                          />
                        </div>
                        <div className="form-group">
                          <label className="form-label">Date &amp; Time Acknowledged</label>
                          <input
                            className="form-control"
                            required
                            value={acknowledgedAt}
                            onChange={(e) => setAcknowledgedAt(e.target.value)}
                          />
                        </div>
                      </div>
                    )}
                    <Stage2EvidenceUploader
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
                    <EvidenceBindingFields
                      label={actionEndpoint === 'submitIpc' ? 'Signed Inventory Count Document' : 'Signed Opening Receipt Document'}
                      value={evidenceBinding}
                      onChange={setEvidenceBinding}
                    />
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
                      <label className="form-label">Date &amp; Time Signed</label>
                      <input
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
                    <div className="p04-line-top">
                      <span className="form-label">
                        Inspection Results by Line
                      </span>
                      <button
                        type="button"
                        className="p02-compact-btn"
                        onClick={() =>
                          setRmLines((p) => [
                            ...p,
                            {
                              ipc_line_id: '',
                              accepted_quantity: '0',
                              damaged_quantity: '0',
                              rejected_quantity: '0',
                              accepted_value: '0.00',
                              finding_reason: '',
                            },
                          ])
                        }
                      >
                        + Add Inspection Line
                      </button>
                    </div>
                    <div className="p04-lines-list">
                      {rmLines.map((rl, idx) => (
                        <div key={idx} className="p04-line-card">
                          <div className="p03-two-col">
                            <div className="form-group">
                              <label className="form-label">Count Line Reference</label>
                              <input
                                className="form-control"
                                required
                                value={rl.ipc_line_id}
                                onChange={(e) =>
                                  setRmLines((p) => p.map((x, i) => (i === idx ? { ...x, ipc_line_id: e.target.value } : x)))
                                }
                              />
                            </div>
                            <div className="form-group">
                              <label className="form-label">Finding / Notes</label>
                              <input
                                className="form-control"
                                value={rl.finding_reason}
                                onChange={(e) =>
                                  setRmLines((p) =>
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
                                  setRmLines((p) =>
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
                                  setRmLines((p) =>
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
                                  setRmLines((p) =>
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
                                setRmLines((p) =>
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
                      <label className="form-label">Date &amp; Time Inspected</label>
                      <input
                        className="form-control"
                        required
                        value={inspectedAt}
                        onChange={(e) => setInspectedAt(e.target.value)}
                      />
                    </div>
                    <div className="form-group">
                      <label className="form-label">Technical Representative (optional)</label>
                      <input
                        className="form-control"
                        value={techRepId}
                        onChange={(e) => setTechRepId(e.target.value)}
                      />
                    </div>
                    <div className="form-group">
                      <label className="form-label">Inspection Notes</label>
                      <input
                        className="form-control"
                        required
                        value={inspectionNotes}
                        onChange={(e) => setInspectionNotes(e.target.value)}
                      />
                    </div>
                  </div>
                )}

                {actionEndpoint === 'postRm' && (
                  <div className="form-group">
                    <label className="form-label">Signed Acknowledgment Reference</label>
                    <input
                      className="form-control"
                      required
                      value={acknowledgmentId}
                      onChange={(e) => setAcknowledgmentId(e.target.value)}
                    />
                  </div>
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
                        <button type="button" className="p02-compact-btn" onClick={() => setSelectedRmId(r.id)}>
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
