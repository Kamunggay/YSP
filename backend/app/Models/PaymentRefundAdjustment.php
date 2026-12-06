<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class PaymentRefundAdjustment extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'payment_refund_adjustments';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $guarded = [];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'adjusted_amount_php' => 'decimal:2',
            'remaining_unconsumed_credit_php' => 'decimal:2',
            'recorded_at' => 'immutable_datetime',
        ];
    }
}
