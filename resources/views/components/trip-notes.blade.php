{{--
    The Delivery notes (or, `transfer`, the Transfers) of a trip: number,
    location (the Order's branch; a Transfer: its To warehouse), status and
    items per storage status ("Frozen: 4 items"), with the trip's total at the
    end. Details page (links, cards on a phone) and print (`print`: plain
    table, no links).
    <x-trip-notes :notes="$trip['notes']" :storage="$trip['storage']" :transfer="$trip['type'] === 'TRANSFER'" />
--}}
@props(['notes', 'storage' => [], 'print' => false, 'transfer' => false])

@php
    $opType = \App\Support\Transactions\TransactionTypes::get($transfer ? 'TRANSFER' : 'OUT');
    $total = \App\Support\Trips\TripNotes::label($storage);
@endphp

<section {{ $attributes->class(['avoid-break' => $print, 'rounded-xl border border-default bg-card shadow-card' => ! $print]) }} aria-labelledby="trip-notes-heading">
    <h2 id="trip-notes-heading" @class(['text-h3 font-semibold', 'px-card pt-card text-fg' => ! $print, 'mb-2' => $print])>
        {{ trans_choice($transfer ? 'trips.details.transfers_heading' : 'trips.details.notes_heading', count($notes), ['count' => count($notes)]) }}
    </h2>

    @if ($notes === [])
        <p @class(['text-body text-muted', 'px-card pb-card pt-2' => ! $print])>{{ __($transfer ? 'trips.details.no_transfers' : 'trips.details.no_notes') }}</p>
    @else
        <div @class(['mt-3' => ! $print, 'print-lines' => $print])>
            <table class="w-full text-table">
                <thead @class(['max-md:hidden' => ! $print])>
                    <tr @class(['border-y border-default text-fg' => ! $print, 'border border-black' => $print])>
                        <th class="px-cell py-cell-y text-start font-semibold">{{ __($transfer ? 'trips.details.transfer_no' : 'trips.details.note_no') }}</th>
                        <th class="px-cell py-cell-y text-start font-semibold">{{ __($transfer ? 'trips.notes.to_warehouse' : 'trips.details.location') }}</th>
                        @unless ($print)
                            <th class="px-cell py-cell-y text-start font-semibold">{{ __('transactions.list.status') }}</th>
                        @endunless
                        <th class="px-cell py-cell-y text-start font-semibold">{{ __('trips.details.items') }}</th>
                    </tr>
                </thead>
                <tbody @class(['divide-y divide-default' => ! $print])>
                    @foreach ($notes as $note)
                        <tr @class(['max-md:flex max-md:flex-wrap max-md:items-center max-md:gap-x-3 max-md:gap-y-1 max-md:px-card max-md:py-3' => ! $print, 'border border-black' => $print])>
                            <td class="px-cell py-cell-y align-top max-md:p-0">
                                @if ($print)
                                    <span dir="ltr" class="tabular font-semibold">{{ $note['reference'] }}</span>
                                @else
                                    <a href="{{ route($transfer ? 'transfer.show' : 'delivery-note.show', ['reference' => $note['reference']]) }}" wire:navigate class="inline-flex min-h-control items-center font-semibold text-link hover:underline">
                                        <span dir="ltr" class="tabular">{{ $note['reference'] }}</span>
                                    </a>
                                @endif
                            </td>
                            <td class="px-cell py-cell-y align-top max-md:p-0">
                                @if ($note['location'])
                                    <bdi>{{ $note['location'] }}</bdi>
                                @else
                                    <span aria-hidden="true">&mdash;</span>
                                @endif
                            </td>
                            @unless ($print)
                                <td class="px-cell py-cell-y align-top max-md:p-0"><x-status-badge :code="$note['status']" :type="$opType" /></td>
                            @endunless
                            <td class="px-cell py-cell-y align-top max-md:w-full max-md:p-0">
                                {{ \App\Support\Trips\TripNotes::label($note['storage']) ?: __('trips.storage.none') }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                @if ($total !== '')
                    <tfoot>
                        <tr @class(['border-t border-default font-semibold text-fg max-md:flex max-md:flex-col max-md:px-card max-md:py-3' => ! $print, 'border border-black font-semibold' => $print])>
                            <td colspan="{{ $print ? 2 : 3 }}" class="px-cell py-cell-y max-md:p-0">{{ __('trips.details.total') }}</td>
                            <td class="px-cell py-cell-y max-md:p-0">{{ $total }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    @endif
</section>
