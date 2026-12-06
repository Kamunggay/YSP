<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class BoothCheckoutMovement extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'booth_checkout_movements';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'reservation_material_version' => 'integer',
            'ranges_json' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
