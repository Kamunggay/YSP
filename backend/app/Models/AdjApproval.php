<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class AdjApproval extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'adj_approvals';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'material_version' => 'integer',
            'approved_at' => 'immutable_datetime',
        ];
    }
}
