@props(['compact' => false])

{{--
    Logo block. The ETLS logo reads on light and dark backgrounds, so one image serves both themes.
    `compact` is the sidebar: the ETLS mark; on a tablet (icons only) the parcel icon, on a white
    plate in both themes (the logo's blue can't be read on the navy).
    Otherwise (login) the full logo with the Arabic and English company names.
--}}
@if ($compact)
    <div {{ $attributes->class(['flex min-w-0 shrink-0 items-center rounded-lg bg-logo-plate px-2 py-1 md:px-1 md:py-0.5 xl:px-2 xl:py-1 xl:collapsed:px-1 md:max-xl:expanded:px-2 md:max-xl:expanded:py-1']) }}>
        <img
            src="{{ asset('images/brand/etl-mark.png') }}"
            srcset="{{ asset('images/brand/etl-mark@2x.png') }} 2x"
            width="107" height="24"
            alt="{{ __('app.logo_alt') }}"
            class="h-6 w-auto shrink-0 md:hidden xl:block md:max-xl:expanded:block"
        >
        <img
            src="{{ asset('images/brand/etl-icon.png') }}"
            srcset="{{ asset('images/brand/etl-icon@2x.png') }} 2x"
            width="40" height="32"
            alt="{{ __('app.logo_alt') }}"
            class="hidden h-8 w-auto shrink-0 md:block xl:hidden md:max-xl:expanded:hidden"
        >
    </div>
@else
    <div {{ $attributes->class(['flex flex-col items-center gap-2']) }}>
        <img
            src="{{ asset('images/brand/etl-logo.png') }}"
            srcset="{{ asset('images/brand/etl-logo@2x.png') }} 2x"
            width="240" height="95"
            alt="{{ __('app.logo_alt') }}"
            class="h-auto w-52"
        >
    </div>
@endif
