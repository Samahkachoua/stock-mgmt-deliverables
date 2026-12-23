@use('App\Services\Pallets\PalletLedgerService')
@use('App\Support\Format')
@use('App\Support\Pallets\PalletMovements')

@php
    $control = 'h-control w-full rounded-lg border bg-card px-3 text-body text-fg placeholder:text-subtle focus:outline-none focus:ring-2';
    $ok = 'border-control focus:border-brand focus:ring-brand/20';
    $bad = 'border-danger focus:ring-danger/20';
    // A wrong value is said at once; a field left empty only after Save.
    $error = fn (string $field) => $errors->first($field) ?: ($live[$field] ?? null);
@endphp

<x-leave-guard class="flex flex-col gap-section">
    <x-page-header
        :title="__('tracker.adjustment.title')"
        :subtitle="__('tracker.adjustment.subtitle')"
        :back="PalletMovements::route()"
        :back-label="__('tracker.title')"
    />

    <form wire:submit="save" class="flex flex-col gap-section" novalidate>
        <fieldset wire:loading.attr="disabled" wire:target="save, runConfirmed" class="flex min-w-0 flex-col gap-section">
            <legend class="sr-only">{{ __('tracker.adjustment.title') }}</legend>

            <section class="rounded-xl border border-default bg-card p-card shadow-card" aria-label="{{ __('transactions.form.header') }}">
                <div class="grid gap-x-4 gap-y-3 md:grid-cols-2 xl:grid-cols-4">
                    <x-tracker-scope :customers="$customers" :warehouses="$warehouses" :storages="$storages" :warehouse-id="$warehouseId" />
                    <div>
                        <label for="field-date" class="mb-1 block text-body font-semibold text-fg">
                            {{ __('tracker.adjustment.date') }} <span class="text-danger" aria-hidden="true">*</span>
                        </label>
                        <input
                            id="field-date"
                            type="date"
                            max="{{ $today }}"
                            wire:model.live="date"
                            required
                            @if ($error('date')) aria-invalid="true" aria-describedby="field-date-error" @endif
                            class="{{ $control }} {{ $error('date') ? $bad : $ok }}"
                        >
                        @if ($error('date'))
                            <p id="field-date-error" class="mt-1 text-body text-danger" role="alert">{{ $error('date') }}</p>
                        @endif
                    </div>
                </div>

                @if ($names)
                    <x-tracker-opening-missing :names="$names" class="mt-3" />
                @endif
            </section>

            {{-- In system | Counted | Difference, as on an item adjustment. --}}
            <section class="rounded-xl border border-default bg-card p-card shadow-card" aria-label="{{ __('tracker.adjustment.count') }}">
                <div class="grid grid-cols-2 gap-x-4 gap-y-3 md:grid-cols-3">
                    <div>
                        <p class="mb-1 text-body font-semibold text-fg">{{ __('tracker.adjustment.system') }}</p>
                        <p class="flex h-control items-center justify-end rounded-lg border border-default bg-surface px-3 text-body text-fg"><span dir="ltr" class="tabular" data-system>{{ $system === null ? '—' : Format::qty($system) }}</span></p>
                    </div>

                    <div>
                        <label for="field-counted" class="mb-1 block text-body font-semibold text-fg">
                            {{ __('tracker.adjustment.counted') }} <span class="text-danger" aria-hidden="true">*</span>
                        </label>
                        <input
                            id="field-counted"
                            type="text"
                            inputmode="numeric"
                            dir="ltr"
                            autocomplete="off"
                            wire:model.live.debounce.300ms="counted"
                            required
                            @if ($error('counted')) aria-invalid="true" aria-describedby="field-counted-error" @endif
                            class="{{ $control }} {{ $error('counted') ? $bad : $ok }} tabular text-end"
                        >
                    </div>

                    <div class="max-md:col-span-2">
                        <p class="mb-1 text-body font-semibold text-fg">{{ __('tracker.adjustment.difference') }}</p>
                        <p class="flex h-control items-center justify-end rounded-lg border border-default bg-surface px-3 text-body font-bold" aria-live="polite">
                            <span dir="ltr" data-difference @class(['tabular', 'text-status-completed' => $difference > 0, 'text-danger' => $difference < 0, 'text-fg' => ! $difference])>{{ $difference === null ? '—' : PalletMovements::signed($difference) }}</span>
                        </p>
                    </div>

                    @if ($error('counted'))
                        <p id="field-counted-error" class="col-span-2 text-body text-danger md:col-span-3" role="alert">{{ $error('counted') }}</p>
                    @endif
                </div>

                <div class="mt-3 grid gap-x-4 gap-y-3 md:grid-cols-3">
                    <x-form.select model="reason" :label="__('tracker.fields.reason')" :options="['' => __('tracker.adjustment.choose_reason')] + $reasons" required />
                    <div class="md:col-span-2">
                        <x-form.input model="remarks" :label="__('tracker.fields.remarks')" maxlength="{{ PalletLedgerService::REMARKS_MAX }}" />
                    </div>
                </div>
            </section>
        </fieldset>

        <div data-form-footer class="sticky bottom-0 z-20 -mx-page flex flex-col gap-2 border-t border-default bg-card px-page py-2.5 shadow-pop md:flex-row md:items-center md:justify-between md:gap-4">
            <p class="min-w-0 truncate text-body text-muted" aria-live="polite">{{ $firstProblem }}</p>
            <div class="flex flex-wrap items-center gap-3">
                <a href="{{ PalletMovements::route() }}" wire:navigate class="flex h-control shrink-0 items-center rounded-lg px-4 text-body font-semibold text-link hover:bg-card-hover">
                    {{ __('transactions.form.cancel') }}
                </a>
                <x-submit-button target="save" :disabled="! $valid" icon="check" class="min-w-36 max-md:flex-1">
                    {{ __('tracker.adjustment.save') }}
                </x-submit-button>
            </div>
        </div>
    </form>

    <x-confirm-modal :confirm="$confirm" />
</x-leave-guard>
