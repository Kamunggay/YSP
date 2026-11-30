<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SoReservationLotInterval extends Model
{
    use HasUuids;

    protected $table = 'so_reservation_lot_intervals';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'offset_quantity' => 'decimal:6',
            'quantity' => 'decimal:6',
            'consumed_quantity' => 'decimal:6',
            'released_quantity' => 'decimal:6',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(SoStockReservation::class, 'so_reservation_id');
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(InventoryLot::class, 'lot_id');
    }
}
