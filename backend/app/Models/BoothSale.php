<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class BoothSale extends Model
{
    use HasUuids;

    protected $table = 'booth_sales';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'material_version' => 'integer',
            'original_sold_at' => 'immutable_datetime',
            'entered_at' => 'immutable_datetime',
            'electronic_or_issued' => 'boolean',
            'independent_reconciliation_required' => 'boolean',
            'manual_or_number' => 'integer',
            'evidence_json' => 'array',
            'payment_json' => 'array',
            'total_php' => 'decimal:2',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BoothSaleLine::class, 'booth_sale_id');
    }
}
