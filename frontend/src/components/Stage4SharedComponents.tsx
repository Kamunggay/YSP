import { useState } from 'react';
import { formatDutyName, formatSettingKey } from '../api/access.ts';
import { formatManilaTime } from '../api/client.ts';
import {
  evaluateAdjActorIndependence,
  findAdjOperationByKey,
  findBoothOperationByKey,
  findStage4FinanceOperationByKey,
  findStage4ProcurementOperationByKey,
  readAdjOperation,
  readBoothOperation,
  readStage4FinanceOperation,
  readStage4ProcurementOperation,
} from '../api/stage4Client.ts';
import type {
  Adj,
  AdjApprovalSlot,
  AdjOperationName,
  BoothClosureBlocker,
  BoothOperationName,
  FinanceOperationName,
  ProcurementOperationName,
  Stage4ConflictPayload,
} from '../api/stage4Types.ts';
import type { WorkspaceTab } from '../api/types.ts';
import type { RealtimeStatus } from '../realtime/reverbClient.ts';
import { isStage4WriteHeld, stage4WriteHoldReason } from '../workspaces/stage4CloseoutHelpers.ts';

export { isStage4WriteHeld, stage4WriteHoldReason };

export type Stage4RecoveryDomain = 'booth' | 'adj' | 'finance' | 'procurement';

const BOOTH_OPS: readonly BoothOperationName[] = [
  'createBooth',
  'replaceBooth',
  'submitBooth',
  'approveBoothOperational',
  'approveBoothFinancial',
  'returnBoothForRevision',
  'reviseBooth',
  'cancelBooth',
  'closeBooth',
  'prepareBoothCheckout',
  'matchBoothCheckoutAcknowledgment',
  'postBoothCheckout',
  'cancelBoothCheckout',
  'recordBoothFloatMovement',
  'recordBoothLiveSale',
  'allocateBoothManualOrBook',
  'voidBoothManualOrReceipt',
  'reconcileBoothManualOrBook',
  'recordBoothManualSale',
  'recordBoothClosingCount',
  'prepareBoothReturn',
  'matchBoothReturnAcknowledgment',
  'postBoothReturn',
  'cancelBoothReturn',
  'recordBoothRemittance',
  'recordBoothCloseoutReview',
];

const ADJ_OPS: readonly AdjOperationName[] = [
  'createAdj',
  'replaceAdj',
  'submitAdj',
  'recordAdjInspection',
  'recordAdjRecount',
  'approveAdj',
  'returnAdjForRevision',
  'rejectAdj',
  'reviseAdj',
  'postAdj',
  'prepareAdjReplacementHandover',
  'matchAdjReplacementAcknowledgment',
  'postAdjReplacementHandover',
  'recordAdjQuarantineDisposition',
  'cancelAdj',
];

const FINANCE_STAGE4_OPS: readonly FinanceOperationName[] = [
  'createFinancialResolution',
  'approveFinancialResolution',
  'rejectFinancialResolution',
  'executeFinancialResolution',
  'collectUnequalExchangePayment',
];

const PROCUREMENT_STAGE4_OPS: readonly ProcurementOperationName[] = [
  'createSupplierFollowup',
  'recordSupplierFollowupContact',
  'resolveSupplierFollowup',
];

export function Stage4ConflictAlert<T>({
  conflict,
  onSyncLatest,
}: {
  conflict: Stage4ConflictPayload<T> | null;
  onSyncLatest?: ((current: T | null) => void) | null;
}) {
  if (!conflict) {
    return null;
  }
  return (
    <div className="s2-inline-alert is-danger s3-conflict-bar" role="alert">
      <div>
        <strong>{conflict.error.code}:</strong> {conflict.error.message}
        <div className="s2-muted-sm">
          Failed attempt committed: {conflict.failed_intent_committed ? 'yes' : 'no (rolled back)'}
        </div>
        {conflict.setup_blockers.length > 0 && (
          <ul className="s2-compact-list">
            {conflict.setup_blockers.map((b, i) => (
              <li key={`${b.setting_key ?? 'setup'}-${i}`}>
                {b.setting_key && <strong>{formatSettingKey(b.setting_key)}: </strong>}
                {b.message ?? b.code ?? 'Required policy setup is incomplete.'}
              </li>
            ))}
          </ul>
        )}
        {conflict.closure_blockers && conflict.closure_blockers.length > 0 && (
          <ul className="s2-compact-list">
            {conflict.closure_blockers.map((b, i) => (
              <li key={`${b.code}-${b.resource_id}-${i}`}>
                <strong>{b.code}:</strong> {b.message}
              </li>
            ))}
          </ul>
        )}
      </div>
      {onSyncLatest && (
        <div className="s2-btn-row">
          <button
            type="button"
            className="btn-batcave-secondary p02-compact-btn"
            onClick={() => onSyncLatest(conflict.current)}
          >
            {conflict.current ? 'Load Latest Server State' : 'Dismiss'}
          </button>
        </div>
      )}
    </div>
  );
}

export function BoothClosureBlockersCard({
  blockers,
  onJumpToBlocker,
}: {
  blockers: BoothClosureBlocker[];
  onJumpToBlocker?: (blocker: BoothClosureBlocker) => void;
}) {
  if (blockers.length === 0) {
    return (
      <div className="s2-inline-alert is-ready" role="status">
        All booth custody, manual OR, variance/damage ADJ, and financial reconciliation checks are satisfied.
      </div>
    );
  }
  return (
    <div className="s2-inline-alert is-warning" role="region" aria-label="Booth closure blockers">
      <strong>Booth Closure Blocked ({blockers.length})</strong>
      <ul className="s2-compact-list">
        {blockers.map((b, idx) => (
          <li key={`${b.code}-${b.resource_id}-${idx}`}>
            <span>
              <code>{b.code}</code> — {b.message}
            </span>
            {onJumpToBlocker && (
              <>
                {' '}
                <button
                  type="button"
                  className="btn-batcave-secondary p02-compact-btn"
                  onClick={() => onJumpToBlocker(b)}
                >
                  Open Linked Blocker
                </button>
              </>
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}

export function Gov06ApprovalRouteCard({
  adj,
  actorUserId,
  onSelectSlot,
}: {
  adj: Adj;
  actorUserId: string;
  onSelectSlot?: (slot: AdjApprovalSlot) => void;
}) {
  const independence = evaluateAdjActorIndependence(adj, actorUserId);
  const route = adj.approval_route;

  return (
    <div className="s2-panel" role="region" aria-label="ADJ governance approval route">
      <div className="p03-card-header-row">
        <div>
          <h4 className="s2-panel-title">Approval Route &amp; Independence Matrix</h4>
          <p className="s2-panel-sub">
            Preparer: <strong>{adj.prepared_by.display_name}</strong> · Affected custodians blocked from
            variance/damage approval ({adj.affected_custodian_user_ids.length} listed)
          </p>
        </div>
        <div className="p03-chip-wrap">
          {route.requires_independent_co_approver && (
            <span className="s2-badge is-warning">Co-approver / Fallback Required</span>
          )}
          <span className={`s2-badge ${route.remaining_slots.length === 0 ? 'is-ready' : 'is-warning'}`}>
            Remaining slots: {route.remaining_slots.length}
          </span>
        </div>
      </div>

      {independence.barredAsPreparerOrCustodian && (
        <div className="s2-inline-alert is-warning" role="alert">
          You are recorded as the preparer or an affected custodian for this ADJ and cannot sign a
          variance/damage approval slot (<code>403 independence_required</code>).
        </div>
      )}

      {route.blockers.length > 0 && (
        <div className="s2-inline-alert is-warning">
          <strong>Route blockers:</strong> {route.blockers.join(', ')}
        </div>
      )}

      <div className="s2-table-wrap">
        <table className="s2-table">
          <thead>
            <tr>
              <th>Slot</th>
              <th>Allowed Duties</th>
              <th>Alternate Permitted</th>
              <th>Recorded Approval</th>
              <th>Your Eligibility</th>
            </tr>
          </thead>
          <tbody>
            {route.slot_authority.map((sa) => {
              const recorded = route.approvals.find((a) => a.slot === sa.slot);
              const isRemaining = route.remaining_slots.includes(sa.slot);
              const actorCanSign = independence.eligibleSlots.includes(sa.slot);
              return (
                <tr key={sa.slot}>
                  <td>
                    <strong>{sa.slot}</strong>
                  </td>
                  <td>{sa.allowed_duties.map(formatDutyName).join(', ')}</td>
                  <td>{sa.approved_alternate_permitted ? 'Yes' : 'No'}</td>
                  <td>
                    {recorded ? (
                      <span>
                        {recorded.actor?.display_name ??
                          (recorded as unknown as { actor_display_name?: string })
                            .actor_display_name ??
                          'Officer'}{' '}
                        ({formatDutyName(recorded.duty)}) · v{recorded.material_version} ·{' '}
                        {formatManilaTime(recorded.approved_at)}
                        {recorded.alternate_authorization_id
                          ? ` · Alt Auth ${recorded.alternate_authorization_id.slice(0, 8)}…`
                          : ''}
                      </span>
                    ) : isRemaining ? (
                      <span className="s2-badge is-warning">Pending</span>
                    ) : (
                      <span className="s2-muted-sm">Not required</span>
                    )}
                  </td>
                  <td>
                    {recorded ? (
                      <span className="s2-badge is-ready">Signed</span>
                    ) : actorCanSign && onSelectSlot ? (
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        onClick={() => onSelectSlot(sa.slot)}
                      >
                        Select Slot
                      </button>
                    ) : actorCanSign ? (
                      <span className="s2-badge is-ready">Eligible</span>
                    ) : (
                      <span className="s2-muted-sm">Blocked / ineligible</span>
                    )}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </div>
  );
}

export function Stage4OperationRecoveryPanel({
  chapterId,
  domain,
  defaultOperationName,
  lastActionKey,
  lastOperationId,
  onRecovered,
}: {
  chapterId: string;
  domain: Stage4RecoveryDomain;
  defaultOperationName?: string;
  lastActionKey?: string | null;
  lastOperationId?: string | null;
  onRecovered?: (receipt: unknown) => void;
}) {
  const opChoices =
    domain === 'booth'
      ? BOOTH_OPS
      : domain === 'adj'
        ? ADJ_OPS
        : domain === 'finance'
          ? FINANCE_STAGE4_OPS
          : PROCUREMENT_STAGE4_OPS;

  const [opDraft, setOpDraft] = useState<{ prop: string | undefined; value: string }>({
    prop: defaultOperationName,
    value: defaultOperationName ?? opChoices[0],
  });
  const [keyDraft, setKeyDraft] = useState<{ prop: string | null | undefined; value: string }>({
    prop: lastActionKey,
    value: lastActionKey ?? '',
  });
  const [idDraft, setIdDraft] = useState<{ prop: string | null | undefined; value: string }>({
    prop: lastOperationId,
    value: lastOperationId ?? '',
  });
  const operationName = opDraft.prop === defaultOperationName ? opDraft.value : (defaultOperationName ?? opChoices[0]);
  const actionKey = keyDraft.prop === lastActionKey ? keyDraft.value : (lastActionKey ?? '');
  const operationId = idDraft.prop === lastOperationId ? idDraft.value : (lastOperationId ?? '');
  const [busy, setBusy] = useState(false);
  const [statusText, setStatusText] = useState<string | null>(null);
  const [receiptJson, setReceiptJson] = useState<unknown>(null);

  async function lookupByKey() {
    const trimmedKey = actionKey.trim();
    if (!trimmedKey) {
      setStatusText('Enter the original action key (UUID) from the uncertain submission.');
      return;
    }
    setBusy(true);
    setStatusText(null);
    try {
      const found =
        domain === 'booth'
          ? await findBoothOperationByKey(chapterId, operationName as BoothOperationName, trimmedKey)
          : domain === 'adj'
            ? await findAdjOperationByKey(chapterId, operationName as AdjOperationName, trimmedKey)
            : domain === 'finance'
              ? await findStage4FinanceOperationByKey(
                  chapterId,
                  operationName as FinanceOperationName,
                  trimmedKey,
                )
              : await findStage4ProcurementOperationByKey(
                  chapterId,
                  operationName as ProcurementOperationName,
                  trimmedKey,
                );
      setReceiptJson(found);
      if (found) {
        setStatusText('Committed receipt found by action key. Do not submit a duplicate request.');
        onRecovered?.(found);
      } else {
        setStatusText(
          '404 operation_not_found — no committed receipt is visible for your current actor/key. Outcome remains unknown or uncommitted.',
        );
      }
    } catch (err) {
      setStatusText(err instanceof Error ? err.message : 'Unable to recover operation receipt.');
    } finally {
      setBusy(false);
    }
  }

  async function lookupById() {
    const trimmedId = operationId.trim();
    if (!trimmedId) {
      setStatusText('Enter the committed operation receipt UUID.');
      return;
    }
    setBusy(true);
    setStatusText(null);
    try {
      const found =
        domain === 'booth'
          ? await readBoothOperation(chapterId, trimmedId)
          : domain === 'adj'
            ? await readAdjOperation(chapterId, trimmedId)
            : domain === 'finance'
              ? await readStage4FinanceOperation(chapterId, trimmedId)
              : await readStage4ProcurementOperation(chapterId, trimmedId);
      setReceiptJson(found);
      if (found) {
        setStatusText('Committed operation receipt loaded.');
        onRecovered?.(found);
      } else {
        setStatusText('404 operation_not_found for that operation ID under your current authority.');
      }
    } catch (err) {
      setStatusText(err instanceof Error ? err.message : 'Unable to load operation receipt.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <details className="s2-panel">
      <summary className="s2-panel-title">
        Uncertain Operation Receipt Lookup ({domain})
      </summary>
      <p className="s2-panel-sub">
        Checks committed outcome for the original actor only. Lookup never retries an unsafe mutation.
      </p>
      <div className="s2-grid-2">
        <label className="form-group">
          <span className="form-label">Operation Name</span>
          <select
            className="form-control"
            value={operationName}
            onChange={(e) => setOpDraft({ prop: defaultOperationName, value: e.target.value })}
          >
            {opChoices.map((op) => (
              <option key={op} value={op}>
                {op}
              </option>
            ))}
          </select>
        </label>
        <label className="form-group">
          <span className="form-label">Last Submission Reference</span>
          <div className="s2-btn-row">
            <input
              type="text"
              className="form-control"
              value={actionKey}
              onChange={(e) => setKeyDraft({ prop: lastActionKey, value: e.target.value })}
              placeholder={lastActionKey ? 'Auto-filled from recent submission' : 'Optional submission reference'}
            />
            <button
              type="button"
              className="btn-batcave-secondary p02-compact-btn"
              disabled={busy}
              onClick={() => void lookupByKey()}
            >
              Find by Key
            </button>
          </div>
        </label>
      </div>
      <div className="s2-grid-2">
        <label className="form-group">
          <span className="form-label">Saved Receipt Reference</span>
          <div className="s2-btn-row">
            <input
              type="text"
              className="form-control"
              value={operationId}
              onChange={(e) => setIdDraft({ prop: lastOperationId, value: e.target.value })}
              placeholder={lastOperationId ? 'Auto-filled from receipt' : 'Optional receipt reference'}
            />
            <button
              type="button"
              className="btn-batcave-secondary p02-compact-btn"
              disabled={busy}
              onClick={() => void lookupById()}
            >
              Read Receipt
            </button>
          </div>
        </label>
      </div>
      {statusText && (
        <div className="s2-inline-alert is-info" role="status">
          {statusText}
        </div>
      )}
      {receiptJson !== null && (
        <pre className="s2-json-pre">{JSON.stringify(receiptJson, null, 2)}</pre>
      )}
    </details>
  );
}

export function Stage4RouteJumpNote({
  label,
  onNavigate,
}: {
  label: string;
  targetTab?: WorkspaceTab;
  onNavigate: () => void;
}) {
  return (
    <button
      type="button"
      className="btn-batcave-secondary p02-compact-btn"
      onClick={onNavigate}
    >
      {label}
    </button>
  );
}

export function Stage4RealtimeStatusBanner({
  realtimeStatus = 'connected',
  onResync,
}: {
  realtimeStatus?: RealtimeStatus;
  onResync?: () => void;
}) {
  const holdReason = stage4WriteHoldReason(realtimeStatus);
  if (!holdReason) {
    return null;
  }
  const tone = realtimeStatus === 'denied' ? 'is-danger' : 'is-warning';
  return (
    <div
      className={`s2-inline-alert ${tone}`}
      role="status"
      data-stage4-write-held="true"
    >
      <div className="p03-card-header-row">
        <div>
          <strong>Realtime Notice ({realtimeStatus}) — Consequential Writes Held:</strong>{' '}
          {holdReason}
        </div>
        {onResync && (
          <button
            type="button"
            className="btn-batcave-secondary p02-compact-btn"
            onClick={onResync}
          >
            Resync HTTP State
          </button>
        )}
      </div>
    </div>
  );
}
