<?php

namespace App\Services\Trips;

use App\Models\Trip;
use App\Models\User;
use App\Services\Stock\DocumentNumbers;
use App\Services\Stock\Exceptions\NotAllowed;
use App\Services\Trips\Exceptions\NoteNotAvailable;
use App\Services\Trips\Exceptions\NoteOnOtherTrip;
use App\Services\Trips\Exceptions\TripInvalid;
use App\Support\Audit;
use App\Support\CompanyTime;
use App\Support\Ids;
use App\Support\Trips\TripNotes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Saves trips (Outbound › Trips). A trip is one customer, one warehouse, one
 * delivery date, its driver, cost, note and payment status, carrying the
 * Delivery notes ticked in the form. Nothing on the notes changes: the trip
 * only points at them (trip_note), and a note is on one trip at a time.
 *
 * Every rule the form shows is checked again here, inside the transaction,
 * with the notes locked: a note cancelled or put on another trip
 * meanwhile is refused with its own message.
 */
final class TripService
{
    /** Highest cost: NUMERIC(12,2). */
    public const MAX_COST = 9_999_999_999.99;

    public const NOTE_MAX = 255;

    public function __construct(private readonly DocumentNumbers $numbers) {}

    /**
     * Creates a trip ($trip null) or changes one. The same form submitted
     * twice (same request id) returns the trip the first one created.
     */
    public function save(TripInput $input, User $by, ?Trip $trip = null): Trip
    {
        if ($trip === null && ! $by->hasPermission('trip.create')) {
            throw new NotAllowed('trips.errors.cannot_create');
        }

        if ($trip !== null && ! $by->hasPermission('trip.edit')) {
            throw new NotAllowed('trips.errors.cannot_edit');
        }

        if ($trip === null && $input->requestId !== null && ($existing = $this->byRequest($input->requestId)) !== null) {
            return $existing;
        }

        $values = $this->checkHeader($input, $by, $trip);

        try {
            return DB::transaction(function () use ($input, $by, $trip, $values) {
                $before = null;

                if ($trip !== null) {
                    $locked = DB::table('trip')->where('id', $trip->id)->lockForUpdate()->first();
                    abort_if($locked === null, 404);
                    $before = $this->snapshot((string) $trip->id);
                }

                $this->checkNotes($input, $trip?->id);
                $now = CompanyTime::now();
                $paid = $values['payment_status'] === Trip::PAID;

                if ($trip === null) {
                    $id = (string) DB::table('trip')->insertGetId($values + [
                        'doc_no' => $this->numbers->forTrip($input->customerId, $now->year),
                        'customer_id' => $input->customerId,
                        'paid_at' => $paid ? $now : null,
                        'paid_by' => $paid ? $by->id : null,
                        'client_request_id' => $input->requestId,
                        'created_by' => $by->id,
                    ], 'id');
                } else {
                    $id = (string) $trip->id;
                    $wasPaid = DB::table('trip')->where('id', $id)->value('payment_status') === Trip::PAID;

                    DB::table('trip')->where('id', $id)->update($values + [
                        'updated_at' => $now,
                        ...($paid === $wasPaid ? [] : ['paid_at' => $paid ? $now : null, 'paid_by' => $paid ? $by->id : null]),
                    ]);
                }

                $this->syncNotes($id, $input->noteIds);
                Audit::record('trip', $id, $trip === null ? 'CREATE' : 'UPDATE', $before, $this->snapshot($id), $by->id);

                return Trip::query()->findOrFail($id);
            });
        } catch (QueryException $e) {
            // Two saves ticking the same note at the same moment: the unique index decides.
            if (str_contains($e->getMessage(), 'uq_trip_note_active')) {
                throw new NoteOnOtherTrip('trips.errors.note_taken_meanwhile', field: 'notes');
            }

            if (str_contains($e->getMessage(), 'uq_trip_client_request') && $input->requestId !== null && ($existing = $this->byRequest($input->requestId)) !== null) {
                return $existing;
            }

            throw $e;
        }
    }

    /**
     * Mark as paid / not paid (details page). No question asked: it can be
     * changed back.
     */
    public function setPayment(Trip $trip, string $status, User $by): Trip
    {
        if (! $by->hasPermission('trip.edit') || ! $by->canAccessWarehouse((string) $trip->warehouse_id)) {
            throw new NotAllowed('trips.errors.cannot_edit');
        }

        if (! in_array($status, Trip::PAYMENT_STATUSES, true)) {
            throw new TripInvalid('trips.errors.payment_required', field: 'payment_status');
        }

        return DB::transaction(function () use ($trip, $status, $by) {
            $current = DB::table('trip')->where('id', $trip->id)->lockForUpdate()->value('payment_status');

            if ($current !== $status) {
                $paid = $status === Trip::PAID;
                $now = CompanyTime::now();

                DB::table('trip')->where('id', $trip->id)->update([
                    'payment_status' => $status,
                    'paid_at' => $paid ? $now : null,
                    'paid_by' => $paid ? $by->id : null,
                    'updated_at' => $now,
                ]);

                Audit::record('trip', (string) $trip->id, $paid ? 'PAID' : 'UNPAID', ['doc_no' => $trip->doc_no, 'payment_status' => $current], ['doc_no' => $trip->doc_no, 'payment_status' => $status], $by->id);
            }

            return Trip::query()->findOrFail($trip->id);
        });
    }

    /**
     * The header, checked and ready to store.
     *
     * @return array{trip_type: string, warehouse_id: string, trip_date: string, driver_id: string, cost: string, note: string|null, payment_status: string}
     */
    private function checkHeader(TripInput $input, User $by, ?Trip $trip): array
    {
        if (! Ids::valid($input->customerId) || ! DB::table('customer')->where('id', $input->customerId)->exists()) {
            throw new TripInvalid('trips.errors.customer_required', field: 'customer');
        }

        if ($trip !== null && (string) $trip->customer_id !== $input->customerId) {
            throw new TripInvalid('trips.errors.customer_locked', field: 'customer');
        }

        if (! in_array($input->type, Trip::TYPES, true)) {
            throw new TripInvalid('trips.errors.type_required', field: 'type');
        }

        // What a trip carries is fixed: its notes were picked for that.
        if ($trip !== null && (string) $trip->trip_type !== $input->type) {
            throw new TripInvalid('trips.errors.type_locked', field: 'type');
        }

        if ($by->isCustomerUser() && (string) $by->customer_id !== $input->customerId) {
            throw new NotAllowed('trips.errors.cannot_create');
        }

        if (! Ids::valid($input->warehouseId) || ! $by->canAccessWarehouse($input->warehouseId)
            || ($trip !== null && ! $by->canAccessWarehouse((string) $trip->warehouse_id))) {
            throw new TripInvalid('trips.errors.warehouse_not_allowed', field: 'warehouse');
        }

        if ($input->noteIds === []) {
            throw new TripInvalid('trips.errors.notes_required', field: 'notes');
        }

        if (! Ids::valid($input->driverId) || ! DB::table('driver')->where('id', $input->driverId)->exists()) {
            throw new TripInvalid('trips.errors.driver_required', field: 'driver');
        }

        $cost = self::cost($input->cost);

        if ($cost === null) {
            throw new TripInvalid('trips.errors.cost_invalid', field: 'cost');
        }

        $note = trim((string) $input->note);

        if (mb_strlen($note) > self::NOTE_MAX) {
            throw new TripInvalid('trips.errors.note_too_long', ['max' => self::NOTE_MAX], field: 'note');
        }

        if (! in_array($input->paymentStatus, Trip::PAYMENT_STATUSES, true)) {
            throw new TripInvalid('trips.errors.payment_required', field: 'payment_status');
        }

        return [
            'trip_type' => $input->type,
            'warehouse_id' => $input->warehouseId,
            'trip_date' => $input->date->toDateString(),
            'driver_id' => $input->driverId,
            'cost' => $cost,
            'note' => $note === '' ? null : $note,
            'payment_status' => $input->paymentStatus,
        ];
    }

    /**
     * A cost as typed ("300", "450.5", "1,200.00") as a NUMERIC(12,2) string,
     * or null when it isn't one (negative, more than 2 decimals, too large).
     */
    public static function cost(string $typed): ?string
    {
        $value = str_replace([',', ' '], '', trim($typed));

        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value)) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    /**
     * Every ticked note, locked: a Delivery note (or a Transfer, by the trip's
     * type) of this customer leaving this warehouse on this date; Dispatched /
     * In transit or Delivered / Received unless it is on this trip already; on
     * no other trip.
     */
    private function checkNotes(TripInput $input, ?string $tripId): void
    {
        $ids = array_values(array_unique($input->noteIds));

        foreach ($ids as $id) {
            if (! Ids::valid($id)) {
                throw new TripInvalid('trips.errors.notes_required', field: 'notes');
            }
        }

        $notes = DB::table('stock_transaction')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'doc_no', 'transaction_type', 'customer_id', 'warehouse_id', 'document_date', 'status'])
            ->keyBy(fn ($note) => (string) $note->id);

        $taken = DB::table('trip_note as tn')
            ->join('trip as tr', 'tr.id', '=', 'tn.trip_id')
            ->whereIn('tn.transaction_id', $ids)
            ->whereNull('tn.released_at')
            ->get(['tn.transaction_id', 'tn.trip_id', 'tr.doc_no'])
            ->keyBy(fn ($row) => (string) $row->transaction_id);

        foreach ($ids as $id) {
            $note = $notes[$id] ?? null;

            if ($note === null || $note->transaction_type !== Trip::TRANSACTION_TYPES[$input->type]) {
                throw new TripInvalid('trips.errors.notes_required', field: 'notes');
            }

            $reference = (string) $note->doc_no;
            $onThisTrip = $tripId !== null && isset($taken[$id]) && (string) $taken[$id]->trip_id === (string) $tripId;

            if ((string) $note->customer_id !== $input->customerId
                || (string) $note->warehouse_id !== $input->warehouseId
                || substr((string) $note->document_date, 0, 10) !== $input->date->toDateString()) {
                throw new NoteNotAvailable('trips.errors.note_elsewhere', ['reference' => $reference], row: $id, field: 'notes');
            }

            if (isset($taken[$id]) && ! $onThisTrip) {
                throw new NoteOnOtherTrip('trips.errors.note_on_other_trip', ['reference' => $reference, 'trip' => (string) $taken[$id]->doc_no], row: $id, field: 'notes');
            }

            if (! $onThisTrip && ! in_array($note->status, TripNotes::STATUSES, true)) {
                throw new NoteNotAvailable($input->type === Trip::TRANSFER ? 'trips.errors.transfer_not_available' : 'trips.errors.note_not_available', ['reference' => $reference], row: $id, field: 'notes');
            }
        }
    }

    /**
     * The trip's notes become exactly $noteIds: unticked ones are released
     * (kept as history), new ones added.
     *
     * @param  list<string>  $noteIds
     */
    private function syncNotes(string $tripId, array $noteIds): void
    {
        $noteIds = array_values(array_unique($noteIds));
        $current = DB::table('trip_note')->where('trip_id', $tripId)->whereNull('released_at')->pluck('transaction_id')->map(fn ($id) => (string) $id)->all();

        $removed = array_values(array_diff($current, $noteIds));
        $added = array_values(array_diff($noteIds, $current));

        if ($removed !== []) {
            DB::table('trip_note')->where('trip_id', $tripId)->whereNull('released_at')->whereIn('transaction_id', $removed)->update(['released_at' => CompanyTime::now()]);
        }

        if ($added !== []) {
            DB::table('trip_note')->insert(array_map(fn (string $id) => ['trip_id' => $tripId, 'transaction_id' => $id], $added));
        }
    }

    private function byRequest(string $requestId): ?Trip
    {
        return Trip::query()->withoutGlobalScopes()->where('client_request_id', $requestId)->first();
    }

    /**
     * What audit_log keeps of a trip: its header and its notes' references.
     *
     * @return array<string, mixed>
     */
    private function snapshot(string $tripId): array
    {
        $trip = DB::table('trip')->where('id', $tripId)->first(['doc_no', 'trip_type', 'warehouse_id', 'trip_date', 'driver_id', 'cost', 'note', 'payment_status']);

        return (array) $trip + [
            'notes' => DB::table('trip_note as tn')
                ->join('stock_transaction as t', 't.id', '=', 'tn.transaction_id')
                ->where('tn.trip_id', $tripId)
                ->whereNull('tn.released_at')
                ->orderBy('t.doc_no')
                ->pluck('t.doc_no')
                ->all(),
        ];
    }
}
