import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { actionBlockReason, isActionPermitted } from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import { formatManilaTime } from '../api/client.ts';
import { currentManilaIsoDate, openSandboxedPrintableHtml } from '../api/stage2Client.ts';
import type {
  ControlReportStatus,
  OfficerAlert,
  OfficerAlertSeverity,
  OfficerAlertType,
} from '../api/stage2Types.ts';
import type { PaymentAccountCandidate, PaymentChannel, SalesOrderStatus } from '../api/stage3Types.ts';
import {
  listAllBoothCandidates,
  listAllBooths,
  listAllStage4Officers,
  listStage4OfficerAlerts,
  listStage4PaymentAccountCandidates,
  printBoothsReport,
  printStage4ControlReport,
  printStage4FinanceReport,
  readBoothsReport,
  readStage4ControlReport,
  readStage4FinanceReport,
  sumPhpAmounts,
  validateStage4ReportDateRange,
} from '../api/stage4Client.ts';
import type { Stage4FinanceReport } from '../api/stage4Client.ts';
import type {
  BoothCandidate,
  BoothsReport,
  ControlReportStage4Response,
  OfficerCandidate,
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
  onResyncRealtime?: () => void;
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
  onResyncRealtime,
  chapterAccess,
  onNavigateTab,
  onBackToDashboard,
}: Stage4AlertsReportsWorkspaceProps) {
  const candidates = useStage2Candidates(chapterId, refreshSignal, chapterAccess);
  const canReadAlerts = isActionPermitted(chapterAccess, 'alerts.read');
  const canReadBoothsReport = isActionPermitted(chapterAccess, 'reports.booths.read');
  const canReadFinanceReport = isActionPermitted(chapterAccess, 'reports.finance.read');
  const canReadControlReport = isActionPermitted(chapterAccess, 'reports.control.read');
  const canReadBooths = isActionPermitted(chapterAccess, 'booths.read');
  const canReadPaymentAccounts = isActionPermitted(chapterAccess, 'payment_accounts.read');

  const [subTab, setSubTab] = useState<'alerts' | 'booths' | 'finance' | 'control'>('alerts');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);

  // Picker candidates
  const [boothCandidates, setBoothCandidates] = useState<BoothCandidate[]>([]);
  const [paymentAccounts, setPaymentAccounts] = useState<PaymentAccountCandidate[]>([]);
  const [officers, setOfficers] = useState<OfficerCandidate[]>([]);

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
  const [finChannelFilter, setFinChannelFilter] = useState<'all' | PaymentChannel>('all');
  const [finPaymentAccountId, setFinPaymentAccountId] = useState('');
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

  useEffect(() => {
    if (!chapterId) {
      return;
    }
    let active = true;
    void (async () => {
      const [bRes, acctRes, offRes] = await Promise.allSettled([
        canReadBooths
          ? listAllBoothCandidates(chapterId).catch(() =>
              listAllBooths(chapterId).then((rows) =>
                rows.map((r) => ({
                  id: r.id,
                  event_id: r.setup.event_id,
                  name: r.setup.name,
                  reference: r.reference,
                  status: r.status,
                  version: r.version,
                  eligible_for: [],
                })),
              ),
            )
          : Promise.resolve([] as BoothCandidate[]),
        canReadPaymentAccounts
          ? listStage4PaymentAccountCandidates(chapterId, finChannelFilter).catch(
              () => [] as PaymentAccountCandidate[],
            )
          : Promise.resolve([] as PaymentAccountCandidate[]),
        listAllStage4Officers(chapterId).catch(() => [] as OfficerCandidate[]),
      ]);
      if (!active) {
        return;
      }
      if (bRes.status === 'fulfilled') setBoothCandidates(bRes.value);
      if (acctRes.status === 'fulfilled') setPaymentAccounts(acctRes.value);
      if (offRes.status === 'fulfilled') setOfficers(offRes.value);
    })();
    return () => {
      active = false;
    };
  }, [canReadBooths, canReadPaymentAccounts, chapterId, finChannelFilter, refreshSignal, domainSignal]);

  const boothOptions = useMemo(
    () =>
      boothCandidates.map((b) => ({
        id: b.id,
        primaryLabel: `${b.name} (${b.reference ?? 'Draft'})`,
        secondaryLabel: `${b.status} · v${b.version}`,
        badge: b.status,
        badgeTone: 'neutral' as const,
        searchText: `${b.name} ${b.reference ?? ''} ${b.status}`,
        meta: b,
      })),
    [boothCandidates],
  );

  const paymentAccountOptions = useMemo(
    () =>
      paymentAccounts.map((acc) => ({
        id: acc.payment_account_id,
        primaryLabel: `${acc.account_code} — ${acc.label}`,
        secondaryLabel: `${acc.channel.toUpperCase()} · ${acc.treasury_or_account_holder}`,
        badge: acc.channel,
        badgeTone: 'ready' as const,
        searchText: `${acc.account_code} ${acc.label} ${acc.channel} ${acc.treasury_or_account_holder}`,
        meta: acc,
      })),
    [paymentAccounts],
  );

  const describeActor = useCallback(
    (actorId: string | null | undefined) => {
      if (!actorId) return '—';
      const found = officers.find((o) => o.user_id === actorId);
      return found ? found.display_name : 'Authorized Officer';
    },
    [officers],
  );

  const describeBooth = useCallback(
    (boothId: string | null | undefined) => {
      if (!boothId) return '—';
      const found = boothCandidates.find((b) => b.id === boothId);
      return found ? `${found.name} (${found.reference ?? 'Booth'})` : 'Chapter Booth';
    },
    [boothCandidates],
  );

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
        const rows = Array.isArray(res.data) ? res.data : [];
        setAlerts((prev) => (cursor ? [...prev, ...rows] : rows));
        setMatchedDuties(Array.isArray(res.caller_matched_duties) ? res.caller_matched_duties : []);
        setObservedAt(res.observed_at ?? null);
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
          channel: finChannelFilter,
          payment_account_id: finPaymentAccountId || undefined,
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
    finChannelFilter,
    finPaymentAccountId,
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
        channel: finChannelFilter,
        payment_account_id: finPaymentAccountId || undefined,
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

  function alertTargetTab(alert: OfficerAlert): WorkspaceTab {
    switch (alert.record_kind) {
      case 'booth':
        if (alert.alert_type === 'booth_pending_approval') {
          return 'booth_setup_checkout';
        }
        if (alert.alert_type === 'booth_manual_or_reconciliation_pending') {
          return 'booth_pos_manual';
        }
        return 'booth_closeout_adj';
      case 'adj':
      case 'financial_resolution':
      case 'supplier_followup':
      case 'financial_resolution_obligation':
        return 'booth_closeout_adj';
      case 'sales_order':
        return 'sales_buyers_orders';
      case 'sales_order_line':
      case 'payment':
        return 'sales_finance_clocks';
      default:
        return 'stage2_alerts_reports';
    }
  }

  function jumpFromAlert(alert: OfficerAlert) {
    if (canEnterWorkflowTab(chapterAccess, alertTargetTab(alert), chapterId) !== 'allowed') {
      return;
    }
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

        <Stage4RealtimeStatusBanner realtimeStatus={realtimeStatus} onResync={onResyncRealtime} />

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
                    Derived dynamically (no dismissal API). Matched duties: {(matchedDuties ?? []).join(', ') || 'None'} ·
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
                    <select
                      className="form-control"
                      value={dutyFilter}
                      onChange={(e) => setDutyFilter((e.target.value || '') as Stage4Duty | '')}
                    >
                      <option value="">All duties</option>
                      <option value="FINANCE">FINANCE</option>
                      <option value="CHAPTER_HEAD">CHAPTER_HEAD</option>
                      <option value="INDEPENDENT_REVIEWER">INDEPENDENT_REVIEWER</option>
                      <option value="INVENTORY">INVENTORY</option>
                      <option value="PURCHASING">PURCHASING</option>
                      <option value="DISPATCH">DISPATCH</option>
                      <option value="BOOTH_CUSTODIAN">BOOTH_CUSTODIAN</option>
                      <option value="BOOTH_CASHIER">BOOTH_CASHIER</option>
                      <option value="SALES_INTAKE">SALES_INTAKE</option>
                      <option value="FINANCE_RECEIPT">FINANCE_RECEIPT</option>
                      <option value="RELEASE">RELEASE</option>
                    </select>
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
                        {canEnterWorkflowTab(chapterAccess, alertTargetTab(al), chapterId) === 'allowed' && (
                          <button
                            type="button"
                            className="btn-batcave-primary p02-compact-btn"
                            onClick={() => jumpFromAlert(al)}
                          >
                            Open Record →
                          </button>
                        )}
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
              <SearchableRecordPicker
                id="stage4-booths-report-booth"
                label="Booth Filter (optional)"
                options={boothOptions}
                valueId={boothFilterId}
                onSelect={(opt) => setBoothFilterId(opt?.id ?? '')}
                placeholder="All booths or search by name / reference"
              />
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
                  title={actionBlockReason(chapterAccess, 'reports.booths.read') ?? undefined}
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
                        <strong>{describeBooth(row.booth_id)}</strong>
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
              <div className="p03-two-col">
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
                <label className="form-group">
                  <span className="form-label">Payment Channel Filter</span>
                  <select
                    className="form-control"
                    value={finChannelFilter}
                    onChange={(e) => {
                      setFinChannelFilter(e.target.value as 'all' | PaymentChannel);
                      setFinPaymentAccountId('');
                    }}
                  >
                    <option value="all">All channels</option>
                    <option value="cash">Cash</option>
                    <option value="gcash">GCash</option>
                  </select>
                </label>
              </div>
              <SearchableRecordPicker
                id="stage4-finance-payment-account"
                label="Payment Account Filter (optional)"
                options={paymentAccountOptions}
                valueId={finPaymentAccountId}
                onSelect={(opt) => setFinPaymentAccountId(opt?.id ?? '')}
                placeholder="Filter verified collections by chapter account..."
              />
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
                  title={actionBlockReason(chapterAccess, 'reports.finance.read') ?? undefined}
                  onClick={() =>
                    void handlePrint(() =>
                      printStage4FinanceReport(chapterId, {
                        date_from: dateFrom,
                        date_to: dateTo,
                        status: soStatusFilter || undefined,
                        channel: finChannelFilter,
                        payment_account_id: finPaymentAccountId || undefined,
                      }),
                    )
                  }
                >
                  Print Finance HTML
                </button>
              </div>
              {financeReport && (
                <div className="form-stack">
                  <div className="s3-metric-strip">
                    <div className="s2-panel">
                      <span className="form-label">Booth Gross Sales</span>
                      <strong className="s2-mono-pill">
                        ₱{financeReport.booth_sales_totals?.gross_sales_php ?? '0.00'}
                      </strong>
                    </div>
                    <div className="s2-panel">
                      <span className="form-label">Approved Pending Refund Exec</span>
                      <strong className="s2-mono-pill">
                        ₱
                        {sumPhpAmounts(
                          (financeReport.financial_resolutions ?? [])
                            .filter(
                              (r) =>
                                r.resolution_mode === 'refund_disbursement' &&
                                r.status === 'approved_pending_execution',
                            )
                            .map((r) => r.amount_php),
                        )}
                      </strong>
                    </div>
                    <div className="s2-panel">
                      <span className="form-label">Executed Booth Refunds</span>
                      <strong className="s2-mono-pill">
                        ₱{financeReport.booth_executed_refunds_php ?? '0.00'}
                      </strong>
                    </div>
                    <div className="s2-panel">
                      <span className="form-label">Verified Booth Cash Remittances</span>
                      <strong className="s2-mono-pill">
                        ₱{financeReport.booth_verified_cash_remittances_php ?? '0.00'}
                      </strong>
                    </div>
                    <div className="s2-panel">
                      <span className="form-label">Verified Booth GCash Remittances</span>
                      <strong className="s2-mono-pill">
                        ₱{financeReport.booth_verified_gcash_remittances_php ?? '0.00'}
                      </strong>
                    </div>
                  </div>

                  <div className="s2-panel form-stack">
                    <h4 className="s2-panel-title">
                      Financial Resolutions ({(financeReport.financial_resolutions ?? []).length})
                    </h4>
                    {(financeReport.financial_resolutions ?? []).length === 0 ? (
                      <p className="p03-muted-copy">No financial resolutions in selected range.</p>
                    ) : (
                      <div className="s2-table-wrap">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>Mode</th>
                              <th>Status</th>
                              <th>Amount</th>
                              <th>Source / Booth</th>
                              <th>Approved At (Manila)</th>
                              <th>Executed At (Manila)</th>
                              <th>Settlement &amp; Coverage</th>
                            </tr>
                          </thead>
                          <tbody>
                            {(financeReport.financial_resolutions ?? []).map((res) => (
                              <tr key={res.id}>
                                <td>{res.resolution_mode}</td>
                                <td>
                                  <span
                                    className={`s2-badge ${
                                      res.status === 'executed'
                                        ? 'is-ready'
                                        : res.status === 'approved_pending_execution'
                                          ? 'is-warning'
                                          : 'is-neutral'
                                    }`}
                                  >
                                    {res.status}
                                  </span>
                                </td>
                                <td className="s2-mono-pill">₱{res.amount_php}</td>
                                <td>
                                  {res.source_kind}
                                  {res.booth_id ? ` · ${describeBooth(res.booth_id)}` : ''}
                                </td>
                                <td>{formatManilaTime(res.approved_at)}</td>
                                <td>{formatManilaTime(res.executed_at)}</td>
                                <td>
                                  {res.refund
                                    ? `${res.refund.refund_reference} (${res.refund.material.disbursement_source}/${res.refund.material.disbursement_channel})${
                                        res.refund_coverage_adjustment
                                          ? ` · Adjusted ₱${res.refund_coverage_adjustment.adjusted_amount_php} (Rem credit ₱${res.refund_coverage_adjustment.remaining_unconsumed_credit_php})`
                                          : ''
                                      }`
                                    : res.payment
                                      ? `Unequal Exchange OR ${res.payment.official_receipt_reference}`
                                      : res.credit
                                        ? `Credit reapplied to SO`
                                        : 'Pending execution'}
                                </td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}
                  </div>

                  <div className="s2-panel form-stack">
                    <h4 className="s2-panel-title">
                      Financial Resolution Obligations ({(financeReport.financial_obligations ?? []).length})
                    </h4>
                    {(financeReport.financial_obligations ?? []).length === 0 ? (
                      <p className="p03-muted-copy">No retained Stage 3 obligations in selected range.</p>
                    ) : (
                      <div className="s2-table-wrap">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>Obligation</th>
                              <th>Status</th>
                              <th>Blocks SO Closure</th>
                              <th>Financial Resolution</th>
                              <th>Supplier Follow-ups</th>
                            </tr>
                          </thead>
                          <tbody>
                            {(financeReport.financial_obligations ?? []).map((ob) => (
                              <tr key={ob.obligation_id}>
                                <td>Stage 3 SO Obligation</td>
                                <td>
                                  <span
                                    className={`s2-badge ${ob.status === 'resolved' ? 'is-ready' : 'is-warning'}`}
                                  >
                                    {ob.status}
                                  </span>
                                </td>
                                <td>{ob.blocks_so_closure ? 'Yes (Blocked)' : 'Cleared'}</td>
                                <td>{ob.financial_resolution_id ? 'Linked' : 'None yet'}</td>
                                <td>{(ob.supplier_followup_ids ?? []).length} linked</td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}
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
                  title={actionBlockReason(chapterAccess, 'reports.control.read') ?? undefined}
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
                <div className="form-stack">
                  <div className="s2-panel form-stack">
                    <div className="s2-muted-sm">
                      ADJs: {(controlReport.adjs ?? []).length} · GOV-06 Approvals:{' '}
                      {(controlReport.gov06_approvals ?? []).length} · Physical Booth Counts:{' '}
                      {(controlReport.physical_counts ?? []).length} · IPC Counts:{' '}
                      {(controlReport.ipc_count_history ?? []).length} · Supplier Follow-ups:{' '}
                      {(controlReport.supplier_followups ?? []).length}
                    </div>
                  </div>

                  <div className="s2-panel form-stack">
                    <h4 className="s2-panel-title">ADJ Register ({(controlReport.adjs ?? []).length})</h4>
                    {(controlReport.adjs ?? []).length === 0 ? (
                      <p className="p03-muted-copy">No ADJ records in selected range.</p>
                    ) : (
                      <div className="s2-table-wrap">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>Ref / Kind</th>
                              <th>Status</th>
                              <th>Preparer</th>
                              <th>GOV-06 Remaining</th>
                              <th>Quarantine Disp</th>
                              <th>Updated (Manila)</th>
                              <th>Reason</th>
                            </tr>
                          </thead>
                          <tbody>
                            {(controlReport.adjs ?? []).map((a) => (
                              <tr key={a.id}>
                                <td>
                                  <strong>{a.reference_number ?? 'Draft'}</strong> · {a.adj_kind}
                                </td>
                                <td>
                                  <span className="s2-badge is-neutral">{a.status}</span>
                                </td>
                                <td>{a.prepared_by?.display_name ?? '—'}</td>
                                <td>{(a.approval_route?.remaining_slots ?? []).join(', ') || 'Complete'}</td>
                                <td>{(a.quarantine_dispositions ?? []).length}</td>
                                <td>{formatManilaTime(a.updated_at)}</td>
                                <td>{a.reason}</td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}
                  </div>

                  {(controlReport.gov06_approvals ?? []).length > 0 && (
                    <div className="s2-panel form-stack">
                      <h4 className="s2-panel-title">
                        GOV-06 Approvals ({(controlReport.gov06_approvals ?? []).length})
                      </h4>
                      <div className="s2-table-wrap">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>ADJ</th>
                              <th>GOV-06 Slot</th>
                              <th>Actor</th>
                              <th>Material Ver</th>
                              <th>Approved At (Manila)</th>
                            </tr>
                          </thead>
                          <tbody>
                            {(controlReport.gov06_approvals ?? []).map((g, i) => {
                              const matchedAdj = (controlReport.adjs ?? []).find((a) => a.id === g.adj_id);
                              return (
                                <tr key={`${g.adj_id}-${g.slot}-${i}`}>
                                  <td>{matchedAdj?.reference_number ?? `${g.adj_id.slice(0, 8)}…`}</td>
                                  <td>{g.slot}</td>
                                  <td>{describeActor(g.actor_id)}</td>
                                  <td>v{g.material_version}</td>
                                  <td>{formatManilaTime(g.approved_at)}</td>
                                </tr>
                              );
                            })}
                          </tbody>
                        </table>
                      </div>
                    </div>
                  )}

                  <div className="s2-panel form-stack">
                    <h4 className="s2-panel-title">
                      Physical Booth Counts ({(controlReport.physical_counts ?? []).length})
                    </h4>
                    {(controlReport.physical_counts ?? []).length === 0 ? (
                      <p className="p03-muted-copy">No booth physical counts in selected range.</p>
                    ) : (
                      <div className="s2-table-wrap">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>Booth</th>
                              <th>Counted At (Manila)</th>
                              <th>Counter</th>
                              <th>Variant</th>
                              <th>Expected</th>
                              <th>Usable</th>
                              <th>Damaged</th>
                              <th>Unexplained</th>
                            </tr>
                          </thead>
                          <tbody>
                            {(controlReport.physical_counts ?? []).flatMap((pc) =>
                              (pc.lines ?? []).map((line, lIdx) => (
                                <tr key={`${pc.id}-${line.variant_id}-${lIdx}`}>
                                  <td>{describeBooth(pc.booth_id)}</td>
                                  <td>{formatManilaTime(pc.counted_at)}</td>
                                  <td>{describeActor(pc.recorded_by)}</td>
                                  <td>{candidates.describeVariant(line.variant_id)}</td>
                                  <td>{line.expected_quantity}</td>
                                  <td>{line.usable_quantity}</td>
                                  <td>{line.damaged_quantity}</td>
                                  <td>{line.unexplained_quantity}</td>
                                </tr>
                              )),
                            )}
                          </tbody>
                        </table>
                      </div>
                    )}
                  </div>

                  <div className="s2-panel form-stack">
                    <h4 className="s2-panel-title">
                      Opening IPC Count History ({(controlReport.ipc_count_history ?? []).length})
                    </h4>
                    {(controlReport.ipc_count_history ?? []).length === 0 ? (
                      <p className="p03-muted-copy">No IPC count history records in selected range.</p>
                    ) : (
                      <div className="s2-table-wrap">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>IPC Ref</th>
                              <th>State</th>
                              <th>Revision / Mat</th>
                              <th>Count Submissions</th>
                              <th>Counted Lines</th>
                            </tr>
                          </thead>
                          <tbody>
                            {(controlReport.ipc_count_history ?? []).map((ipc) => (
                              <tr key={ipc.id}>
                                <td>
                                  <strong>{ipc.reference ?? 'Draft IPC'}</strong>
                                </td>
                                <td>
                                  <span className="s2-badge is-neutral">{ipc.state}</span>
                                </td>
                                <td>
                                  rev {ipc.revision} / m{ipc.material_version}
                                </td>
                                <td>
                                  {(ipc.counts ?? []).filter((c) => c.completed).length} of {(ipc.counts ?? []).length} signed
                                </td>
                                <td>
                                  {(ipc.lines ?? []).map((l) => `${l.historical_variant_label} (${l.unit})`).join(', ')}
                                </td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}
                  </div>

                  <div className="s2-panel form-stack">
                    <h4 className="s2-panel-title">
                      Supplier Follow-ups ({(controlReport.supplier_followups ?? []).length})
                    </h4>
                    {(controlReport.supplier_followups ?? []).length === 0 ? (
                      <p className="p03-muted-copy">No supplier follow-ups in selected range.</p>
                    ) : (
                      <div className="s2-table-wrap">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>Kind</th>
                              <th>Status</th>
                              <th>Preparer</th>
                              <th>Last Contact</th>
                              <th>Disposition</th>
                              <th>Updated (Manila)</th>
                            </tr>
                          </thead>
                          <tbody>
                            {(controlReport.supplier_followups ?? []).map((sf) => (
                              <tr key={sf.id}>
                                <td>{sf.kind}</td>
                                <td>
                                  <span
                                    className={`s2-badge ${sf.status === 'resolved' ? 'is-ready' : 'is-warning'}`}
                                  >
                                    {sf.status}
                                  </span>
                                </td>
                                <td>{describeActor(sf.prepared_by)}</td>
                                <td>{sf.last_contact ?? '—'}</td>
                                <td>{sf.resolution?.material.disposition ?? 'Open'}</td>
                                <td>{formatManilaTime(sf.updated_at)}</td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      </div>
                    )}
                  </div>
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
