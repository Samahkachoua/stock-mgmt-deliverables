{{--
    Staff Home "Quick actions": the first action the user may start is the main
    (brand) button, the next three secondary buttons, two per row; the rest are
    smaller links on one line below. Order: config('ui.home_primary'), then
    sidebar order (App\Livewire\Home::creatable()).
    <x-home.quick-start :actions="$create" />
--}}
@props(['actions'])

@php
    $main = $actions->take(4)->values();
    $more = $actions->slice(4)->values();
    // The type colour of each icon (Receive green, Transfer blue…); neutral for "Add new item".
    $tint = fn (array $action) => $action['kind'] !== null ? $action['kind']->colours()['icon'] : 'text-muted';
@endphp

<section aria-labelledby="home-new" class="flex min-w-0 flex-col gap-4 rounded-2xl border border-default bg-card p-card shadow-card">
    <x-section-title id="home-new">{{ __('home.quick') }}</x-section-title>
    @if ($actions->isEmpty())
        <p class="text-body text-muted">{{ __('home.nothing_to_create') }}</p>
    @else
        <ul @class(['grid gap-3', 'sm:grid-cols-2' => $main->count() > 1])>
            @foreach ($main as $action)
                <li class="min-w-0 sm:last:odd:col-span-2">
                    <a
                        href="{{ $action['url'] }}"
                        wire:navigate
                        data-quick-start="{{ $loop->first ? 'primary' : 'secondary' }}"
                        title="{{ $action['title'] }}"
                        @class([
                            'flex h-full min-h-tile items-center justify-center gap-2.5 rounded-lg px-4 text-body font-semibold transition-colors duration-150 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand',
                            'bg-brand text-on-brand shadow-card hover:bg-brand-add-hover' => $loop->first,
                            'border border-control bg-card text-fg hover:bg-card-hover' => ! $loop->first,
                        ])
                    >
                        <x-icon :name="$loop->first ? 'add' : $action['icon']" @class(['size-5 shrink-0', $tint($action) => ! $loop->first]) />
                        <span class="min-w-0 break-words">{{ $loop->first ? $action['title'] : $action['label'] }}</span>
                    </a>
                </li>
            @endforeach
        </ul>

        @if ($more->isNotEmpty())
            {{-- Each link draws a separator at its start; the row starts 1px past the clipped edge, so a link starting a line hides its own. --}}
            <div class="overflow-hidden border-t border-default pt-3">
                <div class="-ms-px flex flex-wrap items-center gap-y-1">
                    <span class="sr-only">{{ __('home.more') }}</span>
                    @foreach ($more as $action)
                        <a
                            href="{{ $action['url'] }}"
                            wire:navigate
                            data-quick-start="more"
                            title="{{ $action['title'] }}"
                            class="relative inline-flex h-control items-center gap-1.5 rounded-md px-2 text-small font-semibold text-fg transition-colors duration-150 before:absolute before:start-0 before:top-1/2 before:h-4 before:w-px before:-translate-y-1/2 before:bg-control hover:bg-card-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand"
                        >
                            <x-icon :name="$action['icon']" @class(['size-4 shrink-0', $tint($action)]) />
                            {{ $action['label'] }}
                        </a>
                    @endforeach
                </div>
            </div>
        @endif
    @endif
</section>
