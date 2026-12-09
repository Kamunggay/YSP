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
