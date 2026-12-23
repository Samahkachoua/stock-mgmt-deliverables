{{--
    A section's heading (h2) with the accent bar at its start edge (the right in Arabic).
    <x-section-title>Order register</x-section-title>
    <x-section-title id="home-attention">Needs your attention</x-section-title>
--}}
<h2 {{ $attributes->class('flex min-w-0 items-center gap-2.5 text-h3 font-semibold text-fg before:block before:h-5 before:w-1 before:shrink-0 before:rounded-full before:bg-accent') }}>{{ $slot }}</h2>
