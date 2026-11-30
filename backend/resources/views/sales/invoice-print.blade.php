<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Sales Invoice {{ $si['si_reference'] }}</title>
</head>
<body>
    <h1>{{ $si['si_reference'] }}</h1>
    <p>Chapter: {{ $chapter }} | Sales Order: {{ $si['so_reference'] }} | Status: {{ $si['status'] }} | Version {{ $si['version'] }} (material {{ $si['material_version'] }})</p>
    <p>Notice: This Sales Invoice is a billing summary only. It is not proof of payment and does not authorize release.</p>
    <p>Buyer: {{ $si['buyer_snapshot']['display_name'] ?? 'Unknown Buyer' }}</p>
    @if (!empty($si['buyer_snapshot']['organization_name']))
        <p>Organization: {{ $si['buyer_snapshot']['organization_name'] }}</p>
    @endif
    <p>Issued by {{ $si['issued_by']['display_name'] }} at {{ $si['issued_at'] }}</p>
    <p>Original Total (PHP): {{ $si['original_invoice_total_php'] }} | Adjustments Total (PHP): {{ $si['adjustments_total_php'] }} | Net Due (PHP): {{ $si['net_invoice_due_php'] }}</p>

    <h2>Lines (Available vs. Backordered Quantities Separated)</h2>
    @foreach ($si['lines'] as $line)
        <section>
            <p>Line {{ $line['line_number'] }} · Variant {{ $line['variant_id'] }} · Ordered {{ $line['ordered_quantity'] }} (Reserved Available: {{ $line['available_quantity'] }} | Backordered: {{ $line['backordered_quantity'] }})</p>
            <p>Approved Price PHP {{ $line['approved_unit_price_php'] }} · Discount {{ $line['discount_percent'] }}% · Effective PHP {{ $line['effective_unit_price_php'] }} · Line Net PHP {{ $line['line_net_php'] }}</p>
        </section>
    @endforeach

    @if (!empty($si['adjustments']))
        <h2>Immutable Linked Adjustments</h2>
        @foreach ($si['adjustments'] as $adj)
            <section>
                <p>Adjustment #{{ $adj['adjustment_number'] }} ({{ $adj['kind'] }}) · Amount PHP {{ $adj['adjustment_amount_php'] }} · Recorded by {{ $adj['recorded_by']['display_name'] }} at {{ $adj['recorded_at'] }}</p>
                <p>Reason: {{ $adj['reason'] }}</p>
            </section>
        @endforeach
    @endif
</body>
</html>
