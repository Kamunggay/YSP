import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { actionBlockReason, formatDutyName, isActionPermitted } from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import { filterPermittedTabs, resolveActivePermittedTab } from '../routing/tabAccess.ts';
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
import { OperationBanner } from '../components/OperationBanner.tsx';
import { WorkspaceHeaderCard } from '../components/WorkspaceHeaderCard.tsx';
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

  const permittedSubTabs = useMemo(
    () =>
      filterPermittedTabs(
        [
          { id: 'alerts' as const, label: 'Alerts', requiredActions: ['alerts.read'] },
          { id: 'booths' as const, label: 'Booths Report', requiredActions: ['reports.booths.read'] },
          { id: 'finance' as const, label: 'Finance Report', requiredActions: ['reports.finance.read'] },
          { id: 'control' as const, label: 'Control Report', requiredActions: ['reports.control.read'] },
        ],
        chapterAccess,
        chapterId,
      ),
    [chapterAccess, chapterId],
  );

  useEffect(() => {
    const resolved = resolveActivePermittedTab(subTab, permittedSubTabs);
    if (resolved && resolved !== subTab) {
      setSubTab(resolved);
    }
  }, [permittedSubTabs, subTab]);
  const [searchQuery, setSearchQuery] = useState('');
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

  const filteredAlerts = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) {
      return alerts;
    }
    return alerts.filter((al) =>
      `${al.alert_type} ${al.summary} ${al.responsible_duty} ${al.record_reference ?? ''}`
        .toLowerCase()
        .includes(q),
    );
  }, [alerts, searchQuery]);

  return (
    <main className="p03-workspace-shell" data-testid="stage4-alerts-reports-workspace">
      <div className="p03-workspace-inner">
        <WorkspaceHeaderCard
          headingId="stage4-alerts-reports-heading"
          title="Operational Alerts & Reports"
          searchId="stage4-alerts-top-search"
          searchValue={searchQuery}
          onSearchChange={setSearchQuery}
          searchPlaceholder="Filter alerts by summary, type, role, or reference..."
          onRefresh={() => {
            void loadAlerts();
            void refreshMountedReports();
          }}
          refreshDisabled={busy}
          tabs={filterPermittedTabs<'alerts' | 'booths' | 'finance' | 'control'>(
            [
              { id: 'alerts', label: `Alerts (${filteredAlerts.length})`, requiredActions: ['alerts.read'] },
              { id: 'booths', label: 'Booths Report', requiredActions: ['reports.booths.read'] },
              { id: 'finance', label: 'Finance Report', requiredActions: ['reports.finance.read'] },
              { id: 'control', label: 'Control Report', requiredActions: ['reports.control.read'] },
            ],
            chapterAccess,
            chapterId,
          )}
          activeTab={subTab}
          onSelectTab={setSubTab}
          tabsAriaLabel="Alerts and reports views"
          onBack={onBackToDashboard}
        />

        <OperationBanner error={error} />

        <Stage4RealtimeStatusBanner realtimeStatus={realtimeStatus} onResync={onResyncRealtime} />

        <section className="p03-card surface-card form-stack">
          {subTab === 'alerts' && (
            <div className="form-stack">
              <div className="p03-card-header-row">
                <div>
                  <h2 className="p03-section-title">Actionable Officer Alerts</h2>
                  <p className="form-card-subtitle">
                    Updated automatically as records progress. Your roles:{' '}
                    {(matchedDuties ?? []).map(formatDutyName).join(', ') || 'None'} ·
                    Last checked: {observedAt ? formatManilaTime(observedAt) : '—'}
                  </p>
                </div>
              </div>

              <div className="p03-two-col">
                <label className="form-group">
                  <span className="form-label">Alert Type</span>
                  <select
                    className="form-control"
                    value={alertTypeFilter}
                    onChange={(e) => setAlertTypeFilter((e.target.value || '') as OfficerAlertType | '')}
                  >
                    <option value="">All alert types</option>
                    <option value="booth_pending_approval">Booth Pending Approval</option>
                    <option value="booth_manual_or_reconciliation_pending">Paper Receipt Reconciliation Pending</option>
                    <option value="booth_open_variance_or_damage">Booth Stock Variance or Damage</option>
                    <option value="booth_remittance_discrepancy">Booth Remittance Discrepancy</option>
                    <option value="adj_pending_inspection_or_recount">Adjustment Pending Inspection or Recount</option>
                    <option value="adj_pending_approval">Adjustment Pending Approval</option>
                    <option value="adj_variance_pending_second_approval">Variance Pending Second Approval</option>
                    <option value="refund_approved_pending_execution">Approved Refund Pending Payout</option>
                    <option value="supplier_followup_pending">Supplier Follow-up Pending</option>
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
                      <option value="critical">Critical</option>
                      <option value="warning">Warning</option>
                      <option value="info">Info</option>
                    </select>
                  </label>
                  <label className="form-group">
                    <span className="form-label">Responsible Role</span>
                    <select
                      className="form-control"
                      value={dutyFilter}
                      onChange={(e) => setDutyFilter((e.target.value || '') as Stage4Duty | '')}
                    >
                      <option value="">All roles</option>
                      <option value="FINANCE">Finance</option>
                      <option value="CHAPTER_HEAD">Chapter Head</option>
                      <option value="INDEPENDENT_REVIEWER">Independent Reviewer</option>
                      <option value="INVENTORY">Inventory</option>
                      <option value="PURCHASING">Purchasing</option>
                      <option value="DISPATCH">Dispatch</option>
                      <option value="BOOTH_CUSTODIAN">Booth Custodian</option>
                      <option value="BOOTH_CASHIER">Booth Cashier</option>
                      <option value="SALES_INTAKE">Sales Intake</option>
                      <option value="FINANCE_RECEIPT">Finance Receipts</option>
                      <option value="RELEASE">Release</option>
                    </select>
                  </label>
                </div>
              </div>

              {filteredAlerts.length === 0 ? (
                <p className="p03-muted-copy">No open officer alerts match your current filters.</p>
              ) : (
                <div className="p03-history-list">
                  {filteredAlerts.map((al) => (
                    <article key={al.alert_key} className="p03-history-card">
                      <div className="p03-history-head">
                        <div className="p03-history-title-group">
                          <span className={`s2-badge ${al.severity === 'critical' ? 'is-danger' : 'is-warning'}`}>
                            {al.severity}
                          </span>
                          <strong>{al.alert_type}</strong>
                          <span className="p03-version-pill">{formatDutyName(al.responsible_duty)}</span>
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
                  Load Booths Report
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
                  Print Booths Report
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
                      {row.checkouts.length > 0 && (
                        <div className="s2-table-wrap">
                          <table className="s2-table">
                            <caption>Posted Stock Checkouts</caption>
                            <thead><tr><th>Posted At</th><th>Variant</th><th>Quantity</th></tr></thead>
                            <tbody>
                              {row.checkouts.flatMap((checkout) => checkout.lines.map((line, index) => (
                                <tr key={`${checkout.id}-${index}`}>
                                  <td>{formatManilaTime(checkout.posted_at)}</td>
                                  <td>{candidates.describeVariant(line.variant_id)}</td>
                                  <td>{line.actual_quantity} {boothsReport.stock_units.find((stock) => stock.variant_id === line.variant_id)?.unit}</td>
                                </tr>
                              )))}
                            </tbody>
                          </table>
                        </div>
                      )}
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
                  <span className="form-label">Sales Order Status (optional)</span>
                  <select
                    className="form-control"
                    value={soStatusFilter}
                    onChange={(e) => setSoStatusFilter((e.target.value || '') as SalesOrderStatus | '')}
                  >
                    <option value="">All order statuses</option>
                    <option value="approved">Approved</option>
                    <option value="partially_fulfilled">Partially Fulfilled</option>
                    <option value="fulfilled">Fulfilled</option>
                    <option value="canceled">Canceled</option>
                    <option value="closed">Closed</option>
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
                  Load Finance Report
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
                  Print Finance Report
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
                      <span className="form-label">Approved Refunds Pending Payout</span>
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
                                      ? `Unequal Exchange Receipt ${res.payment.official_receipt_reference}`
                                      : res.credit
                                        ? 'Credit reapplied to sales order'
                                        : 'Pending payout'}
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
                      <p className="p03-muted-copy">No open customer order obligations in selected range.</p>
                    ) : (
                      <div className="s2-table-wrap">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>Obligation</th>
                              <th>Status</th>
                              <th>Blocks Order Closure</th>
                              <th>Financial Resolution</th>
                              <th>Supplier Follow-ups</th>
                            </tr>
                          </thead>
                          <tbody>
                            {(financeReport.financial_obligations ?? []).map((ob) => (
                              <tr key={ob.obligation_id}>
                                <td>Customer Order Obligation</td>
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
                    <option value="all">All records</option>
                    <option value="uninterpreted_restriction">Uninterpreted Restriction</option>
                    <option value="bounded_restriction">Bounded Restriction</option>
                    <option value="overdue_exception">Overdue Exception</option>
                    <option value="discrepancy_open">Open Discrepancy</option>
                    <option value="hold_open">Open Hold</option>
                    <option value="resolved">Resolved</option>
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
                  Load Control Report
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
                  Print Control Report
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
                      Adjustments: {(controlReport.adjs ?? []).length} · Independent Approvals:{' '}
                      {(controlReport.gov06_approvals ?? []).length} · Physical Booth Counts:{' '}
                      {(controlReport.physical_counts ?? []).length} · Opening Stock Counts:{' '}
                      {(controlReport.ipc_count_history ?? []).length} · Supplier Follow-ups:{' '}
                      {(controlReport.supplier_followups ?? []).length}
                    </div>
                  </div>

                  <div className="s2-panel form-stack">
                    <h4 className="s2-panel-title">Adjustments Register ({(controlReport.adjs ?? []).length})</h4>
                    {(controlReport.adjs ?? []).length === 0 ? (
                      <p className="p03-muted-copy">No adjustment records in selected range.</p>
                    ) : (
                      <div className="s2-table-wrap">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>Ref / Kind</th>
                              <th>Status</th>
                              <th>Preparer</th>
                              <th>Remaining Approvals</th>
                              <th>Quarantine Updates</th>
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
                        Independent Approvals ({(controlReport.gov06_approvals ?? []).length})
                      </h4>
                      <div className="s2-table-wrap">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>Adjustment</th>
                              <th>Approval Role</th>
                              <th>Reviewer</th>
                              <th>Revision</th>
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
                                  <td>Rev. {g.material_version}</td>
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
                      Opening Inventory Count History ({(controlReport.ipc_count_history ?? []).length})
                    </h4>
                    {(controlReport.ipc_count_history ?? []).length === 0 ? (
                      <p className="p03-muted-copy">No opening inventory count records in selected range.</p>
                    ) : (
                      <div className="s2-table-wrap">
                        <table className="s2-table">
                          <thead>
                            <tr>
                              <th>Count Reference</th>
                              <th>Status</th>
                              <th>Revision</th>
                              <th>Count Submissions</th>
                              <th>Counted Lines</th>
                            </tr>
                          </thead>
                          <tbody>
                            {(controlReport.ipc_count_history ?? []).map((ipc) => (
                              <tr key={ipc.id}>
                                <td>
                                  <strong>{ipc.reference ?? 'Draft Count'}</strong>
                                </td>
                                <td>
                                  <span className="s2-badge is-neutral">{ipc.state}</span>
                                </td>
                                <td>Rev. {ipc.revision}</td>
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
