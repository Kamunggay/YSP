import type { ReactNode } from 'react';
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
              <div>
                <h1 className="p03-main-title">Checking chapter permissions...</h1>
                <p className="form-card-subtitle">
                  Verifying your current chapter duties before loading this workspace.
                </p>
              </div>
              <button
                type="button"
                className="btn-batcave-secondary p03-shrink-btn"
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

  if (decision === 'select_chapter') {
    return (
      <main className="p03-workspace-shell" data-testid="require-permission-select-chapter">
        <div className="p03-workspace-inner">
          <section className="p03-card surface-card">
            <div className="p03-card-header-row">
              <div>
                <h1 className="p03-main-title">Select a Chapter</h1>
                <p className="form-card-subtitle">
                  Choose an authorized chapter in My Work before opening chapter operations.
                </p>
              </div>
              <button
                type="button"
                className="btn-batcave-primary p03-shrink-btn"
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
              <div>
                <h1 className="p03-main-title">Workflow route not found</h1>
                <p className="form-card-subtitle">
                  The requested path does not match an active workspace in YSP Chapter Operations.
                </p>
              </div>
              <button
                type="button"
                className="btn-batcave-primary p03-shrink-btn"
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
            <div>
              <h1 className="p03-main-title">Not authorized for this workflow in your current chapter</h1>
              <p className="form-card-subtitle">
                {chapterDisplay
                  ? `Your assigned roles in ${chapterDisplay} do not grant entry to this workflow.`
                  : 'Your assigned roles in the current chapter do not grant entry to this workflow.'}
                {membershipCount > 1
                  ? ' If you hold duties for this workflow in another chapter, return to My Work to switch chapters.'
                  : ''}
              </p>
            </div>
            <button
              type="button"
              className="btn-batcave-primary p03-shrink-btn"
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
