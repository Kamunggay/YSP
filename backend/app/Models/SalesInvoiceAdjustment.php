<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SalesInvoiceAdjustment extends Model
{
    use HasUuids;

    protected $table = 'sales_invoice_adjustments';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'adjustment_number' => 'integer',
            'adjustment_amount_php' => 'decimal:2',
            'recorded_by_json' => 'array',
            'recorded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'si_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesInvoiceAdjustmentLine::class, 'adjustment_id')->orderBy('id');
    }
}
