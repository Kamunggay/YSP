import { X } from 'lucide-react';
import { ContractApiError } from '../api/client.ts';
import { AlertToneIcon } from './AppIcons.tsx';
import { extractSetupBlockers, formatSetupBlockerLine } from './setupBlockerFormat.ts';

interface OperationBannerProps {
  error: unknown;
  statusMessage?: string | null;
  replayed?: boolean;
  pendingActionKey?: string | null;
  onDismiss?: () => void;
}

export function OperationBanner({
  error,
  statusMessage,
  replayed,
  pendingActionKey,
  onDismiss,
}: OperationBannerProps) {
  return (
    <>
      {replayed && (
        <div className="callout-banner is-info" role="status">
          <span className="batcave-alert-icon is-info" aria-hidden="true">
            <AlertToneIcon tone="info" size={16} />
          </span>
          <div className="batcave-alert-body">
            <strong className="batcave-alert-title">Already saved earlier</strong>
            <span>
              This request was already saved, so the previous result is shown again. Refresh before making further changes.
            </span>
          </div>
        </div>
      )}
      {statusMessage && (
        <div className="callout-banner is-success" role="status">
          <span className="batcave-alert-icon is-success" aria-hidden="true">
            <AlertToneIcon tone="success" size={16} />
          </span>
          <div className="batcave-alert-body">
            <span>{statusMessage}</span>
          </div>
          {onDismiss && (
            <button
              type="button"
              className="batcave-alert-dismiss"
              aria-label="Dismiss message"
              onClick={onDismiss}
            >
              <X size={14} strokeWidth={2.2} aria-hidden="true" />
            </button>
          )}
        </div>
      )}
      {pendingActionKey && (
        <div className="callout-banner is-warning" role="status">
          <span className="batcave-alert-icon is-warning" aria-hidden="true">
            <AlertToneIcon tone="warning" size={16} />
          </span>
          <div className="batcave-alert-body">
            <strong className="batcave-alert-title">Waiting for confirmation</strong>
            <span>
              Reference <span className="p03-mono-inline">{pendingActionKey}</span> is saved for this session so you can check status or safely retry.
            </span>
          </div>
        </div>
      )}
      {error !== null && error !== undefined && <ErrorAlert error={error} />}
    </>
  );
}

function ErrorAlert({ error }: { error: unknown }) {
  if (error instanceof ContractApiError) {
    const blockers = extractSetupBlockers(error);
    const hasDetails =
      Boolean(error.requestId) || (error.extra?.current !== undefined && error.extra.current !== null);
    return (
      <div className="callout-banner is-error" role="alert">
        <span className="batcave-alert-icon is-error" aria-hidden="true">
          <AlertToneIcon tone="error" size={16} />
        </span>
        <div className="batcave-alert-body">
          <strong className="batcave-alert-title">Could not complete action</strong>
          <span>
            {error.message}
            {error.retryAfterSeconds !== undefined &&
              ` Please wait ${error.retryAfterSeconds}s before trying again.`}
          </span>
          {blockers.length > 0 && (
            <ul className="batcave-alert-list" aria-label="Chapter setup blockers">
              {blockers.map((blocker, idx) => {
                const formatted = formatSetupBlockerLine(blocker);
                return (
                  <li key={`${blocker.setting_key ?? 'blocker'}-${idx}`}>
                    <strong>{formatted.title}: </strong>
                    {formatted.detail}
                  </li>
                );
              })}
            </ul>
          )}
          {error.fields.length > 0 && (
            <ul className="batcave-alert-list">
              {error.fields.map((f, idx) => (
                <li key={`${f.pointer}-${idx}`}>
                  {f.pointer ? (
                    <strong>
                      {f.pointer
                        .replace(/^\//, '')
                        .replace(/[/_]/g, ' ')
                        .replace(/\b\w/g, (c) => c.toUpperCase())}
                      :{' '}
                    </strong>
                  ) : null}
                  {f.message}
                </li>
              ))}
            </ul>
          )}
          {hasDetails && (
            <details className="batcave-alert-details">
              <summary>Technical details</summary>
              {error.requestId && (
                <div className="p03-muted-copy">Reference: {error.requestId}</div>
              )}
              {error.extra?.current !== undefined && error.extra.current !== null && (
                <pre className="json-box">{JSON.stringify(error.extra.current, null, 2)}</pre>
              )}
            </details>
          )}
        </div>
      </div>
    );
  }
  return (
    <div className="callout-banner is-error" role="alert">
      <span className="batcave-alert-icon is-error" aria-hidden="true">
        <AlertToneIcon tone="error" size={16} />
      </span>
      <div className="batcave-alert-body">
        <strong className="batcave-alert-title">Something went wrong</strong>
        <span>{error instanceof Error ? error.message : String(error)}</span>
      </div>
    </div>
  );
}
