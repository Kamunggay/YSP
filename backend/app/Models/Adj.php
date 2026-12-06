<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class Adj extends Model
{
    use HasUuids;

    protected $table = 'adjs';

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
            'affected_custodian_user_ids_json' => 'array',
            'source_json' => 'array',
            'lines_json' => 'array',
            'recount_json' => 'array',
            'movement_ids_json' => 'array',
            'followups_json' => 'array',
            'posted_at' => 'immutable_datetime',
        ];
    }

    public function histories(): HasMany
    {
        return $this->hasMany(AdjHistory::class, 'adj_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(AdjApproval::class, 'adj_id');
    }
}
