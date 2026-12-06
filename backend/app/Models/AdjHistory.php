<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class AdjHistory extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'adj_histories';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'version' => 'integer',
            'material_version' => 'integer',
            'snapshot_json' => 'array',
        ];
    }
}
