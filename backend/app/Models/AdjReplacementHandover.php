<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class AdjReplacementHandover extends Model
{
    use HasUuids;

    protected $table = 'adj_replacement_handovers';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'material_json' => 'array',
            'snapshot_json' => 'array',
            'acknowledgment_json' => 'array',
            'movement_ids_json' => 'array',
            'posted_at' => 'immutable_datetime',
        ];
    }

    public function adj(): BelongsTo
    {
        return $this->belongsTo(Adj::class, 'adj_id');
    }
}
