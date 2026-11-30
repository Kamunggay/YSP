<?php

namespace App\Http\Resources;

use App\Models\SalesInvoice;
use App\Models\SalesInvoiceAdjustment;
use App\Models\SalesInvoiceAdjustmentLine;
use App\Models\SalesInvoiceHistory;
use App\Models\SalesInvoiceLine;
use App\Services\Shared\BcMath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SalesInvoice */
class SalesInvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return self::serialize($this->resource);
    }

    public static function serialize(SalesInvoice $si): array
    {
        $si->loadMissing(['lines', 'adjustments.lines']);
        $scalesBySiLineId = $si->lines
            ->mapWithKeys(fn (SalesInvoiceLine $line) => [$line->id => (int) $line->quantity_scale])
            ->all();

        return [
            'id' => $si->id,
            'chapter_id' => $si->chapter_id,
            'so_id' => $si->so_id,
            'so_reference' => $si->so_reference,
            'si_reference' => $si->si_reference,
            'status' => $si->status,
            'version' => (int) $si->version,
            'material_version' => (int) $si->material_version,
            'currency' => 'PHP',
            'buyer_snapshot' => $si->buyer_snapshot,
            'original_invoice_total_php' => BcMath::format((string) $si->original_invoice_total_php, 2),
            'adjustments_total_php' => self::formatSignedPhp((string) $si->adjustments_total_php),
            'net_invoice_due_php' => BcMath::format((string) $si->net_invoice_due_php, 2),
            'is_proof_of_payment' => false,
            'authorizes_release' => false,
            'lines' => $si->lines->sortBy('line_number')->values()->map(fn (SalesInvoiceLine $line) => self::lineArray($line))->all(),
            'adjustments' => $si->adjustments->sortBy('adjustment_number')->values()->map(fn (SalesInvoiceAdjustment $adj) => self::adjustmentArray($adj, $scalesBySiLineId))->all(),
            'issued_by' => $si->issued_by_json,
            'issued_at' => RepfResource::instant($si->issued_at),
            'notes' => $si->notes,
            'updated_at' => RepfResource::instant($si->updated_at),
        ];
    }

    public static function brief(SalesInvoice $si): array
    {
        return [
            'id' => $si->id,
            'si_reference' => $si->si_reference,
            'status' => $si->status,
            'original_invoice_total_php' => BcMath::format((string) $si->original_invoice_total_php, 2),
            'adjustments_total_php' => self::formatSignedPhp((string) $si->adjustments_total_php),
            'net_invoice_due_php' => BcMath::format((string) $si->net_invoice_due_php, 2),
        ];
    }

    public static function lineArray(SalesInvoiceLine $line): array
    {
        $scale = (int) $line->quantity_scale;

        return [
            'id' => $line->id,
            'so_line_id' => $line->so_line_id,
            'line_number' => (int) $line->line_number,
            'variant_id' => $line->variant_id,
            'unit_id' => $line->unit_id,
            'quantity_scale' => $scale,
            'ordered_quantity' => BcMath::format((string) $line->ordered_quantity, $scale),
            'available_quantity' => BcMath::format((string) $line->available_quantity, $scale),
            'backordered_quantity' => BcMath::format((string) $line->backordered_quantity, $scale),
            'approved_unit_price_php' => BcMath::format((string) $line->approved_unit_price_php, 2),
            'discount_percent' => BcMath::format((string) $line->discount_percent, 2),
            'discount_amount_php' => BcMath::format((string) $line->discount_amount_php, 2),
            'effective_unit_price_php' => BcMath::format((string) $line->effective_unit_price_php, 2),
            'line_gross_php' => BcMath::format((string) $line->line_gross_php, 2),
            'line_net_php' => BcMath::format((string) $line->line_net_php, 2),
        ];
    }

    /** @param array<string, int> $scalesBySiLineId */
    public static function adjustmentArray(SalesInvoiceAdjustment $adj, array $scalesBySiLineId = []): array
    {
        $adj->loadMissing('lines');

        return [
            'id' => $adj->id,
            'si_id' => $adj->si_id,
            'adjustment_number' => (int) $adj->adjustment_number,
            'kind' => $adj->kind,
            'reason' => $adj->reason,
            'adjustment_amount_php' => self::formatSignedPhp((string) $adj->adjustment_amount_php),
            'lines' => $adj->lines->values()->map(function (SalesInvoiceAdjustmentLine $line) use ($scalesBySiLineId) {
                $scale = $scalesBySiLineId[$line->si_line_id] ?? 0;

                return [
                    'si_line_id' => $line->si_line_id,
                    'so_line_id' => $line->so_line_id,
                    'quantity_reduced' => BcMath::format((string) $line->quantity_reduced, $scale),
                    'adjustment_amount_php' => self::formatSignedPhp((string) $line->adjustment_amount_php),
                ];
            })->all(),
            'recorded_by' => $adj->recorded_by_json,
            'recorded_at' => RepfResource::instant($adj->recorded_at),
            'immutable' => true,
        ];
    }

    public static function historyArray(SalesInvoiceHistory $entry): array
    {
        return [
            'id' => $entry->id,
            'version' => (int) $entry->version,
            'material_version' => (int) $entry->material_version,
            'action' => $entry->action,
            'from_status' => $entry->from_status,
            'to_status' => $entry->to_status,
            'actor' => $entry->actor_json,
            'reason' => $entry->reason,
            'si_reference' => $entry->si_reference,
            'occurred_at' => RepfResource::instant($entry->occurred_at),
        ];
    }

    public static function formatSignedPhp(string $amount): string
    {
        $cmp = BcMath::comp($amount, '0');
        if ($cmp === 0) {
            return '0.00';
        }
        if ($cmp < 0) {
            return '-'.BcMath::format(ltrim($amount, '-'), 2);
        }

        return BcMath::format($amount, 2);
    }
}
