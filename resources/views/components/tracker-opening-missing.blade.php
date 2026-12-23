{{--
    "Set the opening for Acme · Frozen in Jeddah first", with a link for whoever
    may set it. `names`: customer, status and warehouse (PicksScope::scopeNames()).
--}}
@props(['names'])

<div {{ $attributes->class(['flex flex-wrap items-center justify-between gap-3 rounded-lg border px-3 py-2 text-body', config('ui.statuses.pending')]) }} role="alert" data-opening-missing>
    <p class="font-semibold">{{ __('tracker.errors.opening_missing', $names) }}</p>
    @can('open', App\Models\PalletMovement::class)
        <a href="{{ App\Support\Pallets\PalletMovements::route('opening') }}" wire:navigate class="flex h-control items-center rounded-lg border border-control bg-card px-4 font-semibold text-link hover:bg-card-hover">{{ __('tracker.opening.title') }}</a>
    @else
        <p>{{ __('tracker.form.ask_opening') }}</p>
    @endcan
</div>
