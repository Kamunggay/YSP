<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Booth extends Model
{
    use HasUuids;

    protected $table = 'booths';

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
            'opens_at' => 'immutable_datetime',
            'closes_at' => 'immutable_datetime',
            'authorized_float_php' => 'decimal:2',
            'remittance_due_at' => 'immutable_datetime',
            'prices_json' => 'array',
            'operational_approval_json' => 'array',
            'financial_approval_json' => 'array',
            'closed_at' => 'immutable_datetime',
        ];
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class, 'chapter_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(CatalogueLocation::class, 'location_id');
    }

    /**
     * Confirm both operational and financial approvals exist on the current material version.
     */
    public function isDualApprovedAtCurrentVersion(): bool
    {
        $op = $this->operational_approval_json;
        $fin = $this->financial_approval_json;

        return is_array($op)
            && is_array($fin)
            && (int) ($op['material_version'] ?? 0) === $this->material_version
            && (int) ($fin['material_version'] ?? 0) === $this->material_version;
    }

    public function histories(): HasMany
    {
        return $this->hasMany(BoothHistory::class, 'booth_id')->orderBy('version');
    }

    public function checkouts(): HasMany
    {
        return $this->hasMany(BoothCheckout::class, 'booth_id');
    }

    public function floatMovements(): HasMany
    {
        return $this->hasMany(BoothFloatMovement::class, 'booth_id')->orderBy('created_at');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(BoothSale::class, 'booth_id');
    }

    public function manualOrBooks(): HasMany
    {
        return $this->hasMany(BoothManualOrBook::class, 'booth_id');
    }

    public function counts(): HasMany
    {
        return $this->hasMany(BoothCount::class, 'booth_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(BoothReturn::class, 'booth_id');
    }

    public function remittances(): HasMany
    {
        return $this->hasMany(BoothRemittance::class, 'booth_id');
    }

    public function closeoutReviews(): HasMany
    {
        return $this->hasMany(BoothCloseoutReview::class, 'booth_id');
    }
}
