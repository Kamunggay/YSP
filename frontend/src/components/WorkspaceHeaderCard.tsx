import type { ReactNode } from 'react';
import { ArrowLeft, RotateCw, Search } from 'lucide-react';

export interface WorkspaceHeaderTab<T extends string = string> {
  id: T;
  label: string;
}

export interface WorkspaceHeaderCardProps<T extends string = string> {
  title: string;
  headingId?: string;
  searchId?: string;
  searchValue?: string;
  onSearchChange?: (next: string) => void;
  searchPlaceholder?: string;
  searchAriaLabel?: string;
  badgeText?: string;
  onRefresh?: () => void;
  refreshDisabled?: boolean;
  refreshLabel?: string;
  tabs?: readonly WorkspaceHeaderTab<T>[];
  activeTab?: T;
  onSelectTab?: (id: T) => void;
  tabsAriaLabel?: string;
  extraControls?: ReactNode;
  onBack?: () => void;
  backLabel?: string;
}

/**
 * Unified BatCave workspace header matching the Stage 1 gold-standard layout:
 * Row 1: Pill search/filter bar + high-contrast Refresh button.
 * Row 2: Geist Pixel workspace title + segmented view pill tabs + Back to My Work button.
 */
export function WorkspaceHeaderCard<T extends string = string>({
  title,
  headingId,
  searchId,
  searchValue = '',
  onSearchChange,
  searchPlaceholder = 'Filter records by reference, item, or status...',
  searchAriaLabel,
  badgeText,
  onRefresh,
  refreshDisabled = false,
  refreshLabel = 'Refresh',
  tabs,
  activeTab,
  onSelectTab,
  tabsAriaLabel = 'Workspace views',
  extraControls,
  onBack,
  backLabel = 'My Work',
}: WorkspaceHeaderCardProps<T>) {
  const showTopRow = Boolean(onSearchChange || onRefresh || badgeText);

  return (
    <header className="p03-top-header surface-card">
      {showTopRow && (
        <div className="p03-header-search-row">
          {onSearchChange ? (
            <div className="p03-search-input-wrap">
              <Search
                size={15}
                strokeWidth={2}
                className="p03-search-icon"
                aria-hidden="true"
              />
              <input
                id={searchId}
                type="search"
                className="form-control p03-search-input"
                value={searchValue}
                onChange={(e) => onSearchChange(e.target.value)}
                placeholder={searchPlaceholder}
                aria-label={searchAriaLabel ?? searchPlaceholder}
              />
            </div>
          ) : (
            <div style={{ flex: 1 }} />
          )}

          <div className="p03-search-meta">
            {badgeText && <span className="p03-version-pill">{badgeText}</span>}
            {onSearchChange && searchValue.trim().length > 0 && (
              <button
                type="button"
                className="p03-search-clear-btn"
                onClick={() => onSearchChange('')}
              >
                Clear
              </button>
            )}
            {onRefresh && (
              <button
                type="button"
                className="p03-search-action-btn"
                disabled={refreshDisabled}
                onClick={onRefresh}
              >
                <RotateCw size={13} strokeWidth={2.2} aria-hidden="true" />
                <span>{refreshLabel}</span>
              </button>
            )}
          </div>
        </div>
      )}

      <div className={showTopRow ? 'p03-header-nav-row' : 'p03-header-nav-row p03-header-nav-solo'}>
        <div className="p03-header-left">
          <h1 id={headingId} className="p03-main-title">
            {title}
          </h1>
        </div>
        <div className="p03-header-controls">
          {tabs && tabs.length > 0 && onSelectTab && (
            <div className="p03-filter-pill-bar" role="tablist" aria-label={tabsAriaLabel}>
              {tabs.map((tab) => (
                <button
                  key={tab.id}
                  type="button"
                  role="tab"
                  aria-selected={activeTab === tab.id}
                  className={`p03-filter-pill ${activeTab === tab.id ? 'is-active' : ''}`}
                  onClick={() => onSelectTab(tab.id)}
                >
                  {tab.label}
                </button>
              ))}
            </div>
          )}
          {extraControls}
          {onBack && (
            <button
              type="button"
              className="btn-batcave-secondary p03-shrink-btn p04-back-btn"
              onClick={onBack}
            >
              <ArrowLeft size={14} strokeWidth={2} aria-hidden="true" />
              <span>{backLabel.replace(/^←\s*/, '')}</span>
            </button>
          )}
        </div>
      </div>
    </header>
  );
}
