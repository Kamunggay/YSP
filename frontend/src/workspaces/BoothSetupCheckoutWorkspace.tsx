import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { actionBlockReason, eitherActionBlockReason, isActionPermitted } from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import { apiGet, formatManilaTime, newActionKey } from '../api/client.ts';
import {
  localDateTimeToUtcInstant,
  nowUtcInstant,
  openSandboxedPrintableHtml,
  utcInstantToLocalDateTimeInput,
} from '../api/stage2Client.ts';
import type { Stage2EvidenceByteBinding } from '../api/stage2Types.ts';
import {
  approveBoothFinancial,
  approveBoothOperational,
  cancelBooth,
  cancelBoothCheckout,
  createBooth,
  detectStage4DirtyMaterialConflict,
  extractStage4Conflict,
  listAllBooths,
  listAllStage4Events,
  listAllStage4InternalRfs,
  listAllStage4Officers,
  listBoothCheckouts,
  listBoothFloatMovements,
  listBoothHistory,
  listBoothRelatedRecords,
  matchBoothCheckoutAcknowledgment,
  postBoothCheckout,
  prepareBoothCheckout,
  printBooth,
  printBoothCheckout,
  readBooth,
  recordBoothFloatMovement,
  replaceBooth,
  returnBoothForRevision,
  reviseBooth,
  submitBooth,
} from '../api/stage4Client.ts';
import type {
  Booth,
  BoothCheckout,
  BoothEligibleFor,
  BoothEventPrice,
  BoothFloatDirection,
  BoothFloatMovement,
  BoothHistoryEntry,
  BoothOperationName,
  BoothRelatedRecord,
  BoothStatus,
  ChapterEventCandidate,
  IssueLineSelectionInput,
  OfficerCandidate,
  Stage4ConflictPayload,
  Stage4InternalRfRecord,
} from '../api/stage4Types.ts';
import type { ChapterAccessSnapshot, WorkspaceTab } from '../api/types.ts';
import { useStage2Candidates } from '../api/useStage2Candidates.ts';
import { NavFlowHeader } from '../components/NavFlowHeader.tsx';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { Stage2EvidenceUploader } from '../components/Stage2EvidenceUploader.tsx';
import { SearchableRecordPicker } from '../components/Stage2RecordPicker.tsx';
import {
  CustomerDrSignaturePad,
  DirtyMaterialConflictBar,
} from '../components/Stage3SharedComponents.tsx';
import {
  isStage4WriteHeld,
  Stage4ConflictAlert,
  Stage4OperationRecoveryPanel,
  Stage4RealtimeStatusBanner,
  stage4WriteHoldReason,
} from '../components/Stage4SharedComponents.tsx';
import type { RealtimeStatus } from '../realtime/reverbClient.ts';
import { memoryDraftStore } from '../state/memoryDraftStore.ts';

interface RfReservationRow {
  id: string;
  rf_id: string;
  rf_line_id: string;
  version: number;
  material_version: number;
  status: string;
  allocations: Array<{
    id?: string;
    stock_lot_id: string;
    basis_segment_id?: string;
    offset_quantity: string;
    quantity: string;
  }>;
}

interface StockLotVersionRow {
  id: string;
  material_version: number;
  stock_version?: number;
  version?: number;
}

interface BoothSetupCheckoutWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  evidenceSignal?: number;
  realtimeStatus?: RealtimeStatus;
  onResyncRealtime?: () => void;
  chapterAccess: ChapterAccessSnapshot | null;
  initialBoothId?: string | null;
  initialSection?: 'setup' | 'checkout' | 'float' | 'history';
  onNavigateTab?: (tab: WorkspaceTab, opts?: { boothId?: string; rfId?: string }) => void;
  onBackToDashboard: () => void;
}

export function BoothSetupCheckoutWorkspace({
  userId,
  chapterId,
  refreshSignal,
  domainSignal = 0,
  evidenceSignal = 0,
  realtimeStatus = 'connected',
  onResyncRealtime,
  chapterAccess,
  initialBoothId = null,
  initialSection = 'setup',
  onNavigateTab,
  onBackToDashboard,
}: BoothSetupCheckoutWorkspaceProps) {
  const candidates = useStage2Candidates(chapterId, refreshSignal, chapterAccess);
  const canReadBooths = isActionPermitted(chapterAccess, 'booths.read');
  const canManageBooth = isActionPermitted(chapterAccess, 'booths.manage');
  const canApproveOp = isActionPermitted(chapterAccess, 'booths.approve_operational');
  const canApproveFin = isActionPermitted(chapterAccess, 'booths.approve_financial');
  const canPrepareCheckout = isActionPermitted(chapterAccess, 'booth_checkouts.prepare');
  const canAckCheckout = isActionPermitted(chapterAccess, 'booth_checkouts.acknowledge');
  const canPostCheckout = isActionPermitted(chapterAccess, 'booth_checkouts.post');
  const canManageFloat = isActionPermitted(chapterAccess, 'booth_remittances.manage');
  const writeHeld = isStage4WriteHeld(realtimeStatus);
  const writeHoldReason = stage4WriteHoldReason(realtimeStatus);

  const [section, setSection] = useState<'setup' | 'checkout' | 'float' | 'history'>(initialSection);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [conflict, setConflict] = useState<Stage4ConflictPayload<unknown> | null>(null);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const [replayed, setReplayed] = useState(false);
  const [lastOpHint, setLastOpHint] = useState<{
    actionKey: string;
    operationName: BoothOperationName;
  } | null>(null);

  // Directory & filters
  const [searchText, setSearchText] = useState('');
  const [statusFilter, setStatusFilter] = useState<BoothStatus | ''>('');
  const [eligibleFilter, setEligibleFilter] = useState<BoothEligibleFor | ''>('');
  const [booths, setBooths] = useState<Booth[]>([]);
  const [selectedBoothId, setSelectedBoothId] = useState<string>(initialBoothId ?? '');
  const [selectedBooth, setSelectedBooth] = useState<Booth | null>(null);
  const [boothHistory, setBoothHistory] = useState<BoothHistoryEntry[]>([]);
  const [boothRelated, setBoothRelated] = useState<BoothRelatedRecord[]>([]);
  const [printPreviewHtml, setPrintPreviewHtml] = useState<string | null>(null);

  // Officers & chapter events for pickers
  const [officers, setOfficers] = useState<OfficerCandidate[]>([]);
  const [events, setEvents] = useState<ChapterEventCandidate[]>([]);

  // Booth Setup Editor
  const [editingBoothId, setEditingBoothId] = useState<string | null>(null);
  const [boothName, setBoothName] = useState('');
  const [boothEventId, setBoothEventId] = useState('');
  const [boothLocationId, setBoothLocationId] = useState('');
  const [custodianId, setCustodianId] = useState('');
  const [cashierId, setCashierId] = useState('');
  const [opensAtLocal, setOpensAtLocal] = useState(() => utcInstantToLocalDateTimeInput(nowUtcInstant()));
  const [closesAtLocal, setClosesAtLocal] = useState(() => utcInstantToLocalDateTimeInput(nowUtcInstant()));
  const [remittanceDueLocal, setRemittanceDueLocal] = useState(() =>
    utcInstantToLocalDateTimeInput(nowUtcInstant()),
  );
  const [authorizedFloatPhp, setAuthorizedFloatPhp] = useState('2000.00');
  const [prices, setPrices] = useState<BoothEventPrice[]>([
    { variant_id: '', price_php: '100.00', source: 'catalogue_price', approval_reference: null },
  ]);
  const [actionReason, setActionReason] = useState('');
  const [dirtyBaseMatVer, setDirtyBaseMatVer] = useState<number | null>(null);

  // Checkouts
  const [checkouts, setCheckouts] = useState<BoothCheckout[]>([]);
  const [selectedCheckoutId, setSelectedCheckoutId] = useState<string>('');
  const [boothRfs, setBoothRfs] = useState<Stage4InternalRfRecord[]>([]);
  const [selectedRfId, setSelectedRfId] = useState<string>('');
  const [rfReservations, setRfReservations] = useState<RfReservationRow[]>([]);
  const [lotVersions, setLotVersions] = useState<Map<string, StockLotVersionRow>>(new Map());
  const [ackMode, setAckMode] = useState<'canvas_signature' | 'signed_paper_scan'>('canvas_signature');
  const [ackBinding, setAckBinding] = useState<Stage2EvidenceByteBinding | null>(null);
  const [ackCancelReason, setAckCancelReason] = useState('');

  // Float movements
  const [floatMovements, setFloatMovements] = useState<BoothFloatMovement[]>([]);
  const [floatDirection, setFloatDirection] = useState<BoothFloatDirection>('issue');
  const [floatAmountPhp, setFloatAmountPhp] = useState('2000.00');
  const [floatAtLocal, setFloatAtLocal] = useState(() => utcInstantToLocalDateTimeInput(nowUtcInstant()));

  const loadGenRef = useRef(0);
  const detailGenRef = useRef(0);
  const formKey = `stage4_booth_setup::${editingBoothId ?? 'new'}`;

  const hydrateFormFromBooth = useCallback((b: Booth) => {
    setEditingBoothId(b.id);
    setBoothName(b.setup.name);
    setBoothEventId(b.setup.event_id);
    setBoothLocationId(b.setup.location_id);
    setCustodianId(b.setup.custodian_id);
    setCashierId(b.setup.cashier_id);
    setOpensAtLocal(utcInstantToLocalDateTimeInput(b.setup.opens_at));
    setClosesAtLocal(utcInstantToLocalDateTimeInput(b.setup.closes_at));
    setRemittanceDueLocal(utcInstantToLocalDateTimeInput(b.setup.remittance_due_at));
    setAuthorizedFloatPhp(b.setup.authorized_float_php);
    setPrices(
      b.setup.prices.length > 0
        ? b.setup.prices
        : [{ variant_id: '', price_php: '100.00', source: 'catalogue_price', approval_reference: null }],
    );
    setDirtyBaseMatVer(null);
  }, []);

  const loadDirectory = useCallback(async () => {
    if (!chapterId || !canReadBooths) {
      return;
    }
    const gen = ++loadGenRef.current;
    try {
      const [rows, officerRows, eventRows] = await Promise.all([
        listAllBooths(chapterId, {
          status: statusFilter || undefined,
          eligible_for: eligibleFilter || undefined,
          q: searchText.trim() || undefined,
        }),
        listAllStage4Officers(chapterId).catch(() => [] as OfficerCandidate[]),
        listAllStage4Events(chapterId).catch(() => [] as ChapterEventCandidate[]),
      ]);
      if (loadGenRef.current !== gen) {
        return;
      }
      setBooths(rows);
      setOfficers(officerRows);
      setEvents(eventRows);
    } catch (err) {
      if (loadGenRef.current === gen) {
        setError(err);
      }
    }
  }, [canReadBooths, chapterId, eligibleFilter, searchText, statusFilter]);

  const loadSelectedBoothDetail = useCallback(
    async (boothId: string) => {
      if (!chapterId || !boothId || !canReadBooths) {
        return;
      }
      const detailGen = ++detailGenRef.current;
      try {
        const [detail, coList, flList, histList, relList] = await Promise.all([
          readBooth(chapterId, boothId),
          isActionPermitted(chapterAccess, 'booth_checkouts.read')
            ? listBoothCheckouts(chapterId, boothId).then((r) => r.data).catch(() => [])
            : Promise.resolve([]),
          isActionPermitted(chapterAccess, 'booth_remittances.read')
            ? listBoothFloatMovements(chapterId, boothId).then((r) => r.data).catch(() => [])
            : Promise.resolve([]),
          listBoothHistory(chapterId, boothId).then((r) => r.data).catch(() => []),
          listBoothRelatedRecords(chapterId, boothId).then((r) => r.data).catch(() => []),
        ]);
        if (detailGenRef.current !== detailGen) {
          return;
        }
        setSelectedBooth(detail);
        setCheckouts(coList);
        if (coList.length > 0 && !coList.some((c) => c.id === selectedCheckoutId)) {
          setSelectedCheckoutId(coList[0].id);
        }
        setFloatMovements(flList);
        setBoothHistory(histList);
        setBoothRelated(relList);

        if (isActionPermitted(chapterAccess, 'rf.read')) {
          const rfRows = await listAllStage4InternalRfs(chapterId, {
            purpose: 'booth_checkout',
            booth_id: detail.id,
            event_id: detail.setup.event_id,
            status: 'approved',
          }).catch(() => [] as Stage4InternalRfRecord[]);
          if (detailGenRef.current !== detailGen) {
            return;
          }
          setBoothRfs(rfRows);
          if (rfRows.length > 0 && !rfRows.some((r) => r.id === selectedRfId)) {
            setSelectedRfId(rfRows[0].id);
          }
        }
      } catch (err) {
        if (detailGenRef.current === detailGen) {
          setError(err);
        }
      }
    },
    [canReadBooths, chapterAccess, chapterId, selectedCheckoutId, selectedRfId],
  );

  useEffect(() => {
    void (async () => {
      await loadDirectory();
    })();
  }, [loadDirectory, refreshSignal, domainSignal]);

  useEffect(() => {
    if (!selectedBoothId) {
      return;
    }
    void (async () => {
      await loadSelectedBoothDetail(selectedBoothId);
    })();
  }, [selectedBoothId, loadSelectedBoothDetail, refreshSignal, domainSignal]);

  useEffect(() => {
    if (!chapterId || !selectedRfId || !isActionPermitted(chapterAccess, 'rf.read')) {
      return;
    }
    let active = true;
    void (async () => {
      try {
        const res = await apiGet<RfReservationRow[]>(
          `/api/v1/chapters/${chapterId}/internal-rfs/${selectedRfId}/reservations?limit=50`,
        );
        if (!active) {
          return;
        }
        const activeRows = res.data.filter((r) => r.status.toLowerCase() === 'active');
        setRfReservations(activeRows);
        const lotIds = Array.from(
          new Set(activeRows.flatMap((r) => r.allocations.map((a) => a.stock_lot_id))),
        );
        const lotsMap = new Map<string, StockLotVersionRow>();
        await Promise.all(
          lotIds.map(async (lid) => {
            try {
              const lotRes = await apiGet<StockLotVersionRow>(
                `/api/v1/chapters/${chapterId}/stock/lots/${lid}`,
              );
              lotsMap.set(lid, lotRes.data);
            } catch {
              // ignore unpermitted lot read
            }
          }),
        );
        if (active) {
          setLotVersions(lotsMap);
        }
      } catch {
        if (active) {
          setRfReservations([]);
        }
      }
    })();
    return () => {
      active = false;
    };
  }, [chapterAccess, chapterId, selectedRfId, refreshSignal, domainSignal]);

  const custodianOptions = useMemo(
    () =>
      officers
        .filter((o) => o.duties.includes('BOOTH_CUSTODIAN'))
        .map((o) => ({
          id: o.user_id,
          primaryLabel: o.display_name,
          secondaryLabel: `${o.public_id} · ${o.duties.join(', ')}`,
          badge: 'Custodian',
          badgeTone: 'ready' as const,
          searchText: `${o.display_name} ${o.public_id}`,
          meta: o,
        })),
    [officers],
  );

  const cashierOptions = useMemo(
    () =>
      officers
        .filter((o) => o.duties.includes('BOOTH_CASHIER'))
        .map((o) => ({
          id: o.user_id,
          primaryLabel: o.display_name,
          secondaryLabel: `${o.public_id} · ${o.duties.join(', ')}`,
          badge: 'Cashier',
          badgeTone: 'ready' as const,
          searchText: `${o.display_name} ${o.public_id}`,
          meta: o,
        })),
    [officers],
  );

  const eventOptions = useMemo(() => {
    const primary = events.map((ev) => ({
      id: ev.event_id,
      primaryLabel: `${ev.code} — ${ev.name}`,
      secondaryLabel: ev.starts_at ? `${ev.status} · ${formatManilaTime(ev.starts_at)}` : ev.status,
      badge: ev.status,
      badgeTone: (ev.status === 'active' ? 'ready' : 'neutral') as 'ready' | 'neutral',
      searchText: `${ev.code} ${ev.name} ${ev.event_id}`,
      meta: ev.event_id,
    }));
    if (primary.length > 0) {
      const seen = new Set(primary.map((o) => o.id));
      for (const fallback of candidates.eventOptions) {
        if (!seen.has(fallback.id)) {
          primary.push({
            id: fallback.id,
            primaryLabel: fallback.primaryLabel,
            secondaryLabel: fallback.secondaryLabel ?? '',
            badge: fallback.badge ?? 'event',
            badgeTone: 'neutral',
            searchText: fallback.searchText ?? fallback.id,
            meta: fallback.id,
          });
        }
      }
      return primary;
    }
    return candidates.eventOptions;
  }, [candidates.eventOptions, events]);

  const boothLocationOptions = useMemo(
    () =>
      candidates.locationOptions.filter((loc) => {
        const kind = (loc.meta.kind ?? loc.meta.location_type ?? '').toLowerCase();
        return kind === 'booth';
      }),
    [candidates.locationOptions],
  );

  const selectedCheckout = useMemo(
    () => checkouts.find((c) => c.id === selectedCheckoutId) ?? checkouts[0] ?? null,
    [checkouts, selectedCheckoutId],
  );

  const selectedRf = useMemo(
    () => boothRfs.find((r) => r.id === selectedRfId) ?? null,
    [boothRfs, selectedRfId],
  );

  const latestFloatOutstanding = useMemo(() => {
    if (floatMovements.length === 0) {
      return '0.00';
    }
    return floatMovements[floatMovements.length - 1].float_outstanding_php;
  }, [floatMovements]);

  function saveMemoryDraft() {
    memoryDraftStore.saveDraft({
      userId,
      chapterId,
      formKey,
      label: boothName ? `Booth: ${boothName}` : 'New Booth Event Setup',
      baseVersion: selectedBooth?.material_version ?? dirtyBaseMatVer ?? 1,
      pendingActionKey: lastOpHint?.actionKey ?? null,
      payloadJson: JSON.stringify({
        boothName,
        boothEventId,
        boothLocationId,
        custodianId,
        cashierId,
        opensAtLocal,
        closesAtLocal,
        remittanceDueLocal,
        authorizedFloatPhp,
        prices,
      }),
    });
    setStatusMessage('Booth setup edits buffered in session memory only (no storage persistence).');
  }

  function handleClearFormToNew() {
    setEditingBoothId(null);
    setBoothName('');
    setBoothEventId('');
    setBoothLocationId('');
    setCustodianId('');
    setCashierId('');
    setAuthorizedFloatPhp('2000.00');
    setPrices([{ variant_id: '', price_php: '100.00', source: 'catalogue_price', approval_reference: null }]);
    setDirtyBaseMatVer(null);
  }

  async function runBoothMutation<T>(
    opName: NonNullable<typeof lastOpHint>['operationName'],
    fn: (key: string) => Promise<{ data: T; actionKey: string; replayed: boolean }>,
    successMsg: string,
    after?: (data: T) => Promise<void> | void,
  ) {
    if (writeHeld) {
      setError(new Error(writeHoldReason ?? 'Live Reverb connection required before submitting changes.'));
      return;
    }
    setBusy(true);
    setError(null);
    setConflict(null);
    setReplayed(false);
    const key = newActionKey();
    setLastOpHint({ actionKey: key, operationName: opName });
    try {
      const res = await fn(key);
      setReplayed(res.replayed);
      setStatusMessage(successMsg);
      memoryDraftStore.clearDraft(userId, chapterId, formKey);
      if (after) {
        await after(res.data);
      }
      await loadDirectory();
      if (selectedBoothId) {
        await loadSelectedBoothDetail(selectedBoothId);
      }
    } catch (err) {
      const c = extractStage4Conflict(err);
      if (c) {
        setConflict(c);
      } else {
        setError(err);
      }
    } finally {
      setBusy(false);
    }
  }

  async function handleSaveBoothSetup(e: React.FormEvent) {
    e.preventDefault();
    const setupPayload = {
      event_id: boothEventId.trim(),
      name: boothName.trim(),
      location_id: boothLocationId.trim(),
      opens_at: localDateTimeToUtcInstant(opensAtLocal),
      closes_at: localDateTimeToUtcInstant(closesAtLocal),
      custodian_id: custodianId.trim(),
      cashier_id: cashierId.trim(),
      prices: prices.map((p) => ({
        variant_id: p.variant_id.trim(),
        price_php: p.price_php.trim(),
        source: p.source,
        approval_reference:
          p.source === 'event_override' ? p.approval_reference?.trim() || null : null,
      })),
      authorized_float_php: authorizedFloatPhp.trim(),
      remittance_due_at: localDateTimeToUtcInstant(remittanceDueLocal),
    };

    if (editingBoothId && selectedBooth) {
      await runBoothMutation(
        'replaceBooth',
        (key) =>
          replaceBooth(
            chapterId,
            editingBoothId,
            {
              expected_version: selectedBooth.version,
              setup: setupPayload,
            },
            key,
          ),
        'Booth setup updated.',
        (b) => {
          setSelectedBooth(b);
          hydrateFormFromBooth(b);
        },
      );
    } else {
      await runBoothMutation(
        'createBooth',
        (key) => createBooth(chapterId, setupPayload, key),
        'Booth draft created.',
        (b) => {
          setSelectedBoothId(b.id);
          setSelectedBooth(b);
          hydrateFormFromBooth(b);
        },
      );
    }
  }

  async function handlePrepareCheckoutFromRf() {
    if (!selectedBooth || !selectedRf) {
      return;
    }
    const missingLots = rfReservations.some((rsv) =>
      rsv.allocations.some((a) => !lotVersions.has(a.stock_lot_id)),
    );
    if (missingLots) {
      setStatusMessage(
        isActionPermitted(chapterAccess, 'stock.read')
          ? 'Stock lot versions are unavailable for one or more reserved lots. Reload before preparing checkout.'
          : 'Cannot verify stock lot material/stock versions: missing `stock.read` permission.',
      );
      return;
    }

    const missingSegment = rfReservations.some((rsv) =>
      rsv.allocations.some((a) => !(a.basis_segment_id ?? a.id)),
    );
    if (missingSegment) {
      setStatusMessage(
        'Selected RF reservation is missing exact stock segment IDs (`basis_segment_id`). Refresh reservations before preparing checkout.',
      );
      return;
    }

    const lineSelections: IssueLineSelectionInput[] = rfReservations.map((rsv) => ({
      rf_line_id: rsv.rf_line_id,
      reservation_id: rsv.id,
      expected_reservation_version: rsv.version,
      expected_reservation_material_version: rsv.material_version,
      targets: rsv.allocations.map((a) => {
        const lotInfo = lotVersions.get(a.stock_lot_id)!;
        return {
          stock_lot_id: a.stock_lot_id,
          basis_segment_id: (a.basis_segment_id ?? a.id)!,
          offset_quantity: a.offset_quantity,
          quantity: a.quantity,
          expected_lot_material_version: lotInfo.material_version,
          expected_stock_version: lotInfo.stock_version ?? lotInfo.version ?? 1,
        };
      }),
    }));

    if (lineSelections.length === 0) {
      setStatusMessage('Selected RF has no active reserved stock allocations yet. Reserve stock first.');
      return;
    }

    await runBoothMutation(
      'prepareBoothCheckout',
      (key) =>
        prepareBoothCheckout(
          chapterId,
          selectedBooth.id,
          {
            rf_id: selectedRf.id,
            expected_rf_version: selectedRf.version,
            expected_booth_version: selectedBooth.version,
            lines: lineSelections,
          },
          key,
        ),
      'Booth checkout IS/AR batch prepared against reserved RF intervals.',
      (co) => {
        setSelectedCheckoutId(co.id);
      },
    );
  }

  async function handleMatchCheckoutAck() {
    if (!selectedBooth || !selectedCheckout || !ackBinding) {
      return;
    }
    await runBoothMutation(
      'matchBoothCheckoutAcknowledgment',
      (key) =>
        matchBoothCheckoutAcknowledgment(
          chapterId,
          selectedBooth.id,
          selectedCheckout.id,
          {
            expected_version: selectedCheckout.version,
            mode: ackMode,
            recipient_id: selectedBooth.setup.custodian_id,
            acknowledged_at: nowUtcInstant(),
            snapshot: selectedCheckout.snapshot,
            bytes: ackBinding,
          },
          key,
        ),
      'Custodian handover acknowledgment matched to checkout snapshot.',
      () => {
        setAckBinding(null);
      },
    );
  }

  async function handlePrint(fetcher: () => Promise<string>) {
    setError(null);
    try {
      const html = await fetcher();
      setPrintPreviewHtml(html);
      openSandboxedPrintableHtml(html);
    } catch (err) {
      setError(err);
    }
  }

  const dirtyMaterialConflict = detectStage4DirtyMaterialConflict(
    dirtyBaseMatVer,
    selectedBooth?.material_version,
  );

  return (
    <main className="p03-workspace-shell" data-testid="booth-setup-checkout-workspace">
      <div className="p03-workspace-inner">
        <div className="p03-header-nav-row">
          <NavFlowHeader
            headingId="booth-setup-checkout-heading"
            title="Booth Setup, Custody Checkouts & Float"
            subtitle="S-14 — Configure event booth terms, independent Chapter Head & Finance approvals, signed IS/AR checkouts, and non-revenue float."
            onBack={onBackToDashboard}
          />
          {onNavigateTab &&
            selectedBooth &&
            canEnterWorkflowTab(chapterAccess, 'booth_pos_manual', chapterId) === 'allowed' && (
              <button
                type="button"
                className="btn-batcave-primary p02-compact-btn p03-shrink-btn"
                onClick={() => onNavigateTab('booth_pos_manual', { boothId: selectedBooth.id })}
              >
                Open POS &amp; Manual OR →
              </button>
            )}
        </div>

        <OperationBanner
          error={error}
          statusMessage={statusMessage}
          replayed={replayed}
          onDismiss={() => setStatusMessage(null)}
        />

        <Stage4RealtimeStatusBanner realtimeStatus={realtimeStatus} onResync={onResyncRealtime} />

        <Stage4ConflictAlert
          conflict={conflict}
          onSyncLatest={(curr) => {
            setConflict(null);
            if (curr && selectedBoothId) {
              void loadSelectedBoothDetail(selectedBoothId);
            }
          }}
        />

        {selectedBooth && (
          <DirtyMaterialConflictBar
            dirtyBaseMaterialVersion={dirtyBaseMatVer}
            serverMaterialVersion={selectedBooth.material_version}
            recordLabel={selectedBooth.reference ?? selectedBooth.setup.name}
            onKeepEdits={() => setDirtyBaseMatVer(null)}
            onReloadLatest={() => hydrateFormFromBooth(selectedBooth)}
          />
        )}

        <div className="p02-members-grid">
          {/* Left column: Searchable Booth Directory */}
          <div className="p02-column-stack">
            <section className="p03-card surface-card form-stack" aria-label="Booth directory">
              <div className="p03-card-header-row">
                <div>
                  <h2 className="p03-section-title">Chapter Booths ({booths.length})</h2>
                  <p className="form-card-subtitle">
                    Filter by lifecycle state or eligible action (`rf`, `checkout`, `trading`).
                  </p>
                </div>
                <button
                  type="button"
                  className="btn-batcave-secondary p02-compact-btn"
                  onClick={handleClearFormToNew}
                >
                  + New Booth Draft
                </button>
              </div>

              <div className="p03-two-col">
                <label className="form-group">
                  <span className="form-label">Search Name / Ref</span>
                  <input
                    type="search"
                    className="form-control"
                    value={searchText}
                    onChange={(e) => setSearchText(e.target.value)}
                    placeholder="Filter booths..."
                  />
                </label>
                <label className="form-group">
                  <span className="form-label">Status</span>
                  <select
                    className="form-control"
                    value={statusFilter}
                    onChange={(e) => setStatusFilter((e.target.value || '') as BoothStatus | '')}
                  >
                    <option value="">All statuses</option>
                    <option value="draft">draft</option>
                    <option value="pending_approval">pending_approval</option>
                    <option value="operational_approved">operational_approved</option>
                    <option value="financial_approved">financial_approved</option>
                    <option value="approved">approved</option>
                    <option value="returned_for_revision">returned_for_revision</option>
                    <option value="checked_out">checked_out</option>
                    <option value="trading">trading</option>
                    <option value="closing_in_progress">closing_in_progress</option>
                    <option value="closed">closed</option>
                    <option value="canceled">canceled</option>
                  </select>
                </label>
              </div>

              <label className="form-group">
                <span className="form-label">Eligible For Filter</span>
                <select
                  className="form-control"
                  value={eligibleFilter}
                  onChange={(e) =>
                    setEligibleFilter((e.target.value || '') as BoothEligibleFor | '')
                  }
                >
                  <option value="">Any readiness</option>
                  <option value="rf">RF attachment (`rf`)</option>
                  <option value="checkout">Checkout (`checkout`)</option>
                  <option value="trading">Trading (`trading`)</option>
                </select>
              </label>

              <div className="p03-history-list">
                {booths.length === 0 ? (
                  <p className="p03-muted-copy">No booths match your filters.</p>
                ) : (
                  booths.map((b) => (
                    <article
                      key={b.id}
                      className={`p03-history-card ${selectedBoothId === b.id ? 'is-search-match' : ''}`}
                    >
                      <div className="p03-history-head">
                        <div className="p03-history-title-group">
                          <strong>{b.setup.name}</strong>
                          <span className="p03-version-pill p03-mono-inline">
                            {b.reference ?? 'Draft'} · v{b.version}
                          </span>
                          <span className="s02-status-tag is-ready">{b.status}</span>
                        </div>
                        <button
                          type="button"
                          className="p02-compact-btn"
                          onClick={() => {
                            setSelectedRfId('');
                            setSelectedCheckoutId('');
                            setRfReservations([]);
                            setLotVersions(new Map());
                            setAckBinding(null);
                            setCheckouts([]);
                            setFloatMovements([]);
                            setBoothRfs([]);
                            setSelectedBoothId(b.id);
                            hydrateFormFromBooth(b);
                          }}
                        >
                          Select
                        </button>
                      </div>
                      <div className="p03-history-meta">
                        <span>Float ceiling: ₱{b.setup.authorized_float_php}</span>
                        <span>Opens: {formatManilaTime(b.setup.opens_at)}</span>
                      </div>
                    </article>
                  ))
                )}
              </div>
            </section>
          </div>

          {/* Right column: Workspace Tabs */}
          <div className="p02-column-stack">
            <section className="p03-card surface-card form-stack">
              <div className="p03-filter-pill-bar" role="tablist" aria-label="Booth workspace sections">
                {[
                  { id: 'setup', label: 'Setup & Approvals' },
                  { id: 'checkout', label: `Custody Checkouts (${checkouts.length})` },
                  { id: 'float', label: `Cash Float (${floatMovements.length})` },
                  { id: 'history', label: 'History & Links' },
                ].map((tab) => (
                  <button
                    key={tab.id}
                    type="button"
                    role="tab"
                    aria-selected={section === tab.id}
                    className={`p03-filter-pill ${section === tab.id ? 'is-active' : ''}`}
                    onClick={() => setSection(tab.id as typeof section)}
                  >
                    {tab.label}
                  </button>
                ))}
              </div>

              {section === 'setup' && (
                <form className="form-stack" onSubmit={(e) => void handleSaveBoothSetup(e)}>
                  <div className="p03-card-header-row">
                    <div>
                      <h3 className="s2-panel-title">
                        {editingBoothId
                          ? `Edit Booth Setup: ${selectedBooth?.reference ?? boothName}`
                          : 'Create New Booth Event Setup'}
                      </h3>
                      {dirtyMaterialConflict && (
                        <span className="s2-badge is-warning">Staged server update pending</span>
                      )}
                    </div>
                    {selectedBooth && (
                      <div className="s2-btn-row">
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          onClick={() => void handlePrint(() => printBooth(chapterId, selectedBooth.id))}
                        >
                          Print Setup
                        </button>
                        {onNavigateTab && canEnterWorkflowTab(chapterAccess, 'requisitions', chapterId) === 'allowed' && (
                          <button
                            type="button"
                            className="btn-batcave-secondary p02-compact-btn"
                            onClick={() => onNavigateTab('requisitions')}
                          >
                            New Booth RF →
                          </button>
                        )}
                      </div>
                    )}
                  </div>

                  {selectedBooth?.return_reason && (
                    <p className="s2-inline-alert is-warning">
                      Returned for revision: {selectedBooth.return_reason}
                    </p>
                  )}

                  <div className="p03-two-col">
                    <label className="form-group">
                      <span className="form-label">Booth Name</span>
                      <input
                        type="text"
                        required
                        className="form-control"
                        value={boothName}
                        onChange={(e) => {
                          setBoothName(e.target.value);
                          if (selectedBooth && dirtyBaseMatVer === null) {
                            setDirtyBaseMatVer(selectedBooth.material_version);
                          }
                        }}
                      />
                    </label>
                    <label className="form-group">
                      <span className="form-label">Authorized Cash Float Ceiling (PHP)</span>
                      <input
                        type="text"
                        required
                        className="form-control"
                        value={authorizedFloatPhp}
                        onChange={(e) => {
                          setAuthorizedFloatPhp(e.target.value);
                          if (selectedBooth && dirtyBaseMatVer === null) {
                            setDirtyBaseMatVer(selectedBooth.material_version);
                          }
                        }}
                      />
                    </label>
                  </div>

                  <div className="p03-two-col">
                    <SearchableRecordPicker
                      id="booth-setup-event"
                      label="Chapter Event"
                      options={eventOptions}
                      valueId={boothEventId}
                      onSelect={(opt) => setBoothEventId(opt?.id ?? '')}
                      placeholder="Select planned/active chapter event"
                    />
                    <SearchableRecordPicker
                      id="booth-setup-location"
                      label="Booth Location"
                      options={boothLocationOptions}
                      valueId={boothLocationId}
                      onSelect={(opt) => setBoothLocationId(opt?.id ?? '')}
                      placeholder="Select booth location"
                    />
                  </div>

                  <div className="p03-two-col">
                    <SearchableRecordPicker
                      id="booth-setup-custodian"
                      label="Assigned Booth Custodian"
                      options={custodianOptions}
                      valueId={custodianId}
                      onSelect={(opt) => setCustodianId(opt?.id ?? '')}
                      placeholder="Select custodian"
                    />
                    <SearchableRecordPicker
                      id="booth-setup-cashier"
                      label="Assigned Booth Cashier"
                      options={cashierOptions}
                      valueId={cashierId}
                      onSelect={(opt) => setCashierId(opt?.id ?? '')}
                      placeholder="Select cashier"
                    />
                  </div>

                  <div className="p03-two-col">
                    <label className="form-group">
                      <span className="form-label">Opens At (Asia/Manila)</span>
                      <input
                        type="datetime-local"
                        className="form-control"
                        value={opensAtLocal}
                        onChange={(e) => setOpensAtLocal(e.target.value)}
                      />
                    </label>
                    <label className="form-group">
                      <span className="form-label">Closes At (Asia/Manila)</span>
                      <input
                        type="datetime-local"
                        className="form-control"
                        value={closesAtLocal}
                        onChange={(e) => setClosesAtLocal(e.target.value)}
                      />
                    </label>
                  </div>

                  <label className="form-group">
                    <span className="form-label">Remittance Due At (Asia/Manila)</span>
                    <input
                      type="datetime-local"
                      className="form-control"
                      value={remittanceDueLocal}
                      onChange={(e) => setRemittanceDueLocal(e.target.value)}
                    />
                  </label>

                  <div className="s2-panel">
                    <div className="p03-card-header-row">
                      <span className="form-label">Approved Event Price List</span>
                      <button
                        type="button"
                        className="btn-batcave-secondary p02-compact-btn"
                        onClick={() =>
                          setPrices((prev) => [
                            ...prev,
                            { variant_id: '', price_php: '100.00', source: 'catalogue_price', approval_reference: null },
                          ])
                        }
                      >
                        + Add Variant Price
                      </button>
                    </div>
                    {prices.map((row, idx) => (
                      <div key={idx} className="form-stack">
                        <div className="p03-two-col">
                          <SearchableRecordPicker
                            id={`booth-price-variant-${idx}`}
                            label={`Variant #${idx + 1}`}
                            options={candidates.variantOptions}
                            valueId={row.variant_id}
                            onSelect={(opt) =>
                              setPrices((prev) =>
                                prev.map((p, i) => (i === idx ? { ...p, variant_id: opt?.id ?? '' } : p)),
                              )
                            }
                            placeholder="Search SKU / variant"
                          />
                          <div className="p03-two-col">
                            <label className="form-group">
                              <span className="form-label">Unit Price (PHP)</span>
                              <input
                                type="text"
                                className="form-control"
                                value={row.price_php}
                                onChange={(e) =>
                                  setPrices((prev) =>
                                    prev.map((p, i) =>
                                      i === idx ? { ...p, price_php: e.target.value } : p,
                                    ),
                                  )
                                }
                              />
                            </label>
                            <label className="form-group">
                              <span className="form-label">Price Source</span>
                              <select
                                className="form-control"
                                value={row.source}
                                onChange={(e) =>
                                  setPrices((prev) =>
                                    prev.map((p, i) =>
                                      i === idx
                                        ? {
                                            ...p,
                                            source: e.target.value as BoothEventPrice['source'],
                                            approval_reference:
                                              e.target.value === 'event_override'
                                                ? p.approval_reference
                                                : null,
                                          }
                                        : p,
                                    ),
                                  )
                                }
                              >
                                <option value="catalogue_price">catalogue_price</option>
                                <option value="event_override">event_override</option>
                              </select>
                            </label>
                          </div>
                        </div>
                        {row.source === 'event_override' && (
                          <label className="form-group">
                            <span className="form-label">
                              Event Override Approval Reference (required for POS eligibility)
                            </span>
                            <input
                              type="text"
                              required
                              className="form-control"
                              value={row.approval_reference ?? ''}
                              onChange={(e) =>
                                setPrices((prev) =>
                                  prev.map((p, i) =>
                                    i === idx ? { ...p, approval_reference: e.target.value || null } : p,
                                  ),
                                )
                              }
                              placeholder="e.g., MEMO-2026-OVRD-01"
                            />
                          </label>
                        )}
                      </div>
                    ))}
                  </div>

                  <div className="s2-btn-row">
                    <button
                      type="submit"
                      className="btn-batcave-primary"
                      disabled={
                        busy ||
                        writeHeld ||
                        !canManageBooth ||
                        !boothName.trim() ||
                        !boothEventId.trim() ||
                        !boothLocationId.trim() ||
                        !custodianId.trim() ||
                        !cashierId.trim() ||
                        prices.length === 0 ||
                        prices.some((p) => !p.variant_id.trim() || !p.price_php.trim())
                      }
                      title={actionBlockReason(chapterAccess, 'booths.manage') ?? writeHoldReason ?? undefined}
                    >
                      {editingBoothId ? 'Save Booth Changes' : 'Create Booth Draft'}
                    </button>
                    <button
                      type="button"
                      className="btn-batcave-secondary"
                      onClick={saveMemoryDraft}
                    >
                      Buffer in RAM
                    </button>
                    {memoryDraftStore.getDraft(userId, chapterId, formKey) && (
                      <button
                        type="button"
                        className="btn-batcave-secondary"
                        onClick={() => {
                          const saved = memoryDraftStore.getDraft(userId, chapterId, formKey);
                          if (!saved?.payloadJson) return;
                          try {
                            const parsed = JSON.parse(saved.payloadJson) as Record<string, unknown>;
                            if (typeof parsed.boothName === 'string') setBoothName(parsed.boothName);
                            if (typeof parsed.boothEventId === 'string') setBoothEventId(parsed.boothEventId);
                            if (typeof parsed.boothLocationId === 'string') setBoothLocationId(parsed.boothLocationId);
                            if (typeof parsed.custodianId === 'string') setCustodianId(parsed.custodianId);
                            if (typeof parsed.cashierId === 'string') setCashierId(parsed.cashierId);
                            if (typeof parsed.opensAtLocal === 'string') setOpensAtLocal(parsed.opensAtLocal);
                            if (typeof parsed.closesAtLocal === 'string') setClosesAtLocal(parsed.closesAtLocal);
                            if (typeof parsed.remittanceDueLocal === 'string') setRemittanceDueLocal(parsed.remittanceDueLocal);
                            if (typeof parsed.authorizedFloatPhp === 'string') setAuthorizedFloatPhp(parsed.authorizedFloatPhp);
                            if (Array.isArray(parsed.prices)) setPrices(parsed.prices as BoothEventPrice[]);
                            setStatusMessage('Restored buffered booth draft from session memory.');
                          } catch {
                            setStatusMessage('Unable to parse buffered booth draft.');
                          }
                        }}
                      >
                        Restore RAM Buffer
                      </button>
                    )}
                    {selectedBooth && (
                      <>
                        <button
                          type="button"
                          className="btn-batcave-primary p02-compact-btn"
                          disabled={busy || writeHeld || !canManageBooth}
                          title={actionBlockReason(chapterAccess, 'booths.manage') ?? writeHoldReason ?? undefined}
                          onClick={() =>
                            void runBoothMutation(
                              'submitBooth',
                              (key) => submitBooth(chapterId, selectedBooth.id, selectedBooth.version, key),
                              'Booth submitted for independent operational and financial approvals.',
                            )
                          }
                        >
                          Submit
                        </button>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || writeHeld || !canApproveOp}
                          title={actionBlockReason(chapterAccess, 'booths.approve_operational') ?? writeHoldReason ?? undefined}
                          onClick={() =>
                            void runBoothMutation(
                              'approveBoothOperational',
                              (key) =>
                                approveBoothOperational(
                                  chapterId,
                                  selectedBooth.id,
                                  selectedBooth.version,
                                  key,
                                ),
                              'Operational approval (Chapter Head) recorded.',
                            )
                          }
                        >
                          Approve Operational
                        </button>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={busy || writeHeld || !canApproveFin}
                          title={actionBlockReason(chapterAccess, 'booths.approve_financial') ?? writeHoldReason ?? undefined}
                          onClick={() =>
                            void runBoothMutation(
                              'approveBoothFinancial',
                              (key) =>
                                approveBoothFinancial(
                                  chapterId,
                                  selectedBooth.id,
                                  selectedBooth.version,
                                  key,
                                ),
                              'Financial approval (Finance) recorded.',
                            )
                          }
                        >
                          Approve Financial
                        </button>
                      </>
                    )}
                  </div>

                  {selectedBooth && (
                    <div className="s2-panel">
                      <div className="p03-two-col">
                        <label className="form-group">
                          <span className="form-label">Return / Revise / Cancel Reason</span>
                          <input
                            type="text"
                            className="form-control"
                            value={actionReason}
                            onChange={(e) => setActionReason(e.target.value)}
                            placeholder="Document reason before returning, revising, or canceling..."
                          />
                        </label>
                        <div className="s2-btn-row">
                          <button
                            type="button"
                            className="btn-batcave-secondary p02-compact-btn"
                            disabled={busy || writeHeld || (!canApproveOp && !canApproveFin) || !actionReason.trim()}
                            title={
                              eitherActionBlockReason(
                                chapterAccess,
                                'booths.approve_operational',
                                'booths.approve_financial',
                              ) ??
                              writeHoldReason ??
                              undefined
                            }
                            onClick={() =>
                              void runBoothMutation(
                                'returnBoothForRevision',
                                (key) =>
                                  returnBoothForRevision(
                                    chapterId,
                                    selectedBooth.id,
                                    selectedBooth.version,
                                    actionReason.trim(),
                                    key,
                                  ),
                                'Booth returned for revision.',
                              )
                            }
                          >
                            Return for Revision
                          </button>
                          <button
                            type="button"
                            className="btn-batcave-secondary p02-compact-btn"
                            disabled={busy || writeHeld || !canManageBooth || !actionReason.trim()}
                            title={actionBlockReason(chapterAccess, 'booths.manage') ?? writeHoldReason ?? undefined}
                            onClick={() =>
                              void runBoothMutation(
                                'reviseBooth',
                                (key) =>
                                  reviseBooth(
                                    chapterId,
                                    selectedBooth.id,
                                    selectedBooth.version,
                                    actionReason.trim(),
                                    key,
                                  ),
                                'Booth reopened for revision; prior approvals invalidated.',
                              )
                            }
                          >
                            Revise
                          </button>
                          <button
                            type="button"
                            className="btn-batcave-secondary p02-compact-btn"
                            disabled={busy || writeHeld || !canManageBooth || !actionReason.trim()}
                            title={actionBlockReason(chapterAccess, 'booths.manage') ?? writeHoldReason ?? undefined}
                            onClick={() =>
                              void runBoothMutation(
                                'cancelBooth',
                                (key) =>
                                  cancelBooth(
                                    chapterId,
                                    selectedBooth.id,
                                    selectedBooth.version,
                                    actionReason.trim(),
                                    key,
                                  ),
                                'Booth event canceled.',
                              )
                            }
                          >
                            Cancel Booth
                          </button>
                        </div>
                      </div>
                    </div>
                  )}
                </form>
              )}

              {section === 'checkout' && selectedBooth && (
                <div className="form-stack">
                  <div className="s2-panel">
                    <h3 className="s2-panel-title">Prepare Custody Checkout from Approved Booth RF</h3>
                    <label className="form-group">
                      <span className="form-label">Approved `booth_checkout` RF</span>
                      <select
                        className="form-control"
                        value={selectedRfId}
                        onChange={(e) => setSelectedRfId(e.target.value)}
                      >
                        <option value="">Select approved booth RF</option>
                        {boothRfs.map((rf) => (
                          <option key={rf.id} value={rf.id}>
                            {rf.reference ?? rf.id} · v{rf.version}
                            {rf.id === selectedRfId ? ` · ${rfReservations.length} active reservation(s)` : ''}
                          </option>
                        ))}
                      </select>
                    </label>
                    <button
                      type="button"
                      className="btn-batcave-primary"
                      disabled={busy || writeHeld || !canPrepareCheckout || !selectedRfId}
                      title={actionBlockReason(chapterAccess, 'booth_checkouts.prepare') ?? writeHoldReason ?? undefined}
                      onClick={() => void handlePrepareCheckoutFromRf()}
                    >
                      Prepare Signed Checkout (IS_AR)
                    </button>
                  </div>

                  {checkouts.length > 0 && (
                    <div className="s2-panel">
                      <label className="form-group">
                        <span className="form-label">Active Booth Checkouts</span>
                        <select
                          className="form-control"
                          value={selectedCheckout?.id ?? ''}
                          onChange={(e) => setSelectedCheckoutId(e.target.value)}
                        >
                          {checkouts.map((c) => (
                            <option key={c.id} value={c.id}>
                              {c.material.reference} · {c.status} · v{c.version}
                            </option>
                          ))}
                        </select>
                      </label>

                      {selectedCheckout && (
                        <div className="form-stack">
                          <div className="p03-chip-wrap">
                            <span className="s2-badge is-neutral">Status: {selectedCheckout.status}</span>
                            <span className="p03-version-pill p03-mono-inline">
                              Snapshot {selectedCheckout.snapshot.sha256.slice(0, 12)}…
                            </span>
                            <button
                              type="button"
                              className="btn-batcave-secondary p02-compact-btn"
                              onClick={() =>
                                void handlePrint(() =>
                                  printBoothCheckout(chapterId, selectedBooth.id, selectedCheckout.id),
                                )
                              }
                            >
                              Print IS/AR Form
                            </button>
                          </div>

                          {selectedCheckout.status === 'prepared' && (
                            <div className="s2-panel">
                              <h4 className="s2-panel-title">
                                Dual-Mode Custodian Handover Acknowledgment
                              </h4>
                              <div className="p03-filter-pill-bar">
                                <button
                                  type="button"
                                  className={`p03-filter-pill ${ackMode === 'canvas_signature' ? 'is-active' : ''}`}
                                  onClick={() => setAckMode('canvas_signature')}
                                >
                                  On-Device Signature Pad
                                </button>
                                <button
                                  type="button"
                                  className={`p03-filter-pill ${ackMode === 'signed_paper_scan' ? 'is-active' : ''}`}
                                  onClick={() => setAckMode('signed_paper_scan')}
                                >
                                  Signed Paper Scan
                                </button>
                              </div>
                              {ackMode === 'canvas_signature' ? (
                                <CustomerDrSignaturePad
                                  chapterId={chapterId}
                                  releaseId={selectedCheckout.id}
                                  recordLabel={`Checkout ${selectedCheckout.material.reference}`}
                                  purpose="booth_checkout_acknowledgment"
                                  onUploaded={(res) => setAckBinding(res.binding)}
                                />
                              ) : (
                                <Stage2EvidenceUploader
                                  chapterId={chapterId}
                                  purpose="booth_checkout_acknowledgment"
                                  recordId={selectedCheckout.id}
                                  recordLabel={`Checkout ${selectedCheckout.material.reference}`}
                                  selectedBinding={ackBinding}
                                  onSelectBinding={setAckBinding}
                                  reloadToken={evidenceSignal}
                                />
                              )}
                              <button
                                type="button"
                                className="btn-batcave-primary"
                                disabled={busy || writeHeld || !canAckCheckout || !ackBinding}
                                title={actionBlockReason(chapterAccess, 'booth_checkouts.acknowledge') ?? writeHoldReason ?? undefined}
                                onClick={() => void handleMatchCheckoutAck()}
                              >
                                Match Custodian Acknowledgment
                              </button>
                            </div>
                          )}

                          <div className="s2-btn-row">
                            <button
                              type="button"
                              className="btn-batcave-primary"
                              disabled={
                                busy ||
                                writeHeld ||
                                !canPostCheckout ||
                                selectedCheckout.status !== 'acknowledgment_matched'
                              }
                              title={actionBlockReason(chapterAccess, 'booth_checkouts.post') ?? writeHoldReason ?? undefined}
                              onClick={() =>
                                void runBoothMutation(
                                  'postBoothCheckout',
                                  (key) =>
                                    postBoothCheckout(
                                      chapterId,
                                      selectedBooth.id,
                                      selectedCheckout.id,
                                      selectedCheckout.version,
                                      key,
                                    ),
                                  'Checkout posted: stockroom debited once and credited into booth custody.',
                                )
                              }
                            >
                              Post Checkout to Booth Custody
                            </button>
                            {selectedCheckout.status !== 'posted' &&
                              selectedCheckout.status !== 'canceled' && (
                                <>
                                  <input
                                    type="text"
                                    className="form-control"
                                    value={ackCancelReason}
                                    onChange={(e) => setAckCancelReason(e.target.value)}
                                    placeholder="Cancellation reason..."
                                  />
                                  <button
                                    type="button"
                                    className="btn-batcave-secondary p02-compact-btn"
                                    disabled={busy || writeHeld || !canPrepareCheckout || !ackCancelReason.trim()}
                                    title={actionBlockReason(chapterAccess, 'booth_checkouts.prepare') ?? writeHoldReason ?? undefined}
                                    onClick={() =>
                                      void runBoothMutation(
                                        'cancelBoothCheckout',
                                        (key) =>
                                          cancelBoothCheckout(
                                            chapterId,
                                            selectedBooth.id,
                                            selectedCheckout.id,
                                            selectedCheckout.version,
                                            ackCancelReason.trim(),
                                            key,
                                          ),
                                        'Unposted booth checkout canceled.',
                                      )
                                    }
                                  >
                                    Cancel Checkout
                                  </button>
                                </>
                              )}
                          </div>
                        </div>
                      )}
                    </div>
                  )}
                </div>
              )}

              {section === 'float' && selectedBooth && (
                <div className="form-stack">
                  <div className="s2-panel">
                    <div className="p03-card-header-row">
                      <div>
                        <h3 className="s2-panel-title">Booth Cash Float Movements (Non-Revenue)</h3>
                        <p className="s2-panel-sub">
                          Float issued is a custody liability only (`revenue_recognized_php = 0.00`).
                        </p>
                      </div>
                      <span className="p03-version-pill">
                        Outstanding Float: ₱{latestFloatOutstanding}
                      </span>
                    </div>
                    <div className="p03-two-col">
                      <label className="form-group">
                        <span className="form-label">Direction</span>
                        <select
                          className="form-control"
                          value={floatDirection}
                          onChange={(e) => setFloatDirection(e.target.value as BoothFloatDirection)}
                        >
                          <option value="issue">issue (Finance → Booth Drawer)</option>
                          <option value="return">return (Booth Drawer → Finance)</option>
                        </select>
                      </label>
                      <label className="form-group">
                        <span className="form-label">Amount (PHP)</span>
                        <input
                          type="text"
                          className="form-control"
                          value={floatAmountPhp}
                          onChange={(e) => setFloatAmountPhp(e.target.value)}
                        />
                      </label>
                    </div>
                    <label className="form-group">
                      <span className="form-label">Transferred At (Asia/Manila)</span>
                      <input
                        type="datetime-local"
                        className="form-control"
                        value={floatAtLocal}
                        onChange={(e) => setFloatAtLocal(e.target.value)}
                      />
                    </label>
                    <button
                      type="button"
                      className="btn-batcave-primary"
                      disabled={busy || writeHeld || !canManageFloat}
                      title={actionBlockReason(chapterAccess, 'booth_remittances.manage') ?? writeHoldReason ?? undefined}
                      onClick={() =>
                        void runBoothMutation(
                          'recordBoothFloatMovement',
                          (key) =>
                            recordBoothFloatMovement(
                              chapterId,
                              selectedBooth.id,
                              {
                                expected_booth_version: selectedBooth.version,
                                direction: floatDirection,
                                amount_php: floatAmountPhp.trim(),
                                transferred_at: localDateTimeToUtcInstant(floatAtLocal),
                              },
                              key,
                            ),
                          `Cash float ${floatDirection} recorded (₱0.00 revenue recognized).`,
                        )
                      }
                    >
                      Record Float {floatDirection === 'issue' ? 'Issue' : 'Return'}
                    </button>
                  </div>

                  <div className="s2-table-wrap">
                    <table className="s2-table">
                      <thead>
                        <tr>
                          <th>Direction</th>
                          <th>Amount (PHP)</th>
                          <th>Transferred (Manila)</th>
                          <th>Outstanding Float</th>
                          <th>Revenue</th>
                        </tr>
                      </thead>
                      <tbody>
                        {floatMovements.map((m) => (
                          <tr key={m.id}>
                            <td>
                              <span className="s2-badge is-neutral">{m.direction}</span>
                            </td>
                            <td className="s2-mono-pill">₱{m.amount_php}</td>
                            <td>{formatManilaTime(m.transferred_at)}</td>
                            <td className="s2-mono-pill">₱{m.float_outstanding_php}</td>
                            <td className="s2-mono-pill">₱{m.revenue_recognized_php}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </div>
              )}

              {section === 'history' && selectedBooth && (
                <div className="form-stack">
                  <div className="s2-panel">
                    <h4 className="s2-panel-title">Booth History ({boothHistory.length})</h4>
                    <ul className="s2-compact-list">
                      {boothHistory.map((h) => (
                        <li key={`${h.version}-${h.material_version}-${h.occurred_at}-${h.status}`}>
                          <strong>{h.status}</strong> (v{h.version} · mat v{h.material_version}) at{' '}
                          {formatManilaTime(h.occurred_at)}
                          {h.reason ? ` — ${h.reason}` : ''}
                        </li>
                      ))}
                    </ul>
                  </div>
                  <div className="s2-panel">
                    <h4 className="s2-panel-title">Related Linked Records ({boothRelated.length})</h4>
                    <ul className="s2-compact-list">
                      {boothRelated.map((r) => (
                        <li key={`${r.kind}-${r.id}`}>
                          <code>{r.kind}</code> · {r.reference ?? r.id}
                        </li>
                      ))}
                    </ul>
                  </div>
                </div>
              )}

              {printPreviewHtml && (
                <div className="s2-panel">
                  <div className="p03-card-header-row">
                    <h4 className="s2-panel-title">Printable HTML Preview</h4>
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      onClick={() => setPrintPreviewHtml(null)}
                    >
                      Close Preview
                    </button>
                  </div>
                  <iframe
                    title="Booth printable preview"
                    sandbox=""
                    srcDoc={printPreviewHtml}
                    className="s2-print-frame"
                  />
                </div>
              )}
            </section>

            <Stage4OperationRecoveryPanel
              chapterId={chapterId}
              domain="booth"
              defaultOperationName={lastOpHint?.operationName ?? 'createBooth'}
              lastActionKey={lastOpHint?.actionKey ?? null}
            />
          </div>
        </div>
      </div>
    </main>
  );
}
