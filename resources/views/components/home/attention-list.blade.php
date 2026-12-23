{{--
    Staff Home "Needs your attention": one row per thing waiting (StaffHome::cards()
    with a count), most urgent first. The whole row opens its list already filtered
    (Home::open(), no filters in the URL). Cards with nothing waiting are named in
    x-home.caught-up instead. Laid out by its own width (container queries): in a
    narrow column the count and the action go on a second line, under the label.
    <x-home.attention-list :cards="$cards" />
--}}
@use('App\Support\Format')

@props(['cards'])

@php
    $active = collect($cards)->filter(fn (array $card) => $card['count'] > 0)->values();
    $total = $active->sum('count');
@endphp

@if ($cards !== [])
    <section aria-labelledby="home-attention" data-home-attention class="@container flex min-w-0 flex-col gap-4 rounded-2xl border border-default bg-card p-card shadow-card">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <x-section-title id="home-attention">{{ __('home.attention') }}</x-section-title>
            @if ($total > 0)
                <x-badge tone="cancelled">{{ trans_choice('home.attention_count', $total, ['count' => Format::qty($total)]) }}</x-badge>
            @endif
        </div>

        @if ($active->isEmpty())
            <p class="flex items-center gap-2 text-body text-muted">
                <x-icon name="check_circle" class="size-5 shrink-0 text-status-completed" />
                {{ __('home.attention_empty') }}
            </p>
        @else
            <ul class="flex flex-col gap-3">
                @foreach ($active as $card)
                    <li class="min-w-0">
                        <button
                            type="button"
                            wire:click="open('{{ $card['key'] }}')"
                            wire:loading.attr="disabled"
                            data-attention="{{ $card['key'] }}"
                            aria-label="{{ __('home.waiting_card', ['count' => Format::qty($card['count']), 'label' => $card['label']]) }}"
                            @class([
                                'group grid w-full grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 rounded-xl border bg-card p-3 text-start transition duration-150 ease-out hover:bg-card-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand disabled:opacity-60 @lg:grid-cols-[auto_minmax(0,1fr)_minmax(0,13rem)_auto] @lg:gap-x-4',
                                'border-status-rejected-line' => $card['tone'] === 'rejected',
                                'border-default' => $card['tone'] !== 'rejected',
                            ])
                        >
                            <span @class(['grid size-10 shrink-0 place-items-center rounded-xl border', config('ui.statuses.'.$card['tone'])])>
                                <x-icon :name="$card['icon']" class="size-5" />
                            </span>
                            <span class="col-span-2 min-w-0 break-words text-body font-semibold text-fg @lg:col-span-1">{{ $card['label'] }}</span>

                            <span class="col-start-2 flex min-w-0 flex-col gap-0.5 @lg:col-start-auto">
                                <span class="flex flex-wrap items-center gap-2">
                                    <span @class(['text-h2 font-bold tabular', $card['tone'] === 'rejected' ? 'text-status-rejected' : 'text-fg'])>{{ Format::qty($card['count']) }}</span>
                                    <span @class(['rounded-full border px-2 py-0.5 text-small font-semibold', config('ui.statuses.'.$card['tone'])])>{{ $card['chip'] }}</span>
                                </span>
                                @if ($card['subtitle'] !== '')
                                    <span class="break-words text-small text-muted">{{ $card['subtitle'] }}</span>
                                @endif
                            </span>

                            <span class="inline-flex h-control items-center justify-center gap-1.5 justify-self-end rounded-lg border border-control bg-card px-3 text-small font-semibold whitespace-nowrap text-link transition-colors group-hover:border-brand @lg:min-w-32">
                                {{ $card['action'] }}
                                <x-icon name="arrow_forward" class="size-4 rtl:-scale-x-100" />
                            </span>
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endif
