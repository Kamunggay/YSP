<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class BoothReturnLine extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'booth_return_lines';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'ranges_json' => 'array',
        ];
    }
}
