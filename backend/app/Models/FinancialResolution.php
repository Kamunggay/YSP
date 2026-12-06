<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class FinancialResolution extends Model
{
    use HasUuids;

    protected $table = 'financial_resolutions';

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
            'amount_php' => 'decimal:2',
            'approved_at' => 'immutable_datetime',
            'executed_at' => 'immutable_datetime',
            'refund_json' => 'array',
            'credit_json' => 'array',
            'payment_json' => 'array',
            'refund_coverage_adjustment_json' => 'array',
        ];
    }

    public function histories(): HasMany
    {
        return $this->hasMany(FinancialResolutionHistory::class, 'financial_resolution_id');
    }

    public function refundAdjustments(): HasMany
    {
        return $this->hasMany(PaymentRefundAdjustment::class, 'financial_resolution_id');
    }
}
