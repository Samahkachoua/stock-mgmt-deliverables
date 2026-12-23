{{--
    A table row that opens something when clicked anywhere: a stretched link (href)
    or a stretched button calling a Livewire action (action="edit('...')").
    Neither (a read-only user): the row opens nothing.

    `continued`: a later row of a group whose shared cells span its rows
    (rowspan; the Trips list: one row per Delivery note): it still opens
    `href` when clicked, without a second arrow, and is left out of the phone cards (the
    first row's card shows the whole group).
--}}
@props(['label', 'href' => null, 'action' => null, 'continued' => false])

@php($target = 'inline-grid size-7 place-items-center rounded-md text-muted after:absolute after:inset-0 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand/40')

<tr @if ($continued) data-card-row="continued" @endif {{ $attributes->class('relative h-row hover:bg-row-hover focus-within:bg-row-hover') }}>
    {{ $slot }}
    @if ($continued)
        @if ($href)
            <td class="pe-edge"><a href="{{ $href }}" wire:navigate tabindex="-1" aria-hidden="true" class="after:absolute after:inset-0"></a></td>
        @else
            <td></td>
        @endif
    @else
    <td data-card="open" class="pe-edge text-end">
        @if ($href)
            <a href="{{ $href }}" wire:navigate class="{{ $target }}">
                <x-icon name="chevron_right" class="rtl:-scale-x-100" />
                <span class="sr-only">{{ $label }}</span>
            </a>
        @elseif ($action)
            {{-- The tooltip and hover tint sit on the icon itself: the button stretches over the whole row. --}}
            <button type="button" wire:click="{{ $action }}" class="inline-grid size-control place-items-center rounded-lg text-link after:absolute after:inset-0 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand/40">
                <span data-bs-toggle="tooltip" data-bs-title="{{ __('settings.edit') }}" class="relative z-10 grid size-control place-items-center rounded-lg hover:bg-brand-soft">
                    <x-busy-icon name="edit" :target="$action" class="size-4" />
                </span>
                <span class="sr-only">{{ $label }}</span>
            </button>
        @endif
    </td>
    @endif
</tr>
