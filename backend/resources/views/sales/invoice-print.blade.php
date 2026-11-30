<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Sales Invoice {{ $invoice['si_reference'] }}</title>
    <style>
        body { font-family: system-ui, sans-serif; color: #111827; margin: 24px; }
        table { width: 100%; border-collapse: collapse; margin-top: 16px; }
        th, td { border: 1px solid #d1d5db; padding: 8px; text-align: left; }
        th { background: #f9fafb; }
        .notice { margin-top: 12px; padding: 8px 12px; background: #fef3c7; border: 1px solid #f59e0b; }
    </style>
</head>
<body>
    <h1>Sales Invoice {{ $invoice['si_reference'] }}</h1>
    <p>Chapter: {{ $chapter }} | SO Reference: {{ $invoice['so_reference'] }} | Status: {{ $invoice['status'] }}</p>
    <p>Buyer: {{ $invoice['buyer_snapshot']['display_name'] ?? '' }}</p>
    <div class="notice">
        Non-authoritative billing statement: is_proof_of_payment=false, authorizes_release=false.
    </div>

    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>Ordered</th>
                <th>Available</th>
                <th>Backordered</th>
                <th>Unit Price (PHP)</th>
                <th>Discount (PHP)</th>
                <th>Net (PHP)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($invoice['lines'] as $line)
                <tr>
                    <td>{{ $line['line_number'] }}</td>
                    <td>{{ $line['ordered_quantity'] }}</td>
                    <td>{{ $line['available_quantity'] }}</td>
                    <td>{{ $line['backordered_quantity'] }}</td>
                    <td>{{ $line['effective_unit_price_php'] }}</td>
                    <td>{{ $line['discount_amount_php'] }}</td>
                    <td>{{ $line['line_net_php'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p>Original Invoice Total: PHP {{ $invoice['original_invoice_total_php'] }}</p>
    <p>Adjustments Total: PHP {{ $invoice['adjustments_total_php'] }}</p>
    <p>Net Invoice Due: PHP {{ $invoice['net_invoice_due_php'] }}</p>
</body>
</html>
