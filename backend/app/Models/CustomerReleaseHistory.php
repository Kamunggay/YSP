<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CustomerReleaseHistory extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'sequence_no' => 'integer',
            'version' => 'integer',
            'material_version' => 'integer',
            'actor' => 'array',
            'occurred_at' => 'datetime',
        ];
    }
}
