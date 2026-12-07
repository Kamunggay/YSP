<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Shared\BcMath;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Payment extends Model
{
    use HasUuids;

    protected $table = 'payments';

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
            'buyer_snapshot' => 'array',
            'payment_account_snapshot' => 'array',
            'amount_php' => 'decimal:2',
            'buyer_paid_at' => 'immutable_datetime',
            'actual_received_at' => 'immutable_datetime',
            'direct_finance_cash_collection' => 'boolean',
            'independent_reconciliation_required' => 'boolean',
            'grants_credit_authority' => 'boolean',
            'grants_funding_authority' => 'boolean',
            'grants_release_authority' => 'boolean',
            'allocated_total_php' => 'decimal:2',
            'unallocated_credit_php' => 'decimal:2',
            'submission_evidence_binding' => 'array',
            'verification_evidence_binding' => 'array',
            'submitted_by_json' => 'array',
            'submitted_at' => 'immutable_datetime',
            'verified_by_json' => 'array',
            'verified_at' => 'immutable_datetime',
            'rejected_by_json' => 'array',
            'rejected_at' => 'immutable_datetime',
            'so_line_effects' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function availableUnallocatedCredit(bool $lock = false): string
    {
        $reduction = ! $lock && array_key_exists('refunded_unallocated_credit', $this->getAttributes())
            ? $this->refunded_unallocated_credit
            : $this->refundAdjustments()
                ->where('chapter_id', $this->chapter_id)
                ->when($lock, fn ($query) => $query->lockForUpdate())
                ->sum('unallocated_credit_reduction_php');

        return BcMath::max('0.00', BcMath::sub((string) $this->unallocated_credit_php, (string) ($reduction ?? '0.00'), 2), 2);
    }

    public function refundAdjustments(): HasMany
    {
        return $this->hasMany(PaymentRefundAdjustment::class)->whereNull('booth_sale_id');
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'so_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentCreditAllocation::class, 'payment_id')->orderBy('allocated_at')->orderBy('id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(PaymentHistory::class, 'payment_id')->orderBy('sequence_no')->orderBy('id');
    }
}
