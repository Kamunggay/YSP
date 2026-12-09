import { useCallback, useEffect, useRef, useState } from 'react';
import { ChevronRight, Home, Menu, PanelLeftOpen } from 'lucide-react';
import {
  apiGet,
  apiMutate,
  ContractApiError,
  isAuthInvalidationError,
  setOnAccessDeniedHandler,
} from './api/client.ts';
import { createReadQueue } from './api/readQueue.ts';
import type {
  ChapterAccessSnapshot,
  ChapterContext,
  ChapterMembership,
  SessionProjection,
  Stage1EventNotice,
  WorkspaceTab,
} from './api/types.ts';
import { AuthGate } from './components/AuthGate.tsx';
import { BatCaveShell } from './components/BatCaveShell.tsx';
import { useBatCaveToast } from './components/batcaveToast.ts';
import { OperationBanner } from './components/OperationBanner.tsx';
import { RequirePermission } from './components/RequirePermission.tsx';
import { S02Dashboard } from './components/S02Dashboard.tsx';
import { WorkspaceSidebar } from './components/WorkspaceSidebar.tsx';
import {
  getWorkflowByTab,
  NAV_GROUP_META,
  normalizeAppPath,
  resolvePathname,
  type ResolvedRouteTarget,
} from './routing/workflowRegistry.ts';
import { getRefreshDomainsForNotice } from './realtime/stage2NoticeRouter.ts';
import type { Stage2RefreshDomain } from './realtime/stage2NoticeRouter.ts';
import { getStage3RefreshDomainsForNotice } from './realtime/stage3NoticeRouter.ts';
import type { Stage3RefreshDomain } from './realtime/stage3NoticeRouter.ts';
import type { Stage4ToSoHandoff } from './api/stage4Types.ts';
import type { Stage4RefreshDomain } from './realtime/stage4NoticeRouter.ts';
import { Stage1ReverbClient, type RealtimeStatus } from './realtime/reverbClient.ts';
import { memoryDraftStore, type MemoryDraftEntry } from './state/memoryDraftStore.ts';
import { getInitialSoundsEnabled, playClickPen, playOutageSwitch } from './theme/batcaveAudio.ts';
import { ActualIssueWorkspace } from './workspaces/ActualIssueWorkspace.tsx';
import { CatalogueWorkspace } from './workspaces/CatalogueWorkspace.tsx';
import { OpeningBaselineWorkspace } from './workspaces/OpeningBaselineWorkspace.tsx';
import { PaperEvidenceWorkspace } from './workspaces/PaperEvidenceWorkspace.tsx';
import { QuotationPurchaseOrderWorkspace } from './workspaces/QuotationPurchaseOrderWorkspace.tsx';
import { ReceivingDiscrepancyHoldWorkspace } from './workspaces/ReceivingDiscrepancyHoldWorkspace.tsx';
import { ReplenishmentRepfWorkspace } from './workspaces/ReplenishmentRepfWorkspace.tsx';
import { RequisitionWorkspace } from './workspaces/RequisitionWorkspace.tsx';
import { ReservationAndHoldWorkspace } from './workspaces/ReservationAndHoldWorkspace.tsx';
import { SalesCustomerReleaseReportWorkspace } from './workspaces/SalesCustomerReleaseReportWorkspace.tsx';
import { SalesFinanceClocksWorkspace } from './workspaces/SalesFinanceClocksWorkspace.tsx';
import { SalesOrdersBuyersWorkspace } from './workspaces/SalesOrdersBuyersWorkspace.tsx';
import { BoothSetupCheckoutWorkspace } from './workspaces/BoothSetupCheckoutWorkspace.tsx';
import { BoothPosManualWorkspace } from './workspaces/BoothPosManualWorkspace.tsx';
import { BoothCloseoutAdjWorkspace } from './workspaces/BoothCloseoutAdjWorkspace.tsx';
import { Stage4AlertsReportsWorkspace } from './workspaces/Stage4AlertsReportsWorkspace.tsx';
import { Stage2AlertsReportsWorkspace } from './workspaces/Stage2AlertsReportsWorkspace.tsx';
import { DonationRestrictionWorkspace } from './workspaces/DonationRestrictionWorkspace.tsx';
import { StockWorkspace } from './workspaces/StockWorkspace.tsx';
import { stage2EvidenceStore } from './state/stage2EvidenceStore.ts';

export function App() {
  const [sidebarCollapsed, setSidebarCollapsed] = useState(false);
  const [mobileNavOpen, setMobileNavOpen] = useState(false);
  const [soundEnabled, setSoundEnabled] = useState<boolean>(() => getInitialSoundsEnabled());
  const { toast, isExiting, showToast, dismissToast } = useBatCaveToast();

  const [session, setSession] = useState<SessionProjection | null>(null);
  const [sessionBooting, setSessionBooting] = useState(true);
  const [globalError, setGlobalError] = useState<unknown>(null);

  const [memberships, setMemberships] = useState<ChapterMembership[]>([]);
  const [membershipCursor, setMembershipCursor] = useState<string | null>(null);
  const [selectedChapterId, setSelectedChapterId] = useState<string | null>(null);
  const selectedChapterIdRef = useRef<string | null>(null);
  const setChapterSelection = useCallback((chapterId: string | null) => {
    selectedChapterIdRef.current = chapterId;
    setSelectedChapterId(chapterId);
  }, []);
  const [chapterContext, setChapterContext] = useState<ChapterContext | null>(null);
  const [chapterAccess, setChapterAccess] = useState<ChapterAccessSnapshot | null>(null);
  const [stage2DeepLink, setStage2DeepLink] = useState<{
    repfId?: string;
    poId?: string;
    daId?: string;
  }>({});
  const [stage3DeepLink, setStage3DeepLink] = useState<{
    buyerId?: string;
    soId?: string;
    paymentId?: string;
    releaseId?: string;
    soHandoff?: Stage4ToSoHandoff;
  }>({});
  const [stage4DeepLink, setStage4DeepLink] = useState<{
    boothId?: string;
    adjId?: string;
    resolutionId?: string;
    followupId?: string;
    boothSection?: 'setup' | 'checkout' | 'float' | 'history';
    section?: 'closeout' | 'adj' | 'finance' | 'supplier';
    posSection?: 'pos' | 'manual_or' | 'sales';
  }>({});
  const [rfHandoff, setRfHandoff] = useState<{
    rfId: string;
    rfLineId?: string;
  } | null>(null);

  const [routeTarget, setRouteTarget] = useState<ResolvedRouteTarget>(() =>
    resolvePathname(typeof window !== 'undefined' ? window.location.pathname : '/'),
  );
  const activeTab: WorkspaceTab = routeTarget.kind === 'matched' ? routeTarget.route.tab : 'my_work';
  const [realtimeStatus, setRealtimeStatus] = useState<RealtimeStatus>('disconnected');
  const [recentNotices, setRecentNotices] = useState<Stage1EventNotice[]>([]);
  const [refreshSignal, setRefreshSignal] = useState(0);
  const [openingRefresh, setOpeningRefresh] = useState(0);
  const [openingNotices, setOpeningNotices] = useState<Record<string, number>>({});
  const [read] = useState(() => createReadQueue());
  const authorityVersion = useRef(0);
  const setupVersion = useRef(0);
  const sessionGeneration = useRef(0);
  const [stage2DomainSignals, setStage2DomainSignals] = useState<
    Partial<Record<Stage2RefreshDomain, number>>
  >({});
  const [stage3DomainSignals, setStage3DomainSignals] = useState<
    Partial<Record<Stage3RefreshDomain, number>>
  >({});
  const [stage4DomainSignals, setStage4DomainSignals] = useState<
    Partial<Record<Stage4RefreshDomain, number>>
  >({});
  const [drafts, setDrafts] = useState<MemoryDraftEntry[]>([]);

  const reverbRef = useRef<Stage1ReverbClient | null>(null);
  const contextGenRef = useRef(0);
  const lastDeniedRefreshAtRef = useRef(0);

  const clearProtectedState = useCallback((purgeUserId?: string) => {
    contextGenRef.current += 1;
    sessionGeneration.current += 1;
    setOpeningNotices({});
    reverbRef.current?.disconnect();
    reverbRef.current = null;
    if (purgeUserId) {
      memoryDraftStore.purgeUser(purgeUserId);
    } else {
      memoryDraftStore.purgeAll();
    }
    stage2EvidenceStore.clearAll();
    setStage2DomainSignals({});
    setStage3DomainSignals({});
    setStage4DomainSignals({});
    setStage2DeepLink({});
    setStage3DeepLink({});
    setStage4DeepLink({});
    setRfHandoff(null);
    setMemberships([]);
    setMembershipCursor(null);
    setChapterSelection(null);
    setChapterContext(null);
    setChapterAccess(null);
    setRecentNotices([]);
  }, [setChapterSelection]);

  const loadMemberships = useCallback(async (cursor?: string | null, recoveryCurrent?: () => boolean) => {
    const generation = sessionGeneration.current;
    const version = authorityVersion.current;
    const current = () => generation === sessionGeneration.current && version === authorityVersion.current &&
      (!recoveryCurrent || recoveryCurrent());
    const rows: ChapterMembership[] = [];
    let next = cursor ?? null;
    do {
      const qs = next ? `?limit=25&cursor=${encodeURIComponent(next)}` : '?limit=25';
      const path = `/api/v1/auth/memberships${qs}`;
      const res = await read(`${generation}:${path}`, version, () => apiGet<ChapterMembership[]>(path));
      if (!current()) return;
      rows.push(...res.data);
      next = res.page?.next_cursor ?? null;
    } while (recoveryCurrent && next);
    setMemberships((prev) => (cursor ? [...prev, ...rows] : rows));
    setMembershipCursor(next);
    if (!cursor) {
      const currentChapterId = selectedChapterIdRef.current;
      const loadedAll = !next;
      if (
        currentChapterId &&
        (rows.length === 0 || (loadedAll && !rows.some((m) => m.chapter.id === currentChapterId)))
      ) {
        contextGenRef.current += 1;
        const nextChapter = rows.length === 1 && loadedAll ? rows[0].chapter.id : null;
        setOpeningNotices({});
        setChapterSelection(nextChapter);
        setChapterContext(null);
        setChapterAccess(null);
        setStage2DeepLink({});
        setStage3DeepLink({});
        setStage4DeepLink({});
        setRfHandoff(null);
        return;
      }
      if (!currentChapterId && rows.length === 1) {
        setChapterSelection(rows[0].chapter.id);
      }
    }
  }, [read, setChapterSelection]);

  const loadChapterState = useCallback(
    async (cid: string, gen: number, recoveryCurrent?: () => boolean) => {
      const version = authorityVersion.current + setupVersion.current;
      const current = () => gen === contextGenRef.current && version === authorityVersion.current + setupVersion.current &&
        (!recoveryCurrent || recoveryCurrent());
      try {
        const [ctxRes, accRes] = await read(`chapter:${gen}:${cid}`, version, () => Promise.all([
          apiGet<ChapterContext>(`/api/v1/chapters/${cid}/context`),
          apiGet<ChapterAccessSnapshot>(`/api/v1/chapters/${cid}/access`),
        ]));
        if (!current()) {
          return;
        }
        setChapterContext(ctxRes.data);
        setChapterAccess(accRes.data);
        setRefreshSignal((s) => s + 1);
      } catch (err) {
        if (!current()) return;
        if (isAuthInvalidationError(err)) {
          setSession(null);
          clearProtectedState();
        } else {
          if (err instanceof ContractApiError && err.status === 403) {
            setChapterContext(null);
            setChapterAccess(null);
          }
          setGlobalError(err);
        }
        if (recoveryCurrent) throw err;
      }
    },
    [clearProtectedState, read],
  );

  useEffect(() => {
    let cancelled = false;
    async function bootstrapSession() {
      try {
        const res = await read('bootstrap-session', 0, () => apiGet<SessionProjection>('/api/v1/auth/session'));
        if (!cancelled) {
          setSession(res.data);
          setDrafts(res.data.state === 'authenticated' ? memoryDraftStore.listAllForUser(res.data.user.id) : []);
        }
      } catch {
        if (!cancelled) {
          setSession(null);
        }
      } finally {
        if (!cancelled) {
          setSessionBooting(false);
        }
      }
    }
    void bootstrapSession();
    return () => {
      cancelled = true;
    };
  }, [read]);

  const sessionState = session?.state ?? null;
  const sessionUserId = session?.state === 'authenticated' ? session.user.id : null;
  const soundEnabledRef = useRef<boolean>(soundEnabled);
  const loadMembershipsRef = useRef(loadMemberships);
  const loadChapterStateRef = useRef(loadChapterState);
  const clearProtectedStateRef = useRef(clearProtectedState);

  useEffect(() => {
    soundEnabledRef.current = soundEnabled;
    loadMembershipsRef.current = loadMemberships;
    loadChapterStateRef.current = loadChapterState;
    clearProtectedStateRef.current = clearProtectedState;
  }, [clearProtectedState, loadChapterState, loadMemberships, soundEnabled]);

  useEffect(() => {
    if (sessionState !== 'authenticated' || !sessionUserId) {
      return;
    }
    return memoryDraftStore.subscribe(() => {
      setDrafts(memoryDraftStore.listAllForUser(sessionUserId));
    });
  }, [sessionState, sessionUserId]);

  useEffect(() => {
    if (sessionState !== 'authenticated') {
      return;
    }
    let active = true;
    void (async () => {
      try {
        await loadMemberships();
      } catch (err: unknown) {
        if (active) {
          setGlobalError(err);
        }
      }
    })();
    return () => {
      active = false;
    };
  }, [sessionState, sessionUserId, loadMemberships]);

  useEffect(() => {
    if (sessionState !== 'authenticated' || !selectedChapterId) {
      return;
    }
    contextGenRef.current += 1;
    const gen = contextGenRef.current;
    let active = true;
    void (async () => {
      if (active) {
        await loadChapterState(selectedChapterId, gen);
      }
    })();
    return () => {
      active = false;
    };
  }, [sessionState, sessionUserId, selectedChapterId, loadChapterState]);

  useEffect(() => {
    if (sessionState !== 'authenticated' || !sessionUserId) {
      reverbRef.current?.disconnect();
      reverbRef.current = null;
      return;
    }
    const client = new Stage1ReverbClient({
      onStatus: (st) => {
        setRealtimeStatus(st);
      },
      onNotice: (notice) => {
        playOutageSwitch(soundEnabledRef.current);
        setRecentNotices((prev) => [notice, ...prev].slice(0, 25));
        const currentChapterId = selectedChapterIdRef.current;
        const authorityChanged = notice.event_name === 'stage1.authority.changed.v1';
        const setupChanged = notice.event_name === 'stage1.chapter-setup.changed.v1' && notice.chapter_id === currentChapterId;
        if (authorityChanged) authorityVersion.current += 1;
        if (setupChanged) setupVersion.current += 1;
        if (authorityChanged || setupChanged) {
          setOpeningRefresh((value) => value + 1);
        }
        if (authorityChanged) {
          void loadMembershipsRef.current().catch((err: unknown) => setGlobalError(err));
          if (currentChapterId) {
            void loadChapterStateRef.current(currentChapterId, contextGenRef.current);
          }
        } else if (
          notice.event_name === 'stage1.chapter-setup.changed.v1' &&
          currentChapterId &&
          notice.chapter_id === currentChapterId
        ) {
          void loadChapterStateRef.current(currentChapterId, contextGenRef.current);
        }
        if (notice.chapter_id && notice.chapter_id === currentChapterId) {
          const event = notice.event_name;
          if (
            event.startsWith('stage1.catalogue-') || event === 'stage1.ipc.changed.v1' ||
            event === 'stage1.opening-rm.changed.v1' || event === 'stage1.opening-baseline.changed.v1' ||
            event === 'stage1.paper-evidence.changed.v1'
          ) {
            setOpeningNotices((prev) => ({ ...prev, [event]: (prev[event] ?? 0) + 1 }));
          }
          setRefreshSignal((s) => s + 1);
          const domains = getRefreshDomainsForNotice(notice);
          if (domains.length > 0) {
            setStage2DomainSignals((prev) => {
              const next = { ...prev };
              for (const d of domains) {
                next[d] = (next[d] ?? 0) + 1;
              }
              return next;
            });
          }
          const s3Domains = getStage3RefreshDomainsForNotice(notice);
          if (s3Domains.length > 0) {
            setStage3DomainSignals((prev) => {
              const next = { ...prev };
              for (const d of s3Domains) {
                next[d] = (next[d] ?? 0) + 1;
              }
              return next;
            });
          }
        }
      },
      onStage4Domains: (domains) => {
        if (domains.length === 0) {
          return;
        }
        setRefreshSignal((s) => s + 1);
        setStage4DomainSignals((prev) => {
          const next = { ...prev };
          for (const d of domains) {
            next[d] = (next[d] ?? 0) + 1;
          }
          return next;
        });
      },
      onResyncNeeded: async (socketIsCurrent, authorized) => {
        const generation = sessionGeneration.current;
        const chapterId = selectedChapterIdRef.current;
        const chapterGeneration = contextGenRef.current;
        const isCurrent = () => socketIsCurrent() && reverbRef.current === client &&
          generation === sessionGeneration.current && chapterGeneration === contextGenRef.current &&
          chapterId === selectedChapterIdRef.current;
        try {
          let version: number;
          do {
            version = authorityVersion.current + setupVersion.current;
            const s = await apiGet<SessionProjection>('/api/v1/auth/session');
            if (!isCurrent()) return;
            setSession(s.data);
            if (s.data.state !== 'authenticated' || s.data.user.id !== sessionUserId) {
              clearProtectedStateRef.current();
              return;
            }
            await loadMembershipsRef.current(null, isCurrent);
            if (!isCurrent()) return;
            if (chapterId && authorized) await loadChapterStateRef.current(chapterId, chapterGeneration, isCurrent);
          } while (isCurrent() && version !== authorityVersion.current + setupVersion.current);
          if (!authorized || !isCurrent()) return;
          setOpeningRefresh((value) => value + 1);
          setRefreshSignal((sig) => sig + 1);
        } catch (err: unknown) {
          if (isCurrent() && isAuthInvalidationError(err)) {
            setSession(null);
            clearProtectedStateRef.current();
          }
          throw err;
        }
      },
    });
    reverbRef.current = client;
    client.connect(sessionUserId, selectedChapterIdRef.current);
    return () => {
      client.disconnect();
      if (reverbRef.current === client) {
        reverbRef.current = null;
      }
    };
  }, [sessionState, sessionUserId]);

  useEffect(() => {
    if (sessionState !== 'authenticated' || !sessionUserId) {
      return;
    }
    reverbRef.current?.connect(sessionUserId, selectedChapterId);
  }, [sessionState, sessionUserId, selectedChapterId]);

  useEffect(() => {
    if (sessionState !== 'authenticated' || !selectedChapterId) {
      return undefined;
    }
    const handleResyncCheck = () => {
      if (realtimeStatus !== 'connected') {
        void reverbRef.current?.runResyncCatchUp();
      }
    };
    window.addEventListener('focus', handleResyncCheck);
    window.addEventListener('online', handleResyncCheck);
    return () => {
      window.removeEventListener('focus', handleResyncCheck);
      window.removeEventListener('online', handleResyncCheck);
    };
  }, [realtimeStatus, selectedChapterId, sessionState]);

  useEffect(() => {
    if (typeof window === 'undefined') {
      return undefined;
    }
    const handlePopState = () => {
      setRouteTarget(resolvePathname(window.location.pathname));
    };
    window.addEventListener('popstate', handlePopState);
    return () => {
      window.removeEventListener('popstate', handlePopState);
    };
  }, []);

  useEffect(() => {
    if (sessionState !== 'authenticated' || !sessionUserId) {
      setOnAccessDeniedHandler(null);
      return undefined;
    }
    setOnAccessDeniedHandler((err) => {
      showToast({
        tone: 'warning',
        text: err.message || 'Access check failed for your current chapter duties. Refreshing permissions...',
      });
      const now = Date.now();
      if (now - lastDeniedRefreshAtRef.current < 750) {
        return;
      }
      lastDeniedRefreshAtRef.current = now;
      authorityVersion.current += 1;
      void loadMembershipsRef.current().catch((memberErr: unknown) => setGlobalError(memberErr));
      const currentChapterId = selectedChapterIdRef.current;
      if (currentChapterId) {
        void loadChapterStateRef.current(currentChapterId, contextGenRef.current);
      }
    });
    return () => {
      setOnAccessDeniedHandler(null);
    };
  }, [sessionState, sessionUserId, showToast]);

  function handleSessionUpdated(next: SessionProjection | null) {
    const prevUserId = session?.user.id;
    setSession(next);
    setGlobalError(null);
    if (!next || next.state !== 'authenticated' || (prevUserId && prevUserId !== next.user.id)) {
      clearProtectedState(prevUserId);
      setDrafts([]);
    } else {
      setDrafts(memoryDraftStore.listAllForUser(next.user.id));
    }
  }

  function handleNotify(tone: 'success' | 'warning' | 'error' | 'info', text: string) {
    showToast({ tone, text });
  }

  const navigateToPath = useCallback((pathname: string, options?: { replace?: boolean }) => {
    const normalized = normalizeAppPath(pathname);
    const nextTarget = resolvePathname(normalized);
    if (typeof window !== 'undefined' && normalizeAppPath(window.location.pathname) !== normalized) {
      if (options?.replace) {
        window.history.replaceState(null, '', normalized);
      } else {
        window.history.pushState(null, '', normalized);
      }
    }
    setRouteTarget(nextTarget);
  }, []);

  const navigateToTab = useCallback(
    (nextTab: WorkspaceTab, options?: { keepDeepLinks?: boolean }) => {
      playClickPen(soundEnabledRef.current);
      if (!options?.keepDeepLinks) {
        setStage2DeepLink({});
        setStage3DeepLink({});
        setStage4DeepLink({});
        setRfHandoff(null);
      }
      navigateToPath(getWorkflowByTab(nextTab).path);
    },
    [navigateToPath],
  );

  function handleSelectTab(nextTab: WorkspaceTab) {
    navigateToTab(nextTab);
  }

  function handleBackToDashboard() {
    navigateToTab('my_work');
  }

  async function handleSignOut() {
    playClickPen(soundEnabled);
    try {
      await apiMutate<void>('POST', '/api/v1/auth/sign-out', null);
    } catch {
      // Clear local session state even if server session already expired
    }
    handleSessionUpdated(null);
    handleNotify('info', 'Signed out. Temporary session drafts cleared.');
  }

  if (sessionBooting) {
    return (
      <BatCaveShell
        soundEnabled={soundEnabled}
        onToggleSound={setSoundEnabled}
        toast={toast}
        toastExiting={isExiting}
        onDismissToast={dismissToast}
      >
        <main className="status-shell">
          <div className="surface-card status-card">
            <div className="eyebrow">YSP Chapter Portal</div>
            <h1>YSP Chapter Operations</h1>
            <p role="status" className="form-card-subtitle">
              Loading your workspace...
            </p>
          </div>
        </main>
      </BatCaveShell>
    );
  }

  if (!session || session.state !== 'authenticated') {
    return (
      <BatCaveShell
        soundEnabled={soundEnabled}
        onToggleSound={setSoundEnabled}
        toast={toast}
        toastExiting={isExiting}
        onDismissToast={dismissToast}
      >
        <AuthGate
          session={session}
          onSessionUpdated={handleSessionUpdated}
          soundEnabled={soundEnabled}
          onNotify={handleNotify}
        />
      </BatCaveShell>
    );
  }

  const selectedMembership = memberships.find((m) => m.chapter.id === selectedChapterId) ?? null;
  const activeChapterSummary =
    chapterContext?.membership.chapter.id === selectedChapterId
      ? chapterContext.membership.chapter
      : selectedMembership?.chapter ?? null;
  const chapterDisplay = activeChapterSummary
    ? `${activeChapterSummary.reference} - ${activeChapterSummary.display_name}`
    : null;
  const activeRouteMeta = routeTarget.kind === 'matched' ? routeTarget.route : null;
  const activeGroupMeta = activeRouteMeta?.groupId
    ? NAV_GROUP_META.find((g) => g.id === activeRouteMeta.groupId) ?? null
    : null;

  function handleSelectChapter(cid: string) {
    playClickPen(soundEnabled);
    setGlobalError(null);
    setChapterContext(null);
    setChapterAccess(null);
    setStage2DeepLink({});
    setStage3DeepLink({});
    setStage4DeepLink({});
    setRfHandoff(null);
    setStage2DomainSignals({});
    setStage3DomainSignals({});
    setStage4DomainSignals({});
    setOpeningNotices({});
    setChapterSelection(cid);
  }

  return (
    <BatCaveShell
      soundEnabled={soundEnabled}
      onToggleSound={setSoundEnabled}
      toast={toast}
      toastExiting={isExiting}
      onDismissToast={dismissToast}
    >
      <div className={`app-shell-layout ${sidebarCollapsed ? 'is-sidebar-collapsed' : ''}`}>
        {!sidebarCollapsed && (
          <WorkspaceSidebar
            session={session}
            memberships={memberships}
            membershipCursor={membershipCursor}
            selectedChapterId={selectedChapterId}
            chapterContext={chapterContext}
            chapterAccess={chapterAccess}
            activeTab={activeTab}
            mobileOpen={mobileNavOpen}
            onCloseMobile={() => setMobileNavOpen(false)}
            onCollapseDesktop={() => {
              playClickPen(soundEnabled);
              setSidebarCollapsed(true);
            }}
            onSelectTab={handleSelectTab}
            onSelectChapter={handleSelectChapter}
            onLoadMoreMemberships={() => void loadMemberships(membershipCursor)}
            onSignOut={() => void handleSignOut()}
          />
        )}
        {sidebarCollapsed && mobileNavOpen && (
          <WorkspaceSidebar
            session={session}
            memberships={memberships}
            membershipCursor={membershipCursor}
            selectedChapterId={selectedChapterId}
            chapterContext={chapterContext}
            chapterAccess={chapterAccess}
            activeTab={activeTab}
            mobileOpen={mobileNavOpen}
            onCloseMobile={() => setMobileNavOpen(false)}
            onSelectTab={handleSelectTab}
            onSelectChapter={handleSelectChapter}
            onLoadMoreMemberships={() => void loadMemberships(membershipCursor)}
            onSignOut={() => void handleSignOut()}
          />
        )}
        <div className="app-shell-main">
          {(sidebarCollapsed || (activeRouteMeta && activeRouteMeta.tab !== 'my_work')) && (
            <div className="app-inline-nav-bar">
              <button
                type="button"
                className="btn-batcave-secondary p02-compact-btn app-inline-menu-mobile"
                aria-label="Open navigation menu"
                aria-expanded={mobileNavOpen}
                onClick={() => {
                  playClickPen(soundEnabled);
                  setMobileNavOpen((prev) => !prev);
                }}
              >
                <Menu size={14} strokeWidth={2} aria-hidden="true" />
                <span>Menu</span>
              </button>
              {sidebarCollapsed && (
                <button
                  type="button"
                  className="btn-batcave-secondary p02-compact-btn app-inline-menu-desktop"
                  aria-label="Show navigation menu"
                  onClick={() => {
                    playClickPen(soundEnabled);
                    setSidebarCollapsed(false);
                  }}
                >
                  <PanelLeftOpen size={14} strokeWidth={2} aria-hidden="true" />
                  <span>Show Menu</span>
                </button>
              )}
              {activeRouteMeta && activeRouteMeta.tab !== 'my_work' && (
                <nav className="app-inline-breadcrumb" aria-label="Current location">
                  <button
                    type="button"
                    className="header-crumb-btn"
                    onClick={handleBackToDashboard}
                  >
                    <Home size={13} strokeWidth={2} aria-hidden="true" />
                    <span>My Work</span>
                  </button>
                  {activeGroupMeta && (
                    <>
                      <ChevronRight size={13} strokeWidth={2} className="header-crumb-sep" aria-hidden="true" />
                      <span className="header-crumb-group">{activeGroupMeta.label}</span>
                    </>
                  )}
                  <ChevronRight size={13} strokeWidth={2} className="header-crumb-sep" aria-hidden="true" />
                  <span className="header-crumb-current">{activeRouteMeta.label}</span>
                </nav>
              )}
            </div>
          )}
          {!sidebarCollapsed && (!activeRouteMeta || activeRouteMeta.tab === 'my_work') && (
            <div className="app-inline-nav-bar is-mobile-bar-only">
              <button
                type="button"
                className="btn-batcave-secondary p02-compact-btn app-inline-menu-mobile"
                aria-label="Open navigation menu"
                aria-expanded={mobileNavOpen}
                onClick={() => {
                  playClickPen(soundEnabled);
                  setMobileNavOpen((prev) => !prev);
                }}
              >
                <Menu size={14} strokeWidth={2} aria-hidden="true" />
                <span>Menu</span>
              </button>
            </div>
          )}
          {routeTarget.kind === 'matched' && routeTarget.route.tab === 'my_work' ? (
            <S02Dashboard
              session={session}
              memberships={memberships}
              membershipCursor={membershipCursor}
              selectedChapterId={selectedChapterId}
              chapterContext={chapterContext}
              chapterAccess={chapterAccess}
              recentNotices={recentNotices}
              drafts={drafts}
              refreshSignal={refreshSignal}
              globalError={globalError}
              onSelectTab={handleSelectTab}
              onSelectChapter={handleSelectChapter}
              onLoadMoreMemberships={() => void loadMemberships(membershipCursor)}
              onRefreshAccess={() => {
                playClickPen(soundEnabled);
                if (selectedChapterId) {
                  void loadChapterState(selectedChapterId, contextGenRef.current);
                }
              }}
              onTriggerRefresh={() => {
                playClickPen(soundEnabled);
                setRefreshSignal((s) => s + 1);
              }}
              onSessionUpdated={handleSessionUpdated}
              onNotify={handleNotify}
              soundEnabled={soundEnabled}
            />
          ) : (
            <>
              <OperationBanner error={globalError} />
              <RequirePermission
                session={session}
                selectedChapterId={selectedChapterId}
                chapterAccess={chapterAccess}
                target={routeTarget}
                chapterDisplay={chapterDisplay}
                membershipCount={memberships.length}
                onReturnToMyWork={handleBackToDashboard}
              >
            {selectedChapterId ? (
            <>
              {activeTab === 'catalogue' && (
                <CatalogueWorkspace
                  key={`${session.user.id}::${selectedChapterId}`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  chapterAccess={chapterAccess}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'stock' && (
                <StockWorkspace
                  key={`${session.user.id}::${selectedChapterId}`}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  chapterAccess={chapterAccess}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'evidence' && (
                <PaperEvidenceWorkspace
                  key={`${session.user.id}::${selectedChapterId}`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  chapterAccess={chapterAccess}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'opening' && (
                <OpeningBaselineWorkspace
                  key={`${session.user.id}::${selectedChapterId}`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={openingRefresh}
                  notices={openingNotices}
                  realtimeStatus={realtimeStatus}
                  chapterAccess={chapterAccess}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'requisitions' && (
                <RequisitionWorkspace
                  key={`${session.user.id}::${selectedChapterId}`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  chapterAccess={chapterAccess}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'reservations_holds' && (
                <ReservationAndHoldWorkspace
                  key={`${session.user.id}::${selectedChapterId}`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  chapterAccess={chapterAccess}
                  initialRfId={rfHandoff?.rfId ?? null}
                  initialRfLineId={rfHandoff?.rfLineId ?? null}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'actual_issues' && (
                <ActualIssueWorkspace
                  key={`${session.user.id}::${selectedChapterId}`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  chapterAccess={chapterAccess}
                  initialRfId={rfHandoff?.rfId ?? null}
                  initialRfLineId={rfHandoff?.rfLineId ?? null}
                  onNavigateTab={(tab, opts) => {
                    if (opts?.boothId) {
                      setStage4DeepLink({ boothId: opts.boothId });
                    } else {
                      setStage4DeepLink({});
                    }
                    navigateToTab(tab, { keepDeepLinks: true });
                  }}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'replenishment_repf' && (
                <ReplenishmentRepfWorkspace
                  key={`${session.user.id}::${selectedChapterId}::repf`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={stage2DomainSignals.repf ?? stage2DomainSignals.replenishment ?? 0}
                  chapterAccess={chapterAccess}
                  initialRepfId={stage2DeepLink.repfId ?? null}
                  onNavigateTab={(tab, opts) => {
                    if (opts) {
                      setStage2DeepLink(opts);
                    } else {
                      setStage2DeepLink({});
                    }
                    navigateToTab(tab, { keepDeepLinks: true });
                  }}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'quotations_po' && (
                <QuotationPurchaseOrderWorkspace
                  key={`${session.user.id}::${selectedChapterId}::po`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={
                    (stage2DomainSignals.quotations ?? 0) +
                    (stage2DomainSignals.purchase_order ?? 0)
                  }
                  chapterAccess={chapterAccess}
                  initialRepfId={stage2DeepLink.repfId ?? null}
                  initialPoId={stage2DeepLink.poId ?? null}
                  onNavigateTab={(tab, opts) => {
                    if (opts) {
                      setStage2DeepLink(opts);
                    } else {
                      setStage2DeepLink({});
                    }
                    navigateToTab(tab, { keepDeepLinks: true });
                  }}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'receiving_discrepancies' && (
                <ReceivingDiscrepancyHoldWorkspace
                  key={`${session.user.id}::${selectedChapterId}::rcv`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={
                    (stage2DomainSignals.receiving_report ?? 0) +
                    (stage2DomainSignals.receiving_discrepancy ?? 0) +
                    (stage2DomainSignals.receiving_hold ?? 0)
                  }
                  chapterAccess={chapterAccess}
                  onNavigateTab={(tab) => navigateToTab(tab)}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'donations_restrictions' && (
                <DonationRestrictionWorkspace
                  key={`${session.user.id}::${selectedChapterId}::da`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={stage2DomainSignals.donation ?? 0}
                  chapterAccess={chapterAccess}
                  initialDaId={stage2DeepLink.daId ?? null}
                  onNavigateTab={(tab) => navigateToTab(tab)}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'stage2_alerts_reports' && (
                <Stage2AlertsReportsWorkspace
                  key={`${session.user.id}::${selectedChapterId}::s2ar`}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={
                    (stage2DomainSignals.alerts ?? 0) +
                    (stage2DomainSignals.allocation_queue ?? 0) +
                    (stage2DomainSignals.reports ?? 0)
                  }
                  chapterAccess={chapterAccess}
                  onHandoffAllocation={({ targetTab, rfId, rfLineId }) => {
                    setRfHandoff({ rfId, rfLineId });
                    navigateToTab(targetTab, { keepDeepLinks: true });
                  }}
                  onNavigateTab={(tab, opts) => {
                    if (opts) {
                      setStage3DeepLink(opts);
                    } else {
                      setStage3DeepLink({});
                    }
                    navigateToTab(tab, { keepDeepLinks: true });
                  }}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'sales_buyers_orders' && (
                <SalesOrdersBuyersWorkspace
                  key={`${session.user.id}::${selectedChapterId}::s3so`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={
                    (stage3DomainSignals.buyers ?? 0) +
                    (stage3DomainSignals.sales_orders ?? 0) +
                    (stage3DomainSignals.chapter_setup ?? 0)
                  }
                  evidenceSignal={stage3DomainSignals.evidence ?? 0}
                  chapterAccess={chapterAccess}
                  initialBuyerId={stage3DeepLink.buyerId ?? null}
                  initialSoId={stage3DeepLink.soId ?? null}
                  initialHandoff={stage3DeepLink.soHandoff ?? null}
                  onNavigateTab={(tab, opts) => {
                    if (opts) {
                      setStage3DeepLink(opts);
                    } else {
                      setStage3DeepLink({});
                    }
                    navigateToTab(tab, { keepDeepLinks: true });
                  }}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'sales_finance_clocks' && (
                <SalesFinanceClocksWorkspace
                  key={`${session.user.id}::${selectedChapterId}::s3fin`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={
                    (stage3DomainSignals.sales_invoices ?? 0) +
                    (stage3DomainSignals.payments ?? 0) +
                    (stage3DomainSignals.backorder_cost ?? 0) +
                    (stage3DomainSignals.finance_summary ?? 0) +
                    (stage3DomainSignals.sales_orders ?? 0)
                  }
                  evidenceSignal={stage3DomainSignals.evidence ?? 0}
                  chapterAccess={chapterAccess}
                  initialSoId={stage3DeepLink.soId ?? null}
                  initialPaymentId={stage3DeepLink.paymentId ?? null}
                  onNavigateTab={(tab, opts) => {
                    if (opts) {
                      setStage3DeepLink(opts);
                    } else {
                      setStage3DeepLink({});
                    }
                    navigateToTab(tab, { keepDeepLinks: true });
                  }}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'sales_customer_releases' && (
                <SalesCustomerReleaseReportWorkspace
                  key={`${session.user.id}::${selectedChapterId}::s3dr`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={
                    (stage3DomainSignals.customer_releases ?? 0) +
                    (stage3DomainSignals.sales_orders ?? 0) +
                    (stage3DomainSignals.payments ?? 0) +
                    (stage3DomainSignals.reports ?? 0)
                  }
                  evidenceSignal={stage3DomainSignals.evidence ?? 0}
                  chapterAccess={chapterAccess}
                  initialSoId={stage3DeepLink.soId ?? null}
                  initialReleaseId={stage3DeepLink.releaseId ?? null}
                  onNavigateTab={(tab, opts) => {
                    if (opts) {
                      setStage3DeepLink(opts);
                    } else {
                      setStage3DeepLink({});
                    }
                    navigateToTab(tab, { keepDeepLinks: true });
                  }}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'booth_setup_checkout' && (
                <BoothSetupCheckoutWorkspace
                  key={`${session.user.id}::${selectedChapterId}::s4bsc::${stage4DeepLink.boothId ?? ''}::${stage4DeepLink.boothSection ?? 'setup'}`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={
                    (stage4DomainSignals.chapter_setup ?? 0) +
                    (stage4DomainSignals.booths ?? 0) +
                    (stage4DomainSignals.booth_checkouts ?? 0) +
                    (stage4DomainSignals.booth_float ?? 0) +
                    (stage4DomainSignals.internal_rfs ?? 0) +
                    (stage4DomainSignals.rf_reservations ?? 0)
                  }
                  evidenceSignal={stage4DomainSignals.evidence ?? 0}
                  realtimeStatus={realtimeStatus}
                  onResyncRealtime={() => {
                    void reverbRef.current?.runResyncCatchUp();
                  }}
                  chapterAccess={chapterAccess}
                  initialBoothId={stage4DeepLink.boothId ?? null}
                  initialSection={stage4DeepLink.boothSection ?? 'setup'}
                  onNavigateTab={(tab, opts) => {
                    if (opts?.rfId) {
                      setRfHandoff({ rfId: opts.rfId });
                    } else {
                      setRfHandoff(null);
                    }
                    if (opts?.boothId) {
                      setStage4DeepLink({ boothId: opts.boothId });
                    } else {
                      setStage4DeepLink({});
                    }
                    navigateToTab(tab, { keepDeepLinks: true });
                  }}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'booth_pos_manual' && (
                <BoothPosManualWorkspace
                  key={`${session.user.id}::${selectedChapterId}::s4pos::${stage4DeepLink.boothId ?? ''}::${stage4DeepLink.posSection ?? 'pos'}`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={
                    (stage4DomainSignals.chapter_setup ?? 0) +
                    (stage4DomainSignals.booths ?? 0) +
                    (stage4DomainSignals.booth_eligible_stock ?? 0) +
                    (stage4DomainSignals.booth_sales ?? 0) +
                    (stage4DomainSignals.booth_manual_or ?? 0)
                  }
                  evidenceSignal={stage4DomainSignals.evidence ?? 0}
                  realtimeStatus={realtimeStatus}
                  onResyncRealtime={() => {
                    void reverbRef.current?.runResyncCatchUp();
                  }}
                  chapterAccess={chapterAccess}
                  initialBoothId={stage4DeepLink.boothId ?? null}
                  initialSection={stage4DeepLink.posSection ?? 'pos'}
                  onNavigateTab={(tab, opts) => {
                    if (opts?.soId || opts?.soHandoff) {
                      setStage3DeepLink({
                        soId: opts.soId,
                        soHandoff: opts.soHandoff,
                      });
                    } else {
                      setStage3DeepLink({});
                    }
                    if (opts?.boothId) {
                      setStage4DeepLink({ boothId: opts.boothId });
                    } else {
                      setStage4DeepLink({});
                    }
                    navigateToTab(tab, { keepDeepLinks: true });
                  }}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'booth_closeout_adj' && (
                <BoothCloseoutAdjWorkspace
                  key={`${session.user.id}::${selectedChapterId}::s4ca::${stage4DeepLink.section ?? 'closeout'}::${stage4DeepLink.boothId ?? ''}::${stage4DeepLink.adjId ?? ''}::${stage4DeepLink.resolutionId ?? ''}::${stage4DeepLink.followupId ?? ''}`}
                  userId={session.user.id}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={
                    (stage4DomainSignals.chapter_setup ?? 0) +
                    (stage4DomainSignals.booths ?? 0) +
                    (stage4DomainSignals.booth_counts ?? 0) +
                    (stage4DomainSignals.booth_returns ?? 0) +
                    (stage4DomainSignals.booth_remittances ?? 0) +
                    (stage4DomainSignals.booth_float ?? 0) +
                    (stage4DomainSignals.adjs ?? 0) +
                    (stage4DomainSignals.claim_sources ?? 0) +
                    (stage4DomainSignals.financial_resolutions ?? 0) +
                    (stage4DomainSignals.financial_obligations ?? 0) +
                    (stage4DomainSignals.supplier_followups ?? 0)
                  }
                  evidenceSignal={stage4DomainSignals.evidence ?? 0}
                  realtimeStatus={realtimeStatus}
                  onResyncRealtime={() => {
                    void reverbRef.current?.runResyncCatchUp();
                  }}
                  chapterAccess={chapterAccess}
                  chapterContext={chapterContext}
                  initialSection={stage4DeepLink.section ?? 'closeout'}
                  initialBoothId={stage4DeepLink.boothId ?? null}
                  initialAdjId={stage4DeepLink.adjId ?? null}
                  initialResolutionId={stage4DeepLink.resolutionId ?? null}
                  initialFollowupId={stage4DeepLink.followupId ?? null}
                  onNavigateTab={(tab, opts) => {
                    if (opts?.soId) {
                      setStage3DeepLink({ soId: opts.soId });
                    } else {
                      setStage3DeepLink({});
                    }
                    if (opts?.boothId || opts?.posSection || opts?.boothSection) {
                      setStage4DeepLink({
                        boothId: opts.boothId,
                        boothSection: opts.boothSection,
                        posSection: opts.posSection,
                      });
                    } else {
                      setStage4DeepLink({});
                    }
                    navigateToTab(tab, { keepDeepLinks: true });
                  }}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
              {activeTab === 'stage4_alerts_reports' && (
                <Stage4AlertsReportsWorkspace
                  key={`${session.user.id}::${selectedChapterId}::s4ar`}
                  chapterId={selectedChapterId}
                  refreshSignal={refreshSignal}
                  domainSignal={
                    (stage4DomainSignals.chapter_setup ?? 0) +
                    (stage4DomainSignals.alerts ?? 0) +
                    (stage4DomainSignals.reports_booths ?? 0) +
                    (stage4DomainSignals.reports_finance ?? 0) +
                    (stage4DomainSignals.reports_control ?? 0) +
                    (stage4DomainSignals.booths ?? 0) +
                    (stage4DomainSignals.adjs ?? 0) +
                    (stage4DomainSignals.financial_resolutions ?? 0) +
                    (stage4DomainSignals.supplier_followups ?? 0)
                  }
                  realtimeStatus={realtimeStatus}
                  onResyncRealtime={() => {
                    void reverbRef.current?.runResyncCatchUp();
                  }}
                  chapterAccess={chapterAccess}
                  onNavigateTab={(tab, opts) => {
                    if (opts?.soId || opts?.paymentId) {
                      setStage3DeepLink({
                        soId: opts.soId,
                        paymentId: opts.paymentId,
                      });
                    } else {
                      setStage3DeepLink({});
                    }
                    if (
                      opts?.boothId ||
                      opts?.adjId ||
                      opts?.resolutionId ||
                      opts?.followupId ||
                      opts?.section ||
                      opts?.posSection
                    ) {
                      setStage4DeepLink({
                        boothId: opts.boothId,
                        adjId: opts.adjId,
                        resolutionId: opts.resolutionId,
                        followupId: opts.followupId,
                        section: opts.section,
                        posSection: opts.posSection,
                      });
                    } else {
                      setStage4DeepLink({});
                    }
                    navigateToTab(tab, { keepDeepLinks: true });
                  }}
                  onBackToDashboard={handleBackToDashboard}
                />
              )}
            </>
          ) : null}
              </RequirePermission>
            </>
          )}
        </div>
      </div>
    </BatCaveShell>
  );
}

export default App;
