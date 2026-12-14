<x-settings.layout>
    <div class="flex flex-col gap-section">
        <x-master-data.header
            :heading="__('settings.storage_emails.heading')"
            :description="__('settings.storage_emails.description')"
            :add-label="__('settings.storage_emails.add')"
            :editing="$editing"
        />

        @if ($editing !== null)
            <x-master-data.editor :heading="$editing === '' ? __('settings.storage_emails.new_heading') : __('settings.storage_emails.edit_heading', ['name' => $form['email']])">
                {{-- An email stays with the customer it was created for. --}}
                <x-form.select
                    model="form.customer_id"
                    :label="__('settings.storage_emails.customer')"
                    :options="['' => __('settings.storage_emails.choose_customer')] + $customers"
                    :hint="$editing === '' ? null : __('settings.storage_emails.customer_fixed_hint')"
                    :disabled="$editing !== ''"
                    required
                />
                <x-form.input model="form.email" type="email" :label="__('settings.storage_emails.email')" :hint="__('settings.storage_emails.email_hint')" ltr required autofocus autocomplete="email" maxlength="320" />
                <x-slot:after>
                    <fieldset class="mt-4" @error('form.storage_statuses*') aria-invalid="true" @enderror>
                        <legend class="text-body font-semibold text-fg">{{ __('settings.storage_emails.statuses') }} <span class="text-danger" aria-hidden="true">*</span></legend>
                        <p class="mt-0.5 text-body text-muted">{{ __('settings.storage_emails.statuses_hint') }}</p>
                        <div class="mt-2 grid gap-x-4 rounded-lg border bg-card px-3 py-1 sm:grid-cols-2 xl:grid-cols-3 @error('form.storage_statuses*') border-danger @else border-control @enderror">
                            @foreach ($statuses as $code => $label)
                                <label wire:key="status-{{ $code }}" class="flex min-h-control cursor-pointer items-center gap-3">
                                    <input type="checkbox" wire:model.live="form.storage_statuses" value="{{ $code }}" class="size-5 shrink-0 rounded border-control accent-brand">
                                    <span class="text-body text-fg">{{ $label }}</span>
                                </label>
                            @endforeach
                        </div>
                        @error('form.storage_statuses')
                            <p class="mt-1 text-body text-danger" role="alert">{{ $message }}</p>
                        @enderror
                        @error('form.storage_statuses.*')
                            <p class="mt-1 text-body text-danger" role="alert">{{ $message }}</p>
                        @enderror
                    </fieldset>
                    <x-form.toggle class="mt-4" model="form.active" :label="__('settings.storage_emails.in_use')" :hint="__('settings.storage_emails.in_use_hint')" />
                </x-slot:after>
            </x-master-data.editor>
        @endif

        @php
            $columns = [
                'email' => ['label' => __('settings.storage_emails.email'), 'card' => 'title'],
                'customer' => ['label' => __('settings.storage_emails.customer'), 'card' => 'lead'],
                'statuses' => ['label' => __('settings.storage_emails.statuses')],
                'status' => ['label' => __('settings.status'), 'card' => 'badge'],
            ];
        @endphp

        <x-filters-bar :search-placeholder="__('settings.storage_emails.search')" :columns="$columns" list="settings-storage-emails" exportable />

        <x-data-table
            :columns="$columns"
            :paginator="$rows"
            :loading="! $rowsLoaded"
            loading-target="search, resetFilters, gotoPage, nextPage, previousPage, loadRows, save"
            :empty-title="$search !== '' ? __('transactions.list.no_matches_title') : __('settings.storage_emails.empty_title')"
            :empty-body="$search !== '' ? __('transactions.list.no_matches_body') : __('settings.storage_emails.empty')"
        >
            <x-slot:empty-action>
                @if ($search !== '')
                    <x-empty-action action="resetFilters" icon="filter_alt_off" :label="__('transactions.filters.reset')" />
                @else
                    <x-empty-action action="add" icon="add" :label="__('settings.storage_emails.add')" primary />
                @endif
            </x-slot:empty-action>
            @foreach ($rows as $row)
                <x-data-table.row wire:key="storage-email-{{ $row->id }}" :action="'edit(\''.$row->id.'\')'" :label="__('settings.edit').' '.$row->email">
                    <x-data-table.cell col="email"><span dir="ltr" class="break-all font-semibold text-fg">{{ $row->email }}</span></x-data-table.cell>
                    <x-data-table.cell col="customer" class="text-fg"><bdi>{{ $row->customer?->name }}</bdi></x-data-table.cell>
                    <x-data-table.cell col="statuses" class="text-fg">
                        <div class="flex flex-wrap gap-1">
                            @foreach ($row->storage_statuses as $code)
                                <span class="rounded bg-card-hover px-1.5 py-0.5 text-small font-semibold text-muted">{{ \App\Support\StorageStatuses::name($code) ?? $code }}</span>
                            @endforeach
                        </div>
                    </x-data-table.cell>
                    <x-data-table.cell col="status"><x-master-data.active-badge :active="$row->active" /></x-data-table.cell>
                </x-data-table.row>
            @endforeach
        </x-data-table>
    </div>

    <x-confirm-modal :confirm="$confirm" />
</x-settings.layout>
