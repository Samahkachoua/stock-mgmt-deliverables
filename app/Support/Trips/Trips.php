<?php

namespace App\Support\Trips;

use App\Models\Trip;
use App\Support\CompanyTime;
use App\Support\DateRange;
use App\Support\Format;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Trips as the pages show them: the list's rows, one trip with its notes,
 * summary and activity. Always through the Trip model, so the user's
 * warehouses and customer limit what is found.
 *
 * @phpstan-type TripNoteRow array{reference: string, location: string|null}
 * @phpstan-type TripRow array{id: string, reference: string, type: string, date: CarbonImmutable, driver: string, notes: list<TripNoteRow>, cost: string, payment_status: string, note: string|null, created_by: string, warehouse: string}
 */
final class Trips
{
    /** The list, details, edit and print routes. */
    public static function route(string $name = '', ?string $reference = null): string
    {
        return route($name === '' ? 'trips' : 'trips.'.$name, $reference === null ? [] : ['reference' => $reference]);
    }

    /** "Paid" / "Not paid". */
    public static function paymentLabel(string $status): string
    {
        return __('trips.payment.'.strtolower($status));
    }

    /**
     * @return array<string, string> payment status => label, in order
     */
    public static function paymentOptions(): array
    {
        return collect(Trip::PAYMENT_STATUSES)->mapWithKeys(fn (string $status) => [$status => self::paymentLabel($status)])->all();
    }

    /** "Delivery notes" / "Transfers": what a trip carries. */
    public static function typeLabel(string $type): string
    {
        return __('trips.types.'.strtolower($type));
    }

    /**
     * @return array<string, string> trip type => label, in order
     */
    public static function typeOptions(): array
    {
        return collect(Trip::TYPES)->mapWithKeys(fn (string $type) => [$type => self::typeLabel($type)])->all();
    }

    /** Badge tone (config('ui.badges')): Paid green, Not paid amber. */
    public static function paymentTone(string $status): string
    {
        return $status === Trip::PAID ? 'completed' : 'pending';
    }

    /**
     * One page of trips, newest delivery date first.
     *
     * @param  array{search?: string, customer?: string, warehouse?: string, driver?: string, type?: string, status?: string, dates?: DateRange}  $filters
     * @return LengthAwarePaginator<int, TripRow>
     */
    public static function page(array $filters, int $perPage, int $page): LengthAwarePaginator
    {
        $trips = self::filtered($filters)
            ->select([
                'trip.*',
                'driver.name as driver_name',
                'warehouse.name as warehouse_name',
                'app_user.full_name as creator_name',
            ])
            ->orderByDesc('trip.trip_date')
            ->orderByDesc('trip.created_at')
            // Unique last key: rows never repeat or go missing between pages.
            ->orderByDesc('trip.id')
            ->paginate($perPage, page: $page);

        $notes = self::listNotes(array_map(fn (Trip $trip) => (string) $trip->id, $trips->items()));

        return $trips->through(fn (Trip $row) => [
            'id' => (string) $row->id,
            'reference' => (string) $row->doc_no,
            'type' => (string) $row->trip_type,
            'date' => CarbonImmutable::parse($row->trip_date),
            'driver' => (string) $row->getAttribute('driver_name'),
            'notes' => $notes[(string) $row->id] ?? [],
            'cost' => Format::amount($row->cost),
            'payment_status' => (string) $row->payment_status,
            'note' => $row->note === null || $row->note === '' ? null : (string) $row->note,
            'created_by' => (string) $row->getAttribute('creator_name'),
            'warehouse' => (string) $row->getAttribute('warehouse_name'),
        ]);
    }

    /**
     * The list's line per Delivery note or Transfer, like the team's trip
     * sheet: its location (a Delivery note: the Order's branch; a Transfer:
     * the warehouse it goes to) and number.
     *
     * @param  list<string>  $tripIds
     * @return array<string, list<TripNoteRow>> trip id => its notes, by number
     */
    private static function listNotes(array $tripIds): array
    {
        if ($tripIds === []) {
            return [];
        }

        $notes = [];

        DB::table('trip_note as tn')
            ->join('stock_transaction as t', 't.id', '=', 'tn.transaction_id')
            ->leftJoin('customer_branch as b', 'b.id', '=', 't.customer_branch_id')
            ->leftJoin('warehouse as tw', 'tw.id', '=', 't.to_warehouse_id')
            ->whereIn('tn.trip_id', $tripIds)
            ->whereNull('tn.released_at')
            ->orderBy('t.doc_no')
            ->orderBy('t.id')
            ->select(['tn.trip_id', 't.doc_no'])
            ->selectRaw('COALESCE(b.name, tw.name) AS location')
            ->get()
            ->each(function ($note) use (&$notes) {
                $notes[(string) $note->trip_id][] = [
                    'reference' => (string) $note->doc_no,
                    'location' => $note->location === null ? null : (string) $note->location,
                ];
            });

        return $notes;
    }

    /**
     * The list footer: total cost of every trip matching the filters (all pages).
     *
     * @param  array{search?: string, customer?: string, warehouse?: string, driver?: string, type?: string, status?: string, dates?: DateRange}  $filters
     */
    public static function totalCost(array $filters): string
    {
        return Format::amount((float) self::filtered($filters)->sum('trip.cost'));
    }

    /**
     * The payment tabs' counts: trips matching every filter but the payment
     * status, per trip.payment_status (x-status-tabs).
     *
     * @param  array{search?: string, customer?: string, warehouse?: string, driver?: string, type?: string, status?: string, dates?: DateRange}  $filters
     * @return array<string, int>
     */
    public static function paymentCounts(array $filters): array
    {
        return self::filtered(['status' => ''] + $filters)
            ->toBase()
            ->groupBy('trip.payment_status')
            ->selectRaw('trip.payment_status, count(*) as total')
            ->pluck('total', 'payment_status')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * A trip the user may see, by reference, with everything its pages show;
     * null if there is none.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $reference): ?array
    {
        $trip = Trip::query()->where('doc_no', $reference)->first();

        if ($trip === null) {
            return null;
        }

        $names = DB::table('trip as tr')
            ->join('customer as c', 'c.id', '=', 'tr.customer_id')
            ->join('warehouse as w', 'w.id', '=', 'tr.warehouse_id')
            ->join('driver as d', 'd.id', '=', 'tr.driver_id')
            ->join('app_user as u', 'u.id', '=', 'tr.created_by')
            ->leftJoin('app_user as p', 'p.id', '=', 'tr.paid_by')
            ->where('tr.id', $trip->id)
            ->first(['c.name as customer', 'w.name as warehouse', 'd.name as driver', 'd.truck_no', 'd.phone', 'u.full_name as created_by', 'p.full_name as paid_by']);

        $notes = TripNotes::onTrip((string) $trip->id);
        $timezone = CompanyTime::zone();

        return [
            'model' => $trip,
            'id' => (string) $trip->id,
            'reference' => (string) $trip->doc_no,
            'customer_id' => (string) $trip->customer_id,
            'customer' => (string) $names->customer,
            'type' => (string) $trip->trip_type,
            'warehouse_id' => (string) $trip->warehouse_id,
            'warehouse' => (string) $names->warehouse,
            'date' => CarbonImmutable::parse($trip->trip_date),
            'driver_id' => (string) $trip->driver_id,
            'driver' => (string) $names->driver,
            'truck' => (string) $names->truck_no,
            'phone' => (string) $names->phone,
            'cost' => (string) $trip->cost,
            'note' => $trip->note,
            'payment_status' => (string) $trip->payment_status,
            'paid_by' => $names->paid_by,
            'paid_at' => $trip->getAttribute('paid_at') === null ? null : CarbonImmutable::parse($trip->getAttribute('paid_at'))->setTimezone($timezone),
            'created_by' => (string) $names->created_by,
            'created_at' => CarbonImmutable::parse($trip->getAttribute('created_at'))->setTimezone($timezone),
            'notes' => $notes,
            'storage' => TripNotes::storage(array_column($notes, 'id')),
            'activity' => self::activity((string) $trip->id, $timezone),
        ];
    }

    /**
     * The summary card (details page and print).
     *
     * @param  array<string, mixed>  $trip  from find()
     * @return list<array<string, mixed>>
     */
    public static function summary(array $trip, bool $print = false): array
    {
        return [
            ['label' => __('transactions.details.customer'), 'value' => $trip['customer'], 'key' => 'customer'],
            ['label' => __('trips.fields.type'), 'value' => self::typeLabel($trip['type']), 'icon' => $trip['type'] === Trip::TRANSFER ? 'swap_horiz' : 'local_shipping'],
            ['label' => __('trips.fields.date'), 'value' => Format::date($trip['date']), 'icon' => 'calendar_today'],
            ['label' => __('trips.fields.warehouse'), 'value' => $trip['warehouse'], 'icon' => 'warehouse'],
            ['label' => __('trips.fields.driver'), 'value' => $trip['driver']],
            ['label' => __('trips.fields.truck'), 'value' => $trip['truck'], 'ltr' => true],
            ['label' => __('trips.fields.phone'), 'value' => $trip['phone'], 'ltr' => true],
            ['label' => __('trips.fields.cost'), 'value' => Format::amount($trip['cost'])],
            ...($print ? [] : [['label' => __('trips.fields.payment_status'), 'value' => self::paymentLabel($trip['payment_status'])]]),
            ['label' => __('trips.fields.note'), 'value' => $trip['note']],
            ...($print ? [] : [
                ['label' => __('transactions.details.created_by'), 'value' => $trip['created_by']],
                ['label' => __('transactions.details.created_on'), 'value' => Format::dateTime($trip['created_at'])],
                ...($trip['paid_at'] ? [['label' => __('trips.details.paid_on'), 'value' => Format::dateTime($trip['paid_at'])]] : []),
            ]),
        ];
    }

    /**
     * @param  array{search?: string, customer?: string, warehouse?: string, driver?: string, type?: string, status?: string, dates?: DateRange}  $filters
     * @return Builder<Trip>
     */
    private static function filtered(array $filters): Builder
    {
        $search = mb_strtolower(trim($filters['search'] ?? ''));
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

        return Trip::query()
            ->join('driver', 'driver.id', '=', 'trip.driver_id')
            ->join('warehouse', 'warehouse.id', '=', 'trip.warehouse_id')
            ->join('app_user', 'app_user.id', '=', 'trip.created_by')
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereRaw('lower(trip.doc_no) like ?', [$like])
                ->orWhereRaw('lower(coalesce(trip.note, \'\')) like ?', [$like])
                ->orWhereRaw('lower(driver.name) like ?', [$like])
                // A Delivery note's or Transfer's number finds the trip it is on.
                ->orWhereExists(fn ($notes) => $notes->from('trip_note as tn')
                    ->join('stock_transaction as t', 't.id', '=', 'tn.transaction_id')
                    ->whereColumn('tn.trip_id', 'trip.id')
                    ->whereNull('tn.released_at')
                    ->where(fn ($number) => $number
                        ->whereRaw('lower(t.doc_no) like ?', [$like])
                        ->orWhereRaw('lower(t.old_doc_no) like ?', [$like])))))
            ->when($filters['customer'] ?? '', fn ($query, string $customer) => $query->where('trip.customer_id', $customer))
            ->when($filters['warehouse'] ?? '', fn ($query, string $warehouse) => $query->where('trip.warehouse_id', $warehouse))
            ->when($filters['driver'] ?? '', fn ($query, string $driver) => $query->where('trip.driver_id', $driver))
            ->when($filters['type'] ?? '', fn ($query, string $type) => $query->where('trip.trip_type', $type))
            ->when($filters['status'] ?? '', fn ($query, string $status) => $query->where('trip.payment_status', $status))
            ->when($filters['dates'] ?? null, fn ($query, DateRange $dates) => $dates->whereDay($query, 'trip.trip_date'));
    }

    /**
     * @return list<array{event: string, by: string, at: CarbonImmutable, state: string, reason: string|null}>
     */
    private static function activity(string $tripId, string $timezone): array
    {
        $events = [
            'CREATE' => ['created', 'done'],
            'UPDATE' => ['edited', 'done'],
            'PAID' => ['trip_paid', 'success'],
            'UNPAID' => ['trip_unpaid', 'done'],
        ];

        return DB::table('audit_log as a')
            ->leftJoin('app_user as u', 'u.id', '=', 'a.user_id')
            ->where('a.entity', 'trip')
            ->where('a.entity_id', $tripId)
            ->orderBy('a.id')
            ->get(['a.action', 'a.created_at', 'u.full_name'])
            ->map(fn ($entry) => [
                'event' => $events[$entry->action][0] ?? 'edited',
                'by' => (string) $entry->full_name,
                'at' => CarbonImmutable::parse($entry->created_at)->setTimezone($timezone),
                'state' => $events[$entry->action][1] ?? 'done',
                'reason' => null,
            ])
            ->values()
            ->all();
    }
}
