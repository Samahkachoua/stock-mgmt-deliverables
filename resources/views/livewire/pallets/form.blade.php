@use('App\Models\PalletMovementType')
@use('App\Services\Pallets\PalletLedgerService')
@use('App\Support\Format')
@use('App\Support\Pallets\PalletMovements')
@use('Carbon\CarbonImmutable')

@php
    $editing = $movementId !== '';
    $back = $editing ? PalletMovements::route('show', $movementId) : PalletMovements::route();
    $control = 'h-control w-full rounded-lg border bg-card px-3 text-body text-fg placeholder:text-subtle focus:outline-none focus:ring-2 disabled:cursor-not-allowed disabled:bg-surface disabled:text-subtle';
    $ok = 'border-control focus:border-brand focus:ring-brand/20';
    $bad = 'border-danger focus:ring-danger/20';
    $notice = config('ui.statuses.pending');
    // A wrong value is said at once; a field left empty only after Save.
    $error = fn (string $field) => $errors->first($field) ?: ($live[$field] ?? null);
    // Pallets or boxes (at least one): when both are empty, both fields say so.
    $either = ['pallets', 'looseBoxes'];
    $eitherMissing = $errors->first('pallets') === __('tracker.errors.pallets_or_boxes');
    // Wrapping, handled-only pallets and overtime only come with pallets or boxes.
    $quantities = ['pallets', 'looseBoxes', 'pieces', 'cbm', 'palletsWrapped', 'handledPallets', 'overtime'];
    $extras = ['palletsWrapped', 'handledPallets', 'overtime'];
@endphp

<x-leave-guard class="flex flex-col gap-section">
    <x-page-header
        :title="$title"
        :subtitle="__('tracker.form.subtitle')"
        :back="$back"
        :back-label="$editing ? __('tracker.movement') : __('tracker.title')"
        :crumbs="$editing ? [[__('tracker.title'), PalletMovements::route()], [__('tracker.movement'), $back]] : null"
        :crumb="$editing ? __('tracker.actions.edit') : null"
    />

    <form wire:submit="save" class="flex flex-col gap-section" novalidate>
        {{-- Read-only from the moment Save is clicked until the answer is back. --}}
        <fieldset wire:loading.attr="disabled" wire:target="save, saveAndAdd" class="flex min-w-0 flex-col gap-section">
            <legend class="sr-only">{{ $title }}</legend>

            {{-- Whose pallets, where, when, in or out. --}}
            <section class="rounded-xl border border-default bg-card p-card shadow-card" aria-label="{{ __('transactions.form.header') }}">
                <div class="grid gap-x-4 gap-y-3 md:grid-cols-2 xl:grid-cols-3">
                    <x-tracker-scope :customers="$customers" :warehouses="$warehouses" :storages="$storages" :warehouse-id="$warehouseId" />

                    <div>
                        <label for="field-date" class="mb-1 block text-body font-semibold text-fg">
                            {{ __('tracker.fields.date') }} <span class="text-danger" aria-hidden="true">*</span>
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

                    <fieldset>
                        <legend class="mb-1 block text-body font-semibold text-fg">
                            {{ __('tracker.fields.direction') }} <span class="text-danger" aria-hidden="true">*</span>
                        </legend>
                        <div class="grid grid-cols-2 gap-2">
                            @foreach ([PalletMovementType::IN => 'move_to_inbox', PalletMovementType::OUT => 'outbox'] as $code => $icon)
                                <label @class([
                                    'flex h-control cursor-pointer items-center justify-center gap-2 rounded-lg border text-body font-semibold focus-within:ring-2 focus-within:ring-brand/40',
                                    'border-brand bg-brand-soft text-link' => $direction === $code,
                                    'border-control bg-card text-fg hover:bg-card-hover' => $direction !== $code,
                                ])>
                                    <input type="radio" name="direction" value="{{ $code }}" wire:model.live="direction" class="sr-only">
                                    <x-icon :name="$icon" class="size-4" />
                                    {{ __('tracker.directions.'.$code) }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>

                    <x-form.select model="type" wire:key="type-{{ $direction }}" :label="__('tracker.fields.type')" :options="$types" required />
                </div>

                @if ($openingNames)
                    <x-tracker-opening-missing :names="$openingNames" class="mt-3" />
                @endif
            </section>

            {{-- The operation it belongs to: picked, never typed. --}}
            <section class="rounded-xl border bg-card shadow-card {{ $error('transactionIds') ? 'border-danger' : 'border-default' }}" aria-labelledby="documents-heading">
                <div class="flex flex-wrap items-center justify-between gap-3 p-card">
                    <div>
                        <h2 id="documents-heading" class="text-h3 font-semibold text-fg">
                            {{ __('tracker.fields.document') }} <span class="text-danger" aria-hidden="true">*</span>
                        </h2>
                        <p class="text-small text-muted">{{ __('tracker.form.document_hint') }}</p>
                        @if ($date !== '' && trim($documentSearch) === '')
                            <p class="text-small text-muted" data-documents-day>{{ __('tracker.form.documents_of_day', ['date' => Format::date(CarbonImmutable::parse($date))]) }}</p>
                        @endif
                        @if ($pickedCount > 1)
                            <p class="mt-1 text-small font-semibold text-fg" data-picked-count>{{ __('tracker.form.picked', ['count' => $pickedCount]) }}</p>
                        @endif
                    </div>
                    <div class="relative w-full md:w-72" x-data x-on:movement-added.window="$nextTick(() => $refs.search.focus())">
                        <x-input-spinner target="documentSearch" />
                        <label for="field-document-search" class="sr-only">{{ __('tracker.form.document_search') }}</label>
                        {{-- Enter searches; it must not save the form. --}}
                        <input
                            id="field-document-search"
                            x-ref="search"
                            type="search"
                            wire:model.live.debounce.300ms="documentSearch"
                            x-on:keydown.enter.prevent
                            placeholder="{{ __('tracker.form.document_search') }}"
                            @disabled($customerId === '' || $storageStatus === '')
                            class="{{ $control }} {{ $ok }} ps-10"
                        >
                    </div>
                </div>

                @if ($customerId === '' || $storageStatus === '')
                    <p class="px-card pb-card text-body text-muted">{{ __('tracker.form.choose_first') }}</p>
                @elseif ($documents === [])
                    <div class="px-card pb-card">
                        @if ($date !== '' && trim($documentSearch) === '')
                            <p class="text-body font-semibold text-fg">{{ __('tracker.form.no_documents_day_title', ['date' => Format::date(CarbonImmutable::parse($date))]) }}</p>
                            <p class="text-body text-muted">{{ __('tracker.form.no_documents_day_body') }}</p>
                        @else
                            <p class="text-body font-semibold text-fg">{{ __('tracker.form.no_documents_title') }}</p>
                            <p class="text-body text-muted">{{ __('tracker.form.no_documents_body') }}</p>
                        @endif
                    </div>
                @else
                    <ul class="flex max-h-72 flex-col divide-y divide-default overflow-y-auto border-t border-default" data-documents>
                        @foreach ($documents as $row)
                            <li wire:key="document-{{ $type }}-{{ $row['id'] }}">
                                <label @class([
                                    'flex min-h-row cursor-pointer flex-wrap items-center gap-x-4 gap-y-1 px-card py-cell-y hover:bg-card-hover',
                                    'bg-brand-soft' => in_array($row['id'], $transactionIds, true),
                                ])>
                                    <input type="checkbox" name="document" value="{{ $row['id'] }}" wire:model.live="transactionIds" class="size-5 shrink-0 rounded border-control text-brand focus:ring-2 focus:ring-brand/40">
                                    <span dir="ltr" class="tabular font-semibold text-fg">{{ $row['reference'] }}</span>
                                    <span class="text-body text-fg">{{ Format::date(CarbonImmutable::parse($row['date'])) }}</span>
                                    @if ($row['other_warehouse_id'])
                                        <span class="text-body text-fg">{{ __($direction === PalletMovementType::IN ? 'tracker.form.from' : 'tracker.form.to', ['warehouse' => $warehouseNames[$row['other_warehouse_id']] ?? '']) }}</span>
                                    @endif
                                    <x-status-badge :code="$row['status']" :type="PalletMovements::look($type)" />
                                </label>
                            </li>
                        @endforeach
                    </ul>
                @endif

                {{-- Why an operation of the day is missing: another movement already counts it. --}}
                @if ($linked !== [] && $customerId !== '' && $storageStatus !== '')
                    <div class="border-t border-default px-card py-3" data-linked>
                        <p class="text-small font-semibold text-muted">{{ __('tracker.form.already_linked', ['storage' => $storages[$storageStatus] ?? $storageStatus]) }}</p>
                        <ul class="mt-1 flex flex-col gap-1">
                            @foreach ($linked as $row)
                                <li wire:key="linked-{{ $row['id'] }}-{{ $row['movement_id'] }}" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-body text-muted">
                                    <span dir="ltr" class="tabular font-semibold">{{ $row['reference'] }}</span>
                                    <a href="{{ PalletMovements::route('show', $row['movement_id']) }}" wire:navigate class="font-semibold text-brand underline-offset-2 hover:underline">
                                        {{ __('tracker.form.in_movement_of', ['date' => Format::date(CarbonImmutable::parse($row['movement_date']))]) }}
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($error('transactionIds'))
                    <p class="px-card py-2 text-body text-danger" role="alert">{{ $error('transactionIds') }}</p>
                @endif
                @foreach ($documentWarnings as $warning)
                    <p class="mx-4 my-3 flex items-center gap-2 rounded-lg border px-3 py-2 text-body font-semibold {{ $notice }}" role="status" data-document-warning>
                        <x-icon name="warning" class="size-4" />
                        {{ $warning }}
                    </p>
                @endforeach
            </section>

            {{-- How much, beside the day's balance as it will be. --}}
            <div class="grid gap-section xl:grid-cols-3">
                <section class="rounded-xl border border-default bg-card p-card shadow-card xl:col-span-2" aria-label="{{ __('tracker.form.quantities') }}">
                    <p class="mb-3 text-small text-muted" data-either-hint><span class="text-danger" aria-hidden="true">*</span> {{ __('tracker.form.pallets_or_boxes_hint') }}</p>
                    {{-- Wrapping, handled-only pallets and overtime open the moment pallets or boxes
                         hold a number, without waiting for the server (which checks again on save). --}}
                    <div
                        class="grid grid-cols-2 gap-x-4 gap-y-3 md:grid-cols-4"
                        x-data="{
                            typed: { pallets: $wire.pallets, looseBoxes: $wire.looseBoxes },
                            init() {
                                this.$watch('$wire.pallets', (value) => this.typed.pallets = value);
                                this.$watch('$wire.looseBoxes', (value) => this.typed.looseBoxes = value);
                            },
                            count(value) { return parseInt(String(value ?? '').replace(/[\s,]/g, ''), 10) || 0 },
                            goods() { return this.count(this.typed.pallets) > 0 || this.count(this.typed.looseBoxes) > 0 },
                        }"
                    >
                        @foreach ($quantities as $field)
                            @php
                                $name = Str::snake($field);
                                $message = $error($field) ?: ($eitherMissing && in_array($field, $either, true) ? __('tracker.errors.pallets_or_boxes') : null);
                                $hint = $field === 'pallets' && $available !== null
                                    ? __('tracker.form.available', ['date' => Format::date(CarbonImmutable::parse($date)), 'pallets' => Format::qty($available)])
                                    : (Lang::has('tracker.hints.'.$name) ? __('tracker.hints.'.$name) : null);
                            @endphp
                            <div wire:key="quantity-{{ $field }}">
                                <label for="field-{{ $field }}" class="mb-1 block text-body font-semibold text-fg">{{ __('tracker.fields.'.$name) }}@if (in_array($field, $either, true)) <span class="text-danger" aria-hidden="true">*</span>@endif</label>
                                <input
                                    id="field-{{ $field }}"
                                    type="text"
                                    inputmode="{{ $field === 'cbm' ? 'decimal' : 'numeric' }}"
                                    dir="ltr"
                                    autocomplete="off"
                                    placeholder="0"
                                    wire:model.live.debounce.300ms="{{ $field }}"
                                    @if (in_array($field, $either, true))
                                        x-on:input="typed.{{ $field }} = $event.target.value"
                                    @endif
                                    @if (in_array($field, $extras, true))
                                        @disabled(! $hasGoods && trim($this->{$field}) === '')
                                        x-bind:disabled="! goods() && String($wire.{{ $field }} ?? '').trim() === ''"
                                    @endif
                                    @if ($message) aria-invalid="true" @endif
                                    @if ($message || $hint) aria-describedby="field-{{ $field }}-help" @endif
                                    class="{{ $control }} {{ $message ? $bad : $ok }} tabular text-end"
                                >
                                @if ($message)
                                    <p id="field-{{ $field }}-help" class="mt-1 text-small text-danger" role="alert">{{ $message }}</p>
                                @elseif ($hint)
                                    <p id="field-{{ $field }}-help" class="mt-1 text-small text-muted">{{ $hint }}</p>
                                @endif
                            </div>
                        @endforeach
                        <div class="col-span-2 md:col-span-4">
                            <x-form.input model="remarks" :label="__('tracker.fields.remarks')" maxlength="{{ PalletLedgerService::REMARKS_MAX }}" />
                        </div>
                    </div>
                </section>

                <section class="rounded-xl border border-default bg-card p-card shadow-card" aria-labelledby="balance-heading" aria-live="polite" data-balance>
                    <h2 id="balance-heading" class="text-h3 font-semibold text-fg">{{ __('tracker.form.balance_heading') }}</h2>
                    @if ($balance === null)
                        <p class="mt-2 text-body text-muted">{{ __('tracker.form.balance_empty') }}</p>
                    @else
                        <p class="text-small text-muted">{{ $storages[$storageStatus] }} · {{ Format::date(CarbonImmutable::parse($date)) }}</p>
                        <dl class="mt-2 divide-y divide-default">
                            @foreach ([
                                'opening' => Format::qty($balance['opening']),
                                'in' => PalletMovements::signed($balance['in'] + max(0, $effect)),
                                'out' => PalletMovements::signed(min(0, $effect) - $balance['out']),
                                ...($balance['adjusted'] === 0 ? [] : ['adjusted' => PalletMovements::signed($balance['adjusted'])]),
                            ] as $key => $value)
                                <div class="flex items-baseline justify-between gap-4 py-cell-y">
                                    <dt class="text-body text-muted">{{ __('tracker.balance.'.$key) }}</dt>
                                    <dd dir="ltr" class="tabular text-body font-semibold text-fg" data-balance-{{ $key }}>{{ $value }}</dd>
                                </div>
                            @endforeach
                            <div class="flex items-baseline justify-between gap-4 py-cell-y">
                                <dt class="text-body font-semibold text-fg">{{ __('tracker.balance.closing') }}</dt>
                                <dd dir="ltr" data-balance-closing @class(['tabular text-h3 font-bold', 'text-danger' => $balance['closing'] + $effect < 0, 'text-fg' => $balance['closing'] + $effect >= 0])>{{ ($balance['closing'] + $effect < 0 ? '-' : '').Format::qty(abs($balance['closing'] + $effect)) }}</dd>
                            </div>
                        </dl>
                        <p class="mt-1 text-small text-muted">{{ __('tracker.form.balance_hint') }}</p>
                    @endif
                </section>
            </div>
        </fieldset>

        {{-- Sticky footer: what is still missing, Cancel, Save and add another, Save. --}}
        <div data-form-footer class="sticky bottom-0 z-20 -mx-page flex flex-col gap-2 border-t border-default bg-card px-page py-2.5 shadow-pop md:flex-row md:flex-wrap md:items-center md:justify-between md:gap-4">
            <p class="min-w-0 truncate text-body text-muted" aria-live="polite" data-form-summary>{{ $valid ? __('tracker.form.ready', ['type' => $types[$type], 'pallets' => PalletMovements::signed($effect)]) : $firstProblem }}</p>
            <div class="flex flex-wrap items-center gap-3">
                <a href="{{ $back }}" wire:navigate class="flex h-control shrink-0 items-center rounded-lg px-4 text-body font-semibold text-link hover:bg-card-hover">
                    {{ __('transactions.form.cancel') }}
                </a>
                @unless ($editing)
                    <x-submit-button target="saveAndAdd" action="saveAndAdd" :disabled="! $valid" variant="outline" icon="add" class="max-md:flex-1">
                        {{ __('tracker.actions.save_add') }}
                    </x-submit-button>
                @endunless
                <x-submit-button target="save" :disabled="! $valid" icon="check" class="min-w-36 max-md:w-full">
                    {{ __('tracker.actions.save') }}
                </x-submit-button>
            </div>
        </div>
    </form>

    <x-confirm-modal :confirm="$confirm" />
</x-leave-guard>
