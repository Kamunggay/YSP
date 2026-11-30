<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class BackorderCostApproval extends Model
{
    use HasUuids;

    protected $table = 'backorder_cost_approvals';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'agreed_selling_amount_php' => 'decimal:2',
            'estimated_procurement_cost_php' => 'decimal:2',
            'cost_exceeds_agreed_selling_amount' => 'boolean',
            'deposit_request_permitted' => 'boolean',
            'repf_funding_gate_eligible' => 'boolean',
            'revised_unit_price_php' => 'decimal:2',
            'revised_price_policy_version' => 'integer',
            'revised_line_net_php' => 'decimal:2',
            'requires_fresh_buyer_acceptance' => 'boolean',
            'rsv_04_funding_expires_at' => 'immutable_datetime',
            'approved_by_json' => 'array',
            'approved_at' => 'immutable_datetime',
            'resolved_by_json' => 'array',
            'resolved_at' => 'immutable_datetime',
            'version' => 'integer',
            'material_version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'so_id');
    }

    public function soLine(): BelongsTo
    {
        return $this->belongsTo(SalesOrderLine::class, 'so_line_id');
    }
}
