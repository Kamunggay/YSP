<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class BoothManualOrSlip extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'booth_manual_or_slips';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'manual_or_number' => 'integer',
            'evidence_json' => 'array',
            'recorded_at' => 'immutable_datetime',
        ];
    }
}
