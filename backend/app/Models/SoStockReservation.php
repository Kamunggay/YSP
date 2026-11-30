<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SoStockReservation extends Model
{
    use HasUuids;

    protected $table = 'so_stock_reservations';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'quantity_scale' => 'integer',
            'quantity_reserved' => 'decimal:6',
            'quantity_consumed' => 'decimal:6',
            'quantity_released' => 'decimal:6',
            'quantity_active' => 'decimal:6',
            'excluded_non_saleable_lot_ids' => 'array',
            'rsv_01_expires_at' => 'immutable_datetime',
            'protected_at' => 'immutable_datetime',
            'expired_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'so_id');
    }

    public function salesOrderLine(): BelongsTo
    {
        return $this->belongsTo(SalesOrderLine::class, 'so_line_id');
    }

    public function intervals(): HasMany
    {
        return $this->hasMany(SoReservationLotInterval::class, 'so_reservation_id')->orderBy('lot_id')->orderBy('offset_quantity');
    }
}
