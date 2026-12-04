<?php

namespace App\Models;

use App\Services\Shared\BcMath;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SalesOrderLine extends Model
{
    use HasFactory, HasUuids;

    public const ACCEPTANCE_STATES = [
        'reserved_unpaid', 'backorder_awaiting_acceptance', 'backorder_pending_cost', 'payment_hold_reservation_expired',
    ];

    protected $table = 'sales_order_lines';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::creating(function (SalesOrderLine $line): void {
            if (! array_key_exists('unit_price', $line->attributes) || $line->attributes['unit_price'] === null) {
                $line->attributes['unit_price'] = '0.00';
            }
            if (! array_key_exists('line_total', $line->attributes) || $line->attributes['line_total'] === null) {
                $line->attributes['line_total'] = '0.00';
            }
        });

        static::saving(function (SalesOrderLine $line): void {
            foreach (['unit_price', 'line_total', 'backordered_quantity', 'delivered_quantity'] as $column) {
                if (array_key_exists($column, $line->attributes) && $line->attributes[$column] !== null) {
                    $line->attributes[$column] = self::legacyDecimal12_2($line->attributes[$column]);
                }
            }
        });
    }

    public function setAttribute($key, $value): mixed
    {
        if (in_array($key, ['rsv_01_expires_at', 'rsv_04_funding_expires_at'], true) && $value !== null) {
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
            'line_number' => 'integer',
            'quantity_scale' => 'integer',
            'canonical_ordered_quantity' => 'decimal:6',
            'canonical_reserved_quantity' => 'decimal:6',
            'shortage_quantity' => 'decimal:6',
            'accepted_backorder_quantity' => 'decimal:6',
            'fulfilled_quantity' => 'decimal:6',
            'canceled_quantity' => 'decimal:6',
            'backordered_quantity' => 'decimal:2',
            'delivered_quantity' => 'decimal:2',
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

    public function canRecordBuyerAcceptance(): bool
    {
        return in_array($this->demand_state, self::ACCEPTANCE_STATES, true)
            && BcMath::comp(
                (string) $this->ordered_quantity,
                BcMath::add((string) $this->fulfilled_quantity, (string) $this->canceled_quantity),
            ) > 0;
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

    protected function orderedQuantity(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes): string => self::formatCanonicalQuantity($attributes['canonical_ordered_quantity'] ?? $value),
            set: fn (mixed $value): array => self::writeQuantityAttributes('canonical_ordered_quantity', 'ordered_quantity', $value),
        );
    }

    protected function reservedQuantity(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value, array $attributes): string => self::formatCanonicalQuantity($attributes['canonical_reserved_quantity'] ?? $value),
            set: fn (mixed $value): array => self::writeQuantityAttributes('canonical_reserved_quantity', 'reserved_quantity', $value),
        );
    }

    private static function formatCanonicalQuantity(mixed $value): string
    {
        $raw = $value === null || $value === '' ? '0' : (string) $value;

        return (string) BigDecimal::of($raw)->toScale(6, RoundingMode::HalfUp);
    }

    /** @return array<string, string> */
    private static function writeQuantityAttributes(string $canonicalColumn, string $legacyColumn, mixed $value): array
    {
        return [
            $canonicalColumn => self::formatCanonicalQuantity($value),
            $legacyColumn => self::legacyDecimal12_2($value),
        ];
    }

    private static function legacyDecimal12_2(mixed $value): string
    {
        $raw = $value === null || $value === '' ? '0' : (string) $value;
        $scaled = BigDecimal::of($raw)->toScale(2, RoundingMode::HalfUp);
        $max = BigDecimal::of('9999999999.99');
        $min = BigDecimal::of('-9999999999.99');
        if ($scaled->isGreaterThan($max)) {
            return (string) $max;
        }
        if ($scaled->isLessThan($min)) {
            return (string) $min;
        }

        return (string) $scaled;
    }
}
