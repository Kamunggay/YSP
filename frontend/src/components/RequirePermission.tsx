import type { ReactNode } from 'react';
import { ArrowLeft, Building2, FileQuestion, Loader2, ShieldAlert } from 'lucide-react';
import type { ChapterAccessSnapshot, SessionProjection } from '../api/types.ts';
import { resolveGuardDecision, type ResolvedRouteTarget } from '../routing/workflowRegistry.ts';

export interface RequirePermissionProps {
  session: SessionProjection | null;
  selectedChapterId: string | null;
  chapterAccess: ChapterAccessSnapshot | null;
  target: ResolvedRouteTarget;
  chapterDisplay: string | null;
  membershipCount: number;
  onReturnToMyWork: () => void;
  children: ReactNode;
}

export function RequirePermission({
  session,
  selectedChapterId,
  chapterAccess,
  target,
  chapterDisplay,
  membershipCount,
  onReturnToMyWork,
  children,
}: RequirePermissionProps) {
  const decision = resolveGuardDecision({
    session,
    selectedChapterId,
    chapterAccess,
    target,
  });

  if (decision === 'allowed') {
    return <>{children}</>;
  }

  if (decision === 'loading_access') {
    return (
      <main className="p03-workspace-shell" data-testid="require-permission-loading">
        <div className="p03-workspace-inner">
          <section className="p03-card surface-card" role="status">
            <div className="p03-card-header-row">
              <div className="batcave-alert-row">
                <span className="batcave-alert-icon is-info" aria-hidden="true">
                  <Loader2 size={17} strokeWidth={2} className="app-spin" />
                </span>
                <div>
                  <h1 className="p03-main-title">Checking chapter access...</h1>
                  <p className="form-card-subtitle">
                    Verifying your chapter roles before opening this page.
                  </p>
                </div>
              </div>
              <button
                type="button"
                className="btn-batcave-secondary p03-shrink-btn p04-back-btn"
                onClick={onReturnToMyWork}
              >
                <ArrowLeft size={14} strokeWidth={2} aria-hidden="true" />
                <span>My Work</span>
              </button>
            </div>
          </section>
        </div>
      </main>
    );
  }

  if (decision === 'select_chapter') {
    return (
      <main className="p03-workspace-shell" data-testid="require-permission-select-chapter">
        <div className="p03-workspace-inner">
          <section className="p03-card surface-card">
            <div className="p03-card-header-row">
              <div className="batcave-alert-row">
                <span className="batcave-alert-icon is-info" aria-hidden="true">
                  <Building2 size={17} strokeWidth={2} />
                </span>
                <div>
                  <h1 className="p03-main-title">Select a Chapter</h1>
                  <p className="form-card-subtitle">
                    Choose an active chapter in the sidebar or My Work before opening chapter pages.
                  </p>
                </div>
              </div>
              <button
                type="button"
                className="btn-batcave-primary p02-compact-btn p03-shrink-btn"
                onClick={onReturnToMyWork}
              >
                Return to My Work
              </button>
            </div>
          </section>
        </div>
      </main>
    );
  }

  if (decision === 'not_found') {
    return (
      <main className="p03-workspace-shell" data-testid="require-permission-not-found">
        <div className="p03-workspace-inner">
          <section className="p03-card surface-card">
            <div className="p03-card-header-row">
              <div className="batcave-alert-row">
                <span className="batcave-alert-icon is-warning" aria-hidden="true">
                  <FileQuestion size={17} strokeWidth={2} />
                </span>
                <div>
                  <h1 className="p03-main-title">Page not found</h1>
                  <p className="form-card-subtitle">
                    That address does not match an available page. Use the navigation menu on the left to pick a workspace.
                  </p>
                </div>
              </div>
              <button
                type="button"
                className="btn-batcave-primary p02-compact-btn p03-shrink-btn"
                onClick={onReturnToMyWork}
              >
                Return to My Work
              </button>
            </div>
          </section>
        </div>
      </main>
    );
  }

  return (
    <main className="p03-workspace-shell" data-testid="require-permission-denied">
      <div className="p03-workspace-inner">
        <section className="p03-card surface-card" role="alert">
          <div className="p03-card-header-row">
            <div className="batcave-alert-row">
              <span className="batcave-alert-icon is-error" aria-hidden="true">
                <ShieldAlert size={17} strokeWidth={2} />
              </span>
              <div>
                <h1 className="p03-main-title">Not available for your current role</h1>
                <p className="form-card-subtitle">
                  {chapterDisplay
                    ? `Your assigned roles in ${chapterDisplay} do not include access to this page.`
                    : 'Your assigned roles in the current chapter do not include access to this page.'}
                  {membershipCount > 1
                    ? ' If you handle this task in another chapter, switch chapters from the left menu.'
                    : ''}
                </p>
              </div>
            </div>
            <button
              type="button"
              className="btn-batcave-primary p02-compact-btn p03-shrink-btn"
              onClick={onReturnToMyWork}
            >
              Return to My Work
            </button>
          </div>
        </section>
      </div>
    </main>
  );
}
