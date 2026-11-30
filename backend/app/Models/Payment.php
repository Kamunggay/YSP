<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'material_version' => 'integer',
            'buyer_snapshot' => 'array',
            'payment_account_snapshot' => 'array',
            'buyer_paid_at' => 'datetime',
            'actual_received_at' => 'datetime',
            'direct_finance_cash_collection' => 'boolean',
            'independent_reconciliation_required' => 'boolean',
            'grants_credit_authority' => 'boolean',
            'grants_funding_authority' => 'boolean',
            'grants_release_authority' => 'boolean',
            'submission_evidence_binding' => 'array',
            'verification_evidence_binding' => 'array',
            'submitted_by' => 'array',
            'submitted_at' => 'datetime',
            'verified_by' => 'array',
            'verified_at' => 'datetime',
            'rejected_by' => 'array',
            'rejected_at' => 'datetime',
            'so_line_effects' => 'array',
        ];
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentCreditAllocation::class, 'payment_id')->orderBy('allocated_at')->orderBy('id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(PaymentHistory::class, 'payment_id')->orderBy('sequence_no');
    }
}
