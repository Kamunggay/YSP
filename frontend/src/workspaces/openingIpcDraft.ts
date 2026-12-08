import { newActionKey } from '../api/client.ts';

export interface IpcTeamMemberInput {
  user_id: string;
  regular_custodian: boolean;
}

export interface IpcPolicyBindingInput {
  setting_key: string;
  policy_id: string;
  version: string;
}

interface IpcRestrictions {
  state: 'unrestricted' | 'bounded' | 'uninterpreted';
  allowed_uses: string[];
  event_ids: string[];
  requesting_unit_ids: string[];
  effective_from: string | null;
  effective_until: string | null;
  interpretation_id: string | null;
  source_condition_reference: string | null;
}

export interface IpcLineInput {
  line_id: string;
  item_id: string;
  variant_id: string;
  variant_material_version: string;
  unit_id: string;
  unit_material_version: string;
  quantity_scale: string;
  historical_variant_label: string;
  location_id: string;
  location_material_version: string;
  regular_custodian_ids: string[];
  condition: 'usable' | 'damaged' | 'rejected';
  counted_quantity: string;
  unit_value: string;
  valuation_basis: string;
  provenance_reference: string;
  restrictions: IpcRestrictions;
}

export interface IpcDraftInput {
  cutoffAt: string;
  suspended: boolean;
  team: IpcTeamMemberInput[];
  policies: IpcPolicyBindingInput[];
  ipcLines: IpcLineInput[];
  notes: string;
}

export interface IpcDraftRecord {
  id: string;
  revision: number;
  material_version: number;
  material: {
    cutoff_at: string | null;
    informal_movements_suspended: boolean;
    count_team: IpcTeamMemberInput[];
    policies: Array<Omit<IpcPolicyBindingInput, 'version'> & { version: number }>;
    lines: Array<Omit<IpcLineInput,
      'variant_material_version' | 'unit_material_version' | 'location_material_version' |
      'quantity_scale' | 'counted_quantity' | 'unit_value' | 'valuation_basis' | 'provenance_reference'> & {
        variant_material_version: number;
        unit_material_version: number;
        location_material_version: number;
        quantity_scale: number;
        counted_quantity: string | null;
        unit_value: string | null;
        valuation_basis: string | null;
        provenance_reference: string | null;
      }>;
    notes: string | null;
  };
}

export function emptyIpcLine(): IpcLineInput {
  return {
    line_id: newActionKey(),
    item_id: '',
    variant_id: '',
    variant_material_version: '1',
    unit_id: '',
    unit_material_version: '1',
    quantity_scale: '0',
    historical_variant_label: '',
    location_id: '',
    location_material_version: '1',
    regular_custodian_ids: [],
    condition: 'usable',
    counted_quantity: '',
    unit_value: '',
    valuation_basis: '',
    provenance_reference: '',
    restrictions: {
      state: 'unrestricted',
      allowed_uses: [],
      event_ids: [],
      requesting_unit_ids: [],
      effective_from: null,
      effective_until: null,
      interpretation_id: null,
      source_condition_reference: null,
    },
  };
}

export const EMPTY_COUNTER: IpcTeamMemberInput = { user_id: '', regular_custodian: false };

export function savedIpcInput(material: IpcDraftRecord['material']): IpcDraftInput {
  return {
    cutoffAt: material.cutoff_at ?? '',
    suspended: material.informal_movements_suspended,
    team: material.count_team.length ? material.count_team : [EMPTY_COUNTER],
    policies: material.policies.map((policy) => ({ ...policy, version: String(policy.version) })),
    ipcLines: material.lines.map((line) => ({
      ...line,
      variant_material_version: String(line.variant_material_version),
      unit_material_version: String(line.unit_material_version),
      location_material_version: String(line.location_material_version),
      quantity_scale: String(line.quantity_scale),
      counted_quantity: line.counted_quantity ?? '',
      unit_value: line.unit_value ?? '',
      valuation_basis: line.valuation_basis ?? '',
      provenance_reference: line.provenance_reference ?? '',
    })),
    notes: material.notes ?? '',
  };
}

export function toIpcMaterial(ipcDraft: IpcDraftInput): IpcDraftRecord['material'] {
  const { cutoffAt, suspended, team, policies, ipcLines, notes } = ipcDraft;
  return {
    cutoff_at: cutoffAt.trim() || null,
    informal_movements_suspended: suspended,
    count_team: team.filter((member) => member.user_id !== ''),
    policies: policies
      .filter((p) => p.policy_id.trim() !== '')
      .map((p) => ({ setting_key: p.setting_key, policy_id: p.policy_id.trim(), version: Number.parseInt(p.version, 10) || 1 })),
    lines: ipcLines.map((l) => ({
      line_id: l.line_id.trim(),
      item_id: l.item_id.trim(),
      variant_id: l.variant_id.trim(),
      variant_material_version: Number.parseInt(l.variant_material_version, 10) || 1,
      unit_id: l.unit_id.trim(),
      unit_material_version: Number.parseInt(l.unit_material_version, 10) || 1,
      quantity_scale: Number.parseInt(l.quantity_scale, 10) || 0,
      historical_variant_label: l.historical_variant_label,
      location_id: l.location_id.trim(),
      location_material_version: Number.parseInt(l.location_material_version, 10) || 1,
      regular_custodian_ids: l.regular_custodian_ids,
      condition: l.condition,
      counted_quantity: l.counted_quantity.trim() || null,
      unit_value: l.unit_value.trim() || null,
      valuation_basis: l.valuation_basis || null,
      provenance_reference: l.provenance_reference || null,
      restrictions: l.restrictions,
    })),
    notes: notes || null,
  };
}

export const EVIDENCE_PICKER_BADGES_BY_PURPOSE: Record<string, readonly string[]> = {
  opening_receipt: ['Opening Count', 'Opening RM'],
  hold_clearance: ['Lot'],
  actual_issue: ['Request'],
  quotation_attachment: ['Purchase Request'],
  po_supplier_dr: ['Purchase Order', 'Receiving'],
  da_acknowledgment: ['Donation'],
  da_receipt: ['Receiving', 'Donation'],
  donor_restriction_resolution: ['Donation'],
  receiving_discrepancy: ['Discrepancy'],
  missing_source_hold: ['Hold'],
};

export function filterEvidenceTargetOptions<T extends { badge?: string }>(
  purpose: string,
  options: readonly T[],
): T[] {
  const preferred = EVIDENCE_PICKER_BADGES_BY_PURPOSE[purpose] ?? [];
  if (preferred.length === 0) return [...options];
  return options.filter((o) => Boolean(o.badge && preferred.includes(o.badge)));
}
