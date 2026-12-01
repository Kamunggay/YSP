<?php

namespace App\Http\Resources;

use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PaymentHistory;
use App\Services\Authority\ChapterAuthority;
use App\Services\Shared\BcMath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Payment */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ChapterAuthority|null $authority */
        $authority = $request->attributes->get(ChapterAuthority::class);

        return self::serialize($this->resource, $authority);
    }

    public static function serialize(Payment $payment, ?ChapterAuthority $authority = null): array
    {
        $payment->loadMissing(['allocations']);

        $data = [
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
            'amount_php' => BcMath::format((string) $payment->amount_php, 2),
            'channel_transaction_reference' => $payment->channel_transaction_reference,
            'buyer_paid_at' => RepfResource::instant($payment->buyer_paid_at),
            'actual_received_at' => $payment->actual_received_at ? RepfResource::instant($payment->actual_received_at) : null,
            'or_reference' => $payment->or_reference,
            'direct_finance_cash_collection' => (bool) $payment->direct_finance_cash_collection,
            'independent_reconciliation_required' => (bool) $payment->independent_reconciliation_required,
            'grants_credit_authority' => (bool) $payment->grants_credit_authority,
            'grants_funding_authority' => (bool) $payment->grants_funding_authority,
            'grants_release_authority' => (bool) $payment->grants_release_authority,
            'allocated_total_php' => BcMath::format((string) $payment->allocated_total_php, 2),
            'unallocated_credit_php' => BcMath::format((string) $payment->unallocated_credit_php, 2),
            'submission_evidence_binding' => $payment->submission_evidence_binding,
            'verification_evidence_binding' => $payment->verification_evidence_binding,
            'submitted_by' => $payment->submitted_by_json,
            'submitted_at' => RepfResource::instant($payment->submitted_at),
            'verified_by' => $payment->verified_by_json,
            'verified_at' => $payment->verified_at ? RepfResource::instant($payment->verified_at) : null,
            'rejected_by' => $payment->rejected_by_json,
            'rejected_at' => $payment->rejected_at ? RepfResource::instant($payment->rejected_at) : null,
            'rejection_reason' => $payment->rejection_reason,
            'allocations' => $payment->allocations->sortBy('allocated_at')->values()->map(
                fn (PaymentCreditAllocation $alloc) => self::allocationArray($alloc)
            )->all(),
            'so_line_effects' => $payment->so_line_effects ?? [],
            'notes' => $payment->notes,
            'updated_at' => RepfResource::instant($payment->updated_at),
        ];

        return $authority ? self::redactEvidence($data, $authority) : $data;
    }

    public static function redactEvidence(array $data, ChapterAuthority $authority): array
    {
        if (! $authority->allows('evidence.read')) {
            $data['submission_evidence_binding'] = null;
            $data['verification_evidence_binding'] = null;
        }

        return $data;
    }

    public static function allocationArray(PaymentCreditAllocation $alloc): array
    {
        return [
            'allocation_id' => $alloc->id,
            'payment_id' => $alloc->payment_id,
            'or_reference' => $alloc->or_reference,
            'so_id' => $alloc->so_id,
            'so_line_id' => $alloc->so_line_id,
            'purpose' => $alloc->purpose,
            'amount_php' => BcMath::format((string) $alloc->amount_php, 2),
            'consumed_release_coverage_php' => BcMath::format((string) $alloc->consumed_release_coverage_php, 2),
            'unconsumed_release_coverage_php' => BcMath::format((string) $alloc->unconsumed_release_coverage_php, 2),
            'counts_once_for_line_release_coverage' => true,
            'creates_second_payment' => false,
            'shared_with_other_lines' => false,
            'allocated_by' => $alloc->allocated_by_json,
            'allocated_at' => RepfResource::instant($alloc->allocated_at),
            'notes' => $alloc->notes,
        ];
    }

    public static function historyArray(PaymentHistory $entry): array
    {
        return [
            'id' => $entry->id,
            'version' => (int) $entry->version,
            'material_version' => (int) $entry->material_version,
            'action' => $entry->action,
            'from_status' => $entry->from_status,
            'to_status' => $entry->to_status,
            'actor' => $entry->actor_json,
            'reason' => $entry->reason,
            'or_reference' => $entry->or_reference,
            'occurred_at' => RepfResource::instant($entry->occurred_at),
        ];
    }

    public static function financeReportReceipt(Payment $payment): array
    {
        return [
            'payment_id' => $payment->id,
            'or_reference' => $payment->or_reference,
            'channel' => $payment->channel,
            'amount_php' => BcMath::format((string) $payment->amount_php, 2),
            'allocated_amount_php' => BcMath::format((string) $payment->allocated_total_php, 2),
            'unallocated_amount_php' => BcMath::format((string) $payment->unallocated_credit_php, 2),
            'actual_received_at' => RepfResource::instant($payment->actual_received_at),
            'independent_reconciliation_required' => (bool) $payment->independent_reconciliation_required,
            'payment_account_id' => $payment->payment_account_id,
        ];
    }
}
