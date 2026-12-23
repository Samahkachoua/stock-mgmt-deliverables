@use('App\Support\Format')
@use('App\Support\Pallets\PalletMonths')
@use('App\Support\Pallets\PalletMovements')

@php
    $columns = [
        'month' => ['label' => __('tracker.months.month'), 'card' => 'title'],
        'entries' => ['label' => __('tracker.movements'), 'align' => 'end'],
        'state' => ['label' => __('tracker.months.state'), 'card' => 'badge'],
        'closed' => ['label' => __('tracker.months.closed_by')],
        'action' => ['label' => ''],
    ];
    $tones = [PalletMonths::RUNNING => 'transit', PalletMonths::OPEN => 'pending', PalletMonths::CLOSED => 'completed'];
@endphp

<div class="flex flex-col gap-section">
    <x-page-header
        :title="__('tracker.months.title')"
        :subtitle="__('tracker.months.subtitle')"
        :back="PalletMovements::route()"
        :back-label="__('tracker.title')"
    />

    <x-list-card>
        <div data-list-toolbar class="flex flex-wrap items-end gap-3 print:hidden">
            @if (count($warehouses) > 1)
                <div class="w-full md:max-w-sm md:flex-1">
                    <x-form.select model="warehouse" :label="__('tracker.fields.warehouse')" :options="$warehouses" />
                </div>
            @endif
            <x-per-page class="ms-auto" />
        </div>

        <x-data-table :columns="$columns" :paginator="$rows" loading-target="warehouse, perPage, gotoPage, nextPage, previousPage" :empty-title="__('tracker.months.empty_title')" :empty-body="__('tracker.months.empty_body')">
            @foreach ($rows as $row)
                @php($key = $row['month']->toDateString())
                <x-data-table.row wire:key="month-{{ $key }}" :label="Format::month($row['month'])">
                    <x-data-table.cell col="month" class="whitespace-nowrap font-semibold text-fg">{{ Format::month($row['month']) }}</x-data-table.cell>
                    <x-data-table.cell col="entries" align="end" class="text-fg tabular">{{ Format::qty($row['entries']) }}</x-data-table.cell>
                    <x-data-table.cell col="state"><x-badge :tone="$tones[$row['state']]">{{ __('tracker.months.states.'.$row['state']) }}</x-badge></x-data-table.cell>
                    <x-data-table.cell col="closed" class="text-fg">
                        @if ($row['closed_by'])
                            <bdi>{{ $row['closed_by'] }}</bdi> · {{ Format::dateTime($row['closed_at']) }}
                        @elseif ($row['reopened'])
                            <span class="text-muted">{{ __('tracker.months.reopened', ['name' => $row['reopened']['by'], 'date' => Format::dateTime($row['reopened']['at']), 'reason' => $row['reopened']['reason']]) }}</span>
                        @endif
                    </x-data-table.cell>
                    <x-data-table.cell col="action" align="end">
                        @if ($row['closable'])
                            <button type="button" wire:click="askClose('{{ $key }}')" class="inline-flex h-control items-center gap-2 whitespace-nowrap rounded-lg bg-brand px-4 text-body font-semibold text-on-brand hover:bg-brand-hover">
                                <x-busy-icon name="lock" target="askClose" class="size-4" />
                                {{ __('tracker.months.close') }}
                            </button>
                        @elseif ($row['reopenable'] && $canReopen)
                            <button type="button" wire:click="askReopen('{{ $key }}')" class="inline-flex h-control items-center gap-2 whitespace-nowrap rounded-lg border border-control bg-card px-4 text-body font-semibold text-link hover:bg-card-hover">
                                <x-busy-icon name="history" target="askReopen" class="size-4 text-muted" />
                                {{ __('tracker.months.reopen') }}
                            </button>
                        @endif
                    </x-data-table.cell>
                </x-data-table.row>
            @endforeach
        </x-data-table>
    </x-list-card>

    <x-confirm-modal :confirm="$confirm" />
</div>
