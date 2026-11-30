<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerRelease extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'material_version' => 'integer',
            'dr_reference_policy_version' => 'integer',
            'so_material_version' => 'integer',
            'recipient_accepts_partial' => 'boolean',
            'buyer_snapshot' => 'array',
            'issuing_officer' => 'array',
            'material' => 'array',
            'snapshot' => 'array',
            'handed_over_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'acknowledgment' => 'array',
            'line_coverages' => 'array',
            'posting' => 'array',
            'reconciliation' => 'array',
            'canceled_by' => 'array',
            'canceled_at' => 'datetime',
            'created_by' => 'array',
            'setup_blockers' => 'array',
        ];
    }

    public function histories(): HasMany
    {
        return $this->hasMany(CustomerReleaseHistory::class, 'release_id')->orderBy('sequence_no');
    }
}
