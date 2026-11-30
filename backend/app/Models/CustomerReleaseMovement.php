<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CustomerReleaseMovement extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'release_material_version' => 'integer',
            'handed_over_at' => 'datetime',
            'posted_at' => 'datetime',
            'posted_by' => 'array',
        ];
    }
}
