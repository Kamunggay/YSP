<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Sales Order {{ $so['so_reference'] ?? 'DRAFT' }}</title>
</head>
<body>
    <h1>{{ $so['so_reference'] ?? 'DRAFT' }}</h1>
    <p>Chapter: {{ $chapter }} | Order Kind: {{ $so['order_kind'] }} | Version {{ $so['version'] }} (material {{ $so['material_version'] }})</p>
    <p>Buyer: {{ $so['buyer_snapshot']['display_name'] ?? 'Unknown Buyer' }}</p>
    @if (!empty($so['buyer_snapshot']['organization_name']))
        <p>Organization: {{ $so['buyer_snapshot']['organization_name'] }}</p>
    @endif
    <p>Status: {{ $so['status'] }}@if ($so['financial_resolution_status'] !== 'none') ({{ $so['financial_resolution_status'] }})@endif</p>
    @if ($so['pickup_deadline_at'])
        <p>Pickup Deadline (UTC): {{ $so['pickup_deadline_at'] }}</p>
    @endif
    <p>Prepared by {{ $so['prepared_by']['display_name'] }}</p>
    @if ($so['reviewed_by'])
        <p>Reviewed by {{ $so['reviewed_by']['display_name'] }} · {{ $so['review_decision'] }} {{ $so['review_reason'] }}</p>
    @endif
    @if ($so['canceled_by'])
        <p>Canceled by {{ $so['canceled_by']['display_name'] }} · {{ $so['cancellation_reason'] }}</p>
    @endif
    @if ($so['acceptance_summary'])
        <p>Buyer Acceptance: {{ $so['acceptance_summary']['decision'] }} via {{ $so['acceptance_summary']['channel'] }} at {{ $so['acceptance_summary']['accepted_at'] }}</p>
    @endif
    <p>Totals (PHP): Gross {{ $so['gross_total_php'] ?? 'Unpriced' }} | Discount {{ $so['discount_total_php'] ?? '0.00' }} | Net {{ $so['net_total_php'] ?? 'Unpriced' }}</p>

    <h2>Lines</h2>
    @foreach ($so['lines'] as $line)
        <section>
            <p>Line {{ $line['line_number'] }} · Variant {{ $line['variant_id'] }} · Ordered {{ $line['ordered_quantity'] }} · Reserved {{ $line['reserved_quantity'] }} · Shortage {{ $line['shortage_quantity'] }} · Backorder {{ $line['accepted_backorder_quantity'] }} · Fulfilled {{ $line['fulfilled_quantity'] }} · Canceled {{ $line['canceled_quantity'] }} · State: {{ $line['demand_state'] }}</p>
            <p>Unit Price PHP {{ $line['approved_unit_price_php'] ?? 'Unpriced' }} · Discount {{ $line['discount_percent'] }}% · Effective PHP {{ $line['effective_unit_price_php'] ?? 'Unpriced' }} · Line Net PHP {{ $line['line_net_php'] ?? 'Unpriced' }}</p>
        </section>
    @endforeach

    @if (!empty($so['reservations']))
        <h2>Stock Reservations</h2>
        @foreach ($so['reservations'] as $res)
            <p>Reservation {{ $res['reservation_id'] }} · Status {{ $res['status'] }} · Qty {{ $res['quantity'] }} · Consumed {{ $res['consumed_quantity'] }} · Released {{ $res['released_quantity'] }}</p>
        @endforeach
    @endif

    @if (!empty($so['financial_resolution_obligations']))
        <h2>Stage 4 Financial Resolution Deferrals (Read-Only in Stage 3)</h2>
        @foreach ($so['financial_resolution_obligations'] as $obl)
            <p>{{ $obl['kind'] }} · PHP {{ $obl['amount_php'] }} · {{ $obl['status'] }} · {{ $obl['reason'] }}</p>
        @endforeach
    @endif
</body>
</html>
