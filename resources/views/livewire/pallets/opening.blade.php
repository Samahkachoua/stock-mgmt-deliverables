@use('App\Support\Pallets\PalletMovements')

@php($dateError = $errors->first('date') ?: $dateProblem)

<x-leave-guard class="flex flex-col gap-section">
    <x-page-header
        :title="__('tracker.opening.title')"
        :subtitle="__('tracker.opening.subtitle')"
        :back="PalletMovements::route('openings')"
        :back-label="__('tracker.opening.list_title')"
    />

    <form wire:submit="save" class="flex flex-col gap-section" novalidate>
        <fieldset wire:loading.attr="disabled" wire:target="save, runConfirmed" class="min-w-0">
            <legend class="sr-only">{{ __('tracker.opening.title') }}</legend>
            <section class="rounded-xl border border-default bg-card p-card shadow-card">
                <div class="grid gap-x-4 gap-y-3 md:grid-cols-2 xl:grid-cols-3">
                    <x-tracker-scope :customers="$customers" :warehouses="$warehouses" :storages="$storages" :warehouse-id="$warehouseId" />

                    <div>
                        <label for="field-date" class="mb-1 block text-body font-semibold text-fg">
                            {{ __('tracker.opening.date') }} <span class="text-danger" aria-hidden="true">*</span>
                        </label>
                        <input
                            id="field-date"
                            type="date" max="{{ $today }}" wire:model.live="date"
                            required
                            @if ($dateError) aria-invalid="true" @endif
                            aria-describedby="field-date-help"
                            @class(['h-control w-full rounded-lg border bg-card px-3 text-body text-fg placeholder:text-subtle focus:outline-none focus:ring-2', 'border-danger focus:ring-danger/20' => $dateError, 'border-control focus:border-brand focus:ring-brand/20' => ! $dateError])
                        >
                        <p id="field-date-help" @class(['mt-1 text-body', 'text-danger' => $dateError, 'text-muted' => ! $dateError])>{{ $dateError ?: __('tracker.opening.date_hint') }}</p>
                    </div>

                    <div>
                        <label for="field-pallets" class="mb-1 block text-body font-semibold text-fg">
                            {{ __('tracker.opening.pallets') }} <span class="text-danger" aria-hidden="true">*</span>
                        </label>
                        <input
                            id="field-pallets"
                            type="text" inputmode="numeric" dir="ltr" autocomplete="off" wire:model.live.debounce.300ms="pallets"
                            required
                            @error('pallets') aria-invalid="true" @enderror
                            aria-describedby="field-pallets-help"
                            @class(['h-control w-full rounded-lg border bg-card px-3 text-body text-fg placeholder:text-subtle focus:outline-none focus:ring-2 tabular text-end', 'border-danger focus:ring-danger/20' => $errors->has('pallets'), 'border-control focus:border-brand focus:ring-brand/20' => ! $errors->has('pallets')])
                        >
                        <p id="field-pallets-help" @class(['mt-1 text-body', 'text-danger' => $errors->has('pallets'), 'text-muted' => ! $errors->has('pallets')])>{{ $errors->first('pallets') ?: __('tracker.opening.pallets_hint') }}</p>
                    </div>
                </div>

                @if ($existing)
                    <div class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border px-3 py-2 text-body {{ config('ui.statuses.pending') }}" role="alert" data-opening-exists>
                        <p class="font-semibold">{{ $firstProblem }}</p>
                        <a href="{{ PalletMovements::route('show', (string) $existing->id) }}" wire:navigate class="flex h-control items-center rounded-lg border border-control bg-card px-4 font-semibold text-link hover:bg-card-hover">{{ __('feedback.view') }}</a>
                    </div>
                @endif
            </section>
        </fieldset>

        <div data-form-footer class="sticky bottom-0 z-20 -mx-page flex flex-col gap-2 border-t border-default bg-card px-page py-2.5 shadow-pop md:flex-row md:items-center md:justify-between md:gap-4">
            <p class="min-w-0 truncate text-body text-muted" aria-live="polite">{{ $firstProblem }}</p>
            <div class="flex flex-wrap items-center gap-3">
                <a href="{{ PalletMovements::route('openings') }}" wire:navigate class="flex h-control shrink-0 items-center rounded-lg px-4 text-body font-semibold text-link hover:bg-card-hover">
                    {{ __('transactions.form.cancel') }}
                </a>
                <x-submit-button target="save" :disabled="! $valid" icon="check" class="min-w-36 max-md:flex-1">
                    {{ __('tracker.opening.save') }}
                </x-submit-button>
            </div>
        </div>
    </form>

    <x-confirm-modal :confirm="$confirm" />
</x-leave-guard>
