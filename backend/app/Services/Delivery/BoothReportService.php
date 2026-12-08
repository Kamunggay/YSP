<?php

declare(strict_types=1);

namespace App\Services\Delivery;

use App\Exceptions\ContractException;
use App\Http\Requests\OpeningDraftInput;
use App\Http\Requests\RepfInput;
use App\Http\Requests\Stage3FinanceInput;
use App\Models\Booth;
use App\Models\CatalogueVariant;
use App\Services\Authority\ChapterAuthority;
use App\Services\Sales\BoothReconciliationReadService;
use App\Services\Shared\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class BoothReportService
{
    public function __construct(
        private readonly BoothReconciliationReadService $reconciliationRead,
    ) {}

    /** @return array<string, mixed> */
    public function build(Request $request, string $chapterId): array
    {
        $authority = $request->attributes->get(ChapterAuthority::class);
        $selectors = RepfInput::selectors($request, ['date_from', 'date_to', 'booth_id']);

        $dateFrom = $selectors['date_from'] ?? '';
        $dateTo = $selectors['date_to'] ?? '';
        $from = Stage3FinanceInput::parseManilaDate($dateFrom);
        $to = Stage3FinanceInput::parseManilaDate($dateTo);
        if (! $from || ! $to || $from->gt($to) || $from->diffInDays($to) + 1 > 366) {
            throw new ContractException(400, 'invalid_selector', 'Supply valid date_from and date_to within a 366-day Asia/Manila range.');
        }

        $boothFilter = null;
        if (isset($selectors['booth_id'])) {
            try {
                $boothFilter = OpeningDraftInput::requireUuid($selectors['booth_id'], 'booth identifier');
            } catch (ContractException) {
                throw new ContractException(400, 'invalid_selector', 'Invalid booth_id selector.');
            }
        }

        $fromUtc = $from->startOfDay()->utc();
        $untilUtc = $to->addDay()->startOfDay()->utc();

        return DB::transaction(function () use ($authority, $chapterId, $dateFrom, $dateTo, $boothFilter, $fromUtc, $untilUtc): array {
            if ($boothFilter !== null) {
                $booth = Booth::where('chapter_id', $chapterId)->whereKey($boothFilter)->sharedLock()->first();
                if (! $booth || ! $authority->canReadBooth($booth, 'reports.booths.read')) {
                    throw new ContractException(404, 'resource_not_found', 'Booth not found.');
                }
                $booths = collect([$booth]);
            } else {
                $booths = Booth::where('chapter_id', $chapterId)->orderBy('created_at')->orderBy('id')->sharedLock()->get()
                    ->filter(fn (Booth $b): bool => $authority->canReadBooth($b, 'reports.booths.read'))
                    ->values();
            }

            $cohort = $this->cohort($chapterId, $fromUtc, $untilUtc)
                ->whereIn('booths.id', $booths->pluck('id'))
                ->sharedLock()->pluck('booths.id')->flip();
            $rows = [];
            $variantIds = [];
            foreach ($booths as $booth) {
                if (! $cohort->has($booth->id)) {
                    continue;
                }
                $row = $this->reconciliationRead->projectBooth($booth, $fromUtc, $untilUtc, lock: true);
                $rows[] = $row;
                foreach (['checkouts', 'sales', 'verified_returns'] as $group) {
                    foreach ($row[$group] ?? [] as $doc) {
                        foreach ($doc['lines'] ?? [] as $line) {
                            if (! empty($line['variant_id'])) {
                                $variantIds[(string) $line['variant_id']] = true;
                            }
                        }
                    }
                }
            }

            $stockUnits = [];
            if ($variantIds !== []) {
                $variants = CatalogueVariant::where('chapter_id', $chapterId)
                    ->whereIn('id', array_keys($variantIds))
                    ->with('unit')
                    ->orderBy('id')
                    ->get();
                foreach ($variants as $v) {
                    $stockUnits[] = [
                        'variant_id' => $v->id,
                        'unit' => (string) ($v->unit?->code ?? $v->unit?->name ?? 'unit'),
                    ];
                }
            }

            return [
                'chapter_id' => $chapterId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'generated_at' => BoothSupport::formatUtc(CarbonImmutable::now('UTC')),
                'currency' => 'PHP',
                'business_timezone' => 'Asia/Manila',
                'booths' => $rows,
                'stock_units' => $stockUnits,
            ];
        });
    }

    private function cohort(string $chapterId, CarbonImmutable $from, CarbonImmutable $until): Builder
    {
        $inPeriod = static fn (Builder $query, string $column): Builder => $query
            ->where($column, '>=', $from)->where($column, '<', $until);

        return DB::table('booths')->where('booths.chapter_id', $chapterId)
            ->where(function (Builder $query) use ($from, $until, $inPeriod): void {
                $query->whereExists(fn (Builder $event) => $event->selectRaw('1')->from('chapter_events')
                    ->whereColumn('chapter_events.id', 'booths.event_id')
                    ->whereColumn('chapter_events.chapter_id', 'booths.chapter_id')
                    ->where('starts_at', '<', $until)
                    ->where('ends_at', '>', $from)->sharedLock());

                foreach ([
                    'booth_checkouts' => ['posted_at'],
                    'booth_sales' => ['original_sold_at', 'entered_at'],
                    'booth_manual_or_books' => ['allocated_at', 'updated_at'],
                    'booth_manual_or_slips' => ['recorded_at'],
                    'booth_counts' => ['counted_at', 'created_at'],
                    'booth_returns' => ['posted_at'],
                    'booth_float_movements' => ['transferred_at', 'created_at'],
                    'booth_remittances' => ['verified_at', 'created_at'],
                    'adjs' => ['created_at', 'updated_at', 'posted_at'],
                ] as $table => $clocks) {
                    $query->orWhereExists(fn (Builder $activity) => $activity->selectRaw('1')->from($table)
                        ->whereColumn("$table.booth_id", 'booths.id')
                        ->whereColumn("$table.chapter_id", 'booths.chapter_id')
                        ->where(function (Builder $window) use ($clocks, $inPeriod): void {
                            foreach ($clocks as $clock) {
                                $window->orWhere(fn (Builder $time) => $inPeriod($time, $clock));
                            }
                        })->sharedLock());
                }

                $query->orWhereExists(fn (Builder $history) => $inPeriod($history->selectRaw('1')->from('adj_histories')
                    ->join('adjs', 'adjs.id', '=', 'adj_histories.adj_id')
                    ->whereColumn('adjs.booth_id', 'booths.id')
                    ->whereColumn('adjs.chapter_id', 'booths.chapter_id')->sharedLock(), 'adj_histories.occurred_at'));
            });
    }

    public function print(Request $request, string $chapterId): Response
    {
        $report = $this->build($request, $chapterId);
        $title = "Booths Reconciliation Report ({$report['date_from']} to {$report['date_to']})";

        $stockUnits = array_column($report['stock_units'], 'unit', 'variant_id');
        $sections = [];
        $sections[] = '<h1>'.e($title).'</h1>';
        $sections[] = '<p>Chapter: '.e($report['chapter_id']).' | Timezone: '.e($report['business_timezone']).' | Currency: '.e($report['currency']).' | Generated: '.e((string) $report['generated_at']).'</p>';

        foreach ($report['booths'] as $row) {
            $recon = $row['cash_reconciliation'];
            $sections[] = '<section>';
            $sections[] = '<h2>Booth '.e((string) $row['booth_id']).' ('.e((string) $row['status']).')</h2>';
            $sections[] = '<table><tbody>';
            $sections[] = '<tr><th>Live Sales (PHP)</th><td>'.e((string) $row['sales_totals']['live_sales_php']).'</td></tr>';
            $sections[] = '<tr><th>Manual Sales (PHP)</th><td>'.e((string) $row['sales_totals']['manual_sales_php']).'</td></tr>';
            $sections[] = '<tr><th>Gross Sales (PHP)</th><td>'.e((string) $row['sales_totals']['gross_sales_php']).'</td></tr>';
            $sections[] = '<tr><th>Float Issued (Zero Revenue)</th><td>'.e((string) ($recon['float_issued_php'] ?? '0.00')).'</td></tr>';
            $sections[] = '<tr><th>Float Still Due (PHP)</th><td>'.e((string) ($recon['float_still_due_php'] ?? '0.00')).'</td></tr>';
            $sections[] = '<tr><th>Executed Booth Cash Refunds (PHP)</th><td>'.e((string) ($recon['executed_booth_cash_refunds_php'] ?? '0.00')).'</td></tr>';
            $sections[] = '<tr><th>Sales Cash Still Due (PHP)</th><td>'.e((string) ($recon['sales_cash_still_due_php'] ?? '0.00')).'</td></tr>';
            $sections[] = '<tr><th>GCash Expected / Verified (PHP)</th><td>'.e((string) ($recon['gcash_expected_total_php'] ?? '0.00')).' / '.e((string) ($recon['gcash_verified_total_php'] ?? '0.00')).'</td></tr>';
            $sections[] = '<tr><th>Closure Ready</th><td>'.($row['closure_ready'] ? 'yes' : 'no').'</td></tr>';
            $sections[] = '</tbody></table>';

            if ($row['checkouts'] !== []) {
                $sections[] = '<h3>Posted Stock Checkouts</h3><table><thead><tr><th>Posted At</th><th>Variant</th><th>Quantity</th></tr></thead><tbody>';
                foreach ($row['checkouts'] as $checkout) {
                    foreach ($checkout['lines'] as $line) {
                        $unit = $stockUnits[$line['variant_id']] ?? '';
                        $quantity = trim($line['actual_quantity'].' '.$unit);
                        $sections[] = '<tr><td>'.e($checkout['posted_at']).'</td><td>'.e($line['variant_id']).'</td><td>'.e($quantity).'</td></tr>';
                    }
                }
                $sections[] = '</tbody></table>';
            }

            if (! empty($row['sales'])) {
                $sections[] = '<table><thead><tr><th>Receipt</th><th>Mode</th><th>Original Sold At</th><th>Entered At</th><th>Total (PHP)</th></tr></thead><tbody>';
                foreach ($row['sales'] as $sale) {
                    $sections[] = '<tr><td>'.e((string) $sale['receipt_reference']).'</td><td>'.e((string) $sale['entry_mode']).'</td><td>'.e((string) $sale['original_sold_at']).'</td><td>'.e((string) $sale['entered_at']).'</td><td>'.e(BcMath::format((string) $sale['total_php'], 2)).'</td></tr>';
                }
                $sections[] = '</tbody></table>';
            }

            if (! empty($row['closure_blockers'])) {
                $sections[] = '<ul>';
                foreach ($row['closure_blockers'] as $blocker) {
                    $sections[] = '<li>'.e((string) $blocker['code']).' ('.e((string) $blocker['resource_id']).'): '.e((string) $blocker['message']).'</li>';
                }
                $sections[] = '</ul>';
            }
            $sections[] = '</section>';
        }

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>'.e($title).'</title></head><body>'.implode('', $sections).'</body></html>';

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => BoothSupport::PRINT_CSP,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
