<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class SalesOrder extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'sales_orders';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (SalesOrder $order): void {
            if ($order->so_number === null || $order->so_number === '') {
                $order->so_number = 'STAGE3-'.($order->id ?: (string) Str::uuid());
            }
            $order->order_date ??= now('UTC')->toDateString();
            $order->target_delivery_date ??= $order->pickup_deadline_at
                ? CarbonImmutable::parse($order->pickup_deadline_at)->utc()->toDateString()
                : $order->order_date;
            $order->created_by ??= $order->prepared_by ?? 'system';
        });
    }

    public function setAttribute($key, $value): mixed
    {
        if (in_array($key, ['pickup_deadline_at', 'reviewed_at', 'canceled_at'], true) && $value !== null) {
            $this->attributes[$key] = $value instanceof DateTimeInterface
                ? CarbonImmutable::instance($value)->utc()->format('Y-m-d H:i:s.u')
                : CarbonImmutable::parse((string) $value)->utc()->format('Y-m-d H:i:s.u');

            return $this;
        }

        return parent::setAttribute($key, $value);
    }

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'buyer_snapshot' => 'array',
            'acceptance_summary' => 'array',
            'order_date' => 'date',
            'target_delivery_date' => 'date',
            'pickup_deadline_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'gross_total_php' => 'decimal:2',
            'discount_total_php' => 'decimal:2',
            'net_total_php' => 'decimal:2',
            'terms_version' => 'integer',
            'version' => 'integer',
            'material_version' => 'integer',
            'so_sales_policy_version' => 'integer',
            'blocks_so_closure' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Buyer::class, 'buyer_id');
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function canceler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'canceled_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesOrderLine::class, 'so_id')->orderBy('line_number');
    }

    public function soReservations(): HasMany
    {
        return $this->hasMany(SoStockReservation::class, 'so_id')->orderBy('created_at')->orderBy('id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(SalesOrderVersion::class, 'so_id')->orderBy('version');
    }

    public function history(): HasMany
    {
        return $this->hasMany(SalesOrderHistory::class, 'so_id')->orderByDesc('sequence_no');
    }

    public function communications(): HasMany
    {
        return $this->hasMany(SalesOrderCommunication::class, 'so_id')->orderByDesc('communicated_at')->orderBy('id');
    }

    public function financialResolutionObligations(): HasMany
    {
        return $this->hasMany(FinancialResolutionObligation::class, 'so_id')->orderBy('created_at')->orderBy('id');
    }

    public function salesInvoice(): HasOne
    {
        return $this->hasOne(SalesInvoice::class, 'so_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'so_id')->orderBy('submitted_at')->orderBy('id');
    }

    public function backorderCostApprovals(): HasMany
    {
        return $this->hasMany(BackorderCostApproval::class, 'so_id')->orderBy('created_at')->orderBy('id');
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
