<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 28px 32px; }
        body  { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #333; }
        .logo { max-height: 50px; max-width: 160px; margin-bottom: 6px; }
        .brand { font-size: 15px; font-weight: bold; color: #1F3A5F; }
        h1    { font-size: 14px; color: #2E75B6; margin: 14px 0 2px; letter-spacing: 1px; }
        .meta { color: #666; margin-bottom: 14px; }
        table { width: 100%; border-collapse: collapse; }
        td    { padding: 6px 4px; border-bottom: 1px solid #e0e0e0; vertical-align: top; }
        td.label { color: #666; width: 40%; }
        .amount td { font-size: 15px; font-weight: bold; background: #eef4fb; border-top: 2px solid #2E75B6; }
        .reversed { margin-top: 16px; padding: 10px; border: 3px solid #C62828; color: #C62828; text-align: center; }
        .reversed .big { font-size: 22px; font-weight: bold; letter-spacing: 3px; }
        .footer { margin-top: 24px; font-size: 9px; color: #999; text-align: center; }
    </style>
</head>
<body>
    @if (!empty($brandLogo))
        <img class="logo" src="{{ $brandLogo }}" alt="">
    @endif
    <div class="brand">{{ $brandName }}</div>

    <h1>RENT RECEIPT</h1>
    <div class="meta">No. {{ $p->receipt_no }} &nbsp;|&nbsp; Date paid: {{ $p->paid_on->format('d/m/Y') }}</div>

    <table>
        <tr><td class="label">Received from</td><td>{{ $p->driver?->full_name }}</td></tr>
        <tr><td class="label">Vehicle</td><td>{{ $p->agreement?->vehicle?->plate_number }}</td></tr>
        <tr><td class="label">Payment method</td><td>{{ $method }}</td></tr>
        @if ($p->reference)
            <tr><td class="label">Reference</td><td>{{ $p->reference }}</td></tr>
        @endif
        <tr class="amount"><td class="label">Amount</td><td>TZS {{ number_format((float) $p->amount, 0, '.', ',') }}</td></tr>
        @if ($p->arrears_after !== null)
            @if ((float) $p->arrears_after > 0)
                <tr><td class="label">Rent still owed after this payment</td><td>TZS {{ number_format((float) $p->arrears_after, 0, '.', ',') }}</td></tr>
            @elseif ((float) $p->credit_after > 0)
                <tr><td class="label">Paid ahead after this payment</td><td>TZS {{ number_format((float) $p->credit_after, 0, '.', ',') }}</td></tr>
            @else
                <tr><td class="label">Rent owed after this payment</td><td>None</td></tr>
            @endif
        @endif
        <tr><td class="label">Recorded by</td><td>{{ $p->recordedBy?->name ?? '—' }}</td></tr>
        <tr><td class="label">Approved by</td><td>{{ $p->approvedBy?->name ?? '—' }} ({{ $p->approved_at?->setTimezone($timezone)->format('d/m/Y H:i') }})</td></tr>
    </table>

    @if ($p->voided_at)
        <div class="reversed">
            <div class="big">REVERSED</div>
            <div>{{ $p->voided_at->setTimezone($timezone)->format('d/m/Y H:i') }}: {{ $p->void_reason }}</div>
            <div>This payment no longer counts.</div>
        </div>
    @endif

    <div class="footer">Printed {{ $printedAt }} · Biashara Kidigit</div>
</body>
</html>
