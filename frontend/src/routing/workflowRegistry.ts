import { hasWorkflowEntryAccess, type WorkflowEntryAccess } from '../api/access.ts';
import type { ChapterAccessSnapshot, SessionProjection, WorkspaceTab } from '../api/types.ts';

export type NavGroupId =
  | 'catalogue'
  | 'requests'
  | 'custody'
  | 'stage2_procurement'
  | 'stage3_sales'
  | 'stage4_booths';

export type NavGroupTone = 'inventory' | 'procurement' | 'sales' | 'operations';

export interface WorkflowRouteConfig {
  tab: WorkspaceTab;
  path: string;
  label: string;
  quickTitle?: string;
  subtitle: string;
  step?: number;
  keywords?: string;
  groupId?: NavGroupId;
  entryActions: readonly string[];
}

export interface NavGroupMeta {
  id: NavGroupId;
  label: string;
  description: string;
  tone: NavGroupTone;
}

export const NAV_GROUP_META: readonly NavGroupMeta[] = [
  { id: 'catalogue', label: 'Catalogue', description: 'Items, opening stock & signed files', tone: 'inventory' },
  { id: 'requests', label: 'Requests', description: 'Internal requests & reservations', tone: 'procurement' },
  { id: 'custody', label: 'Stock', description: 'Balances & stock handovers', tone: 'operations' },
  { id: 'stage2_procurement', label: 'Purchasing', description: 'Restock, orders, deliveries & gifts', tone: 'procurement' },
  { id: 'stage3_sales', label: 'Customer Sales', description: 'Orders, payments & customer releases', tone: 'operations' },
  { id: 'stage4_booths', label: 'Event Booths', description: 'Booth setup, sales counter & closeout', tone: 'operations' },
];

/**
 * Single authoritative workflow, canonical URL path, and Layer 1/Layer 2 entry-action registry
 * aligned with Issue #65 and ChapterAuthority::ACTION_DUTIES.
 */
export const WORKFLOW_REGISTRY: readonly WorkflowRouteConfig[] = [
  {
    tab: 'my_work',
    path: '/',
    label: 'My Work',
    subtitle: 'Chapter overview, priority queue, and daily workflows',
    entryActions: [],
  },
  {
    tab: 'catalogue',
    path: '/catalogue',
    label: 'Catalogue',
    subtitle: 'Add or edit items, variants, units & locations',
    keywords: 'items products variants prices units locations sku setup',
    groupId: 'catalogue',
    entryActions: ['catalogue.read'],
  },
  {
    tab: 'opening',
    path: '/opening',
    label: 'Opening Inventory',
    quickTitle: 'Opening Inventory',
    subtitle: 'Record starting stock counts & opening receipts',
    keywords: 'starting count baseline initial inventory physical count receipt',
    groupId: 'catalogue',
    entryActions: ['ipc.read', 'opening_rm.read', 'opening.result.read'],
  },
  {
    tab: 'evidence',
    path: '/evidence',
    label: 'Signed Documents',
    subtitle: 'Upload & verify signed paper forms and scans',
    keywords: 'uploads files scans pdf photos proof receipts signatures',
    groupId: 'catalogue',
    entryActions: ['evidence.read'],
  },
  {
    tab: 'requisitions',
    path: '/requisitions',
    label: 'Stock Requests',
    quickTitle: 'Stock Requests',
    subtitle: 'Request chapter supplies for internal or booth use',
    step: 1,
    keywords: 'requisitions request supplies ask items committee booth stock',
    groupId: 'requests',
    entryActions: ['rf.read'],
  },
  {
    tab: 'reservations_holds',
    path: '/reservations-holds',
    label: 'Reservations & Holds',
    quickTitle: 'Reservations & Holds',
    subtitle: 'Set aside stock for requests or freeze disputed batches',
    step: 2,
    keywords: 'allocate reserve freeze hold quarantine block stock',
    groupId: 'requests',
    entryActions: ['stock.read'],
  },
  {
    tab: 'stock',
    path: '/stock',
    label: 'Stock Balances',
    quickTitle: 'Stock Balances',
    subtitle: 'Check what is on hand, available, or low in stock',
    step: 1,
    keywords: 'inventory quantities balances batches lots low stock check',
    groupId: 'custody',
    entryActions: ['stock.read'],
  },
  {
    tab: 'actual_issues',
    path: '/actual-issues',
    label: 'Issue Handover',
    subtitle: 'Release reserved items to requesting teams',
    step: 2,
    keywords: 'handover release dispatch issue give items signed form',
    groupId: 'custody',
    entryActions: ['issue.prepare', 'issue.post'],
  },
  {
    tab: 'replenishment_repf',
    path: '/replenishment',
    label: 'Restock Requests',
    quickTitle: 'Restock Requests',
    subtitle: 'See shortages & submit purchase requests for approval',
    step: 1,
    keywords: 'replenishment shortage low stock reorder buy purchase request budget',
    groupId: 'stage2_procurement',
    entryActions: ['repf.read', 'replenishment.read'],
  },
  {
    tab: 'quotations_po',
    path: '/purchasing',
    label: 'Quotes & Orders',
    quickTitle: 'Quotes & Orders',
    subtitle: 'Compare supplier quotes & create purchase orders',
    step: 2,
    keywords: 'supplier quotations canvas compare prices purchase order buy vendor',
    groupId: 'stage2_procurement',
    entryActions: ['po.read', 'quotation.read'],
  },
  {
    tab: 'receiving_discrepancies',
    path: '/receiving',
    label: 'Receive Deliveries',
    quickTitle: 'Receive Deliveries',
    subtitle: 'Log supplier deliveries, damaged goods & missing-source holds',
    step: 3,
    keywords: 'receiving deliveries arrived damaged short discrepancy missing hold',
    groupId: 'stage2_procurement',
    entryActions: ['receiving.read'],
  },
  {
    tab: 'donations_restrictions',
    path: '/donations',
    label: 'In-Kind Donations',
    quickTitle: 'In-Kind Donations',
    subtitle: 'Record donated goods & review donor conditions',
    step: 4,
    keywords: 'donors donated gifts acknowledgment restrictions conditions in-kind',
    groupId: 'stage2_procurement',
    entryActions: ['da.read'],
  },
  {
    tab: 'stage2_alerts_reports',
    path: '/alerts-reports',
    label: 'Alerts & Reports',
    quickTitle: 'Alerts & Reports',
    subtitle: 'View action alerts, priority queue & printable reports',
    step: 5,
    keywords: 'alerts notifications priority queue inventory procurement control print report',
    groupId: 'stage2_procurement',
    entryActions: [
      'alerts.read',
      'allocation_queue.read',
      'reports.inventory.read',
      'reports.procurement.read',
      'reports.control.read',
    ],
  },
  {
    tab: 'sales_buyers_orders',
    path: '/sales-orders',
    label: 'Buyers & Orders',
    quickTitle: 'Buyers & Orders',
    subtitle: 'Manage buyers & create customer sales orders',
    step: 1,
    keywords: 'customers buyers sell sales orders backorders reservations',
    groupId: 'stage3_sales',
    entryActions: ['sales_orders.read', 'buyers.read'],
  },
  {
    tab: 'sales_finance_clocks',
    path: '/sales-finance',
    label: 'Invoices & Payments',
    quickTitle: 'Invoices & Payments',
    subtitle: 'Issue invoices, verify cash/GCash payments & track deadlines',
    step: 2,
    keywords: 'billing invoices receipts cash gcash payments credits deadlines',
    groupId: 'stage3_sales',
    entryActions: ['sales_invoices.read', 'payments.read', 'payment_accounts.read'],
  },
  {
    tab: 'sales_customer_releases',
    path: '/customer-releases',
    label: 'Releases & Report',
    quickTitle: 'Customer Releases',
    subtitle: 'Hand over paid orders to buyers & run sales finance reports',
    step: 3,
    keywords: 'pickup delivery signature handover customer release sales finance report',
    groupId: 'stage3_sales',
    entryActions: ['customer_releases.read', 'reports.finance.read'],
  },
  {
    tab: 'booth_setup_checkout',
    path: '/booths/setup',
    label: 'Booth Setup',
    quickTitle: 'Booth Setup',
    subtitle: 'Plan event booths, check out stock & issue cash float',
    step: 1,
    keywords: 'event booth setup approvals stock checkout starting cash float',
    groupId: 'stage4_booths',
    entryActions: ['booths.read', 'booth_checkouts.read', 'booth_remittances.read'],
  },
  {
    tab: 'booth_pos_manual',
    path: '/booths/pos',
    label: 'Booth Counter',
    quickTitle: 'Booth Counter',
    subtitle: 'Ring up live booth sales & encode paper receipt books',
    step: 2,
    keywords: 'pos cashier sell counter cart receipts paper book outage cash gcash',
    groupId: 'stage4_booths',
    entryActions: ['booth_sales.read', 'booth_manual_or.read'],
  },
  {
    tab: 'booth_closeout_adj',
    path: '/booths/closeout-adj',
    label: 'Closeout & Refunds',
    quickTitle: 'Closeout & Refunds',
    subtitle: 'Count leftover stock, return goods, handle claims & refunds',
    step: 3,
    keywords: 'closeout closing count returns remittance variance damage claims exchange refunds supplier followup',
    groupId: 'stage4_booths',
    entryActions: [
      'booth_counts.read',
      'booth_returns.read',
      'booth_remittances.read',
      'adjs.read',
      'financial_resolutions.read',
      'supplier_followups.read',
    ],
  },
  {
    tab: 'stage4_alerts_reports',
    path: '/stage4-reports',
    label: 'Booth Reports',
    quickTitle: 'Booth Reports',
    subtitle: 'Check operational alerts & print booth, finance, and control reports',
    step: 4,
    keywords: 'operational alerts booths finance control report reconciliation print',
    groupId: 'stage4_booths',
    entryActions: ['alerts.read', 'reports.booths.read', 'reports.finance.read', 'reports.control.read'],
  },
];

export type ResolvedRouteTarget =
  | { kind: 'matched'; route: WorkflowRouteConfig }
  | { kind: 'not_found'; path: string };

export function normalizeAppPath(pathname: string): string {
  const pathOnly = pathname.split('?')[0].split('#')[0].trim();
  if (!pathOnly || pathOnly === '/') {
    return '/';
  }
  const stripped = pathOnly.replace(/\/+$/, '');
  return stripped.startsWith('/') ? stripped : `/${stripped}`;
}

export function getWorkflowByTab(tab: WorkspaceTab): WorkflowRouteConfig {
  return WORKFLOW_REGISTRY.find((entry) => entry.tab === tab) ?? WORKFLOW_REGISTRY[0];
}

export function resolvePathname(pathname: string): ResolvedRouteTarget {
  const normalized = normalizeAppPath(pathname);
  const matched = WORKFLOW_REGISTRY.find((entry) => entry.path === normalized);
  if (matched) {
    return { kind: 'matched', route: matched };
  }
  return { kind: 'not_found', path: normalized };
}

export function canEnterWorkflowTab(
  access: ChapterAccessSnapshot | null,
  tab: WorkspaceTab,
  expectedChapterId?: string | null,
): WorkflowEntryAccess {
  if (tab === 'my_work') {
    return 'allowed';
  }
  const route = getWorkflowByTab(tab);
  return hasWorkflowEntryAccess(access, route.entryActions, expectedChapterId);
}

export interface VisibleNavGroup extends NavGroupMeta {
  items: WorkflowRouteConfig[];
}

export function getVisibleNavGroups(
  access: ChapterAccessSnapshot | null,
  expectedChapterId?: string | null,
): { loading: boolean; groups: VisibleNavGroup[] } {
  if (!access || (expectedChapterId && access.chapter_id !== expectedChapterId)) {
    return { loading: true, groups: [] };
  }
  const groups = NAV_GROUP_META.map((group) => ({
    ...group,
    items: WORKFLOW_REGISTRY.filter(
      (item) =>
        item.groupId === group.id &&
        hasWorkflowEntryAccess(access, item.entryActions, expectedChapterId) === 'allowed',
    ),
  })).filter((group) => group.items.length > 0);
  return { loading: false, groups };
}

export function getVisibleQuickLaunchRoutes(
  access: ChapterAccessSnapshot | null,
  expectedChapterId?: string | null,
): WorkflowRouteConfig[] {
  if (!access || (expectedChapterId && access.chapter_id !== expectedChapterId)) {
    return [];
  }
  return WORKFLOW_REGISTRY.filter(
    (item) =>
      item.tab !== 'my_work' &&
      hasWorkflowEntryAccess(access, item.entryActions, expectedChapterId) === 'allowed',
  );
}

export type PermissionGuardDecision =
  | 'auth_gate'
  | 'not_found'
  | 'select_chapter'
  | 'loading_access'
  | 'allowed'
  | 'unauthorized';

export function resolveGuardDecision(params: {
  session: SessionProjection | null;
  selectedChapterId: string | null;
  chapterAccess: ChapterAccessSnapshot | null;
  target: ResolvedRouteTarget;
}): PermissionGuardDecision {
  const { session, selectedChapterId, chapterAccess, target } = params;
  if (!session || session.state !== 'authenticated') {
    return 'auth_gate';
  }
  if (target.kind === 'not_found') {
    return 'not_found';
  }
  if (target.route.tab === 'my_work') {
    return 'allowed';
  }
  if (!selectedChapterId) {
    return 'select_chapter';
  }
  if (!chapterAccess || chapterAccess.chapter_id !== selectedChapterId) {
    return 'loading_access';
  }
  const entryAccess = hasWorkflowEntryAccess(chapterAccess, target.route.entryActions, selectedChapterId);
  return entryAccess === 'allowed' ? 'allowed' : 'unauthorized';
}
