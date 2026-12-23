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
@use('App\Support\Palette')
@use('App\Support\Pdf\PdfMaker')
@php
    $start = $rtl ? 'right' : 'left';
    $end = $rtl ? 'left' : 'right';

    // Print-view colours (layouts.print) and sizes (html.print-view: small 12px,
    // table 13px, body 14px, lead 16px, h3 18px, h1 24px).
    $accent = Palette::light()['print-head']; // title, number, lines header
    $navy = '#1f3a6e';     // letterhead and summary icons
    $red = '#c8102e';
    $muted = '#6b7280';
    $line = '#d1d5db';     // summary card
    $rule = '#e5e7eb';     // lines table and remark box, as the print view draws them

    // Same split as x-print-summary: customer large, the Order under the number; branch, warehouse, date with icons; the rest below.
    $filled = collect($summary)->filter(fn ($row) => filled($row['value'] ?? null));
    $customer = $filled->firstWhere('key', 'customer');
    $source = $filled->firstWhere('key', 'source');
    $order = ['location_on' => 0, 'warehouse' => 1, 'calendar_today' => 2];
    $facts = $filled->filter(fn ($row) => ($row['icon'] ?? null) !== null)
        ->sortBy(fn ($row) => $order[$row['icon']] ?? 9)->values();
    $details = $filled->reject(fn ($row) => in_array($row['key'] ?? null, ['customer', 'source'], true) || ($row['icon'] ?? null) !== null)->values();

    // The app's icons (resources/icons) in the summary's navy.
    $icon = function (string $name) use ($navy): string {
        $svg = (string) @file_get_contents(resource_path('icons/'.$name.'.svg'));

        return $svg === '' ? '' : 'data:image/svg+xml;base64,'.base64_encode(str_replace('<path ', '<path fill="'.$navy.'" ', $svg));
    };

    $expiries = collect($lines)->contains(fn ($row) => filled($row['expiry'] ?? null));
    $total = array_sum(array_column($lines, 'base_qty'));
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: {{ PdfMaker::printFont() }}; font-size: 10.5pt; line-height: 15pt; color: #000; background: #fff; }
        table { border-collapse: collapse; }
        td { padding: 0; }
        .semibold { font-family: {{ PdfMaker::printFont(semibold: true) }}; }
        .small { font-size: 9pt; line-height: 12pt; }
        .letterhead td { vertical-align: middle; }
        .letterhead .address td { text-align: {{ $end }}; }
        .location { color: {{ $navy }}; font-size: 12pt; line-height: 18pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.3pt; }
        .muted { color: {{ $muted }}; }
        .tagline { color: {{ $navy }}; }
        h1 { color: {{ $accent }}; font-size: 18pt; line-height: 24pt; font-weight: bold; margin: 18pt 0 15pt 0; }
        .summary { border: 0.75pt solid {{ $line }}; padding: 12pt 15pt 7.5pt 15pt; }
        .summary td { vertical-align: top; text-align: {{ $start }}; }
        .customer { font-size: 13.5pt; line-height: 21pt; font-weight: bold; }
        .reference { color: {{ $accent }}; }
        table.lines { width: 100%; border: 1.5pt solid {{ $rule }}; font-size: 9.75pt; line-height: 13.5pt; margin-top: 15pt; }
        table.lines th { background: {{ $accent }}; color: #fff; font-weight: bold; text-decoration: underline; text-align: center; border: 0.75pt solid {{ $rule }}; padding: 4.5pt 6pt; }
        table.lines td { border: 0.75pt solid {{ $rule }}; padding: 3pt 6pt; text-align: center; vertical-align: middle; }
        table.lines td.item { text-align: {{ $start }}; }
        table.lines td.num { font-weight: bold; }
        table.lines tfoot td { height: 42pt; font-weight: bold; }
        .remark { border: 0.75pt solid {{ $rule }}; border-radius: 3pt; height: 46.5pt; padding: 6pt; margin-top: 15pt; }
        .signature { width: 33.33%; font-weight: bold; padding-bottom: 48pt; text-align: {{ $start }}; }
    </style>
</head>
<body>
    {{-- Letterhead: logo at the start; location, website, e-mail, red rule and tagline at the end. --}}
    {{-- mPDF draws no block backgrounds, borders or margins inside a cell: spacing and the rule are table rows. --}}
    <table class="letterhead" width="100%">
        <tr>
            <td style="width: 50%; text-align: {{ $start }};">
                <img src="{{ public_path('images/brand/etl-logo-print.png') }}" alt="{{ __('app.logo_alt') }}" style="height: 48pt;">
            </td>
            <td style="width: 50%;">
                <table class="address" width="100%">
                    <tr><td class="location">{{ __('print.letterhead.location') }}</td></tr>
                    <tr><td class="muted small" style="padding-top: 3pt;"><span dir="ltr">{{ config('ui.company.website') }}</span></td></tr>
                    <tr><td class="muted" style="padding: 3pt 0 10pt 0;"><span dir="ltr">{{ config('ui.company.email') }}</span></td></tr>
                    <tr><td style="height: 3pt; line-height: 3pt; font-size: 1pt; background: {{ $red }};"></td></tr>
                    <tr><td class="tagline" style="padding-top: 8pt;">{{ __('print.letterhead.tagline') }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <h1>{{ $heading }}</h1>

    {{-- Summary card: customer, number and Order at the start, branch / warehouse / date at the end, the rest below. --}}
    <div class="summary">
        <table width="100%">
            <tr>
                <td style="width: 52%;">
                    <table>
                        @if ($customer)
                            <tr><td class="customer">{{ $customer['value'] }}</td></tr>
                        @endif
                        <tr><td class="reference" style="padding-top: 4pt;"><span dir="ltr">{{ $document['reference'] }}</span></td></tr>
                        @if ($source)
                            <tr><td style="padding-top: 4pt;"><span class="semibold small">{{ $source['label'] }}:</span>&nbsp; <span dir="ltr">{{ $source['value'] }}</span></td></tr>
                        @endif
                    </table>
                </td>
                <td style="width: 48%;">
                    <table>
                        @foreach ($facts as $row)
                            <tr>
                                <td style="width: 24pt; height: 21pt; vertical-align: middle;">
                                    @if ($src = $icon($row['icon']))
                                        <img src="{{ $src }}" alt="{{ $row['label'] }}" style="width: 15pt; height: 15pt;">
                                    @endif
                                </td>
                                <td class="semibold" style="vertical-align: middle;">{{ $row['value'] }}</td>
                            </tr>
                        @endforeach
                    </table>
                </td>
            </tr>
        </table>
        @if ($details->isNotEmpty())
            <table width="100%" style="border-top: 0.75pt solid {{ $line }}; margin-top: 9pt;">
                @foreach ($details->chunk(2) as $pair)
                    <tr>
                        @foreach ($pair->values() as $row)
                            <td style="width: 50%; padding: {{ $loop->parent->first ? '7.5pt' : '1.5pt' }} 0 1.5pt 0;">
                                <span class="semibold small">{{ $row['label'] }}:</span>&nbsp;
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
        @endif
    </div>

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
                <th style="width: 22%;">{{ __('print.lines.qty') }}</th>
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
    <div class="remark"><span class="semibold small">{{ __('print.remark') }}: </span></div>

    <table width="100%" style="margin-top: 33pt;">
        <tr>
            <td style="width: 66.67%;">&nbsp;</td>
            <td class="signature">{{ __('print.signature') }}: </td>
        </tr>
    </table>
</body>
</html>
