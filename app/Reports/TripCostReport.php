<?php

namespace App\Reports;

use App\Models\Trip;
use App\Models\User;
use App\Support\Format;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Trip cost by driver: per driver and month (of the trip's delivery date), the
 * trips they drove, the delivery notes and transfers on them, what those trips cost, how much
 * of it is paid and how much the company still owes the driver. Answers "what
 * do we owe each driver?" for managers and whoever pays the drivers.
 *
 * Sums trip.cost per trip (the notes are counted separately, so a trip with
 * several notes is never counted twice). Only notes still on the trip count
 * (trip_note.released_at is null). From the warehouse- and customer-scoped Trip.
 */
final class TripCostReport extends Report
{
    public function key(): string
    {
        return 'trip-cost';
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
            Filter::search('reports.trip_cost.search'),
            // A trip has one date, its delivery date.
            ...Filter::dates('reports.filters.delivery_from', 'reports.filters.delivery_to'),
            Filter::select('payment', 'trips.fields.payment_status', [
                '' => 'trips.filters.all_payments',
                Trip::NOT_PAID => 'trips.payment.not_paid',
                Trip::PAID => 'trips.payment.paid',
            ]),
            // Delivery trips, transfer trips, or both.
            Filter::select('type', 'trips.fields.type', [
                '' => 'trips.filters.all_types',
                Trip::DELIVERY => 'trips.types.delivery',
                Trip::TRANSFER => 'trips.types.transfer',
            ]),
            Filter::warehouse(),
            Filter::customer(),
        ];
    }

    public function columns(): array
    {
        return [
            'month' => ['label' => 'reports.columns.month', 'card' => 'title'],
            'driver' => ['label' => 'trips.fields.driver'],
            'trips' => ['label' => 'reports.columns.trips', 'align' => 'end'],
            'notes' => ['label' => 'reports.columns.delivery_notes', 'align' => 'end', 'priority' => 2],
            'transfers' => ['label' => 'reports.columns.transfers', 'align' => 'end', 'priority' => 2],
            'cost' => ['label' => 'reports.columns.total_cost', 'align' => 'end'],
            'paid' => ['label' => 'trips.payment.paid', 'align' => 'end'],
            'not_paid' => ['label' => 'trips.payment.not_paid', 'align' => 'end'],
        ];
    }

    public function printout(): bool
    {
        return true;
    }

    protected function query(array $filters, User $user): EloquentBuilder
    {
        return $this->trips($filters, $user)
            ->join('driver as d', 'd.id', '=', 'trip.driver_id')
            ->groupBy('d.id', 'd.name')
            ->groupByRaw("to_char(trip.trip_date, 'YYYY-MM')")
            ->select(['d.id as driver_id', 'd.name as driver_name'])
            ->selectRaw("to_char(trip.trip_date, 'YYYY-MM') as month")
            ->tap(fn (EloquentBuilder $query) => $this->selectTotals($query))
            ->orderByDesc('month')
            ->orderBy('d.name')
            // A unique order, so pages never repeat or skip a row.
            ->orderBy('d.id');
    }

    public function row(object $row, array $filters): array
    {
        $notPaid = (float) $row->not_paid;

        return [
            'month' => ['text' => CarbonImmutable::parse($row->month.'-01')->locale(app()->getLocale())->translatedFormat('F Y'), 'nowrap' => true],
            'driver' => ['text' => (string) $row->driver_name, 'strong' => true],
            'trips' => $this->numberCell($row->trips),
            'notes' => $this->numberCell($row->notes),
            'transfers' => $this->numberCell($row->transfers),
            'cost' => $this->amountCell($row->cost) + ['strong' => true],
            'paid' => $this->amountCell($row->paid),
            // Just the amount (bold while something is owed), no badge around it.
            'not_paid' => $this->amountCell($notPaid) + ($notPaid > 0 ? ['strong' => true] : []),
        ];
    }

    /**
     * One Total row over every page: all drivers and months together.
     */
    public function footer(array $filters, User $user): array
    {
        if ($this->blocked($filters) !== null) {
            return [];
        }

        $total = $this->trips($filters, $user)
            ->tap(fn (EloquentBuilder $query) => $this->selectTotals($query))
            ->toBase()
            ->first();

        if ($total === null || (int) $total->trips === 0) {
            return [];
        }

        return [[
            'label' => __('reports.trip_cost.total'),
            'cells' => [
                'trips' => $this->numberCell($total->trips),
                'notes' => $this->numberCell($total->notes),
                'transfers' => $this->numberCell($total->transfers),
                'cost' => $this->amountCell($total->cost),
                'paid' => $this->amountCell($total->paid),
                'not_paid' => $this->amountCell($total->not_paid),
            ],
        ]];
    }

    /**
     * The trips the filters keep, with how many Delivery notes and Transfers
     * each carries now.
     *
     * @param  array<string, string>  $filters
     * @return EloquentBuilder<Trip>
     */
    private function trips(array $filters, User $user): EloquentBuilder
    {
        $notes = DB::table('trip_note as tn')
            ->join('stock_transaction as t', 't.id', '=', 'tn.transaction_id')
            ->whereNull('tn.released_at')
            ->groupBy('tn.trip_id')
            ->select('tn.trip_id')
            ->selectRaw("count(*) FILTER (WHERE t.transaction_type = 'OUT') as notes")
            ->selectRaw("count(*) FILTER (WHERE t.transaction_type = 'TRANSFER') as transfers");

        $search = trim($filters['search']);

        return Trip::query()
            ->leftJoinSub($notes, 'n', 'n.trip_id', '=', 'trip.id')
            ->whereIn('trip.warehouse_id', $this->warehouseIds($filters, $user))
            ->tap(fn (EloquentBuilder $query) => $this->dates($filters)->whereDay($query, 'trip.trip_date'))
            ->when($filters['payment'] !== '', fn (EloquentBuilder $query) => $query->where('trip.payment_status', $filters['payment']))
            ->when($filters['type'] !== '', fn (EloquentBuilder $query) => $query->where('trip.trip_type', $filters['type']))
            ->when($filters['customer'] !== '', fn (EloquentBuilder $query) => $query->where('trip.customer_id', $filters['customer']))
            ->when($search !== '', fn (EloquentBuilder $query) => $query->whereIn('trip.driver_id', DB::table('driver')
                ->where(fn (Builder $driver) => $driver
                    ->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                    ->orWhere('truck_no', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
                ->select('id')));
    }

    /**
     * Trips, notes, transfers, cost, paid and not paid of the rows (or of everything).
     *
     * @param  EloquentBuilder<Trip>  $query
     */
    private function selectTotals(EloquentBuilder $query): void
    {
        $query->selectRaw('count(*) as trips')
            ->selectRaw('coalesce(sum(n.notes), 0) as notes')
            ->selectRaw('coalesce(sum(n.transfers), 0) as transfers')
            ->selectRaw('coalesce(sum(trip.cost), 0) as cost')
            ->selectRaw('coalesce(sum(trip.cost) filter (where trip.payment_status = ?), 0) as paid', [Trip::PAID])
            ->selectRaw('coalesce(sum(trip.cost) filter (where trip.payment_status = ?), 0) as not_paid', [Trip::NOT_PAID]);
    }

    /**
     * An amount of money ("1,200.00"); Excel gets the number.
     *
     * @return array{text: string, value: float}
     */
    private function amountCell(float|string|null $value): array
    {
        return ['text' => Format::amount($value), 'value' => (float) $value];
    }
}
