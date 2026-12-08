import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { actionBlockReason, formatDutyName } from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import { ContractApiError, formatManilaTime } from '../api/client.ts';
import {
  currentManilaIsoDate,
  listAllocationQueue,
  listOfficerAlerts,
  openSandboxedPrintableHtml,
  printControlReport,
  printInventoryReport,
  printProcurementReport,
  readControlReport,
  readInventoryReport,
  readProcurementReport,
  validateReportDateRange,
} from '../api/stage2Client.ts';
import type {
  AllocationQueueEntry,
  ControlReportResponse,
  ControlReportStatus,
  InventoryReportResponse,
  InventoryReportStatus,
  OfficerAlert,
  OfficerAlertSeverity,
  OfficerAlertType,
  ProcurementReportResponse,
  ProcurementReportStatus,
  Stage2Duty,
} from '../api/stage2Types.ts';
import type { ChapterAccessSnapshot, WorkspaceTab } from '../api/types.ts';
import { useStage2Candidates } from '../api/useStage2Candidates.ts';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { SearchableRecordPicker } from '../components/Stage2RecordPicker.tsx';
import { WorkspaceHeaderCard } from '../components/WorkspaceHeaderCard.tsx';

interface Stage2AlertsReportsWorkspaceProps {
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  chapterAccess: ChapterAccessSnapshot | null;
  onHandoffAllocation: (opts: {
    targetTab: 'reservations_holds' | 'actual_issues';
    rfId: string;
    rfLineId: string;
  }) => void;
  onNavigateTab: (tab: WorkspaceTab, opts?: { soId?: string; paymentId?: string }) => void;
  onBackToDashboard?: () => void;
}

function defaultDateRange(): { from: string; to: string } {
  return {
    from: currentManilaIsoDate(-30),
    to: currentManilaIsoDate(0),
  };
}

export function Stage2AlertsReportsWorkspace({
  chapterId,
  refreshSignal,
  domainSignal = 0,
  chapterAccess,
  onHandoffAllocation,
  onNavigateTab,
  onBackToDashboard,
}: Stage2AlertsReportsWorkspaceProps) {
  const candidates = useStage2Candidates(chapterId, refreshSignal, chapterAccess);
  const initialRange = defaultDateRange();
  const canReadAlerts = !actionBlockReason(chapterAccess, 'alerts.read');
  const canReadQueue = !actionBlockReason(chapterAccess, 'allocation_queue.read');
  const canReadInvReport = !actionBlockReason(chapterAccess, 'reports.inventory.read');
  const canReadProcReport = !actionBlockReason(chapterAccess, 'reports.procurement.read');
  const canReadCtrlReport = !actionBlockReason(chapterAccess, 'reports.control.read');
  const alertsGenRef = useRef(0);
  const queueGenRef = useRef(0);
  const reportGenRef = useRef(0);
  const activeChapterRef = useRef(chapterId);
  useEffect(() => {
    activeChapterRef.current = chapterId;
  }, [chapterId]);

  const [subTab, setSubTab] = useState<'alerts' | 'allocation_queue' | 'reports'>('alerts');
  const [searchQuery, setSearchQuery] = useState('');

  // Alerts state
  const [alertTypeFilter, setAlertTypeFilter] = useState('');
  const [severityFilter, setSeverityFilter] = useState('');
  const [dutyFilter, setDutyFilter] = useState('');
  const [alerts, setAlerts] = useState<OfficerAlert[]>([]);
  const [alertsCursor, setAlertsCursor] = useState<string | null>(null);
  const [matchedDuties, setMatchedDuties] = useState<string[]>([]);

  // Allocation Queue state
  const [queueVariantId, setQueueVariantId] = useState('');
  const [queueRfId, setQueueRfId] = useState('');
  const [queueUnitId, setQueueUnitId] = useState('');
  const [eligibleOnly, setEligibleOnly] = useState(false);
  const [queueRows, setQueueRows] = useState<AllocationQueueEntry[]>([]);
  const [queueCursor, setQueueCursor] = useState<string | null>(null);
  const [queuePolicyNote, setQueuePolicyNote] = useState<string>('');

  // Reports state
  const [reportKind, setReportKind] = useState<'inventory' | 'procurement' | 'control'>(
    'inventory',
  );
  const [dateFrom, setDateFrom] = useState(initialRange.from);
  const [dateTo, setDateTo] = useState(initialRange.to);
  const [reportItemId, setReportItemId] = useState('');
  const [reportVariantId, setReportVariantId] = useState('');
  const [reportLocationId, setReportLocationId] = useState('');
  const [invStatus, setInvStatus] = useState<InventoryReportStatus>('all');
  const [procStatus, setProcStatus] = useState<ProcurementReportStatus>('all');
  const [ctrlStatus, setCtrlStatus] = useState<ControlReportStatus>('all');
  const [inventoryReport, setInventoryReport] = useState<InventoryReportResponse | null>(null);
  const [procurementReport, setProcurementReport] = useState<ProcurementReportResponse | null>(
    null,
  );
  const [controlReport, setControlReport] = useState<ControlReportResponse | null>(null);
  const [reportPrintHtml, setReportPrintHtml] = useState<string | null>(null);

  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);

  const loadAlerts = useCallback(
    async (cursor?: string | null, allowRetry = true) => {
      if (!canReadAlerts) {
        setAlerts([]);
        setAlertsCursor(null);
        setMatchedDuties([]);
        return;
      }
      const targetChapter = chapterId;
      const gen = cursor ? alertsGenRef.current : ++alertsGenRef.current;
      const guard = () =>
        activeChapterRef.current === targetChapter && alertsGenRef.current === gen;
      try {
        const res = await listOfficerAlerts(targetChapter, {
          alert_type: (alertTypeFilter || undefined) as OfficerAlertType | undefined,
          severity: (severityFilter || undefined) as OfficerAlertSeverity | undefined,
          responsible_duty: (dutyFilter || undefined) as Stage2Duty | undefined,
          limit: 50,
          cursor: cursor ?? undefined,
        });
        if (!guard()) return;
        setAlerts((prev) => (cursor ? [...prev, ...res.data] : res.data));
        setAlertsCursor(res.page?.next_cursor ?? null);
        setMatchedDuties(res.caller_matched_duties);
      } catch (err) {
        if (!guard()) return;
        if (err instanceof ContractApiError && err.code === 'snapshot_stale' && cursor && allowRetry) {
          setAlertsCursor(null);
          const fresh = await listOfficerAlerts(targetChapter, {
            alert_type: (alertTypeFilter || undefined) as OfficerAlertType | undefined,
            severity: (severityFilter || undefined) as OfficerAlertSeverity | undefined,
            responsible_duty: (dutyFilter || undefined) as Stage2Duty | undefined,
            limit: 50,
          });
          if (!guard()) return;
          setAlerts(fresh.data);
          setAlertsCursor(fresh.page?.next_cursor ?? null);
          setMatchedDuties(fresh.caller_matched_duties);
          return;
        }
        setError(err);
      }
    },
    [alertTypeFilter, canReadAlerts, chapterId, dutyFilter, severityFilter],
  );

  const loadQueue = useCallback(
    async (cursor?: string | null, allowRetry = true) => {
      if (!canReadQueue) {
        setQueueRows([]);
        setQueueCursor(null);
        setQueuePolicyNote('');
        return;
      }
      const targetChapter = chapterId;
      const gen = cursor ? queueGenRef.current : ++queueGenRef.current;
      const guard = () =>
        activeChapterRef.current === targetChapter && queueGenRef.current === gen;
      try {
        const res = await listAllocationQueue(targetChapter, {
          variant_id: queueVariantId || undefined,
          rf_id: queueRfId || undefined,
          requesting_unit_id: queueUnitId || undefined,
          eligible_only: eligibleOnly,
          limit: 50,
          cursor: cursor ?? undefined,
        });
        if (!guard()) return;
        setQueueRows((prev) => (cursor ? [...prev, ...res.data] : res.data));
        setQueueCursor(res.page?.next_cursor ?? null);
        setQueuePolicyNote(
          `Policy v${res.allocation_policy.version} · Updated ${formatManilaTime(res.observed_at)} · Suggested order only (stock availability is rechecked when reserving)`,
        );
      } catch (err) {
        if (!guard()) return;
        if (err instanceof ContractApiError && err.code === 'snapshot_stale' && cursor && allowRetry) {
          setQueueCursor(null);
          const fresh = await listAllocationQueue(targetChapter, {
            variant_id: queueVariantId || undefined,
            rf_id: queueRfId || undefined,
            requesting_unit_id: queueUnitId || undefined,
            eligible_only: eligibleOnly,
            limit: 50,
          });
          if (!guard()) return;
          setQueueRows(fresh.data);
          setQueueCursor(fresh.page?.next_cursor ?? null);
          setQueuePolicyNote(
            `Policy v${fresh.allocation_policy.version} · Updated ${formatManilaTime(fresh.observed_at)} · Suggested order only (stock availability is rechecked when reserving)`,
          );
          return;
        }
        setError(err);
      }
    },
    [canReadQueue, chapterId, eligibleOnly, queueRfId, queueUnitId, queueVariantId],
  );

  useEffect(() => {
    void loadAlerts(null);
  }, [loadAlerts, refreshSignal, domainSignal]);

  useEffect(() => {
    void loadQueue(null);
  }, [loadQueue, refreshSignal, domainSignal]);

  async function handleRunReport(alsoPrint = false, nextCursor?: string | null) {
    const permitted =
      (reportKind === 'inventory' && canReadInvReport) ||
      (reportKind === 'procurement' && canReadProcReport) ||
      (reportKind === 'control' && canReadCtrlReport);
    if (!permitted) {
      setError(
        new Error(
          actionBlockReason(
            chapterAccess,
            reportKind === 'inventory'
              ? 'reports.inventory.read'
              : reportKind === 'procurement'
                ? 'reports.procurement.read'
                : 'reports.control.read',
          ) ?? 'You do not currently hold permission to run this report.',
        ),
      );
      return;
    }
    const rangeErr = validateReportDateRange(dateFrom, dateTo);
    if (rangeErr) {
      setError(new Error(rangeErr));
      return;
    }
    const targetChapter = chapterId;
    const gen = ++reportGenRef.current;
    const guard = () =>
      activeChapterRef.current === targetChapter && reportGenRef.current === gen;
    setBusy(true);
    setError(null);
    if (!nextCursor) {
      setReportPrintHtml(null);
    }
    try {
      const common = {
        date_from: dateFrom,
        date_to: dateTo,
        item_id: reportItemId || undefined,
        variant_id: reportVariantId || undefined,
        location_id: reportLocationId || undefined,
      };
      if (reportKind === 'inventory') {
        const res = await readInventoryReport(targetChapter, {
          ...common,
          status: invStatus,
          limit: 50,
          cursor: nextCursor ?? undefined,
        });
        if (!guard()) return;
        setInventoryReport((prev) =>
          nextCursor && prev ? { ...res, data: [...prev.data, ...res.data] } : res,
        );
        setProcurementReport(null);
        setControlReport(null);
        if (alsoPrint) {
          const html = await printInventoryReport(targetChapter, { ...common, status: invStatus });
          if (guard()) setReportPrintHtml(html);
        }
      } else if (reportKind === 'procurement') {
        const res = await readProcurementReport(targetChapter, {
          ...common,
          status: procStatus,
          limit: 50,
          cursor: nextCursor ?? undefined,
        });
        if (!guard()) return;
        setProcurementReport((prev) =>
          nextCursor && prev
            ? {
                ...res,
                rf_demand_summary: [...prev.rf_demand_summary, ...res.rf_demand_summary],
                repf_summary: [...prev.repf_summary, ...res.repf_summary],
                purchase_order_summary: [
                  ...prev.purchase_order_summary,
                  ...res.purchase_order_summary,
                ],
              }
            : res,
        );
        setInventoryReport(null);
        setControlReport(null);
        if (alsoPrint) {
          const html = await printProcurementReport(targetChapter, {
            ...common,
            status: procStatus,
          });
          if (guard()) setReportPrintHtml(html);
        }
      } else {
        const res = await readControlReport(targetChapter, {
          ...common,
          status: ctrlStatus,
          limit: 50,
          cursor: nextCursor ?? undefined,
        });
        if (!guard()) return;
        setControlReport((prev) =>
          nextCursor && prev
            ? {
                ...res,
                donation_restrictions: [
                  ...prev.donation_restrictions,
                  ...res.donation_restrictions,
                ],
                restriction_resolutions: [
                  ...prev.restriction_resolutions,
                  ...res.restriction_resolutions,
                ],
                overdue_exceptions: [...prev.overdue_exceptions, ...res.overdue_exceptions],
                audit_history: [...prev.audit_history, ...res.audit_history],
              }
            : res,
        );
        setInventoryReport(null);
        setProcurementReport(null);
        if (alsoPrint) {
          const html = await printControlReport(targetChapter, { ...common, status: ctrlStatus });
          if (guard()) setReportPrintHtml(html);
        }
      }
    } catch (err) {
      if (guard()) {
        setError(err);
      }
    } finally {
      if (guard()) {
        setBusy(false);
      }
    }
  }

  function alertTargetTab(alert: OfficerAlert): WorkspaceTab {
    if (
      alert.alert_type === 'so_pending_review' ||
      alert.alert_type === 'so_reservation_expired_notify_buyer' ||
      alert.alert_type === 'so_financial_resolution_pending' ||
      alert.record_kind === 'financial_resolution_obligation'
    ) {
      return 'sales_buyers_orders';
    }
    if (
      alert.alert_type === 'so_backorder_cost_pending' ||
      alert.alert_type === 'so_backorder_cost_exceeded' ||
      alert.alert_type === 'so_payment_verification_pending' ||
      alert.alert_type === 'so_backorder_funding_lapsed' ||
      alert.record_kind === 'payment' ||
      alert.record_kind === 'sales_order_line'
    ) {
      return 'sales_finance_clocks';
    }
    if (alert.alert_type === 'so_pickup_overdue') {
      return 'sales_customer_releases';
    }
    if (alert.record_kind === 'sales_order') {
      return 'sales_buyers_orders';
    }
    if (
      alert.record_kind === 'repf' ||
      alert.alert_type === 'low_stock_rop' ||
      alert.alert_type === 'open_rf_shortage'
    ) {
      return 'replenishment_repf';
    }
    if (alert.record_kind === 'purchase_order') {
      return 'quotations_po';
    }
    if (alert.record_kind === 'donation') {
      return 'donations_restrictions';
    }
    if (alert.record_kind === 'receiving_discrepancy' || alert.record_kind === 'receiving_hold') {
      return 'receiving_discrepancies';
    }
    if (alert.alert_type === 'booth_pending_approval') {
      return 'booth_setup_checkout';
    }
    if (alert.alert_type === 'booth_manual_or_reconciliation_pending') {
      return 'booth_pos_manual';
    }
    if (
      alert.record_kind === 'booth' ||
      alert.record_kind === 'adj' ||
      alert.record_kind === 'financial_resolution' ||
      alert.record_kind === 'supplier_followup'
    ) {
      return 'booth_closeout_adj';
    }
    return 'requisitions';
  }

  function jumpFromAlert(alert: OfficerAlert) {
    const targetTab = alertTargetTab(alert);
    if (canEnterWorkflowTab(chapterAccess, targetTab, chapterId) !== 'allowed') {
      return;
    }
    const deepLinkOpts =
      alert.record_kind === 'sales_order'
        ? { soId: alert.record_id }
        : alert.record_kind === 'payment'
          ? { paymentId: alert.record_id }
          : undefined;
    onNavigateTab(targetTab, deepLinkOpts);
  }

  const activeReportAction =
    reportKind === 'inventory'
      ? 'reports.inventory.read'
      : reportKind === 'procurement'
        ? 'reports.procurement.read'
        : 'reports.control.read';
  const activeReportBlockReason = actionBlockReason(chapterAccess, activeReportAction);
  const canHandoffReserve = canEnterWorkflowTab(chapterAccess, 'reservations_holds', chapterId) === 'allowed';
  const canHandoffIssue = canEnterWorkflowTab(chapterAccess, 'actual_issues', chapterId) === 'allowed';

  const filteredAlerts = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return alerts;
    return alerts.filter((a) =>
      `${a.alert_type} ${a.record_reference ?? ''} ${a.summary} ${a.responsible_duty}`
        .toLowerCase()
        .includes(q),
    );
  }, [alerts, searchQuery]);

  const filteredQueueRows = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return queueRows;
    return queueRows.filter((r) =>
      `${r.rf_reference} ${r.variant_code} ${r.allocation_tier}`.toLowerCase().includes(q),
    );
  }, [queueRows, searchQuery]);

  return (
    <main className="p03-workspace-shell">
      <div className="p03-workspace-inner">
        <WorkspaceHeaderCard
          headingId="s2ar-heading"
          title="Alerts, Priority Queue & Reports"
          searchId="s2ar-top-search"
          searchValue={searchQuery}
          onSearchChange={setSearchQuery}
          searchPlaceholder="Filter alerts or priority queue items by reference, item, or summary..."
          onRefresh={() => {
            void loadAlerts(null);
            void loadQueue(null);
          }}
          refreshDisabled={busy}
          tabs={[
            { id: 'alerts', label: `Alerts (${filteredAlerts.length})` },
            { id: 'allocation_queue', label: `Priority Queue (${filteredQueueRows.length})` },
            { id: 'reports', label: 'Reports & Print' },
          ]}
          activeTab={subTab}
          onSelectTab={setSubTab}
          tabsAriaLabel="Alerts and reports sections"
          onBack={onBackToDashboard}
        />

        <OperationBanner error={error} />

        {subTab === 'alerts' && (
          <section className="p03-card surface-card form-stack">
            <div className="callout-banner" role="note">
              <span className="callout-dot dot-info" aria-hidden="true" />
              <div>
                <strong>Live Action Alerts:</strong> Alerts clear automatically once the underlying purchase request, order, donation, discrepancy, hold, or low-stock item is resolved. Active roles: {matchedDuties.map(formatDutyName).join(', ') || 'Scoped access'}.
              </div>
            </div>

            <div className="s2-grid-3">
              <div className="form-group">
                <label className="form-label">Alert Category</label>
                <select
                  className="form-control"
                  value={alertTypeFilter}
                  onChange={(e) => setAlertTypeFilter(e.target.value)}
                >
                  <option value="">All Categories</option>
                  <option value="low_stock_rop">Low Stock Alert</option>
                  <option value="open_rf_shortage">Open Stock Request Shortage</option>
                  <option value="repf_pending_approval">Purchase Request Pending Budget Review</option>
                  <option value="po_pending_approval">Purchase Order Pending Approval</option>
                  <option value="da_pending_acknowledgment">Donation Pending Acknowledgment</option>
                  <option value="demand_changed">Linked Request Canceled</option>
                  <option value="open_receiving_discrepancy">Open Receiving Discrepancy</option>
                  <option value="active_missing_source_hold">Active Missing-Source Stock Hold</option>
                  <option value="so_pending_review">Sales Order Pending Review</option>
                  <option value="so_backorder_cost_pending">Sales Order Cost Approval Pending</option>
                  <option value="so_backorder_cost_exceeded">Sales Order Cost Exceeded</option>
                  <option value="so_payment_verification_pending">Payment Verification Pending</option>
                  <option value="so_reservation_expired_notify_buyer">
                    Order Hold Expired (Notify Buyer)
                  </option>
                  <option value="so_backorder_funding_lapsed">Order Funding Deadline Lapsed</option>
                  <option value="so_pickup_overdue">Customer Pickup Overdue</option>
                  <option value="so_financial_resolution_pending">
                    Refund / Credit Resolution Pending
                  </option>
                </select>
              </div>
              <div className="form-group">
                <label className="form-label">Severity</label>
                <select
                  className="form-control"
                  value={severityFilter}
                  onChange={(e) => setSeverityFilter(e.target.value)}
                >
                  <option value="">All Severities</option>
                  <option value="critical">Critical</option>
                  <option value="warning">Warning</option>
                  <option value="info">Info</option>
                </select>
              </div>
              <div className="form-group">
                <label className="form-label">Assigned Role</label>
                <select
                  className="form-control"
                  value={dutyFilter}
                  onChange={(e) => setDutyFilter(e.target.value)}
                >
                  <option value="">All Authorized Roles</option>
                  <option value="INVENTORY">Inventory Officer</option>
                  <option value="PURCHASING">Purchasing Officer</option>
                  <option value="BUDGET_APPROVER">Budget Approver</option>
                  <option value="RECEIVING">Receiving Officer</option>
                  <option value="DISPATCH">Dispatch Officer</option>
                  <option value="CHAPTER_HEAD">Chapter Head</option>
                  <option value="SALES_OFFICER">Sales Officer</option>
                  <option value="SALES_REVIEWER">Sales Reviewer</option>
                  <option value="FINANCE">Finance Officer</option>
                  <option value="BOOTH_CUSTODIAN">Booth Custodian</option>
                  <option value="INDEPENDENT_REVIEWER">Independent Reviewer</option>
                </select>
              </div>
            </div>

            {filteredAlerts.length === 0 ? (
              <p className="p03-muted-copy">No open alerts match the current filters.</p>
            ) : (
              <div className="s2-related-list">
                {filteredAlerts.map((al) => (
                  <div key={al.alert_key} className="s2-related-row">
                    <div>
                      <div className="s2-related-head">
                        <span
                          className={`s2-badge ${
                            al.severity === 'critical'
                              ? 'is-danger'
                              : al.severity === 'warning'
                                ? 'is-warning'
                                : 'is-ready'
                          }`}
                        >
                          {al.severity}
                        </span>
                        <strong>{al.alert_type.replaceAll('_', ' ')}</strong>
                        {al.record_reference && (
                          <span className="s2-mono-pill">{al.record_reference}</span>
                        )}
                        <span className="s2-badge is-neutral">{formatDutyName(al.responsible_duty)}</span>
                      </div>
                      <div>{al.summary}</div>
                      <div className="s2-muted-sm">Detected {formatManilaTime(al.detected_at)}</div>
                    </div>
                    {canEnterWorkflowTab(chapterAccess, alertTargetTab(al), chapterId) === 'allowed' && (
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        onClick={() => jumpFromAlert(al)}
                      >
                        Open Workflow →
                      </button>
                    )}
                  </div>
                ))}
                {alertsCursor && (
                  <div className="s2-action-bar">
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      onClick={() => void loadAlerts(alertsCursor)}
                    >
                      Load More Alerts
                    </button>
                  </div>
                )}
              </div>
            )}
          </section>
        )}

        {subTab === 'allocation_queue' && (
          <section className="p03-card surface-card form-stack">
            <div className="p03-card-header-row">
              <div>
                <h2 className="p03-section-title">Stock Allocation Priority Queue</h2>
                <p className="form-card-subtitle">
                  {queuePolicyNote || 'Active commitments → approved overrides → standard priority.'}
                </p>
              </div>
            </div>

            <div className="s2-grid-3">
              <SearchableRecordPicker
                id="s2-q-var"
                label="Item Filter"
                valueId={queueVariantId}
                options={candidates.variantOptions}
                onSelect={(opt) => setQueueVariantId(opt?.id ?? '')}
              />
              <SearchableRecordPicker
                id="s2-q-rf"
                label="Internal Request Filter"
                valueId={queueRfId}
                options={candidates.rfOptions}
                onSelect={(opt) => setQueueRfId(opt?.id ?? '')}
              />
              <SearchableRecordPicker
                id="s2-q-unit"
                label="Requesting Unit Filter"
                valueId={queueUnitId}
                options={candidates.requestingUnitOptions}
                onSelect={(opt) => setQueueUnitId(opt?.id ?? '')}
              />
            </div>

            <label className="s2-check-row">
              <input
                type="checkbox"
                checked={eligibleOnly}
                onChange={(e) => setEligibleOnly(e.target.checked)}
              />
              Show only requests with immediately available stock
            </label>

            {filteredQueueRows.length === 0 ? (
              <p className="p03-muted-copy">No open approved requests are waiting in the priority queue.</p>
            ) : (
              <div className="s2-table-wrap">
                <table className="s2-table">
                  <thead>
                    <tr>
                      <th>Priority</th>
                      <th>Request &amp; Item</th>
                      <th>Remaining Need</th>
                      <th>Available Stock</th>
                      <th>Held / Restricted</th>
                      <th>Available Batches</th>
                      <th>Fulfillment</th>
                    </tr>
                  </thead>
                  <tbody>
                    {filteredQueueRows.map((row) => (
                      <tr key={`${row.rf_line_id}-${row.queue_position}`}>
                        <td>
                          <strong>#{row.queue_position}</strong>
                          <div className="s2-badge">{row.allocation_tier.replaceAll('_', ' ')}</div>
                          <div className="s2-muted-sm">Rank {row.priority_rank}</div>
                        </td>
                        <td>
                          <strong>{row.rf_reference}</strong>
                          <div className="s2-muted-sm">
                            {row.variant_code} · Due {formatManilaTime(row.needed_at)}
                          </div>
                        </td>
                        <td>
                          <strong>
                            {row.unreserved_outstanding_quantity} {row.unit_code}
                          </strong>
                          <div className="s2-muted-sm">
                            Reserved: {row.active_reserved_quantity} · Issued: {row.issued_quantity}
                          </div>
                        </td>
                        <td>
                          <span
                            className={`s2-badge ${
                              Number.parseFloat(row.eligible_available_quantity) > 0
                                ? 'is-ready'
                                : 'is-danger'
                            }`}
                          >
                            {row.eligible_available_quantity} {row.unit_code}
                          </span>
                        </td>
                        <td>
                          Held: {row.active_stock_hold_quantity} · Scoped Out:{' '}
                          {row.ineligible_restricted_quantity} · Pending Review:{' '}
                          {row.uninterpreted_restricted_quantity}
                        </td>
                        <td>
                          {row.eligible_sources.length === 0 ? (
                            <span className="s2-muted-sm">None available</span>
                          ) : (
                            row.eligible_sources.map((src) => (
                              <div key={src.stock_lot_id} className="s2-muted-sm">
                                {src.source_reference} ({src.free_quantity}, {src.restriction_state})
                              </div>
                            ))
                          )}
                        </td>
                        <td>
                          <div className="s2-inline-actions">
                            {canHandoffReserve && (
                              <button
                                type="button"
                                className="btn-batcave-secondary p02-compact-btn"
                                onClick={() =>
                                  onHandoffAllocation({
                                    targetTab: 'reservations_holds',
                                    rfId: row.rf_id,
                                    rfLineId: row.rf_line_id,
                                  })
                                }
                              >
                                Reserve
                              </button>
                            )}
                            {canHandoffIssue && (
                              <button
                                type="button"
                                className="btn-batcave-primary p02-compact-btn"
                                onClick={() =>
                                  onHandoffAllocation({
                                    targetTab: 'actual_issues',
                                    rfId: row.rf_id,
                                    rfLineId: row.rf_line_id,
                                  })
                                }
                              >
                                Issue Stock
                              </button>
                            )}
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
                {queueCursor && (
                  <div className="s2-action-bar">
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      onClick={() => void loadQueue(queueCursor)}
                    >
                      Load More Queue Entries
                    </button>
                  </div>
                )}
              </div>
            )}
          </section>
        )}

        {subTab === 'reports' && (
          <section className="p03-card surface-card form-stack">
            <div className="p03-card-header-row">
              <div>
                <h2 className="p03-section-title">Inventory, Purchasing &amp; Control Reports</h2>
                <p className="form-card-subtitle">
                  Run date-scoped chapter reports (up to 366 days) with on-screen summaries and printable copies.
                </p>
              </div>
            </div>

            <div className="s2-grid-3">
              <div className="form-group">
                <label className="form-label">Report Type</label>
                <select
                  className="form-control"
                  value={reportKind}
                  onChange={(e) =>
                    setReportKind(e.target.value as 'inventory' | 'procurement' | 'control')
                  }
                >
                  <option value="inventory">Inventory Position &amp; Valuation</option>
                  <option value="procurement">Purchasing &amp; Receiving Summary</option>
                  <option value="control">Donor Conditions &amp; Exceptions</option>
                </select>
              </div>
              <div className="form-group">
                <label className="form-label">Period Start</label>
                <input
                  type="date"
                  className="form-control"
                  value={dateFrom}
                  onChange={(e) => setDateFrom(e.target.value)}
                />
              </div>
              <div className="form-group">
                <label className="form-label">Period End</label>
                <input
                  type="date"
                  className="form-control"
                  value={dateTo}
                  onChange={(e) => setDateTo(e.target.value)}
                />
              </div>
            </div>

            <div className="s2-grid-3">
              <SearchableRecordPicker
                id="s2-rpt-item"
                label="Item Filter (optional)"
                valueId={reportItemId}
                options={candidates.itemOptions}
                onSelect={(opt) => setReportItemId(opt?.id ?? '')}
              />
              <SearchableRecordPicker
                id="s2-rpt-var"
                label="Variant Filter (optional)"
                valueId={reportVariantId}
                options={candidates.variantOptions}
                onSelect={(opt) => setReportVariantId(opt?.id ?? '')}
              />
              <SearchableRecordPicker
                id="s2-rpt-loc"
                label="Location Filter (optional)"
                valueId={reportLocationId}
                options={candidates.locationOptions}
                onSelect={(opt) => setReportLocationId(opt?.id ?? '')}
              />
            </div>

            <div className="s2-action-bar">
              {reportKind === 'inventory' && (
                <select
                  className="form-control"
                  style={{ maxWidth: 260 }}
                  value={invStatus}
                  onChange={(e) => setInvStatus(e.target.value as InventoryReportStatus)}
                >
                  <option value="all">All Stock States</option>
                  <option value="low_stock">Low Stock Only</option>
                  <option value="with_shortage">With Request Shortage</option>
                  <option value="with_quarantine">With Quarantined / Rejected</option>
                  <option value="with_uninterpreted_restriction">
                    With Unreviewed Donor Stock
                  </option>
                </select>
              )}
              {reportKind === 'procurement' && (
                <select
                  className="form-control"
                  style={{ maxWidth: 260 }}
                  value={procStatus}
                  onChange={(e) => setProcStatus(e.target.value as ProcurementReportStatus)}
                >
                  <option value="all">All Purchasing States</option>
                  <option value="open_demand">Open Stock Requests</option>
                  <option value="awaiting_approval">Awaiting Approval</option>
                  <option value="in_procurement">In Purchasing</option>
                  <option value="partially_received">Partially Received</option>
                  <option value="with_discrepancy">With Open Discrepancy</option>
                  <option value="demand_changed">Linked Request Canceled</option>
                </select>
              )}
              {reportKind === 'control' && (
                <select
                  className="form-control"
                  style={{ maxWidth: 260 }}
                  value={ctrlStatus}
                  onChange={(e) => setCtrlStatus(e.target.value as ControlReportStatus)}
                >
                  <option value="all">All Control Items</option>
                  <option value="uninterpreted_restriction">Pending Donor Conditions</option>
                  <option value="bounded_restriction">Scoped Donor Conditions</option>
                  <option value="overdue_exception">Overdue Exceptions</option>
                  <option value="discrepancy_open">Open Discrepancies</option>
                  <option value="hold_open">Open Missing-Source Holds</option>
                </select>
              )}

              <button
                type="button"
                className="btn-batcave-primary p02-compact-btn"
                disabled={busy || activeReportBlockReason !== null}
                title={activeReportBlockReason ?? undefined}
                onClick={() => void handleRunReport(false)}
              >
                {busy ? 'Generating...' : 'Run Report'}
              </button>
              <button
                type="button"
                className="btn-batcave-secondary p02-compact-btn"
                disabled={busy || activeReportBlockReason !== null}
                title={activeReportBlockReason ?? undefined}
                onClick={() => void handleRunReport(true)}
              >
                Open Printable View
              </button>
            </div>

            {inventoryReport && (
              <div className="s2-detail-panel">
                <div className="callout-banner" role="note">
                  <span className="callout-dot dot-info" aria-hidden="true" />
                  <div>
                    <strong>Separate Stock Views ({inventoryReport.metadata.currency_label}):</strong>{' '}
                    On-hand, available, reserved, quarantined, and incoming order counts show separate views and should not be summed together. Total Usable Value: <strong>PHP {inventoryReport.totals.total_usable_valuation_php}</strong>.
                  </div>
                </div>
                <div className="s2-table-wrap">
                  <table className="s2-table">
                    <thead>
                      <tr>
                        <th>Item &amp; Location</th>
                        <th>Condition / Restriction</th>
                        <th>Usable On-Hand</th>
                        <th>Available</th>
                        <th>Quarantined / Rejected</th>
                        <th>Incoming Orders</th>
                        <th>Value (PHP)</th>
                      </tr>
                    </thead>
                    <tbody>
                      {inventoryReport.data.map((row, idx) => (
                        <tr key={`${row.variant_id}-${row.restriction_state}-${idx}`}>
                          <td>
                            <strong>{row.variant_code}</strong> ({row.unit_code})
                            <div className="s2-muted-sm">{row.location_name}</div>
                          </td>
                          <td>
                            {row.condition} ·{' '}
                            <span
                              className={`s2-badge ${
                                row.restriction_state === 'uninterpreted'
                                  ? 'is-danger'
                                  : row.restriction_state === 'bounded'
                                    ? 'is-warning'
                                    : 'is-ready'
                              }`}
                            >
                              {row.restriction_state}
                            </span>
                          </td>
                          <td>{row.usable_stockroom_on_hand}</td>
                          <td>{row.available_to_allocate}</td>
                          <td>{row.quarantined_rejected}</td>
                          <td>{row.inbound_open_po}</td>
                          <td>PHP {row.usable_valuation_php}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                {inventoryReport.page.next_cursor && (
                  <div className="s2-action-bar">
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      disabled={busy}
                      onClick={() => void handleRunReport(false, inventoryReport.page.next_cursor)}
                    >
                      Load More Report Rows
                    </button>
                  </div>
                )}
              </div>
            )}

            {procurementReport && (
              <div className="s2-detail-panel">
                <div className="s2-kpi-strip">
                  <span className="s2-kpi-chip">Open Request Lines: {procurementReport.totals.open_rf_lines_count}</span>
                  <span className="s2-kpi-chip">Purchase Requests: {procurementReport.totals.repf_count}</span>
                  <span className="s2-kpi-chip">Purchase Orders: {procurementReport.totals.po_count}</span>
                  <span className="s2-kpi-chip">Ordered PHP: {procurementReport.totals.total_ordered_php}</span>
                  <span className="s2-kpi-chip">Accepted PHP: {procurementReport.totals.total_accepted_value_php}</span>
                </div>
                <div className="s2-table-wrap">
                  <table className="s2-table">
                    <thead>
                      <tr>
                        <th>Order Reference</th>
                        <th>Supplier</th>
                        <th>Status</th>
                        <th>Ordered / Accepted / Open</th>
                        <th>Ordered PHP</th>
                        <th>Open Discrepancies</th>
                      </tr>
                    </thead>
                    <tbody>
                      {procurementReport.purchase_order_summary.map((row) => (
                        <tr key={row.po_line_id}>
                          <td>{row.po_reference ?? 'Draft'}</td>
                          <td>{row.supplier_name}</td>
                          <td>{row.status.replaceAll('_', ' ')}</td>
                          <td>
                            {row.ordered_quantity} / {row.accepted_quantity} / {row.outstanding_quantity}{' '}
                            {row.unit_code}
                          </td>
                          <td>PHP {row.ordered_total_php}</td>
                          <td>{row.open_discrepancy_count}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                {procurementReport.page.next_cursor && (
                  <div className="s2-action-bar">
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      disabled={busy}
                      onClick={() => void handleRunReport(false, procurementReport.page.next_cursor)}
                    >
                      Load More Report Rows
                    </button>
                  </div>
                )}
              </div>
            )}

            {controlReport && (
              <div className="s2-detail-panel">
                <div className="s2-kpi-strip">
                  <span className="s2-kpi-chip">Donations: {controlReport.totals.donation_row_count}</span>
                  <span className="s2-kpi-chip">
                    Pending Conditions: {controlReport.totals.uninterpreted_donation_count}
                  </span>
                  <span className="s2-kpi-chip">
                    Overdue Exceptions: {controlReport.totals.overdue_exception_count}
                  </span>
                  <span className="s2-kpi-chip">
                    Declared In-Kind PHP: {controlReport.totals.total_declared_donation_value_php}
                  </span>
                </div>
                <div className="s2-table-wrap">
                  <table className="s2-table">
                    <thead>
                      <tr>
                        <th>Exception / Donation</th>
                        <th>Condition / Status</th>
                        <th>Summary</th>
                      </tr>
                    </thead>
                    <tbody>
                      {controlReport.overdue_exceptions.map((ex) => (
                        <tr key={ex.record_id}>
                          <td>
                            <strong>{ex.record_reference ?? ex.record_id}</strong> ({formatDutyName(ex.responsible_duty)})
                          </td>
                          <td>
                            <span className="s2-badge is-warning">{ex.status}</span> ({ex.overdue_hours}h)
                          </td>
                          <td>{ex.summary}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                {controlReport.page.next_cursor && (
                  <div className="s2-action-bar">
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      disabled={busy}
                      onClick={() => void handleRunReport(false, controlReport.page.next_cursor)}
                    >
                      Load More Report Rows
                    </button>
                  </div>
                )}
              </div>
            )}

            {reportPrintHtml && (
              <div className="s2-audit-body">
                <div className="s2-action-bar">
                  <button
                    type="button"
                    className="btn-batcave-primary p02-compact-btn"
                    onClick={() => openSandboxedPrintableHtml(reportPrintHtml)}
                  >
                    Print / Save PDF
                  </button>
                </div>
                <iframe
                  sandbox=""
                  title="Chapter Printable Report"
                  srcDoc={reportPrintHtml}
                  className="s2-print-frame"
                />
              </div>
            )}
          </section>
        )}
      </div>
    </main>
  );
}
