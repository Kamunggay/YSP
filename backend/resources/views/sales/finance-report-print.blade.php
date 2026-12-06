<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Track 1 Finance Report ({{ $report['date_from'] }} to {{ $report['date_to'] }})</title>
</head>
<body>
    <h1>Track 1 Finance Reconciliation Report</h1>
    <p>Chapter: {{ $chapter }} | Period (Asia/Manila): {{ $report['date_from'] }} to {{ $report['date_to'] }} | Currency: {{ $report['currency'] }}</p>
    <p>Generated at (UTC): {{ $report['generated_at'] }} | Booth Reconciliation Deferred to Stage 4: {{ $report['booth_reconciliation_deferred_to_stage4'] ? 'Yes' : 'No' }}</p>

    <h2>Collections by Channel</h2>
    @forelse ($report['collections_by_channel'] as $row)
        <p>{{ $row['channel'] }}: {{ $row['receipt_count'] }} receipt(s) · PHP {{ $row['collected_php'] }}</p>
    @empty
        <p>No verified receipts matched the selected period and filters.</p>
    @endforelse

    <h2>Collections by Payment Account</h2>
    @foreach ($report['collections_by_payment_account'] as $row)
        <p>Account {{ $row['payment_account_id'] }} ({{ $row['channel'] }}): {{ $row['receipt_count'] }} receipt(s) · PHP {{ $row['collected_php'] }}</p>
    @endforeach

    <h2>Sales Orders</h2>
    @foreach ($report['orders'] as $order)
        <section>
            <h3>SO {{ $order['so_reference'] ?? $order['so_id'] }} ({{ $order['so_status'] }}) · Order Date {{ $order['order_date'] }}</h3>
            @if ($order['sales_invoice'])
                <p>SI {{ $order['sales_invoice']['si_reference'] }} ({{ $order['sales_invoice']['status'] }}) · Original PHP {{ $order['sales_invoice']['original_invoice_total_php'] }} · Adjustments PHP {{ $order['sales_invoice']['adjustments_total_php'] }} · Net Due PHP {{ $order['sales_invoice']['net_invoice_due_php'] }}</p>
            @endif
            <p>Remaining Balance Due (PHP): {{ $order['remaining_balance_due_php'] }}</p>
            @foreach ($order['verified_official_receipts'] as $or)
                <p>OR {{ $or['or_reference'] }} ({{ $or['channel'] }}) · Amount PHP {{ $or['amount_php'] }} · Allocated PHP {{ $or['allocated_amount_php'] }} · Independent Reconciliation: {{ $or['independent_reconciliation_required'] ? 'Required' : 'Not Required' }}</p>
            @endforeach
            @foreach ($order['posted_customer_releases'] as $rel)
                <p>Customer DR {{ $rel['dr_reference'] }} ({{ $rel['status'] }}) · Posted {{ $rel['posted_at'] }} · Coverage Consumed PHP {{ $rel['release_coverage_consumed_php'] }}</p>
            @endforeach
            @foreach ($order['financial_resolution_obligations'] as $obl)
                <p>Pending Stage 4 Obligation ({{ $obl['kind'] }}): PHP {{ $obl['amount_php'] }} · {{ $obl['reason'] }}</p>
            @endforeach
        </section>
    @endforeach

    <h2>Booth Cash &amp; Sales Summary</h2>
    <p>Live Sales: PHP {{ $report['booth_sales_totals']['live_sales_php'] ?? '0.00' }} · Manual Sales: PHP {{ $report['booth_sales_totals']['manual_sales_php'] ?? '0.00' }} · Gross Sales: PHP {{ $report['booth_sales_totals']['gross_sales_php'] ?? '0.00' }}</p>
    <p>Executed Booth Cash Refunds: PHP {{ $report['booth_executed_refunds_php'] ?? '0.00' }} · Verified Cash Remittances: PHP {{ $report['booth_verified_cash_remittances_php'] ?? '0.00' }} · Verified GCash Remittances: PHP {{ $report['booth_verified_gcash_remittances_php'] ?? '0.00' }}</p>

    <h2>Financial Resolutions</h2>
    @forelse ($report['financial_resolutions'] ?? [] as $res)
        <p>{{ $res['id'] }} ({{ $res['resolution_mode'] }} · {{ $res['status'] }}): PHP {{ $res['amount_php'] }}
            @if ($res['refund'])
                · RFND {{ $res['refund']['refund_reference'] ?? '' }}
            @endif
            @if ($res['payment'])
                · OR {{ $res['payment']['official_receipt_reference'] ?? '' }}
            @endif
        </p>
    @empty
        <p>No financial resolutions matched the selected period.</p>
    @endforelse

    <h2>Stage 4 Financial Obligations</h2>
    @forelse ($report['financial_obligations'] ?? [] as $ob)
        <p>{{ $ob['obligation_id'] }} (SO {{ $ob['so_id'] }}): {{ $ob['status'] }} · Blocks SO Closure: {{ $ob['blocks_so_closure'] ? 'Yes' : 'No' }}</p>
    @empty
        <p>No Stage 4 financial obligations recorded.</p>
    @endforelse
</body>
</html>
