<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class BoothRemittance extends Model
{
    use HasUuids;

    protected $table = 'booth_remittances';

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
            'amount_php' => 'decimal:2',
            'verified_at' => 'immutable_datetime',
            'evidence_json' => 'array',
            'snapshot_json' => 'array',
        ];
    }
}
