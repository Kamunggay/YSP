<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class BoothSaleLine extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'booth_sale_lines';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'quantity_scale' => 'integer',
            'unit_price_php' => 'decimal:2',
            'line_total_php' => 'decimal:2',
            'movements_json' => 'array',
        ];
    }
}
