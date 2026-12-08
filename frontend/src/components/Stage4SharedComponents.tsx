import { useState } from 'react';
import { AlertToneIcon } from './AppIcons.tsx';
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
      <div className="batcave-alert-row">
        <span className="batcave-alert-icon is-error" aria-hidden="true">
          <AlertToneIcon tone="error" size={16} />
        </span>
        <div className="batcave-alert-body">
          <strong className="batcave-alert-title">{conflict.error.message}</strong>
          <span className="s2-muted-sm">
            {conflict.failed_intent_committed
              ? 'Attempt was logged in the audit trail.'
              : 'No changes were saved.'}
          </span>
          {conflict.setup_blockers.length > 0 && (
            <ul className="batcave-alert-list">
              {conflict.setup_blockers.map((b, i) => (
                <li key={`${b.setting_key ?? 'setup'}-${i}`}>
                  {b.setting_key && <strong>{formatSettingKey(b.setting_key)}: </strong>}
                  {b.message ?? b.code ?? 'Required policy setup is incomplete.'}
                </li>
              ))}
            </ul>
          )}
          {conflict.closure_blockers && conflict.closure_blockers.length > 0 && (
            <ul className="batcave-alert-list">
              {conflict.closure_blockers.map((b, i) => (
                <li key={`${b.code}-${b.resource_id}-${i}`}>{b.message}</li>
              ))}
            </ul>
          )}
        </div>
      </div>
      {onSyncLatest && (
        <div className="s2-btn-row">
          <button
            type="button"
            className="btn-batcave-secondary p02-compact-btn"
            onClick={() => onSyncLatest(conflict.current)}
          >
            {conflict.current ? 'Reload Latest' : 'Dismiss'}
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
        <div className="batcave-alert-row">
          <span className="batcave-alert-icon is-success" aria-hidden="true">
            <AlertToneIcon tone="success" size={16} />
          </span>
          <div className="batcave-alert-body">
            <span>All booth stock, paper receipt, adjustment, and cash reconciliation checks are complete.</span>
          </div>
        </div>
      </div>
    );
  }
  return (
    <div className="s2-inline-alert is-warning" role="region" aria-label="Booth closure blockers">
      <div className="batcave-alert-row">
        <span className="batcave-alert-icon is-warning" aria-hidden="true">
          <AlertToneIcon tone="warning" size={16} />
        </span>
        <div className="batcave-alert-body">
          <strong className="batcave-alert-title">Booth Closure Blocked ({blockers.length})</strong>
          <ul className="batcave-alert-list">
            {blockers.map((b, idx) => (
              <li key={`${b.code}-${b.resource_id}-${idx}`}>
                <span>{b.message}</span>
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
      </div>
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
    <div className="s2-panel" role="region" aria-label="Adjustment approval route">
      <div className="p03-card-header-row">
        <div>
          <h4 className="s2-panel-title">Approval Route &amp; Independence Check</h4>
          <p className="s2-panel-sub">
            Preparer: <strong>{adj.prepared_by.display_name}</strong> · Affected custodians cannot approve
            their own variance or damage adjustments ({adj.affected_custodian_user_ids.length} listed)
          </p>
        </div>
        <div className="p03-chip-wrap">
          {route.requires_independent_co_approver && (
            <span className="s2-badge is-warning">Independent Co-Approver Required</span>
          )}
          <span className={`s2-badge ${route.remaining_slots.length === 0 ? 'is-ready' : 'is-warning'}`}>
            Remaining approvals: {route.remaining_slots.length}
          </span>
        </div>
      </div>

      {independence.barredAsPreparerOrCustodian && (
        <div className="s2-inline-alert is-warning" role="alert">
          You are listed as the preparer or an affected custodian for this adjustment and cannot sign
          this approval (an independent reviewer is required).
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
                        ({formatDutyName(recorded.duty)}) · Rev. {recorded.material_version} ·{' '}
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
      setStatusText('Enter the submission reference from the interrupted request.');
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
        setStatusText('Completed submission found. Do not submit a duplicate request.');
        onRecovered?.(found);
      } else {
        setStatusText(
          'No completed submission was found for that reference under your account.',
        );
      }
    } catch (err) {
      setStatusText(err instanceof Error ? err.message : 'Unable to check submission status.');
    } finally {
      setBusy(false);
    }
  }

  async function lookupById() {
    const trimmedId = operationId.trim();
    if (!trimmedId) {
      setStatusText('Enter the saved receipt reference.');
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
        setStatusText('Submission receipt loaded.');
        onRecovered?.(found);
      } else {
        setStatusText('No submission receipt was found for that reference under your account.');
      }
    } catch (err) {
      setStatusText(err instanceof Error ? err.message : 'Unable to load submission receipt.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <details className="s2-panel">
      <summary className="s2-panel-title">
        Submission Status Lookup
      </summary>
      <p className="s2-panel-sub">
        Checks whether an interrupted submission went through for your account without resubmitting it.
      </p>
      <div className="s2-grid-2">
        <label className="form-group">
          <span className="form-label">Action</span>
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
              Check Status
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
              View Receipt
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
        <div className="batcave-alert-row">
          <span className={`batcave-alert-icon ${realtimeStatus === 'denied' ? 'is-error' : 'is-warning'}`} aria-hidden="true">
            <AlertToneIcon tone={realtimeStatus === 'denied' ? 'error' : 'warning'} size={16} />
          </span>
          <div className="batcave-alert-body">
            <strong className="batcave-alert-title">Live Updates Reconnecting — Submissions Paused</strong>
            <span>{holdReason}</span>
          </div>
        </div>
        {onResync && (
          <button
            type="button"
            className="btn-batcave-secondary p02-compact-btn"
            onClick={onResync}
          >
            Reconnect &amp; Refresh
          </button>
        )}
      </div>
    </div>
  );
}
