{{--
    Staff Home "Operational status": the things with nothing waiting (StaffHome::cards()
    with a count of 0), each with a tick and its count, on one green bar. Nothing
    when every card has something waiting (those are in x-home.attention-list).
    <x-home.caught-up :cards="$cards" />
--}}
@use('App\Support\Format')

@props(['cards'])

@php
    $idle = collect($cards)->filter(fn (array $card) => $card['count'] === 0)->values();
    $allIdle = $idle->count() === count($cards);
@endphp

@if ($idle->isNotEmpty())
    <section aria-labelledby="home-status" class="flex min-w-0 flex-col gap-4 rounded-2xl border border-default bg-card p-card shadow-card">
        <x-section-title id="home-status">{{ __('home.status') }}</x-section-title>
        <div data-caught-up role="status" class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-xl border border-status-completed-line bg-status-completed-soft px-card py-3 text-status-completed">
            <span class="flex items-center gap-2">
                <x-icon name="check_circle" class="size-6 shrink-0" />
                <span class="text-body font-bold">{{ $allIdle ? __('home.all_caught_up') : __('home.caught_up_on') }}</span>
            </span>
            {{-- Each entry has a separator at its start; the list starts 1px past the clipped edge, so an entry starting a line hides its own. --}}
            <div class="min-w-0 flex-1 overflow-hidden">
                <ul class="-ms-px flex min-w-0 flex-wrap items-center gap-y-1.5">
                    @foreach ($idle as $card)
                        <li class="flex min-w-0 items-center gap-1.5 border-s border-status-completed-line px-3 text-small font-medium">
                            <x-icon name="check" class="size-4 shrink-0" />
                            <span class="break-words text-fg">{{ __('home.caught_up_item', ['label' => $card['label'], 'count' => Format::qty($card['count'])]) }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>
@endif
