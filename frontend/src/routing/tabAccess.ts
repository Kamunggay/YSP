import { actionBlockReason, isActionPermitted } from '../api/access.ts';
import type { ChapterAccessSnapshot } from '../api/types.ts';

export interface PermittedTabSpec<TId extends string> {
  id: TId;
  label: string;
  requiredActions?: readonly string[];
  requireAll?: boolean;
}

export function filterPermittedTabs<TId extends string>(
  tabs: ReadonlyArray<PermittedTabSpec<TId>>,
  chapterAccess: ChapterAccessSnapshot | null,
  chapterId: string,
): Array<{ id: TId; label: string }> {
  if (!chapterAccess || chapterAccess.chapter_id !== chapterId) {
    return tabs.map(({ id, label }) => ({ id, label }));
  }

  return tabs
    .filter((tab) => {
      if (!tab.requiredActions || tab.requiredActions.length === 0) {
        return true;
      }
      return tab.requireAll
        ? tab.requiredActions.every((action) => isActionPermitted(chapterAccess, action))
        : tab.requiredActions.some((action) => isActionPermitted(chapterAccess, action));
    })
    .map(({ id, label }) => ({ id, label }));
}

export function resolveActivePermittedTab<TId extends string>(
  activeTab: TId,
  permittedTabs: ReadonlyArray<{ id: TId }>,
): TId | null {
  if (permittedTabs.some((tab) => tab.id === activeTab)) {
    return activeTab;
  }
  return permittedTabs[0]?.id ?? null;
}

export function isRequisitionDraftReadOnly(
  chapterAccess: ChapterAccessSnapshot | null,
  chapterId: string,
): { readOnly: boolean; reason: string | null } {
  if (!chapterAccess || chapterAccess.chapter_id !== chapterId) {
    return { readOnly: false, reason: null };
  }
  const reason = actionBlockReason(chapterAccess, 'rf.draft');
  return {
    readOnly: reason !== null,
    reason,
  };
}

export function isBuyersDirectoryReadOnly(
  chapterAccess: ChapterAccessSnapshot | null,
  chapterId: string,
): { readOnly: boolean; reason: string | null } {
  if (!chapterAccess || chapterAccess.chapter_id !== chapterId) {
    return { readOnly: false, reason: null };
  }
  const reason = actionBlockReason(chapterAccess, 'buyers.manage');
  return {
    readOnly: reason !== null,
    reason,
  };
}
