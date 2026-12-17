@php($m = fn ($v) => \App\Services\Rent\RentContract::money($v))
@php($d = fn ($date) => $date ? $date->format('d/m/Y') : '—')
<!DOCTYPE html>
<html lang="sw">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 32px 36px; }
        body  { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #333; line-height: 1.4; }
        .logo { max-height: 50px; max-width: 160px; margin-bottom: 6px; }
        .brand { font-size: 15px; font-weight: bold; color: #1F3A5F; }
        .brand-meta { color: #666; font-size: 9.5px; }
        h1 { font-size: 15px; color: #2E75B6; margin: 16px 0 2px; text-align: center; }
        h1 .en { display: block; font-size: 11px; color: #666; font-weight: normal; }
        .ref { text-align: center; color: #666; margin-bottom: 12px; }
        h2 { font-size: 11.5px; color: #1F3A5F; border-bottom: 1px solid #2E75B6; margin: 14px 0 4px; padding-bottom: 2px; }
        h2 .en { color: #888; font-weight: normal; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 3px 4px; vertical-align: top; border-bottom: 1px solid #eee; }
        td.label { color: #666; width: 38%; }
        td.label .en { color: #999; }
        .terms { white-space: pre-wrap; margin: 4px 0 8px; }
        .lang { font-weight: bold; color: #555; margin-top: 6px; }
        .none { color: #888; font-style: italic; }
        .sign td { border: none; padding: 14px 6px 2px; width: 50%; }
        .line { border-bottom: 1px solid #555; height: 20px; margin-bottom: 2px; }
        .small { font-size: 9px; color: #777; }
        .footer { margin-top: 18px; font-size: 8.5px; color: #999; text-align: center; }
    </style>
</head>
<body>
    @if (!empty($brandLogo))
        <img class="logo" src="{{ $brandLogo }}" alt="">
    @endif
    <div class="brand">{{ $brandName }}</div>
    <div class="brand-meta">
        {{ collect([$business->address, $business->contact_phone, $business->tin ? 'TIN '.$business->tin : null])->filter()->implode(' · ') }}
    </div>

    <h1>
        {{ $rto ? 'MKATABA WA KODI HADI UMILIKI WA CHOMBO' : 'MKATABA WA KUKODISHA CHOMBO' }}
        <span class="en">{{ $rto ? 'Vehicle rent-to-own agreement' : 'Vehicle rental agreement' }}</span>
    </h1>
    <div class="ref">Na. / No. {{ $a->id }} &nbsp;·&nbsp; Kuanzia / Starting {{ $d($a->starts_on) }}</div>

    <h2>Mmiliki <span class="en">/ Owner</span></h2>
    <table>
        <tr><td class="label">Jina <span class="en">/ Name</span></td><td>{{ $business->name }}</td></tr>
        <tr><td class="label">Mwakilishi <span class="en">/ Represented by</span></td><td>{{ $business->owner_name ?? '—' }}</td></tr>
    </table>

    <h2>Dereva <span class="en">/ Driver</span></h2>
    <table>
        <tr><td class="label">Jina <span class="en">/ Name</span></td><td>{{ $a->driver?->full_name }}</td></tr>
        <tr><td class="label">Simu <span class="en">/ Phone</span></td><td>{{ $a->driver?->phone ?? '—' }}</td></tr>
        <tr><td class="label">Kitambulisho <span class="en">/ National ID</span></td><td>{{ $a->driver?->national_id ?? '—' }}</td></tr>
        <tr><td class="label">Leseni <span class="en">/ Licence</span></td><td>{{ collect([$a->driver?->licence_number, $a->driver?->licence_class, $a->driver?->licence_expiry ? 'hadi / until '.$d($a->driver->licence_expiry) : null])->filter()->implode(' · ') ?: '—' }}</td></tr>
        <tr><td class="label">Anwani <span class="en">/ Address</span></td><td>{{ $a->driver?->address ?? '—' }}</td></tr>
    </table>

    <h2>Mdhamini <span class="en">/ Guarantor</span></h2>
    @forelse ($a->driver?->guarantors ?? [] as $g)
        <table>
            <tr><td class="label">Jina <span class="en">/ Name</span></td><td>{{ $g->full_name }}</td></tr>
            <tr><td class="label">Simu <span class="en">/ Phone</span></td><td>{{ $g->phone ?? '—' }}</td></tr>
            <tr><td class="label">Uhusiano <span class="en">/ Relationship</span></td><td>{{ $g->relationship ?? '—' }}</td></tr>
            <tr><td class="label">Kitambulisho <span class="en">/ National ID</span></td><td>{{ $g->national_id ?? '—' }}</td></tr>
            <tr><td class="label">Anwani <span class="en">/ Address</span></td><td>{{ $g->address ?? '—' }}</td></tr>
        </table>
    @empty
        <p class="none">Hakuna mdhamini aliyesajiliwa. / No guarantor is registered.</p>
    @endforelse

    <h2>Chombo <span class="en">/ Vehicle</span></h2>
    <table>
        <tr><td class="label">Namba ya usajili <span class="en">/ Plate</span></td><td>{{ $a->vehicle?->plate_number }}</td></tr>
        <tr><td class="label">Aina <span class="en">/ Type</span></td><td>{{ collect([$a->vehicle?->type?->name, $a->vehicle?->make, $a->vehicle?->model, $a->vehicle?->year])->filter()->implode(' · ') ?: '—' }}</td></tr>
        <tr><td class="label">Rangi <span class="en">/ Colour</span></td><td>{{ $a->vehicle?->colour ?? '—' }}</td></tr>
        <tr><td class="label">Namba ya chasisi <span class="en">/ Chassis</span></td><td>{{ $a->vehicle?->chassis_number ?? '—' }}</td></tr>
        <tr><td class="label">Namba ya injini <span class="en">/ Engine</span></td><td>{{ $a->vehicle?->engine_number ?? '—' }}</td></tr>
    </table>

    <h2>Malipo <span class="en">/ Payments</span></h2>
    <table>
        <tr><td class="label">Aina ya mkataba <span class="en">/ Agreement type</span></td><td>{{ $rto ? 'Kodi hadi umiliki / Rent-to-own' : 'Kodi / Rent' }}</td></tr>
        <tr><td class="label">Kuanzia <span class="en">/ Start</span></td><td>{{ $d($a->starts_on) }}</td></tr>
        <tr><td class="label">Hadi <span class="en">/ End</span></td><td>{{ $a->ends_on ? $d($a->ends_on) : 'Haijawekwa / Open' }}</td></tr>
        @if ($term)
            <tr><td class="label">{{ $rto ? 'Awamu' : 'Kodi' }} <span class="en">/ {{ $rto ? 'Instalment' : 'Rent' }}</span></td><td>{{ $m($term->amount) }} — {{ $frequency[0] }} / {{ $frequency[1] }}</td></tr>
            @if ($due)
                <tr><td class="label">Siku ya kulipa <span class="en">/ Due day</span></td><td>{{ $due[0] }} / {{ $due[1] }}</td></tr>
            @endif
            <tr><td class="label">Siku za neema <span class="en">/ Grace days</span></td><td>{{ $term->grace_days }}</td></tr>
        @endif
        <tr><td class="label">Amana <span class="en">/ Security deposit</span></td><td>{{ $m($a->deposit_amount) }}</td></tr>
        @if ($rto)
            <tr><td class="label">Jumla ya mkataba <span class="en">/ Contract total</span></td><td>{{ $m($a->contract_total) }}</td></tr>
            <tr><td class="label">Malipo ya awali <span class="en">/ Purchase deposit</span></td><td>{{ $m($a->purchase_deposit ?? 0) }}</td></tr>
            <tr><td class="label">Jumla ya awamu <span class="en">/ Total of instalments</span></td><td>{{ $m($instalments) }}</td></tr>
            @if ($a->cash_value !== null)
                <tr><td class="label">Thamani ya chombo <span class="en">/ Cash value of the vehicle</span></td><td>{{ $m($a->cash_value) }}</td></tr>
            @endif
        @endif
    </table>

    <h2>Masharti <span class="en">/ Terms</span></h2>
    @if ($termsSw || $termsEn)
        @if ($termsSw)
            <div class="lang">Kiswahili</div>
            <div class="terms">{{ $termsSw }}</div>
        @endif
        @if ($termsEn)
            <div class="lang">English</div>
            <div class="terms">{{ $termsEn }}</div>
        @endif
    @else
        <p class="none">Hakuna masharti ya ziada yaliyoandikwa na mmiliki. / No additional terms have been written by the owner.</p>
    @endif

    <h2>Sahihi <span class="en">/ Signatures</span></h2>
    <table class="sign">
        <tr>
            <td><div class="line"></div>Mmiliki / Owner<br><span class="small">Jina / Name · Tarehe / Date</span></td>
            <td><div class="line"></div>Dereva / Driver: {{ $a->driver?->full_name }}<br><span class="small">Tarehe / Date</span></td>
        </tr>
        <tr>
            <td><div class="line"></div>Mdhamini / Guarantor<br><span class="small">Jina / Name · Tarehe / Date</span></td>
            <td></td>
        </tr>
    </table>
    <div class="lang" style="margin-top:10px">Mashahidi / Witnesses</div>
    <table class="sign">
        <tr>
            <td><div class="line"></div>Shahidi 1 / Witness 1<br><span class="small">Jina / Name · Tarehe / Date</span></td>
            <td><div class="line"></div>Shahidi 2 / Witness 2<br><span class="small">Jina / Name · Tarehe / Date</span></td>
        </tr>
    </table>

    <div class="footer">Imechapishwa / Printed {{ $printedAt }} · Biashara Kidigit</div>
</body>
</html>
