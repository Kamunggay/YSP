import { formatDutyName, formatSettingKey } from '../api/access.ts';
import { ContractApiError } from '../api/client.ts';
import type { SettingBlocker } from '../api/types.ts';

const SETUP_STATE_LABELS: Record<string, string> = {
  effective: 'Effective',
  missing: 'Not configured',
  unapproved: 'Pending approval',
  not_effective: 'Not yet effective',
  expired: 'Expired',
  superseded: 'Superseded',
};

export function formatSetupStateLabel(state?: string | null): string {
  if (!state) {
    return 'Unavailable';
  }
  return SETUP_STATE_LABELS[state] ?? state.replace(/_/g, ' ');
}

export function extractSetupBlockers(error: unknown): SettingBlocker[] {
  if (!(error instanceof ContractApiError) || !error.extra) {
    return [];
  }
  const errPayload = error.extra.error as
    | { blockers?: SettingBlocker[]; details?: { blockers?: SettingBlocker[] } }
    | undefined;
  const fromError = Array.isArray(errPayload?.blockers) ? errPayload.blockers : [];
  const fromDetails = Array.isArray(errPayload?.details?.blockers) ? errPayload.details.blockers : [];
  const fromConflict = Array.isArray(error.extra.setup_blockers) ? error.extra.setup_blockers : [];
  const combined = [...fromError, ...fromDetails, ...fromConflict];
  const seen = new Set<string>();
  return combined.filter((blocker) => {
    const key = `${blocker.setting_key ?? ''}:${blocker.state ?? ''}:${blocker.approval_owner ?? blocker.owner_duty ?? ''}`;
    if (seen.has(key)) {
      return false;
    }
    seen.add(key);
    return Boolean(blocker.setting_key || blocker.message || blocker.code);
  });
}

export function formatSetupBlockerLine(blocker: SettingBlocker): {
  title: string;
  detail: string;
} {
  const title = blocker.setting_key
    ? formatSettingKey(blocker.setting_key)
    : blocker.code
      ? formatSettingKey(blocker.code)
      : 'Chapter setup rule';
  const parts: string[] = [];
  if (blocker.state) {
    parts.push(formatSetupStateLabel(blocker.state));
  }
  const owner = blocker.approval_owner ?? blocker.owner_duty;
  if (owner) {
    parts.push(`Requires approval by: ${formatDutyName(owner)}`);
  }
  if (parts.length === 0 && blocker.message) {
    parts.push(blocker.message);
  }
  return {
    title,
    detail: parts.join(' · ') || 'Not currently effective',
  };
}
