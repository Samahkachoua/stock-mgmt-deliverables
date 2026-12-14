<?php

namespace App\Reports;

use App\Models\StockTransaction;
use App\Models\Trip;
use App\Models\User;
use App\Support\CompanyTime;
use App\Support\Days;
use App\Support\Format;
use App\Support\Transactions\Statuses;
use App\Support\Transactions\TransactionTypes;
use App\Support\Trips\TripNotes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Not on a trip yet: Delivery notes and Transfers that left (Dispatched / In
 * transit, Delivered / Received: the ones a trip may carry, TripNotes::STATUSES
 * and Trip::TRANSACTION_TYPES) and are on no trip, oldest delivery date first.
 * Answers "which truck runs went out with no driver or cost recorded?", so
 * every run gets entered and the driver paid. A Transfer is listed under the
 * warehouse it left, like a transfer trip.
 */
final class NotesWithoutTripReport extends Report
{
    public function key(): string
    {
        return 'notes-without-trip';
    }

    public function icon(): string
    {
        return 'local_shipping';
    }

    public function group(): string
    {
        return 'trips';
    }

    public function filters(): array
    {
        return [
            Filter::search('reports.filters.search'),
            ...Filter::dates(),
            Filter::select('type', 'reports.notes_without_trip.type', [
                '' => 'reports.notes_without_trip.all_types',
                'OUT' => 'trips.types.delivery',
                'TRANSFER' => 'trips.types.transfer',
            ]),
            // One status filter for both kinds: Dispatched = In transit, Delivered = Received.
            Filter::select('status', 'reports.filters.status', [
                '' => 'transactions.filters.all_statuses',
                'DISPATCHED' => 'reports.notes_without_trip.status_dispatched',
                'POSTED' => 'reports.notes_without_trip.status_done',
            ]),
            Filter::warehouse(),
            Filter::customer(),
        ];
    }

    public function columns(): array
    {
        return [
            'delivery_date' => ['label' => 'reports.columns.delivery_date'],
            'reference' => ['label' => 'reports.columns.reference', 'card' => 'title'],
            'type' => ['label' => 'reports.notes_without_trip.type', 'priority' => 2],
            'status' => ['label' => 'reports.columns.status', 'card' => 'badge'],
            'destination' => ['label' => 'reports.notes_without_trip.destination'],
            'warehouse' => ['label' => 'reports.columns.warehouse', 'priority' => 2],
            'dispatched' => ['label' => 'reports.columns.dispatched', 'priority' => 2],
            'delivered' => ['label' => 'reports.notes_without_trip.done_at'],
            'days' => ['label' => 'reports.columns.days_without_trip', 'align' => 'end'],
        ];
    }

    protected function query(array $filters, User $user): Builder
    {
        $search = trim($filters['search']);
        $types = in_array($filters['type'], Trip::TRANSACTION_TYPES, true) ? [$filters['type']] : array_values(Trip::TRANSACTION_TYPES);

        return StockTransaction::query()
            ->join('warehouse as w', 'w.id', '=', 'stock_transaction.warehouse_id')
            // Where it goes: a Delivery note's branch, a Transfer's destination warehouse.
            ->leftJoin('customer_branch as b', 'b.id', '=', 'stock_transaction.customer_branch_id')
            ->leftJoin('warehouse as tw', 'tw.id', '=', 'stock_transaction.to_warehouse_id')
            ->whereIn('stock_transaction.transaction_type', $types)
            ->whereIn('stock_transaction.status', $filters['status'] !== '' ? [$filters['status']] : TripNotes::STATUSES)
            ->whereNotExists(fn ($onTrip) => $onTrip->from('trip_note as tn')
                ->whereColumn('tn.transaction_id', 'stock_transaction.id')
                ->whereNull('tn.released_at'))
            ->whereIn('stock_transaction.warehouse_id', $this->warehouseIds($filters, $user))
            ->tap(fn ($query) => $this->dates($filters)->whereDay($query, 'stock_transaction.document_date'))
            ->when($filters['customer'] !== '', fn ($query) => $query->where('stock_transaction.customer_id', $filters['customer']))
            ->when($search !== '', fn ($query) => $query->where(fn ($reference) => $reference
                ->where('stock_transaction.doc_no', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('stock_transaction.old_doc_no', 'ilike', '%'.addcslashes($search, '%_\\').'%')))
            ->select([
                'stock_transaction.id', 'stock_transaction.doc_no', 'stock_transaction.transaction_type',
                'stock_transaction.document_date', 'stock_transaction.status', 'stock_transaction.dispatched_at',
                'stock_transaction.delivered_at', 'stock_transaction.received_at', 'w.name as warehouse_name',
            ])
            ->selectRaw('COALESCE(b.name, tw.name) AS destination')
            ->orderBy('stock_transaction.document_date')
            ->orderBy('stock_transaction.doc_no')
            ->orderBy('stock_transaction.id');
    }

    public function row(object $row, array $filters): array
    {
        $date = CarbonImmutable::parse($row->document_date);
        // Days since the delivery date (0 on the day itself or before it).
        $days = max(0, -Days::until($row->document_date, CompanyTime::zone()));
        $transfer = $row->transaction_type === 'TRANSFER';
        // Delivered (a note) or received (a transfer).
        $done = $transfer ? $row->received_at : $row->delivered_at;

        return [
            'delivery_date' => ['text' => Format::date($date), 'nowrap' => true],
            'reference' => $this->referenceCell($row->doc_no),
            'type' => __($transfer ? 'reports.notes_without_trip.transfer' : 'reports.notes_without_trip.delivery_note'),
            'status' => [
                'text' => Statuses::label($row->status, TransactionTypes::get($row->transaction_type)),
                'tone' => config('transactions.statuses.'.$row->status.'.token') ?? 'cancelled',
            ],
            'destination' => (string) $row->destination,
            'warehouse' => (string) $row->warehouse_name,
            'dispatched' => $row->dispatched_at === null ? '' : Format::dateTime(CarbonImmutable::parse($row->dispatched_at)),
            'delivered' => $done === null ? '' : Format::dateTime(CarbonImmutable::parse($done)),
            'days' => ['text' => Format::qty($days), 'value' => $days] + ($days >= 2 ? ['tone' => 'pending'] : []),
        ];
    }

    public function link(object $row): ?string
    {
        return $this->documentLink($row->transaction_type, $row->doc_no);
    }
}
