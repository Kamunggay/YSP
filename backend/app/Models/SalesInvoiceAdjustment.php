<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class SalesInvoiceAdjustment extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'adjustment_number' => 'integer',
            'lines' => 'array',
            'recorded_by' => 'array',
            'recorded_at' => 'datetime',
        ];
    }
}
