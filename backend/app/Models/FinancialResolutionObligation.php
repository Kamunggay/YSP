<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class FinancialResolutionObligation extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'financial_resolution_obligations';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'amount_php' => 'decimal:2',
            'or_ids' => 'array',
            'linked_demand_canceled' => 'boolean',
            'blocks_so_closure' => 'boolean',
            'read_only_in_stage3' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'so_id');
    }
}
