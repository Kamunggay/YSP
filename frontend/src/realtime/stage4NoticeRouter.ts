import type { Stage1EventNotice } from '../api/types.ts';

export type Stage4EventName =
  | 'stage4.booth.changed.v1'
  | 'stage4.booth-sale.changed.v1'
  | 'stage4.adj.changed.v1'
  | 'stage4.financial-resolution.changed.v1'
  | 'stage4.supplier-followup.changed.v1';

export type Stage4ResourceKind =
  | 'booth'
  | 'booth_sale'
  | 'adj'
  | 'financial_resolution'
  | 'supplier_followup';

export type Stage4RefreshDomain =
  | 'authority'
  | 'chapter_setup'
  | 'evidence'
  | 'booths'
  | 'booth_checkouts'
  | 'booth_float'
  | 'booth_sales'
  | 'booth_manual_or'
  | 'booth_eligible_stock'
  | 'booth_counts'
  | 'booth_returns'
  | 'booth_remittances'
  | 'internal_rfs'
  | 'rf_reservations'
  | 'adjs'
  | 'claim_sources'
  | 'financial_resolutions'
  | 'financial_obligations'
  | 'supplier_followups'
  | 'purchase_orders'
  | 'sales_orders'
  | 'payments'
  | 'stock'
  | 'alerts'
  | 'reports_booths'
  | 'reports_finance'
  | 'reports_control';

export const STAGE4_EVENT_NAMES: readonly Stage4EventName[] = [
  'stage4.booth.changed.v1',
  'stage4.booth-sale.changed.v1',
  'stage4.adj.changed.v1',
  'stage4.financial-resolution.changed.v1',
  'stage4.supplier-followup.changed.v1',
] as const;

const STAGE4_EVENT_SET = new Set<string>(STAGE4_EVENT_NAMES);

const STAGE4_EVENT_RESOURCE_KIND: Record<Stage4EventName, Stage4ResourceKind> = {
  'stage4.booth.changed.v1': 'booth',
  'stage4.booth-sale.changed.v1': 'booth_sale',
  'stage4.adj.changed.v1': 'adj',
  'stage4.financial-resolution.changed.v1': 'financial_resolution',
  'stage4.supplier-followup.changed.v1': 'supplier_followup',
};

const CLOSED_STAGE4_ENVELOPE_KEYS = new Set([
  'event_name',
  'event_id',
  'committed_at',
  'chapter_id',
  'resource_kind',
  'resource_id',
  'resource_version',
  'material_version',
]);

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const UTC_MICRO_RE = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/;
const MAX_INT32 = 2_147_483_647;

const STAGE4_EVENT_DOMAINS: Record<Stage4EventName, Stage4RefreshDomain[]> = {
  'stage4.booth.changed.v1': [
    'booths',
    'booth_checkouts',
    'booth_float',
    'booth_counts',
    'booth_returns',
    'booth_remittances',
    'booth_eligible_stock',
    'booth_sales',
    'booth_manual_or',
    'internal_rfs',
    'alerts',
    'reports_control',
    'reports_finance',
    'reports_booths',
  ],
  'stage4.booth-sale.changed.v1': [
    'booth_sales',
    'booth_eligible_stock',
    'booth_manual_or',
    'booth_remittances',
    'booths',
    'claim_sources',
    'alerts',
    'reports_control',
    'reports_finance',
    'reports_booths',
  ],
  'stage4.adj.changed.v1': [
    'adjs',
    'claim_sources',
    'booths',
    'booth_eligible_stock',
    'financial_resolutions',
    'supplier_followups',
    'alerts',
    'reports_control',
    'reports_finance',
    'reports_booths',
  ],
  'stage4.financial-resolution.changed.v1': [
    'financial_resolutions',
    'financial_obligations',
    'adjs',
    'booths',
    'booth_remittances',
    'sales_orders',
    'payments',
    'alerts',
    'reports_control',
    'reports_finance',
    'reports_booths',
  ],
  'stage4.supplier-followup.changed.v1': [
    'supplier_followups',
    'adjs',
    'financial_resolutions',
    'financial_obligations',
    'purchase_orders',
    'sales_orders',
    'alerts',
    'reports_control',
    'reports_finance',
  ],
};

const STAGE4_INHERITED_DOMAINS: Record<string, Stage4RefreshDomain[]> = {
  'stage1.authority.changed.v1': ['authority'],
  'stage1.chapter-setup.changed.v1': ['chapter_setup', 'alerts'],
  'stage1.internal-rf.changed.v1': [
    'internal_rfs',
    'rf_reservations',
    'booth_checkouts',
    'booths',
    'alerts',
    'reports_control',
  ],
  'stage1.paper-evidence.changed.v1': [
    'evidence',
    'booth_checkouts',
    'booth_manual_or',
    'booth_counts',
    'booth_returns',
    'booth_remittances',
    'adjs',
    'financial_resolutions',
    'supplier_followups',
  ],
  'stage1.stock-lot.changed.v1': [
    'stock',
    'booth_eligible_stock',
    'reports_booths',
    'alerts',
    'reports_control',
  ],
  'stage2.purchase-order.changed.v1': [
    'purchase_orders',
    'supplier_followups',
    'financial_obligations',
    'alerts',
    'reports_control',
  ],
  'stage3.payment.changed.v1': [
    'payments',
    'claim_sources',
    'financial_obligations',
    'alerts',
    'reports_control',
    'reports_finance',
  ],
  'stage3.sales-order.changed.v1': [
    'sales_orders',
    'claim_sources',
    'financial_obligations',
    'alerts',
    'reports_control',
    'reports_finance',
  ],
};

function isPositiveInt32(value: unknown): value is number {
  return (
    typeof value === 'number' &&
    Number.isInteger(value) &&
    value >= 1 &&
    value <= MAX_INT32
  );
}

export function isStage4EventName(eventName: string): eventName is Stage4EventName {
  return STAGE4_EVENT_SET.has(eventName);
}

/**
 * Validates the closed 8-field `contracts/stage4/events.schema.yaml` envelope.
 * Rejects extra fields (amounts, receipt refs, payer/recipient info, notes, evidence),
 * malformed UUIDs, non-microsecond UTC timestamps, mismatched resource_kind, and invalid versions.
 */
export function parseStage4RealtimeEnvelope(raw: unknown): Stage1EventNotice | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
    return null;
  }
  const obj = raw as Record<string, unknown>;
  const keys = Object.keys(obj);
  if (keys.length !== CLOSED_STAGE4_ENVELOPE_KEYS.size) {
    return null;
  }
  for (const key of keys) {
    if (!CLOSED_STAGE4_ENVELOPE_KEYS.has(key)) {
      return null;
    }
  }
  if (typeof obj.event_name !== 'string' || !isStage4EventName(obj.event_name)) {
    return null;
  }
  if (typeof obj.event_id !== 'string' || !UUID_RE.test(obj.event_id)) {
    return null;
  }
  if (
    typeof obj.committed_at !== 'string' ||
    !UTC_MICRO_RE.test(obj.committed_at) ||
    !Number.isFinite(Date.parse(obj.committed_at))
  ) {
    return null;
  }
  if (typeof obj.chapter_id !== 'string' || !UUID_RE.test(obj.chapter_id)) {
    return null;
  }
  if (obj.resource_kind !== STAGE4_EVENT_RESOURCE_KIND[obj.event_name]) {
    return null;
  }
  if (typeof obj.resource_id !== 'string' || !UUID_RE.test(obj.resource_id)) {
    return null;
  }
  if (!isPositiveInt32(obj.resource_version) || !isPositiveInt32(obj.material_version)) {
    return null;
  }
  return obj as unknown as Stage1EventNotice;
}

export function allowsEqualVersionUnseenRefreshStage4(eventName: string): boolean {
  return isStage4EventName(eventName);
}

export function getStage4RefreshDomainsForNotice(notice: Stage1EventNotice): Stage4RefreshDomain[] {
  if (isStage4EventName(notice.event_name)) {
    return STAGE4_EVENT_DOMAINS[notice.event_name];
  }
  return STAGE4_INHERITED_DOMAINS[notice.event_name] ?? [];
}

export type Stage4NoticeAcceptResult =
  | { accepted: true; notice: Stage1EventNotice; domains: Stage4RefreshDomain[] }
  | {
      accepted: false;
      reason: 'invalid_envelope' | 'duplicate_event' | 'foreign_chapter' | 'stale_version';
    };

/**
 * Tracks user+chapter scoped event deduplication, monotonic version gating,
 * unseen equal-version invalidation (for nested float, count, remittance,
 * approval, quarantine, and supplier-contact changes), and reconnect hint buffering
 * per `contracts/stage4/notifications.md`.
 */
export class Stage4NoticeTracker {
  private readonly seenEventIds = new Set<string>();
  private readonly reconciledVersions = new Map<string, number>();
  private readonly bufferedHints: Array<{ notice: Stage1EventNotice; domains: Stage4RefreshDomain[] }> = [];
  private activeScopeKey = '';

  setContext(userId: string | null, chapterId: string | null): void {
    const nextScope = `${userId ?? 'anon'}::${chapterId ?? 'none'}`;
    if (nextScope !== this.activeScopeKey) {
      this.activeScopeKey = nextScope;
      this.clear();
    }
  }

  clear(): void {
    this.seenEventIds.clear();
    this.reconciledVersions.clear();
    this.bufferedHints.length = 0;
  }

  seedVersion(
    chapterId: string,
    resourceKind: Stage4ResourceKind,
    resourceId: string,
    version: number,
    userId?: string | null,
  ): void {
    const userPrefix = userId ?? (this.activeScopeKey.split('::')[0] || 'anon');
    const key = `${userPrefix}::${chapterId}::${resourceKind}::${resourceId}`;
    const existing = this.reconciledVersions.get(key);
    if (existing === undefined || version > existing) {
      this.reconciledVersions.set(key, version);
    }
  }

  evaluate(
    raw: unknown,
    activeChapterId: string | null,
    activeUserId: string | null = null,
  ): Stage4NoticeAcceptResult {
    const notice = parseStage4RealtimeEnvelope(raw);
    if (!notice) {
      return { accepted: false, reason: 'invalid_envelope' };
    }
    if (this.seenEventIds.has(notice.event_id)) {
      return { accepted: false, reason: 'duplicate_event' };
    }
    if (activeChapterId && notice.chapter_id !== activeChapterId) {
      return { accepted: false, reason: 'foreign_chapter' };
    }

    this.seenEventIds.add(notice.event_id);
    if (this.seenEventIds.size > 500) {
      const oldest = this.seenEventIds.values().next().value;
      if (oldest) {
        this.seenEventIds.delete(oldest);
      }
    }

    if (notice.resource_id && typeof notice.resource_version === 'number') {
      const userPrefix = activeUserId ?? (this.activeScopeKey.split('::')[0] || 'anon');
      const key = `${userPrefix}::${notice.chapter_id ?? 'global'}::${notice.resource_kind}::${notice.resource_id}`;
      const previous = this.reconciledVersions.get(key);
      if (previous !== undefined) {
        if (notice.resource_version < previous) {
          return { accepted: false, reason: 'stale_version' };
        }
        if (
          notice.resource_version === previous &&
          !allowsEqualVersionUnseenRefreshStage4(notice.event_name)
        ) {
          return { accepted: false, reason: 'stale_version' };
        }
      }
      if (previous === undefined || notice.resource_version > previous) {
        this.reconciledVersions.set(key, notice.resource_version);
      }
    }

    return {
      accepted: true,
      notice,
      domains: getStage4RefreshDomainsForNotice(notice),
    };
  }

  bufferReconnectHint(notice: Stage1EventNotice): void {
    const domains = getStage4RefreshDomainsForNotice(notice);
    if (domains.length > 0) {
      this.bufferedHints.push({ notice, domains });
    }
  }

  drainReconnectHints(): Stage4RefreshDomain[] {
    if (this.bufferedHints.length === 0) {
      return [];
    }
    const merged = new Set<Stage4RefreshDomain>();
    for (const item of this.bufferedHints) {
      for (const domain of item.domains) {
        merged.add(domain);
      }
    }
    this.bufferedHints.length = 0;
    return Array.from(merged);
  }
}
