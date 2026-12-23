{{--
    Status tabs above a list's table, in its x-list-card (App\Support\Lists\StatusTabs):
    "All" first, then one tab per status in workflow order, each with its count
    (records matching the other filters). Clicking sets the component's `status`
    (kept in the session with the other filters; the list goes back to page 1).
    <x-status-tabs :tabs="StatusTabs::make($statuses, $tones, $counts, __('lists.tabs.all'))" :current="$status" />
    Phone: the row can be swiped sideways instead of wrapping; no scrollbar is shown.
--}}
@props([
    // list<array{key: string, label: string, count: int|null, tone: string, icon?: string}>
    'tabs' => [],
    'current' => '',
    // The Livewire property the tabs set.
    'model' => 'status',
])

@php
    // One icon per status colour; a tab may bring its own.
    $icons = ['all' => 'description', 'draft' => 'edit', 'pending' => 'pending', 'transit' => 'local_shipping', 'completed' => 'check_circle', 'rejected' => 'error', 'cancelled' => 'cancel'];
    $chips = config('ui.statuses') + ['all' => 'bg-brand-soft text-link'];
    $counts = ['all' => 'text-fg', 'draft' => 'text-status-draft', 'pending' => 'text-status-pending', 'transit' => 'text-status-transit', 'completed' => 'text-status-completed', 'rejected' => 'text-status-rejected', 'cancelled' => 'text-status-cancelled'];
@endphp

<div
    role="group"
    aria-label="{{ __('lists.tabs.label') }}"
    {{ $attributes->class(['flex min-w-0 gap-1 overflow-x-auto overflow-y-hidden overscroll-x-contain border-b border-default [scrollbar-width:none] md:gap-4 [&::-webkit-scrollbar]:hidden']) }}
>
    @foreach ($tabs as $tab)
        @php($active = $tab['key'] === $current)
        <button
            type="button"
            wire:key="status-tab-{{ $tab['key'] === '' ? 'all' : $tab['key'] }}"
            wire:click="$set('{{ $model }}', '{{ $tab['key'] }}')"
            aria-pressed="{{ $active ? 'true' : 'false' }}"
            @class([
                'relative flex min-h-control shrink-0 items-center gap-2.5 whitespace-nowrap rounded-t-lg px-3 py-2 text-body font-semibold transition-colors',
                'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-brand/40',
                // The chosen tab: highlight blue, underlined on the card's divider.
                'text-highlight after:absolute after:inset-x-0 after:bottom-0 after:h-0.75 after:rounded-full after:bg-highlight' => $active,
                'text-fg hover:bg-card-hover hover:text-highlight' => ! $active,
            ])
        >
            <span @class([
                'flex size-8 shrink-0 items-center justify-center rounded-md',
                'bg-brand-soft text-highlight' => $active,
                $chips[$tab['tone']] ?? $chips['cancelled'] => ! $active,
            ])>
                <x-icon :name="$tab['icon'] ?? $icons[$tab['tone']] ?? 'description'" class="size-5" />
            </span>
            <span>{{ $tab['label'] }}</span>
            @if ($tab['count'] !== null)
                <span @class([
                    'tabular font-bold',
                    'text-highlight' => $active,
                    'text-muted' => ! $active && $tab['count'] === 0,
                    $counts[$tab['tone']] ?? 'text-fg' => ! $active && $tab['count'] > 0,
                ])>{{ \App\Support\Format::qty($tab['count']) }}</span>
            @endif
        </button>
    @endforeach
</div>
