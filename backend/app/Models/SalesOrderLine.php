<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesOrderLine extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'sales_order_lines';

    protected $fillable = [
        'so_id',
        'line_number',
        'variant_id',
        'unit_id',
        'quantity_scale',
        'ordered_quantity',
        'unit_price',
        'approved_unit_price_php',
        'discount_percent',
        'discount_amount_php',
        'effective_unit_price_php',
        'line_gross_php',
        'line_total',
        'line_net_php',
        'reserved_quantity',
        'available_quantity',
        'shortage_quantity',
        'backordered_quantity',
        'accepted_backorder_quantity',
        'delivered_quantity',
        'fulfilled_quantity',
        'canceled_quantity',
        'line_status',
        'demand_state',
        'price_policy_id',
        'price_policy_version',
        'rsv_01_expires_at',
        'rsv_04_funding_expires_at',
        'material_version',
    ];

    protected function casts(): array
    {
        return [
            'line_number' => 'integer',
            'quantity_scale' => 'integer',
            'ordered_quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
            'reserved_quantity' => 'decimal:2',
            'backordered_quantity' => 'decimal:2',
            'delivered_quantity' => 'decimal:2',
            'price_policy_version' => 'integer',
            'rsv_01_expires_at' => 'datetime',
            'rsv_04_funding_expires_at' => 'datetime',
            'material_version' => 'integer',
        ];
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'so_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(StockReservation::class, 'source_line_id')->where('source_type', 'SO');
    }
}
