<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class BoothCheckoutLine extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'booth_checkout_lines';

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
            'price_php' => 'decimal:2',
        ];
    }
}
