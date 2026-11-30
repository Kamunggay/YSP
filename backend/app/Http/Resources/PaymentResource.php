<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Services\Stage3\Stage3Support;

final class PaymentResource
{
    /** @return array<string, mixed> */
    public static function format(Payment $payment): array
    {
        $payment->loadMissing('allocations');

        return [
            'id' => $payment->id,
            'chapter_id' => $payment->chapter_id,
            'so_id' => $payment->so_id,
            'so_reference' => $payment->so_reference,
            'si_id' => $payment->si_id,
            'buyer_snapshot' => $payment->buyer_snapshot,
            'status' => $payment->status,
            'version' => (int) $payment->version,
            'material_version' => (int) $payment->material_version,
            'currency' => 'PHP',
            'channel' => $payment->channel,
            'payment_account_snapshot' => $payment->payment_account_snapshot,
            'amount_php' => (string) $payment->amount_php,
            'channel_transaction_reference' => $payment->channel_transaction_reference,
            'buyer_paid_at' => Stage3Support::instant($payment->buyer_paid_at),
            'actual_received_at' => Stage3Support::instant($payment->actual_received_at),
            'or_reference' => $payment->or_reference,
            'direct_finance_cash_collection' => (bool) $payment->direct_finance_cash_collection,
            'independent_reconciliation_required' => (bool) $payment->independent_reconciliation_required,
            'grants_credit_authority' => (bool) $payment->grants_credit_authority,
            'grants_funding_authority' => (bool) $payment->grants_funding_authority,
            'grants_release_authority' => (bool) $payment->grants_release_authority,
            'allocated_total_php' => (string) $payment->allocated_total_php,
            'unallocated_credit_php' => (string) $payment->unallocated_credit_php,
            'submission_evidence_binding' => $payment->submission_evidence_binding,
            'verification_evidence_binding' => $payment->verification_evidence_binding,
            'submitted_by' => $payment->submitted_by,
            'submitted_at' => Stage3Support::instant($payment->submitted_at),
            'verified_by' => $payment->verified_by,
            'verified_at' => Stage3Support::instant($payment->verified_at),
            'rejected_by' => $payment->rejected_by,
            'rejected_at' => Stage3Support::instant($payment->rejected_at),
            'rejection_reason' => $payment->rejection_reason,
            'allocations' => $payment->allocations->map(self::allocation(...))->values()->all(),
            'so_line_effects' => $payment->so_line_effects ?? [],
            'notes' => $payment->notes,
            'updated_at' => Stage3Support::instant($payment->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function allocation(PaymentCreditAllocation $allocation): array
    {
        return [
            'allocation_id' => $allocation->id,
            'payment_id' => $allocation->payment_id,
            'or_reference' => $allocation->or_reference,
            'so_id' => $allocation->so_id,
            'so_line_id' => $allocation->so_line_id,
            'purpose' => $allocation->purpose,
            'amount_php' => (string) $allocation->amount_php,
            'consumed_release_coverage_php' => (string) $allocation->consumed_release_coverage_php,
            'unconsumed_release_coverage_php' => (string) $allocation->unconsumed_release_coverage_php,
            'counts_once_for_line_release_coverage' => true,
            'creates_second_payment' => false,
            'shared_with_other_lines' => false,
            'allocated_by' => $allocation->allocated_by,
            'allocated_at' => Stage3Support::instant($allocation->allocated_at),
            'notes' => $allocation->notes,
        ];
    }
}
