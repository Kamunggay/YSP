<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class BoothCountLine extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'booth_count_lines';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }
}
