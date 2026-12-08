import assert from 'node:assert/strict';
import test from 'node:test';
import {
  actionBlockReason,
  actionBlockReasonWithContext,
  eitherActionBlockReason,
  hasWorkflowEntryAccess,
  isActionPermitted,
  isActionPermittedWithContext,
} from '../src/api/access.ts';
import { apiGet, ContractApiError, setOnAccessDeniedHandler } from '../src/api/client.ts';
import type {
  ActionState,
  ChapterAccessSnapshot,
  ChapterActionAccess,
  ChapterContext,
  SessionProjection,
} from '../src/api/types.ts';
import {
  WORKFLOW_REGISTRY,
  canEnterWorkflowTab,
  getVisibleNavGroups,
  getVisibleQuickLaunchRoutes,
  getWorkflowByTab,
  normalizeAppPath,
  resolveGuardDecision,
  resolvePathname,
} from '../src/routing/workflowRegistry.ts';

function makeAction(
  action: string,
  state: ActionState,
  requiredDuties: string[] = ['CHAPTER_HEAD'],
  blockers: ChapterActionAccess['blockers'] = [],
): ChapterActionAccess {
  return {
    action,
    state,
    required_duties: requiredDuties,
    blockers,
  };
}

function makeSnapshot(
  chapterId: string,
  actions: ChapterActionAccess[],
): ChapterAccessSnapshot {
  return {
    chapter_id: chapterId,
    user_id: 'user-stage5-test',
    authority_version: 7,
    setup_version: 3,
    checked_at: '2026-12-07T08:00:00Z',
    actions,
  };
}

function makeContext(chapterId: string, duties: string[]): ChapterContext {
  return {
    user_id: 'user-stage5-test',
    checked_at: '2026-12-07T08:00:00Z',
    membership: {
      id: 'mem-1',
      chapter: {
        id: chapterId,
        reference: 'CH-CEBU',
        display_name: 'Cebu Chapter',
        created_at: '2026-01-01T00:00:00Z',
      },
      duties,
      authority_version: 7,
      duty_grants: duties.map((duty, i) => ({
        id: `grant-${i}`,
        duty,
        scope: { unit_id: null, limit_php: null },
        effective_from: '2026-01-01T00:00:00Z',
        effective_until: null,
      })),
    },
  };
}

function makeSnapshotFromAllowed(
  chapterId: string,
  allowedMap: Record<string, string[]>,
  setupBlockedKeys: Record<string, { settingKey: string; ownerDuty: string }> = {},
): ChapterAccessSnapshot {
  const actions: ChapterActionAccess[] = [];
  for (const [action, duties] of Object.entries(allowedMap)) {
    const setup = setupBlockedKeys[action];
    actions.push(
      makeAction(
        action,
        setup ? 'setup_blocked' : 'allowed',
        duties,
        setup ? [{ setting_key: setup.settingKey, owner_duty: setup.ownerDuty }] : [],
      ),
    );
  }
  return makeSnapshot(chapterId, actions);
}

const AUTH_SESSION: SessionProjection = {
  state: 'authenticated',
  user: {
    id: 'user-stage5-test',
    email: 'glenn@ysp.local',
    display_name: 'Glenn Test',
    account_status: 'active',
  },
  mfa: {
    enrolled: true,
    verified: true,
    pending_enrollment: false,
    recovery_codes_remaining: 5,
  },
  idle_expires_at: '2026-12-07T12:00:00Z',
  absolute_expires_at: '2026-12-07T20:00:00Z',
};

const CONTINUATION_SESSION: SessionProjection = {
  state: 'continuation',
  user: {
    id: 'user-stage5-test',
    email: 'glenn@ysp.local',
    display_name: 'Glenn Test',
    account_status: 'active',
  },
  mfa: {
    enrolled: true,
    verified: false,
    pending_enrollment: false,
    recovery_codes_remaining: 5,
  },
  next_step: 'verify_totp',
};

test('Issue #65: fail-closed access evaluation rejects null, mismatched chapter, and phantom keys', () => {
  assert.equal(isActionPermitted(null, 'rf.read'), false);
  assert.match(actionBlockReason(null, 'rf.read') ?? '', /permissions/i);
  assert.equal(hasWorkflowEntryAccess(null, ['rf.read']), 'loading');
  assert.equal(canEnterWorkflowTab(null, 'requisitions'), 'loading');

  const access = makeSnapshot('ch-1', [
    makeAction('rf.read', 'allowed', ['COMMITTEE_REQUESTER']),
    makeAction('ipc.read', 'allowed', ['INVENTORY']),
    makeAction('opening_rm.read', 'allowed', ['INVENTORY']),
    makeAction('opening.result.read', 'allowed', ['INVENTORY']),
    makeAction('rf.approve', 'context_required', ['BUDGET_APPROVER']),
    makeAction('rf.draft', 'setup_blocked', ['COMMITTEE_REQUESTER'], [
      { setting_key: 'rf_numbering_prefix', owner_duty: 'CHAPTER_HEAD' },
    ]),
    makeAction('issue.post', 'duty_denied', ['INVENTORY', 'DISPATCH']),
  ]);

  // Chapter mismatch fails closed as loading rather than leaking prior chapter duties.
  assert.equal(hasWorkflowEntryAccess(access, ['rf.read'], 'ch-other'), 'loading');
  assert.equal(canEnterWorkflowTab(access, 'requisitions', 'ch-other'), 'loading');

  // Phantom key opening.read is never aliased and fails closed.
  assert.equal(isActionPermitted(access, 'opening.read'), false);
  assert.match(actionBlockReason(access, 'opening.read') ?? '', /not permitted/i);
  assert.equal(isActionPermitted(access, 'ipc.read'), true);
  assert.equal(isActionPermitted(access, 'opening_rm.read'), true);
  assert.equal(isActionPermitted(access, 'opening.result.read'), true);

  // allowed and context_required both permit UI action checks (backend enforces record scope).
  assert.equal(isActionPermitted(access, 'rf.read'), true);
  assert.equal(isActionPermitted(access, 'rf.approve'), true);
  assert.equal(actionBlockReason(access, 'rf.approve'), null);

  // setup_blocked keeps workflow entry accessible so setup blocker messaging can be seen,
  // while blocking execution of the button with the setup blocker explanation.
  assert.equal(isActionPermitted(access, 'rf.draft'), false);
  assert.match(actionBlockReason(access, 'rf.draft') ?? '', /chapter setup/i);
  assert.equal(hasWorkflowEntryAccess(access, ['rf.draft'], 'ch-1'), 'allowed');

  // duty_denied blocks both action and entry access.
  assert.equal(isActionPermitted(access, 'issue.post'), false);
  assert.match(actionBlockReason(access, 'issue.post') ?? '', /Inventory|INVENTORY/i);
  assert.equal(hasWorkflowEntryAccess(access, ['issue.post'], 'ch-1'), 'denied');

  // eitherActionBlockReason permits when any of the alternatives is allowed.
  assert.equal(eitherActionBlockReason(access, 'issue.post', 'ipc.read'), null);
  assert.match(eitherActionBlockReason(access, 'issue.post', 'opening.read') ?? '', /Inventory|INVENTORY/i);
});

test('Issue #65: supplier_followups.manage and .resolve derive accurately from chapterContext duties', () => {
  const access = makeSnapshot('ch-1', [makeAction('supplier_followups.read', 'allowed', ['PURCHASING'])]);

  // Missing or mismatched context fails closed.
  assert.equal(isActionPermittedWithContext(access, null, 'supplier_followups.manage'), false);
  assert.equal(
    isActionPermittedWithContext(access, makeContext('ch-other', ['PURCHASING']), 'supplier_followups.manage'),
    false,
  );

  // Reviewer without PURCHASING/BUDGET_APPROVER/CHAPTER_HEAD cannot manage/resolve.
  const reviewerCtx = makeContext('ch-1', ['INDEPENDENT_REVIEWER']);
  assert.equal(isActionPermittedWithContext(access, reviewerCtx, 'supplier_followups.manage'), false);
  assert.match(
    actionBlockReasonWithContext(access, reviewerCtx, 'supplier_followups.manage') ?? '',
    /Purchasing Officer/i,
  );

  // Purchasing, Budget Approver, or Chapter Head can manage & resolve.
  for (const duty of ['PURCHASING', 'BUDGET_APPROVER', 'CHAPTER_HEAD']) {
    const ctx = makeContext('ch-1', [duty]);
    assert.equal(isActionPermittedWithContext(access, ctx, 'supplier_followups.manage'), true);
    assert.equal(isActionPermittedWithContext(access, ctx, 'supplier_followups.resolve'), true);
    assert.equal(actionBlockReasonWithContext(access, ctx, 'supplier_followups.resolve'), null);
  }
});

test('Issue #65 Layer 1: sidebar navigation and quick launch filter by persona and omit empty groups', () => {
  // 1) COMMITTEE_REQUESTER: only /requisitions visible; 5 empty groups omitted.
  const requesterAccess = makeSnapshotFromAllowed('ch-1', {
    'rf.read': ['COMMITTEE_REQUESTER'],
    'rf.draft': ['COMMITTEE_REQUESTER'],
    'rf.submit': ['COMMITTEE_REQUESTER'],
  });
  const reqNav = getVisibleNavGroups(requesterAccess, 'ch-1');
  assert.equal(reqNav.loading, false);
  assert.equal(reqNav.groups.length, 1);
  assert.equal(reqNav.groups[0].id, 'requests');
  assert.deepEqual(
    reqNav.groups[0].items.map((i) => i.tab),
    ['requisitions'],
  );
  assert.deepEqual(
    getVisibleQuickLaunchRoutes(requesterAccess, 'ch-1').map((r) => r.tab),
    ['requisitions'],
  );

  // 2) RECEIVING: sees Opening Receipts / Signed Docs / Stock / Reservations & Holds / Receiving / Donations,
  // but does NOT see /actual-issues (RECEIVING lacks issue.prepare & issue.post).
  const receivingAccess = makeSnapshotFromAllowed('ch-1', {
    'opening_rm.read': ['RECEIVING'],
    'evidence.read': ['RECEIVING'],
    'stock.read': ['RECEIVING'],
    'receiving.read': ['RECEIVING'],
    'da.read': ['RECEIVING'],
  });
  const rcvTabs = getVisibleQuickLaunchRoutes(receivingAccess, 'ch-1').map((r) => r.tab);
  assert.ok(rcvTabs.includes('opening'));
  assert.ok(rcvTabs.includes('reservations_holds'));
  assert.ok(rcvTabs.includes('receiving_discrepancies'));
  assert.ok(!rcvTabs.includes('actual_issues'));
  assert.ok(!rcvTabs.includes('sales_finance_clocks'));
  assert.ok(!rcvTabs.includes('booth_pos_manual'));

  // 3) INVENTORY: sees Stage 3 Sales Orders (sales_orders.read / reserve / release),
  // but NOT Sales Finance Clocks (payments/invoices denied) and NOT Requisitions/Procurement RepF.
  const inventoryAccess = makeSnapshotFromAllowed('ch-1', {
    'catalogue.read': ['INVENTORY'],
    'ipc.read': ['INVENTORY'],
    'opening_rm.read': ['INVENTORY'],
    'evidence.read': ['INVENTORY'],
    'stock.read': ['INVENTORY'],
    'issue.prepare': ['INVENTORY'],
    'issue.post': ['INVENTORY'],
    'alerts.read': ['INVENTORY'],
    'allocation_queue.read': ['INVENTORY'],
    'sales_orders.read': ['INVENTORY'],
    'customer_releases.read': ['INVENTORY'],
    'booth_returns.read': ['INVENTORY'],
    'adjs.read': ['INVENTORY'],
  });
  const invTabs = getVisibleQuickLaunchRoutes(inventoryAccess, 'ch-1').map((r) => r.tab);
  assert.ok(invTabs.includes('actual_issues'));
  assert.ok(invTabs.includes('sales_buyers_orders'));
  assert.ok(invTabs.includes('sales_customer_releases'));
  assert.ok(!invTabs.includes('sales_finance_clocks'));
  assert.ok(!invTabs.includes('booth_pos_manual'));

  // 4) BOOTH_CASHIER: sees POS & Manual OR and Booth Closeout, not Track 1 Sales Orders or Procurement.
  const cashierAccess = makeSnapshotFromAllowed('ch-1', {
    'booth_sales.read': ['BOOTH_CASHIER'],
    'booth_sales.record': ['BOOTH_CASHIER'],
    'booth_manual_or.read': ['BOOTH_CASHIER'],
    'booth_remittances.read': ['BOOTH_CASHIER'],
    'booth_remittances.manage': ['BOOTH_CASHIER'],
    'alerts.read': ['BOOTH_CASHIER'],
  });
  const cashierTabs = getVisibleQuickLaunchRoutes(cashierAccess, 'ch-1').map((r) => r.tab);
  assert.ok(cashierTabs.includes('booth_pos_manual'));
  assert.ok(cashierTabs.includes('booth_closeout_adj'));
  assert.ok(!cashierTabs.includes('sales_buyers_orders'));
  assert.ok(!cashierTabs.includes('requisitions'));

  // 5) CHAPTER_HEAD with all registry entry actions sees all 6 nav groups and all 19 workspaces.
  const allActions: Record<string, string[]> = {};
  for (const route of WORKFLOW_REGISTRY) {
    for (const action of route.entryActions) {
      allActions[action] = ['CHAPTER_HEAD'];
    }
  }
  const headAccess = makeSnapshotFromAllowed('ch-1', allActions);
  const headNav = getVisibleNavGroups(headAccess, 'ch-1');
  assert.equal(headNav.groups.length, 6);
  assert.equal(getVisibleQuickLaunchRoutes(headAccess, 'ch-1').length, 19);
});

test('Issue #65 Layer 2: canonical URL paths map uniquely and RequirePermission guard stays fail-closed', () => {
  assert.equal(WORKFLOW_REGISTRY.length, 20);
  const uniquePaths = new Set(WORKFLOW_REGISTRY.map((entry) => entry.path));
  assert.equal(uniquePaths.size, 20);

  for (const route of WORKFLOW_REGISTRY) {
    const resolved = resolvePathname(route.path);
    assert.equal(resolved.kind, 'matched');
    if (resolved.kind === 'matched') {
      assert.equal(resolved.route.tab, route.tab);
    }
    assert.equal(getWorkflowByTab(route.tab).path, route.path);
  }

  assert.equal(normalizeAppPath('/booths/pos/?booth=1#section'), '/booths/pos');
  assert.equal(normalizeAppPath('/'), '/');
  assert.equal(resolvePathname('/unknown-route').kind, 'not_found');

  const posTarget = resolvePathname('/booths/pos');
  assert.equal(posTarget.kind, 'matched');

  // Continuation MFA state preserves auth_gate decision without overriding URL.
  assert.equal(
    resolveGuardDecision({
      session: CONTINUATION_SESSION,
      selectedChapterId: null,
      chapterAccess: null,
      target: posTarget,
    }),
    'auth_gate',
  );

  // Selected chapter with missing or stale /accessSnapshot -> loading_access (fail closed).
  assert.equal(
    resolveGuardDecision({
      session: AUTH_SESSION,
      selectedChapterId: 'ch-2',
      chapterAccess: null,
      target: posTarget,
    }),
    'loading_access',
  );
  assert.equal(
    resolveGuardDecision({
      session: AUTH_SESSION,
      selectedChapterId: 'ch-2',
      chapterAccess: makeSnapshot('ch-1', [makeAction('booth_sales.read', 'allowed')]),
      target: posTarget,
    }),
    'loading_access',
  );

  // Denied user visiting /booths/pos directly -> unauthorized.
  const deniedAccess = makeSnapshot('ch-1', [
    makeAction('booth_sales.read', 'duty_denied', ['BOOTH_CASHIER']),
    makeAction('booth_manual_or.read', 'duty_denied', ['BOOTH_CASHIER']),
  ]);
  assert.equal(
    resolveGuardDecision({
      session: AUTH_SESSION,
      selectedChapterId: 'ch-1',
      chapterAccess: deniedAccess,
      target: posTarget,
    }),
    'unauthorized',
  );

  // setup_blocked holder is allowed to open workspace to inspect setup blocker details.
  const setupBlockedAccess = makeSnapshotFromAllowed(
    'ch-1',
    { 'booth_sales.read': ['BOOTH_CASHIER'] },
    { 'booth_sales.read': { settingKey: 'pos_terms', ownerDuty: 'CHAPTER_HEAD' } },
  );
  assert.equal(
    resolveGuardDecision({
      session: AUTH_SESSION,
      selectedChapterId: 'ch-1',
      chapterAccess: setupBlockedAccess,
      target: posTarget,
    }),
    'allowed',
  );

  // Unknown path after authentication -> not_found.
  assert.equal(
    resolveGuardDecision({
      session: AUTH_SESSION,
      selectedChapterId: 'ch-1',
      chapterAccess: deniedAccess,
      target: resolvePathname('/no-such-workspace'),
    }),
    'not_found',
  );

  // Missing chapter when opening a workspace -> select_chapter; / -> allowed.
  assert.equal(
    resolveGuardDecision({
      session: AUTH_SESSION,
      selectedChapterId: null,
      chapterAccess: null,
      target: posTarget,
    }),
    'select_chapter',
  );
  assert.equal(
    resolveGuardDecision({
      session: AUTH_SESSION,
      selectedChapterId: null,
      chapterAccess: null,
      target: resolvePathname('/'),
    }),
    'allowed',
  );
});

test('Issue #65 Layer 3: HTTP 403 duty_denied and policy_blocked trigger access refresh callback without swallowing error', async () => {
  const originalFetch = globalThis.fetch;
  const triggeredCodes: string[] = [];

  setOnAccessDeniedHandler((err) => {
    triggeredCodes.push(err.code);
  });

  try {
    for (const code of ['duty_denied', 'policy_blocked', 'not_member'] as const) {
      globalThis.fetch = (async () =>
        new Response(
          JSON.stringify({
            error: {
              code,
              message: `Denied via ${code}`,
              details: {},
            },
          }),
          {
            status: 403,
            headers: { 'Content-Type': 'application/json' },
          },
        )) as typeof fetch;

      await assert.rejects(
        () => apiGet('/api/v1/chapters/ch-1/internal-rfs'),
        (err: unknown) => err instanceof ContractApiError && err.status === 403 && err.code === code,
      );
    }

    assert.deepEqual(triggeredCodes, ['duty_denied', 'policy_blocked']);
  } finally {
    setOnAccessDeniedHandler(null);
    globalThis.fetch = originalFetch;
  }
});
