import type { Stage1EventNotice } from '../api/types.ts';

export type Stage3EventName =
  | 'stage3.buyer.changed.v1'
  | 'stage3.sales-order.changed.v1'
  | 'stage3.sales-invoice.changed.v1'
  | 'stage3.payment.changed.v1'
  | 'stage3.customer-release.changed.v1';

export type Stage3ResourceKind =
  | 'buyer'
  | 'sales_order'
  | 'sales_invoice'
  | 'payment'
  | 'customer_release';

export type Stage3RefreshDomain =
  | 'authority'
  | 'chapter_setup'
  | 'evidence'
  | 'buyers'
  | 'sales_orders'
  | 'sales_invoices'
  | 'payments'
  | 'customer_releases'
  | 'backorder_cost'
  | 'finance_summary'
  | 'replenishment'
  | 'repf'
  | 'purchase_order'
  | 'stock'
  | 'alerts'
  | 'reports';

export const STAGE3_EVENT_NAMES: readonly Stage3EventName[] = [
  'stage3.buyer.changed.v1',
  'stage3.sales-order.changed.v1',
  'stage3.sales-invoice.changed.v1',
  'stage3.payment.changed.v1',
  'stage3.customer-release.changed.v1',
] as const;

const STAGE3_EVENT_SET = new Set<string>(STAGE3_EVENT_NAMES);

const STAGE3_EVENT_RESOURCE_KIND: Record<Stage3EventName, Stage3ResourceKind> = {
  'stage3.buyer.changed.v1': 'buyer',
  'stage3.sales-order.changed.v1': 'sales_order',
  'stage3.sales-invoice.changed.v1': 'sales_invoice',
  'stage3.payment.changed.v1': 'payment',
  'stage3.customer-release.changed.v1': 'customer_release',
};

const EQUAL_VERSION_UNSEEN_EVENT_SET = new Set<Stage3EventName>([
  'stage3.sales-order.changed.v1',
  'stage3.sales-invoice.changed.v1',
  'stage3.payment.changed.v1',
  'stage3.customer-release.changed.v1',
]);

const CLOSED_STAGE3_ENVELOPE_KEYS = new Set([
  'event_name',
  'event_id',
  'committed_at',
  'chapter_id',
  'resource_kind',
  'resource_id',
  'resource_version',
  'material_version',
]);

const UUID_V4_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const UTC_MICRO_RE = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/;
const MAX_INT32 = 2_147_483_647;

const STAGE3_EVENT_DOMAINS: Record<Stage3EventName, Stage3RefreshDomain[]> = {
  'stage3.buyer.changed.v1': ['buyers', 'sales_orders', 'reports'],
  'stage3.sales-order.changed.v1': [
    'sales_orders',
    'sales_invoices',
    'payments',
    'customer_releases',
    'backorder_cost',
    'finance_summary',
    'replenishment',
    'repf',
    'purchase_order',
    'stock',
    'alerts',
    'reports',
  ],
  'stage3.sales-invoice.changed.v1': [
    'sales_invoices',
    'sales_orders',
    'payments',
    'customer_releases',
    'finance_summary',
    'alerts',
    'reports',
  ],
  'stage3.payment.changed.v1': [
    'payments',
    'sales_orders',
    'sales_invoices',
    'customer_releases',
    'backorder_cost',
    'finance_summary',
    'replenishment',
    'repf',
    'alerts',
    'reports',
  ],
  'stage3.customer-release.changed.v1': [
    'customer_releases',
    'sales_orders',
    'payments',
    'finance_summary',
    'stock',
    'replenishment',
    'alerts',
    'reports',
  ],
};

const CROSS_STAGE_DOMAINS: Record<string, Stage3RefreshDomain[]> = {
  'stage1.authority.changed.v1': ['authority'],
  'stage1.chapter-setup.changed.v1': [
    'chapter_setup',
    'sales_orders',
    'sales_invoices',
    'payments',
    'customer_releases',
    'backorder_cost',
    'alerts',
    'reports',
  ],
  'stage1.catalogue.changed.v1': ['chapter_setup', 'sales_orders', 'reports'],
  'stage1.stock-lot.changed.v1': [
    'sales_orders',
    'customer_releases',
    'stock',
    'replenishment',
    'alerts',
    'reports',
  ],
  'stage1.reservation.changed.v1': [
    'sales_orders',
    'stock',
    'replenishment',
    'alerts',
    'reports',
  ],
  'stage1.paper-evidence.changed.v1': [
    'evidence',
    'payments',
    'customer_releases',
    'sales_orders',
  ],
  'stage2.repf.changed.v1': [
    'repf',
    'replenishment',
    'sales_orders',
    'finance_summary',
    'alerts',
    'reports',
  ],
  'stage2.purchase-order.changed.v1': [
    'purchase_order',
    'repf',
    'replenishment',
    'sales_orders',
    'alerts',
    'reports',
  ],
  'stage2.receiving-report.changed.v1': [
    'sales_orders',
    'customer_releases',
    'stock',
    'replenishment',
    'alerts',
    'reports',
  ],
  'stage2.receiving-discrepancy.changed.v1': ['sales_orders', 'stock', 'alerts', 'reports'],
  'stage2.receiving-hold.changed.v1': ['sales_orders', 'stock', 'alerts', 'reports'],
  'stage4.booth.changed.v1': ['alerts', 'reports'],
  'stage4.booth-sale.changed.v1': ['alerts', 'reports'],
  'stage4.adj.changed.v1': [
    'sales_orders',
    'customer_releases',
    'finance_summary',
    'stock',
    'alerts',
    'reports',
  ],
  'stage4.financial-resolution.changed.v1': ['sales_orders', 'payments', 'finance_summary', 'alerts', 'reports'],
  'stage4.supplier-followup.changed.v1': ['sales_orders', 'purchase_order', 'finance_summary', 'alerts', 'reports'],
};

function isPositiveInt32(value: unknown): value is number {
  return (
    typeof value === 'number' &&
    Number.isInteger(value) &&
    value >= 1 &&
    value <= MAX_INT32
  );
}

export function isStage3EventName(eventName: string): eventName is Stage3EventName {
  return STAGE3_EVENT_SET.has(eventName);
}

/**
 * Validates the closed 8-field `contracts/stage3/events.schema.yaml` envelope.
 * Rejects extra fields, non-UUIDv4 identifiers, non-UTC-micro timestamps, null
 * chapter/resource fields, mismatched `resource_kind`, and non-int32 versions.
 */
export function parseStage3RealtimeEnvelope(raw: unknown): Stage1EventNotice | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
    return null;
  }
  const obj = raw as Record<string, unknown>;
  const keys = Object.keys(obj);
  if (keys.length !== CLOSED_STAGE3_ENVELOPE_KEYS.size) {
    return null;
  }
  for (const key of keys) {
    if (!CLOSED_STAGE3_ENVELOPE_KEYS.has(key)) {
      return null;
    }
  }
  if (typeof obj.event_name !== 'string' || !isStage3EventName(obj.event_name)) {
    return null;
  }
  if (typeof obj.event_id !== 'string' || !UUID_V4_RE.test(obj.event_id)) {
    return null;
  }
  if (
    typeof obj.committed_at !== 'string' ||
    !UTC_MICRO_RE.test(obj.committed_at) ||
    !Number.isFinite(Date.parse(obj.committed_at))
  ) {
    return null;
  }
  if (typeof obj.chapter_id !== 'string' || !UUID_V4_RE.test(obj.chapter_id)) {
    return null;
  }
  if (obj.resource_kind !== STAGE3_EVENT_RESOURCE_KIND[obj.event_name]) {
    return null;
  }
  if (typeof obj.resource_id !== 'string' || !UUID_V4_RE.test(obj.resource_id)) {
    return null;
  }
  if (!isPositiveInt32(obj.resource_version) || !isPositiveInt32(obj.material_version)) {
    return null;
  }
  return obj as unknown as Stage1EventNotice;
}

export function allowsEqualVersionUnseenRefreshStage3(eventName: string): boolean {
  return isStage3EventName(eventName) && EQUAL_VERSION_UNSEEN_EVENT_SET.has(eventName);
}

export function getStage3RefreshDomainsForNotice(notice: Stage1EventNotice): Stage3RefreshDomain[] {
  if (isStage3EventName(notice.event_name)) {
    return STAGE3_EVENT_DOMAINS[notice.event_name];
  }
  return CROSS_STAGE_DOMAINS[notice.event_name] ?? [];
}

export type Stage3NoticeAcceptResult =
  | { accepted: true; notice: Stage1EventNotice; domains: Stage3RefreshDomain[] }
  | {
      accepted: false;
      reason: 'invalid_envelope' | 'duplicate_event' | 'foreign_chapter' | 'stale_version';
    };

/**
 * Tracks deduplicated event IDs and monotonically reconciled `resource_version`
 * per `(chapter_id, resource_kind, resource_id)` per `contracts/stage3/events.yaml`.
 */
export class Stage3NoticeTracker {
  private readonly seenEventIds = new Set<string>();
  private readonly reconciledVersions = new Map<string, number>();

  clear(): void {
    this.seenEventIds.clear();
    this.reconciledVersions.clear();
  }

  seedVersion(
    chapterId: string,
    resourceKind: Stage3ResourceKind,
    resourceId: string,
    version: number,
  ): void {
    const key = `${chapterId}::${resourceKind}::${resourceId}`;
    const existing = this.reconciledVersions.get(key);
    if (existing === undefined || version > existing) {
      this.reconciledVersions.set(key, version);
    }
  }

  evaluate(raw: unknown, activeChapterId: string | null): Stage3NoticeAcceptResult {
    const notice = parseStage3RealtimeEnvelope(raw);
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
      const key = `${notice.chapter_id ?? 'global'}::${notice.resource_kind}::${notice.resource_id}`;
      const previous = this.reconciledVersions.get(key);
      if (previous !== undefined) {
        if (notice.resource_version < previous) {
          return { accepted: false, reason: 'stale_version' };
        }
        if (
          notice.resource_version === previous &&
          !allowsEqualVersionUnseenRefreshStage3(notice.event_name)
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
      domains: getStage3RefreshDomainsForNotice(notice),
    };
  }
}
