<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class BoothCloseoutReview extends Model
{
    use HasUuids;

    protected $table = 'booth_closeout_reviews';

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
            'reviewed_at' => 'immutable_datetime',
            'reviewed_booth_version' => 'integer',
            'actual_counted_cash_php' => 'decimal:2',
            'reconciliation_json' => 'array',
        ];
    }
}
