<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class AdjQuarantineDisposition extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'adj_quarantine_dispositions';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'evidence_json' => 'array',
            'authorized_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function adj(): BelongsTo
    {
        return $this->belongsTo(Adj::class, 'adj_id');
    }
}
