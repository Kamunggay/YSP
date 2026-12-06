<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class BoothCheckout extends Model
{
    use HasUuids;

    protected $table = 'booth_checkouts';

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
            'material_json' => 'array',
            'snapshot_json' => 'array',
            'acknowledgment_json' => 'array',
            'posted_at' => 'immutable_datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BoothCheckoutLine::class, 'checkout_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(BoothCheckoutMovement::class, 'checkout_id');
    }
}
