<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SalesInvoiceLine extends Model
{
    use HasUuids;

    protected $table = 'sales_invoice_lines';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'line_number' => 'integer',
            'quantity_scale' => 'integer',
            'ordered_quantity' => 'decimal:6',
            'available_quantity' => 'decimal:6',
            'backordered_quantity' => 'decimal:6',
            'approved_unit_price_php' => 'decimal:2',
            'discount_percent' => 'decimal:2',
            'discount_amount_php' => 'decimal:2',
            'effective_unit_price_php' => 'decimal:2',
            'line_gross_php' => 'decimal:2',
            'line_net_php' => 'decimal:2',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'si_id');
    }

    public function soLine(): BelongsTo
    {
        return $this->belongsTo(SalesOrderLine::class, 'so_line_id');
    }
}
