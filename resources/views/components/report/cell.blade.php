{{--
    One report cell (App\Reports\Report "Cell"): plain text, a status-coloured
    badge (tone), the transaction type badge (type), a link per line (links), or a code kept left to right.
    <x-report.cell :cell="$cells['qty']" />
--}}
@props(['cell'])

@php
    $cell = is_string($cell) ? ['text' => $cell] : $cell;
    $text = $cell['text'] ?? '';
@endphp

@if ($text === '')
    <span class="text-muted" aria-hidden="true">&mdash;</span>
@elseif (isset($cell['links']))
    <span class="flex flex-col items-start gap-0.5 max-md:items-end">
        @foreach ($cell['links'] as $link)
            <a href="{{ $link['url'] }}" wire:navigate class="whitespace-nowrap text-link hover:underline"><bdi>{{ $link['text'] }}</bdi></a>
        @endforeach
    </span>
@elseif (isset($cell['type']))
    <x-type-badge :code="$cell['type']" />
@elseif (isset($cell['tone']))
    <x-badge :tone="$cell['tone']">@if ($cell['ltr'] ?? false)<span dir="ltr">{{ $text }}</span>@else{{ $text }}@endif</x-badge>
@elseif ($cell['ltr'] ?? false)
    {{-- Codes and references never break across lines. --}}
    <span dir="ltr" @class(['tabular whitespace-nowrap', 'font-semibold text-fg' => $cell['strong'] ?? false, 'text-muted' => ! ($cell['strong'] ?? false)])>{{ $text }}</span>
@else
    <span @class([($cell['nowrap'] ?? false) ? 'whitespace-nowrap' : 'whitespace-pre-line', 'font-semibold text-fg' => $cell['strong'] ?? false, 'text-fg' => ! ($cell['strong'] ?? false)])>{{ $text }}</span>
@endif
