<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $payment['or_reference'] ?? 'Payment Submission' }}</title>
</head>
<body>
    <h1>{{ $payment['or_reference'] ?? 'PENDING VERIFICATION' }}</h1>
    <p>Chapter: {{ $chapter }} | Sales Order: {{ $payment['so_reference'] }} | Status: {{ $payment['status'] }} | Version {{ $payment['version'] }} (material {{ $payment['material_version'] }})</p>
    <p>Buyer: {{ $payment['buyer_snapshot']['display_name'] ?? 'Unknown Buyer' }}</p>
    <p>Channel: {{ $payment['channel'] }} | Account: {{ $payment['payment_account_snapshot']['account_code'] }} ({{ $payment['payment_account_snapshot']['label'] }})</p>
    <p>Amount (PHP): {{ $payment['amount_php'] }} | Allocated: {{ $payment['allocated_total_php'] }} | Unallocated: {{ $payment['unallocated_credit_php'] }}</p>
    <p>Submitted by {{ $payment['submitted_by']['display_name'] }} at {{ $payment['submitted_at'] }}</p>
    @if ($payment['verified_by'])
        <p>Verified by {{ $payment['verified_by']['display_name'] }} at {{ $payment['verified_at'] }} | Actual Received: {{ $payment['actual_received_at'] }} | Independent Reconciliation Required: {{ $payment['independent_reconciliation_required'] ? 'Yes' : 'No' }}</p>
    @endif
    @if ($payment['rejected_by'])
        <p>Rejected by {{ $payment['rejected_by']['display_name'] }} at {{ $payment['rejected_at'] }} · {{ $payment['rejection_reason'] }}</p>
    @endif

    @if (!empty($payment['allocations']))
        <h2>Line-Isolated Credit Allocations (PAY-06)</h2>
        @foreach ($payment['allocations'] as $alloc)
            <p>Line {{ $alloc['so_line_id'] }} · Purpose {{ $alloc['purpose'] }} · Amount PHP {{ $alloc['amount_php'] }} · Consumed PHP {{ $alloc['consumed_release_coverage_php'] }} · Unconsumed PHP {{ $alloc['unconsumed_release_coverage_php'] }}</p>
        @endforeach
    @endif
</body>
</html>
