import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { actionBlockReason, isActionPermitted } from '../api/access.ts';
import { canEnterWorkflowTab } from '../routing/workflowRegistry.ts';
import { formatManilaTime, newActionKey } from '../api/client.ts';
import {
  localDateTimeToUtcInstant,
  nowUtcInstant,
  openSandboxedPrintableHtml,
  utcInstantToLocalDateTimeInput,
} from '../api/stage2Client.ts';
import type { Stage2EvidenceByteBinding } from '../api/stage2Types.ts';
import type { PaymentAccountCandidate, PaymentChannel } from '../api/stage3Types.ts';
import {
  allocateBoothManualOrBook,
  computeBoothLineTotalPhp,
  extractStage4Conflict,
  listAllBoothCandidates,
  listAllBoothEligibleStock,
  listAllStage4Officers,
  listBoothManualOrBooks,
  listBoothSales,
  listStage4PaymentAccountCandidates,
  parseScaledUnits,
  printBoothSale,
  reconcileBoothManualOrBook,
  recordBoothLiveSale,
  recordBoothManualSale,
  stepScaledQuantity,
  sumPhpAmounts,
  voidBoothManualOrReceipt,
} from '../api/stage4Client.ts';
import type {
  BoothCandidate,
  BoothEligibleStockItem,
  BoothManualOrBook,
  BoothSale,
  OfficerCandidate,
  Stage4ConflictPayload,
  Stage4ToSoHandoff,
} from '../api/stage4Types.ts';
import type { ChapterAccessSnapshot, WorkspaceTab } from '../api/types.ts';
import { useStage2Candidates } from '../api/useStage2Candidates.ts';
import { NavFlowHeader } from '../components/NavFlowHeader.tsx';
import { OperationBanner } from '../components/OperationBanner.tsx';
import { Stage2EvidenceUploader } from '../components/Stage2EvidenceUploader.tsx';
import { SearchableRecordPicker } from '../components/Stage2RecordPicker.tsx';
import {
  isStage4WriteHeld,
  Stage4ConflictAlert,
  Stage4OperationRecoveryPanel,
  Stage4RealtimeStatusBanner,
  stage4WriteHoldReason,
} from '../components/Stage4SharedComponents.tsx';
import type { RealtimeStatus } from '../realtime/reverbClient.ts';

interface BoothPosManualWorkspaceProps {
  userId: string;
  chapterId: string;
  refreshSignal: number;
  domainSignal?: number;
  evidenceSignal?: number;
  realtimeStatus?: RealtimeStatus;
  onResyncRealtime?: () => void;
  chapterAccess: ChapterAccessSnapshot | null;
  initialBoothId?: string | null;
  initialSection?: 'pos' | 'manual_or' | 'sales';
  onNavigateTab?: (
    tab: WorkspaceTab,
    opts?: {
      boothId?: string;
      soId?: string;
      soHandoff?: Stage4ToSoHandoff;
      posSection?: 'pos' | 'manual_or' | 'sales';
    },
  ) => void;
  onBackToDashboard: () => void;
}

interface CartEntry {
  item: BoothEligibleStockItem;
  quantity: string;
}

export function BoothPosManualWorkspace({
  userId,
  chapterId,
  refreshSignal,
  domainSignal = 0,
  evidenceSignal = 0,
  realtimeStatus = 'connected',
  onResyncRealtime,
  chapterAccess,
  initialBoothId = null,
  initialSection = 'pos',
  onNavigateTab,
  onBackToDashboard,
}: BoothPosManualWorkspaceProps) {
  const candidates = useStage2Candidates(chapterId, refreshSignal, chapterAccess);
  const canReadStock = isActionPermitted(chapterAccess, 'booth_sales.read');
  const canReadManualOr = isActionPermitted(chapterAccess, 'booth_manual_or.read');
  const canRecordSale = isActionPermitted(chapterAccess, 'booth_sales.record');
  const canAllocateBook = isActionPermitted(chapterAccess, 'booth_manual_or.allocate');
  const canManageBook = isActionPermitted(chapterAccess, 'booth_manual_or.manage');
  const canReconcileBook = isActionPermitted(chapterAccess, 'booth_manual_or.reconcile');
  const canRecordManualSale = isActionPermitted(chapterAccess, 'booth_manual_or.record_sale');
  const writeHeld = isStage4WriteHeld(realtimeStatus);
  const writeHoldReason = stage4WriteHoldReason(realtimeStatus);

  const [section, setSection] = useState<'pos' | 'manual_or' | 'sales'>(initialSection);
  const [handoffVariantId, setHandoffVariantId] = useState('');
  const [handoffQty, setHandoffQty] = useState('1');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const [conflict, setConflict] = useState<Stage4ConflictPayload<unknown> | null>(null);
  const [statusMessage, setStatusMessage] = useState<string | null>(null);
  const [replayed, setReplayed] = useState(false);

  // Scoped booth & stock
  const [booths, setBooths] = useState<BoothCandidate[]>([]);
  const [officers, setOfficers] = useState<OfficerCandidate[]>([]);
  const [selectedBoothId, setSelectedBoothId] = useState<string>(initialBoothId ?? '');
  const [stockQuery, setStockQuery] = useState('');
  const [eligibleStock, setEligibleStock] = useState<BoothEligibleStockItem[]>([]);
  const [gcashAccounts, setGcashAccounts] = useState<PaymentAccountCandidate[]>([]);
  const [sales, setSales] = useState<BoothSale[]>([]);
  const [books, setBooks] = useState<BoothManualOrBook[]>([]);
  const [printHtmlPreview, setPrintHtmlPreview] = useState<string | null>(null);

  // S-15 Cart state (session memory only; reset never reverses committed sales)
  const [cart, setCart] = useState<Record<string, CartEntry>>({});
  const [resetConfirmOpen, setResetConfirmOpen] = useState(false);
  const [payChannel, setPayChannel] = useState<PaymentChannel>('cash');
  const [payerName, setPayerName] = useState('Walk-in Buyer');
  const [receivedAtLocal, setReceivedAtLocal] = useState(() => utcInstantToLocalDateTimeInput(nowUtcInstant()));
  const [gcashAccountId, setGcashAccountId] = useState('');
  const [gcashRef, setGcashRef] = useState('');
  const [pendingSaleAttempt, setPendingSaleAttempt] = useState<{
    actionKey: string;
    operationName:
      | 'recordBoothLiveSale'
      | 'recordBoothManualSale'
      | 'allocateBoothManualOrBook'
      | 'voidBoothManualOrReceipt'
      | 'reconcileBoothManualOrBook';
    state: 'submitting' | 'uncertain' | 'committed';
    committedSale?: BoothSale;
  } | null>(null);

  // S-16 Manual OR booklet + outage sales
  const [bookPrefix, setBookPrefix] = useState('MNL-OR');
  const [bookStart, setBookStart] = useState('101');
  const [bookEnd, setBookEnd] = useState('105');
  const [issuedToUserId, setIssuedToUserId] = useState(userId);
  const [selectedBookId, setSelectedBookId] = useState('');
  const [manualNumber, setManualNumber] = useState('101');
  const [manualSoldAtLocal, setManualSoldAtLocal] = useState(() => utcInstantToLocalDateTimeInput(nowUtcInstant()));
  const [manualEvidence, setManualEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [voidOrNumber, setVoidOrNumber] = useState('102');
  const [voidReason, setVoidReason] = useState('');
  const [voidEvidence, setVoidEvidence] = useState<Stage2EvidenceByteBinding | null>(null);
  const [tailAllUsed, setTailAllUsed] = useState(false);
  const [firstUnusedNumber, setFirstUnusedNumber] = useState('104');
  const [missingOrNumber, setMissingOrNumber] = useState('103');
  const [missingReason, setMissingReason] = useState('');
  const [missingEvidence, setMissingEvidence] = useState<Stage2EvidenceByteBinding | null>(null);

  const loadGenRef = useRef(0);

  const handleInlineMutationError = useCallback((err: unknown) => {
    const c = extractStage4Conflict(err);
    if (c) {
      setConflict(c);
    } else {
      setError(err);
    }
  }, []);

  const loadBoothWorkspaceData = useCallback(async () => {
    if (!chapterId) {
      return;
    }
    const gen = ++loadGenRef.current;
    try {
      const [boothResult, acctResult, officerResult] = await Promise.allSettled([
        listAllBoothCandidates(chapterId),
        isActionPermitted(chapterAccess, 'payment_accounts.read')
          ? listStage4PaymentAccountCandidates(chapterId, 'gcash')
          : Promise.resolve([] as PaymentAccountCandidate[]),
        listAllStage4Officers(chapterId),
      ]);
      if (loadGenRef.current !== gen) {
        return;
      }
      if (boothResult.status === 'rejected') {
        handleInlineMutationError(boothResult.reason);
        return;
      }
      const boothCands = boothResult.value;
      setBooths(boothCands);
      if (acctResult.status === 'fulfilled') {
        setGcashAccounts(acctResult.value);
      } else {
        setGcashAccounts([]);
        handleInlineMutationError(acctResult.reason);
      }
      setOfficers(officerResult.status === 'fulfilled' ? officerResult.value : []);
      const activeBoothId = selectedBoothId || boothCands[0]?.id || '';
      if (!selectedBoothId && activeBoothId) {
        setSelectedBoothId(activeBoothId);
      }
      if (activeBoothId && (canReadStock || canReadManualOr)) {
        const [stockRows, saleRes, bookRes] = await Promise.all([
          canReadStock
            ? listAllBoothEligibleStock(chapterId, activeBoothId, stockQuery.trim() || undefined).catch(
                () => [],
              )
            : Promise.resolve([]),
          canReadStock
            ? listBoothSales(chapterId, activeBoothId, { limit: 50 }).then((r) => r.data).catch(() => [])
            : Promise.resolve([]),
          canReadManualOr
            ? listBoothManualOrBooks(chapterId, activeBoothId).then((r) => r.data).catch(() => [])
            : Promise.resolve([]),
        ]);
        if (loadGenRef.current !== gen) {
          return;
        }
        setEligibleStock(stockRows);
        setSales(saleRes);
        setBooks(bookRes);
        if (bookRes.length > 0 && (!selectedBookId || !bookRes.some((b) => b.id === selectedBookId))) {
          setSelectedBookId(bookRes[0].id);
        }
      }
    } catch (err) {
      if (loadGenRef.current === gen) {
        handleInlineMutationError(err);
      }
    }
  }, [canReadManualOr, canReadStock, chapterAccess, chapterId, handleInlineMutationError, selectedBookId, selectedBoothId, stockQuery]);

  const issuedToOfficerOptions = useMemo(
    () =>
      officers
        .filter((o) =>
          o.duties.some(
            (d) => d === 'BOOTH_CUSTODIAN' || d === 'BOOTH_CASHIER' || d === 'FINANCE',
          ),
        )
        .map((o) => ({
          id: o.user_id,
          primaryLabel: o.display_name,
          secondaryLabel: `${o.public_id} · ${o.duties.join(', ')}`,
          badge: 'Officer',
          badgeTone: 'ready' as const,
          searchText: `${o.display_name} ${o.public_id} ${o.user_id}`,
          meta: o,
        })),
    [officers],
  );

  useEffect(() => {
    void (async () => {
      await loadBoothWorkspaceData();
    })();
  }, [loadBoothWorkspaceData, refreshSignal, domainSignal]);

  const boothOptions = useMemo(
    () =>
      booths.map((b) => ({
        id: b.id,
        primaryLabel: `${b.name} (${b.reference ?? 'Draft'})`,
        secondaryLabel: `${b.status} · v${b.version}`,
        badge: b.eligible_for.includes('trading') ? 'Trading' : b.status,
        badgeTone: (b.eligible_for.includes('trading') ? 'ready' : 'warning') as 'ready' | 'warning',
        searchText: `${b.name} ${b.reference ?? ''}`,
        meta: b,
      })),
    [booths],
  );

  const gcashAccountOptions = useMemo(
    () =>
      gcashAccounts.map((acc) => ({
        id: acc.payment_account_id,
        primaryLabel: `${acc.account_code} — ${acc.label}`,
        secondaryLabel: `${acc.treasury_or_account_holder}${acc.masked_account_number ? ` · ${acc.masked_account_number}` : ''}`,
        badge: 'GCash',
        badgeTone: 'ready' as const,
        searchText: `${acc.account_code} ${acc.label} ${acc.treasury_or_account_holder}`,
        meta: acc,
      })),
    [gcashAccounts],
  );

  const cartLines = useMemo(() => Object.values(cart), [cart]);

  const cartValidation = useMemo(() => {
    const errors: string[] = [];
    const lineTotals: string[] = [];

    for (const entry of cartLines) {
      const scale = entry.item.quantity_scale;
      const units = parseScaledUnits(entry.quantity, scale);
      const maxUnits = parseScaledUnits(entry.item.eligible_quantity, scale) ?? 0n;
      if (units === null || units <= 0n) {
        errors.push(`${entry.item.sku}: enter a positive quantity at scale ${scale}.`);
        continue;
      }
      if (units > maxUnits) {
        errors.push(
          `${entry.item.sku}: requested ${entry.quantity} exceeds eligible booth custody (${entry.item.eligible_quantity}).`,
        );
      }
      const linePhp = computeBoothLineTotalPhp(entry.quantity, entry.item.event_unit_price_php, scale);
      if (linePhp) {
        lineTotals.push(linePhp);
      }
    }
    return {
      valid: cartLines.length > 0 && errors.length === 0,
      errors,
      totalPhp: sumPhpAmounts(lineTotals),
    };
  }, [cartLines]);

  function addItemToCart(item: BoothEligibleStockItem) {
    setCart((prev) => {
      const existing = prev[item.variant_id];
      const nextQty = existing
        ? stepScaledQuantity(existing.quantity, 1, item.quantity_scale)
        : stepScaledQuantity('0', 1, item.quantity_scale);
      return {
        ...prev,
        [item.variant_id]: { item, quantity: nextQty },
      };
    });
  }

  function updateCartQuantity(variantId: string, nextQuantity: string) {
    setCart((prev) => {
      const entry = prev[variantId];
      if (!entry) {
        return prev;
      }
      return { ...prev, [variantId]: { ...entry, quantity: nextQuantity } };
    });
  }

  function removeCartItem(variantId: string) {
    setCart((prev) => {
      const next = { ...prev };
      delete next[variantId];
      return next;
    });
  }

  function confirmResetCart() {
    setCart({});
    setResetConfirmOpen(false);
    setPendingSaleAttempt(null);
    setStatusMessage(
      'Unposted cart selections cleared. Committed sales and official receipts remain untouched.',
    );
  }

  function buildPaymentPayload(receivedLocalOverride?: string) {
    return {
      channel: payChannel,
      amount_php: cartValidation.totalPhp,
      payer_name: payerName.trim(),
      received_at: localDateTimeToUtcInstant(receivedLocalOverride ?? receivedAtLocal),
      payment_account_id: payChannel === 'gcash' ? gcashAccountId || null : null,
      channel_transaction_reference: payChannel === 'gcash' ? gcashRef.trim() || null : null,
    };
  }

  function buildTrack1HandoffPayload(): Stage4ToSoHandoff {
    const activeBooth = booths.find((b) => b.id === selectedBoothId) ?? null;
    const cartHandoff = cartLines.map((c) => ({
      variantId: c.item.variant_id,
      quantity: c.quantity.trim() || '1',
    }));
    const items =
      handoffVariantId && !cartHandoff.some((i) => i.variantId === handoffVariantId)
        ? [{ variantId: handoffVariantId, quantity: handoffQty.trim() || '1' }, ...cartHandoff]
        : cartHandoff;
    return {
      boothId: selectedBoothId || undefined,
      boothName: activeBooth?.name,
      searchQuery: stockQuery.trim() || undefined,
      items,
    };
  }

  async function handleSubmitLiveSale(e?: React.FormEvent, reuseActionKey?: string) {
    e?.preventDefault();
    if (writeHeld) {
      setError(new Error(writeHoldReason ?? 'Live WebSocket connection required.'));
      return;
    }
    if (!selectedBoothId || !cartValidation.valid) {
      return;
    }
    const key = reuseActionKey ?? newActionKey();
    setBusy(true);
    setError(null);
    setConflict(null);
    setReplayed(false);
    setPendingSaleAttempt({
      actionKey: key,
      operationName: 'recordBoothLiveSale',
      state: 'submitting',
    });

    try {
      const res = await recordBoothLiveSale(
        chapterId,
        selectedBoothId,
        {
          lines: cartLines.map((c) => ({
            variant_id: c.item.variant_id,
            quantity: c.quantity.trim(),
          })),
          payment: buildPaymentPayload(),
        },
        key,
      );
      setReplayed(res.replayed);
      setPendingSaleAttempt({
        actionKey: res.actionKey,
        operationName: 'recordBoothLiveSale',
        state: 'committed',
        committedSale: res.data,
      });
      setCart({});
      setStatusMessage(
        `Sale recorded! Official Receipt: ${res.data.receipt_reference} (₱${res.data.total_php}). Booth custody updated.`,
      );
      await loadBoothWorkspaceData();
    } catch (err) {
      const c = extractStage4Conflict(err);
      if (c) {
        setConflict(c);
        setPendingSaleAttempt(null);
        await loadBoothWorkspaceData();
      } else {
        setError(err);
        // Preserve pending attempt & original key for unknown/network failures
        setPendingSaleAttempt((prev) => (prev ? { ...prev, state: 'uncertain' } : null));
      }
    } finally {
      setBusy(false);
    }
  }

  async function handleSubmitManualSale(e?: React.FormEvent, reuseActionKey?: string) {
    e?.preventDefault();
    if (writeHeld) {
      setError(new Error(writeHoldReason ?? 'Live WebSocket connection required.'));
      return;
    }
    const parsedNum = Number.parseInt(manualNumber, 10);
    if (!selectedBoothId || !selectedBookId || !manualEvidence || !cartValidation.valid || !Number.isInteger(parsedNum) || parsedNum < 1) {
      return;
    }
    const key = reuseActionKey ?? newActionKey();
    setBusy(true);
    setError(null);
    setConflict(null);
    setReplayed(false);
    setPendingSaleAttempt({
      actionKey: key,
      operationName: 'recordBoothManualSale',
      state: 'submitting',
    });

    try {
      const res = await recordBoothManualSale(
        chapterId,
        selectedBoothId,
        {
          lines: cartLines.map((c) => ({
            variant_id: c.item.variant_id,
            quantity: c.quantity.trim(),
          })),
          payment: buildPaymentPayload(manualSoldAtLocal),
          manual_or_book_id: selectedBookId,
          manual_or_number: parsedNum,
          original_sold_at: localDateTimeToUtcInstant(manualSoldAtLocal),
          evidence: manualEvidence,
        },
        key,
      );
      setReplayed(res.replayed);
      setPendingSaleAttempt({
        actionKey: res.actionKey,
        operationName: 'recordBoothManualSale',
        state: 'committed',
        committedSale: res.data,
      });
      setCart({});
      setManualEvidence(null);
      setStatusMessage(
        `Delayed manual sale posted (${res.data.receipt_reference}) with zero duplicate electronic OR issued.`,
      );
      await loadBoothWorkspaceData();
    } catch (err) {
      const c = extractStage4Conflict(err);
      if (c) {
        setConflict(c);
        setPendingSaleAttempt(null);
      } else {
        setError(err);
        setPendingSaleAttempt((prev) => (prev ? { ...prev, state: 'uncertain' } : null));
      }
    } finally {
      setBusy(false);
    }
  }

  async function handlePrintSale(saleId: string) {
    try {
      const html = await printBoothSale(chapterId, selectedBoothId, saleId);
      setPrintHtmlPreview(html);
      openSandboxedPrintableHtml(html);
    } catch (err) {
      setError(err);
    }
  }

  const selectedBook = books.find((b) => b.id === selectedBookId) ?? null;

  function renderCartEditor(idPrefix: string) {
    return (
      <>
        {cartLines.length === 0 ? (
          <p className="p03-muted-copy">Select an eligible booth item to build the sale line items.</p>
        ) : (
          <div className="p04-lines-list">
            {cartLines.map(({ item, quantity }) => {
              const lineTotal = computeBoothLineTotalPhp(
                quantity,
                item.event_unit_price_php,
                item.quantity_scale,
              );
              return (
                <div key={`${idPrefix}-${item.variant_id}`} className="p04-line-card">
                  <div className="p04-line-top">
                    <strong>
                      {item.sku} — {item.name}
                    </strong>
                    <button
                      type="button"
                      className="p02-compact-btn is-subtle-danger"
                      onClick={() => removeCartItem(item.variant_id)}
                    >
                      Remove
                    </button>
                  </div>
                  <div className="s2-btn-row">
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      aria-label={`Decrease quantity for ${item.sku}`}
                      onClick={() =>
                        updateCartQuantity(
                          item.variant_id,
                          stepScaledQuantity(quantity, -1, item.quantity_scale),
                        )
                      }
                    >
                      −
                    </button>
                    <input
                      type="text"
                      inputMode="decimal"
                      className="form-control"
                      aria-label={`Quantity for ${item.sku}`}
                      value={quantity}
                      onChange={(e) => updateCartQuantity(item.variant_id, e.target.value)}
                    />
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      aria-label={`Increase quantity for ${item.sku}`}
                      onClick={() =>
                        updateCartQuantity(
                          item.variant_id,
                          stepScaledQuantity(quantity, 1, item.quantity_scale),
                        )
                      }
                    >
                      +
                    </button>
                    <span className="p03-version-pill">
                      @ ₱{item.event_unit_price_php} = ₱{lineTotal ?? 'Invalid'}
                    </span>
                  </div>
                </div>
              );
            })}
          </div>
        )}

        {cartValidation.errors.length > 0 && (
          <div className="s2-inline-alert is-danger" role="alert">
            {cartValidation.errors.map((errText, i) => (
              <div key={i}>{errText}</div>
            ))}
          </div>
        )}
      </>
    );
  }

  function renderPaymentControls(idPrefix: string, includeReceivedTime: boolean) {
    return (
      <>
        <div className="p03-two-col">
          <label className="form-group">
            <span className="form-label">Payment Channel</span>
            <select
              className="form-control"
              value={payChannel}
              onChange={(e) => setPayChannel(e.target.value as PaymentChannel)}
            >
              <option value="cash">Cash in Booth Drawer</option>
              <option value="gcash">Official Chapter GCash</option>
            </select>
          </label>
          <label className="form-group">
            <span className="form-label">Payer Name</span>
            <input
              type="text"
              required
              className="form-control"
              value={payerName}
              onChange={(e) => setPayerName(e.target.value)}
            />
          </label>
        </div>

        {includeReceivedTime && (
          <label className="form-group">
            <span className="form-label">Actual Receipt Time (Asia/Manila)</span>
            <input
              type="datetime-local"
              className="form-control"
              value={receivedAtLocal}
              onChange={(e) => setReceivedAtLocal(e.target.value)}
            />
          </label>
        )}

        {payChannel === 'gcash' && (
          <div className="p03-two-col">
            <SearchableRecordPicker
              id={`${idPrefix}-gcash-account`}
              label="Official Chapter GCash Account"
              options={gcashAccountOptions}
              valueId={gcashAccountId}
              onSelect={(opt) => setGcashAccountId(opt?.id ?? '')}
              placeholder="Select verified GCash treasury account"
            />
            <label className="form-group">
              <span className="form-label">GCash Transaction Reference</span>
              <input
                type="text"
                required
                className="form-control"
                value={gcashRef}
                onChange={(e) => setGcashRef(e.target.value)}
                placeholder="Unique account transaction ref"
              />
            </label>
          </div>
        )}
      </>
    );
  }

  return (
    <main className="p03-workspace-shell" data-testid="booth-pos-manual-workspace">
      <div className="p03-workspace-inner">
        <div className="p03-header-nav-row">
          <NavFlowHeader
            headingId="booth-pos-manual-heading"
            title="Booth Trading POS & Manual Outage Control"
            subtitle="S-15 / S-16 — Sell eligible booth custody with exact variant scale precision, verified cash/official GCash, Track 1 handoff for out-of-stock requests, and manual OR entry."
            onBack={onBackToDashboard}
          />
          {onNavigateTab &&
            (canEnterWorkflowTab(chapterAccess, 'sales_buyers_orders', chapterId) === 'allowed' ||
              (selectedBoothId &&
                canEnterWorkflowTab(chapterAccess, 'booth_closeout_adj', chapterId) === 'allowed')) && (
              <div className="s2-btn-row">
                {canEnterWorkflowTab(chapterAccess, 'sales_buyers_orders', chapterId) === 'allowed' && (
                  <button
                    type="button"
                    className="btn-batcave-secondary p02-compact-btn"
                    onClick={() => onNavigateTab('sales_buyers_orders', { soHandoff: buildTrack1HandoffPayload() })}
                  >
                    Route Out-of-Stock / Custom to Track 1 SO →
                  </button>
                )}
                {selectedBoothId &&
                  canEnterWorkflowTab(chapterAccess, 'booth_closeout_adj', chapterId) === 'allowed' && (
                    <button
                      type="button"
                      className="btn-batcave-primary p02-compact-btn"
                      onClick={() => onNavigateTab('booth_closeout_adj', { boothId: selectedBoothId })}
                    >
                      Booth Close-out →
                    </button>
                  )}
              </div>
            )}
        </div>

        <OperationBanner
          error={error}
          statusMessage={statusMessage}
          replayed={replayed}
          onDismiss={() => setStatusMessage(null)}
        />

        <Stage4RealtimeStatusBanner realtimeStatus={realtimeStatus} onResync={onResyncRealtime} />

        {onNavigateTab &&
          canEnterWorkflowTab(chapterAccess, 'sales_buyers_orders', chapterId) === 'allowed' && (
            <div className="s2-panel p03-two-col">
            <SearchableRecordPicker
              id="booth-pos-track1-handoff-variant"
              label="Out-of-Stock / Custom Item for Track 1 SO Handoff (optional)"
              options={candidates.variantOptions}
              valueId={handoffVariantId}
              onSelect={(opt) => setHandoffVariantId(opt?.id ?? '')}
              placeholder="Pick variant to prefill Track 1 SO..."
            />
            <label className="form-group">
              <span className="form-label">Requested Handoff Qty</span>
              <input
                type="text"
                className="form-control"
                value={handoffQty}
                onChange={(e) => setHandoffQty(e.target.value)}
              />
            </label>
            </div>
          )}

        {pendingSaleAttempt?.state === 'uncertain' && (
          <div className="s2-inline-alert is-warning" role="alert">
            <div className="p03-card-header-row">
              <div>
                <strong>Uncertain Outcome ({pendingSaleAttempt.operationName}):</strong> Verify the receipt below or retry with the same idempotency key (<code>{pendingSaleAttempt.actionKey}</code>) so duplicate ORs cannot be created.
              </div>
              {(pendingSaleAttempt.operationName === 'recordBoothLiveSale' ||
                pendingSaleAttempt.operationName === 'recordBoothManualSale') && (
                <button
                  type="button"
                  className="btn-batcave-primary p02-compact-btn"
                  disabled={
                    busy ||
                    writeHeld ||
                    !isActionPermitted(
                      chapterAccess,
                      pendingSaleAttempt.operationName === 'recordBoothLiveSale'
                        ? 'booth_sales.record'
                        : 'booth_manual_or.record_sale',
                    )
                  }
                  title={
                    actionBlockReason(
                      chapterAccess,
                      pendingSaleAttempt.operationName === 'recordBoothLiveSale'
                        ? 'booth_sales.record'
                        : 'booth_manual_or.record_sale',
                    ) ??
                    writeHoldReason ??
                    undefined
                  }
                  onClick={() => {
                    if (pendingSaleAttempt.operationName === 'recordBoothLiveSale') {
                      void handleSubmitLiveSale(undefined, pendingSaleAttempt.actionKey);
                    } else {
                      void handleSubmitManualSale(undefined, pendingSaleAttempt.actionKey);
                    }
                  }}
                >
                  Retry Same Key
                </button>
              )}
            </div>
          </div>
        )}

        <Stage4ConflictAlert
          conflict={conflict}
          onSyncLatest={() => {
            setConflict(null);
            void loadBoothWorkspaceData();
          }}
        />

        <section className="p03-card surface-card form-stack">
          <div className="p03-two-col">
            <SearchableRecordPicker
              id="booth-pos-booth"
              label="Active Booth Event"
              options={boothOptions}
              valueId={selectedBoothId}
              onSelect={(opt) => {
                setSelectedBoothId(opt?.id ?? '');
                setSelectedBookId('');
                setBooks([]);
                setEligibleStock([]);
                setSales([]);
                setManualEvidence(null);
                setVoidEvidence(null);
                setMissingEvidence(null);
                setPendingSaleAttempt(null);
                setCart({});
              }}
              placeholder="Choose booth to trade or enter manual sales"
            />
            <div className="p03-filter-pill-bar" role="tablist" aria-label="Booth POS and manual OR views">
              {[
                { id: 'pos', label: 'S-15 Live POS Cart' },
                { id: 'manual_or', label: `S-16 Manual OR (${books.length})` },
                { id: 'sales', label: `Committed Sales (${sales.length})` },
              ].map((t) => (
                <button
                  key={t.id}
                  type="button"
                  role="tab"
                  aria-selected={section === t.id}
                  className={`p03-filter-pill ${section === t.id ? 'is-active' : ''}`}
                  onClick={() => setSection(t.id as typeof section)}
                >
                  {t.label}
                </button>
              ))}
            </div>
          </div>

          {pendingSaleAttempt?.state === 'uncertain' && (
            <div className="s2-inline-alert is-warning" role="alert">
              <strong>Uncertain Sale Outcome:</strong> Repeat submission is locked while checking
              receipt for action key <code>{pendingSaleAttempt.actionKey}</code>. Do not submit a
              duplicate cart until recovery confirms status.
            </div>
          )}

          {pendingSaleAttempt?.state === 'committed' && pendingSaleAttempt.committedSale && (
            <div className="s2-inline-alert is-ready" role="status">
              <div className="p03-card-header-row">
                <div>
                  <strong>Committed Receipt: {pendingSaleAttempt.committedSale.receipt_reference}</strong>{' '}
                  · ₱{pendingSaleAttempt.committedSale.total_php} ({pendingSaleAttempt.committedSale.entry_mode})
                </div>
                <button
                  type="button"
                  className="btn-batcave-secondary p02-compact-btn"
                  onClick={() => void handlePrintSale(pendingSaleAttempt.committedSale!.id)}
                >
                  Print OR HTML
                </button>
              </div>
            </div>
          )}

          {section === 'pos' && (
            <div className="p02-members-grid">
              {/* Eligible Booth Stock Catalog */}
              <div className="s2-panel form-stack">
                <div className="p03-card-header-row">
                  <div>
                    <h3 className="s2-panel-title">Eligible Booth Stock (BOOTH · USABLE)</h3>
                    <p className="s2-panel-sub">
                      Held, damaged, quarantined, donor-restricted, and other-event lots are excluded server-side.
                    </p>
                  </div>
                </div>
                <label className="form-group">
                  <span className="form-label">Filter Eligible Event Stock</span>
                  <input
                    type="search"
                    className="form-control"
                    value={stockQuery}
                    onChange={(e) => setStockQuery(e.target.value)}
                    placeholder="Search by SKU or product name..."
                  />
                </label>

                {eligibleStock.length === 0 ? (
                  <div className="s2-inline-alert is-info">
                    No eligible booth stock available for this booth.{' '}
                    {onNavigateTab &&
                      canEnterWorkflowTab(chapterAccess, 'sales_buyers_orders', chapterId) === 'allowed' && (
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          onClick={() => onNavigateTab('sales_buyers_orders', { soHandoff: buildTrack1HandoffPayload() })}
                        >
                          Create Track 1 Sales Order Instead
                        </button>
                      )}
                  </div>
                ) : (
                  <div className="p03-history-list">
                    {eligibleStock.map((item) => (
                      <article key={item.variant_id} className="p03-history-card">
                        <div className="p03-history-head">
                          <div className="p03-history-title-group">
                            <strong>{item.sku}</strong> — {item.name}
                            <span className="p03-version-pill">₱{item.event_unit_price_php}</span>
                            <span className="s2-badge is-ready">
                              Avail: {item.eligible_quantity} (scale {item.quantity_scale})
                            </span>
                          </div>
                          <button
                            type="button"
                            className="btn-batcave-primary p02-compact-btn"
                            onClick={() => addItemToCart(item)}
                          >
                            + Add to Cart
                          </button>
                        </div>
                      </article>
                    ))}
                  </div>
                )}
              </div>

              {/* Cart + Payment Review */}
              <form className="s2-panel form-stack" onSubmit={(e) => void handleSubmitLiveSale(e)}>
                <div className="p03-card-header-row">
                  <h3 className="s2-panel-title">Live Sale Cart ({cartLines.length})</h3>
                  {cartLines.length > 0 && (
                    <button
                      type="button"
                      className="btn-batcave-secondary p02-compact-btn"
                      onClick={() => setResetConfirmOpen(true)}
                    >
                      Reset Unposted Cart
                    </button>
                  )}
                </div>

                {resetConfirmOpen && (
                  <div className="s2-inline-alert is-warning" role="alert">
                    <span>
                      Clear all unposted cart items? Committed sales and issued ORs cannot be undone by cart reset.
                    </span>
                    <div className="s2-btn-row">
                      <button
                        type="button"
                        className="btn-batcave-primary p02-compact-btn"
                        onClick={confirmResetCart}
                      >
                        Confirm Clear Cart
                      </button>
                      <button
                        type="button"
                        className="btn-batcave-secondary p02-compact-btn"
                        onClick={() => setResetConfirmOpen(false)}
                      >
                        Keep Cart
                      </button>
                    </div>
                  </div>
                )}

                {renderCartEditor('pos')}

                <div className="s3-metric-strip">
                  <div className="s2-panel">
                    <span className="form-label">Computed Sale Total</span>
                    <strong className="s2-mono-pill">₱{cartValidation.totalPhp}</strong>
                  </div>
                  <div className="s2-panel">
                    <span className="form-label">Track 2 Scope</span>
                    <span>Immediate OR · Zero SO/SI/DR</span>
                  </div>
                </div>

                {renderPaymentControls('booth-pos', true)}

                <button
                  type="submit"
                  className="btn-batcave-primary"
                  disabled={
                    busy ||
                    writeHeld ||
                    !canRecordSale ||
                    !selectedBoothId ||
                    !cartValidation.valid ||
                    pendingSaleAttempt?.state === 'uncertain' ||
                    (payChannel === 'gcash' && (!gcashAccountId || !gcashRef.trim()))
                  }
                  title={actionBlockReason(chapterAccess, 'booth_sales.record') ?? writeHoldReason ?? undefined}
                >
                  Confirm Payment &amp; Issue Live Booth OR (₱{cartValidation.totalPhp})
                </button>
              </form>
            </div>
          )}

          {section === 'manual_or' && selectedBoothId && (
            <div className="form-stack">
              <div className="p02-members-grid">
                {/* Allocate & Reconcile Booklets */}
                <div className="s2-panel form-stack">
                  <h3 className="s2-panel-title">Allocate Manual OR Booklet (Outage Control)</h3>
                  <div className="p03-two-col">
                    <label className="form-group">
                      <span className="form-label">Series Prefix</span>
                      <input
                        type="text"
                        className="form-control"
                        value={bookPrefix}
                        onChange={(e) => setBookPrefix(e.target.value)}
                      />
                    </label>
                    <SearchableRecordPicker
                      id="manual-or-issued-to-officer"
                      label="Issued To Custodian / Cashier / Finance"
                      options={issuedToOfficerOptions}
                      valueId={issuedToUserId}
                      onSelect={(opt) => setIssuedToUserId(opt?.id ?? '')}
                      placeholder="Select booth custodian, cashier, or finance officer"
                    />
                  </div>
                  <div className="p03-two-col">
                    <label className="form-group">
                      <span className="form-label">Start #</span>
                      <input
                        type="number"
                        className="form-control"
                        value={bookStart}
                        onChange={(e) => setBookStart(e.target.value)}
                      />
                    </label>
                    <label className="form-group">
                      <span className="form-label">End #</span>
                      <input
                        type="number"
                        className="form-control"
                        value={bookEnd}
                        onChange={(e) => setBookEnd(e.target.value)}
                      />
                    </label>
                  </div>
                  <button
                    type="button"
                    className="btn-batcave-primary p02-compact-btn"
                    disabled={
                      busy ||
                      writeHeld ||
                      !canAllocateBook ||
                      !bookPrefix.trim() ||
                      !issuedToUserId.trim() ||
                      !Number.isInteger(Number.parseInt(bookStart, 10)) ||
                      !Number.isInteger(Number.parseInt(bookEnd, 10)) ||
                      Number.parseInt(bookEnd, 10) < Number.parseInt(bookStart, 10)
                    }
                    title={actionBlockReason(chapterAccess, 'booth_manual_or.allocate') ?? writeHoldReason ?? undefined}
                    onClick={() => {
                      if (writeHeld) {
                        setError(new Error(writeHoldReason ?? 'Live WebSocket connection required.'));
                        return;
                      }
                      const key = newActionKey();
                      setBusy(true);
                      setReplayed(false);
                      setPendingSaleAttempt({
                        actionKey: key,
                        operationName: 'allocateBoothManualOrBook',
                        state: 'submitting',
                      });
                      void allocateBoothManualOrBook(
                        chapterId,
                        selectedBoothId,
                        {
                          series_prefix: bookPrefix.trim(),
                          start_number: Number.parseInt(bookStart, 10),
                          end_number: Number.parseInt(bookEnd, 10),
                          issued_to_user_id: issuedToUserId.trim(),
                        },
                        key,
                      )
                        .then((r) => {
                          setReplayed(r.replayed);
                          setPendingSaleAttempt({
                            actionKey: r.actionKey,
                            operationName: 'allocateBoothManualOrBook',
                            state: 'committed',
                          });
                          setStatusMessage(`Manual booklet ${r.data.series_prefix} (${r.data.start_number}–${r.data.end_number}) allocated.`);
                          setSelectedBookId(r.data.id);
                          setManualEvidence(null);
                          setVoidEvidence(null);
                          setMissingEvidence(null);
                          return loadBoothWorkspaceData();
                        })
                        .catch((err) => {
                          handleInlineMutationError(err);
                          setPendingSaleAttempt((prev) => (prev ? { ...prev, state: 'uncertain' } : null));
                        })
                        .finally(() => setBusy(false));
                    }}
                  >
                    Allocate Booklet Range
                  </button>

                  {books.length > 0 && (
                    <div className="form-stack">
                      <label className="form-group">
                        <span className="form-label">Active Booklet</span>
                        <select
                          className="form-control"
                          value={selectedBookId}
                          onChange={(e) => {
                            setSelectedBookId(e.target.value);
                            setManualEvidence(null);
                            setVoidEvidence(null);
                            setMissingEvidence(null);
                          }}
                        >
                          {books.map((b) => (
                            <option key={b.id} value={b.id}>
                              {b.series_prefix} [{b.start_number}..{b.end_number}] · v{b.version}
                            </option>
                          ))}
                        </select>
                      </label>
                      {selectedBook && (
                        <div className="s2-panel">
                          <div>Used: {selectedBook.used_numbers.join(', ') || 'None'}</div>
                          <div>
                            Voided: {selectedBook.voided_receipts.map((v) => v.manual_or_number).join(', ') || 'None'}
                          </div>
                          <div>
                            Missing (blocks closure):{' '}
                            <strong className={selectedBook.missing_numbers.length > 0 ? 'is-danger' : ''}>
                              {selectedBook.missing_numbers.join(', ') || 'None'}
                            </strong>
                          </div>
                        </div>
                      )}
                    </div>
                  )}
                </div>

                {/* Delayed Manual Sale + Void + Reconcile */}
                <div className="s2-panel form-stack">
                  <h3 className="s2-panel-title">Enter Manual Outage Sale (Items, Payment &amp; Paper OR)</h3>
                  <form className="form-stack" onSubmit={(e) => void handleSubmitManualSale(e)}>
                    <SearchableRecordPicker
                      id="manual-or-add-item"
                      label="Add Eligible Booth Item to Manual Sale"
                      options={eligibleStock.map((item) => ({
                        id: item.variant_id,
                        primaryLabel: `${item.sku} — ${item.name} (₱${item.event_unit_price_php})`,
                        secondaryLabel: `Avail: ${item.eligible_quantity} · scale ${item.quantity_scale}`,
                        badge: 'Eligible',
                        badgeTone: 'ready' as const,
                        searchText: `${item.sku} ${item.name} ${item.variant_id}`,
                        meta: item,
                      }))}
                      valueId=""
                      onSelect={(opt) => {
                        if (opt?.meta) {
                          addItemToCart(opt.meta);
                        }
                      }}
                      placeholder="Pick item sold during outage to add..."
                    />
                    {renderCartEditor('manual')}
                    <div className="s3-metric-strip">
                      <div className="s2-panel">
                        <span className="form-label">Manual Sale Total</span>
                        <strong className="s2-mono-pill">₱{cartValidation.totalPhp}</strong>
                      </div>
                      <div className="s2-panel">
                        <span className="form-label">Outage Rule</span>
                        <span>Zero Electronic OR Issued</span>
                      </div>
                    </div>
                    {renderPaymentControls('booth-manual-or', false)}
                    <div className="p03-two-col">
                      <label className="form-group">
                        <span className="form-label">Original Manual OR #</span>
                        <input
                          type="number"
                          className="form-control"
                          value={manualNumber}
                          onChange={(e) => setManualNumber(e.target.value)}
                        />
                      </label>
                      <label className="form-group">
                        <span className="form-label">Original Sold At (Asia/Manila)</span>
                        <input
                          type="datetime-local"
                          className="form-control"
                          value={manualSoldAtLocal}
                          onChange={(e) => setManualSoldAtLocal(e.target.value)}
                        />
                      </label>
                    </div>
                    <Stage2EvidenceUploader
                      chapterId={chapterId}
                      purpose="booth_manual_or"
                      recordId={selectedBookId}
                      recordLabel={`Manual OR #${manualNumber}`}
                      selectedBinding={manualEvidence}
                      onSelectBinding={setManualEvidence}
                      disabled={!selectedBookId || !canRecordManualSale}
                      reloadToken={evidenceSignal}
                    />
                    <button
                      type="submit"
                      className="btn-batcave-primary"
                      disabled={
                        busy ||
                        writeHeld ||
                        !canRecordManualSale ||
                        !selectedBookId ||
                        !manualEvidence ||
                        !cartValidation.valid ||
                        !Number.isInteger(Number.parseInt(manualNumber, 10)) ||
                        Number.parseInt(manualNumber, 10) < 1 ||
                        pendingSaleAttempt?.state === 'uncertain' ||
                        (payChannel === 'gcash' && (!gcashAccountId || !gcashRef.trim()))
                      }
                      title={actionBlockReason(chapterAccess, 'booth_manual_or.record_sale') ?? writeHoldReason ?? undefined}
                    >
                      Post Delayed Manual Sale (No Second Electronic OR · ₱{cartValidation.totalPhp})
                    </button>
                  </form>

                  {selectedBook && (
                    <details className="s2-panel">
                      <summary className="s2-panel-title">Void Spoiled Slip or Reconcile Tail / Missing</summary>
                      <div className="form-stack">
                        <div className="p03-two-col">
                          <label className="form-group">
                            <span className="form-label">Void Slip #</span>
                            <input
                              type="number"
                              className="form-control"
                              value={voidOrNumber}
                              onChange={(e) => setVoidOrNumber(e.target.value)}
                            />
                          </label>
                          <label className="form-group">
                            <span className="form-label">Void Reason</span>
                            <input
                              type="text"
                              className="form-control"
                              value={voidReason}
                              onChange={(e) => setVoidReason(e.target.value)}
                            />
                          </label>
                        </div>
                        <Stage2EvidenceUploader
                          chapterId={chapterId}
                          purpose="booth_manual_or"
                          recordId={selectedBook.id}
                          recordLabel={`Void Slip #${voidOrNumber}`}
                          selectedBinding={voidEvidence}
                          onSelectBinding={setVoidEvidence}
                          reloadToken={evidenceSignal}
                        />
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={
                            busy ||
                            writeHeld ||
                            !canManageBook ||
                            !voidEvidence ||
                            !voidReason.trim() ||
                            !Number.isInteger(Number.parseInt(voidOrNumber, 10))
                          }
                          title={actionBlockReason(chapterAccess, 'booth_manual_or.manage') ?? writeHoldReason ?? undefined}
                          onClick={() => {
                            if (writeHeld) {
                              setError(new Error(writeHoldReason ?? 'Live WebSocket connection required.'));
                              return;
                            }
                            const key = newActionKey();
                            setBusy(true);
                            setPendingSaleAttempt({
                              actionKey: key,
                              operationName: 'voidBoothManualOrReceipt',
                              state: 'submitting',
                            });
                            void voidBoothManualOrReceipt(
                              chapterId,
                              selectedBoothId,
                              selectedBook.id,
                              {
                                expected_version: selectedBook.version,
                                manual_or_number: Number.parseInt(voidOrNumber, 10),
                                reason: voidReason.trim(),
                                evidence: voidEvidence!,
                              },
                              key,
                            )
                              .then((res) => {
                                setReplayed(res.replayed);
                                setPendingSaleAttempt({
                                  actionKey: res.actionKey,
                                  operationName: 'voidBoothManualOrReceipt',
                                  state: 'committed',
                                });
                                setVoidEvidence(null);
                                setStatusMessage(`Manual OR #${voidOrNumber} marked voided.`);
                                return loadBoothWorkspaceData();
                              })
                              .catch((err) => {
                                handleInlineMutationError(err);
                                setPendingSaleAttempt((prev) => (prev ? { ...prev, state: 'uncertain' } : null));
                              })
                              .finally(() => setBusy(false));
                          }}
                        >
                          Record Spoiled / Voided Slip
                        </button>

                        <hr />
                        <label className="form-group">
                          <span className="form-label">
                            <input
                              type="checkbox"
                              checked={tailAllUsed}
                              onChange={(e) => setTailAllUsed(e.target.checked)}
                            />{' '}
                            All slips used (no unused tail)
                          </span>
                        </label>
                        {!tailAllUsed && (
                          <label className="form-group">
                            <span className="form-label">First Returned Unused #</span>
                            <input
                              type="number"
                              className="form-control"
                              value={firstUnusedNumber}
                              onChange={(e) => setFirstUnusedNumber(e.target.value)}
                            />
                          </label>
                        )}
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          disabled={
                            busy ||
                            writeHeld ||
                            !canReconcileBook ||
                            (!tailAllUsed && !Number.isInteger(Number.parseInt(firstUnusedNumber, 10)))
                          }
                          title={actionBlockReason(chapterAccess, 'booth_manual_or.reconcile') ?? writeHoldReason ?? undefined}
                          onClick={() => {
                            if (writeHeld) {
                              setError(new Error(writeHoldReason ?? 'Live WebSocket connection required.'));
                              return;
                            }
                            const key = newActionKey();
                            setBusy(true);
                            setPendingSaleAttempt({
                              actionKey: key,
                              operationName: 'reconcileBoothManualOrBook',
                              state: 'submitting',
                            });
                            void reconcileBoothManualOrBook(
                              chapterId,
                              selectedBoothId,
                              selectedBook.id,
                              {
                                expected_version: selectedBook.version,
                                action: 'verify_tail',
                                tail: tailAllUsed
                                  ? { all_used: true, first_unused_number: null }
                                  : {
                                      all_used: false,
                                      first_unused_number: Number.parseInt(firstUnusedNumber, 10),
                                    },
                              },
                              key,
                            )
                              .then((res) => {
                                setReplayed(res.replayed);
                                setPendingSaleAttempt({
                                  actionKey: res.actionKey,
                                  operationName: 'reconcileBoothManualOrBook',
                                  state: 'committed',
                                });
                                setStatusMessage('Unused manual OR tail verified.');
                                return loadBoothWorkspaceData();
                              })
                              .catch((err) => {
                                handleInlineMutationError(err);
                                setPendingSaleAttempt((prev) => (prev ? { ...prev, state: 'uncertain' } : null));
                              })
                              .finally(() => setBusy(false));
                          }}
                        >
                          Verify Returned Unused Tail
                        </button>

                        <div className="p03-two-col">
                          <label className="form-group">
                            <span className="form-label">Missing # to Resolve</span>
                            <input
                              type="number"
                              className="form-control"
                              value={missingOrNumber}
                              onChange={(e) => setMissingOrNumber(e.target.value)}
                            />
                          </label>
                          <label className="form-group">
                            <span className="form-label">Investigation / Finance Resolution Reason</span>
                            <input
                              type="text"
                              className="form-control"
                              value={missingReason}
                              onChange={(e) => setMissingReason(e.target.value)}
                            />
                          </label>
                        </div>
                        <Stage2EvidenceUploader
                          chapterId={chapterId}
                          purpose="booth_manual_or"
                          recordId={selectedBook.id}
                          recordLabel={`Missing Exception #${missingOrNumber}`}
                          selectedBinding={missingEvidence}
                          onSelectBinding={setMissingEvidence}
                          reloadToken={evidenceSignal}
                        />
                        <button
                          type="button"
                          className="btn-batcave-primary p02-compact-btn"
                          disabled={
                            busy ||
                            writeHeld ||
                            !canReconcileBook ||
                            !missingEvidence ||
                            !missingReason.trim() ||
                            !Number.isInteger(Number.parseInt(missingOrNumber, 10))
                          }
                          title={actionBlockReason(chapterAccess, 'booth_manual_or.reconcile') ?? writeHoldReason ?? undefined}
                          onClick={() => {
                            if (writeHeld) {
                              setError(new Error(writeHoldReason ?? 'Live WebSocket connection required.'));
                              return;
                            }
                            const key = newActionKey();
                            setBusy(true);
                            setPendingSaleAttempt({
                              actionKey: key,
                              operationName: 'reconcileBoothManualOrBook',
                              state: 'submitting',
                            });
                            void reconcileBoothManualOrBook(
                              chapterId,
                              selectedBoothId,
                              selectedBook.id,
                              {
                                expected_version: selectedBook.version,
                                action: 'resolve_missing',
                                manual_or_number: Number.parseInt(missingOrNumber, 10),
                                reason: missingReason.trim(),
                                evidence: missingEvidence!,
                              },
                              key,
                            )
                              .then((res) => {
                                setReplayed(res.replayed);
                                setPendingSaleAttempt({
                                  actionKey: res.actionKey,
                                  operationName: 'reconcileBoothManualOrBook',
                                  state: 'committed',
                                });
                                setMissingEvidence(null);
                                setStatusMessage(`Missing slip #${missingOrNumber} independently resolved.`);
                                return loadBoothWorkspaceData();
                              })
                              .catch((err) => {
                                handleInlineMutationError(err);
                                setPendingSaleAttempt((prev) => (prev ? { ...prev, state: 'uncertain' } : null));
                              })
                              .finally(() => setBusy(false));
                          }}
                        >
                          Resolve Missing Receipt Exception
                        </button>
                      </div>
                    </details>
                  )}
                </div>
              </div>
            </div>
          )}

          {section === 'sales' && (
            <div className="s2-table-wrap">
              <table className="s2-table">
                <thead>
                  <tr>
                    <th>Receipt Ref</th>
                    <th>Mode / e-OR</th>
                    <th>Channel</th>
                    <th>Total (PHP)</th>
                    <th>Original Sold At</th>
                    <th>Server Entered At</th>
                    <th>Print</th>
                  </tr>
                </thead>
                <tbody>
                  {sales.map((s) => (
                    <tr key={s.id}>
                      <td className="s2-mono-pill">{s.receipt_reference}</td>
                      <td>
                        <span className="s2-badge is-neutral">{s.entry_mode}</span> ·{' '}
                        {s.electronic_or_issued ? 'e-OR issued' : `Manual #${s.manual_or_number}`}
                      </td>
                      <td>
                        {s.payment.channel}
                        {s.payment.channel_transaction_reference
                          ? ` (${s.payment.channel_transaction_reference})`
                          : ''}
                      </td>
                      <td className="s2-mono-pill">₱{s.total_php}</td>
                      <td>{formatManilaTime(s.original_sold_at)}</td>
                      <td>{formatManilaTime(s.entered_at)}</td>
                      <td>
                        <button
                          type="button"
                          className="btn-batcave-secondary p02-compact-btn"
                          onClick={() => void handlePrintSale(s.id)}
                        >
                          Print
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          {printHtmlPreview && (
            <div className="s2-panel">
              <div className="p03-card-header-row">
                <h4 className="s2-panel-title">Receipt Printable HTML Preview</h4>
                <button
                  type="button"
                  className="btn-batcave-secondary p02-compact-btn"
                  onClick={() => setPrintHtmlPreview(null)}
                >
                  Close
                </button>
              </div>
              <iframe
                title="Booth sale printable preview"
                sandbox=""
                srcDoc={printHtmlPreview}
                className="s2-print-frame"
              />
            </div>
          )}
        </section>

        <Stage4OperationRecoveryPanel
          chapterId={chapterId}
          domain="booth"
          defaultOperationName={pendingSaleAttempt?.operationName ?? 'recordBoothLiveSale'}
          lastActionKey={pendingSaleAttempt?.actionKey ?? null}
          onRecovered={(receipt) => {
            const r = receipt as { result?: BoothSale };
            if (r.result && 'receipt_reference' in r.result) {
              setPendingSaleAttempt((prev) =>
                prev ? { ...prev, state: 'committed', committedSale: r.result } : null,
              );
            }
          }}
        />
      </div>
    </main>
  );
}
