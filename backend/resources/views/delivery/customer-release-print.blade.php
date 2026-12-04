<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Customer Delivery Receipt {{ $release['dr_reference'] }}</title>
</head>
<body>
    <h1>{{ $release['dr_reference'] }}</h1>
    <p>Chapter: {{ $chapter }} | Sales Order: {{ $release['so_reference'] }} | Status: {{ $release['status'] }} | Fence: {{ $release['handover_fence'] }} | Version {{ $release['version'] }} (material {{ $release['material_version'] }})</p>
    <p>Buyer: {{ $release['buyer_snapshot']['display_name'] ?? 'Unknown Buyer' }}</p>
    @if (!empty($release['buyer_snapshot']['organization_name']))
        <p>Organization: {{ $release['buyer_snapshot']['organization_name'] }}</p>
    @endif
    <p>Recipient: {{ $release['material']['recipient_name'] }} ({{ $release['material']['recipient_relationship'] }})</p>
    <p>Total Merchandise Value (PHP): {{ $release['total_merchandise_value_php'] }} | Consumed Coverage (PHP): {{ $release['total_consumed_coverage_php'] }}</p>

    <h2>Release Lines</h2>
    @foreach ($release['material']['lines'] as $line)
        <section>
            <p>{{ $line['historical_variant_label'] }} · Qty {{ $line['release_quantity'] }} · Unit PHP {{ $line['effective_unit_price_php'] }} · Batch Line Value PHP {{ $line['batch_line_merchandise_value_php'] }}</p>
        </section>
    @endforeach

    @if (!empty($release['acknowledgment']))
        <p>Acknowledgment Mode: {{ $release['acknowledgment']['capture_mode'] }} | Media Type: {{ $release['acknowledgment']['attachment_media_type'] }} | Acknowledged At: {{ $release['acknowledgment']['acknowledged_at'] }}</p>
    @endif
</body>
</html>
