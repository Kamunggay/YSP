<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class BoothFloatMovement extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'booth_float_movements';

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
            'amount_php' => 'decimal:2',
            'transferred_at' => 'immutable_datetime',
            'float_outstanding_php' => 'decimal:2',
            'revenue_recognized_php' => 'decimal:2',
            'created_at' => 'immutable_datetime',
        ];
    }
}
