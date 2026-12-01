<?php

namespace App\Http\Resources;

use App\Models\BackorderCostApproval;
use App\Services\Shared\BcMath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BackorderCostApproval */
class BackorderCostDecisionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return self::serialize($this->resource);
    }

    public static function serialize(BackorderCostApproval $decision): array
    {
        $decision->loadMissing('salesOrder');

        return [
            'id' => $decision->id,
            'chapter_id' => $decision->chapter_id,
            'so_id' => $decision->so_id,
            'so_reference' => (string) ($decision->salesOrder?->so_reference ?? ''),
            'so_line_id' => $decision->so_line_id,
            'so_status' => (string) ($decision->salesOrder?->status ?? 'approved'),
            'so_preparer_user_id' => (string) ($decision->salesOrder?->prepared_by ?? ''),
            'from_demand_state' => $decision->from_demand_state,
            'to_demand_state' => $decision->to_demand_state,
            'agreed_selling_amount_php' => BcMath::format((string) $decision->agreed_selling_amount_php, 2),
            'estimated_procurement_cost_php' => BcMath::format((string) $decision->estimated_procurement_cost_php, 2),
            'cost_exceeds_agreed_selling_amount' => (bool) $decision->cost_exceeds_agreed_selling_amount,
            'deposit_request_permitted' => (bool) $decision->deposit_request_permitted,
            'repf_funding_gate_eligible' => (bool) $decision->repf_funding_gate_eligible,
            'resolution_action' => $decision->resolution_action,
            'revised_unit_price_php' => $decision->revised_unit_price_php !== null ? BcMath::format((string) $decision->revised_unit_price_php, 2) : null,
            'revised_line_net_php' => $decision->revised_line_net_php !== null ? BcMath::format((string) $decision->revised_line_net_php, 2) : null,
            'requires_fresh_buyer_acceptance' => (bool) $decision->requires_fresh_buyer_acceptance,
            'rsv_04_funding_expires_at' => $decision->rsv_04_funding_expires_at ? RepfResource::instant($decision->rsv_04_funding_expires_at) : null,
            'cost_basis_notes' => $decision->cost_basis_notes,
            'supplier_quote_reference' => $decision->supplier_quote_reference,
            'resolution_reason' => $decision->resolution_reason,
            'approved_by' => $decision->approved_by_json,
            'approved_at' => RepfResource::instant($decision->approved_at),
            'resolved_by' => $decision->resolved_by_json,
            'resolved_at' => $decision->resolved_at ? RepfResource::instant($decision->resolved_at) : null,
            'version' => (int) $decision->version,
            'material_version' => (int) $decision->material_version,
        ];
    }
}
