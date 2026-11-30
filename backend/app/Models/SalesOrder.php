<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesOrder extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'sales_orders';

    protected $fillable = [
        'chapter_id',
        'so_number',
        'so_reference',
        'buyer_id',
        'buyer_snapshot',
        'order_kind',
        'order_date',
        'target_delivery_date',
        'status',
        'buyer_acceptance_status',
        'accepted_at',
        'canceled_at',
        'rejection_reason',
        'terms_conditions',
        'terms_version',
        'gross_total_php',
        'discount_total_php',
        'net_total_php',
        'version',
        'material_version',
        'created_by',
        'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'buyer_snapshot' => 'array',
            'order_date' => 'date',
            'target_delivery_date' => 'date',
            'accepted_at' => 'datetime',
            'canceled_at' => 'datetime',
            'terms_version' => 'integer',
            'version' => 'integer',
            'material_version' => 'integer',
        ];
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Buyer::class, 'buyer_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesOrderLine::class, 'so_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(SalesOrderRevision::class, 'so_id');
    }

    public function contactLogs(): HasMany
    {
        return $this->hasMany(CustomerContactLog::class, 'so_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(StockReservation::class, 'source_id')->where('source_type', 'SO');
    }
}
