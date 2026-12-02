{{--
    Print layout (CLAUDE.md "Printing"): A4, no sidebar, top bar or buttons,
    always light with black text whatever the user's theme, right to left in
    Arabic. Prints itself once loaded.
    <x-layouts.print :title="..." :heading="...">
        ...summary, lines...   (then a Remark box; a bold "Signature" at the end)
    </x-layouts.print>
--}}
@props(['title', 'heading'])

@php
    $rtl = app()->getLocale() === 'ar';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}" data-theme="light" class="print-view">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- The browser names the saved PDF after the title: the operation only, no app name. --}}
    <title>{{ $title }}</title>
    <x-favicons />

    {{-- Tokens and fonts only: no theme script, so the page stays light. --}}
    @vite(['resources/css/app.css'])

    <style>
        @page { size: A4; margin: 12mm; }
        html.print-view { color-scheme: light; background: #fff; }
        .print-view body { background: #fff; color: #000; }
        /* Header row on every page, rows never split across pages. */
        .print-view thead { display: table-header-group; }
        .print-view tr, .print-view .avoid-break { break-inside: avoid; page-break-inside: avoid; }
        /* Cards become plain bordered blocks on paper. */
        .print-view section { box-shadow: none !important; }
        .print-view .overflow-x-auto { overflow: visible !important; }
        /* Keep the lines table's blue header when printing (browsers drop backgrounds by default). */
        .print-view .print-lines thead tr { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        /* Letterhead colours (paper is always light, so fixed values, not theme tokens). */
        .print-view .letterhead { --letterhead-navy: #1f3a6e; --letterhead-red: #c8102e; --letterhead-muted: #6b7280; }
        .print-view .letterhead-location, .print-view .letterhead-tagline { color: var(--letterhead-navy); }
        .print-view .letterhead-muted { color: var(--letterhead-muted); }
        .print-view .letterhead-rule { height: 4px; background: var(--letterhead-red); -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        /* Title, document number and summary icons in the brand blue; light grey card border. */
        .print-view .print-accent { color: var(--print-head); }
        .print-view .print-icon { color: var(--letterhead-navy, #1f3a6e); }
        .print-view .print-summary { border: 1px solid #d1d5db; }
        .print-view .print-summary-details { border-top: 1px solid #d1d5db; }
        @media screen { .print-view .sheet { max-width: 210mm; margin: 0 auto; padding: 12mm; } }
    </style>
</head>
<body class="font-sans text-body antialiased">
    <div class="sheet flex flex-col gap-5">
        {{-- Letterhead: logo at the start; location, website, e-mail, red rule and tagline at the end. --}}
        <header class="letterhead flex items-center justify-between gap-8">
            <img src="{{ asset('images/brand/etl-logo-print.png') }}" alt="{{ __('app.logo_alt') }}" class="h-16 w-auto shrink-0">
            <div class="flex w-1/2 flex-col items-end gap-1 text-end">
                <span class="letterhead-location text-lead font-bold uppercase tracking-wide">{{ __('print.letterhead.location') }}</span>
                <span dir="ltr" class="letterhead-muted text-small">{{ config('ui.company.website') }}</span>
                <span dir="ltr" class="letterhead-muted text-body">{{ config('ui.company.email') }}</span>
                <span class="letterhead-rule mt-2 block w-full"></span>
                <span class="letterhead-tagline mt-1 text-body">{{ __('print.letterhead.tagline') }}</span>
            </div>
        </header>

        {{-- The operation's name; its number is in the summary card below (x-print-summary). --}}
        <h1 class="print-accent text-h1 font-bold">{{ $heading }}</h1>

        <main class="flex flex-col gap-5">
            {{ $slot }}

            {{-- Empty box under the lines for a handwritten remark. --}}
            <div class="avoid-break min-h-20 rounded border border-black p-2">
                <span class="text-small font-semibold">{{ __('print.remark') }}: </span>
            </div>
        </main>

        <footer class="avoid-break mt-6 flex justify-end">
            <span class="w-1/3 pb-16 text-body font-bold">{{ __('print.signature') }}: </span>
        </footer>
    </div>

    <script>
        window.addEventListener('load', function () { window.print(); });
    </script>
</body>
</html>
