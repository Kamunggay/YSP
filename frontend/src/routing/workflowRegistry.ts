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
  groupId?: NavGroupId;
  entryActions: readonly string[];
}

export interface NavGroupMeta {
  id: NavGroupId;
  label: string;
  tone: NavGroupTone;
}

export const NAV_GROUP_META: readonly NavGroupMeta[] = [
  { id: 'catalogue', label: 'Catalogue', tone: 'inventory' },
  { id: 'requests', label: 'Requests', tone: 'procurement' },
  { id: 'custody', label: 'Stock', tone: 'operations' },
  { id: 'stage2_procurement', label: 'Procurement & Donations', tone: 'procurement' },
  { id: 'stage3_sales', label: 'Sales & Track 1 Releases', tone: 'operations' },
  { id: 'stage4_booths', label: 'Booths, Adjustments & Closeout', tone: 'operations' },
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
    subtitle: 'Items, variants, units & locations',
    groupId: 'catalogue',
    entryActions: ['catalogue.read'],
  },
  {
    tab: 'opening',
    path: '/opening',
    label: 'Opening Inventory',
    quickTitle: 'Opening',
    subtitle: 'Counts & opening receipts',
    groupId: 'catalogue',
    entryActions: ['ipc.read', 'opening_rm.read', 'opening.result.read'],
  },
  {
    tab: 'evidence',
    path: '/evidence',
    label: 'Signed Documents',
    subtitle: 'Proof files & receipts',
    groupId: 'catalogue',
    entryActions: ['evidence.read'],
  },
  {
    tab: 'requisitions',
    path: '/requisitions',
    label: 'Requisitions',
    subtitle: 'Create & submit requests',
    groupId: 'requests',
    entryActions: ['rf.read'],
  },
  {
    tab: 'reservations_holds',
    path: '/reservations-holds',
    label: 'Reservations & Holds',
    quickTitle: 'Reservations',
    subtitle: 'Allocate & freeze stock',
    groupId: 'requests',
    entryActions: ['stock.read'],
  },
  {
    tab: 'stock',
    path: '/stock',
    label: 'Stock',
    subtitle: 'Balances & batch availability',
    groupId: 'custody',
    entryActions: ['stock.read'],
  },
  {
    tab: 'actual_issues',
    path: '/actual-issues',
    label: 'Issue Handover',
    subtitle: 'Prepare & post stock releases',
    groupId: 'custody',
    entryActions: ['issue.prepare', 'issue.post'],
  },
  {
    tab: 'replenishment_repf',
    path: '/replenishment',
    label: 'Replenishment & RepF',
    subtitle: 'Net shortage, ROP & budget review',
    groupId: 'stage2_procurement',
    entryActions: ['repf.read', 'replenishment.read'],
  },
  {
    tab: 'quotations_po',
    path: '/purchasing',
    label: 'Quotations & POs',
    quickTitle: 'Quotes & POs',
    subtitle: 'Quotes, selection & purchase orders',
    groupId: 'stage2_procurement',
    entryActions: ['po.read', 'quotation.read'],
  },
  {
    tab: 'receiving_discrepancies',
    path: '/receiving',
    label: 'Receiving & Holds',
    subtitle: 'PO/DA receipts, discrepancies & holds',
    groupId: 'stage2_procurement',
    entryActions: ['receiving.read'],
  },
  {
    tab: 'donations_restrictions',
    path: '/donations',
    label: 'Donations & Restrictions',
    quickTitle: 'Donations',
    subtitle: 'In-kind DAs & ADR 0004 resolution',
    groupId: 'stage2_procurement',
    entryActions: ['da.read'],
  },
  {
    tab: 'stage2_alerts_reports',
    path: '/alerts-reports',
    label: 'Alerts, Queue & Reports',
    quickTitle: 'Alerts & Reports',
    subtitle: 'Officer alerts, INV-09 queue & printouts',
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
    label: 'Buyers & Sales Orders',
    subtitle: 'Counterparties, split reservations & buyer comms',
    groupId: 'stage3_sales',
    entryActions: ['sales_orders.read', 'buyers.read'],
  },
  {
    tab: 'sales_finance_clocks',
    path: '/sales-finance',
    label: 'SI, ORs & Backorder Clocks',
    subtitle: 'Invoices, verified payments, credit split & cost gate',
    groupId: 'stage3_sales',
    entryActions: ['sales_invoices.read', 'payments.read', 'payment_accounts.read'],
  },
  {
    tab: 'sales_customer_releases',
    path: '/customer-releases',
    label: 'Customer DR & Finance Report',
    subtitle: 'Canvas/scan ack, release post & Track 1 reconciliation',
    groupId: 'stage3_sales',
    entryActions: ['customer_releases.read', 'reports.finance.read'],
  },
  {
    tab: 'booth_setup_checkout',
    path: '/booths/setup',
    label: 'Booth Setup & Checkouts',
    subtitle: 'Event approval, dual-mode stock checkout & cash float',
    groupId: 'stage4_booths',
    entryActions: ['booths.read', 'booth_checkouts.read', 'booth_remittances.read'],
  },
  {
    tab: 'booth_pos_manual',
    path: '/booths/pos',
    label: 'Booth POS & Manual Outage',
    subtitle: 'Live booth cart, cash/GCash sales & paper OR books',
    groupId: 'stage4_booths',
    entryActions: ['booth_sales.read', 'booth_manual_or.read'],
  },
  {
    tab: 'booth_closeout_adj',
    path: '/booths/closeout-adj',
    label: 'Closeout, ADJ & Finance',
    subtitle: 'Counts, returns, BTH-06 remittances, ADJs & refunds',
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
    label: 'Stage 4 Alerts & Reports',
    subtitle: 'Derived ops alerts, Booths, Finance & Control reports',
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
