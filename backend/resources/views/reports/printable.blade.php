<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ ucfirst($metadata['report_kind']) }} report</title>
    <style>
        body { font: 12pt system-ui, sans-serif; margin: 2rem; color: #111; }
        h2 { margin-top: 2rem; border-bottom: 1px solid #ddd; padding-bottom: .25rem; }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: .2rem 1rem; break-inside: avoid; margin-bottom: 1rem; }
        dt { font-weight: 600; }
        dd { margin: 0; overflow-wrap: anywhere; }
    </style>
</head>
<body>
<h1>{{ ucfirst($metadata['report_kind']) }} report</h1>
<p>Chapter: {{ $metadata['chapter_name'] }} ({{ $metadata['chapter_id'] }})</p>
<p>Period: {{ $metadata['filters']['date_from'] }} to {{ $metadata['filters']['date_to'] }} ({{ $businessTimezone }}) · {{ $metadata['currency_label'] }}</p>
<p>
    Filters: status={{ $metadata['filters']['status'] ?? 'all' }}
    @if (! empty($metadata['filters']['item_id']))
        · item_id={{ $metadata['filters']['item_id'] }}
    @endif
    @if (! empty($metadata['filters']['variant_id']))
        · variant_id={{ $metadata['filters']['variant_id'] }}
    @endif
    @if (! empty($metadata['filters']['location_id']))
        · location_id={{ $metadata['filters']['location_id'] }}
    @endif
</p>
<p>Generated at {{ $metadata['generated_at'] }} (server time, UTC)</p>

@if ($stockUnits !== [])
    <h2>Stock units</h2>
    <dl>
        @foreach ($stockUnits as $stockUnit)
            <dt>{{ $stockUnit['variant_id'] }}</dt><dd>{{ $stockUnit['unit'] }}</dd>
        @endforeach
    </dl>
@endif

<h2>Totals</h2>
<dl>
    @foreach ($totals as $field => $value)
        <dt>{{ ucfirst(str_replace('_', ' ', $field)) }}</dt><dd>{{ $value }}</dd>
    @endforeach
</dl>

@foreach ($sections as $section => $rows)
    <h2>{{ ucfirst(str_replace('_', ' ', $section)) }}</h2>
    @forelse ($rows as $row)
        <dl>
            @foreach ($row as $field => $value)
                <dt>{{ ucfirst(str_replace('_', ' ', (string) $field)) }}</dt>
                <dd>{{ is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value }}</dd>
            @endforeach
        </dl>
    @empty
        <p>No matching records.</p>
    @endforelse
@endforeach
</body>
</html>
