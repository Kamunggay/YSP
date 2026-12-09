import { useCallback, useEffect, useMemo, useState } from 'react';
import {
  ArrowRight,
  CheckCircle2,
  ClipboardCheck,
  FilePlus2,
  Lock,
  Package,
  RotateCw,
  Search,
  ShieldCheck,
} from 'lucide-react';
import { formatActionName, formatSettingKey, isActionPermitted } from '../api/access.ts';
import { apiGet, formatManilaTime } from '../api/client.ts';
import { listSalesOrders } from '../api/stage3Client.ts';
import type { SalesOrder } from '../api/stage3Types.ts';
import type {
  ChapterAccessSnapshot,
  ChapterContext,
  ChapterMembership,
  SessionProjection,
  SevenStockViews,
  Stage1EventNotice,
  WorkspaceTab,
} from '../api/types.ts';
import {
  canEnterWorkflowTab,
  getVisibleNavGroups,
} from '../routing/workflowRegistry.ts';
import type { MemoryDraftEntry } from '../state/memoryDraftStore.ts';
import { NavGroupIcon, WorkspaceIcon } from './AppIcons.tsx';
import { AuthGate } from './AuthGate.tsx';
import { ChapterAuthorityBar } from './ChapterAuthorityBar.tsx';
import { OperationBanner } from './OperationBanner.tsx';

interface RfSummaryRow {
  id: string;
  reference: string | null;
  status: string;
  fulfillment: string;
  purpose: string;
  needed_at: string | null;
}

interface StockSummaryRow {
  variant_id: string;
  variant_code?: string;
  low_stock: string;
  views: SevenStockViews;
}

interface StockHoldSummaryRow {
  id: string;
  status: string;
  reason_code: string;
  reason: string;
}

interface OpeningCountSummaryRow {
  id: string;
  reference?: string | null;
  state?: string;
  status?: string;
}

function formatEventTitle(eventName: string): string {
  const cleaned = eventName
    .replace(/^(stage1|stage2|stage3|stage4)\./i, '')
    .replace(/\.v\d+$/i, '')
    .replace(/[._-]/g, ' ')
    .replace(/\bipc\b/gi, 'opening count')
    .replace(/\bopening rm\b/gi, 'opening receipt')
    .replace(/\brepf\b/gi, 'purchase request')
    .replace(/\brf\b/gi, 'stock request')
    .replace(/\badj\b/gi, 'adjustment');
  return cleaned.charAt(0).toUpperCase() + cleaned.slice(1);
}

function formatDraftTab(formKey: string): { tab: WorkspaceTab; workspaceLabel: string } {
  if (formKey.startsWith('stage4_booth_setup')) {
    return { tab: 'booth_setup_checkout', workspaceLabel: 'Booth Setup & Checkouts' };
  }
  if (formKey.startsWith('stage4_booth_pos')) {
    return { tab: 'booth_pos_manual', workspaceLabel: 'Booth Counter & Receipts' };
  }
  if (formKey.startsWith('stage4_closeout') || formKey.startsWith('stage4_adj')) {
    return { tab: 'booth_closeout_adj', workspaceLabel: 'Closeout, Adjustments & Refunds' };
  }
  if (formKey.startsWith('stage3_buyer') || formKey.startsWith('stage3_sales_order')) {
    return { tab: 'sales_buyers_orders', workspaceLabel: 'Buyers & Sales Orders' };
  }
  if (formKey.startsWith('stage3_customer_release')) {
    return { tab: 'sales_customer_releases', workspaceLabel: 'Customer Releases & Finance' };
  }
  if (formKey.includes('repf')) {
    return { tab: 'replenishment_repf', workspaceLabel: 'Restock & Purchase Requests' };
  }
  if (formKey.includes('stage2_po')) {
    return { tab: 'quotations_po', workspaceLabel: 'Quotes & Purchase Orders' };
  }
  if (formKey.includes('receiving')) {
    return { tab: 'receiving_discrepancies', workspaceLabel: 'Receiving & Discrepancies' };
  }
  if (formKey.includes('stage2_da')) {
    return { tab: 'donations_restrictions', workspaceLabel: 'In-Kind Donations' };
  }
  if (formKey.includes('catalogue')) {
    return { tab: 'catalogue', workspaceLabel: 'Catalogue' };
  }
  if (formKey.includes('opening')) {
    return { tab: 'opening', workspaceLabel: 'Opening Inventory' };
  }
  if (formKey.includes('rf')) {
    return { tab: 'requisitions', workspaceLabel: 'Requisitions' };
  }
  if (formKey.includes('reservation') || formKey.includes('hold')) {
    return { tab: 'reservations_holds', workspaceLabel: 'Reservations & Holds' };
  }
  if (formKey.includes('issue')) {
    return { tab: 'actual_issues', workspaceLabel: 'Issue Handover' };
  }
  return { tab: 'my_work', workspaceLabel: 'Workspace' };
}

export interface S02DashboardProps {
  session: SessionProjection;
  memberships: ChapterMembership[];
  membershipCursor: string | null;
  selectedChapterId: string | null;
  chapterContext: ChapterContext | null;
  chapterAccess: ChapterAccessSnapshot | null;
  recentNotices: Stage1EventNotice[];
  drafts: MemoryDraftEntry[];
  refreshSignal: number;
  globalError?: unknown;
  onSelectTab: (tab: WorkspaceTab) => void;
  onSelectChapter: (chapterId: string) => void;
  onLoadMoreMemberships: () => void;
  onRefreshAccess: () => void;
  onTriggerRefresh: () => void;
  onSessionUpdated: (next: SessionProjection | null) => void;
  onNotify?: (tone: 'success' | 'warning' | 'error' | 'info', text: string) => void;
  soundEnabled?: boolean;
}

export function S02Dashboard({
  session,
  memberships,
  membershipCursor,
  selectedChapterId,
  chapterContext,
  chapterAccess,
  recentNotices,
  drafts,
  refreshSignal,
  globalError,
  onSelectTab,
  onSelectChapter,
  onLoadMoreMemberships,
  onRefreshAccess,
  onTriggerRefresh,
  onSessionUpdated,
  onNotify,
  soundEnabled = true,
}: S02DashboardProps) {
  const [searchQuery, setSearchQuery] = useState('');
  const [activeQueueTab, setActiveQueueTab] = useState<'priority' | 'updates' | 'drafts'>('priority');
  const [showSecurityDrawer, setShowSecurityDrawer] = useState(false);
  const [loadingSnapshot, setLoadingSnapshot] = useState(false);

  const [rfs, setRfs] = useState<RfSummaryRow[] | null>(null);
  const [stocks, setStocks] = useState<StockSummaryRow[] | null>(null);
  const [holds, setHolds] = useState<StockHoldSummaryRow[] | null>(null);
  const [ipcs, setIpcs] = useState<OpeningCountSummaryRow[] | null>(null);
  const [salesOrders, setSalesOrders] = useState<SalesOrder[] | null>(null);

  const hasSyncedAccess = Boolean(
    selectedChapterId && chapterAccess && chapterAccess.chapter_id === selectedChapterId,
  );
  const canReadRf = hasSyncedAccess && isActionPermitted(chapterAccess, 'rf.read');
  const canReadStock = hasSyncedAccess && isActionPermitted(chapterAccess, 'stock.read');
  const canReadIpc = hasSyncedAccess && isActionPermitted(chapterAccess, 'ipc.read');
  const canReadSalesOrders = hasSyncedAccess && isActionPermitted(chapterAccess, 'sales_orders.read');

  const fetchOverview = useCallback(async () => {
    if (!selectedChapterId || !chapterAccess || chapterAccess.chapter_id !== selectedChapterId) {
      setRfs(null);
      setStocks(null);
      setHolds(null);
      setIpcs(null);
      setSalesOrders(null);
      return;
    }
    setLoadingSnapshot(true);
    const neededAtNow = new Date().toISOString().replace(/\.\d+Z$/, '.000000Z');
    const [rfRes, stockRes, holdRes, ipcRes, soRes] = await Promise.allSettled([
      canReadRf
        ? apiGet<RfSummaryRow[]>(`/api/v1/chapters/${selectedChapterId}/internal-rfs?limit=25`)
        : Promise.resolve(null),
      canReadStock
        ? apiGet<StockSummaryRow[]>(
            `/api/v1/chapters/${selectedChapterId}/stock?intended_use=internal_use&needed_at=${encodeURIComponent(neededAtNow)}&limit=25`,
          )
        : Promise.resolve(null),
      canReadStock
        ? apiGet<StockHoldSummaryRow[]>(`/api/v1/chapters/${selectedChapterId}/stock-holds?limit=25`)
        : Promise.resolve(null),
      canReadIpc
        ? apiGet<OpeningCountSummaryRow[]>(`/api/v1/chapters/${selectedChapterId}/ipcs?limit=25`)
        : Promise.resolve(null),
      canReadSalesOrders
        ? listSalesOrders(selectedChapterId, { limit: 25 })
        : Promise.resolve(null),
    ]);

    setRfs(rfRes.status === 'fulfilled' && rfRes.value ? rfRes.value.data : null);
    setStocks(stockRes.status === 'fulfilled' && stockRes.value ? stockRes.value.data : null);
    setHolds(holdRes.status === 'fulfilled' && holdRes.value ? holdRes.value.data : null);
    setIpcs(ipcRes.status === 'fulfilled' && ipcRes.value ? ipcRes.value.data : null);
    setSalesOrders(soRes.status === 'fulfilled' && soRes.value ? soRes.value.data : null);
    setLoadingSnapshot(false);
  }, [canReadIpc, canReadRf, canReadSalesOrders, canReadStock, chapterAccess, selectedChapterId]);

  useEffect(() => {
    let active = true;
    void (async () => {
      if (!selectedChapterId || !active) {
        return;
      }
      await fetchOverview();
    })();
    return () => {
      active = false;
    };
  }, [fetchOverview, refreshSignal, selectedChapterId]);

  const currentMembership =
    chapterContext?.membership ?? memberships.find((m) => m.chapter.id === selectedChapterId) ?? null;
  const assignedDuties = currentMembership?.duties ?? [];
  const chapterDisplay = currentMembership
    ? `${currentMembership.chapter.reference} · ${currentMembership.chapter.display_name}`
    : 'No chapter selected';

  const navState = useMemo(
    () => getVisibleNavGroups(chapterAccess, selectedChapterId),
    [chapterAccess, selectedChapterId],
  );
  const visibleGroups = navState.groups;

  const openRfList = useMemo(
    () => (rfs ?? []).filter((r) => !['closed', 'cancelled', 'completed'].includes(r.status.toLowerCase())),
    [rfs],
  );
  const lowStockList = useMemo(
    () => (stocks ?? []).filter((s) => s.low_stock && s.low_stock.toLowerCase() !== 'none' && s.low_stock.toLowerCase() !== 'ok'),
    [stocks],
  );
  const activeHoldList = useMemo(
    () => (holds ?? []).filter((h) => !['cleared', 'cancelled', 'released'].includes(h.status.toLowerCase())),
    [holds],
  );
  const openIpcList = useMemo(
    () =>
      (ipcs ?? []).filter(
        (c) => !['closed', 'authorized', 'posted'].includes((c.state ?? c.status ?? '').toLowerCase()),
      ),
    [ipcs],
  );
  const setupBlockedActions = useMemo(
    () => (chapterAccess?.actions ?? []).filter((a) => a.state === 'setup_blocked'),
    [chapterAccess],
  );

function actionToWorkspaceTab(action: string): WorkspaceTab {
  if (action.startsWith('ipc.') || action.startsWith('opening')) {
    return 'opening';
  }
  if (action.startsWith('rf.')) {
    return 'requisitions';
  }
  if (action.startsWith('catalogue.')) {
    return 'catalogue';
  }
  if (action.startsWith('evidence.')) {
    return 'evidence';
  }
  if (action.startsWith('hold.') || action.includes('reservation')) {
    return 'reservations_holds';
  }
  if (action.startsWith('issue.')) {
    return 'actual_issues';
  }
  if (action.startsWith('replenishment.') || action.startsWith('repf.')) {
    return 'replenishment_repf';
  }
  if (action.startsWith('quotation.') || action.startsWith('po.')) {
    return 'quotations_po';
  }
  if (action.startsWith('receiving.') || action.startsWith('discrepancy.')) {
    return 'receiving_discrepancies';
  }
  if (action.startsWith('da.')) {
    return 'donations_restrictions';
  }
  if (
    action.startsWith('allocation_queue.') ||
    action.startsWith('alerts.') ||
    (action.startsWith('reports.') &&
      !action.startsWith('reports.finance.') &&
      !action.startsWith('reports.booths.') &&
      !action.startsWith('reports.control.'))
  ) {
    return 'stage2_alerts_reports';
  }
  if (
    action === 'sales_orders.approve_backorder_cost' ||
    action === 'sales_orders.resolve_backorder_cost' ||
    action.startsWith('sales_invoices.') ||
    action.startsWith('payments.') ||
    action.startsWith('payment_accounts.') ||
    action.startsWith('finance_operations.')
  ) {
    return 'sales_finance_clocks';
  }
  if (
    action.startsWith('buyers.') ||
    action.startsWith('sales_orders.') ||
    action.startsWith('sales_operations.')
  ) {
    return 'sales_buyers_orders';
  }
  if (
    action.startsWith('customer_releases.') ||
    action.startsWith('customer_release_operations.') ||
    action.startsWith('reports.finance.')
  ) {
    return 'sales_customer_releases';
  }
  if (
    action === 'booths.close' ||
    action.startsWith('booth_counts.') ||
    action.startsWith('booth_returns.') ||
    action.startsWith('booth_remittances.') ||
    action.startsWith('adjs.') ||
    action.startsWith('adj_operations.') ||
    action.startsWith('financial_resolutions.') ||
    action.startsWith('supplier_followups.')
  ) {
    return 'booth_closeout_adj';
  }
  if (
    action.startsWith('booths.') ||
    action.startsWith('booth_checkouts.') ||
    action.startsWith('booth_operations.')
  ) {
    return 'booth_setup_checkout';
  }
  if (action.startsWith('booth_sales.') || action.startsWith('booth_manual_or.')) {
    return 'booth_pos_manual';
  }
  if (action.startsWith('reports.booths.') || action.startsWith('reports.control.')) {
    return 'stage4_alerts_reports';
  }
  return 'stock';
}

interface PriorityItem {
    id: string;
    pill: string;
    title: string;
    tagLabel: string;
    tagTone: 'is-uncertain' | 'is-overdue' | '';
    summary: string;
    meta: string;
    secondaryActionLabel?: string;
    onSecondaryAction?: () => void;
    actionLabel: string;
    canNavigate: boolean;
    onAction: () => void;
  }

  const priorityItems = useMemo(() => {
    const items: PriorityItem[] = [];
    const q = searchQuery.trim().toLowerCase();

    for (const blockerAct of setupBlockedActions.slice(0, 3)) {
      const actionTitle = formatActionName(blockerAct.action);
      const uniqueMessages = Array.from(
        new Set(
          blockerAct.blockers
            .map((b) =>
              b.message ? formatSettingKey(b.message) : b.setting_key ? formatSettingKey(b.setting_key) : 'Setup required',
            )
            .filter(Boolean),
        ),
      );
      const reason = uniqueMessages.join('; ');
      const targetTab = actionToWorkspaceTab(blockerAct.action);
      const canNavigate = canEnterWorkflowTab(chapterAccess, targetTab, selectedChapterId) === 'allowed';
      items.push({
        id: `blocker-${blockerAct.action}`,
        pill: 'Setup',
        title: `${actionTitle} paused`,
        tagLabel: 'Setup Needed',
        tagTone: 'is-overdue',
        summary: reason || 'Complete chapter configuration to unlock this workflow.',
        meta: 'Chapter Setup',
        secondaryActionLabel: 'Inspect Setup',
        onSecondaryAction: () => setShowSecurityDrawer(true),
        actionLabel: 'Open Workspace',
        canNavigate,
        onAction: () => onSelectTab(targetTab),
      });
    }

    for (const rf of openRfList.slice(0, 5)) {
      items.push({
        id: `rf-${rf.id}`,
        pill: rf.reference ?? 'Draft Request',
        title: rf.purpose || 'Internal Stock Requisition',
        tagLabel: rf.status.replace(/_/g, ' '),
        tagTone: rf.status === 'draft' ? 'is-overdue' : '',
        summary: `Fulfillment: ${rf.fulfillment.replace(/_/g, ' ')}`,
        meta: rf.needed_at ? `Needed ${formatManilaTime(rf.needed_at)}` : 'No target date',
        actionLabel: 'Open Request',
        canNavigate: canEnterWorkflowTab(chapterAccess, 'requisitions', selectedChapterId) === 'allowed',
        onAction: () => onSelectTab('requisitions'),
      });
    }

    for (const hold of activeHoldList.slice(0, 4)) {
      items.push({
        id: `hold-${hold.id}`,
        pill: 'Hold',
        title: hold.reason_code.replace(/_/g, ' '),
        tagLabel: hold.status.replace(/_/g, ' '),
        tagTone: 'is-uncertain',
        summary: hold.reason || 'Stock batch currently frozen awaiting verification.',
        meta: 'Stock Custody',
        actionLabel: 'Review Hold',
        canNavigate: canEnterWorkflowTab(chapterAccess, 'reservations_holds', selectedChapterId) === 'allowed',
        onAction: () => onSelectTab('reservations_holds'),
      });
    }

    for (const item of lowStockList.slice(0, 3)) {
      items.push({
        id: `low-${item.variant_id}`,
        pill: item.variant_code || 'Low Stock',
        title: `${item.variant_code || 'Stock variant'} running low`,
        tagLabel: item.low_stock.replace(/_/g, ' '),
        tagTone: 'is-overdue',
        summary: `On hand: ${item.views?.usable_stockroom_on_hand?.quantity?.value ?? '0'} · Available: ${item.views?.available_to_allocate?.quantity?.value ?? '0'}`,
        meta: 'Inventory Balance',
        actionLabel: 'Check Stock',
        canNavigate: canEnterWorkflowTab(chapterAccess, 'stock', selectedChapterId) === 'allowed',
        onAction: () => onSelectTab('stock'),
      });
    }

    for (const ipc of openIpcList.slice(0, 3)) {
      const stateText = (ipc.state ?? ipc.status ?? 'in progress').replace(/_/g, ' ');
      items.push({
        id: `ipc-${ipc.id}`,
        pill: ipc.reference ?? 'Opening Count',
        title: 'Opening physical inventory in progress',
        tagLabel: stateText,
        tagTone: 'is-overdue',
        summary: 'Finish count entry, authorization, or opening receipt inspection.',
        meta: 'Opening Baseline',
        actionLabel: 'Continue Opening',
        canNavigate: canEnterWorkflowTab(chapterAccess, 'opening', selectedChapterId) === 'allowed',
        onAction: () => onSelectTab('opening'),
      });
    }

    for (const so of (salesOrders ?? [])
      .filter((o) => !['closed', 'canceled', 'fulfilled'].includes(o.status))
      .slice(0, 4)) {
      items.push({
        id: `so-${so.id}`,
        pill: so.so_reference ?? 'Draft Order',
        title: `Sales Order — ${so.buyer_snapshot.display_name}`,
        tagLabel: so.status.replace(/_/g, ' '),
        tagTone: so.blocks_so_closure || so.status === 'pending_review' ? 'is-overdue' : '',
        summary: `${so.order_kind} · ${so.lines.length} line(s)${so.net_total_php ? ` · ₱${so.net_total_php}` : ''}`,
        meta: 'Customer Sales',
        actionLabel: 'Open Sales Order',
        canNavigate: canEnterWorkflowTab(chapterAccess, 'sales_buyers_orders', selectedChapterId) === 'allowed',
        onAction: () => onSelectTab('sales_buyers_orders'),
      });
    }

    if (!q) {
      return items;
    }
    return items.filter(
      (i) =>
        i.title.toLowerCase().includes(q) ||
        i.summary.toLowerCase().includes(q) ||
        i.pill.toLowerCase().includes(q) ||
        i.tagLabel.toLowerCase().includes(q),
    );
  }, [activeHoldList, chapterAccess, lowStockList, onSelectTab, openIpcList, openRfList, salesOrders, searchQuery, selectedChapterId, setupBlockedActions]);

  const filteredGuideGroups = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) {
      return visibleGroups;
    }
    return visibleGroups
      .map((group) => ({
        ...group,
        items: group.items.filter((item) =>
          `${group.label} ${item.label} ${item.subtitle} ${item.keywords ?? ''}`
            .toLowerCase()
            .includes(q),
        ),
      }))
      .filter((group) => group.items.length > 0);
  }, [searchQuery, visibleGroups]);

  return (
    <main className="s02-dashboard-content" data-testid="s02-dashboard-workspace">
      <div className="s02-main-canvas">
        <header className="s02-canvas-header">
          <div className="s02-title-stack">
            <h1 className="s02-page-title">My Work</h1>
            <p className="s02-page-subtitle">
              {chapterDisplay} · {assignedDuties.length} assigned role{assignedDuties.length === 1 ? '' : 's'}
            </p>
          </div>

          <div className="s02-command-bar">
            <div className="s02-command-input-wrap">
              <Search size={15} strokeWidth={2} className="s02-command-icon" aria-hidden="true" />
              <input
                type="search"
                className="form-control s02-command-input"
                placeholder="Search tasks, workflows, or queue items..."
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                aria-label="Filter dashboard queue items and workflows"
              />
            </div>

            <button
              type="button"
              className="btn-batcave-primary s02-jump-btn"
              onClick={() => {
                onTriggerRefresh();
                void fetchOverview();
              }}
              disabled={loadingSnapshot}
            >
              <RotateCw size={14} strokeWidth={2.1} aria-hidden="true" />
              <span>{loadingSnapshot ? 'Refreshing...' : 'Refresh'}</span>
            </button>
            {searchQuery.trim().length > 0 && (
              <button
                type="button"
                className="btn-batcave-secondary s02-clear-btn"
                onClick={() => setSearchQuery('')}
              >
                Clear
              </button>
            )}
          </div>
        </header>

        <OperationBanner error={globalError} />

        {(canReadRf || canReadStock || canReadIpc) && (
          <section className="s02-kpi-grid" aria-label="Chapter key metrics">
            {canReadRf && (
              <button
                type="button"
                className="s02-kpi-card surface-card"
                onClick={() => onSelectTab('requisitions')}
              >
                <div className="s02-kpi-top">
                  <span className="s02-kpi-label">Open Requests</span>
                  <span className="s02-kpi-icon tone-indigo" aria-hidden="true">
                    <FilePlus2 size={16} strokeWidth={1.9} />
                  </span>
                </div>
                <div className="s02-kpi-value">{rfs === null ? '—' : openRfList.length}</div>
                <div className="s02-kpi-sub">
                  {rfs === null ? 'Loading requests...' : `${rfs.length} total request${rfs.length === 1 ? '' : 's'}`}
                </div>
              </button>
            )}

            {canReadStock && (
              <button
                type="button"
                className="s02-kpi-card surface-card"
                onClick={() => onSelectTab('stock')}
              >
                <div className="s02-kpi-top">
                  <span className="s02-kpi-label">Tracked Stock Items</span>
                  <span className="s02-kpi-icon tone-emerald" aria-hidden="true">
                    <Package size={16} strokeWidth={1.9} />
                  </span>
                </div>
                <div className="s02-kpi-value">{stocks === null ? '—' : stocks.length}</div>
                <div className="s02-kpi-sub">
                  {stocks === null
                    ? 'Loading stock balances...'
                    : `${lowStockList.length} low-stock alert${lowStockList.length === 1 ? '' : 's'}`}
                </div>
              </button>
            )}

            {canReadStock && (
              <button
                type="button"
                className="s02-kpi-card surface-card"
                onClick={() => onSelectTab('reservations_holds')}
              >
                <div className="s02-kpi-top">
                  <span className="s02-kpi-label">Active Stock Holds</span>
                  <span className="s02-kpi-icon tone-amber" aria-hidden="true">
                    <Lock size={16} strokeWidth={1.9} />
                  </span>
                </div>
                <div className="s02-kpi-value">{holds === null ? '—' : activeHoldList.length}</div>
                <div className="s02-kpi-sub">
                  {holds === null ? 'Loading stock holds...' : `${holds.length} total recorded hold${holds.length === 1 ? '' : 's'}`}
                </div>
              </button>
            )}

            {canReadIpc && (
              <button
                type="button"
                className="s02-kpi-card surface-card"
                onClick={() => onSelectTab('opening')}
              >
                <div className="s02-kpi-top">
                  <span className="s02-kpi-label">Opening Counts</span>
                  <span className="s02-kpi-icon tone-violet" aria-hidden="true">
                    <ClipboardCheck size={16} strokeWidth={1.9} />
                  </span>
                </div>
                <div className="s02-kpi-value">{ipcs === null ? '—' : ipcs.length}</div>
                <div className="s02-kpi-sub">
                  {drafts.length > 0
                    ? `${drafts.length} unsaved session draft${drafts.length === 1 ? '' : 's'}`
                    : openIpcList.length > 0
                      ? `${openIpcList.length} count${openIpcList.length === 1 ? '' : 's'} in progress`
                      : 'Baseline & receipt setup'}
                </div>
              </button>
            )}
          </section>
        )}

        <div className="s02-body-grid">
          <section className="s02-queue-panel surface-card" aria-label="Priority work queue">
            <div className="s02-panel-header">
              <div>
                <h2 className="s02-panel-title">Priority Queue</h2>
                <p className="s02-panel-subtitle">
                  Actionable requisitions, holds, alerts, and live chapter activity.
                </p>
              </div>
              <div className="s02-segmented-tabs" role="tablist" aria-label="Queue view filter">
                <button
                  type="button"
                  role="tab"
                  aria-selected={activeQueueTab === 'priority'}
                  className={`s02-seg-tab ${activeQueueTab === 'priority' ? 'is-active' : ''}`}
                  onClick={() => setActiveQueueTab('priority')}
                >
                  Action Items ({priorityItems.length})
                </button>
                <button
                  type="button"
                  role="tab"
                  aria-selected={activeQueueTab === 'updates'}
                  className={`s02-seg-tab ${activeQueueTab === 'updates' ? 'is-active' : ''}`}
                  onClick={() => setActiveQueueTab('updates')}
                >
                  Live Updates ({recentNotices.length})
                </button>
                <button
                  type="button"
                  role="tab"
                  aria-selected={activeQueueTab === 'drafts'}
                  className={`s02-seg-tab ${activeQueueTab === 'drafts' ? 'is-active' : ''}`}
                  onClick={() => setActiveQueueTab('drafts')}
                >
                  My Drafts ({drafts.length})
                </button>
              </div>
            </div>

            {activeQueueTab === 'priority' && (
              priorityItems.length === 0 ? (
                <div className="s02-empty-state">
                  <div className="s02-empty-icon" aria-hidden="true">
                    <CheckCircle2 size={20} strokeWidth={1.85} />
                  </div>
                  <div className="s02-empty-heading">All caught up</div>
                  <div className="s02-empty-caption">
                    {searchQuery
                      ? 'No queue items match your current filter.'
                      : 'No pending setup notices, open requests, or active stock holds require your attention right now.'}
                  </div>
                </div>
              ) : (
                <div className="s02-queue-list">
                  {priorityItems.map((item) => (
                    <article key={item.id} className={`s02-queue-card ${item.tagTone}`.trim()}>
                      <div className="s02-queue-card-top">
                        <div className="s02-queue-title-row">
                          <span className="s02-record-pill">{item.pill}</span>
                          <strong className="s02-queue-item-title">{item.title}</strong>
                        </div>
                        <div className="s02-queue-badges">
                          <span className={`s02-status-tag ${item.tagTone}`}>{item.tagLabel}</span>
                        </div>
                      </div>
                      <p className="s02-queue-summary">{item.summary}</p>
                      <div className="s02-queue-footer">
                        <div className="s02-queue-meta-line">
                          <span>{item.meta}</span>
                        </div>
                        <div className="s02-queue-actions">
                          {item.secondaryActionLabel && item.onSecondaryAction && (
                            <button
                              type="button"
                              className="btn-batcave-secondary p03-shrink-btn"
                              onClick={item.onSecondaryAction}
                            >
                              {item.secondaryActionLabel}
                            </button>
                          )}
                          {item.canNavigate && (
                            <button
                              type="button"
                              className="btn-batcave-primary p03-shrink-btn"
                              onClick={item.onAction}
                            >
                              {item.actionLabel}
                            </button>
                          )}
                        </div>
                      </div>
                    </article>
                  ))}
                </div>
              )
            )}

            {activeQueueTab === 'updates' && (
              recentNotices.length === 0 ? (
                <div className="s02-empty-state">
                  <div className="s02-empty-heading">Waiting for chapter updates</div>
                  <div className="s02-empty-caption">
                    Real-time inventory changes and approvals will appear here automatically.
                  </div>
                </div>
              ) : (
                <div className="s02-queue-list">
                  {recentNotices.map((notice) => (
                    <article key={notice.event_id} className="s02-queue-card">
                      <div className="s02-queue-card-top">
                        <div className="s02-queue-title-row">
                          <span className="s02-record-pill">Live</span>
                          <span className="s02-queue-item-title">{formatEventTitle(notice.event_name)}</span>
                        </div>
                        <div className="s02-queue-badges">
                          {notice.resource_version !== null && (
                            <span className="s02-status-tag">Revision {notice.resource_version}</span>
                          )}
                        </div>
                      </div>
                      <div className="s02-queue-meta-line">
                        <span>{formatManilaTime(notice.committed_at)}</span>
                        <span className="s02-panel-caption">
                          {notice.resource_kind.replace(/_/g, ' ')}
                        </span>
                      </div>
                    </article>
                  ))}
                </div>
              )
            )}

            {activeQueueTab === 'drafts' && (
              drafts.length === 0 ? (
                <div className="s02-empty-state">
                  <div className="s02-empty-heading">No unsaved drafts</div>
                  <div className="s02-empty-caption">
                    Work saved temporarily in any form during this session appears here until submitted or cleared on sign-out.
                  </div>
                </div>
              ) : (
                <div className="s02-queue-list">
                  {drafts.map((draft) => {
                    const target = formatDraftTab(draft.formKey);
                    const canResumeDraft =
                      target.tab === 'my_work' ||
                      canEnterWorkflowTab(chapterAccess, target.tab, selectedChapterId) === 'allowed';
                    return (
                      <article key={`${draft.chapterId}-${draft.formKey}`} className="s02-queue-card">
                        <div className="s02-queue-card-top">
                          <div className="s02-queue-title-row">
                            <span className="s02-record-pill">Draft</span>
                            <strong className="s02-queue-item-title">{draft.label}</strong>
                          </div>
                          <div className="s02-queue-badges">
                            <span className="s02-status-tag">Session Draft</span>
                          </div>
                        </div>
                        <div className="s02-queue-footer">
                          <div className="s02-queue-meta-line">
                            <span>Saved {formatManilaTime(draft.updatedAtIso)}</span>
                          </div>
                          <div className="s02-queue-actions">
                            {canResumeDraft && (
                              <button
                                type="button"
                                className="btn-batcave-primary p03-shrink-btn"
                                onClick={() => onSelectTab(target.tab)}
                              >
                                Resume in {target.workspaceLabel}
                              </button>
                            )}
                          </div>
                        </div>
                      </article>
                    );
                  })}
                </div>
              )
            )}
          </section>

          <aside className="s02-right-rail" aria-label="Quick workflow guide">
            <section className="s02-rail-card surface-card">
              <div className="s02-rail-header">
                <div>
                  <h2 className="s02-panel-title">What would you like to do?</h2>
                  <p className="s02-panel-subtitle">Follow the numbered steps in each area, or jump straight to any page.</p>
                </div>
              </div>
              {navState.loading ? (
                <div className="s02-empty-caption" role="status">
                  Loading available pages...
                </div>
              ) : filteredGuideGroups.length === 0 ? (
                <div className="s02-empty-caption">
                  {searchQuery.trim()
                    ? 'No workflow pages match your search.'
                    : 'No operational workspaces are assigned to your role in this chapter.'}
                </div>
              ) : (
                <div className="s02-workflow-guide-groups">
                  {filteredGuideGroups.map((group) => (
                    <div key={group.id} className="s02-guide-group">
                      <div className="s02-guide-group-head">
                        <span className={`s02-domain-badge tone-${group.tone}`} aria-hidden="true">
                          <NavGroupIcon groupId={group.id} size={13} strokeWidth={1.9} />
                        </span>
                        <span className="s02-guide-group-title">{group.label}</span>
                        <span className="s02-guide-group-desc">{group.description}</span>
                      </div>
                      <div className="s02-quick-grid">
                        {group.items.map((route) => (
                          <button
                            key={route.tab}
                            type="button"
                            className="s02-quick-tile"
                            onClick={() => onSelectTab(route.tab)}
                          >
                            <span className="s02-quick-icon" aria-hidden="true">
                              <WorkspaceIcon tab={route.tab} size={15} strokeWidth={1.85} />
                            </span>
                            <span className="s02-quick-text">
                              <span className="s02-quick-title-row">
                                <span className="s02-quick-title">
                                  {typeof route.step === 'number' ? `${route.step}. ` : ''}
                                  {route.quickTitle ?? route.label}
                                </span>
                                <ArrowRight size={13} strokeWidth={2} className="s02-quick-arrow" aria-hidden="true" />
                              </span>
                              <span className="s02-quick-sub">{route.subtitle}</span>
                            </span>
                          </button>
                        ))}
                      </div>
                    </div>
                  ))}
                </div>
              )}
            </section>
          </aside>
        </div>

        <footer className="s02-canvas-footer">
          <button
            type="button"
            className="s02-demo-toggle-btn"
            aria-expanded={showSecurityDrawer}
            onClick={() => setShowSecurityDrawer((prev) => !prev)}
          >
            <ShieldCheck size={14} strokeWidth={1.9} aria-hidden="true" />
            <span>
              {showSecurityDrawer
                ? 'Hide Account Security & Chapter Permissions'
                : 'Account Security, Chapter Permissions & Backup Codes'}
            </span>
          </button>
          <span className="s02-panel-caption">
            Session expires {formatManilaTime(session.expires_at)}
          </span>
        </footer>

        {showSecurityDrawer && (
          <section className="surface-card s02-controls-drawer" aria-label="Account security and chapter permissions">
            <div className="s02-drawer-header">
              <h3 className="s02-drawer-subhead">Chapter Roles, Permissions &amp; Security Controls</h3>
              <button
                type="button"
                className="p02-compact-btn"
                onClick={() => setShowSecurityDrawer(false)}
              >
                Close
              </button>
            </div>
            <ChapterAuthorityBar
              memberships={memberships}
              selectedChapterId={selectedChapterId}
              context={chapterContext}
              access={chapterAccess}
              nextCursor={membershipCursor}
              drafts={drafts}
              onSelectChapter={onSelectChapter}
              onLoadMoreMemberships={onLoadMoreMemberships}
              onRefreshAccess={onRefreshAccess}
            />
            <AuthGate
              session={session}
              onSessionUpdated={onSessionUpdated}
              soundEnabled={soundEnabled}
              onNotify={onNotify}
            />
          </section>
        )}
      </div>
    </main>
  );
}
