@use('App\Support\Format')
@use('App\Support\Trips\Trips')

@php
    // Laid out like the team's trip sheet: one line per Delivery note or
    // Transfer (location, number), the trip's own cells (trip for, delivery
    // date, driver, cost, status, note) spanning its lines. One date only: the
    // delivery date. Tablet: trip for, warehouse and note go. Phone: one card
    // per trip, its notes listed on it. No Customer column: the references
    // carry the customer code.
    $columns = [
        'reference' => ['label' => __('trips.list.trip'), 'card' => 'title'],
        'type' => ['label' => __('trips.fields.type'), 'priority' => 2],
        'location' => ['label' => __('trips.list.location'), 'card' => 'hide'],
        'date' => ['label' => __('trips.fields.date'), 'card' => 'lead'],
        ...($manyWarehouses ? ['warehouse' => ['label' => __('trips.fields.warehouse'), 'priority' => 2, 'card' => 'hide']] : []),
        'driver' => ['label' => __('trips.fields.driver')],
        'cost' => ['label' => __('trips.fields.cost'), 'align' => 'end'],
        'note_no' => ['label' => __('trips.list.note_no'), 'card' => 'hide'],
        'payment' => ['label' => __('trips.list.status'), 'card' => 'badge'],
        'note' => ['label' => __('trips.fields.note'), 'priority' => 2],
    ];
    $filtered = $search !== '' || $customer !== '' || $type !== '' || $driver !== '' || $status !== '' || $dateFrom !== '' || $dateTo !== '';
@endphp

<div class="flex flex-col gap-section">
    <x-page-header icon="local_shipping" :title="__('trips.title')" :subtitle="__('trips.subtitle')">
        @if ($canCreate)
            <x-slot:actions>
                <a
                    href="{{ Trips::route('create') }}"
                    wire:navigate
                    class="flex h-control items-center gap-2 rounded-lg bg-brand px-4 text-body font-semibold text-on-brand shadow-card hover:bg-brand-add-hover focus:outline-none focus:ring-2 focus:ring-brand/40 focus:ring-offset-2 focus:ring-offset-surface"
                >
                    <x-icon name="add" />
                    {{ __('trips.new') }}
                </a>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-list-card>
        <x-status-tabs :tabs="$tabs" :current="$status" />

        <x-filters-bar
            :warehouses="$warehouses"
            :customers="$customers"
            :trip-types="$tripTypes"
            :drivers="$drivers"
            dates
            :date-error="$dateError"
            :date-from-label="__('trips.filters.delivery_from')"
            :date-to-label="__('trips.filters.delivery_to')"
            :search-placeholder="__('trips.filters.search_placeholder')"
            :columns="$columns"
            list="trips"
            exportable
        />

        <x-data-table
            :columns="$columns"
            :paginator="$rows"
            :loading="! $rowsLoaded"
            :footer="$totalCost === null ? null : ['label' => trans_choice('trips.list.footer', $rows->total(), ['count' => Format::qty($rows->total())]), 'cells' => ['cost' => $totalCost]]"
            :empty-title="$dateError ? __('feedback.date_order') : ($filtered ? __('transactions.list.no_matches_title') : __('trips.list.empty_title'))"
            :empty-body="$dateError ? __('feedback.date_order_hint') : ($filtered ? __('transactions.list.no_matches_body') : __('trips.list.empty_body'))"
        >
            <x-slot:empty-action>
                @if ($filtered)
                    <x-empty-action action="resetFilters" icon="filter_alt_off" :label="__('transactions.filters.reset')" />
                @elseif ($canCreate)
                    <x-empty-action :href="Trips::route('create')" icon="add" :label="__('trips.new')" primary />
                @endif
            </x-slot:empty-action>

            @foreach ($rows as $row)
                @php
                    $lines = $row['notes'] === [] ? [null] : $row['notes'];
                    $span = count($lines);
                    $href = Trips::route('show', $row['reference']);
                @endphp
                @foreach ($lines as $index => $line)
                    <x-data-table.row wire:key="row-{{ $row['reference'] }}-{{ $index }}" :href="$href" :label="__('transactions.list.open_document', ['reference' => $row['reference']])" :continued="$index > 0" :data-stripe="$loop->parent->even ? 'on' : 'off'" :class="$index === 0 && ! $loop->parent->first ? 'md:border-t-2 md:border-t-control' : null">
                        @if ($index === 0)
                            <x-data-table.cell col="reference" :rowspan="$span > 1 ? $span : null" class="whitespace-nowrap"><span dir="ltr" class="tabular font-semibold text-fg">{{ $row['reference'] }}</span></x-data-table.cell>
                        @else
                            {{-- Keeps the next cell from taking the first column's edge padding. --}}
                            <td hidden></td>
                        @endif
                        @if ($index === 0)
                            <x-data-table.cell col="type" :rowspan="$span > 1 ? $span : null" class="whitespace-nowrap text-fg">{{ Trips::typeLabel($row['type']) }}</x-data-table.cell>
                        @endif
                        <x-data-table.cell col="location" class="text-fg"><bdi>{{ $line['location'] ?? '' }}</bdi></x-data-table.cell>
                        @if ($index === 0)
                            <x-data-table.cell col="date" :rowspan="$span > 1 ? $span : null" class="whitespace-nowrap font-semibold text-fg">{{ Format::date($row['date']) }}</x-data-table.cell>
                            @if ($manyWarehouses)
                                <x-data-table.cell col="warehouse" :rowspan="$span > 1 ? $span : null" class="text-fg"><bdi>{{ $row['warehouse'] }}</bdi></x-data-table.cell>
                            @endif
                            <x-data-table.cell col="driver" :rowspan="$span > 1 ? $span : null" class="font-semibold text-fg"><bdi>{{ $row['driver'] }}</bdi></x-data-table.cell>
                            <x-data-table.cell col="cost" :rowspan="$span > 1 ? $span : null" align="end" class="whitespace-nowrap font-semibold text-fg tabular">{{ $row['cost'] }}</x-data-table.cell>
                        @endif
                        <x-data-table.cell col="note_no" class="whitespace-nowrap">
                            @if ($line !== null)
                                <span dir="ltr" class="tabular text-fg">{{ $line['reference'] }}</span>
                            @endif
                        </x-data-table.cell>
                        @if ($index === 0)
                            <x-data-table.cell col="payment" :rowspan="$span > 1 ? $span : null"><x-badge :tone="Trips::paymentTone($row['payment_status'])">{{ Trips::paymentLabel($row['payment_status']) }}</x-badge></x-data-table.cell>
                            <x-data-table.cell col="note" :rowspan="$span > 1 ? $span : null" class="text-fg"><bdi>{{ $row['note'] ?? '' }}</bdi></x-data-table.cell>
                            {{-- Phone card only: the trip's notes, one per line. Not a column, so not exported. --}}
                            @if ($row['notes'] !== [])
                                <td data-label="{{ __('trips.list.notes') }}" class="md:hidden">
                                    <span class="flex flex-col items-end gap-0.5 text-end">
                                        @foreach ($row['notes'] as $note)
                                            <span class="text-fg"><span dir="ltr" class="tabular">{{ $note['reference'] }}</span>@if ($note['location']) · <bdi>{{ $note['location'] }}</bdi>@endif</span>
                                        @endforeach
                                    </span>
                                </td>
                            @endif
                        @endif
                    </x-data-table.row>
                @endforeach
            @endforeach
        </x-data-table>
    </x-list-card>
</div>
