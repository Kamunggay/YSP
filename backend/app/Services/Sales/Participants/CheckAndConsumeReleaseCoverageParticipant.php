<?php

declare(strict_types=1);

namespace App\Services\Sales\Participants;

use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CheckAndConsumeReleaseCoverageParticipant implements CheckAndConsumeReleaseCoverageParticipantInterface
{
    public function checkAndConsumeReleaseCoverage(array $input, bool $consume = true): array
    {
        $run = fn (): array => $this->execute($input, $consume);
        if (DB::transactionLevel() > 0) {
            return $run();
        }

        if ($consume) {
            throw new \LogicException('Release coverage must be consumed inside the posting transaction.');
        }

        return DB::transaction($run);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function execute(array $input, bool $consume): array
    {
        $chapterId = (string) $input['chapter_id'];
        $soId = (string) $input['so_id'];
        $committedAt = isset($input['committed_at']) && is_string($input['committed_at']) && $input['committed_at'] !== ''
            ? CarbonImmutable::parse($input['committed_at'])->utc()
            : CarbonImmutable::instance(now('UTC'))->utc();
        $items = $input['items'] ?? [];

        if ($items === []) {
            return $this->rejected('insufficient_release_coverage');
        }

        // Canonical Lock 1 -> 2 -> 4 -> 5 -> 6
        $so = SalesOrder::where('chapter_id', $chapterId)->whereKey($soId)->lockForUpdate()->first();
        if (! $so || $so->status === 'canceled') {
            return $this->rejected('so_canceled');
        }

        $soLines = SalesOrderLine::where('so_id', $so->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $payments = Payment::where('chapter_id', $chapterId)
            ->where('so_id', $so->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $allSoAllocations = PaymentCreditAllocation::where('chapter_id', $chapterId)
            ->where('so_id', $so->id)
            ->whereHas('payment', fn ($q) => $q->where('status', 'verified')
                ->whereColumn('payments.or_reference', 'payment_credit_allocations.or_reference')
                ->where('payments.or_reference', '!=', ''))
            ->orderBy('allocated_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $si = SalesInvoice::where('chapter_id', $chapterId)->where('so_id', $so->id)->lockForUpdate()->first();

        $verifiedPayments = $payments->where('status', 'verified');
        $pendingPayments = $payments->where('status', 'pending_verification');

        if ($verifiedPayments->isEmpty()) {
            if ($pendingPayments->isNotEmpty()) {
                return $this->rejected('unverified_payment_only');
            }
            if ($si !== null) {
                return $this->rejected('invoice_only_no_coverage');
            }

            return $this->rejected('insufficient_release_coverage');
        }

        $allocsByLine = $allSoAllocations->groupBy('so_line_id');
        $plans = [];

        $requiredByLine = [];
        foreach ($items as $item) {
            $lineId = (string) $item['so_line_id'];
            $requiredByLine[$lineId] = BcMath::add($requiredByLine[$lineId] ?? '0.00', (string) $item['required_merchandise_value_php']);
        }

        foreach ($requiredByLine as $lineId => $lineRequired) {
            $required = BcMath::format($lineRequired, 2);

            if (! $soLines->has($lineId)) {
                return $this->rejected('insufficient_release_coverage');
            }

            $lineAllocs = $allocsByLine->get($lineId, collect());
            $availableOnLine = '0.00';
            foreach ($lineAllocs as $alloc) {
                $availableOnLine = BcMath::add($availableOnLine, (string) $alloc->unconsumed_release_coverage_php);
            }
            $availableOnLine = BcMath::format($availableOnLine, 2);

            if (BcMath::comp($availableOnLine, $required) < 0) {
                // Distinguish cross-line credit spillover attempts from ordinary insufficient coverage.
                $otherLinesUnconsumed = '0.00';
                foreach ($allocsByLine as $otherId => $group) {
                    if ($otherId === $lineId) {
                        continue;
                    }
                    foreach ($group as $oa) {
                        $otherLinesUnconsumed = BcMath::add($otherLinesUnconsumed, (string) $oa->unconsumed_release_coverage_php);
                    }
                }
                if (BcMath::comp($otherLinesUnconsumed, '0.00') > 0
                    && BcMath::comp(BcMath::add($availableOnLine, $otherLinesUnconsumed), $required) >= 0) {
                    return $this->rejected('cross_line_credit_forbidden');
                }

                if ($pendingPayments->isNotEmpty() && ! BcMath::isPositive($availableOnLine)) {
                    return $this->rejected('unverified_payment_only');
                }

                return $this->rejected('insufficient_release_coverage');
            }

            $plans[] = [
                'line_id' => $lineId,
                'required' => $required,
                'allocations' => $lineAllocs,
                'available' => $availableOnLine,
            ];
        }

        // All items validated; consume FIFO within each exact so_line_id (PAY-06 single-count credit).
        $consumedItems = [];
        foreach ($plans as $plan) {
            $remainingNeed = $plan['required'];
            $sourceIds = [];
            $includesFundingCredit = false;

            foreach ($plan['allocations'] as $alloc) {
                if (! BcMath::isPositive($remainingNeed)) {
                    break;
                }
                $unconsumed = BcMath::format((string) $alloc->unconsumed_release_coverage_php, 2);
                if (! BcMath::isPositive($unconsumed)) {
                    continue;
                }

                $take = BcMath::min($remainingNeed, $unconsumed);
                $newConsumed = BcMath::format(BcMath::add((string) $alloc->consumed_release_coverage_php, $take), 2);
                $newUnconsumed = BcMath::format(BcMath::max('0.00', BcMath::sub($unconsumed, $take)), 2);

                if ($consume) {
                    $alloc->update([
                        'consumed_release_coverage_php' => $newConsumed,
                        'unconsumed_release_coverage_php' => $newUnconsumed,
                        'updated_at' => $committedAt,
                    ]);
                }

                $sourceIds[] = $alloc->id;
                if ($alloc->purpose === 'procurement_funding') {
                    $includesFundingCredit = true;
                }
                $remainingNeed = BcMath::sub($remainingNeed, $take);
            }

            $remainingLineCoverage = BcMath::format(BcMath::max('0.00', BcMath::sub($plan['available'], $plan['required'])), 2);
            $consumedItems[] = [
                'so_line_id' => $plan['line_id'],
                'consumed_coverage_php' => $plan['required'],
                'remaining_line_coverage_php' => $remainingLineCoverage,
                'source_allocation_ids' => $sourceIds,
                'includes_procurement_funding_credit' => $includesFundingCredit,
                'double_charged' => false,
            ];
        }

        return [
            'outcome' => 'ready',
            'rejection_code' => null,
            'consumed_items' => $consumedItems,
        ];
    }

    /** @return array<string, mixed> */
    private function rejected(string $code): array
    {
        return [
            'outcome' => 'rejected',
            'rejection_code' => $code,
            'consumed_items' => [],
        ];
    }
}
