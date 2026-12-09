import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { ContractApiError } from '../src/api/client.ts';
import type { ChapterAccessSnapshot } from '../src/api/types.ts';
import { extractSetupBlockers, formatSetupBlockerLine } from '../src/components/setupBlockerFormat.ts';
import {
  filterPermittedTabs,
  isBuyersDirectoryReadOnly,
  isRequisitionDraftReadOnly,
  resolveActivePermittedTab,
} from '../src/routing/tabAccess.ts';
import { canEnterWorkflowTab } from '../src/routing/workflowRegistry.ts';
import {
  autoBindEffectivePolicies,
  eligibleCountingOfficers,
  evaluatePinnedPolicy,
  type ChapterOpeningSetup,
  type OpeningPolicyCandidate,
} from '../src/workspaces/openingIpcDraft.ts';

function makeAccess(chapterId: string, allowedActions: string[]): ChapterAccessSnapshot {
  const allowed = new Set(allowedActions);
  const allActions = [
    'ipc.read',
    'ipc.count',
    'ipc.draft',
    'rf.read',
    'rf.draft',
    'rf.approve',
    'buyers.read',
    'buyers.manage',
    'sales_orders.read',
    'customer_releases.read',
    'booths.read',
    'adjs.read',
    'financial_resolutions.read',
    'supplier_followups.read',
    'alerts.read',
    'reports.booths.read',
    'reports.finance.read',
    'reports.control.read',
  ];
  return {
    chapter_id: chapterId,
    duties: [],
    actions: allActions.map((action) => ({
      action,
      state: allowed.has(action) ? 'allowed' : 'duty_denied',
      required_duties: [],
      blocker: null,
    })),
  };
}

describe('setupBlockerFormat', () => {
  it('extracts and formats setup blocker details from ContractApiError envelopes', () => {
    const err = new ContractApiError(422, 'chapter_setup_incomplete', 'Complete the required chapter setup first.', {
      extra: {
        error: {
          code: 'chapter_setup_incomplete',
          message: 'Complete the required chapter setup first.',
          blockers: [
            {
              setting_key: 'valuation_rounding',
              state: 'unapproved',
              approval_owner: 'FINANCE',
              message: 'Approval by Finance Officer is required.',
            },
            {
              setting_key: 'ipc_authorization',
              state: 'missing',
              approval_owner: 'CHAPTER_HEAD',
            },
          ],
        },
      },
    });
    const blockers = extractSetupBlockers(err);
    assert.equal(blockers.length, 2);
    const valLine = formatSetupBlockerLine(blockers[0]);
    assert.match(`${valLine.title} ${valLine.detail}`, /Valuation Rounding.*Pending approval.*Finance Officer/);
    const authLine = formatSetupBlockerLine(blockers[1]);
    assert.match(`${authLine.title} ${authLine.detail}`, /Count Authorization Rule.*Not configured.*Chapter Head/);
  });
});

describe('openingIpcDraft helpers', () => {
  const p1Candidate: OpeningPolicyCandidate = {
    policy_id: 'p1',
    setting_key: 'ipc_authorization',
    version: 2,
    state: 'effective',
    approval_owner: 'CHAPTER_HEAD',
    subject_id: null,
    effective_from: '2026-12-01T00:00:00Z',
    effective_until: null,
    summary: 'Authorized cutoff & team',
    details: { count_team_ids: ['u-inv'] },
  };
  const p2Candidate: OpeningPolicyCandidate = {
    policy_id: 'p2',
    setting_key: 'reference_series',
    version: 1,
    state: 'effective',
    approval_owner: 'CHAPTER_HEAD',
    subject_id: null,
    effective_from: '2026-12-01T00:00:00Z',
    effective_until: null,
    summary: 'REH-IPC / REH-RM',
    details: { ipc_prefix: 'REH-IPC', rm_prefix: 'REH-RM' },
  };
  const p3Candidate: OpeningPolicyCandidate = {
    policy_id: 'p3',
    setting_key: 'valuation_rounding',
    version: 1,
    state: 'unapproved',
    approval_owner: 'FINANCE',
    subject_id: null,
    effective_from: null,
    effective_until: null,
    summary: 'PHP half_up',
    details: { currency: 'PHP' },
  };

  const setup: ChapterOpeningSetup = {
    chapter_id: 'ch-a',
    checked_at: '2026-12-09T00:00:00Z',
    ready_to_submit: false,
    approved_cutoff_at: '2026-12-08T00:00:00Z',
    prerequisites: [
      {
        setting_key: 'ipc_authorization',
        label: 'Opening Count Authorization',
        state: 'effective',
        approval_owner: 'CHAPTER_HEAD',
        effective: p1Candidate,
        candidates: [p1Candidate],
      },
      {
        setting_key: 'reference_series',
        label: 'Reference Numbering Rule',
        state: 'effective',
        approval_owner: 'CHAPTER_HEAD',
        effective: p2Candidate,
        candidates: [p2Candidate],
      },
      {
        setting_key: 'valuation_rounding',
        label: 'Valuation Rounding',
        state: 'unapproved',
        approval_owner: 'FINANCE',
        effective: null,
        candidates: [p3Candidate],
      },
    ],
    counting_officers: [
      {
        user_id: 'u-inv',
        display_name: 'Inventory Officer',
        public_id: 'inv@test',
        duties: ['INVENTORY'],
        authorized_by_policy: true,
      },
      {
        user_id: 'u-other-inv',
        display_name: 'Other Inventory Officer',
        public_id: 'other@test',
        duties: ['INVENTORY'],
        authorized_by_policy: false,
      },
    ],
  };

  it('auto-binds only effective prerequisites and evaluates stale pinned policies', () => {
    const autoBound = autoBindEffectivePolicies(setup);
    assert.deepEqual(autoBound, [
      { setting_key: 'ipc_authorization', policy_id: 'p1', version: '2' },
      { setting_key: 'reference_series', policy_id: 'p2', version: '1' },
    ]);

    const stale = evaluatePinnedPolicy([{ setting_key: 'ipc_authorization', policy_id: 'p1', version: '1' }], setup.prerequisites[0]);
    assert.equal(stale.status, 'pinned_invalid');
    assert.equal(stale.replacement?.version, 2);

    const stillGood = evaluatePinnedPolicy([{ setting_key: 'reference_series', policy_id: 'p2', version: '1' }], setup.prerequisites[1]);
    assert.equal(stillGood.status, 'bound_effective');
  });

  it('filters counting_officers using approved ipc_authorization count_team_ids', () => {
    const officers = eligibleCountingOfficers(setup, []);
    assert.deepEqual(officers.map((o) => o.user_id), ['u-inv']);
  });
});

describe('shared workspace access and tab filtering', () => {
  it('hides /stage4-reports for pure INVENTORY while permitting Booth Closeout workspace', () => {
    const invAccess = makeAccess('ch-a', [
      'alerts.read',
      'reports.control.read',
      'booths.read',
      'adjs.read',
      'buyers.read',
      'sales_orders.read',
      'customer_releases.read',
    ]);
    assert.equal(canEnterWorkflowTab(invAccess, 'stage4_alerts_reports', 'ch-a'), 'denied');
    assert.equal(canEnterWorkflowTab(invAccess, 'booth_closeout_adj', 'ch-a'), 'allowed');
    assert.equal(isBuyersDirectoryReadOnly(invAccess, 'ch-a').readOnly, true);

    const tabs = filterPermittedTabs(
      [
        { id: 'closeout' as const, label: 'Closeout', requiredActions: ['booths.read'] },
        { id: 'adj' as const, label: 'Adjustments', requiredActions: ['adjs.read'] },
        { id: 'finance' as const, label: 'Refunds', requiredActions: ['financial_resolutions.read'] },
        { id: 'supplier' as const, label: 'Suppliers', requiredActions: ['supplier_followups.read'] },
      ],
      invAccess,
      'ch-a',
    );
    assert.deepEqual(tabs.map((t) => t.id), ['closeout', 'adj']);
    assert.equal(resolveActivePermittedTab('finance', tabs), 'closeout');
  });

  it('marks RF editor read-only for approver without rf.draft while preserving rf.approve permission check', () => {
    const approverAccess = makeAccess('ch-a', ['rf.read', 'rf.approve']);
    const rfState = isRequisitionDraftReadOnly(approverAccess, 'ch-a');
    assert.equal(rfState.readOnly, true);
    assert.ok(rfState.reason);
  });
});
