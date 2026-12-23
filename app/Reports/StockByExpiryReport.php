<?php

namespace App\Reports;

use App\Models\Product;
use App\Models\User;
use App\Support\Format;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Stock by expiry (sidebar, under Stock): the Stock page split per lot — one
 * row per item, customer, warehouse, expiry date and batch, expired or not.
 * Items without expiry tracking keep one row with no batch or date.
 * From stock_balance (current state), plus In transit: what transfers have
 * dispatched to the warehouse and not delivered yet, per lot, on the
 * destination's row (never part of In stock or Available; see
 * StockOnHandReport::lots()).
 */
final class StockByExpiryReport extends Report
{
    public function key(): string
    {
        return 'stock-by-expiry';
    }

    public function icon(): string
    {
        return 'calendar_today';
    }

    public function filters(): array
    {
        return [
            Filter::search('reports.filters.search_item'),
            Filter::customer(),
            Filter::warehouse(),
            Filter::storage(),
            Filter::toggle('expiring', 'reports.stock_on_hand.expiring'),
        ];
    }

    public function columns(): array
    {
        return [
            // The item code (SKU) first, then its name.
            'code' => ['label' => 'reports.columns.sku'],
            'item' => ['label' => 'reports.columns.item', 'card' => 'title'],
            'customer' => ['label' => 'reports.columns.customer', 'priority' => 2],
            'warehouse' => ['label' => 'reports.columns.warehouse', 'priority' => 2],
            'storage' => ['label' => 'reports.columns.storage_status', 'priority' => 2],
            'expiry' => ['label' => 'reports.columns.expiry_date'],
            // One Unit column (the base unit); the quantities after it are plain numbers.
            'unit' => ['label' => 'reports.columns.unit'],
            'qty' => ['label' => 'reports.columns.qty_base', 'align' => 'end'],
            'reserved' => ['label' => 'reports.columns.reserved', 'align' => 'end'],
            'available' => ['label' => 'reports.columns.available', 'align' => 'end'],
            'transit' => ['label' => 'reports.columns.in_transit', 'align' => 'end', 'priority' => 2],
        ];
    }

    protected function query(array $filters, User $user): Builder
    {
        $search = trim($filters['search']);

        // One row per lot: on hand and reserved here, plus what is on its way in.
        $lots = DB::query()
            ->fromSub(StockOnHandReport::lots($this->warehouseIds($filters, $user)), 'u')
            ->groupBy('u.warehouse_id', 'u.customer_id', 'u.product_id', 'u.expiry_date', 'u.batch_no')
            ->select(['u.warehouse_id', 'u.customer_id', 'u.product_id', 'u.expiry_date', 'u.batch_no'])
            ->selectRaw('sum(u.qty) as qty, sum(u.reserved) as reserved, sum(u.transit) as transit');

        return DB::query()
            ->fromSub($lots, 'h')
            ->join('product as p', 'p.id', '=', 'h.product_id')
            ->join('customer as c', 'c.id', '=', 'h.customer_id')
            ->join('warehouse as w', 'w.id', '=', 'h.warehouse_id')
            ->when($filters['customer'] !== '', fn ($query) => $query->where('h.customer_id', $filters['customer']))
            // An item's name or code, or a batch number.
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereIn('h.product_id', Product::query()->search($search)->select('product.id'))
                ->orWhereRaw('upper(h.batch_no) like ?', ['%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtoupper($search)).'%'])))
            ->tap(fn ($query) => $this->whereStorage($query, $filters['storage'], 'p.storage_status'))
            ->when($filters['expiring'] === '1', fn ($query) => $query
                ->where('h.expiry_date', '<=', $this->today()->addDays(StockOnHandReport::EXPIRING_DAYS)->toDateString()))
            ->select([
                'h.warehouse_id',
                'h.customer_id',
                'h.product_id',
                'h.expiry_date',
                'h.batch_no',
                'h.qty',
                'h.reserved',
                'h.transit',
                'c.name as customer_name',
                'w.name as warehouse_name',
            ])
            ->orderBy('p.name_en')
            ->orderBy('c.name')
            ->orderBy('w.name')
            ->orderByRaw('h.expiry_date asc nulls last')
            ->orderBy('h.batch_no')
            ->orderBy('h.product_id')
            ->orderBy('h.customer_id')
            ->orderBy('h.warehouse_id');
    }

    /**
     * Totals of every row the filters match (all pages), for the table footer
     * (same shape as StockOnHandReport::totals()).
     *
     * @param  array<string, string>  $filters
     * @return array{rows: int, qty: float, reserved: float, available: float, transit: float, units: list<string>}
     */
    public function totals(array $filters, User $user): array
    {
        $totals = DB::query()
            ->fromSub($this->query($filters, $user)->reorder(), 's')
            ->join('product as tp', 'tp.id', '=', 's.product_id')
            ->join('unit as tu', 'tu.id', '=', 'tp.base_unit_id')
            ->selectRaw('count(*) as row_count, coalesce(sum(s.qty), 0) as qty, coalesce(sum(s.reserved), 0) as reserved, coalesce(sum(s.transit), 0) as transit')
            ->selectRaw("coalesce(string_agg(distinct tu.code, '|'), '') as units")
            ->first();

        return [
            'rows' => (int) $totals->row_count,
            'qty' => (float) $totals->qty,
            'reserved' => (float) $totals->reserved,
            'available' => (float) $totals->qty - (float) $totals->reserved,
            'transit' => (float) $totals->transit,
            'units' => $totals->units === '' ? [] : explode('|', $totals->units),
        ];
    }

    public function row(object $row, array $filters): array
    {
        $product = $this->product($row->product_id);

        return [
            'code' => ['text' => $product->sku, 'ltr' => true],
            'item' => ['text' => $product->name(), 'strong' => true],
            'customer' => (string) $row->customer_name,
            'warehouse' => (string) $row->warehouse_name,
            'storage' => $this->storageCell($product->storage_status),
            'expiry' => $this->expiryDateCell($row->expiry_date),
            'unit' => Format::unit($this->converter($row->product_id)->base()),
            'qty' => $this->numberCell($row->qty) + ['strong' => true],
            'reserved' => (float) $row->reserved > 0 ? $this->numberCell($row->reserved) : ['text' => '', 'value' => 0],
            'available' => $this->numberCell((float) $row->qty - (float) $row->reserved) + ['strong' => true],
            'transit' => (float) $row->transit > 0 ? $this->numberCell($row->transit) : ['text' => '', 'value' => 0],
        ];
    }

    /**
     * Excel: one group per item in a warehouse (its lots below it), with a
     * Total row of the item's quantities, collapsible.
     *
     * @return array{group: list<string>, sum: list<string>, unit: string}
     */
    public function excelGrouping(): array
    {
        return [
            'group' => ['code', 'item', 'customer', 'warehouse', 'storage'],
            'sum' => ['qty', 'reserved', 'available', 'transit'],
            'unit' => 'unit',
        ];
    }

    public function link(object $row): ?string
    {
        // The item's stock page has its own permission; without it the row opens nothing.
        return Gate::allows('stock.item.view')
            ? route('stock.item', ['product' => $row->product_id, 'warehouse' => $row->warehouse_id])
            : null;
    }
}
