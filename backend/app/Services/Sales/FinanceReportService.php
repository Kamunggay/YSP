<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Exceptions\ContractException;
use App\Http\Requests\Stage3FinanceInput;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\RepfResource;
use App\Http\Resources\SalesInvoiceResource;
use App\Http\Resources\SalesOrderResource;
use App\Models\Buyer;
use App\Models\CustomerRelease;
use App\Models\FinancialResolutionObligation;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\PolicyRecord;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Services\Authority\ChapterAuthority;
use App\Services\Inventory\AdjAndFinanceHistoryReadService;
use App\Services\Shared\BcMath;
use App\Services\Stage4\BoothReconciliationDataSourceInterface;
use App\Services\Stage4\Stage4HistoryDataSourceInterface;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

final class FinanceReportService
{
    /**
     * Build the Stage 3A Finance Report payload (top-level FinanceReport schema;
     * booth reconciliation explicitly deferred to Stage 4).
     *
     * @return array<string, mixed>
     */
    public function build(Request $request): array
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $chapterId = $authority->chapter->id;
        $filters = Stage3FinanceInput::financeReportFilters($request);

        $fromManila = CarbonImmutable::parse($filters['date_from'], 'Asia/Manila')->startOfDay()->utc();
        $untilManila = CarbonImmutable::parse($filters['date_to'], 'Asia/Manila')->addDay()->startOfDay()->utc();
        $generatedAt = CarbonImmutable::instance(now('UTC'))->utc();
        $cutoff = $generatedAt->format('Y-m-d H:i:s.u');

        $buyerId = $filters['buyer_id'];
        $soId = $filters['so_id'];
        $accountId = $filters['payment_account_id'];
        $channel = $filters['channel'];

        if (($buyerId !== null && ! Buyer::where('chapter_id', $chapterId)->whereKey($buyerId)->exists())
            || ($soId !== null && ! SalesOrder::where('chapter_id', $chapterId)->whereKey($soId)->exists())
            || ($accountId !== null && ! $this->hasAccount($chapterId, $accountId))) {
            throw new ContractException(404, 'resource_not_found', 'Resource not found.');
        }

        $periodReceipts = static function ($query) use ($chapterId, $fromManila, $untilManila, $accountId, $channel, $cutoff): void {
            $query->where('chapter_id', $chapterId)->where('status', 'verified')
                ->where('verified_at', '<=', $cutoff)
                ->where('actual_received_at', '>=', $fromManila)
                ->where('actual_received_at', '<', $untilManila)
                ->when($accountId !== null, fn ($q) => $q->where('payment_account_id', $accountId))
                ->when($channel !== null, fn ($q) => $q->where('channel', $channel));
        };

        $query = SalesOrder::where('chapter_id', $chapterId)
            ->with([
                'lines',
                'salesInvoice',
                'payments' => fn ($payments) => $payments->where('chapter_id', $chapterId)->where('status', 'verified')
                    ->where('verified_at', '<=', $cutoff)->with('allocations'),
                'financialResolutionObligations',
            ])
            ->when($buyerId !== null, fn ($q) => $q->where('buyer_id', $buyerId))
            ->when($soId !== null, fn ($q) => $q->whereKey($soId))
            ->when($filters['status'] !== null, fn ($q) => $q->where('status', $filters['status']))
            ->orderBy('created_at')
            ->orderBy('id');

        if ($accountId !== null || $channel !== null) {
            $query->whereHas('payments', $periodReceipts);
        } else {
            $query->where(fn ($orders) => $orders
                ->where(fn ($dated) => $dated->where('created_at', '>=', $fromManila)->where('created_at', '<', $untilManila))
                ->orWhereHas('payments', $periodReceipts));
        }

        $orders = $query->get();

        $channelAgg = [];
        $accountAgg = [];
        $orderRows = [];

        foreach ($orders as $so) {
            $verifiedPayments = $so->payments->sortBy('actual_received_at')->values();
            $allocations = $verifiedPayments->flatMap(fn (Payment $payment) => $payment->allocations)
                ->sortBy('allocated_at')
                ->values();

            $si = $so->salesInvoice;
            $netDue = $si !== null ? BcMath::format((string) $si->net_invoice_due_php, 2) : '0.00';

            $totalVerified = '0.00';
            foreach ($verifiedPayments as $vp) {
                $amt = BcMath::format((string) $vp->amount_php, 2);
                $totalVerified = BcMath::add($totalVerified, $amt);
                if ($vp->actual_received_at === null || $vp->actual_received_at->lt($fromManila)
                    || $vp->actual_received_at->gte($untilManila)
                    || ($channel !== null && $vp->channel !== $channel)
                    || ($accountId !== null && $vp->payment_account_id !== $accountId)) {
                    continue;
                }

                $ch = (string) $vp->channel;
                if (! isset($channelAgg[$ch])) {
                    $channelAgg[$ch] = ['channel' => $ch, 'receipt_count' => 0, 'collected_php' => '0.00'];
                }
                $channelAgg[$ch]['receipt_count']++;
                $channelAgg[$ch]['collected_php'] = BcMath::format(BcMath::add($channelAgg[$ch]['collected_php'], $amt), 2);

                $accId = (string) $vp->payment_account_id;
                $accountKey = $accId.':'.$ch;
                if (! isset($accountAgg[$accountKey])) {
                    $accountAgg[$accountKey] = [
                        'payment_account_id' => $accId,
                        'channel' => $ch,
                        'receipt_count' => 0,
                        'collected_php' => '0.00',
                    ];
                }
                $accountAgg[$accountKey]['receipt_count']++;
                $accountAgg[$accountKey]['collected_php'] = BcMath::format(BcMath::add($accountAgg[$accountKey]['collected_php'], $amt), 2);
            }

            $remainingDue = BcMath::format(BcMath::max('0.00', BcMath::sub($netDue, $totalVerified)), 2);

            $lineSummaries = $so->lines->sortBy('line_number')->values()->map(function (SalesOrderLine $line) use ($allocations) {
                $lineAllocs = $allocations->where('so_line_id', $line->id);
                $allocated = '0.00';
                $fundingDesignated = '0.00';
                $consumed = '0.00';
                $available = '0.00';

                foreach ($lineAllocs as $al) {
                    $amt = BcMath::format((string) $al->amount_php, 2);
                    $allocated = BcMath::add($allocated, $amt);
                    if ($al->purpose === 'procurement_funding') {
                        $fundingDesignated = BcMath::add($fundingDesignated, $amt);
                    }
                    $consumed = BcMath::add($consumed, BcMath::format((string) $al->consumed_release_coverage_php, 2));
                    $available = BcMath::add($available, BcMath::format((string) $al->unconsumed_release_coverage_php, 2));
                }

                return [
                    'so_line_id' => $line->id,
                    'line_number' => (int) $line->line_number,
                    'variant_id' => $line->variant_id,
                    'demand_state' => (string) ($line->demand_state ?? 'unsplit'),
                    'line_net_php' => BcMath::format((string) ($line->line_net_php ?? '0.00'), 2),
                    'approved_procurement_cost_php' => $line->approved_procurement_cost_php !== null
                        ? BcMath::format((string) $line->approved_procurement_cost_php, 2)
                        : null,
                    'allocated_credit_php' => BcMath::format($allocated, 2),
                    'procurement_funding_designated_php' => BcMath::format($fundingDesignated, 2),
                    'release_coverage_consumed_php' => BcMath::format($consumed, 2),
                    'release_coverage_available_php' => BcMath::format($available, 2),
                    'isolated_to_line' => true,
                ];
            })->all();

            $orderDate = CarbonImmutable::instance($so->created_at)->setTimezone('Asia/Manila')->format('Y-m-d');

            $postedReleases = CustomerRelease::where('chapter_id', $chapterId)
                ->where('so_id', $so->id)
                ->where('status', 'posted')
                ->orderBy('posted_at')
                ->orderBy('id')
                ->get()
                ->map(fn (CustomerRelease $release): array => [
                    'id' => $release->id,
                    'dr_reference' => $release->dr_reference,
                    'posted_at' => RepfResource::instant($release->posted_at),
                    'status' => 'posted',
                    'release_coverage_consumed_php' => BcMath::format((string) $release->total_consumed_coverage_php, 2),
                ])
                ->all();

            $orderRows[] = [
                'so_id' => $so->id,
                'buyer_id' => $so->buyer_id,
                'so_reference' => $so->so_reference,
                'so_status' => (string) $so->status,
                'order_date' => $orderDate,
                'sales_invoice' => $si ? SalesInvoiceResource::brief($si) : null,
                'verified_official_receipts' => $verifiedPayments->map(fn (Payment $p) => PaymentResource::financeReportReceipt($p))->all(),
                'credit_allocations' => $allocations->map(fn (PaymentCreditAllocation $a) => PaymentResource::allocationArray($a))->all(),
                'lines' => $lineSummaries,
                'posted_customer_releases' => $postedReleases,
                'remaining_balance_due_php' => $remainingDue,
                'financial_resolution_obligations' => $so->financialResolutionObligations
                    ->sortBy('created_at')
                    ->values()
                    ->map(fn (FinancialResolutionObligation $o) => SalesOrderResource::obligationArray($o))
                    ->all(),
            ];
        }

        ksort($channelAgg);
        ksort($accountAgg);

        return [
            'chapter_id' => $chapterId,
            'date_from' => $filters['date_from'],
            'date_to' => $filters['date_to'],
            'generated_at' => RepfResource::instant($generatedAt),
            'currency' => 'PHP',
            'booth_reconciliation_deferred_to_stage4' => true,
            'orders' => $orderRows,
            'collections_by_channel' => array_values($channelAgg),
            'collections_by_payment_account' => array_values($accountAgg),
        ];
    }

    /**
     * Build Stage 4 FinanceReport extending Stage 3 collections with Booth totals,
     * FinancialResolutions (approval vs execution), and Stage 3->4 obligations.
     *
     * @return array<string, mixed>
     */
    public function buildStage4Report(
        Request $request,
        ?BoothReconciliationDataSourceInterface $reconcileSource = null,
        ?Stage4HistoryDataSourceInterface $historySource = null,
    ): array {
        $base = $this->build($request);
        $fromManila = CarbonImmutable::parse($base['date_from'], 'Asia/Manila')->startOfDay()->utc();
        $untilManila = CarbonImmutable::parse($base['date_to'], 'Asia/Manila')->addDay()->startOfDay()->utc();

        $boothSummary = app(BoothReconciliationReadService::class)->projectChapterBoothsSummary(
            $base['chapter_id'],
            $fromManila,
            $untilManila,
            lock: true,
            source: $reconcileSource,
        );
        $settlements = app(AdjAndFinanceHistoryReadService::class)->projectFinancialResolutionsAndObligations(
            $base['chapter_id'],
            $fromManila,
            $untilManila,
            source: $historySource,
        );

        return [
            ...$base,
            'booth_reconciliation_deferred_to_stage4' => false,
            'business_timezone' => 'Asia/Manila',
            'financial_resolutions' => $settlements['financial_resolutions'],
            'financial_obligations' => $settlements['financial_obligations'],
            'booth_sales_totals' => $boothSummary['booth_sales_totals'],
            'booth_executed_refunds_php' => $boothSummary['booth_executed_refunds_php'],
            'booth_verified_cash_remittances_php' => $boothSummary['booth_verified_cash_remittances_php'],
            'booth_verified_gcash_remittances_php' => $boothSummary['booth_verified_gcash_remittances_php'],
        ];
    }

    private function hasAccount(string $chapterId, string $accountId): bool
    {
        return Payment::where('chapter_id', $chapterId)->where('payment_account_id', $accountId)->exists()
            || PolicyRecord::where('chapter_id', $chapterId)
                ->where('policy_code', 'payment_accounts')
                ->get(['rules_json'])
                ->contains(fn (PolicyRecord $policy) => in_array(
                    $accountId,
                    array_column($policy->rules_json['accounts'] ?? [], 'payment_account_id'),
                    true,
                ));
    }
}
