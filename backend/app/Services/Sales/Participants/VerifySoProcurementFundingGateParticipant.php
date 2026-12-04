<?php

declare(strict_types=1);

namespace App\Services\Sales\Participants;

use App\Models\BackorderCostApproval;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class VerifySoProcurementFundingGateParticipant implements VerifySoProcurementFundingGateParticipantInterface
{
    public function __construct(
        private readonly ProcessDueSoDeadlinesParticipantInterface $deadlines,
    ) {}

    public function verifySoProcurementFundingGate(array $input): array
    {
        $run = fn (): array => $this->evaluate($input);
        if (DB::transactionLevel() > 0) {
            return $run();
        }

        return DB::transaction($run);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function evaluate(array $input): array
    {
        $chapterId = (string) $input['chapter_id'];
        $reqLines = $input['lines'] ?? [];

        if ($reqLines === []) {
            return $this->rejected('so_funding_gate_unmet');
        }

        $soIds = array_values(array_unique(array_column($reqLines, 'so_id')));
        sort($soIds);

        // Enforce due RSV-01/RSV-04 deadlines first inside the caller's transaction lock window.
        $deadlineResult = $this->deadlines->processDueSoDeadlines([
            'chapter_id' => $chapterId,
            'target_so_ids' => $soIds,
            'trigger_mode' => 'inline_commit_time_lock',
            'evaluated_at' => $input['evaluated_at'],
            'public_http_bypass_used' => false,
            'candidate_commitments' => [],
        ]);

        $evaluatedAt = CarbonImmutable::parse($deadlineResult['evaluated_at'])->utc();

        // Canonical Lock 1 -> 2 -> 4 -> 5
        $orders = SalesOrder::where('chapter_id', $chapterId)
            ->whereIn('id', $soIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $lineIds = array_values(array_unique(array_column($reqLines, 'so_line_id')));
        sort($lineIds);
        $soLines = SalesOrderLine::whereIn('so_id', $soIds)
            ->whereIn('id', $lineIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $approvalsByLine = BackorderCostApproval::where('chapter_id', $chapterId)
            ->whereIn('so_line_id', $lineIds)
            ->orderByDesc('approved_at')
            ->lockForUpdate()
            ->get()
            ->groupBy('so_line_id');

        $paymentsBySo = Payment::where('chapter_id', $chapterId)
            ->whereIn('so_id', $soIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('so_id');

        $allocationsByLine = PaymentCreditAllocation::where('chapter_id', $chapterId)
            ->whereIn('so_line_id', $lineIds)
            ->with('payment')
            ->orderBy('allocated_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy('so_line_id');

        $verifiedLines = [];
        foreach ($reqLines as $reqLine) {
            $soId = (string) $reqLine['so_id'];
            $soLineId = (string) $reqLine['so_line_id'];
            $requestedIds = array_values(array_unique($reqLine['funding_designation_ids'] ?? []));

            $so = $orders->get($soId);
            $line = $soLines->get($soLineId);
            if (! $so || ! $line || $line->so_id !== $so->id || ! in_array($so->status, ['approved', 'partially_fulfilled'], true)) {
                return $this->rejected('so_funding_gate_unmet');
            }

            $latestCost = $approvalsByLine->get($line->id, collect())->first();
            $demandState = (string) ($line->demand_state ?? 'unsplit');

            if ($demandState === 'backorder_cost_review_required'
                || ($latestCost !== null && $latestCost->cost_exceeds_agreed_selling_amount && $latestCost->resolution_action === null)) {
                return $this->rejected('backorder_cost_review_required');
            }

            if (in_array($demandState, ['backorder_unfunded_lapsed', 'backorder_funding_expired'], true)) {
                return $this->rejected('funding_clock_expired');
            }

            if ($demandState === 'backorder_awaiting_acceptance' || ! BcMath::isPositive((string) ($line->accepted_backorder_quantity ?? '0'))) {
                return $this->rejected('buyer_acceptance_missing');
            }

            if ($line->approved_procurement_cost_php === null || ! BcMath::isPositive((string) $line->approved_procurement_cost_php)) {
                return $this->rejected('backorder_cost_unapproved');
            }

            if ($line->rsv_04_funding_expires_at !== null
                && ! in_array($demandState, ['backorder_funded', 'backorder_replenished_protected'], true)
                && $evaluatedAt->gte(CarbonImmutable::instance($line->rsv_04_funding_expires_at)->utc())) {
                return $this->rejected('funding_clock_expired');
            }

            if (! in_array($demandState, ['backorder_awaiting_deposit', 'backorder_funded', 'backorder_replenished_protected'], true)) {
                return $this->rejected('so_funding_gate_unmet');
            }

            $lineAllocs = $allocationsByLine->get($line->id, collect())
                ->where('purpose', 'procurement_funding');

            if ($requestedIds !== []) {
                $allocById = $lineAllocs->keyBy('id');
                $selected = collect();
                foreach ($requestedIds as $aid) {
                    $found = $allocById->get($aid);
                    if (! $found) {
                        $foreign = PaymentCreditAllocation::where('chapter_id', $chapterId)->whereKey($aid)->with('payment')->first();
                        if ($foreign && $foreign->payment && $foreign->payment->status !== 'verified') {
                            return $this->rejected('unverified_payment_only');
                        }

                        return $this->rejected('so_funding_gate_unmet');
                    }
                    $selected->push($found);
                }
            } else {
                $selected = $lineAllocs;
            }

            $verifiedSelected = $selected->filter(fn (PaymentCreditAllocation $a): bool => $a->payment !== null
                && $a->so_id === $soId
                && $a->payment->status === 'verified'
                && $a->payment->grants_funding_authority
                && $a->payment->chapter_id === $chapterId
                && $a->payment->so_id === $soId
                && filled($a->or_reference)
                && $a->or_reference === $a->payment->or_reference);
            if ($verifiedSelected->isEmpty()) {
                $soPayments = $paymentsBySo->get($so->id, collect());
                $hasPendingOnly = $soPayments->contains('status', 'pending_verification')
                    && ! $soPayments->contains('status', 'verified');
                if ($hasPendingOnly) {
                    return $this->rejected('unverified_payment_only');
                }

                return $this->rejected('so_funding_gate_unmet');
            }

            $sumDesignated = '0.00';
            $designationsOut = [];
            foreach ($verifiedSelected as $alloc) {
                $amt = BcMath::format((string) $alloc->amount_php, 2);
                $sumDesignated = BcMath::add($sumDesignated, $amt);
                $designationsOut[] = [
                    'allocation_id' => $alloc->id,
                    'payment_id' => $alloc->payment_id,
                    'or_reference' => $alloc->or_reference,
                    'designated_amount_php' => $amt,
                ];
            }

            $approvedCost = BcMath::format((string) $line->approved_procurement_cost_php, 2);
            if (BcMath::comp($sumDesignated, $approvedCost) < 0) {
                return $this->rejected('so_funding_gate_unmet');
            }

            $verifiedLines[] = [
                'so_id' => $so->id,
                'so_line_id' => $line->id,
                'approved_procurement_cost_php' => $approvedCost,
                'verified_designated_funding_php' => BcMath::format($sumDesignated, 2),
                'verified_designations' => $designationsOut,
                'counts_as_customer_line_credit' => true,
                'creates_second_payment' => false,
            ];
        }

        return [
            'outcome' => 'ready',
            'rejection_code' => null,
            'verified_lines' => $verifiedLines,
        ];
    }

    /** @return array<string, mixed> */
    private function rejected(string $code): array
    {
        return [
            'outcome' => 'rejected',
            'rejection_code' => $code,
            'verified_lines' => [],
        ];
    }
}
