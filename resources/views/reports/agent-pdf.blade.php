<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $report['title'] }} · {{ $customer->name }}</title>
    <style>
        @page { size: A4; margin: 16mm; }
        body { font: 10pt/1.45 "DejaVu Sans", sans-serif; margin: 0; color: #243141; overflow-wrap: break-word; }
        header { border-top: 4px solid #e85923; padding-top: 14px; font-weight: bold; }
        small, header { color: #536071; }
        h1 { font-size: 22pt; margin: 20px 0 0; }
        h2 { font-size: 12pt; margin: 0; }
        p { margin: 5px 0; }
        table { width: 100%; table-layout: fixed; border-spacing: 5px; margin: 16px 0; }
        td { background: #f5f5f4; padding: 10px; vertical-align: top; font-size: 9pt; }
        td b { display: block; margin-top: 4px; font-size: 13pt; }
        section { padding: 14px 0; border-top: 1px solid #d5dce6; }
        section { page-break-inside: avoid; }
        strong { color: #9a3412; }
    </style>
</head>
<body>
    <header>SiteToSpend &nbsp; / &nbsp; {{ $customer->name }}</header>
    <h1>{{ $report['title'] }}</h1>
    <small>@if ($item->revision){{ $item->periodLabel() }} &nbsp; · &nbsp; Version {{ $item->revision }} &nbsp; · &nbsp; @endif Published {{ $item->finished_at->format('d M Y H:i') }} UTC</small>
    @if ($item->revision && (! $item->is_current || $item->needs_refresh))
        <p><strong>Earlier figures. Check the workspace for corrections before using this copy.</strong></p>
    @endif
    <p>{{ $report['summary'] }}</p>
    @if ($delivery = $report['delivery'] ?? null)
        <section>
            <h2>Event delivery · {{ $delivery['event'] }} → {{ $delivery['destination'] }}</h2>
            <p>{{ $delivery['url'] }}</p>
            <p>Browser check {{ $delivery['browser'] }}. Synthetic requests are blocked.</p>
            <p>{{ $delivery['verified'] ? 'The owner verified a separate GA4 receipt and the retest passed.' : 'Delivery unverified at inspection.' }}</p>
            @if ($delivery['receipt'])
                <p>Retest {{ substr($delivery['retest'], -12) }} · {{ $delivery['verified'] ? 'Verified fix' : 'Still open' }}</p>
            @endif
            @foreach (['receipt' => 'Receipt used for this retest', 'recorded' => 'Receipt recorded later for the next retest'] as $key => $label)
                @if ($proof = $delivery[$key] ?? null)
                    <p>{{ $label }} · {{ $proof['reference'] }} · {{ $proof['tester'] }} · {{ $proof['recorded_at'] }}</p>
                    <small>Inspection {{ substr($proof['inspection'], -12) }} · Issues {{ implode(', ', array_map(fn ($id) => substr($id, -12), $proof['issues'])) }}</small>
                @endif
            @endforeach
        </section>
    @endif
    @if (! empty($report['metrics']))
        <table>
            @foreach (array_chunk($report['metrics'], 3) as $row)
                <tr>
                    @foreach ($row as $metric)
                        <td>{{ $metric['label'] }}<b>{{ $metric['value'] }}</b></td>
                    @endforeach
                </tr>
            @endforeach
        </table>
    @endif
    @foreach ($report['findings'] as $finding)
        <section>
            <h2>{{ $finding['title'] }}</h2>
            <p style="white-space: pre-line">{{ $finding['detail'] }}</p>
            @if ($finding['recommendation'])
                <p><strong>{{ $finding['recommendation'] }}</strong></p>
            @endif
        </section>
    @endforeach
    @if (! empty($report['pages']))
        <h2>Pages checked</h2>
        @foreach ($report['pages'] as $page)
            <section><b>{{ $page['url'] }}</b><p>{{ $page['result'] }}</p></section>
        @endforeach
    @endif
</body>
</html>
