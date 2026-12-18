<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <style>
        body  { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #333; }
        h1    { color: #1F3A5F; margin-bottom: 4px; }
        h2    { color: #2E75B6; font-size: 13px; margin: 16px 0 6px; }
        .meta { color: #666; margin-bottom: 20px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        th    { background: #2E75B6; color: #fff; padding: 6px 8px; text-align: left; }
        td    { padding: 5px 8px; border-bottom: 1px solid #e0e0e0; }
        tr:nth-child(even) td { background: #f9f9f9; }
        .total td { font-weight: bold; background: #eef4fb; border-top: 2px solid #2E75B6; }
        .right { text-align: right; }
        .footer { margin-top: 30px; font-size: 10px; color: #999; text-align: center; }
        .logo  { max-height: 60px; max-width: 200px; margin-bottom: 8px; }
    </style>
</head>
<body>
    @if (!empty($brandLogo))
        <img class="logo" src="{{ $brandLogo }}" alt="">
    @endif
    <h1>Weekly Sales Report — {{ $brandName ?? 'Biashara Kidigit' }}</h1>
    <p class="meta">Period: {{ $from }} to {{ $to }} &nbsp;|&nbsp; Generated: {{ $generatedAt }}</p>

    <h2>Sales Summary by Location</h2>
    <table>
        <thead>
            <tr><th>Location</th><th class="right">Sales Count</th><th class="right">Revenue (TZS)</th><th class="right">COGS (TZS)</th><th class="right">Gross Profit (TZS)</th></tr>
        </thead>
        <tbody>
            @foreach ($salesByLocation as $row)
            <tr>
                <td>{{ $row->location_name }}</td>
                <td class="right">{{ number_format($row->sale_count) }}</td>
                <td class="right">{{ number_format($row->revenue, 0, '.', ',') }}</td>
                <td class="right">{{ number_format($row->cogs, 0, '.', ',') }}</td>
                <td class="right">{{ number_format($row->gross_profit, 0, '.', ',') }}</td>
            </tr>
            @endforeach
            <tr class="total">
                <td>TOTAL</td>
                <td class="right">{{ number_format($totals['sale_count']) }}</td>
                <td class="right">{{ number_format($totals['revenue'], 0, '.', ',') }}</td>
                <td class="right">{{ number_format($totals['cogs'], 0, '.', ',') }}</td>
                <td class="right">{{ number_format($totals['gross_profit'], 0, '.', ',') }}</td>
            </tr>
        </tbody>
    </table>

    <h2>Expenses by Location</h2>
    <table>
        <thead>
            <tr><th>Location</th><th>Category</th><th class="right">Amount (TZS)</th></tr>
        </thead>
        <tbody>
            @foreach ($expenses as $row)
            <tr>
                <td>{{ $row->location_name }}</td>
                <td>{{ ucfirst($row->category) }}</td>
                <td class="right">{{ number_format($row->total, 0, '.', ',') }}</td>
            </tr>
            @endforeach
            <tr class="total">
                <td colspan="2">TOTAL EXPENSES</td>
                <td class="right">{{ number_format($totals['expenses'], 0, '.', ',') }}</td>
            </tr>
        </tbody>
    </table>

    <h2>Net Profit Summary</h2>
    <table>
        <tbody>
            <tr><td>Gross Profit</td><td class="right">{{ number_format($totals['gross_profit'], 0, '.', ',') }} TZS</td></tr>
            <tr><td>Total Expenses</td><td class="right">{{ number_format($totals['expenses'], 0, '.', ',') }} TZS</td></tr>
            @if(($totals['wastage'] ?? 0) > 0)
            <tr><td>Wastage (materials)</td><td class="right">{{ number_format($totals['wastage'], 0, '.', ',') }} TZS</td></tr>
            @endif
            <tr class="total"><td>Net Profit</td><td class="right">{{ number_format($totals['net_profit'], 0, '.', ',') }} TZS</td></tr>
        </tbody>
    </table>

    <p class="footer">{{ $brandName ?? 'Biashara Kidigit' }} &mdash; Powered by Biashara Kidigit &mdash; Confidential</p>
</body>
</html>
