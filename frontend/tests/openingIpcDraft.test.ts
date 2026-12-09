import assert from 'node:assert/strict';
import test from 'node:test';
import {
  savedIpcInput,
  toIpcMaterial,
  type IpcDraftRecord,
} from '../src/workspaces/openingIpcDraft.ts';
import { filterEvidenceTargetOptions } from '../src/workspaces/paperEvidenceOptions.ts';
import { toWireEvidenceBinding } from '../src/components/structuredInputHelpers.ts';

test('saving a corrected IPC selection preserves the rest of the saved draft', () => {
  const material: IpcDraftRecord['material'] = {
    cutoff_at: '2026-11-26T00:00:00.000000Z',
    informal_movements_suspended: true,
    count_team: [
      { user_id: 'keeper', regular_custodian: true },
      { user_id: 'previous-counter', regular_custodian: false },
    ],
    policies: [{ setting_key: 'ipc_authorization', policy_id: 'policy', version: 3 }],
    notes: 'Opening stock assessment',
    lines: [{
      line_id: 'line',
      item_id: 'item',
      variant_id: 'variant',
      variant_material_version: 3,
      unit_id: 'unit',
      unit_material_version: 2,
      quantity_scale: 2,
      historical_variant_label: 'Historical shirt description',
      location_id: 'location',
      location_material_version: 4,
      regular_custodian_ids: ['keeper', 'previous-counter'],
      condition: 'damaged',
      counted_quantity: '2.50',
      unit_value: null,
      valuation_basis: null,
      provenance_reference: ' Previous stock register ',
      restrictions: {
        state: 'bounded',
        allowed_uses: ['internal_use'],
        event_ids: ['event'],
        requesting_unit_ids: ['unit'],
        effective_from: '2026-11-26T00:00:00.000000Z',
        effective_until: '2027-11-26T00:00:00.000000Z',
        interpretation_id: 'interpretation',
        source_condition_reference: 'Donor condition reference',
      },
    }],
  };

  const draft = savedIpcInput(material);
  assert.deepEqual(toIpcMaterial(draft), material);
  draft.team = [draft.team[0], { user_id: 'next-counter', regular_custodian: false }];
  draft.ipcLines[0] = { ...draft.ipcLines[0], regular_custodian_ids: ['keeper', 'next-counter'] };

  assert.deepEqual(toIpcMaterial(draft), {
    ...material,
    count_team: [
      { user_id: 'keeper', regular_custodian: true },
      { user_id: 'next-counter', regular_custodian: false },
    ],
    lines: [{ ...material.lines[0], regular_custodian_ids: ['keeper', 'next-counter'] }],
  });
});

test('a saved draft with no team or lines retains empty selections on save', () => {
  const material: IpcDraftRecord['material'] = {
    cutoff_at: null,
    informal_movements_suspended: false,
    count_team: [],
    policies: [],
    lines: [],
    notes: null,
  };

  assert.deepEqual(toIpcMaterial(savedIpcInput(material)), material);
});

test('opening_receipt target picker includes Opening Count before an Opening RM exists and Opening RM once created', () => {
  const onlyIpc = [
    { id: 'ipc-1', badge: 'Opening Count', primaryLabel: 'IPC-1' },
    { id: 'lot-1', badge: 'Lot', primaryLabel: 'LOT-1' },
  ];
  assert.deepEqual(
    filterEvidenceTargetOptions('opening_receipt', onlyIpc).map((o) => o.id),
    ['ipc-1'],
  );

  const withRm = [
    ...onlyIpc,
    { id: 'rm-1', badge: 'Opening RM', primaryLabel: 'RM-1' },
  ];
  assert.deepEqual(
    filterEvidenceTargetOptions('opening_receipt', withRm).map((o) => o.id),
    ['ipc-1', 'rm-1'],
  );

  const wireBinding = toWireEvidenceBinding({
    evidence_id: ' ev-ipc-1 ',
    version_id: ' ver-ipc-1 ',
    attachments: [{ attachment_id: ' att-1 ', sha256: ` ${'a'.repeat(64)} ` }],
  });
  assert.deepEqual(wireBinding, {
    evidence_id: 'ev-ipc-1',
    version_id: 'ver-ipc-1',
    attachments: [{ attachment_id: 'att-1', sha256: 'a'.repeat(64) }],
  });
});
