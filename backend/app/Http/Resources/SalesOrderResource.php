<?php

namespace App\Http\Resources;

use App\Models\FinancialResolutionObligation;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SoStockReservation;
use App\Services\Authority\ChapterAuthority;
use App\Services\Shared\BcMath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SalesOrder */
class SalesOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return self::serialize($this->resource);
    }

    public static function serialize(SalesOrder $so, ?ChapterAuthority $authority = null): array
    {
        $so->loadMissing([
            'preparer', 'reviewer', 'canceler',
            'lines', 'soReservations.intervals', 'financialResolutionObligations',
        ]);

        $preparedFallback = $so->prepared_by ?? (
            is_string($so->created_by) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $so->created_by)
                ? strtolower($so->created_by)
                : '00000000-0000-0000-0000-000000000000'
        );

        $data = [
            'id' => $so->id,
            'chapter_id' => $so->chapter_id,
            'so_reference' => $so->so_reference,
            'buyer_id' => $so->buyer_id,
            'buyer_snapshot' => $so->buyer_snapshot ?? self::fallbackBuyerSnapshot($so),
            'order_kind' => $so->order_kind ?? 'standard',
            'status' => self::normalizeStatus($so->status),
            'version' => (int) $so->version,
            'material_version' => (int) $so->material_version,
            'pickup_deadline_at' => $so->pickup_deadline_at ? RepfResource::instant($so->pickup_deadline_at) : null,
            'currency' => 'PHP',
            'gross_total_php' => $so->gross_total_php !== null ? BcMath::format((string) $so->gross_total_php, 2) : null,
            'discount_total_php' => $so->discount_total_php !== null ? BcMath::format((string) $so->discount_total_php, 2) : null,
            'net_total_php' => $so->net_total_php !== null ? BcMath::format((string) $so->net_total_php, 2) : null,
            'price_policy_status' => $so->price_policy_status ?? 'unpriced',
            'so_sales_policy_id' => $so->so_sales_policy_id,
            'so_sales_policy_version' => $so->so_sales_policy_version !== null ? (int) $so->so_sales_policy_version : null,
            'prepared_by' => BuyerResource::actor($so->preparer, $preparedFallback),
            'reviewed_by' => $so->reviewed_by ? BuyerResource::actor($so->reviewer, $so->reviewed_by) : null,
            'reviewed_at' => $so->reviewed_at ? RepfResource::instant($so->reviewed_at) : null,
            'review_decision' => $so->review_decision,
            'review_reason' => $so->review_reason,
            'canceled_by' => $so->canceled_by ? BuyerResource::actor($so->canceler, $so->canceled_by) : null,
            'canceled_at' => $so->canceled_at ? RepfResource::instant($so->canceled_at) : null,
            'cancellation_reason' => $so->cancellation_reason,
            'acceptance_summary' => $so->acceptance_summary,
            'lines' => $so->lines->map(fn (SalesOrderLine $line) => self::lineArray($line))->values()->all(),
            'reservations' => $so->soReservations->map(fn (SoStockReservation $res) => self::reservationArray($res))->values()->all(),
            'financial_resolution_status' => $so->financial_resolution_status ?? 'none',
            'blocks_so_closure' => (bool) $so->blocks_so_closure,
            'financial_resolution_obligations' => $so->financialResolutionObligations
                ->where('status', 'pending_stage4_resolution')
                ->map(fn (FinancialResolutionObligation $obl) => self::obligationArray($obl))
                ->values()
                ->all(),
            'notes' => $so->notes,
            'created_at' => RepfResource::instant($so->created_at),
            'updated_at' => RepfResource::instant($so->updated_at),
        ];

        return $authority !== null ? self::redactEvidence($data, $authority) : $data;
    }

    public static function redactEvidence(array $so, ?ChapterAuthority $authority): array
    {
        if (isset($so['acceptance_summary']['evidence_binding']) && ! ($authority?->allows('evidence.read') ?? false)) {
            $so['acceptance_summary']['evidence_binding'] = null;
        }

        return $so;
    }

    public static function lineArray(SalesOrderLine $line): array
    {
        $scale = (int) ($line->quantity_scale ?? 0);

        return [
            'id' => $line->id,
            'line_number' => (int) $line->line_number,
            'variant_id' => $line->variant_id,
            'unit_id' => $line->unit_id,
            'quantity_scale' => $scale,
            'ordered_quantity' => BcMath::format((string) $line->ordered_quantity, $scale),
            'reserved_quantity' => BcMath::format((string) ($line->reserved_quantity ?? '0'), $scale),
            'shortage_quantity' => BcMath::format((string) ($line->shortage_quantity ?? '0'), $scale),
            'accepted_backorder_quantity' => BcMath::format((string) ($line->accepted_backorder_quantity ?? '0'), $scale),
            'fulfilled_quantity' => BcMath::format((string) ($line->fulfilled_quantity ?? '0'), $scale),
            'canceled_quantity' => BcMath::format((string) ($line->canceled_quantity ?? '0'), $scale),
            'demand_state' => $line->demand_state ?? 'unsplit',
            'approved_unit_price_php' => $line->approved_unit_price_php !== null ? BcMath::format((string) $line->approved_unit_price_php, 2) : null,
            'price_policy_id' => $line->price_policy_id,
            'price_policy_version' => $line->price_policy_version !== null ? (int) $line->price_policy_version : null,
            'discount_percent' => BcMath::format((string) ($line->discount_percent ?? '0'), 2),
            'discount_reason' => $line->discount_reason,
            'effective_unit_price_php' => $line->effective_unit_price_php !== null ? BcMath::format((string) $line->effective_unit_price_php, 2) : null,
            'line_net_php' => $line->line_net_php !== null ? BcMath::format((string) $line->line_net_php, 2) : null,
            'rsv_01_expires_at' => $line->rsv_01_expires_at ? RepfResource::instant($line->rsv_01_expires_at) : null,
            'rsv_04_funding_expires_at' => $line->rsv_04_funding_expires_at ? RepfResource::instant($line->rsv_04_funding_expires_at) : null,
            'notes' => $line->notes,
        ];
    }

    public static function reservationArray(SoStockReservation $res): array
    {
        $res->loadMissing('intervals');
        $scale = (int) $res->quantity_scale;
        $activeIntervals = in_array($res->status, ['reserved_unpaid', 'reserved_paid_protected', 'backorder_replenished_protected'], true)
            ? $res->intervals->filter(function ($interval) {
                $rem = BcMath::sub(
                    (string) $interval->quantity,
                    BcMath::add((string) $interval->consumed_quantity, (string) $interval->released_quantity)
                );

                return $interval->status === 'active' && BcMath::isPositive($rem);
            })->map(function ($interval) use ($scale) {
                $rem = BcMath::sub(
                    (string) $interval->quantity,
                    BcMath::add((string) $interval->consumed_quantity, (string) $interval->released_quantity)
                );

                return [
                    'lot_id' => $interval->lot_id,
                    'basis_segment_id' => $interval->basis_segment_id,
                    'offset_quantity' => BcMath::format((string) $interval->offset_quantity, $scale),
                    'quantity' => BcMath::format($rem, $scale),
                ];
            })->values()->all()
            : [];

        return [
            'reservation_id' => $res->id,
            'so_id' => $res->so_id,
            'so_line_id' => $res->so_line_id,
            'variant_id' => $res->variant_id,
            'unit_id' => $res->unit_id,
            'quantity_scale' => $scale,
            'status' => $res->status,
            'quantity' => BcMath::format((string) $res->quantity_reserved, $scale),
            'consumed_quantity' => BcMath::format((string) $res->quantity_consumed, $scale),
            'released_quantity' => BcMath::format((string) $res->quantity_released, $scale),
            'intervals' => $activeIntervals,
            'source_lot_condition' => 'usable',
            'source_lot_custody' => 'stockroom',
            'excluded_non_saleable_lot_ids' => $res->excluded_non_saleable_lot_ids ?? [],
            'rsv_01_expires_at' => $res->status === 'reserved_unpaid' && $res->rsv_01_expires_at
                ? RepfResource::instant($res->rsv_01_expires_at)
                : null,
            'created_at' => RepfResource::instant($res->created_at),
            'updated_at' => RepfResource::instant($res->updated_at),
        ];
    }

    public static function obligationArray(FinancialResolutionObligation $obl): array
    {
        return [
            'obligation_id' => $obl->id,
            'chapter_id' => $obl->chapter_id,
            'so_id' => $obl->so_id,
            'so_line_id' => $obl->so_line_id,
            'status' => $obl->status ?? 'pending_stage4_resolution',
            'kind' => $obl->kind,
            'amount_php' => BcMath::format((string) $obl->amount_php, 2),
            'or_ids' => $obl->or_ids ?? [],
            'repf_id' => $obl->repf_id,
            'po_id' => $obl->po_id,
            'linked_demand_canceled' => (bool) $obl->linked_demand_canceled,
            'blocks_so_closure' => (bool) $obl->blocks_so_closure,
            'read_only_in_stage3' => true,
            'reason' => $obl->reason,
            'created_at' => RepfResource::instant($obl->created_at),
        ];
    }

    /** @return array<string, mixed> */
    private static function fallbackBuyerSnapshot(SalesOrder $so): array
    {
        return [
            'buyer_id' => $so->buyer_id,
            'buyer_material_version' => 1,
            'buyer_type' => 'external',
            'display_name' => 'Legacy Buyer',
            'organization_name' => null,
            'contact_person' => null,
            'phone' => null,
            'email' => null,
            'address' => null,
            'member_reference' => null,
            'login_account_supported' => false,
        ];
    }

    private static function normalizeStatus(?string $status): string
    {
        return match ($status) {
            'DRAFT' => 'draft',
            'SUBMITTED' => 'pending_review',
            'RETURNED' => 'returned_for_revision',
            'APPROVED' => 'approved',
            'PARTIALLY_FULFILLED' => 'partially_fulfilled',
            'FULFILLED' => 'fulfilled',
            'CANCELLED', 'CANCELED' => 'canceled',
            'CLOSED' => 'closed',
            default => (string) ($status ?? 'draft'),
        };
    }
}
