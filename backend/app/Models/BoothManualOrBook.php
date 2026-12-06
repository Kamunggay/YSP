<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class BoothManualOrBook extends Model
{
    use HasUuids;

    protected $table = 'booth_manual_or_books';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'start_number' => 'integer',
            'end_number' => 'integer',
            'allocated_at' => 'immutable_datetime',
            'version' => 'integer',
            'material_version' => 'integer',
            'reconciliation_json' => 'array',
        ];
    }

    public function slips(): HasMany
    {
        return $this->hasMany(BoothManualOrSlip::class, 'manual_or_book_id')->orderBy('manual_or_number');
    }
}
