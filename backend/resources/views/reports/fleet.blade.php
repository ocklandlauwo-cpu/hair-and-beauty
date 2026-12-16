<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 24px 28px; }
        body  { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #333; }
        .logo { max-height: 40px; max-width: 160px; margin-bottom: 4px; }
        .brand { font-size: 13px; font-weight: bold; color: #1F3A5F; }
        h1    { color: #2E75B6; font-size: 14px; margin: 8px 0 2px; }
        .meta { color: #666; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; }
        th    { background: #2E75B6; color: #fff; padding: 5px 6px; text-align: left; }
        td    { padding: 4px 6px; border-bottom: 1px solid #e0e0e0; }
        tr:nth-child(even) td { background: #f9f9f9; }
        .num  { text-align: right; white-space: nowrap; }
        .total td { font-weight: bold; background: #eef4fb; border-top: 2px solid #2E75B6; }
        .footer { margin-top: 14px; font-size: 8px; color: #999; text-align: center; }
    </style>
</head>
<body>
    @if (!empty($brandLogo))
        <img class="logo" src="{{ $brandLogo }}" alt="">
    @endif
    <div class="brand">{{ $brandName }}</div>
    <h1>{{ $report['title'] }}</h1>
    <div class="meta">
        Period: {{ \Carbon\Carbon::parse($report['period']['from'])->format('d/m/Y') }} – {{ \Carbon\Carbon::parse($report['period']['to'])->format('d/m/Y') }}
        @if (!empty($report['subtitle'])) &nbsp;|&nbsp; {{ $report['subtitle'] }} @endif
    </div>

    <table>
        <thead>
            <tr>
                @foreach ($report['columns'] as $c)
                    <th class="{{ in_array($c['type'], ['money', 'int']) ? 'num' : '' }}">{{ $c['label'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($report['rows'] as $row)
                <tr>
                    @foreach ($report['columns'] as $c)
                        @php $v = $row[$c['key']] ?? null; @endphp
                        @if ($c['type'] === 'money')
                            <td class="num">{{ $v === null ? '' : number_format((float) $v, 0, '.', ',') }}</td>
                        @elseif ($c['type'] === 'int')
                            <td class="num">{{ $v }}</td>
                        @elseif ($c['type'] === 'date')
                            <td>{{ $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : '' }}</td>
                        @else
                            <td>{{ $v }}</td>
                        @endif
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($report['columns']) }}">Nothing to show for this period.</td></tr>
            @endforelse
            @if (!empty($report['totals']))
                <tr class="total">
                    @foreach ($report['columns'] as $i => $c)
                        @php $t = $report['totals'][$c['key']] ?? null; @endphp
                        <td class="{{ $c['type'] === 'money' ? 'num' : '' }}">{{ $i === 0 ? 'Total' : ($t === null ? '' : number_format((float) $t, 0, '.', ',')) }}</td>
                    @endforeach
                </tr>
            @endif
        </tbody>
    </table>

    <div class="footer">Printed {{ $printedAt }} · Biashara Kidigit</div>
</body>
</html>
