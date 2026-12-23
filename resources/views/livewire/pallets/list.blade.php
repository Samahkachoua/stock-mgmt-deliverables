@use('App\Support\Format')
@use('App\Support\Pallets\PalletMovements')

@php
    // Unlike the operation lists it has a Customer column: an Opening or an
    // adjustment has no operation number to carry the customer code.
    $columns = [
        'date' => ['label' => __('tracker.fields.date'), 'card' => 'lead'],
        'type' => ['label' => __('tracker.fields.type'), 'card' => 'title'],
        'document' => ['label' => __('tracker.fields.document')],
        'customer' => ['label' => __('tracker.fields.customer')],
        ...($manyWarehouses ? ['warehouse' => ['label' => __('tracker.fields.warehouse'), 'priority' => 2]] : []),
        'storage' => ['label' => __('tracker.fields.storage_status')],
        'pallets' => ['label' => __('tracker.fields.pallets'), 'align' => 'end'],
        'boxes' => ['label' => __('tracker.fields.loose_boxes'), 'align' => 'end', 'priority' => 2],
        'created_by' => ['label' => __('tracker.fields.created_by'), 'priority' => 2, 'card' => 'hide'],
    ];
    $filtered = $search !== '' || $customer !== '' || $type !== '' || $storage !== '' || $dateFrom !== '' || $dateTo !== '';
@endphp

<div class="flex flex-col gap-section">
    <x-page-header :title="__('tracker.title')" :subtitle="__('tracker.subtitle')">
        @if ($canCreate)
            <x-slot:actions>
                <a
                    href="{{ PalletMovements::route('create') }}"
                    wire:navigate
                    class="flex h-control items-center gap-2 rounded-lg bg-brand px-4 text-body font-semibold text-on-brand shadow-card hover:bg-brand-add-hover focus:outline-none focus:ring-2 focus:ring-brand/40 focus:ring-offset-2 focus:ring-offset-surface"
                >
                    <x-icon name="add" />
                    {{ __('tracker.new') }}
                </a>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-list-card>
        <x-filters-bar
            :warehouses="$warehouses"
            :customers="$customers"
            :movement-types="$types"
            :storages="$storages"
            dates
            :date-error="$dateError"
            :search-placeholder="__('tracker.filters.search_placeholder')"
            :columns="$columns"
            list="daily-tracker"
            exportable
        />

        <x-data-table
            :columns="$columns"
            :paginator="$rows"
            :loading="! $rowsLoaded"
            :empty-title="$dateError ? __('feedback.date_order') : ($filtered ? __('transactions.list.no_matches_title') : __('tracker.list.empty_title'))"
            :empty-body="$dateError ? __('feedback.date_order_hint') : ($filtered ? __('transactions.list.no_matches_body') : __('tracker.list.empty_body'))"
        >
            <x-slot:empty-action>
                @if ($filtered)
                    <x-empty-action action="resetFilters" icon="filter_alt_off" :label="__('transactions.filters.reset')" />
                @elseif ($canOpen)
                    {{-- The first thing to do: nothing can be added before an opening. --}}
                    <x-empty-action :href="PalletMovements::route('opening')" icon="add" :label="__('tracker.opening.title')" primary />
                @elseif ($canCreate)
                    <x-empty-action :href="PalletMovements::route('create')" icon="add" :label="__('tracker.new')" primary />
                @endif
            </x-slot:empty-action>

            @foreach ($rows as $row)
                @php($look = PalletMovements::look($row['type']))
                <x-data-table.row wire:key="row-{{ $row['id'] }}" :href="PalletMovements::route('show', $row['id'])" :label="__('transactions.list.open_document', ['reference' => PalletMovements::typeLabel($row['type']).' '.$row['reference']])">
                    <x-data-table.cell col="date" class="whitespace-nowrap font-semibold text-fg">{{ Format::date($row['date']) }}</x-data-table.cell>
                    <x-data-table.cell col="type" class="whitespace-nowrap text-fg">
                        <span class="inline-flex items-center gap-2">
                            <x-icon :name="$look->icon()" :class="'size-4 '.$look->colours()['icon']" />
                            {{ PalletMovements::typeLabel($row['type']) }}
                        </span>
                    </x-data-table.cell>
                    <x-data-table.cell col="document" class="whitespace-nowrap"><span dir="ltr" class="tabular text-fg">{{ $row['reference'] ?? '—' }}</span></x-data-table.cell>
                    <x-data-table.cell col="customer" class="text-fg"><bdi>{{ $row['customer'] }}</bdi></x-data-table.cell>
                    @if ($manyWarehouses)
                        <x-data-table.cell col="warehouse" class="text-fg"><bdi>{{ $row['warehouse'] }}</bdi></x-data-table.cell>
                    @endif
                    <x-data-table.cell col="storage" class="whitespace-nowrap text-fg">{{ $row['storage_status'] }}</x-data-table.cell>
                    <x-data-table.cell col="pallets" align="end" class="whitespace-nowrap font-semibold text-fg"><span dir="ltr" class="tabular">{{ $row['pallets'] }}</span></x-data-table.cell>
                    <x-data-table.cell col="boxes" align="end" class="whitespace-nowrap text-fg"><span dir="ltr" class="tabular">{{ $row['boxes'] }}</span></x-data-table.cell>
                    <x-data-table.cell col="created_by" class="text-fg"><bdi>{{ $row['created_by'] }}</bdi></x-data-table.cell>
                </x-data-table.row>
            @endforeach
        </x-data-table>
    </x-list-card>
</div>
