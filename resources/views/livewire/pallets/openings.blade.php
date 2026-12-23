@use('App\Support\Format')
@use('App\Support\Pallets\PalletMovements')

@php
    $columns = [
        'customer' => ['label' => __('tracker.fields.customer'), 'card' => 'title'],
        ...($manyWarehouses ? ['warehouse' => ['label' => __('tracker.fields.warehouse')]] : []),
        'storage' => ['label' => __('tracker.fields.storage_status')],
        'date' => ['label' => __('tracker.opening.date')],
        'pallets' => ['label' => __('tracker.fields.pallets'), 'align' => 'end'],
        'created_by' => ['label' => __('tracker.opening.set_by'), 'priority' => 2, 'card' => 'hide'],
    ];
    $filtered = $search !== '' || $customer !== '' || $storage !== '' || $dateFrom !== '' || $dateTo !== '';
@endphp

<div class="flex flex-col gap-section">
    <x-page-header :title="__('tracker.opening.list_title')" :subtitle="__('tracker.opening.subtitle')" :back="PalletMovements::route()" :back-label="__('tracker.title')">
        <x-slot:actions>
            <a
                href="{{ PalletMovements::route('opening') }}"
                wire:navigate
                class="flex h-control items-center gap-2 rounded-lg bg-brand px-4 text-body font-semibold text-on-brand shadow-card hover:bg-brand-add-hover focus:outline-none focus:ring-2 focus:ring-brand/40 focus:ring-offset-2 focus:ring-offset-surface"
            >
                <x-icon name="add" />
                {{ __('tracker.opening.title') }}
            </a>
        </x-slot:actions>
    </x-page-header>

    <x-list-card>
        <x-filters-bar
            :warehouses="$warehouses"
            :customers="$customers"
            :storages="$storages"
            dates
            :date-error="$dateError"
            :search-placeholder="__('tracker.opening.search')"
            :columns="$columns"
            list="daily-tracker-opening"
            exportable
        />

        <x-data-table
            :columns="$columns"
            :paginator="$rows"
            :loading="! $rowsLoaded"
            :empty-title="$dateError ? __('feedback.date_order') : ($filtered ? __('transactions.list.no_matches_title') : __('tracker.opening.empty_title'))"
            :empty-body="$dateError ? __('feedback.date_order_hint') : ($filtered ? __('transactions.list.no_matches_body') : __('tracker.opening.empty_body'))"
        >
            <x-slot:empty-action>
                @if ($filtered)
                    <x-empty-action action="resetFilters" icon="filter_alt_off" :label="__('transactions.filters.reset')" />
                @else
                    <x-empty-action :href="PalletMovements::route('opening')" icon="add" :label="__('tracker.opening.title')" primary />
                @endif
            </x-slot:empty-action>

            @foreach ($rows as $row)
                <x-data-table.row wire:key="row-{{ $row['id'] }}" :href="PalletMovements::route('show', $row['id'])" :label="__('transactions.list.open_document', ['reference' => $row['customer']])">
                    <x-data-table.cell col="customer" class="font-semibold text-fg"><bdi>{{ $row['customer'] }}</bdi></x-data-table.cell>
                    @if ($manyWarehouses)
                        <x-data-table.cell col="warehouse" class="text-fg"><bdi>{{ $row['warehouse'] }}</bdi></x-data-table.cell>
                    @endif
                    <x-data-table.cell col="storage" class="whitespace-nowrap text-fg">{{ $row['storage_status'] }}</x-data-table.cell>
                    <x-data-table.cell col="date" class="whitespace-nowrap text-fg">{{ Format::date($row['date']) }}</x-data-table.cell>
                    <x-data-table.cell col="pallets" align="end" class="whitespace-nowrap font-semibold text-fg tabular">{{ ltrim($row['pallets'], '+') }}</x-data-table.cell>
                    <x-data-table.cell col="created_by" class="text-fg"><bdi>{{ $row['created_by'] }}</bdi></x-data-table.cell>
                </x-data-table.row>
            @endforeach
        </x-data-table>
    </x-list-card>
</div>
