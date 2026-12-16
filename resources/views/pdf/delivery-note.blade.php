{{--
    A Delivery note as a PDF (mPDF, App\Support\Deliveries\DeliveryNotePdf),
    with every line (delivered email) or only the lines of the storage statuses
    one warehouse address handles (storage emails).

    It must look like the printed note: x-layouts.print + x-print-summary +
    x-print-lines-table. mPDF reads neither Tailwind nor flex/grid, so the same
    layout is rebuilt here with tables and fixed values taken from the print
    view (html.print-view sizes in resources/css/app.css, the print layout's
    colours). Change the print components and this view together.
    Arabic: right to left; codes and numbers stay left to right.
--}}
@use('App\Support\Format')
@php
    $start = $rtl ? 'right' : 'left';
    $end = $rtl ? 'left' : 'right';

    // Print-view colours (layouts.print) and sizes (html.print-view: small 12px,
    // table 13px, body 14px, lead 16px, h3 18px, h1 24px).
    $accent = '#0074b5';   // --print-head: title, number, lines header
    $navy = '#1f3a6e';     // letterhead and summary icons
    $red = '#c8102e';
    $muted = '#6b7280';
    $line = '#d1d5db';

    // Same split as x-print-summary: customer large; branch, warehouse, date with icons; the rest below.
    $filled = collect($summary)->filter(fn ($row) => filled($row['value'] ?? null));
    $customer = $filled->firstWhere('key', 'customer');
    $order = ['location_on' => 0, 'warehouse' => 1, 'calendar_today' => 2];
    $facts = $filled->filter(fn ($row) => ($row['icon'] ?? null) !== null)
        ->sortBy(fn ($row) => $order[$row['icon']] ?? 9)->values();
    $details = $filled->reject(fn ($row) => ($row['key'] ?? null) === 'customer' || ($row['icon'] ?? null) !== null)->values();

    // The app's icons (resources/icons, fill = currentColor) in the summary's navy.
    $icon = function (string $name) use ($navy): string {
        $svg = (string) @file_get_contents(resource_path('icons/'.$name.'.svg'));

        return $svg === '' ? '' : 'data:image/svg+xml;base64,'.base64_encode(str_replace('<svg ', '<svg fill="'.$navy.'" ', $svg));
    };

    $expiries = collect($lines)->contains(fn ($row) => filled($row['expiry'] ?? null));
    $total = array_sum(array_column($lines, 'base_qty'));
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: {{ \App\Support\Pdf\PdfMaker::FONT }}; font-size: 10.5pt; color: #000; background: #fff; }
        table { border-collapse: collapse; }
        .letterhead td { vertical-align: middle; }
        .location { color: {{ $navy }}; font-size: 12pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.3pt; }
        .muted { color: {{ $muted }}; }
        .rule { height: 3pt; background: {{ $red }}; margin-top: 6pt; }
        .tagline { color: {{ $navy }}; margin-top: 3pt; }
        h1 { color: {{ $accent }}; font-size: 18pt; font-weight: bold; margin: 15pt 0 0 0; }
        .summary { width: 100%; border: 0.75pt solid {{ $line }}; margin-top: 15pt; }
        .summary td { vertical-align: top; }
        .customer { font-size: 13.5pt; font-weight: bold; }
        .reference { color: {{ $accent }}; margin-top: 3pt; }
        .fact { font-weight: bold; padding: 3pt 0; }
        .details td { padding: 1.5pt 0; }
        .details .label { font-size: 9pt; font-weight: bold; }
        table.lines { width: 100%; border: 1.5pt solid #000; font-size: 9.75pt; margin-top: 15pt; }
        table.lines th { background: {{ $accent }}; color: #fff; font-weight: bold; text-decoration: underline; text-align: center; border: 0.75pt solid #000; padding: 4.5pt 6pt; }
        table.lines td { border: 0.75pt solid #000; padding: 3pt 6pt; text-align: center; vertical-align: top; }
        table.lines td.item { text-align: {{ $start }}; }
        table.lines td.num { font-weight: bold; }
        table.lines .small { font-size: 9pt; }
        .remark { border: 0.75pt solid #000; height: 60pt; padding: 6pt; margin-top: 15pt; }
        .remark span { font-size: 9pt; font-weight: bold; }
        .signature { width: 33%; font-weight: bold; padding-bottom: 48pt; }
    </style>
</head>
<body>
    {{-- Letterhead: logo at the start; location, website, e-mail, red rule and tagline at the end. --}}
    <table class="letterhead" width="100%">
        <tr>
            <td style="text-align: {{ $start }};">
                <img src="{{ public_path('images/brand/etl-logo-print.png') }}" alt="{{ __('app.logo_alt') }}" style="height: 48pt;">
            </td>
            <td style="width: 50%; text-align: {{ $end }};">
                <div class="location">{{ __('print.letterhead.location') }}</div>
                <div class="muted" style="font-size: 9pt;"><span dir="ltr">{{ config('ui.company.website') }}</span></div>
                <div class="muted"><span dir="ltr">{{ config('ui.company.email') }}</span></div>
                <div class="rule"></div>
                <div class="tagline">{{ __('print.letterhead.tagline') }}</div>
            </td>
        </tr>
    </table>

    <h1>{{ $heading }}</h1>

    {{-- Summary card: customer and number at the start, branch / warehouse / date at the end, the rest below. --}}
    <table class="summary">
        <tr>
            <td style="width: 50%; padding: 12pt 7.5pt 6pt 15pt; text-align: {{ $start }};">
                @if ($customer)
                    <div class="customer">{{ $customer['value'] }}</div>
                @endif
                <div class="reference"><span dir="ltr">{{ $document['reference'] }}</span></div>
            </td>
            <td style="width: 50%; padding: 12pt 15pt 6pt 7.5pt; text-align: {{ $start }};">
                <table>
                    @foreach ($facts as $row)
                        <tr>
                            <td style="width: 22pt; padding: 3pt 0; vertical-align: middle;">
                                @if ($src = $icon($row['icon']))
                                    <img src="{{ $src }}" alt="{{ $row['label'] }}" style="width: 15pt; height: 15pt;">
                                @endif
                            </td>
                            <td class="fact" style="vertical-align: middle; text-align: {{ $start }};">{{ $row['value'] }}</td>
                        </tr>
                    @endforeach
                </table>
            </td>
        </tr>
        @if ($details->isNotEmpty())
            <tr>
                <td colspan="2" style="padding: 0 15pt 12pt 15pt;">
                    <table class="details" width="100%" style="border-top: 0.75pt solid {{ $line }};">
                        @foreach ($details->chunk(2) as $pair)
                            <tr>
                                @foreach ($pair->values() as $row)
                                    <td style="width: 50%; padding-top: 6pt; text-align: {{ $start }};">
                                        <span class="label">{{ $row['label'] }}:</span>
                                        @if ($row['ltr'] ?? false)
                                            <span dir="ltr">{{ $row['value'] }}</span>
                                        @else
                                            {{ $row['value'] }}
                                        @endif
                                    </td>
                                @endforeach
                                @if ($pair->count() === 1)
                                    <td style="width: 50%;"></td>
                                @endif
                            </tr>
                        @endforeach
                    </table>
                </td>
            </tr>
        @endif
    </table>

    {{-- Lines: SKU | Description | Unit of measure | Expiry date | Qty, as x-print-lines-table prints a delivery note. --}}
    <table class="lines">
        <thead>
            <tr>
                <th>{{ __('print.lines.sku') }}</th>
                <th>{{ __('print.lines.item') }}</th>
                <th>{{ __('print.lines.unit') }}</th>
                @if ($expiries)
                    <th>{{ __('print.lines.expiry') }}</th>
                @endif
                <th>{{ __('print.lines.qty') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $row)
                <tr>
                    <td><span dir="ltr">{{ $row['code'] }}</span></td>
                    <td class="item">
                        {{ $row['name'] }}
                        @if (filled($row['storage'] ?? null))
                            <div class="small">{{ $row['storage'] }}</div>
                        @endif
                        @foreach ($row['details'] ?? [] as $detail)
                            <div class="small">{{ $detail }}</div>
                        @endforeach
                    </td>
                    <td>{{ Format::unit($row['unit']) }}</td>
                    @if ($expiries)
                        <td>{{ $row['expiry'] ? Format::date(\Illuminate\Support\Carbon::parse($row['expiry'])) : '' }}</td>
                    @endif
                    <td class="num">{{ Format::qty($row['qty']) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="{{ 3 + ($expiries ? 1 : 0) }}" style="font-weight: bold; text-align: {{ $end }};">{{ __('transactions.details.summary_total') }}</td>
                <td class="num">{{ Format::itemsTotal(count($lines), $total, array_column($lines, 'base_unit')) }}</td>
            </tr>
        </tfoot>
    </table>

    {{-- Empty box under the lines for a handwritten remark. --}}
    <div class="remark"><span>{{ __('print.remark') }}: </span></div>

    <table width="100%" style="margin-top: 18pt;">
        <tr>
            <td></td>
            <td class="signature" style="text-align: {{ $start }};">{{ __('print.signature') }}: </td>
        </tr>
    </table>
</body>
</html>
