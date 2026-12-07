<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class CustomerRelease extends Model
{
    use HasUuids;

    protected $table = 'customer_releases';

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
            'dr_reference_policy_version' => 'integer',
            'so_material_version' => 'integer',
            'recipient_accepts_partial' => 'boolean',
            'buyer_snapshot' => 'array',
            'issuing_officer_json' => 'array',
            'material_json' => 'array',
            'snapshot_json' => 'array',
            'acknowledgment_json' => 'array',
            'line_coverages_json' => 'array',
            'total_merchandise_value_php' => 'decimal:2',
            'total_consumed_coverage_php' => 'decimal:2',
            'posting_json' => 'array',
            'reconciliation_json' => 'array',
            'canceled_by_json' => 'array',
            'created_by_json' => 'array',
            'setup_blockers_json' => 'array',
            'handed_over_at' => 'immutable_datetime',
            'acknowledged_at' => 'immutable_datetime',
            'posted_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function signedAcknowledgmentEvidenceId(): ?string
    {
        $id = $this->acknowledgment_json['evidence_binding']['bytes']['evidence_id']
            ?? $this->acknowledgment_json['bytes']['evidence_id'] ?? null;

        return is_string($id) && filled($id) ? $id : null;
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'so_id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(CustomerReleaseHistory::class, 'release_id')->orderBy('sequence_no')->orderBy('id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CustomerReleaseMovement::class, 'release_id')->orderBy('posted_at')->orderBy('id');
    }

    public function reconciliations(): HasMany
    {
        return $this->hasMany(CustomerReleaseReconciliation::class, 'release_id')->orderBy('observed_at')->orderBy('id');
    }
}
