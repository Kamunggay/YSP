import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { apiMutate, ContractApiError, formatManilaTime } from '../api/client.ts';
import { readAuthorizedPages } from '../api/pagination.ts';
import type { AllEvidencePurpose, Stage2EvidenceByteBinding } from '../api/stage2Types.ts';
import type { EvidenceCandidate } from '../api/stage3Types.ts';
import { stage2EvidenceStore } from '../state/stage2EvidenceStore.ts';
import type { SessionEvidenceRecord } from '../state/stage2EvidenceStore.ts';
import { SearchableRecordPicker } from './Stage2RecordPicker.tsx';
import type { SearchablePickerOption } from './Stage2RecordPicker.tsx';

export type EvidenceMediaType = 'application/pdf' | 'image/png' | 'image/jpeg';

interface Stage2EvidenceUploaderProps {
  chapterId: string;
  purpose: AllEvidencePurpose;
  recordId: string;
  recordLabel: string;
  selectedBinding: Stage2EvidenceByteBinding | null;
  onSelectBinding: (binding: Stage2EvidenceByteBinding | null) => void;
  onSelectCandidateMetadata?: (
    meta: { mediaType?: EvidenceMediaType; version?: number } | null,
  ) => void;
  disabled?: boolean;
  helperText?: string;
  accept?: string;
  reloadToken?: number;
  fetchCandidates?: boolean;
  onCandidatesReconciled?: () => void;
}

interface EvidenceUploadApiResult {
  evidence_id: string;
  version_id: string;
  version?: number;
  attachments: Array<{ attachment_id: string; sha256: string; media_type?: EvidenceMediaType }>;
}

function normalizeEvidenceMediaType(raw: string | undefined): EvidenceMediaType | undefined {
  if (raw === 'application/pdf' || raw === 'image/png' || raw === 'image/jpeg') {
    return raw;
  }
  return undefined;
}

export function Stage2EvidenceUploader({
  chapterId,
  purpose,
  recordId,
  recordLabel,
  selectedBinding,
  onSelectBinding,
  onSelectCandidateMetadata,
  disabled = false,
  helperText,
  accept,
  reloadToken = 0,
  fetchCandidates = true,
  onCandidatesReconciled,
}: Stage2EvidenceUploaderProps) {
  const fileInputId = useId();
  const pickerUid = useId();
  const [files, setFiles] = useState<FileList | null>(null);
  const [fileInputKey, setFileInputKey] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [records, setRecords] = useState<SessionEvidenceRecord[]>(() =>
    stage2EvidenceStore.list(chapterId, purpose),
  );
  const [serverCandidates, setServerCandidates] = useState<SessionEvidenceRecord[]>([]);
  const uploadGenRef = useRef(0);
  const loadGenRef = useRef(0);
  const contextRef = useRef({ chapterId, purpose, recordId });

  useEffect(() => {
    contextRef.current = { chapterId, purpose, recordId };
    uploadGenRef.current += 1;
    setFiles(null);
    setFileInputKey((k) => k + 1);
    setError(null);
    setBusy(false);
    setRecords(stage2EvidenceStore.list(chapterId, purpose));
  }, [chapterId, purpose, recordId]);

  useEffect(() => {
    const targetChapter = chapterId;
    const targetPurpose = purpose;
    const targetRecord = recordId.trim();
    const targetLabel = recordLabel;
    const gen = ++loadGenRef.current;

    if (!fetchCandidates || !targetChapter || !targetRecord) {
      setServerCandidates([]);
      return;
    }

    const isStillCurrent = () =>
      loadGenRef.current === gen &&
      contextRef.current.chapterId === targetChapter &&
      contextRef.current.purpose === targetPurpose &&
      contextRef.current.recordId.trim() === targetRecord;

    void readAuthorizedPages<EvidenceCandidate>(
      `/api/v1/chapters/${targetChapter}/candidates/evidence`,
      isStillCurrent,
      {
        purpose: targetPurpose,
        record_id: targetRecord,
      },
    )
      .then((items) => {
        if (!isStillCurrent()) {
          return;
        }
        const mapped: SessionEvidenceRecord[] = items
          .filter((item) => item.technical_state === 'ready' && item.attachments.length > 0)
          .map((item) => ({
            chapterId: targetChapter,
            purpose: targetPurpose,
            recordId: item.target.record_id,
            label: `${targetLabel} — ${item.uploaded_by_name} (v${item.version})`,
            version: item.version,
            uploadedAt: item.uploaded_at,
            mediaType: normalizeEvidenceMediaType(item.attachments[0]?.media_type),
            binding: {
              evidence_id: item.evidence_id,
              version_id: item.version_id,
              attachments: item.attachments.map((att) => ({
                attachment_id: att.attachment_id,
                sha256: att.sha256,
              })),
            },
          }));
        setServerCandidates(mapped);
        onCandidatesReconciled?.();
      })
      .catch((failure: unknown) => {
        if (!isStillCurrent()) {
          return;
        }
        // Gracefully tolerate unready record_id or Stage 3 routes awaiting merge while surfacing unexpected server failures.
        if (
          failure instanceof ContractApiError &&
          (failure.status === 400 ||
            failure.status === 403 ||
            failure.status === 404 ||
            failure.status === 422)
        ) {
          setServerCandidates([]);
          onCandidatesReconciled?.();
          return;
        }
        setServerCandidates([]);
      });
  }, [chapterId, fetchCandidates, onCandidatesReconciled, purpose, recordId, recordLabel, reloadToken]);

  useEffect(() => {
    return stage2EvidenceStore.subscribe(() => {
      setRecords(stage2EvidenceStore.list(chapterId, purpose));
    });
  }, [chapterId, purpose]);

  const activeRecords = useMemo(() => {
    const merged = new Map<string, SessionEvidenceRecord>();
    if (recordId.trim()) {
      for (const candidate of serverCandidates) {
        if (candidate.chapterId === chapterId && candidate.purpose === purpose) {
          merged.set(candidate.binding.evidence_id, candidate);
        }
      }
    }
    for (const entry of records) {
      if (entry.chapterId === chapterId && entry.purpose === purpose) {
        const existing = merged.get(entry.binding.evidence_id);
        merged.set(entry.binding.evidence_id, {
          ...entry,
          mediaType: entry.mediaType ?? existing?.mediaType,
        });
      }
    }
    return Array.from(merged.values());
  }, [chapterId, purpose, recordId, records, serverCandidates]);

  const pickerOptions: Array<SearchablePickerOption<SessionEvidenceRecord>> = useMemo(
    () =>
      activeRecords.map((entry) => ({
        id: entry.binding.evidence_id,
        primaryLabel: entry.label,
        secondaryLabel: `${formatManilaTime(entry.uploadedAt)} · v${entry.version} · ${entry.binding.attachments.length} attachment(s)`,
        badge: entry.recordId === recordId ? 'This record' : `Rev v${entry.version}`,
        badgeTone: entry.recordId === recordId ? 'ready' : 'neutral',
        searchText: `${entry.binding.evidence_id} ${entry.recordId} ${entry.label}`,
        meta: entry,
      })),
    [activeRecords, recordId],
  );

  async function handleUpload() {
    if (disabled) {
      return;
    }
    if (!files || files.length === 0) {
      setError('Select at least one image or PDF scan first.');
      return;
    }
    const targetChapter = chapterId;
    const targetPurpose = purpose;
    const targetRecord = recordId.trim();
    const targetLabel = recordLabel;
    if (!targetRecord) {
      setError('Save or select the record first before attaching a document.');
      return;
    }

    const gen = ++uploadGenRef.current;
    setBusy(true);
    setError(null);
    try {
      const fd = new FormData();
      fd.append('purpose', targetPurpose);
      fd.append('record_id', targetRecord);
      for (const f of Array.from(files)) {
        fd.append('attachments', f, f.name);
      }
      const fileNames = Array.from(files)
        .map((f) => f.name)
        .join(', ');
      const { result } = await apiMutate<EvidenceUploadApiResult>(
        'POST',
        `/api/v1/chapters/${targetChapter}/evidence`,
        fd,
      );
      const data = result.data;
      const version = data.version ?? 1;
      const uploadedMediaType =
        normalizeEvidenceMediaType(data.attachments[0]?.media_type) ??
        normalizeEvidenceMediaType(files[0]?.type);
      const binding: Stage2EvidenceByteBinding = {
        evidence_id: data.evidence_id,
        version_id: data.version_id,
        attachments: data.attachments.map((att) => ({
          attachment_id: att.attachment_id,
          sha256: att.sha256,
        })),
      };

      const isCurrentContext =
        contextRef.current.chapterId === targetChapter &&
        contextRef.current.purpose === targetPurpose &&
        contextRef.current.recordId.trim() === targetRecord &&
        uploadGenRef.current === gen;

      if (contextRef.current.chapterId === targetChapter) {
        stage2EvidenceStore.record({
          chapterId: targetChapter,
          purpose: targetPurpose,
          recordId: targetRecord,
          label: `${targetLabel} — ${fileNames}`,
          version,
          uploadedAt: new Date().toISOString(),
          mediaType: uploadedMediaType,
          binding,
        });
      }
      if (!isCurrentContext) {
        return;
      }
      onSelectBinding(binding);
      onSelectCandidateMetadata?.({ mediaType: uploadedMediaType, version });
      setFiles(null);
      setFileInputKey((k) => k + 1);
    } catch (err) {
      if (
        contextRef.current.chapterId === targetChapter &&
        contextRef.current.purpose === targetPurpose &&
        contextRef.current.recordId.trim() === targetRecord &&
        uploadGenRef.current === gen
      ) {
        setError(err instanceof Error ? err.message : 'Unable to upload supporting document.');
      }
    } finally {
      if (uploadGenRef.current === gen) {
        setBusy(false);
      }
    }
  }

  return (
    <div className="s2-evidence-box">
      <div className="s2-evidence-grid">
        <SearchableRecordPicker<SessionEvidenceRecord>
          id={`s2-ev-picker-${purpose}-${pickerUid}`}
          label={`Attached Document (${purpose.replaceAll('_', ' ')})`}
          valueId={selectedBinding?.evidence_id ?? ''}
          options={pickerOptions}
          onSelect={(opt) => {
            onSelectBinding(opt ? opt.meta.binding : null);
            onSelectCandidateMetadata?.(
              opt
                ? {
                    mediaType: opt.meta.mediaType,
                    version: opt.meta.version,
                  }
                : null,
            );
          }}
          disabled={disabled}
          placeholder="Select an uploaded file..."
          emptyMessage="Upload a scan below or choose an existing document."
        />

        <div className="form-group">
          <label className="form-label" htmlFor={fileInputId}>
            Upload Signed Scan (PDF / Image)
          </label>
          <div className="s2-file-row">
            <input
              key={fileInputKey}
              id={fileInputId}
              type="file"
              accept={accept}
              multiple
              disabled={disabled || busy}
              className="form-control"
              onChange={(e) => setFiles(e.target.files)}
            />
            <button
              type="button"
              className="btn-batcave-secondary p02-compact-btn"
              disabled={disabled || busy || !files || files.length === 0}
              onClick={() => void handleUpload()}
            >
              {busy ? 'Uploading...' : 'Upload & Attach'}
            </button>
          </div>
          {helperText && <div className="s2-muted-sm">{helperText}</div>}
        </div>
      </div>

      {selectedBinding && (
        <div className="s2-binding-chip">
          <span className="s2-badge is-ready">Attached File</span>
          <span className="s2-mono-pill">
            Ref {selectedBinding.evidence_id.slice(0, 8)}…
          </span>
          <span className="s2-muted-sm">
            {selectedBinding.attachments.length} file(s) attached
          </span>
        </div>
      )}

      {error && (
        <div className="s2-inline-alert is-danger" role="alert">
          {error}
        </div>
      )}
    </div>
  );
}
