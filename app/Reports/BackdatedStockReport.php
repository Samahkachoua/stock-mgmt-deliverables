<?php

namespace App\Reports;

use App\Models\StockMovement;
use App\Models\User;
use App\Services\Stock\Availability;
use App\Support\CompanyTime;
use App\Support\Format;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Backdated stock expiry: the stock the system recorded at the end of a past
 * day ("Date to", today by default), per item, expiry date, customer and
 * warehouse, in the item's base unit. Added up from stock_movement in the
 * database (history), never from stock_balance: with "Date to" = today the
 * quantities are exactly those of the Stock page.
 *
 * A movement counts on the day of Availability::movementDay() (its document's
 * date; a transfer's arrival on the day it was received; a Delivery note on
 * the day it was delivered), except that an approved Adjustment / Damage counts
 * from the day it was approved when that is later (this report only: the
 * Stock card keeps the document date). Drafts, documents waiting for approval
 * and rejected ones have no movements; a cancelled document's reversal has the
 * same day as what it reverses, so it adds up to nothing on every day.
 *
 * Batches of one expiry date are one row. Zero balances are left out;
 * negative ones are shown and flagged (they point to a data problem). With a
 * "Date from", only rows with at least one movement between the two dates —
 * the quantity is still the whole balance at "Date to".
 */
final class BackdatedStockReport extends Report
{
    public function key(): string
    {
        return 'backdated-stock';
    }

    public function icon(): string
    {
        return 'history';
    }

    public function filters(): array
    {
        return [
            Filter::date('from', 'reports.filters.from'),
            Filter::date('to', 'reports.backdated_stock.as_of', todayByDefault: true),
            Filter::warehouse(),
            Filter::customer(),
            Filter::storage(),
        ];
    }

    public function columns(): array
    {
        return [
            'code' => ['label' => 'reports.columns.sku'],
            'item' => ['label' => 'reports.columns.item', 'card' => 'title'],
            'customer' => ['label' => 'reports.columns.customer', 'priority' => 2],
            'warehouse' => ['label' => 'reports.columns.warehouse', 'priority' => 2],
            'storage' => ['label' => 'reports.columns.storage_status', 'priority' => 2],
            'expiry' => ['label' => 'reports.columns.expiry_date'],
            'unit' => ['label' => 'reports.columns.unit'],
            'qty' => ['label' => 'reports.columns.qty_base', 'align' => 'end'],
        ];
    }

    /**
     * Customer and Warehouse columns only when the rows can be of several.
     */
    public function columnsFor(array $filters): array
    {
        $columns = $this->columns();

        if (($filters['customer'] ?? '') !== '') {
            unset($columns['customer']);
        }

        if (($filters['warehouse'] ?? 'all') !== 'all') {
            unset($columns['warehouse']);
        }

        return $columns;
    }

    public function printout(): bool
    {
        return true;
    }

    protected function query(array $filters, User $user): Builder
    {
        $to = $this->asOf($filters);
        $day = self::day();
        $signed = "CASE WHEN stock_movement.direction = 'IN' THEN stock_movement.qty_base ELSE -stock_movement.qty_base END";

        // When an Adjustment / Damage was approved (rejected ones have no movements).
        $approved = DB::table('approval')
            ->where('decision', 'APPROVED')
            ->groupBy('transaction_id')
            ->select('transaction_id')
            ->selectRaw('max(decided_at) as decided_at');

        // Scoped model: only the user's warehouses and (customer users) their customer.
        $lines = StockMovement::query()
            ->join('stock_transaction as t', 't.id', '=', 'stock_movement.transaction_id')
            ->leftJoinSub($approved, 'a', 'a.transaction_id', '=', 't.id')
            ->whereIn('stock_movement.warehouse_id', $this->warehouseIds($filters, $user))
            ->when($filters['customer'] !== '', fn (EloquentBuilder $query) => $query->where('stock_movement.customer_id', $filters['customer']))
            // The day a movement counts on is never before its document's date: lets an index skip later documents.
            ->where('t.document_date', '<=', $to)
            ->whereRaw("$day <= ?::date", [$to])
            ->groupBy('stock_movement.warehouse_id', 'stock_movement.customer_id', 'stock_movement.product_id', 'stock_movement.expiry_date')
            ->select(['stock_movement.warehouse_id', 'stock_movement.customer_id', 'stock_movement.product_id', 'stock_movement.expiry_date'])
            ->selectRaw("sum($signed) as qty")
            ->havingRaw("sum($signed) <> 0")
            ->when($filters['from'] !== '', fn (EloquentBuilder $query) => $query->havingRaw("bool_or($day >= ?::date)", [$filters['from']]));

        return DB::query()
            ->fromSub($lines, 'b')
            ->join('product as p', 'p.id', '=', 'b.product_id')
            ->join('customer as c', 'c.id', '=', 'b.customer_id')
            ->join('warehouse as w', 'w.id', '=', 'b.warehouse_id')
            ->tap(fn (Builder $query) => $this->whereStorage($query, $filters['storage'], 'p.storage_status'))
            ->select(['b.warehouse_id', 'b.customer_id', 'b.product_id', 'b.expiry_date', 'b.qty', 'c.name as customer_name', 'w.name as warehouse_name'])
            ->orderBy('p.name_en')
            ->orderBy('c.name')
            ->orderBy('w.name')
            ->orderByRaw('b.expiry_date asc nulls last')
            // A unique order, so pages never repeat or skip a row.
            ->orderBy('b.product_id')
            ->orderBy('b.customer_id')
            ->orderBy('b.warehouse_id');
    }

    public function row(object $row, array $filters): array
    {
        $product = $this->product($row->product_id);
        $qty = (float) $row->qty;

        return [
            'code' => ['text' => $product->sku, 'ltr' => true],
            'item' => ['text' => $product->name(), 'strong' => true],
            'customer' => (string) $row->customer_name,
            'warehouse' => (string) $row->warehouse_name,
            'storage' => $this->storageCell($product->storage_status),
            'expiry' => $this->expiryOn($row->expiry_date, $this->asOf($filters)),
            'unit' => Format::unit($this->converter($row->product_id)->base()),
            'qty' => $qty < 0
                // Below zero: a data problem to look into.
                ? ['text' => __('reports.backdated_stock.negative', ['qty' => Format::qty($qty)]), 'value' => $qty, 'tone' => 'rejected', 'strong' => true, 'nowrap' => true]
                : $this->numberCell($qty) + ['strong' => true],
        ];
    }

    /**
     * Excel: laid out like Stock by expiry — one group per item in a warehouse
     * (its expiry dates below it), with a Total row of the item, collapsible.
     *
     * @return array{group: list<string>, sum: list<string>, unit: string}
     */
    public function excelGrouping(): array
    {
        return [
            'group' => ['code', 'item', 'customer', 'warehouse', 'storage'],
            'sum' => ['qty'],
            'unit' => 'unit',
        ];
    }

    /**
     * One total per unit (quantities of different units are never added up).
     */
    public function footer(array $filters, User $user): array
    {
        if ($this->blocked($filters) !== null) {
            return [];
        }

        $totals = DB::query()
            ->fromSub($this->query($filters, $user)->reorder(), 's')
            ->join('product as tp', 'tp.id', '=', 's.product_id')
            ->join('unit as tu', 'tu.id', '=', 'tp.base_unit_id')
            ->groupBy('tu.code')
            ->select('tu.code')
            ->selectRaw('count(*) as row_count, sum(s.qty) as qty')
            ->orderBy('tu.code')
            ->get();

        return array_values($totals->map(fn (object $total) => [
            'label' => trans_choice('reports.stock_on_hand.footer_total', (int) $total->row_count, ['count' => Format::qty($total->row_count)]),
            'cells' => [
                'unit' => Format::unit($total->code),
                'qty' => ['text' => Format::qty($total->qty), 'value' => (float) $total->qty],
            ],
        ])->all());
    }

    /**
     * The day a movement counts on, in SQL: Availability::movementDay(), or the
     * day its document was approved when that is later.
     */
    public static function day(): string
    {
        $zone = DB::getPdo()->quote(CompanyTime::zone());

        return 'GREATEST('.Availability::movementDay('stock_movement', 't').", (a.decided_at AT TIME ZONE {$zone})::date)";
    }

    /**
     * "Date to" (normalized: never empty).
     *
     * @param  array<string, string>  $filters
     */
    private function asOf(array $filters): string
    {
        return $filters['to'] !== '' ? $filters['to'] : CompanyTime::today()->toDateString();
    }

    /**
     * The expiry date; red and marked Expired when it is before the "as of" day.
     *
     * @return string|array{text: string, tone?: string, nowrap?: bool}
     */
    private function expiryOn(?string $expiry, string $asOf): array|string
    {
        if ($expiry === null) {
            return '';
        }

        $date = Format::date(CarbonImmutable::parse($expiry));

        return $expiry < $asOf
            ? ['text' => __('reports.backdated_stock.expired', ['date' => $date]), 'tone' => 'rejected', 'nowrap' => true]
            : ['text' => $date, 'nowrap' => true];
    }
}
