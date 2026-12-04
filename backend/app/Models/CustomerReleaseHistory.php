<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CustomerReleaseHistory extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'customer_release_histories';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'sequence_no' => 'integer',
            'version' => 'integer',
            'material_version' => 'integer',
            'actor_json' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(CustomerRelease::class, 'release_id');
    }
}
