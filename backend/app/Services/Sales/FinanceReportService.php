<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Http\Requests\Stage3FinanceInput;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\RepfResource;
use App\Http\Resources\SalesInvoiceResource;
use App\Http\Resources\SalesOrderResource;
use App\Models\FinancialResolutionObligation;
use App\Models\Payment;
use App\Models\PaymentCreditAllocation;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Services\Authority\ChapterAuthority;
use App\Services\Shared\BcMath;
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
        $toManila = CarbonImmutable::parse($filters['date_to'], 'Asia/Manila')->endOfDay()->utc();
        $generatedAt = CarbonImmutable::instance(now('UTC'))->utc();

        $query = SalesOrder::where('chapter_id', $chapterId)
            ->whereBetween('created_at', [$fromManila, $toManila])
            ->with([
                'lines',
                'salesInvoice.adjustments',
                'payments.allocations',
                'financialResolutionObligations',
            ])
            ->orderBy('created_at')
            ->orderBy('id');

        if ($filters['buyer_id'] !== null) {
            $query->where('buyer_id', $filters['buyer_id']);
        }
        if ($filters['so_id'] !== null) {
            $query->where('id', $filters['so_id']);
        }
        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }

        $orders = $query->sharedLock()->get();

        $channelAgg = [];
        $accountAgg = [];
        $orderRows = [];

        foreach ($orders as $so) {
            $verifiedPayments = $so->payments
                ->where('status', 'verified')
                ->sortBy('actual_received_at')
                ->values();

            if ($filters['channel'] !== null) {
                $verifiedPayments = $verifiedPayments->where('channel', $filters['channel'])->values();
            }
            if ($filters['payment_account_id'] !== null) {
                $verifiedPayments = $verifiedPayments->where('payment_account_id', $filters['payment_account_id'])->values();
            }

            if (($filters['channel'] !== null || $filters['payment_account_id'] !== null) && $verifiedPayments->isEmpty()) {
                continue;
            }

            $allVerifiedIds = $verifiedPayments->pluck('id')->all();
            $allocations = $so->payments
                ->where('status', 'verified')
                ->flatMap(fn (Payment $p) => $p->allocations)
                ->filter(fn (PaymentCreditAllocation $a) => $allVerifiedIds === []
                    ? ($filters['channel'] === null && $filters['payment_account_id'] === null)
                    : in_array($a->payment_id, $allVerifiedIds, true))
                ->sortBy('allocated_at')
                ->values();

            $si = $so->salesInvoice;
            $netDue = $si !== null ? BcMath::format((string) $si->net_invoice_due_php, 2) : '0.00';

            $totalVerified = '0.00';
            foreach ($verifiedPayments as $vp) {
                $amt = BcMath::format((string) $vp->amount_php, 2);
                $totalVerified = BcMath::add($totalVerified, $amt);

                $ch = (string) $vp->channel;
                if (! isset($channelAgg[$ch])) {
                    $channelAgg[$ch] = ['channel' => $ch, 'receipt_count' => 0, 'collected_php' => '0.00'];
                }
                $channelAgg[$ch]['receipt_count']++;
                $channelAgg[$ch]['collected_php'] = BcMath::format(BcMath::add($channelAgg[$ch]['collected_php'], $amt), 2);

                $accId = (string) $vp->payment_account_id;
                if (! isset($accountAgg[$accId])) {
                    $accountAgg[$accId] = [
                        'payment_account_id' => $accId,
                        'channel' => $ch,
                        'receipt_count' => 0,
                        'collected_php' => '0.00',
                    ];
                }
                $accountAgg[$accId]['receipt_count']++;
                $accountAgg[$accId]['collected_php'] = BcMath::format(BcMath::add($accountAgg[$accId]['collected_php'], $amt), 2);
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
                'posted_customer_releases' => [],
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
}
