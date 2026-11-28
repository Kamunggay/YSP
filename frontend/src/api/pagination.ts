import { apiGet, buildQuery, ContractApiError } from './client.ts';
import type { ApiEnvelope } from './types.ts';

export async function readAuthorizedPages<T>(
  path: string,
  current: () => boolean,
  selectors: Record<string, string> = {},
): Promise<T[]> {
  for (let attempt = 0; ; attempt += 1) {
    const rows: T[] = [];
    const cursors = new Set<string>();
    let cursor: string | null = null;
    try {
      do {
        if (!current()) return [];
        const page: ApiEnvelope<T[]> = await apiGet<T[]>(path + buildQuery({ ...selectors, limit: '100', cursor }));
        if (!current()) return [];
        rows.push(...page.data);
        cursor = page.page?.next_cursor ?? null;
        if (cursor && cursors.has(cursor)) throw new Error('Results could not be loaded. Refresh and try again.');
        if (cursor) cursors.add(cursor);
      } while (cursor);
      return rows;
    } catch (failure) {
      if (attempt > 0 || !(failure instanceof ContractApiError) || failure.code !== 'snapshot_stale') throw failure;
    }
  }
}
