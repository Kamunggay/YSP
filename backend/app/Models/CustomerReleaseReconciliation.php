<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CustomerReleaseReconciliation extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'customer_release_reconciliations';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'observed_by_json' => 'array',
            'evidence_json' => 'array',
            'retry_permitted' => 'boolean',
            'observed_at' => 'immutable_datetime',
        ];
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(CustomerRelease::class, 'release_id');
    }
}
