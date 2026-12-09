import { useMemo, useState } from 'react';
import { ChevronRight, LogOut, PanelLeftClose, Search, X } from 'lucide-react';
import { formatDutyName } from '../api/access.ts';
import type {
  ChapterAccessSnapshot,
  ChapterContext,
  ChapterMembership,
  SessionProjection,
  WorkspaceTab,
} from '../api/types.ts';
import { getVisibleNavGroups } from '../routing/workflowRegistry.ts';
import { NavGroupIcon, WorkspaceIcon } from './AppIcons.tsx';

function computeInitials(name: string): string {
  const parts = name
    .trim()
    .split(/\s+/)
    .filter(Boolean);
  if (parts.length === 0) return 'YS';
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return `${parts[0][0]}${parts[parts.length - 1][0]}`.toUpperCase();
}

export interface WorkspaceSidebarProps {
  session: SessionProjection;
  memberships: ChapterMembership[];
  membershipCursor: string | null;
  selectedChapterId: string | null;
  chapterContext: ChapterContext | null;
  chapterAccess: ChapterAccessSnapshot | null;
  activeTab: WorkspaceTab;
  mobileOpen: boolean;
  onCloseMobile: () => void;
  onCollapseDesktop?: () => void;
  onSelectTab: (tab: WorkspaceTab) => void;
  onSelectChapter: (chapterId: string) => void;
  onLoadMoreMemberships: () => void;
  onSignOut: () => void;
}

export function WorkspaceSidebar({
  session,
  memberships,
  membershipCursor,
  selectedChapterId,
  chapterContext,
  chapterAccess,
  activeTab,
  mobileOpen,
  onCloseMobile,
  onCollapseDesktop,
  onSelectTab,
  onSelectChapter,
  onLoadMoreMemberships,
  onSignOut,
}: WorkspaceSidebarProps) {
  const [navFilter, setNavFilter] = useState('');
  const [expandedGroups, setExpandedGroups] = useState<Record<string, boolean>>({
    catalogue: true,
    requests: true,
    custody: true,
    stage2_procurement: true,
    stage3_sales: true,
    stage4_booths: true,
  });

  const currentMembership =
    chapterContext?.membership ?? memberships.find((m) => m.chapter.id === selectedChapterId) ?? null;
  const assignedDuties = currentMembership?.duties ?? [];
  const dutySummaryText =
    assignedDuties.length > 0 ? assignedDuties.map(formatDutyName).join(' · ') : 'Chapter Member';

  const navState = useMemo(
    () => getVisibleNavGroups(chapterAccess, selectedChapterId),
    [chapterAccess, selectedChapterId],
  );

  const normalizedQuery = navFilter.trim().toLowerCase();

  const filteredGroups = useMemo(() => {
    if (!normalizedQuery) {
      return navState.groups;
    }
    return navState.groups
      .map((group) => {
        const groupMatches =
          group.label.toLowerCase().includes(normalizedQuery) ||
          group.description.toLowerCase().includes(normalizedQuery);
        const matchingItems = groupMatches
          ? group.items
          : group.items.filter((item) =>
              `${item.label} ${item.quickTitle ?? ''} ${item.subtitle} ${item.keywords ?? ''}`
                .toLowerCase()
                .includes(normalizedQuery),
            );
        return { ...group, items: matchingItems };
      })
      .filter((group) => group.items.length > 0);
  }, [navState.groups, normalizedQuery]);

  const allExpanded =
    navState.groups.length > 0 && navState.groups.every((g) => Boolean(expandedGroups[g.id]));

  function toggleAllGroups() {
    const nextState = !allExpanded;
    setExpandedGroups({
      catalogue: nextState,
      requests: nextState,
      custody: nextState,
      stage2_procurement: nextState,
      stage3_sales: nextState,
      stage4_booths: nextState,
    });
  }

  function handleNavigate(tab: WorkspaceTab) {
    onSelectTab(tab);
    onCloseMobile();
  }

  return (
    <>
      {mobileOpen && (
        <div
          className="app-sidebar-backdrop"
          aria-hidden="true"
          onClick={onCloseMobile}
        />
      )}
      <aside
        className={`s02-sidebar surface-card app-nav-sidebar ${mobileOpen ? 'is-mobile-open' : ''}`}
        aria-label="Chapter workspace navigation"
      >
        <div className="s02-sidebar-profile">
          <div className="s02-avatar" aria-hidden="true">
            {computeInitials(session.user.display_name)}
          </div>
          <div className="s02-profile-copy">
            <div className="s02-officer-name">{session.user.display_name}</div>
            <span className="s02-officer-duties" title={dutySummaryText}>
              {dutySummaryText}
            </span>
          </div>
          {onCollapseDesktop && (
            <button
              type="button"
              className="app-sidebar-desktop-collapse"
              aria-label="Hide navigation menu"
              title="Hide menu"
              onClick={onCollapseDesktop}
            >
              <PanelLeftClose size={15} strokeWidth={1.9} aria-hidden="true" />
            </button>
          )}
          <button
            type="button"
            className="app-sidebar-mobile-close"
            aria-label="Close navigation menu"
            onClick={onCloseMobile}
          >
            <X size={16} strokeWidth={2} />
          </button>
        </div>

        {(memberships.length > 1 || membershipCursor) && (
          <div className="app-sidebar-chapter-box">
            <label htmlFor="sidebar-chapter-select" className="app-sidebar-chapter-label">
              Chapter
            </label>
            <div className="app-sidebar-chapter-row">
              <select
                id="sidebar-chapter-select"
                className="form-control app-sidebar-chapter-select"
                value={selectedChapterId ?? ''}
                onChange={(e) => onSelectChapter(e.target.value)}
              >
                {!selectedChapterId && memberships.length > 0 && (
                  <option value="">Select chapter...</option>
                )}
                {memberships.map((m) => (
                  <option key={m.chapter.id} value={m.chapter.id}>
                    {m.chapter.reference} · {m.chapter.display_name}
                  </option>
                ))}
              </select>
              {membershipCursor && (
                <button
                  type="button"
                  className="btn-batcave-secondary p02-compact-btn"
                  onClick={onLoadMoreMemberships}
                >
                  More
                </button>
              )}
            </div>
          </div>
        )}

        <button
          type="button"
          className={`app-nav-home-btn ${activeTab === 'my_work' ? 'is-active' : ''}`}
          aria-current={activeTab === 'my_work' ? 'page' : undefined}
          onClick={() => handleNavigate('my_work')}
        >
          <span className="s02-nav-home-left">
            <WorkspaceIcon tab="my_work" size={16} strokeWidth={1.85} />
            <span>My Work</span>
          </span>
          {activeTab === 'my_work' && <span className="s02-nav-active-dot" aria-hidden="true" />}
        </button>

        <div className="app-nav-search-wrap">
          <Search size={14} strokeWidth={2} className="app-nav-search-icon" aria-hidden="true" />
          <input
            type="search"
            className="app-nav-search-input"
            value={navFilter}
            onChange={(e) => setNavFilter(e.target.value)}
            placeholder="Find a page (e.g. receipt, refund)..."
            aria-label="Find a workspace page"
          />
          {navFilter.trim().length > 0 && (
            <button
              type="button"
              className="app-nav-search-clear"
              aria-label="Clear page search"
              onClick={() => setNavFilter('')}
            >
              <X size={13} strokeWidth={2.2} />
            </button>
          )}
        </div>

        <div className="s02-nav-section-header">
          <span>Workspaces</span>
          {!normalizedQuery && navState.groups.length > 0 && (
            <button type="button" className="s02-expand-all-btn" onClick={toggleAllGroups}>
              {allExpanded ? 'Collapse all' : 'Expand all'}
            </button>
          )}
        </div>

        <nav className="s02-sidebar-nav" aria-label="Operational workspaces">
          {!selectedChapterId ? (
            <div className="s02-sidebar-empty">
              Select a chapter to view available pages.
            </div>
          ) : navState.loading ? (
            <div className="s02-sidebar-empty" role="status">
              Loading menu...
            </div>
          ) : filteredGroups.length === 0 ? (
            <div className="s02-sidebar-empty">
              {normalizedQuery
                ? `No pages match "${navFilter.trim()}". Try another word like stock, orders, or booth.`
                : 'No operational pages are assigned to your role in this chapter.'}
            </div>
          ) : (
            filteredGroups.map((group) => {
              const containsActive = group.items.some((item) => item.tab === activeTab);
              const isOpen = Boolean(normalizedQuery) || containsActive || Boolean(expandedGroups[group.id]);
              return (
                <div key={group.id} className="s02-nav-group">
                  <button
                    type="button"
                    className="s02-nav-accordion-btn"
                    aria-expanded={isOpen}
                    onClick={() =>
                      setExpandedGroups((prev) => ({
                        ...prev,
                        [group.id]: !isOpen,
                      }))
                    }
                  >
                    <span className="s02-nav-accordion-left">
                      <span className={`s02-domain-badge tone-${group.tone}`} aria-hidden="true">
                        <NavGroupIcon groupId={group.id} size={14} strokeWidth={1.9} />
                      </span>
                      <span className="s02-nav-group-title">{group.label}</span>
                    </span>
                    <span className="s02-nav-accordion-right">
                      <span className="s02-nav-count">{group.items.length}</span>
                      <ChevronRight
                        size={13}
                        strokeWidth={2.2}
                        className={`s02-accordion-chevron ${isOpen ? 'is-open' : ''}`}
                        aria-hidden="true"
                      />
                    </span>
                  </button>

                  {isOpen && (
                    <div className="s02-nav-tree">
                      {group.items.map((item) => {
                        const isActive = item.tab === activeTab;
                        return (
                          <button
                            key={item.tab}
                            type="button"
                            className={`s02-nav-item ${isActive ? 'is-active' : ''}`}
                            aria-current={isActive ? 'page' : undefined}
                            title={item.subtitle}
                            onClick={() => handleNavigate(item.tab)}
                          >
                            <span className="app-nav-item-main">
                              <span className="app-nav-item-icon" aria-hidden="true">
                                <WorkspaceIcon tab={item.tab} size={14} strokeWidth={1.8} />
                              </span>
                              <span className="app-nav-item-copy">
                                <span className="s02-nav-item-text">{item.label}</span>
                                {normalizedQuery && (
                                  <span className="app-nav-item-hint">{item.subtitle}</span>
                                )}
                              </span>
                            </span>
                            {typeof item.step === 'number' && (
                              <span className="app-nav-step-badge" aria-hidden="true">
                                {item.step}
                              </span>
                            )}
                          </button>
                        );
                      })}
                    </div>
                  )}
                </div>
              );
            })
          )}
        </nav>

        <div className="s02-sidebar-footer">
          <button type="button" className="s02-signout-btn" onClick={onSignOut}>
            <LogOut size={14} strokeWidth={2} aria-hidden="true" />
            <span>Sign out</span>
          </button>
        </div>
      </aside>
    </>
  );
}
