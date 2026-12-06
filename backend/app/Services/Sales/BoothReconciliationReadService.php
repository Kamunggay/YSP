<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Models\Booth;
use App\Services\Inventory\BoothCustodyQueryService;
use App\Services\Stage4\BoothReconciliationDataSourceInterface;
use App\Services\Stage4\Stage4Value;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Shared Stage 4A read projection for booth sales (live vs manual outage), manual OR booklets,
 * float movements (zero revenue), remittances, independent cash/GCash reconciliation, and closure blockers.
 */
final class BoothReconciliationReadService
{
    public function __construct(
        private readonly BoothReconciliationDataSourceInterface $defaultSource,
        private readonly BoothCustodyQueryService $custodyQueries,
    ) {}

    /**
     * Build a complete BoothReportRow projection for one booth within an optional Asia/Manila UTC window.
     *
     * @return array<string, mixed>
     */
    public function projectBooth(
        Booth $booth,
        ?CarbonImmutable $fromUtc = null,
        ?CarbonImmutable $untilUtc = null,
        bool $lock = false,
        ?BoothReconciliationDataSourceInterface $source = null,
    ): array {
        return $this->buildBoothProjection(
            $booth,
            $fromUtc,
            $untilUtc,
            $lock,
            $source ?? $this->defaultSource,
        )['row'];
    }

    /** @return list<array<string, mixed>> */
    public function lockSalesForCashRefund(Booth $booth): array
    {
        return $this->defaultSource->sales($booth->chapter_id, $booth->id, lock: true);
    }

    /** @param list<array<string, mixed>> $sales */
    public function salesCashStillDueForRefund(Booth $booth, array $sales): string
    {
        return $this->computeCashReconciliation(
            $sales,
            [],
            $this->verifiedRemittances($this->defaultSource->remittances($booth->chapter_id, $booth->id, lock: true)),
            $this->defaultSource->boothFinancialResolutions($booth->chapter_id, $booth->id, lock: true),
            null,
        )['sales_cash_still_due_php'];
    }

    /**
     * @return array{row: array<string, mixed>, period_executed_refunds_php: string}
     */
    private function buildBoothProjection(
        Booth $booth,
        ?CarbonImmutable $fromUtc,
        ?CarbonImmutable $untilUtc,
        bool $lock,
        BoothReconciliationDataSourceInterface $src,
    ): array {
        $chapterId = $booth->chapter_id;

        $checkouts = $src->checkouts($chapterId, $booth->id, $lock);
        $allSales = $src->sales($chapterId, $booth->id, $lock);
        $manualBooks = $src->manualOrBooks($chapterId, $booth->id, $lock);
        $returns = $src->returns($chapterId, $booth->id, $lock);
        $floats = $src->floatMovements($chapterId, $booth->id, $lock);
        $remittances = $src->remittances($chapterId, $booth->id, $lock);
        $review = $src->latestCloseoutReview($chapterId, $booth->id, $lock);
        $openAdjs = $src->openBoothAdjs($chapterId, $booth->id, $lock);
        $resolutions = $src->boothFinancialResolutions($chapterId, $booth->id, $lock);

        $salesInPeriod = array_values(array_filter(
            $allSales,
            fn (array $sale): bool => Stage4Value::inOptionalPeriod($sale['original_sold_at'] ?? $sale['created_at'] ?? null, $fromUtc, $untilUtc),
        ));

        $liveTotal = BigDecimal::of('0.00');
        $manualTotal = BigDecimal::of('0.00');
        $projectedSales = [];
        foreach ($salesInPeriod as $sale) {
            $projected = $this->formatSale($sale);
            $amt = BigDecimal::of($projected['total_php']);
            if ($projected['entry_mode'] === 'manual_outage') {
                $manualTotal = $manualTotal->plus($amt);
            } else {
                $liveTotal = $liveTotal->plus($amt);
            }
            $projectedSales[] = $projected;
        }
        $grossTotal = $liveTotal->plus($manualTotal);

        $projectedManualBooks = array_map(
            fn (array $book): array => $this->projectManualBook($book, $allSales),
            $manualBooks,
        );

        $verifiedReturns = array_values(array_filter(
            $returns,
            fn (array $ret): bool => ($ret['status'] ?? null) === 'posted',
        ));
        $projectedReturns = array_map(fn (array $ret): array => [
            'id' => (string) $ret['id'],
            'posted_at' => Stage4Value::instant($ret['posted_at'] ?? null),
            'lines' => $this->normalizeLines($ret['lines'] ?? []),
        ], $verifiedReturns);

        $activeFloats = array_values(array_filter(
            $floats,
            fn (array $fl): bool => ! in_array((string) ($fl['status'] ?? 'posted'), ['voided', 'canceled'], true),
        ));
        $projectedFloats = array_map(fn (array $fl): array => [
            'id' => (string) $fl['id'],
            'direction' => (string) $fl['direction'],
            'amount_php' => Stage4Value::php($fl['amount_php'] ?? '0.00'),
            'transferred_at' => Stage4Value::instant($fl['transferred_at'] ?? null),
            'revenue_recognized_php' => '0.00',
        ], $activeFloats);

        $verifiedRemittances = $this->verifiedRemittances($remittances);
        $projectedRemittances = array_map(fn (array $rem): array => [
            'id' => (string) $rem['id'],
            'channel' => (string) $rem['channel'],
            'amount_php' => Stage4Value::php($rem['amount_php'] ?? '0.00'),
            'verified_at' => Stage4Value::instant($rem['verified_at'] ?? null),
            'verified_by' => (string) ($rem['verified_by'] ?? ''),
        ], $verifiedRemittances);

        $reconciliation = $this->computeCashReconciliation(
            $allSales,
            $activeFloats,
            $verifiedRemittances,
            $resolutions,
            $review,
        );

        $custodyRows = $this->custodyQueries->projectLocationBalances($chapterId, locationId: $booth->location_id, lock: $lock);
        $closureBlockers = $this->computeClosureBlockers(
            $booth,
            $custodyRows,
            $projectedManualBooks,
            $openAdjs,
            $reconciliation,
            $review,
            $checkouts,
            $allSales,
            $verifiedReturns,
        );

        $openAdjIds = array_values(array_map(fn (array $a): string => (string) $a['id'], $openAdjs));

        $executedRefundsPeriod = BigDecimal::of('0.00');
        foreach ($resolutions as $res) {
            if (($res['status'] ?? null) === 'executed'
                && ($res['resolution_mode'] ?? null) === 'refund_disbursement'
                && Stage4Value::inOptionalPeriod($res['executed_at'] ?? null, $fromUtc, $untilUtc)) {
                $executedRefundsPeriod = $executedRefundsPeriod->plus(Stage4Value::php($res['amount_php'] ?? '0.00'));
            }
        }

        return [
            'row' => [
                'booth_id' => $booth->id,
                'event_id' => $booth->event_id,
                'status' => (string) $booth->status,
                'checkouts' => array_map(fn (array $chk): array => [
                    'id' => (string) $chk['id'],
                    'posted_at' => Stage4Value::instant($chk['posted_at'] ?? null),
                    'lines' => $this->normalizeLines($chk['lines'] ?? []),
                ], array_values(array_filter($checkouts, fn (array $c): bool => ($c['status'] ?? 'posted') === 'posted'))),
                'sales' => $projectedSales,
                'sales_totals' => [
                    'live_sales_php' => Stage4Value::php((string) $liveTotal),
                    'manual_sales_php' => Stage4Value::php((string) $manualTotal),
                    'gross_sales_php' => Stage4Value::php((string) $grossTotal),
                ],
                'manual_or_books' => $projectedManualBooks,
                'verified_returns' => $projectedReturns,
                'open_damage_or_variance_adj_ids' => $openAdjIds,
                'float_movements' => $projectedFloats,
                'verified_remittances' => $projectedRemittances,
                'closure_ready' => $closureBlockers === [],
                'closure_blockers' => $closureBlockers,
                'cash_reconciliation' => $reconciliation,
            ],
            'period_executed_refunds_php' => Stage4Value::php((string) $executedRefundsPeriod),
        ];
    }

    /**
     * Build chapter-wide booth summary totals for BoothsReport and Stage 4 FinanceReport.
     *
     * @return array<string, mixed>
     */
    public function projectChapterBoothsSummary(
        string $chapterId,
        ?CarbonImmutable $fromUtc = null,
        ?CarbonImmutable $untilUtc = null,
        bool $lock = false,
        ?BoothReconciliationDataSourceInterface $source = null,
    ): array {
        $src = $source ?? $this->defaultSource;
        $booths = $src->booths($chapterId, lock: $lock);

        $rows = [];
        $liveTotals = BigDecimal::of('0.00');
        $manualTotals = BigDecimal::of('0.00');
        $executedRefunds = BigDecimal::of('0.00');
        $verifiedCashRem = BigDecimal::of('0.00');
        $verifiedGcashRem = BigDecimal::of('0.00');

        foreach ($booths as $booth) {
            $bundle = $this->buildBoothProjection($booth, $fromUtc, $untilUtc, $lock, $src);
            $row = $bundle['row'];
            $rows[] = $row;
            $liveTotals = $liveTotals->plus($row['sales_totals']['live_sales_php']);
            $manualTotals = $manualTotals->plus($row['sales_totals']['manual_sales_php']);
            $executedRefunds = $executedRefunds->plus($bundle['period_executed_refunds_php']);

            foreach ($row['verified_remittances'] as $rem) {
                if (! Stage4Value::inOptionalPeriod($rem['verified_at'] ?? null, $fromUtc, $untilUtc)) {
                    continue;
                }
                if ($rem['channel'] === 'cash') {
                    $verifiedCashRem = $verifiedCashRem->plus($rem['amount_php']);
                } elseif ($rem['channel'] === 'gcash') {
                    $verifiedGcashRem = $verifiedGcashRem->plus($rem['amount_php']);
                }
            }
        }

        return [
            'booths' => $rows,
            'booth_sales_totals' => [
                'live_sales_php' => Stage4Value::php((string) $liveTotals),
                'manual_sales_php' => Stage4Value::php((string) $manualTotals),
                'gross_sales_php' => Stage4Value::php((string) $liveTotals->plus($manualTotals)),
            ],
            'booth_executed_refunds_php' => Stage4Value::php((string) $executedRefunds),
            'booth_verified_cash_remittances_php' => Stage4Value::php((string) $verifiedCashRem),
            'booth_verified_gcash_remittances_php' => Stage4Value::php((string) $verifiedGcashRem),
        ];
    }

    /** @return array<string, mixed> */
    private function formatSale(array $sale): array
    {
        $entryMode = (string) ($sale['entry_mode'] ?? 'live');
        $isManual = $entryMode === 'manual_outage';
        $payment = is_array($sale['payment'] ?? null) ? $sale['payment'] : [];

        return [
            'id' => (string) $sale['id'],
            'entry_mode' => $entryMode,
            'receipt_reference' => (string) $sale['receipt_reference'],
            'original_sold_at' => Stage4Value::instant($sale['original_sold_at'] ?? null),
            'entered_at' => Stage4Value::instant($sale['entered_at'] ?? $sale['original_sold_at'] ?? null),
            'manual_or_book_id' => $isManual ? ($sale['manual_or_book_id'] ?? null) : null,
            'manual_or_number' => $isManual && isset($sale['manual_or_number']) ? (int) $sale['manual_or_number'] : null,
            'payment' => [
                'channel' => (string) ($payment['channel'] ?? 'cash'),
                'amount_php' => Stage4Value::php($payment['amount_php'] ?? $sale['total_php'] ?? '0.00'),
                'payment_account_id' => $payment['payment_account_id'] ?? null,
                'channel_transaction_reference' => $payment['channel_transaction_reference'] ?? null,
                'payer_name' => (string) ($payment['payer_name'] ?? 'Booth buyer'),
                'received_at' => Stage4Value::instant($payment['received_at'] ?? $sale['original_sold_at'] ?? null),
                'verified' => (bool) ($payment['verified'] ?? true),
                'verified_by' => (string) ($payment['verified_by'] ?? $sale['recorded_by'] ?? ''),
                'verified_at' => Stage4Value::instant($payment['verified_at'] ?? $sale['entered_at'] ?? null),
                'verification_evidence' => $payment['verification_evidence'] ?? null,
            ],
            'lines' => $this->normalizeLines($sale['lines'] ?? []),
            'total_php' => Stage4Value::php($sale['total_php'] ?? '0.00'),
        ];
    }

    /**
     * Compute unresolved manual OR numbers strictly below the reconciled unused tail.
     *
     * @param  list<array<string, mixed>>  $allSales
     * @return array<string, mixed>
     */
    private function projectManualBook(array $book, array $allSales): array
    {
        $bookId = (string) $book['id'];
        $start = (int) $book['start_number'];
        $end = (int) $book['end_number'];
        $voids = is_array($book['voided_receipts'] ?? null) ? $book['voided_receipts'] : [];
        $exceptions = is_array($book['resolved_exceptions'] ?? null) ? $book['resolved_exceptions'] : [];
        $recon = is_array($book['reconciliation'] ?? null) ? $book['reconciliation'] : null;

        $usedNums = [];
        foreach ($allSales as $sale) {
            if (($sale['entry_mode'] ?? null) === 'manual_outage'
                && ($sale['manual_or_book_id'] ?? null) === $bookId
                && isset($sale['manual_or_number'])) {
                $usedNums[(int) $sale['manual_or_number']] = true;
            }
        }
        $voidNums = [];
        foreach ($voids as $v) {
            if (isset($v['manual_or_number'])) {
                $voidNums[(int) $v['manual_or_number']] = true;
            }
        }
        $exceptionNums = [];
        foreach ($exceptions as $ex) {
            if (isset($ex['manual_or_number'])) {
                $exceptionNums[(int) $ex['manual_or_number']] = true;
            }
        }

        $missing = [];
        $upperBound = null;
        if ($recon !== null && is_array($recon['tail'] ?? null)) {
            $allUsed = (bool) ($recon['tail']['all_used'] ?? false);
            $firstUnused = $recon['tail']['first_unused_number'] ?? null;
            $upperBound = $allUsed ? $end : ($firstUnused !== null ? ((int) $firstUnused - 1) : $end);
        } elseif ($usedNums !== [] || $voidNums !== []) {
            $upperBound = max([...array_keys($usedNums), ...array_keys($voidNums)]);
        }

        if ($upperBound !== null) {
            for ($n = $start; $n <= min($end, $upperBound); $n++) {
                if (! isset($usedNums[$n]) && ! isset($voidNums[$n]) && ! isset($exceptionNums[$n])) {
                    $missing[] = $n;
                }
            }
        }

        return [
            'id' => $bookId,
            'series_prefix' => (string) $book['series_prefix'],
            'start_number' => $start,
            'end_number' => $end,
            'voided_receipts' => array_values($voids),
            'missing_numbers' => $missing,
            'resolved_exceptions' => array_values($exceptions),
            'reconciliation' => $recon,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $remittances
     * @return list<array<string, mixed>>
     */
    private function verifiedRemittances(array $remittances): array
    {
        return array_values(array_filter($remittances, fn (array $rem): bool => ($rem['status'] ?? 'verified') === 'verified'));
    }

    /**
     * @param  list<array<string, mixed>>  $sales
     * @param  list<array<string, mixed>>  $floats
     * @param  list<array<string, mixed>>  $remittances
     * @param  list<array<string, mixed>>  $resolutions
     * @param  array<string, mixed>|null  $review
     * @return array<string, string>
     */
    private function computeCashReconciliation(
        array $sales,
        array $floats,
        array $remittances,
        array $resolutions,
        ?array $review,
    ): array {
        $floatIssued = BigDecimal::of('0.00');
        $floatReturned = BigDecimal::of('0.00');
        foreach ($floats as $fl) {
            $amt = BigDecimal::of(Stage4Value::php($fl['amount_php'] ?? '0.00'));
            if (($fl['direction'] ?? null) === 'issue') {
                $floatIssued = $floatIssued->plus($amt);
            } elseif (($fl['direction'] ?? null) === 'return') {
                $floatReturned = $floatReturned->plus($amt);
            }
        }

        $cashSales = BigDecimal::of('0.00');
        $gcashExpected = BigDecimal::of('0.00');
        foreach ($sales as $sale) {
            $payment = is_array($sale['payment'] ?? null) ? $sale['payment'] : [];
            $channel = (string) ($payment['channel'] ?? 'cash');
            $amt = BigDecimal::of(Stage4Value::php($sale['total_php'] ?? $payment['amount_php'] ?? '0.00'));
            if ($channel === 'cash') {
                $cashSales = $cashSales->plus($amt);
            } elseif ($channel === 'gcash') {
                $gcashExpected = $gcashExpected->plus($amt);
            }
        }

        // Only EXECUTED booth_cash refunds reduce sales cash due; approved_pending_execution does not.
        $executedBoothRefunds = BigDecimal::of('0.00');
        foreach ($resolutions as $res) {
            $disbSource = $res['disbursement_source'] ?? ($res['refund']['disbursement_source'] ?? null);
            if (($res['status'] ?? null) === 'executed'
                && ($res['resolution_mode'] ?? null) === 'refund_disbursement'
                && $disbSource === 'booth_cash') {
                $executedBoothRefunds = $executedBoothRefunds->plus(Stage4Value::php($res['amount_php'] ?? '0.00'));
            }
        }

        $cashRemittances = BigDecimal::of('0.00');
        $gcashRemittances = BigDecimal::of('0.00');
        foreach ($remittances as $rem) {
            $amt = BigDecimal::of(Stage4Value::php($rem['amount_php'] ?? '0.00'));
            if (($rem['channel'] ?? null) === 'cash') {
                $cashRemittances = $cashRemittances->plus($amt);
            } elseif (($rem['channel'] ?? null) === 'gcash') {
                $gcashRemittances = $gcashRemittances->plus($amt);
            }
        }

        $floatStillDue = $floatIssued->minus($floatReturned);
        $salesCashStillDue = $cashSales->minus($executedBoothRefunds)->minus($cashRemittances);
        $expectedCashDue = $floatStillDue->plus($salesCashStillDue);
        $actualCountedCash = BigDecimal::of(Stage4Value::php(
            $review['reconciliation']['actual_counted_cash_php']
            ?? $review['actual_counted_cash_php']
            ?? '0.00'
        ));
        $cashDifference = $actualCountedCash->minus($expectedCashDue);
        $gcashDifference = $gcashRemittances->minus($gcashExpected);

        return [
            'float_issued_php' => Stage4Value::php((string) $floatIssued),
            'verified_cash_sales_php' => Stage4Value::php((string) $cashSales),
            'executed_booth_cash_refunds_php' => Stage4Value::php((string) $executedBoothRefunds),
            'prior_verified_sales_remittances_php' => Stage4Value::php((string) $cashRemittances),
            'prior_verified_float_returns_php' => Stage4Value::php((string) $floatReturned),
            'float_still_due_php' => Stage4Value::php((string) $floatStillDue),
            'sales_cash_still_due_php' => Stage4Value::php((string) $salesCashStillDue),
            'actual_counted_cash_php' => Stage4Value::php((string) $actualCountedCash),
            'gcash_expected_total_php' => Stage4Value::php((string) $gcashExpected),
            'gcash_verified_total_php' => Stage4Value::php((string) $gcashRemittances),
            'expected_cash_due_php' => Stage4Value::php((string) $expectedCashDue),
            'cash_difference_php' => Stage4Value::php((string) $cashDifference),
            'gcash_difference_php' => Stage4Value::php((string) $gcashDifference),
        ];
    }

    /**
     * Derive explicit booth close-out blockers independently of posted usable returns.
     *
     * @param  list<array<string, mixed>>  $custodyRows
     * @param  list<array<string, mixed>>  $manualBooks
     * @param  list<array<string, mixed>>  $openAdjs
     * @param  array<string, string>  $reconciliation
     * @param  array<string, mixed>|null  $review
     * @param  list<array<string, mixed>>  $checkouts
     * @param  list<array<string, mixed>>  $sales
     * @param  list<array<string, mixed>>  $verifiedReturns
     * @return list<array<string, string>>
     */
    private function computeClosureBlockers(
        Booth $booth,
        array $custodyRows,
        array $manualBooks,
        array $openAdjs,
        array $reconciliation,
        ?array $review,
        array $checkouts,
        array $sales,
        array $verifiedReturns,
    ): array {
        $blockers = [];

        $custodyVariants = [];
        foreach ($custodyRows as $row) {
            if (BigDecimal::of($row['booth_usable_custody'])->compareTo('0') > 0
                || BigDecimal::of($row['booth_total_custody'])->compareTo('0') > 0) {
                $custodyVariants[(string) ($row['variant_id'] ?? $booth->id)] = true;
            }
        }
        if ($custodyVariants === [] && $custodyRows === [] && $checkouts !== []) {
            $netByVariant = [];
            foreach ($checkouts as $chk) {
                foreach ($chk['lines'] ?? [] as $l) {
                    $vid = (string) ($l['variant_id'] ?? $booth->id);
                    $netByVariant[$vid] = ($netByVariant[$vid] ?? BigDecimal::of('0'))
                        ->plus((string) ($l['actual_quantity'] ?? $l['quantity'] ?? '0'));
                }
            }
            foreach ($sales as $sale) {
                foreach ($sale['lines'] ?? [] as $l) {
                    $vid = (string) ($l['variant_id'] ?? $booth->id);
                    $netByVariant[$vid] = ($netByVariant[$vid] ?? BigDecimal::of('0'))
                        ->minus((string) ($l['quantity'] ?? '0'));
                }
            }
            foreach ($verifiedReturns as $ret) {
                foreach ($ret['lines'] ?? [] as $l) {
                    $vid = (string) ($l['variant_id'] ?? $booth->id);
                    $netByVariant[$vid] = ($netByVariant[$vid] ?? BigDecimal::of('0'))
                        ->minus((string) ($l['quantity'] ?? '0'));
                }
            }
            foreach ($netByVariant as $vid => $net) {
                if ($net->compareTo('0') > 0) {
                    $custodyVariants[$vid] = true;
                }
            }
        }
        foreach (array_keys($custodyVariants) as $variantId) {
            $blockers[] = [
                'code' => 'remaining_custody',
                'resource_id' => $variantId,
                'message' => 'Booth still has positive custody balance or unresolved count units.',
            ];
        }

        foreach ($manualBooks as $book) {
            if ($book['reconciliation'] === null) {
                $blockers[] = [
                    'code' => 'manual_or_unreconciled',
                    'resource_id' => $book['id'],
                    'message' => 'Allocated manual OR booklet has not been reconciled.',
                ];
            }
            if ($book['missing_numbers'] !== []) {
                $blockers[] = [
                    'code' => 'manual_or_missing_numbers',
                    'resource_id' => $book['id'],
                    'message' => 'Manual OR booklet has undocumented missing receipt numbers.',
                ];
            }
        }

        foreach ($openAdjs as $adj) {
            $kind = (string) ($adj['adj_kind'] ?? '');
            $code = $kind === 'booth_damage' ? 'unresolved_damage_adj' : 'unresolved_count_variance_adj';
            $blockers[] = [
                'code' => $code,
                'resource_id' => (string) $adj['id'],
                'message' => "Linked {$kind} ADJ remains unresolved.",
            ];
        }

        if ($reconciliation['float_still_due_php'] !== '0.00') {
            $blockers[] = [
                'code' => 'float_unreconciled',
                'resource_id' => $booth->id,
                'message' => 'Booth float balance remains unreturned.',
            ];
        }
        if ($reconciliation['sales_cash_still_due_php'] !== '0.00'
            || $reconciliation['cash_difference_php'] !== '0.00'
            || $reconciliation['actual_counted_cash_php'] !== '0.00') {
            $blockers[] = [
                'code' => 'cash_unreconciled',
                'resource_id' => $booth->id,
                'message' => 'Sales cash due or counted cash discrepancy remains unresolved.',
            ];
        }
        if ($reconciliation['gcash_difference_php'] !== '0.00') {
            $blockers[] = [
                'code' => 'gcash_unreconciled',
                'resource_id' => $booth->id,
                'message' => 'Official-account GCash verification differs from expected booth GCash sales.',
            ];
        }
        if ($review === null
            || (int) ($review['reviewed_booth_version'] ?? 0) !== (int) $booth->version
            || ! $this->reconciliationMatches($review['reconciliation'] ?? null, $reconciliation)) {
            $blockers[] = [
                'code' => 'independent_review_missing',
                'resource_id' => $booth->id,
                'message' => 'Current independent close-out review is required before booth closure.',
            ];
        }

        return $blockers;
    }

    /**
     * @param  array<string, string>  $expected
     */
    private function reconciliationMatches(mixed $stored, array $expected): bool
    {
        if (! is_array($stored)) {
            return false;
        }

        foreach ($expected as $key => $val) {
            if (! array_key_exists($key, $stored) || Stage4Value::php($stored[$key]) !== $val) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array<string, mixed>> */
    private function normalizeLines(mixed $lines): array
    {
        return is_array($lines) ? array_values($lines) : [];
    }
}
