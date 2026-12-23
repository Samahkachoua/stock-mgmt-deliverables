@use('App\Support\Trips\Trips')
@use('App\Support\Trips\TripNotes')

@php
    $locked = $customerId === '';
    $control = 'h-control w-full rounded-lg border bg-card px-3 text-body text-fg placeholder:text-subtle focus:outline-none focus:ring-2 disabled:cursor-not-allowed disabled:bg-surface disabled:text-subtle';
    $ok = 'border-control focus:border-brand focus:ring-brand/20';
    $bad = 'border-danger focus:ring-danger/20';
    $pendingLabel = match ($pending[0] ?? null) {
        'customerId' => $customers[$pending[1]] ?? '',
        'warehouseId' => $warehouses[$pending[1]] ?? '',
        'type' => $types[$pending[1]] ?? '',
        'date' => \App\Support\Format::date(\Carbon\CarbonImmutable::parse($pending[1])),
        default => '',
    };
@endphp

<x-leave-guard class="flex flex-col gap-section">
    <x-page-header
        icon="local_shipping"
        :title="$title"
        :subtitle="__('trips.form.subtitle')"
        :back="$reference === '' ? Trips::route() : Trips::route('show', $reference)"
        :back-label="$reference === '' ? __('trips.title') : $reference"
        :crumbs="$reference === '' ? null : [[__('trips.title'), Trips::route()], [$reference, Trips::route('show', $reference)]]"
        :crumb="$reference === '' ? null : __('trips.actions.edit')"
    />

    <form wire:submit="save" class="flex flex-col gap-section" novalidate>
        {{-- Read-only from the moment Save is clicked until the answer is back. --}}
        <fieldset wire:loading.attr="disabled" wire:target="save" class="flex min-w-0 flex-col gap-section">
            <legend class="sr-only">{{ $title }}</legend>

            {{-- Header: Customer first; the rest waits for it. 3 per row desktop, 2 tablet, 1 phone. --}}
            <section class="rounded-xl border border-default bg-card p-card shadow-card" aria-label="{{ __('transactions.form.header') }}">
                <div class="grid gap-x-4 gap-y-3 md:grid-cols-2 xl:grid-cols-3">
                    <div>
                        <label for="field-customer" class="mb-1 block text-body font-semibold text-fg">
                            {{ __('transactions.form.customer') }} <span class="text-danger" aria-hidden="true">*</span>
                        </label>
                        <div class="relative">
                            <select
                                id="field-customer"
                                wire:key="customer-{{ $headerVersion }}"
                                wire:change="chooseCustomer($event.target.value)"
                                required
                                @if (! $customerUser && $reference === '') autofocus @endif
                                @disabled($customerUser || $reference !== '')
                                @error('customer') aria-invalid="true" @enderror
                                class="{{ $control }} {{ $errors->has('customer') ? $bad : $ok }} appearance-none pe-10"
                            >
                                <option value="" disabled @selected($customerId === '')>{{ __('transactions.form.choose_customer_option') }}</option>
                                @foreach ($customers as $id => $name)
                                    <option value="{{ $id }}" @selected($customerId === (string) $id)>{{ $name }}</option>
                                @endforeach
                            </select>
                            <x-busy-icon name="keyboard_arrow_down" target="chooseCustomer, confirmHeaderChange, keepHeader" class="pointer-events-none absolute end-3 top-1/2 -translate-y-1/2 text-muted" />
                        </div>
                        @error('customer')
                            <p class="mt-1 text-small text-danger" role="alert">{{ $message }}</p>
                        @else
                            @if ($locked)
                                <p class="mt-1 text-small text-muted">{{ __('transactions.form.customer_hint') }}</p>
                            @endif
                        @enderror
                    </div>

                    {{-- What the truck carries: Delivery notes or Transfers, never both; fixed once saved. --}}
                    <div>
                        <label for="field-type" class="mb-1 block text-body font-semibold text-fg">
                            {{ __('trips.fields.type') }} <span class="text-danger" aria-hidden="true">*</span>
                        </label>
                        <div class="relative">
                            <select
                                id="field-type"
                                wire:key="type-{{ $headerVersion }}"
                                wire:change="chooseType($event.target.value)"
                                required
                                @disabled($locked || $reference !== '')
                                @error('type') aria-invalid="true" @enderror
                                class="{{ $control }} {{ $errors->has('type') ? $bad : $ok }} appearance-none pe-10"
                            >
                                @foreach ($types as $code => $label)
                                    <option value="{{ $code }}" @selected($type === $code)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <x-busy-icon name="keyboard_arrow_down" target="chooseType" class="pointer-events-none absolute end-3 top-1/2 -translate-y-1/2 text-muted" />
                        </div>
                        @error('type')
                            <p class="mt-1 text-small text-danger" role="alert">{{ $message }}</p>
                        @else
                            @if ($reference !== '')
                                <p class="mt-1 text-small text-muted">{{ __('trips.form.type_fixed') }}</p>
                            @endif
                        @enderror
                    </div>

                    <div>
                        <label for="field-date" class="mb-1 block text-body font-semibold text-fg">
                            {{ __('trips.fields.date') }} <span class="text-danger" aria-hidden="true">*</span>
                        </label>
                        <input
                            id="field-date"
                            type="date"
                            wire:key="date-{{ $headerVersion }}"
                            value="{{ $date }}"
                            wire:change="chooseDate($event.target.value)"
                            required
                            @disabled($locked)
                            @error('date') aria-invalid="true" @enderror
                            class="{{ $control }} {{ $errors->has('date') ? $bad : $ok }}"
                        >
                        @error('date')
                            <p class="mt-1 text-small text-danger" role="alert">{{ $message }}</p>
                        @else
                            <p class="mt-1 text-small text-muted">{{ __('trips.form.date_hint') }}</p>
                        @enderror
                    </div>

                    {{-- Warehouse: one of the user's, their default pre-selected; hidden when they have only one. --}}
                    @if ($showWarehouse)
                        <div>
                            <label for="field-warehouse" class="mb-1 block text-body font-semibold text-fg">
                                {{ __('trips.fields.warehouse') }} <span class="text-danger" aria-hidden="true">*</span>
                            </label>
                            <div class="relative">
                                <select
                                    id="field-warehouse"
                                    wire:key="warehouse-{{ $headerVersion }}"
                                    wire:change="chooseWarehouse($event.target.value)"
                                    @disabled($locked)
                                    @error('warehouse') aria-invalid="true" @enderror
                                    class="{{ $control }} {{ $errors->has('warehouse') ? $bad : $ok }} appearance-none pe-10"
                                >
                                    @unless (array_key_exists($warehouseId, $warehouses))
                                        <option value="" disabled selected>{{ __('drafts.form.choose_warehouse') }}</option>
                                    @endunless
                                    @foreach ($warehouses as $id => $name)
                                        <option value="{{ $id }}" @selected($warehouseId === (string) $id)>{{ $name }}</option>
                                    @endforeach
                                </select>
                                <x-busy-icon name="keyboard_arrow_down" target="chooseWarehouse" class="pointer-events-none absolute end-3 top-1/2 -translate-y-1/2 text-muted" />
                            </div>
                            @error('warehouse')
                                <p class="mt-1 text-small text-danger" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif
                </div>

                {{-- Another customer, trip type, date or warehouse lists other notes: the ticked ones go (asked first). --}}
                @if ($pending)
                    <div class="mt-3 rounded-lg border px-3 py-2 text-body {{ config('ui.statuses.pending') }}" role="alert" data-header-warning>
                        <p class="font-semibold">{{ trans_choice('trips.form.change_warning', count($noteIds), ['count' => count($noteIds), 'value' => $pendingLabel]) }}</p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <button type="button" wire:click="confirmHeaderChange" class="h-control rounded-lg bg-brand px-4 text-body font-semibold text-on-brand hover:bg-brand-hover">
                                {{ __('trips.form.change_confirm') }}
                            </button>
                            <button type="button" wire:click="keepHeader" class="h-control rounded-lg border border-control bg-card px-4 text-body font-semibold text-link hover:bg-card-hover">
                                {{ __('trips.form.change_keep') }}
                            </button>
                        </div>
                    </div>
                @endif
            </section>

            {{-- The Delivery notes (or Transfers) of that day, to tick. --}}
            <section class="rounded-xl border bg-card shadow-card {{ $errors->has('notes') ? 'border-danger' : 'border-default' }}" aria-labelledby="trip-notes-heading" data-trip-notes>
                <div class="flex flex-wrap items-center justify-between gap-3 px-card pt-card">
                    <div>
                        <h2 id="trip-notes-heading" class="text-h3 font-semibold text-fg">
                            {{ __($transfer ? 'trips.form.transfers_heading' : 'trips.form.notes_heading') }} <span class="text-danger" aria-hidden="true">*</span>
                        </h2>
                        <p class="text-small text-muted">{{ __($transfer ? 'trips.form.transfers_hint' : 'trips.form.notes_hint') }}</p>
                    </div>
                    @if (count($candidates) > 1)
                        <button type="button" wire:click="toggleAll" class="flex h-control items-center gap-2 rounded-lg border border-control bg-card px-3 text-body font-semibold text-link hover:bg-card-hover">
                            <x-busy-icon :name="$allTicked ? 'close' : 'check'" target="toggleAll" class="text-muted" />
                            {{ $allTicked ? __('trips.form.untick_all') : __('trips.form.tick_all') }}
                        </button>
                    @endif
                </div>

                @if ($locked)
                    <p class="px-card pb-card pt-3 text-body text-muted">{{ __($transfer ? 'trips.form.choose_customer_first_transfers' : 'trips.form.choose_customer_first') }}</p>
                @elseif ($candidates === [])
                    <div class="px-card pb-card pt-3">
                        <p class="text-body font-semibold text-fg">{{ __($transfer ? 'trips.form.no_transfers_title' : 'trips.form.no_notes_title') }}</p>
                        <p class="text-body text-muted">{{ __($transfer ? 'trips.form.no_transfers_body' : 'trips.form.no_notes_body') }}</p>
                    </div>
                @else
                    <ul class="mt-3 flex flex-col divide-y divide-default border-t border-default">
                        @foreach ($candidates as $candidate)
                            @php($checked = in_array($candidate['id'], $noteIds, true))
                            <li wire:key="note-{{ $candidate['id'] }}">
                                <label @class([
                                    'flex min-h-row cursor-pointer flex-wrap items-center gap-x-4 gap-y-1 px-card py-cell-y hover:bg-card-hover',
                                    'bg-brand-soft' => $checked,
                                ])>
                                    <input
                                        type="checkbox"
                                        value="{{ $candidate['id'] }}"
                                        wire:model.live="noteIds"
                                        class="size-5 shrink-0 rounded border-control text-brand focus:ring-2 focus:ring-brand/40"
                                    >
                                    <span class="flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-1">
                                        <span dir="ltr" class="tabular font-semibold text-fg">{{ $candidate['reference'] }}</span>
                                        @if ($candidate['location'])
                                            {{-- A Delivery note: the Order's branch; a Transfer: the warehouse it goes to. --}}
                                            <span class="inline-flex items-center gap-1.5 text-body text-fg">
                                                <x-icon :name="$transfer ? 'arrow_forward' : 'location_on'" :class="$transfer ? 'size-4 text-muted rtl:-scale-x-100' : 'size-4 text-muted'" />
                                                @if ($transfer)<span class="sr-only">{{ __('trips.notes.to_warehouse') }}</span>@endif
                                                <bdi>{{ $candidate['location'] }}</bdi>
                                            </span>
                                        @endif
                                        <x-status-badge :code="$candidate['status']" :type="\App\Support\Transactions\TransactionTypes::get($candidate['type'])" />
                                    </span>
                                    <span class="flex flex-wrap gap-1.5 max-md:w-full max-md:ps-9">
                                        @forelse (TripNotes::parts($candidate['storage']) as $part)
                                            <span class="inline-flex h-badge items-center rounded-lg border border-default bg-surface px-2 text-small font-semibold text-fg">{{ $part }}</span>
                                        @empty
                                            <span class="text-small text-muted">{{ __('trips.storage.none') }}</span>
                                        @endforelse
                                    </span>
                                </label>
                            </li>
                        @endforeach
                    </ul>
                @endif

                @error('notes')
                    <p class="px-card pb-card text-small text-danger" role="alert">{{ $message }}</p>
                @enderror
            </section>

            {{-- Driver, cost, payment status, note. --}}
            <section class="rounded-xl border border-default bg-card p-card shadow-card" aria-label="{{ __('trips.form.details') }}">
                <div class="grid gap-x-4 gap-y-3 md:grid-cols-2 xl:grid-cols-3">
                    <div>
                        <label for="field-driver" class="mb-1 block text-body font-semibold text-fg">
                            {{ __('trips.fields.driver') }} <span class="text-danger" aria-hidden="true">*</span>
                        </label>
                        <div class="relative">
                            <select
                                id="field-driver"
                                wire:model.live="driverId"
                                @disabled($locked)
                                @error('driver') aria-invalid="true" aria-describedby="field-driver-error" @enderror
                                class="{{ $control }} {{ $errors->has('driver') ? $bad : $ok }} appearance-none pe-10"
                            >
                                <option value="">{{ __('trips.form.choose_driver') }}</option>
                                @foreach ($drivers as $id => $label)
                                    <option value="{{ $id }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <x-icon name="keyboard_arrow_down" class="pointer-events-none absolute end-3 top-1/2 -translate-y-1/2 text-muted" />
                        </div>
                        @error('driver')
                            <p id="field-driver-error" class="mt-1 text-small text-danger" role="alert">{{ $message }}</p>
                        @else
                            @if ($drivers === [])
                                <p class="mt-1 text-small text-muted">
                                    {{ __('trips.form.no_drivers') }}
                                    @if ($canAddDriver)
                                        <a href="{{ route('settings.drivers') }}" wire:navigate class="font-semibold text-link hover:underline">{{ __('trips.form.add_driver') }}</a>
                                    @endif
                                </p>
                            @endif
                        @enderror
                    </div>

                    <div>
                        <label for="field-cost" class="mb-1 block text-body font-semibold text-fg">
                            {{ __('trips.fields.cost') }} <span class="text-danger" aria-hidden="true">*</span>
                        </label>
                        <input
                            id="field-cost"
                            type="text"
                            inputmode="decimal"
                            dir="ltr"
                            autocomplete="off"
                            wire:model.live.debounce.300ms="cost"
                            placeholder="0.00"
                            @disabled($locked)
                            @error('cost') aria-invalid="true" aria-describedby="field-cost-error" @enderror
                            class="{{ $control }} {{ $errors->has('cost') ? $bad : $ok }} tabular text-end"
                        >
                        @error('cost')
                            <p id="field-cost-error" class="mt-1 text-small text-danger" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="field-payment" class="mb-1 block text-body font-semibold text-fg">{{ __('trips.fields.payment_status') }}</label>
                        <div class="relative">
                            <select
                                id="field-payment"
                                wire:model.live="paymentStatus"
                                @disabled($locked)
                                @error('payment_status') aria-invalid="true" @enderror
                                class="{{ $control }} {{ $errors->has('payment_status') ? $bad : $ok }} appearance-none pe-10"
                            >
                                @foreach ($payments as $code => $label)
                                    <option value="{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <x-icon name="keyboard_arrow_down" class="pointer-events-none absolute end-3 top-1/2 -translate-y-1/2 text-muted" />
                        </div>
                        @error('payment_status')
                            <p class="mt-1 text-small text-danger" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="md:col-span-2 xl:col-span-3">
                        <label for="field-note" class="mb-1 block text-body font-semibold text-fg">{{ __('trips.fields.note') }}</label>
                        <input
                            id="field-note"
                            type="text"
                            wire:model.blur="note"
                            maxlength="{{ \App\Services\Trips\TripService::NOTE_MAX }}"
                            placeholder="{{ __('trips.form.note_placeholder') }}"
                            @disabled($locked)
                            @error('note') aria-invalid="true" @enderror
                            class="{{ $control }} {{ $errors->has('note') ? $bad : $ok }}"
                        >
                        @error('note')
                            <p class="mt-1 text-small text-danger" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </section>
        </fieldset>

        {{-- Sticky footer: what is ticked, Cancel, Save. --}}
        <div data-form-footer class="sticky bottom-0 z-20 -mx-page flex flex-col gap-2 border-t border-default bg-card px-page py-2.5 shadow-pop md:flex-row md:flex-wrap md:items-center md:justify-between md:gap-4">
            <div class="min-w-0">
                <p class="flex items-center gap-2 text-lead font-semibold text-fg">
                    <x-icon name="local_shipping" class="shrink-0 text-muted" />
                    <span class="truncate" data-trip-summary>{{ $summary }}</span>
                </p>
                @if (! $valid && $firstProblem && ! $locked)
                    <p class="truncate text-small text-muted" aria-live="polite">{{ $firstProblem }}</p>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <a href="{{ $reference === '' ? Trips::route() : Trips::route('show', $reference) }}" wire:navigate class="flex h-control shrink-0 items-center rounded-lg px-4 text-body font-semibold text-link hover:bg-card-hover">
                    {{ __('transactions.form.cancel') }}
                </a>
                <x-submit-button target="save" :disabled="! $valid" icon="check" class="min-w-36 max-md:flex-1">
                    {{ __('trips.actions.save') }}
                </x-submit-button>
            </div>
        </div>
    </form>

    <x-confirm-modal :confirm="$confirm" />
</x-leave-guard>
