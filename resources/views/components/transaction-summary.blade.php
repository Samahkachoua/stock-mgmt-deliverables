{{--
    Read-only header facts of a document, in two columns (one on a phone).
    <x-transaction-summary :rows="[['label' => ..., 'value' => ..., 'ltr' => false, 'url' => null], ...]" />
    `url` makes the value a link (e.g. the draft a receipt was created from).
    `extra` (['label' => ..., 'value' => ..., 'url' => null]) follows the value on the
    same line, smaller (e.g. a Delivery note's Order on a tracker movement).
    The print views use x-print-summary instead.
--}}
@props(['rows'])

@php
    $filled = collect($rows)->filter(fn ($row) => filled($row['value']))->values();
    $columns = $filled->split(2);
@endphp

<section {{ $attributes->class('grid gap-x-12 rounded-xl border border-default bg-card px-card py-1 shadow-card max-md:divide-y max-md:divide-default md:grid-cols-2 md:py-card-y') }}>
    @foreach ($columns as $column)
        <dl class="divide-y divide-default">
            @foreach ($column as $row)
                <div class="flex items-baseline justify-between gap-4 py-cell-y">
                    <dt class="shrink-0 text-small font-semibold uppercase tracking-wide text-muted">{{ $row['label'] }}</dt>
                    <dd class="min-w-0 break-words text-end text-body font-semibold text-fg">
                        @if ($row['url'] ?? null)
                            <a href="{{ $row['url'] }}" wire:navigate class="text-link hover:underline print:text-black print:no-underline" @if ($row['ltr'] ?? false) dir="ltr" @endif>{{ $row['value'] }}</a>
                        @elseif ($row['ltr'] ?? false)
                            <span dir="ltr" class="tabular">{{ $row['value'] }}</span>
                        @else
                            <bdi>{{ $row['value'] }}</bdi>
                        @endif
                        @if (filled($row['extra']['value'] ?? null))
                            <span class="ms-2 whitespace-nowrap text-small font-normal text-muted" data-summary-extra>
                                {{ $row['extra']['label'] }}
                                @if ($row['extra']['url'] ?? null)
                                    <a href="{{ $row['extra']['url'] }}" wire:navigate dir="ltr" class="font-semibold text-link hover:underline print:text-black print:no-underline">{{ $row['extra']['value'] }}</a>
                                @else
                                    <span dir="ltr" class="tabular font-semibold text-fg">{{ $row['extra']['value'] }}</span>
                                @endif
                            </span>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    @endforeach
</section>
