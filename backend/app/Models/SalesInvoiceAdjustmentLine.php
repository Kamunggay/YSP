<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SalesInvoiceAdjustmentLine extends Model
{
    use HasUuids;

    protected $table = 'sales_invoice_adjustment_lines';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'quantity_reduced' => 'decimal:6',
            'adjustment_amount_php' => 'decimal:2',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(SalesInvoiceAdjustment::class, 'adjustment_id');
    }
}
