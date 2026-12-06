<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class BoothCount extends Model
{
    use HasUuids;

    protected $table = 'booth_counts';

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
            'counted_at' => 'immutable_datetime',
            'lines_json' => 'array',
            'evidence_json' => 'array',
            'snapshot_json' => 'array',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BoothCountLine::class, 'booth_count_id');
    }
}
