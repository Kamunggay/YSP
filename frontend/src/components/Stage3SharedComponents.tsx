import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { AlertToneIcon } from './AppIcons.tsx';
import { apiMutate, formatManilaTime } from '../api/client.ts';
import {
  classifyClockDeadline,
  detectDirtyMaterialConflict,
  toNullableTrimmed,
} from '../api/stage3Client.ts';
import type {
  CustomerReleaseCanvasStrokeMetadata,
  FinancialResolutionObligation,
  SalesOrder,
  SoStockReservation,
  Stage3ConflictPayload,
} from '../api/stage3Types.ts';
import type {
  AllEvidencePurpose,
  Stage2EvidenceByteBinding,
} from '../api/stage2Types.ts';
import { stage2EvidenceStore } from '../state/stage2EvidenceStore.ts';

function formatRemainingDuration(remainingMs: number | null): string {
  if (remainingMs === null) {
    return '—';
  }
  if (remainingMs <= 0) {
    return 'Expired';
  }
  const totalMinutes = Math.floor(remainingMs / 60_000);
  const days = Math.floor(totalMinutes / (24 * 60));
  const hours = Math.floor((totalMinutes % (24 * 60)) / 60);
  const mins = totalMinutes % 60;
  if (days > 0) {
    return `${days}d ${hours}h`;
  }
  if (hours > 0) {
    return `${hours}h ${mins}m`;
  }
  return `${Math.max(1, mins)}m`;
}

export function DirtyMaterialConflictBar({
  dirtyBaseMaterialVersion,
  serverMaterialVersion,
  recordLabel,
  onKeepEdits,
  onReloadLatest,
}: {
  dirtyBaseMaterialVersion: number | null;
  serverMaterialVersion: number | null | undefined;
  recordLabel: string;
  onKeepEdits: () => void;
  onReloadLatest: () => void;
}) {
  if (!detectDirtyMaterialConflict(dirtyBaseMaterialVersion, serverMaterialVersion)) {
    return null;
  }
  return (
    <div className="s2-inline-alert is-warning s3-conflict-bar" role="alert">
      <div className="batcave-alert-row">
        <span className="batcave-alert-icon is-warning" aria-hidden="true">
          <AlertToneIcon tone="warning" size={16} />
        </span>
        <div className="batcave-alert-body">
          <strong className="batcave-alert-title">Newer Update Available ({recordLabel})</strong>
          <span>
            This record was updated to Rev. {serverMaterialVersion} while you were editing Rev.{' '}
            {dirtyBaseMaterialVersion}. Your unsaved edits are kept safely while you work.
          </span>
        </div>
      </div>
      <div className="s2-btn-row">
        <button
          type="button"
          className="btn-batcave-secondary p02-compact-btn"
          onClick={onKeepEdits}
        >
          Keep My Edits
        </button>
        <button
          type="button"
          className="btn-batcave-primary p02-compact-btn"
          onClick={onReloadLatest}
        >
          Reload Latest (Rev. {serverMaterialVersion})
        </button>
      </div>
    </div>
  );
}

export function Stage3ConflictAlert<T>({
  conflict,
  onReloadLatest,
}: {
  conflict: Stage3ConflictPayload<T> | null;
  onReloadLatest?: ((current: T | null) => void) | null;
}) {
  if (!conflict) {
    return null;
  }
  return (
    <div className="s2-inline-alert is-danger s3-conflict-bar" role="alert">
      <div className="batcave-alert-row">
        <span className="batcave-alert-icon is-error" aria-hidden="true">
          <AlertToneIcon tone="error" size={16} />
        </span>
        <div className="batcave-alert-body">
          <strong className="batcave-alert-title">Could not save changes</strong>
          <span>{conflict.error.message}</span>
          {conflict.setup_blockers.length > 0 && (
            <ul className="batcave-alert-list">
              {conflict.setup_blockers.map((b, i) => (
                <li key={`${b.setting_key ?? 'blocker'}-${i}`}>
                  {b.message ?? b.code ?? 'Chapter setup configuration required'}
                </li>
              ))}
            </ul>
          )}
        </div>
      </div>
      {onReloadLatest && (
        <div className="s2-btn-row">
          <button
            type="button"
            className="btn-batcave-secondary p02-compact-btn"
            onClick={() => onReloadLatest(conflict.current)}
          >
            {conflict.current ? 'Reload Latest' : 'Dismiss'}
          </button>
        </div>
      )}
    </div>
  );
}

export function TwoClocksPanel({
  order,
  nowMs: externalNowMs,
}: {
  order: SalesOrder;
  nowMs?: number;
}) {
  const [tickNowMs, setTickNowMs] = useState(() => Date.now());
  useEffect(() => {
    if (typeof externalNowMs === 'number') {
      return undefined;
    }
    const timer = window.setInterval(() => setTickNowMs(Date.now()), 30_000);
    return () => window.clearInterval(timer);
  }, [externalNowMs]);

  const nowMs = typeof externalNowMs === 'number' ? externalNowMs : tickNowMs;

  const clockRows = useMemo(() => {
    return order.lines.map((line) => {
      const rsv01 = classifyClockDeadline(line.rsv_01_expires_at, nowMs);
      const rsv04 = classifyClockDeadline(line.rsv_04_funding_expires_at, nowMs);
      return {
        line,
        rsv01,
        rsv04,
        hasClock: Boolean(line.rsv_01_expires_at || line.rsv_04_funding_expires_at),
      };
    });
  }, [nowMs, order.lines]);

  const anyClocks = clockRows.some((r) => r.hasClock);

  return (
    <div className="s2-panel">
      <h3 className="s2-panel-title">Order Deadlines</h3>
      <p className="s2-panel-sub">
        All times shown in Manila time. Unpaid stock holds release automatically on expiry without
        forfeiting verified buyer credit; backorder funding deadlines track required deposit completion.
      </p>
      {!anyClocks ? (
        <div className="s2-muted-sm">
          No active payment-hold or backorder-funding deadlines on this order yet.
        </div>
      ) : (
        <div className="s2-table-wrap">
          <table className="s2-table">
            <thead>
              <tr>
                <th>Line</th>
                <th>State</th>
                <th>Payment Hold Deadline</th>
                <th>Backorder Funding Deadline</th>
              </tr>
            </thead>
            <tbody>
              {clockRows.map(({ line, rsv01, rsv04 }) => (
                <tr key={line.id}>
                  <td>Line {line.line_number}</td>
                  <td>
                    <span className="s2-badge is-neutral">{line.demand_state}</span>
                  </td>
                  <td>
                    {line.rsv_01_expires_at ? (
                      <div className="s3-clock-cell">
                        <span
                          className={`s2-badge ${
                            rsv01.urgency === 'expired'
                              ? 'is-danger'
                              : rsv01.urgency === 'critical_soon'
                                ? 'is-warning'
                                : 'is-ready'
                          }`}
                        >
                          {formatRemainingDuration(rsv01.remainingMs)}
                        </span>
                        <span className="s2-muted-sm">
                          {formatManilaTime(line.rsv_01_expires_at)}
                        </span>
                      </div>
                    ) : (
                      <span className="s2-muted-sm">—</span>
                    )}
                  </td>
                  <td>
                    {line.rsv_04_funding_expires_at ? (
                      <div className="s3-clock-cell">
                        <span
                          className={`s2-badge ${
                            rsv04.urgency === 'expired'
                              ? 'is-danger'
                              : rsv04.urgency === 'critical_soon'
                                ? 'is-warning'
                                : 'is-ready'
                          }`}
                        >
                          {formatRemainingDuration(rsv04.remainingMs)}
                        </span>
                        <span className="s2-muted-sm">
                          {formatManilaTime(line.rsv_04_funding_expires_at)}
                        </span>
                      </div>
                    ) : (
                      <span className="s2-muted-sm">—</span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}

export function ObligationsPanel({
  obligations,
  blocksClosure,
}: {
  obligations: FinancialResolutionObligation[];
  blocksClosure: boolean;
}) {
  if (obligations.length === 0) {
    return null;
  }
  return (
    <div className="s2-inline-alert is-warning">
      <strong>
        Pending Refund &amp; Credit Obligations ({obligations.length})
        {blocksClosure ? ' · Blocks Order Closure' : ''}
      </strong>
      <p className="s2-muted-sm">
        Complete refunds, credit reapplications, or supplier follow-ups in Closeout, Adjustments &amp;
        Refunds while preserving all receipt and purchase references.
      </p>
      <div className="s2-table-wrap">
        <table className="s2-table">
          <thead>
            <tr>
              <th>Kind</th>
              <th>Amount (PHP)</th>
              <th>Linked Receipts</th>
              <th>Purchase Ref</th>
              <th>Reason</th>
            </tr>
          </thead>
          <tbody>
            {obligations.map((ob) => (
              <tr key={ob.obligation_id}>
                <td>
                  <span className="s2-badge is-warning">{ob.kind}</span>
                </td>
                <td className="s2-mono-pill">₱{ob.amount_php}</td>
                <td>{ob.or_ids.length > 0 ? ob.or_ids.join(', ') : '—'}</td>
                <td>
                  {ob.repf_id ? `Request ${ob.repf_id.slice(0, 8)}…` : '—'}
                  {ob.po_id ? ` · Order ${ob.po_id.slice(0, 8)}…` : ''}
                </td>
                <td>{ob.reason}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}

export function LineDemandBreakdown({
  order,
  variantLabels,
  unitCodes,
}: {
  order: SalesOrder;
  variantLabels: Map<string, string>;
  unitCodes: Map<string, string>;
}) {
  const reservationsByLine = useMemo(() => {
    const map = new Map<string, SoStockReservation[]>();
    for (const rsv of order.reservations) {
      const list = map.get(rsv.so_line_id) ?? [];
      list.push(rsv);
      map.set(rsv.so_line_id, list);
    }
    return map;
  }, [order.reservations]);

  return (
    <div className="s2-table-wrap">
      <table className="s2-table">
        <thead>
          <tr>
            <th>Line / Variant</th>
            <th>Ordered</th>
            <th>Reserved</th>
            <th>Shortage / Backorder</th>
            <th>Fulfilled / Canceled</th>
            <th>Unit Price &amp; Discount</th>
            <th>Line Net</th>
            <th>Demand State &amp; Intervals</th>
          </tr>
        </thead>
        <tbody>
          {order.lines.map((line) => {
            const rsvList = reservationsByLine.get(line.id) ?? [];
            const vLabel = variantLabels.get(line.variant_id) ?? line.variant_id.slice(0, 8);
            const uCode = unitCodes.get(line.unit_id) ?? line.unit_id.slice(0, 8);
            return (
              <tr key={line.id}>
                <td>
                  <strong>L{line.line_number}</strong> · {vLabel} ({uCode})
                  {line.notes && <div className="s2-muted-sm">{line.notes}</div>}
                </td>
                <td>{line.ordered_quantity}</td>
                <td>{line.reserved_quantity}</td>
                <td>
                  {line.shortage_quantity} short
                  {line.accepted_backorder_quantity !== '0' &&
                  line.accepted_backorder_quantity !== '0.000'
                    ? ` · ${line.accepted_backorder_quantity} backorder`
                    : ''}
                </td>
                <td>
                  {line.fulfilled_quantity} released / {line.canceled_quantity} canceled
                </td>
                <td>
                  {line.approved_unit_price_php ? `₱${line.approved_unit_price_php}` : 'Unpriced'}
                  {Number.parseFloat(line.discount_percent) > 0
                    ? ` (-${line.discount_percent}%)`
                    : ''}
                </td>
                <td>{line.line_net_php ? `₱${line.line_net_php}` : '—'}</td>
                <td>
                  <span className="s2-badge is-neutral">{line.demand_state}</span>
                  {rsvList.map((rsv) => (
                    <div key={rsv.reservation_id} className="s2-muted-sm">
                      {rsv.status}: {rsv.quantity} ({rsv.intervals.length} interval(s))
                    </div>
                  ))}
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

interface StrokePoint {
  x: number;
  y: number;
}

export interface CustomerDrCanvasUploadResult {
  binding: Stage2EvidenceByteBinding;
  mediaType: 'image/png';
  strokeMetadata: CustomerReleaseCanvasStrokeMetadata;
}

/**
 * Interactive recipient signature pad producing PNG evidence uploads and verified
 * `CustomerReleaseCanvasStrokeMetadata` (`stroke_count >= 1`, `point_count >= 2`, `ink_coverage_ratio > 0`).
 */
export function CustomerDrSignaturePad({
  chapterId,
  releaseId,
  recordLabel,
  purpose = 'customer_dr_acknowledgment',
  disabled = false,
  onUploaded,
}: {
  chapterId: string;
  releaseId: string;
  recordLabel: string;
  purpose?: AllEvidencePurpose;
  disabled?: boolean;
  onUploaded: (result: CustomerDrCanvasUploadResult) => void;
}) {
  const canvasId = useId();
  const canvasRef = useRef<HTMLCanvasElement | null>(null);
  const drawingRef = useRef(false);
  const strokesRef = useRef<StrokePoint[][]>([]);
  const startTimeRef = useRef<number | null>(null);

  const [strokeCount, setStrokeCount] = useState(0);
  const [pointCount, setPointCount] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const width = 440;
  const height = 160;

  function redrawCanvas() {
    const canvas = canvasRef.current;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, width, height);
    ctx.strokeStyle = '#111827';
    ctx.lineWidth = 2.4;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    for (const stroke of strokesRef.current) {
      if (stroke.length === 0) continue;
      ctx.beginPath();
      ctx.moveTo(stroke[0].x, stroke[0].y);
      for (let i = 1; i < stroke.length; i += 1) {
        ctx.lineTo(stroke[i].x, stroke[i].y);
      }
      ctx.stroke();
    }
  }

  useEffect(() => {
    strokesRef.current = [];
    startTimeRef.current = null;
    setStrokeCount(0);
    setPointCount(0);
    setError(null);
    redrawCanvas();
  }, [releaseId]);

  function getPoint(e: React.PointerEvent<HTMLCanvasElement>): StrokePoint {
    const rect = e.currentTarget.getBoundingClientRect();
    const scaleX = width / (rect.width || width);
    const scaleY = height / (rect.height || height);
    return {
      x: Math.max(0, Math.min(width, (e.clientX - rect.left) * scaleX)),
      y: Math.max(0, Math.min(height, (e.clientY - rect.top) * scaleY)),
    };
  }

  function handlePointerDown(e: React.PointerEvent<HTMLCanvasElement>) {
    if (disabled || busy) return;
    e.currentTarget.setPointerCapture(e.pointerId);
    drawingRef.current = true;
    if (startTimeRef.current === null) {
      startTimeRef.current = Date.now();
    }
    const pt = getPoint(e);
    strokesRef.current.push([pt]);
    setStrokeCount(strokesRef.current.length);
    setPointCount((prev) => prev + 1);
    setError(null);
    redrawCanvas();
  }

  function handlePointerMove(e: React.PointerEvent<HTMLCanvasElement>) {
    if (!drawingRef.current || disabled || busy) return;
    const currentStroke = strokesRef.current[strokesRef.current.length - 1];
    if (!currentStroke) return;
    const pt = getPoint(e);
    currentStroke.push(pt);
    setPointCount((prev) => prev + 1);
    redrawCanvas();
  }

  function handlePointerUp() {
    drawingRef.current = false;
  }

  function handleClear() {
    strokesRef.current = [];
    startTimeRef.current = null;
    setStrokeCount(0);
    setPointCount(0);
    setError(null);
    redrawCanvas();
  }

  async function handleExportAndBind() {
    if (disabled || busy) return;
    if (!toNullableTrimmed(releaseId)) {
      setError('Prepare or select a delivery receipt before saving a signature.');
      return;
    }
    const canvas = canvasRef.current;
    if (!canvas || strokeCount < 1 || pointCount < 2) {
      setError('Draw a complete recipient signature (at least 1 stroke and 2 points) first.');
      return;
    }
    const ctx = canvas.getContext('2d');
    if (!ctx) {
      setError('Canvas 2D context unavailable.');
      return;
    }
    const imgData = ctx.getImageData(0, 0, width, height).data;
    let nonWhitePixels = 0;
    for (let i = 0; i < imgData.length; i += 4) {
      if (imgData[i] < 240 || imgData[i + 1] < 240 || imgData[i + 2] < 240) {
        nonWhitePixels += 1;
      }
    }
    const inkRatio = Number((nonWhitePixels / (width * height)).toFixed(6));
    if (inkRatio <= 0) {
      setError('No ink strokes detected on signature canvas.');
      return;
    }

    const durationMs = Math.min(
      3_600_000,
      Math.max(120, startTimeRef.current !== null ? Date.now() - startTimeRef.current : 500),
    );
    const strokeMetadata: CustomerReleaseCanvasStrokeMetadata = {
      stroke_count: strokeCount,
      point_count: pointCount,
      canvas_width_px: width,
      canvas_height_px: height,
      captured_duration_ms: durationMs,
      ink_coverage_ratio: inkRatio,
    };

    setBusy(true);
    setError(null);
    try {
      const blob = await new Promise<Blob | null>((resolve) =>
        canvas.toBlob((b) => resolve(b), 'image/png'),
      );
      if (!blob) {
        throw new Error('Could not save signature image.');
      }
      const fd = new FormData();
      fd.append('purpose', purpose);
      fd.append('record_id', releaseId);
      fd.append('attachments', blob, `signature-${releaseId.slice(0, 8)}.png`);

      const { result } = await apiMutate<{
        evidence_id: string;
        version_id: string;
        version?: number;
        attachments: Array<{ attachment_id: string; sha256: string }>;
      }>('POST', `/api/v1/chapters/${chapterId}/evidence`, fd);

      const binding: Stage2EvidenceByteBinding = {
        evidence_id: result.data.evidence_id,
        version_id: result.data.version_id,
        attachments: result.data.attachments.map((att) => ({
          attachment_id: att.attachment_id,
          sha256: att.sha256,
        })),
      };
      stage2EvidenceStore.record({
        chapterId,
        purpose,
        recordId: releaseId,
        label: `${recordLabel} — Recipient Signature`,
        version: result.data.version ?? 1,
        uploadedAt: new Date().toISOString(),
        mediaType: 'image/png',
        binding,
      });
      onUploaded({
        binding,
        mediaType: 'image/png',
        strokeMetadata,
      });
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Unable to save recipient signature.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="s3-signature-pad-wrap">
      <label className="form-label" htmlFor={canvasId}>
        Recipient Signature Pad (Sign Below)
      </label>
      <canvas
        id={canvasId}
        ref={canvasRef}
        width={width}
        height={height}
        className="s3-signature-canvas"
        onPointerDown={handlePointerDown}
        onPointerMove={handlePointerMove}
        onPointerUp={handlePointerUp}
        onPointerCancel={handlePointerUp}
      />
      <div className="s2-btn-row">
        <span className="s2-muted-sm">
          Strokes: {strokeCount} · Points: {pointCount}
        </span>
        <button
          type="button"
          className="btn-batcave-secondary p02-compact-btn"
          disabled={disabled || busy || strokeCount === 0}
          onClick={handleClear}
        >
          Clear Pad
        </button>
        <button
          type="button"
          className="btn-batcave-primary p02-compact-btn"
          disabled={disabled || busy || strokeCount < 1 || pointCount < 2}
          onClick={() => void handleExportAndBind()}
        >
          {busy ? 'Saving Signature...' : 'Save Signature'}
        </button>
      </div>
      {error && (
        <div className="s2-inline-alert is-danger" role="alert">
          {error}
        </div>
      )}
    </div>
  );
}
