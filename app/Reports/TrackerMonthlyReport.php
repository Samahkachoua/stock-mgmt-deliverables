<?php

namespace App\Reports;

use App\Models\PalletMovement;
use App\Models\User;
use App\Support\Format;
use App\Support\Pallets\PalletFigures;
use App\Support\Pallets\PalletMovements;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Monthly summary of the daily tracker: per customer, warehouse, storage
 * status and month, the opening, what came in and went out, the closing, the
 * peak and average balance, and the boxes, wrapping, handled-only pallets and
 * overtime. For managers preparing the monthly statement. A row opens that
 * month's Daily sheet. Only pallets make the balance.
 */
final class TrackerMonthlyReport extends Report
{
    private const FLOWS = ['pallets_in', 'pallets_out', 'adjusted', 'boxes_in', 'boxes_out', 'wrapped', 'handled', 'overtime'];

    public function key(): string
    {
        return 'tracker-monthly';
    }

    public function icon(): string
    {
        return 'bar_chart';
    }

    public function group(): string
    {
        return 'tracker';
    }

    public function filters(): array
    {
        return [
            Filter::month(allowAll: true),
            Filter::customer(),
            Filter::warehouse(),
            Filter::select('storage', 'tracker.fields.storage_status', ['' => 'reports.filters.all_storage'] + DailyTrackerReport::storageOptions()),
        ];
    }

    public function columns(): array
    {
        $number = fn (string $label, int $priority = 1) => ['label' => $label, 'align' => 'end', 'priority' => $priority];

        return [
            'month' => ['label' => 'reports.columns.month', 'card' => 'lead'],
            'customer' => ['label' => 'tracker.fields.customer', 'card' => 'title'],
            'warehouse' => ['label' => 'tracker.fields.warehouse'],
            'storage' => ['label' => 'tracker.fields.storage_status'],
            'opening' => $number('tracker.balance.opening', 2),
            'pallets_in' => $number('tracker.balance.in'),
            'pallets_out' => $number('tracker.balance.out'),
            'adjusted' => $number('tracker.balance.adjusted', 2),
            'closing' => $number('tracker.balance.closing'),
            'peak' => $number('reports.tracker_monthly.peak'),
            'average' => $number('reports.tracker_monthly.average'),
            'boxes_in' => $number('reports.daily_tracker.boxes_in', 2),
            'boxes_out' => $number('reports.daily_tracker.boxes_out', 2),
            'wrapped' => $number('reports.daily_tracker.wrapped', 2),
            'handled' => $number('reports.daily_tracker.handled', 2),
            'overtime' => $number('tracker.fields.overtime', 2),
        ];
    }

    protected function query(array $filters, User $user): Builder
    {
        return $this->months($filters, $user)
            ->join('customer as c', 'c.id', '=', 'f.customer_id')
            ->join('warehouse as w', 'w.id', '=', 'f.warehouse_id')
            ->join('storage_status as ss', 'ss.code', '=', 'f.storage_status')
            ->addSelect(['c.name as customer_name', 'w.name as warehouse_name'])
            ->orderByDesc('f.month')
            ->orderBy('c.name')
            ->orderBy('w.name')
            ->orderBy('ss.display_order')
            // A unique order, so pages never repeat or skip a row.
            ->orderBy('f.opening_id');
    }

    public function row(object $row, array $filters): array
    {
        return [
            'month' => ['text' => Format::month(CarbonImmutable::parse($row->month)), 'nowrap' => true],
            'customer' => ['text' => (string) $row->customer_name, 'strong' => true],
            'warehouse' => (string) $row->warehouse_name,
            'storage' => $this->storageCell($row->storage_status),
            'opening' => $this->numberCell($row->opening),
            'closing' => $this->numberCell($row->closing) + ['strong' => true],
            'peak' => $this->numberCell($row->peak),
            'average' => $this->numberCell($row->average),
            ...$this->flowCells($row),
        ];
    }

    public function link(object $row): ?string
    {
        return Gate::allows('report.daily_tracker.view')
            ? route('reports.daily-tracker.month', ['movement' => $row->opening_id, 'month' => substr((string) $row->month, 0, 7)])
            : null;
    }

    /**
     * What came in and went out over every page. Balances aren't added up:
     * over several months they would count the same pallets again.
     */
    public function footer(array $filters, User $user): array
    {
        $totals = $this->months($filters, $user)->select([])
            ->selectRaw('COUNT(*) AS months')
            ->selectRaw(implode(', ', array_map(fn (string $flow) => "COALESCE(SUM(f.$flow), 0) AS $flow", self::FLOWS)))
            ->first();

        return $totals === null || (int) $totals->months === 0
            ? []
            : [['label' => __('reports.daily_tracker.total'), 'cells' => $this->flowCells($totals)]];
    }

    /**
     * @param  array<string, string>  $filters
     */
    private function months(array $filters, User $user): Builder
    {
        $movements = PalletMovement::query()
            ->whereIn('pallet_movement.warehouse_id', $this->warehouseIds($filters, $user))
            ->when($filters['customer'] !== '', fn (EloquentBuilder $query) => $query->where('pallet_movement.customer_id', $filters['customer']))
            ->when($filters['storage'] !== '', fn (EloquentBuilder $query) => $query->where('pallet_movement.storage_status', $filters['storage']));

        return PalletFigures::months($movements, $filters['month'] === 'all' ? null : $filters['month']);
    }

    /**
     * @return array<string, array{text: string, value: float}>
     */
    private function flowCells(object $row): array
    {
        return collect(self::FLOWS)->mapWithKeys(fn (string $flow) => [$flow => $flow === 'adjusted'
            ? ['text' => PalletMovements::signed((int) $row->adjusted), 'value' => (float) $row->adjusted]
            : $this->numberCell($row->{$flow})])->all();
    }
}
