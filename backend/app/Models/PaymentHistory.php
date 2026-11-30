<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PaymentHistory extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'payment_histories';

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
}
