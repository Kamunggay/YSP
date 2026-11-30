<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CustomerReleaseReconciliation extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'observed_by' => 'array',
            'observed_at' => 'datetime',
            'evidence' => 'array',
            'retry_permitted' => 'boolean',
        ];
    }
}
