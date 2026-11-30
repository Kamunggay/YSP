<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SalesOrderLine extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'sales_order_lines';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'line_number' => 'integer',
            'quantity_scale' => 'integer',
            'ordered_quantity' => 'decimal:6',
            'reserved_quantity' => 'decimal:6',
            'shortage_quantity' => 'decimal:6',
            'accepted_backorder_quantity' => 'decimal:6',
            'fulfilled_quantity' => 'decimal:6',
            'canceled_quantity' => 'decimal:6',
            'backordered_quantity' => 'decimal:6',
            'delivered_quantity' => 'decimal:6',
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
            'approved_unit_price_php' => 'decimal:2',
            'price_policy_version' => 'integer',
            'discount_percent' => 'decimal:2',
            'effective_unit_price_php' => 'decimal:2',
            'line_net_php' => 'decimal:2',
            'approved_procurement_cost_php' => 'decimal:2',
            'verified_designated_funding_php' => 'decimal:2',
            'funding_designation_ids' => 'array',
            'expiry_alert_active' => 'boolean',
            'pickup_overdue_alert_active' => 'boolean',
            'rsv_01_expires_at' => 'immutable_datetime',
            'rsv_04_funding_expires_at' => 'immutable_datetime',
            'material_version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'so_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(CatalogueVariant::class, 'variant_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(CatalogueUnit::class, 'unit_id');
    }

    public function soReservations(): HasMany
    {
        return $this->hasMany(SoStockReservation::class, 'so_line_id')->orderBy('created_at')->orderBy('id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(StockReservation::class, 'source_line_id')->where('source_type', 'SO');
    }
}
