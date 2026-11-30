<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesInvoice extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'material_version' => 'integer',
            'buyer_snapshot' => 'array',
            'issued_by' => 'array',
            'issued_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesInvoiceLine::class, 'si_id')->orderBy('line_number');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(SalesInvoiceAdjustment::class, 'si_id')->orderBy('adjustment_number');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(SalesInvoiceHistory::class, 'si_id')->orderBy('sequence_no');
    }
}
