import { useCallback, useEffect, useRef, useState } from 'react';
import { actionBlockReason, isActionPermitted } from '../api/access.ts';
import { formatManilaTime } from '../api/client.ts';
import { currentManilaIsoDate, openSandboxedPrintableHtml } from '../api/stage2Client.ts';
import type {
  ControlReportStatus,
  OfficerAlert,
  OfficerAlertSeverity,
  OfficerAlertType,
} from '../api/stage2Types.ts';
import type { SalesOrderStatus } from '../api/stage3Types.ts';
import {
  listStage4OfficerAlerts,
  printBoothsReport,
  printStage4ControlReport,
  printStage4FinanceReport,
  readBoothsReport,
  readStage4ControlReport,
  readStage4FinanceReport,
  validateStage4ReportDateRange,
} from '../api/stage4Client.ts';
import type { Stage4FinanceReport } from '../api/stage4Client.ts';
import type {
  BoothsReport,
  ControlReportStage4Response,
  Stage4Duty,
} from '../api/stage4Types.ts';
import type { ChapterAccessSnapshot, WorkspaceTab } from '../api/types.ts';
import { useStage2Candidates } from '../api/useStage2Candidates.ts';
import { NavFlowHeader } from '../components/NavFlowHeader.tsx';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { SearchableRecordPicker } from '../components/Stage2RecordPicker.tsx';
import { Stage4RealtimeStatusBanner } from '../components/Stage4SharedComponents.tsx';
import type { RealtimeStatus } from '../realtime/reverbClient.ts';

interface Stage4AlertsReportsWorkspaceProps {
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  realtimeStatus?: RealtimeStatus;
  chapterAccess: ChapterAccessSnapshot | null;
  onNavigateTab: (
    tab: WorkspaceTab,
    opts?: {
      boothId?: string;
      adjId?: string;
      resolutionId?: string;
      followupId?: string;
      soId?: string;
      paymentId?: string;
      section?: 'closeout' | 'adj' | 'finance' | 'supplier';
      posSection?: 'pos' | 'manual_or' | 'sales';
    },
  ) => void;
  onBackToDashboard: () => void;
}

export function Stage4AlertsReportsWorkspace({
  chapterId,
  refreshSignal,
  domainSignal = 0,
  realtimeStatus = 'connected',
  chapterAccess,
  onNavigateTab,
  onBackToDashboard,
}: Stage4AlertsReportsWorkspaceProps) {
  const candidates = useStage2Candidates(chapterId, refreshSignal, chapterAccess);
  const canReadAlerts = isActionPermitted(chapterAccess, 'alerts.read');
  const canReadBoothsReport = isActionPermitted(chapterAccess, 'reports.booths.read');
  const canReadFinanceReport = isActionPermitted(chapterAccess, 'reports.finance.read');
  const canReadControlReport = isActionPermitted(chapterAccess, 'reports.control.read');

  const [subTab, setSubTab] = useState<'alerts' | 'booths' | 'finance' | 'control'>('alerts');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);

  // Alerts
  const [alertTypeFilter, setAlertTypeFilter] = useState<OfficerAlertType | ''>('');
  const [severityFilter, setSeverityFilter] = useState<OfficerAlertSeverity | ''>('');
  const [dutyFilter, setDutyFilter] = useState<Stage4Duty | ''>('');
  const [alerts, setAlerts] = useState<OfficerAlert[]>([]);
  const [matchedDuties, setMatchedDuties] = useState<string[]>([]);
  const [observedAt, setObservedAt] = useState<string>('');
  const [alertsCursor, setAlertsCursor] = useState<string | null>(null);

  // Shared 366-day Manila range
  const [dateFrom, setDateFrom] = useState(() => currentManilaIsoDate(-30));
  const [dateTo, setDateTo] = useState(() => currentManilaIsoDate(0));

  // Booths Report
  const [boothFilterId, setBoothFilterId] = useState('');
  const [boothsReport, setBoothsReport] = useState<BoothsReport | null>(null);

  // Extended Finance Report
  const [soStatusFilter, setSoStatusFilter] = useState<SalesOrderStatus | ''>('');
  const [financeReport, setFinanceReport] = useState<Stage4FinanceReport | null>(null);

  // Extended Control Report
  const [ctrlStatus, setCtrlStatus] = useState<ControlReportStatus>('all');
  const [ctrlVariantId, setCtrlVariantId] = useState('');
  const [controlReport, setControlReport] = useState<ControlReportStage4Response | null>(null);
  const [controlCursor, setControlCursor] = useState<string | null>(null);

  const [printHtmlPreview, setPrintHtmlPreview] = useState<string | null>(null);
  const loadGenRef = useRef(0);
  const reportGenRef = useRef(0);
  const loadedReportsRef = useRef<{ booths: boolean; finance: boolean; control: boolean }>({
    booths: false,
    finance: false,
    control: false,
  });

  const loadAlerts = useCallback(
    async (cursor?: string) => {
      if (!canReadAlerts || !chapterId) {
        return;
      }
      const gen = ++loadGenRef.current;
      try {
        const res = await listStage4OfficerAlerts(chapterId, {
          alert_type: alertTypeFilter || undefined,
          severity: severityFilter || undefined,
          responsible_duty: dutyFilter || undefined,
          limit: 50,
          cursor,
        });
        if (loadGenRef.current !== gen) {
          return;
        }
        setAlerts((prev) => (cursor ? [...prev, ...res.data] : res.data));
        setMatchedDuties(res.caller_matched_duties);
        setObservedAt(res.observed_at);
        setAlertsCursor(res.page?.next_cursor ?? null);
      } catch (err) {
        if (loadGenRef.current === gen) {
          setError(err);
        }
      }
    },
    [alertTypeFilter, canReadAlerts, chapterId, dutyFilter, severityFilter],
  );

  const refreshMountedReports = useCallback(async () => {
    if (!chapterId) {
      return;
    }
    const gen = ++reportGenRef.current;
    const tasks: Array<Promise<void>> = [];
    if (loadedReportsRef.current.booths && canReadBoothsReport && !validateStage4ReportDateRange(dateFrom, dateTo)) {
      tasks.push(
        readBoothsReport(chapterId, {
          date_from: dateFrom,
          date_to: dateTo,
          booth_id: boothFilterId.trim() || undefined,
        }).then((rpt) => {
          if (reportGenRef.current === gen) setBoothsReport(rpt);
        }),
      );
    }
    if (loadedReportsRef.current.finance && canReadFinanceReport && !validateStage4ReportDateRange(dateFrom, dateTo)) {
      tasks.push(
        readStage4FinanceReport(chapterId, {
          date_from: dateFrom,
          date_to: dateTo,
          status: soStatusFilter || undefined,
        }).then((rpt) => {
          if (reportGenRef.current === gen) setFinanceReport(rpt);
        }),
      );
    }
    if (loadedReportsRef.current.control && canReadControlReport && !validateStage4ReportDateRange(dateFrom, dateTo)) {
      tasks.push(
        readStage4ControlReport(chapterId, {
          date_from: dateFrom,
          date_to: dateTo,
          status: ctrlStatus,
          variant_id: ctrlVariantId || undefined,
          limit: 50,
        }).then((rpt) => {
          if (reportGenRef.current === gen) {
            setControlReport(rpt);
            setControlCursor(rpt.page?.next_cursor ?? null);
          }
        }),
      );
    }
    if (tasks.length > 0) {
      await Promise.allSettled(tasks);
    }
  }, [
    boothFilterId,
    canReadBoothsReport,
    canReadControlReport,
    canReadFinanceReport,
    chapterId,
    ctrlStatus,
    ctrlVariantId,
    dateFrom,
    dateTo,
    soStatusFilter,
  ]);

  useEffect(() => {
    void (async () => {
      await loadAlerts();
      await refreshMountedReports();
    })();
  }, [loadAlerts, refreshMountedReports, refreshSignal, domainSignal]);

  // Refresh derived alerts & mounted reports on focus per notifications.md
  useEffect(() => {
    const onFocus = () => {
      void loadAlerts();
      void refreshMountedReports();
    };
    window.addEventListener('focus', onFocus);
    return () => window.removeEventListener('focus', onFocus);
  }, [loadAlerts, refreshMountedReports]);

  async function handleRunBoothsReport() {
    const msg = validateStage4ReportDateRange(dateFrom, dateTo);
    if (msg) {
      setError(new Error(msg));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const rpt = await readBoothsReport(chapterId, {
        date_from: dateFrom,
        date_to: dateTo,
        booth_id: boothFilterId.trim() || undefined,
      });
      loadedReportsRef.current.booths = true;
      setBoothsReport(rpt);
    } catch (err) {
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handleRunFinanceReport() {
    const msg = validateStage4ReportDateRange(dateFrom, dateTo);
    if (msg) {
      setError(new Error(msg));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const rpt = await readStage4FinanceReport(chapterId, {
        date_from: dateFrom,
        date_to: dateTo,
        status: soStatusFilter || undefined,
      });
      loadedReportsRef.current.finance = true;
      setFinanceReport(rpt);
    } catch (err) {
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handleRunControlReport(cursor?: string) {
    const msg = validateStage4ReportDateRange(dateFrom, dateTo);
    if (msg) {
      setError(new Error(msg));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const rpt = await readStage4ControlReport(chapterId, {
        date_from: dateFrom,
        date_to: dateTo,
        status: ctrlStatus,
        variant_id: ctrlVariantId || undefined,
        limit: 50,
        cursor,
      });
      loadedReportsRef.current.control = true;
      setControlReport(rpt);
      setControlCursor(rpt.page?.next_cursor ?? null);
    } catch (err) {
      setError(err);
    } finally {
      setBusy(false);
    }
  }

  async function handlePrint(fetcher: () => Promise<string>) {
    setError(null);
    try {
      const html = await fetcher();
      setPrintHtmlPreview(html);
      openSandboxedPrintableHtml(html);
    } catch (err) {
      setError(err);
    }
  }

  function jumpFromAlert(alert: OfficerAlert) {
    switch (alert.record_kind) {
      case 'booth':
        if (alert.alert_type === 'booth_pending_approval') {
          onNavigateTab('booth_setup_checkout', { boothId: alert.record_id });
        } else if (alert.alert_type === 'booth_manual_or_reconciliation_pending') {
          onNavigateTab('booth_pos_manual', { boothId: alert.record_id, posSection: 'manual_or' });
        } else {
          onNavigateTab('booth_closeout_adj', { boothId: alert.record_id, section: 'closeout' });
        }
        return;
      case 'adj':
        onNavigateTab('booth_closeout_adj', { adjId: alert.record_id, section: 'adj' });
        return;
      case 'financial_resolution':
        onNavigateTab('booth_closeout_adj', { resolutionId: alert.record_id, section: 'finance' });
        return;
      case 'supplier_followup':
        onNavigateTab('booth_closeout_adj', { followupId: alert.record_id, section: 'supplier' });
        return;
      case 'financial_resolution_obligation':
        onNavigateTab('booth_closeout_adj', { section: 'finance' });
        return;
      case 'sales_order':
        onNavigateTab('sales_buyers_orders', { soId: alert.record_id });
        return;
      case 'sales_order_line':
        onNavigateTab('sales_finance_clocks');
        return;
      case 'payment':
        onNavigateTab('sales_finance_clocks', { paymentId: alert.record_id });
        return;
      default:
        onNavigateTab('stage2_alerts_reports');
    }
  }

  return (
    <main className="p03-workspace-shell" data-testid="stage4-alerts-reports-workspace">
      <div className="p03-workspace-inner">
        <NavFlowHeader
          headingId="stage4-alerts-reports-heading"
          title="Stage 4 Officer Alerts & Reports (Booths · Finance · Control)"
          subtitle="S-20 — Server-derived actionable alerts and 366-day Manila-scoped JSON + printable HTML reports. Binary PDF/CSV exports remain deferred (RPT-07)."
          onBack={onBackToDashboard}
        />

        <OperationBanner error={error} />

        <Stage4RealtimeStatusBanner realtimeStatus={realtimeStatus} />

        <section className="p03-card surface-card form-stack">
          <div className="p03-filter-pill-bar" role="tablist" aria-label="Stage 4 Alerts and Reports tabs">
            {[
              { id: 'alerts', label: `Officer Alerts (${alerts.length})` },
              { id: 'booths', label: 'Booths Reconciliation Report' },
              { id: 'finance', label: 'Finance Report (Track 1 + Booths)' },
              { id: 'control', label: 'Control Report (ADJ + Counts + Supplier)' },
            ].map((t) => (
              <button
                key={t.id}
                type="button"
                role="tab"
                aria-selected={subTab === t.id}
                className={`p03-filter-pill ${subTab === t.id ? 'is-active' : ''}`}
                onClick={() => setSubTab(t.id as typeof subTab)}
              >
                {t.label}
              </button>
            ))}
          </div>

          {subTab === 'alerts' && (
            <div className="form-stack">
              <div className="p03-card-header-row">
                <div>
                  <h3 className="s2-panel-title">Live Server-Authorized Officer Alerts</h3>
                  <p className="s2-panel-sub">
                    Derived dynamically (no dismissal API). Matched duties: {matchedDuties.join(', ') || 'None'} ·
                    Observed: {observedAt ? formatManilaTime(observedAt) : '—'}
                  </p>
                </div>
                <button
                  type="button"
                  className="btn-batcave-secondary p02-compact-btn"
                  onClick={() => void loadAlerts()}
                >
                  Refresh Alerts
                </button>
              </div>

              <div className="p03-two-col">
                <label className="form-group">
                  <span className="form-label">Alert Type Filter</span>
                  <select
                    className="form-control"
                    value={alertTypeFilter}
                    onChange={(e) => setAlertTypeFilter((e.target.value || '') as OfficerAlertType | '')}
                  >
                    <option value="">All authorized alerts</option>
                    <option value="booth_pending_approval">booth_pending_approval</option>
                    <option value="booth_manual_or_reconciliation_pending">booth_manual_or_reconciliation_pending</option>
                    <option value="booth_open_variance_or_damage">booth_open_variance_or_damage</option>
                    <option value="booth_remittance_discrepancy">booth_remittance_discrepancy</option>
                    <option value="adj_pending_inspection_or_recount">adj_pending_inspection_or_recount</option>
                    <option value="adj_pending_approval">adj_pending_approval</option>
                    <option value="adj_variance_pending_second_approval">adj_variance_pending_second_approval</option>
                    <option value="refund_approved_pending_execution">refund_approved_pending_execution</option>
                    <option value="supplier_followup_pending">supplier_followup_pending</option>
                  </select>
                </label>
                <div className="p03-two-col">
                  <label className="form-group">
                    <span className="form-label">Severity</span>
                    <select
                      className="form-control"
                      value={severityFilter}
                      onChange={(e) => setSeverityFilter((e.target.value || '') as OfficerAlertSeverity | '')}
                    >
                      <option value="">All severities</option>
                      <option value="critical">critical</option>
                      <option value="warning">warning</option>
                      <option value="info">info</option>
                    </select>
                  </label>
                  <label className="form-group">
                    <span className="form-label">Responsible Duty</span>
                    <input
                      type="text"
                      className="form-control"
                      value={dutyFilter}
                      onChange={(e) => setDutyFilter((e.target.value.trim() || '') as Stage4Duty | '')}
                      placeholder="e.g. FINANCE"
                    />
                  </label>
                </div>
              </div>

              {alerts.length === 0 ? (
                <p className="p03-muted-copy">No open authorized officer alerts match these filters.</p>
              ) : (
                <div className="p03-history-list">
                  {alerts.map((al) => (
                    <article key={al.alert_key} className="p03-history-card">
                      <div className="p03-history-head">
                        <div className="p03-history-title-group">
                          <span className={`s2-badge ${al.severity === 'critical' ? 'is-danger' : 'is-warning'}`}>
                            {al.severity}
                          </span>
                          <strong>{al.alert_type}</strong>
                          <span className="p03-version-pill">{al.responsible_duty}</span>
                          <span className="s2-muted-sm">{al.record_reference ?? al.record_id}</span>
                        </div>
                        <button
                          type="button"
                          className="btn-batcave-primary p02-compact-btn"
                          onClick={() => jumpFromAlert(al)}
                        >
                          Open Record →
                        </button>
                      </div>
                      <p>{al.summary}</p>
                    </article>
                  ))}
                </div>
              )}

              {alertsCursor && (
                <button
                  type="button"
                  className="btn-batcave-secondary"
                  onClick={() => void loadAlerts(alertsCursor)}
                >
                  Load Next Alerts Page
                </button>
              )}
            </div>
          )}

          {subTab !== 'alerts' && (
            <div className="s2-panel p03-two-col">
              <label className="form-group">
                <span className="form-label">Date From (Asia/Manila, max 366d span)</span>
                <input type="date" className="form-control" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
              </label>
              <label className="form-group">
                <span className="form-label">Date To (Asia/Manila)</span>
                <input type="date" className="form-control" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
              </label>
            </div>
          )}

          {subTab === 'booths' && (
            <div className="form-stack">
              <label className="form-group">
                <span className="form-label">Booth Filter (UUID optional)</span>
                <input type="text" className="form-control" value={boothFilterId} onChange={(e) => setBoothFilterId(e.target.value)} />
              </label>
              <div className="s2-btn-row">
                <button
                  type="button"
                  className="btn-batcave-primary"
                  disabled={busy || !canReadBoothsReport}
                  title={actionBlockReason(chapterAccess, 'reports.booths.read') ?? undefined}
                  onClick={() => void handleRunBoothsReport()}
                >
                  Run Booths Report (JSON)
                </button>
                <button
                  type="button"
                  className="btn-batcave-secondary"
                  disabled={!canReadBoothsReport}
                  onClick={() =>
                    void handlePrint(() =>
                      printBoothsReport(chapterId, {
                        date_from: dateFrom,
                        date_to: dateTo,
                        booth_id: boothFilterId.trim() || undefined,
                      }),
                    )
                  }
                >
                  Print Booths HTML
                </button>
              </div>

              {boothsReport && (
                <div className="s2-panel form-stack">
                  <div className="s2-muted-sm">
                    Generated: {formatManilaTime(boothsReport.generated_at)} · Basis: {boothsReport.business_timezone} · Currency: {boothsReport.currency}
                  </div>
                  {boothsReport.booths.map((row) => (
                    <article key={row.booth_id} className="p03-history-card">
                      <div className="p03-history-head">
                        <strong>Booth {row.booth_id.slice(0, 8)}…</strong>
                        <span className="s2-badge is-neutral">{row.status}</span>
                        <span className="s2-mono-pill">Gross ₱{row.sales_totals.gross_sales_php}</span>
                        <span className={`s2-badge ${row.closure_ready ? 'is-ready' : 'is-warning'}`}>
                          {row.closure_ready ? 'Closure Ready' : `${row.closure_blockers.length} Blocker(s)`}
                        </span>
                      </div>
                      <div className="s2-muted-sm">
                        Live: ₱{row.sales_totals.live_sales_php} · Manual: ₱{row.sales_totals.manual_sales_php} · Float movements: {row.float_movements.length} · Remittances: {row.verified_remittances.length}
                      </div>
                      {row.sales.length > 0 && (
                        <div className="s2-table-wrap">
                          <table className="s2-table">
                            <thead>
                              <tr>
                                <th>Receipt</th>
                                <th>Mode</th>
                                <th>Sold At (Original Business Time)</th>
                                <th>Entered At (Server Time)</th>
                                <th>Total</th>
                              </tr>
                            </thead>
                            <tbody>
                              {row.sales.map((s) => (
                                <tr key={s.id}>
                                  <td className="s2-mono-pill">{s.receipt_reference}</td>
                                  <td>{s.entry_mode}</td>
                                  <td>{formatManilaTime(s.original_sold_at)}</td>
                                  <td>{formatManilaTime(s.entered_at)}</td>
                                  <td className="s2-mono-pill">₱{s.total_php}</td>
                                </tr>
                              ))}
                            </tbody>
                          </table>
                        </div>
                      )}
                    </article>
                  ))}
                </div>
              )}
            </div>
          )}

          {subTab === 'finance' && (
            <div className="form-stack">
              <label className="form-group">
                <span className="form-label">SO Status Filter (optional)</span>
                <select
                  className="form-control"
                  value={soStatusFilter}
                  onChange={(e) => setSoStatusFilter((e.target.value || '') as SalesOrderStatus | '')}
                >
                  <option value="">All SO statuses</option>
                  <option value="approved">approved</option>
                  <option value="partially_fulfilled">partially_fulfilled</option>
                  <option value="fulfilled">fulfilled</option>
                  <option value="canceled">canceled</option>
                  <option value="closed">closed</option>
                </select>
              </label>
              <div className="s2-btn-row">
                <button
                  type="button"
                  className="btn-batcave-primary"
                  disabled={busy || !canReadFinanceReport}
                  title={actionBlockReason(chapterAccess, 'reports.finance.read') ?? undefined}
                  onClick={() => void handleRunFinanceReport()}
                >
                  Run Stage 4 Finance Report
                </button>
                <button
                  type="button"
                  className="btn-batcave-secondary"
                  disabled={!canReadFinanceReport}
                  onClick={() =>
                    void handlePrint(() =>
                      printStage4FinanceReport(chapterId, {
                        date_from: dateFrom,
                        date_to: dateTo,
                        status: soStatusFilter || undefined,
                      }),
                    )
                  }
                >
                  Print Finance HTML
                </button>
              </div>
              {financeReport && (
                <div className="s3-metric-strip">
                  <div className="s2-panel">
                    <span className="form-label">Booth Gross Sales</span>
                    <strong className="s2-mono-pill">₱{financeReport.booth_sales_totals?.gross_sales_php ?? '0.00'}</strong>
                  </div>
                  <div className="s2-panel">
                    <span className="form-label">Executed Booth Refunds</span>
                    <strong className="s2-mono-pill">₱{financeReport.booth_executed_refunds_php ?? '0.00'}</strong>
                  </div>
                  <div className="s2-panel">
                    <span className="form-label">Verified Booth Cash Remittances</span>
                    <strong className="s2-mono-pill">₱{financeReport.booth_verified_cash_remittances_php ?? '0.00'}</strong>
                  </div>
                  <div className="s2-panel">
                    <span className="form-label">Verified Booth GCash Remittances</span>
                    <strong className="s2-mono-pill">₱{financeReport.booth_verified_gcash_remittances_php ?? '0.00'}</strong>
                  </div>
                </div>
              )}
            </div>
          )}

          {subTab === 'control' && (
            <div className="form-stack">
              <div className="p03-two-col">
                <label className="form-group">
                  <span className="form-label">Control Status</span>
                  <select
                    className="form-control"
                    value={ctrlStatus}
                    onChange={(e) => setCtrlStatus(e.target.value as ControlReportStatus)}
                  >
                    <option value="all">all</option>
                    <option value="uninterpreted_restriction">uninterpreted_restriction</option>
                    <option value="bounded_restriction">bounded_restriction</option>
                    <option value="overdue_exception">overdue_exception</option>
                    <option value="discrepancy_open">discrepancy_open</option>
                    <option value="hold_open">hold_open</option>
                    <option value="resolved">resolved</option>
                  </select>
                </label>
                <SearchableRecordPicker
                  id="stage4-control-variant"
                  label="Variant Filter (optional)"
                  options={candidates.variantOptions}
                  valueId={ctrlVariantId}
                  onSelect={(opt) => setCtrlVariantId(opt?.id ?? '')}
                />
              </div>
              <div className="s2-btn-row">
                <button
                  type="button"
                  className="btn-batcave-primary"
                  disabled={busy || !canReadControlReport}
                  title={actionBlockReason(chapterAccess, 'reports.control.read') ?? undefined}
                  onClick={() => void handleRunControlReport()}
                >
                  Run Stage 4 Control Report
                </button>
                <button
                  type="button"
                  className="btn-batcave-secondary"
                  disabled={!canReadControlReport}
                  onClick={() =>
                    void handlePrint(() =>
                      printStage4ControlReport(chapterId, {
                        date_from: dateFrom,
                        date_to: dateTo,
                        status: ctrlStatus,
                        variant_id: ctrlVariantId || undefined,
                      }),
                    )
                  }
                >
                  Print Control HTML
                </button>
                {controlCursor && (
                  <button
                    type="button"
                    className="btn-batcave-secondary"
                    disabled={busy}
                    onClick={() => void handleRunControlReport(controlCursor)}
                  >
                    Next Control Page
                  </button>
                )}
              </div>

              {controlReport && (
                <div className="s2-panel form-stack">
                  <div className="s2-muted-sm">
                    ADJs: {(controlReport.adjs ?? []).length} · GOV-06 Approvals:{' '}
                    {(controlReport.gov06_approvals ?? []).length} · Physical Booth Counts:{' '}
                    {(controlReport.physical_counts ?? []).length} · IPC Counts:{' '}
                    {(controlReport.ipc_count_history ?? []).length} · Supplier Follow-ups:{' '}
                    {(controlReport.supplier_followups ?? []).length}
                  </div>
                  {(controlReport.gov06_approvals ?? []).length > 0 && (
                    <div className="s2-table-wrap">
                      <table className="s2-table">
                        <thead>
                          <tr>
                            <th>ADJ ID</th>
                            <th>GOV-06 Slot</th>
                            <th>Actor</th>
                            <th>Material Ver</th>
                            <th>Approved At (Manila)</th>
                          </tr>
                        </thead>
                        <tbody>
                          {(controlReport.gov06_approvals ?? []).map((g, i) => (
                            <tr key={`${g.adj_id}-${g.slot}-${i}`}>
                              <td className="s2-mono-pill">{g.adj_id.slice(0, 8)}…</td>
                              <td>{g.slot}</td>
                              <td className="s2-mono-pill">{g.actor_id.slice(0, 8)}…</td>
                              <td>v{g.material_version}</td>
                              <td>{formatManilaTime(g.approved_at)}</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </div>
              )}
            </div>
          )}

          {printHtmlPreview && (
            <div className="s2-panel">
              <div className="p03-card-header-row">
                <h4 className="s2-panel-title">Printable Report Preview</h4>
                <button
                  type="button"
                  className="btn-batcave-secondary p02-compact-btn"
                  onClick={() => setPrintHtmlPreview(null)}
                >
                  Close
                </button>
              </div>
              <iframe
                title="Report printable preview"
                sandbox=""
                srcDoc={printHtmlPreview}
                className="s2-print-frame"
              />
            </div>
          )}
        </section>
      </div>
    </main>
  );
}
