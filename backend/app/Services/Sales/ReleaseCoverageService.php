<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\SalesOrder;
use App\Services\Stage3\Stage3Support;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Evaluates (preview mode) and consumes (post mode) line-isolated SO release coverage
 * from verified Official Receipt allocations without allowing SI-only, unverified, or cross-line credit.
 */
final class ReleaseCoverageService
{
    /**
     * Evaluate line coverage for prepare/reviseCustomerRelease without mutating allocations.
     *
     * @param  list<array{so_line_id: string, required_merchandise_value_php: string}>  $items
     * @return list<array<string, mixed>>
     */
    public function previewOrFail(string $chapterId, SalesOrder $so, array $items): array
    {
        if (strtolower((string) $so->status) === 'canceled') {
            throw Stage3Support::conflict('insufficient_release_coverage', 'Canceled Sales Orders cannot authorize release coverage.');
        }

        $allocations = PaymentCreditAllocation::where('chapter_id', $chapterId)
            ->where('so_id', $so->id)
            ->whereIn('purpose', ['release_coverage', 'procurement_funding'])
            ->whereHas('payment', fn ($q) => $q->where('status', 'verified')->where('grants_credit_authority', true))
            ->orderBy('allocated_at')
            ->orderBy('id')
            ->sharedLock()
            ->get();

        $byLine = $allocations->groupBy('so_line_id');
        $hasUnverifiedPayments = Payment::where('chapter_id', $chapterId)
            ->where('so_id', $so->id)
            ->where('status', 'pending_verification')
            ->sharedLock()
            ->exists();

        $coverages = [];
        foreach ($items as $item) {
            $lineId = $item['so_line_id'];
            $required = BigDecimal::of($item['required_merchandise_value_php']);
            $lineAllocations = $byLine->get($lineId, collect());

            $available = $lineAllocations->reduce(
                fn (BigDecimal $sum, PaymentCreditAllocation $alloc) => $sum->plus($alloc->unconsumed_release_coverage_php),
                BigDecimal::zero(),
            );

            if ($available->isLessThan($required)) {
                $otherLineHasCredit = $allocations->contains(
                    fn (PaymentCreditAllocation $alloc) => $alloc->so_line_id !== $lineId
                        && BigDecimal::of($alloc->unconsumed_release_coverage_php)->isPositive()
                );

                $message = match (true) {
                    $otherLineHasCredit && $available->isZero() => 'Credit allocated to another SO line cannot cover this line (PAY-06).',
                    $hasUnverifiedPayments => 'Unverified payment submissions do not grant release coverage until FINANCE issues an Official Receipt.',
                    $allocations->isEmpty() => 'A Sales Invoice without verified OR credit allocation does not grant release coverage.',
                    default => "Verified unconsumed release coverage on SO line {$lineId} is insufficient.",
                };

                throw Stage3Support::conflict('insufficient_release_coverage', $message);
            }

            $coverages[] = [
                'so_line_id' => $lineId,
                'batch_line_merchandise_value_php' => (string) $required->toScale(2, RoundingMode::HalfUp),
                'unconsumed_allocated_credit_php' => (string) $available->toScale(2, RoundingMode::HalfUp),
                'consumed_coverage_php' => '0.00',
                'source_allocation_ids' => $lineAllocations
                    ->filter(fn (PaymentCreditAllocation $alloc) => BigDecimal::of($alloc->unconsumed_release_coverage_php)->isPositive())
                    ->pluck('id')
                    ->values()
                    ->all(),
                'includes_procurement_funding_credit' => $lineAllocations->contains('purpose', 'procurement_funding'),
                'double_charged' => false,
                'cross_line_credit_used' => false,
                'invoice_or_unverified_only' => false,
            ];
        }

        return $coverages;
    }
}
