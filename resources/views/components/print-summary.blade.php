{{--
    Header card of a printed operation or draft, above its lines:
    customer (large) and number at the start; branch, warehouse and date with
    their icons at the end; the type's other facts in two columns below.
    <x-print-summary :rows="Documents::summary($ui, $document, print: true)" :reference="..." />
    Rows come from the summary builders: `key => 'customer'` is the customer,
    `key => 'source'` (the Order of a delivery note) goes under the number,
    rows with an `icon` go beside it; empty values are skipped.
--}}
@props(['rows', 'reference' => null])

@php
    $filled = collect($rows)->filter(fn ($row) => filled($row['value']));
    $customer = $filled->firstWhere('key', 'customer');
    $source = $filled->firstWhere('key', 'source');
    // Same order as the design: place, warehouse, date.
    $order = ['location_on' => 0, 'warehouse' => 1, 'calendar_today' => 2];
    $facts = $filled->filter(fn ($row) => ($row['icon'] ?? null) !== null)
        ->sortBy(fn ($row) => $order[$row['icon']] ?? 9)->values();
    $details = $filled->reject(fn ($row) => in_array($row['key'] ?? null, ['customer', 'source'], true) || ($row['icon'] ?? null) !== null)->values();
@endphp

<section {{ $attributes->class('print-summary avoid-break flex flex-col gap-3 rounded-none px-5 py-4') }}>
    <div class="grid grid-cols-2 gap-8">
        <div class="flex min-w-0 flex-col gap-1">
            @if ($customer)
                <bdi class="self-start text-h3 font-bold">{{ $customer['value'] }}</bdi>
            @endif
            @if ($reference)
                <span dir="ltr" class="print-accent tabular self-start text-body">{{ $reference }}</span>
            @endif
            @if ($source)
                <div class="flex items-baseline gap-2">
                    <span class="shrink-0 text-small font-semibold">{{ $source['label'] }}:</span>
                    <span dir="ltr" class="tabular min-w-0 break-words">{{ $source['value'] }}</span>
                </div>
            @endif
        </div>
        <ul class="flex min-w-0 flex-col gap-2">
            @foreach ($facts as $row)
                <li class="flex items-center gap-3">
                    <x-icon :name="$row['icon']" class="print-icon size-5" />
                    <span class="sr-only">{{ $row['label'] }}:</span>
                    <bdi class="min-w-0 break-words text-body font-semibold">{{ $row['value'] }}</bdi>
                </li>
            @endforeach
        </ul>
    </div>

    @if ($details->isNotEmpty())
        <dl class="grid grid-cols-2 gap-x-8 print-summary-details pt-2">
            @foreach ($details as $row)
                <div class="flex items-baseline gap-2 py-0.5">
                    <dt class="shrink-0 text-small font-semibold">{{ $row['label'] }}:</dt>
                    <dd class="min-w-0 break-words">
                        @if ($row['ltr'] ?? false)
                            <span dir="ltr" class="tabular">{{ $row['value'] }}</span>
                        @else
                            <bdi>{{ $row['value'] }}</bdi>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
    @endif
</section>
