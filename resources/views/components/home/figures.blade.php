{{--
    Staff Home's figures across the top (App\Support\Home\StaffHome::glance()):
    a card each with an icon, label, the figure and a short note. A brand / accent
    bar on the start edge, alternating. One per row on a phone, 2 from 640px,
    all on one row from 1024px. Never a sum of quantities of different items.
    <x-home.figures :figures="$glance" :label="__('home.glance.title', ['warehouse' => $warehouseName])" />
--}}
@props(['figures', 'label'])

@php
    $lg = ['', 'lg:grid-cols-1', 'lg:grid-cols-2', 'lg:grid-cols-3', 'lg:grid-cols-4'][count($figures)] ?? 'lg:grid-cols-4';
@endphp

@if ($figures !== [])
    <section id="home-glance" aria-label="{{ $label }}" class="min-w-0">
        <ul @class(['grid gap-4 sm:grid-cols-2', $lg])>
            @foreach ($figures as $figure)
                <li data-glance="{{ $figure['key'] }}" @class([
                    'flex h-full min-w-0 items-start gap-3 rounded-2xl border border-s-4 border-default bg-card p-card shadow-card sm:last:odd:col-span-2 lg:last:odd:col-span-1',
                    $loop->odd ? 'border-s-brand' : 'border-s-accent',
                ])>
                    <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-brand-soft text-link">
                        <x-icon :name="$figure['icon']" class="size-6" />
                    </span>
                    <span class="flex min-w-0 flex-col gap-0.5">
                        <span class="break-words text-body font-semibold text-fg">{{ $figure['label'] }}</span>
                        <span class="flex flex-wrap items-baseline gap-x-1.5">
                            <span @class(['text-stat font-bold tabular', $figure['alert'] ? 'text-status-rejected' : 'text-fg'])>{{ $figure['value'] }}</span>
                            @if ($figure['unit'] !== '')
                                <span @class(['text-body', $figure['alert'] ? 'text-status-rejected' : 'text-muted'])>{{ $figure['unit'] }}</span>
                            @endif
                        </span>
                        @if ($figure['note'] !== '')
                            <span @class(['break-words text-small', $figure['alert'] ? 'text-status-rejected' : 'text-muted'])>{{ $figure['note'] }}</span>
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
    </section>
@endif
