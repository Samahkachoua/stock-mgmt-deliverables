<?php

namespace App\Reports;

use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Models\User;
use App\Support\Format;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Stock on hand (the Stock page, stock.view): what each customer has in each of
 * the user's warehouses, per item, with the nearest expiry. From stock_balance
 * (current state).
 *
 * Reserved is the part held for Orders / Delivery notes not delivered yet;
 * Available is what is left for anything else (in stock - reserved).
 * In transit is stock dispatched by a transfer and not received yet, shown on
 * the destination's row (as on the item page); it is in neither warehouse's
 * stock, so it is never part of In stock or Available. An item with only stock
 * on its way still gets a row (In stock 0).
 */
final class StockOnHandReport extends Report
{
    /** "Expiring" means within this many days, expired included. */
    public const EXPIRING_DAYS = 30;

    public function key(): string
    {
        return 'stock-on-hand';
    }

    public function permission(): string
    {
        return 'stock.view';
    }

    public function icon(): string
    {
        return 'inventory_2';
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
            // One Unit column (the base unit); the quantities after it are plain numbers.
            'unit' => ['label' => 'reports.columns.unit'],
            'qty' => ['label' => 'reports.columns.qty_base', 'align' => 'end'],
            'reserved' => ['label' => 'reports.columns.reserved', 'align' => 'end'],
            'available' => ['label' => 'reports.columns.available', 'align' => 'end'],
            'transit' => ['label' => 'reports.columns.in_transit', 'align' => 'end', 'priority' => 2],
            'expiry' => ['label' => 'reports.columns.nearest_expiry'],
        ];
    }

    protected function query(array $filters, User $user): Builder
    {
        // Per warehouse, customer and item (lots added up): on hand, reserved, the
        // nearest expiry of what is here, and what is on its way in.
        $onHand = DB::query()
            ->fromSub(self::lots($this->warehouseIds($filters, $user)), 'u')
            ->groupBy('u.warehouse_id', 'u.customer_id', 'u.product_id')
            ->select(['u.warehouse_id', 'u.customer_id', 'u.product_id'])
            ->selectRaw('sum(u.qty) as qty, sum(u.reserved) as reserved, sum(u.transit) as transit')
            ->selectRaw('min(u.expiry_date) filter (where u.qty > 0) as nearest_expiry');

        $search = mb_strtolower($filters['search']);
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

        return DB::query()
            ->fromSub($onHand, 'h')
            ->join('product as p', 'p.id', '=', 'h.product_id')
            ->join('customer as c', 'c.id', '=', 'h.customer_id')
            ->join('warehouse as w', 'w.id', '=', 'h.warehouse_id')
            ->when($filters['customer'] !== '', fn ($query) => $query->where('h.customer_id', $filters['customer']))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereRaw('lower(p.sku) like ?', [$like])
                ->orWhereRaw('lower(p.name_en) like ?', [$like])
                ->orWhereRaw('lower(p.name_ar) like ?', [$like])
                ->orWhereRaw('lower(p.name_fr) like ?', [$like])))
            ->tap(fn ($query) => $this->whereStorage($query, $filters['storage'], 'p.storage_status'))
            ->when($filters['expiring'] === '1', fn ($query) => $query
                ->where('h.nearest_expiry', '<=', $this->today()->addDays(self::EXPIRING_DAYS)->toDateString()))
            ->select([
                'h.warehouse_id',
                'h.customer_id',
                'h.product_id',
                'h.qty',
                'h.reserved',
                'h.transit',
                'h.nearest_expiry',
                'c.name as customer_name',
                'w.name as warehouse_name',
            ])
            ->orderBy('p.name_en')
            ->orderBy('c.name')
            ->orderBy('w.name')
            ->orderBy('h.product_id')
            ->orderBy('h.customer_id')
            ->orderBy('h.warehouse_id');
    }

    /**
     * Every lot of the given warehouses, one row each (warehouse_id,
     * customer_id, product_id, expiry_date, batch_no, qty, reserved, transit):
     * the stock_balance rows with stock (transit 0), then what transfers have
     * dispatched to these warehouses and not delivered yet (qty and reserved 0).
     * in_transit_balance only holds a transfer while it is In transit: receiving
     * or cancelling it deletes its rows. Both sides go through the scoped models.
     * Shared with StockByExpiryReport.
     *
     * @param  list<string>  $warehouseIds
     */
    public static function lots(array $warehouseIds): Builder
    {
        $onHand = StockBalance::query()
            ->whereIn('stock_balance.warehouse_id', $warehouseIds)
            ->where('stock_balance.qty_base', '>', 0)
            ->select(['stock_balance.warehouse_id', 'stock_balance.customer_id', 'stock_balance.product_id', 'stock_balance.expiry_date', 'stock_balance.batch_no'])
            ->selectRaw('stock_balance.qty_base as qty, stock_balance.qty_reserved as reserved, 0::numeric as transit');

        /** @var EloquentBuilder<StockTransaction> $arriving */
        $arriving = StockTransaction::query()
            ->join('in_transit_balance as i', 'i.transaction_id', '=', 'stock_transaction.id')
            ->whereIn('stock_transaction.to_warehouse_id', $warehouseIds)
            ->where('i.qty_base', '>', 0)
            ->select(['stock_transaction.to_warehouse_id as warehouse_id', 'stock_transaction.customer_id', 'i.product_id', 'i.expiry_date', 'i.batch_no'])
            ->selectRaw('0::numeric as qty, 0::numeric as reserved, i.qty_base as transit');

        return $onHand->toBase()->unionAll($arriving->toBase());
    }

    /**
     * Totals of every row the filters match (all pages), for the table footer.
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
            'unit' => Format::unit($this->converter($row->product_id)->base()),
            'qty' => $this->numberCell($row->qty) + ['strong' => true],
            'reserved' => (float) $row->reserved > 0 ? $this->numberCell($row->reserved) : ['text' => '', 'value' => 0],
            'available' => $this->numberCell((float) $row->qty - (float) $row->reserved) + ['strong' => true],
            'transit' => (float) $row->transit > 0 ? $this->numberCell($row->transit) : ['text' => '', 'value' => 0],
            'expiry' => $this->expiryDateCell($row->nearest_expiry),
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
