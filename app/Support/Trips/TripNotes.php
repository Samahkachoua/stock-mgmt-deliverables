<?php

namespace App\Support\Trips;

use App\Models\Trip;
use App\Support\Format;
use App\Support\StorageStatuses;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The Delivery notes or Transfers of trips ("notes" here for both): which
 * ones may go on a trip, the ones on it,
 * and how many items of each storage status they carry ("Frozen: 4 items ·
 * Ambient: 5 items"). One place for the form, the details page, the print and
 * TripService.
 *
 * @phpstan-type NoteRow array{id: string, reference: string, type: string, location: string|null, status: string, storage: array<string, int>}
 */
final class TripNotes
{
    /** Notes a trip may take: Dispatched or Delivered (POSTED); for a transfer In transit or Received. */
    public const STATUSES = ['DISPATCHED', 'POSTED'];

    /** Key of the items without a storage status in storage(). */
    public const NOT_SET = '';

    /**
     * The notes the form lists: the customer's Delivery notes (or Transfers,
     * $tripType) leaving that warehouse dated $date, Dispatched / In transit
     * or Delivered / Received and on no trip, plus those already on $tripId
     * (whatever their status now), by reference. A Transfer's location is its
     * To warehouse, a Delivery note's the Order's branch.
     *
     * @return list<NoteRow>
     */
    public static function candidates(string $customerId, string $warehouseId, string $date, ?string $tripId = null, string $tripType = Trip::DELIVERY): array
    {
        $rows = self::base()
            ->where('t.transaction_type', Trip::TRANSACTION_TYPES[$tripType] ?? Trip::TRANSACTION_TYPES[Trip::DELIVERY])
            ->where('t.customer_id', $customerId)
            ->where('t.warehouse_id', $warehouseId)
            ->whereDate('t.document_date', $date)
            ->where(fn ($query) => $query
                ->where(fn ($free) => $free
                    ->whereIn('t.status', self::STATUSES)
                    ->whereNotExists(fn ($taken) => $taken->from('trip_note as tn')
                        ->whereColumn('tn.transaction_id', 't.id')
                        ->whereNull('tn.released_at')))
                ->when($tripId !== null, fn ($own) => $own->orWhereExists(fn ($on) => $on->from('trip_note as tn')
                    ->whereColumn('tn.transaction_id', 't.id')
                    ->whereNull('tn.released_at')
                    ->where('tn.trip_id', $tripId))))
            ->get();

        return self::rows($rows);
    }

    /**
     * The notes on a trip now, by reference.
     *
     * @return list<NoteRow>
     */
    public static function onTrip(string $tripId): array
    {
        return self::rows(self::base()
            ->join('trip_note as tn', fn ($join) => $join->on('tn.transaction_id', '=', 't.id')->whereNull('tn.released_at'))
            ->where('tn.trip_id', $tripId)
            ->get());
    }

    /**
     * The trip a Delivery note or Transfer is on: [id, reference], or null.
     *
     * @return array{id: string, reference: string}|null
     */
    public static function tripOf(string $transactionId): ?array
    {
        $trip = DB::table('trip_note as tn')
            ->join('trip as tr', 'tr.id', '=', 'tn.trip_id')
            ->where('tn.transaction_id', $transactionId)
            ->whereNull('tn.released_at')
            ->first(['tr.id', 'tr.doc_no']);

        return $trip === null ? null : ['id' => (string) $trip->id, 'reference' => (string) $trip->doc_no];
    }

    /**
     * Items (distinct, services left out) per storage status over the given
     * notes, in the statuses' display order, "Not set" last; only statuses
     * that occur.
     *
     * @param  list<string>  $noteIds
     * @return array<string, int> storage status code (NOT_SET for none) => items
     */
    public static function storage(array $noteIds): array
    {
        if ($noteIds === []) {
            return [];
        }

        $counts = DB::table('stock_transaction_line as l')
            ->join('product as p', 'p.id', '=', 'l.product_id')
            ->whereIn('l.transaction_id', $noteIds)
            ->where('p.is_service', false)
            ->groupBy('p.storage_status')
            ->selectRaw('p.storage_status, COUNT(DISTINCT l.product_id) AS items')
            ->pluck('items', 'storage_status')
            ->all();

        return self::ordered($counts);
    }

    /**
     * "Frozen: 4 items · Ambient: 5 items"; empty when there is nothing.
     *
     * @param  array<string, int>  $storage
     */
    public static function label(array $storage): string
    {
        return implode(' · ', self::parts($storage));
    }

    /**
     * ["Frozen: 4 items", "Ambient: 5 items"], for chips.
     *
     * @param  array<string, int>  $storage
     * @return list<string>
     */
    public static function parts(array $storage): array
    {
        $parts = [];

        foreach ($storage as $code => $items) {
            $parts[] = trans_choice('trips.storage.count', $items, [
                'status' => $code === self::NOT_SET ? __('trips.storage.not_set') : (string) StorageStatuses::name((string) $code),
                'count' => Format::qty($items),
            ]);
        }

        return $parts;
    }

    private static function base(): Builder
    {
        return DB::table('stock_transaction as t')
            ->leftJoin('customer_branch as b', 'b.id', '=', 't.customer_branch_id')
            ->leftJoin('warehouse as tw', 'tw.id', '=', 't.to_warehouse_id')
            ->whereIn('t.transaction_type', Trip::TRANSACTION_TYPES)
            ->orderBy('t.doc_no')
            ->orderBy('t.id')
            ->select(['t.id', 't.doc_no', 't.status', 't.transaction_type'])
            // A Delivery note: its Order's branch; a Transfer: where it goes.
            ->selectRaw('COALESCE(b.name, tw.name) AS location');
    }

    /**
     * @param  iterable<object>  $notes
     * @return list<NoteRow>
     */
    private static function rows(iterable $notes): array
    {
        $notes = collect($notes);

        if ($notes->isEmpty()) {
            return [];
        }

        $counts = [];

        DB::table('stock_transaction_line as l')
            ->join('product as p', 'p.id', '=', 'l.product_id')
            ->whereIn('l.transaction_id', $notes->pluck('id')->all())
            ->where('p.is_service', false)
            ->groupBy('l.transaction_id', 'p.storage_status')
            ->selectRaw('l.transaction_id, p.storage_status, COUNT(DISTINCT l.product_id) AS items')
            ->get()
            ->each(function ($row) use (&$counts) {
                $counts[(string) $row->transaction_id][(string) ($row->storage_status ?? self::NOT_SET)] = (int) $row->items;
            });

        return $notes->map(fn ($note) => [
            'id' => (string) $note->id,
            'reference' => (string) $note->doc_no,
            'type' => (string) $note->transaction_type,
            'location' => $note->location === null ? null : (string) $note->location,
            'status' => (string) $note->status,
            'storage' => self::ordered($counts[(string) $note->id] ?? []),
        ])->values()->all();
    }

    /**
     * @param  array<array-key, int|string>  $counts  storage status (null/'' for none) => items
     * @return array<string, int>
     */
    private static function ordered(array $counts): array
    {
        $ordered = [];

        foreach (array_keys(StorageStatuses::all()) as $code) {
            if (isset($counts[$code]) && (int) $counts[$code] > 0) {
                $ordered[$code] = (int) $counts[$code];
            }
        }

        if ((int) ($counts[self::NOT_SET] ?? 0) > 0) {
            $ordered[self::NOT_SET] = (int) $counts[self::NOT_SET];
        }

        return $ordered;
    }
}
