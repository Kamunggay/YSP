<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SalesInvoice;
use App\Models\SalesInvoiceAdjustment;
use App\Models\SalesInvoiceLine;
use App\Services\Stage3\Stage3Support;

final class SalesInvoiceResource
{
    /** @return array<string, mixed> */
    public static function format(SalesInvoice $invoice): array
    {
        $invoice->loadMissing(['lines', 'adjustments']);

        return [
            'id' => $invoice->id,
            'chapter_id' => $invoice->chapter_id,
            'so_id' => $invoice->so_id,
            'so_reference' => $invoice->so_reference,
            'si_reference' => $invoice->si_reference,
            'status' => $invoice->status,
            'version' => (int) $invoice->version,
            'material_version' => (int) $invoice->material_version,
            'currency' => 'PHP',
            'buyer_snapshot' => $invoice->buyer_snapshot,
            'original_invoice_total_php' => (string) $invoice->original_invoice_total_php,
            'adjustments_total_php' => (string) $invoice->adjustments_total_php,
            'net_invoice_due_php' => (string) $invoice->net_invoice_due_php,
            'is_proof_of_payment' => false,
            'authorizes_release' => false,
            'lines' => $invoice->lines->map(self::line(...))->values()->all(),
            'adjustments' => $invoice->adjustments->map(self::adjustment(...))->values()->all(),
            'issued_by' => $invoice->issued_by,
            'issued_at' => Stage3Support::instant($invoice->issued_at),
            'notes' => $invoice->notes,
            'updated_at' => Stage3Support::instant($invoice->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function line(SalesInvoiceLine $line): array
    {
        return [
            'id' => $line->id,
            'so_line_id' => $line->so_line_id,
            'line_number' => (int) $line->line_number,
            'variant_id' => $line->variant_id,
            'unit_id' => $line->unit_id,
            'quantity_scale' => (int) $line->quantity_scale,
            'ordered_quantity' => (string) $line->ordered_quantity,
            'available_quantity' => (string) $line->available_quantity,
            'backordered_quantity' => (string) $line->backordered_quantity,
            'approved_unit_price_php' => (string) $line->approved_unit_price_php,
            'discount_percent' => (string) $line->discount_percent,
            'discount_amount_php' => (string) $line->discount_amount_php,
            'effective_unit_price_php' => (string) $line->effective_unit_price_php,
            'line_gross_php' => (string) $line->line_gross_php,
            'line_net_php' => (string) $line->line_net_php,
        ];
    }

    /** @return array<string, mixed> */
    public static function adjustment(SalesInvoiceAdjustment $adjustment): array
    {
        return [
            'id' => $adjustment->id,
            'si_id' => $adjustment->si_id,
            'adjustment_number' => (int) $adjustment->adjustment_number,
            'kind' => $adjustment->kind,
            'reason' => $adjustment->reason,
            'adjustment_amount_php' => (string) $adjustment->adjustment_amount_php,
            'lines' => $adjustment->lines,
            'recorded_by' => $adjustment->recorded_by,
            'recorded_at' => Stage3Support::instant($adjustment->recorded_at),
            'immutable' => true,
        ];
    }
}
