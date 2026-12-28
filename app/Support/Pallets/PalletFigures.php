<?php

namespace App\Support\Pallets;

use App\Models\PalletMovement;
use App\Support\CompanyTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The daily tracker's figures per day and per month, for its reports (and
 * billing later). From pallet_day, which has only the days with movements: a
 * day without one keeps the closing of the last day before it. Nothing is
 * counted after today.
 */
final class PalletFigures
{
    private const FLOWS = ['pallets_in', 'pallets_out', 'adjusted', 'boxes_in', 'boxes_out', 'pieces_in', 'pieces_out', 'cbm_in', 'cbm_out', 'wrapped', 'handled', 'overtime'];

    /**
     * Every day of a month for one scope, until today: day, opening, closing,
     * the totals (FLOWS) and movements, a JSON list of {id, type, reference}.
     */
    public static function days(PalletScope $scope, CarbonImmutable $month): Builder
    {
        $first = $month->startOfMonth()->toDateString();
        $last = min($month->endOfMonth()->toDateString(), CompanyTime::today()->toDateString());

        return DB::query()
            ->fromRaw("(SELECT g::date AS day FROM generate_series(?::timestamp, ?::timestamp, interval '1 day') g) AS s", [$first, $last])
            ->leftJoin('pallet_day as d', fn ($join) => $join->on('d.day', '=', 's.day')->where($scope->where('d.')))
            ->leftJoinLateral(DB::table('pallet_day as b')
                ->where($scope->where('b.'))
                ->whereColumn('b.day', '<', 's.day')
                ->orderByDesc('b.day')->limit(1)->select('b.closing'), 'before')
            ->select('s.day')
            ->selectRaw('COALESCE(d.opening, before.closing, 0) AS opening')
            ->selectRaw('COALESCE(d.closing, before.closing, 0) AS closing')
            ->selectRaw(self::flows('COALESCE(d.%1$s, 0) AS %1$s'))
            ->selectSub(DB::table('pallet_movement as m')
                ->leftJoinSub(DB::table('pallet_movement_operation as po')
                    ->join('stock_transaction as pt', 'pt.id', '=', 'po.transaction_id')
                    // A Delivery note shows as its Order's number (ORD-), the one the team knows.
                    ->leftJoin('stock_draft as pd', fn ($join) => $join->on('pd.id', '=', 'pt.draft_id')->where('pt.transaction_type', '=', 'OUT'))
                    ->groupBy('po.movement_id')
                    ->selectRaw("po.movement_id, string_agg(COALESCE(pd.doc_no, pt.doc_no), ', ' ORDER BY po.id) AS refs"), 'r', 'r.movement_id', '=', 'm.id')
                ->where($scope->where('m.'))
                ->whereColumn('m.movement_date', 's.day')
                ->whereNull('m.deleted_at')
                ->selectRaw("json_agg(json_build_object('id', m.id, 'type', m.movement_type, 'reference', COALESCE(r.refs, m.external_doc_no)) ORDER BY m.id)"), 'movements')
            ->orderBy('s.day');
    }

    /**
     * One row per scope and month, from the month of its Opening to this one:
     * opening_id, customer_id, warehouse_id, storage_status, month and
     *   opening     the previous month's closing, plus the Opening in its own month
     *   closing     the balance on the month's last day (this month: today)
     *   peak        the highest daily closing (same-day in and out are netted)
     *   average     of every day's closing, days without movements included
     *   pallet_days the closings added up, what storage is billed on
     * and the totals (FLOWS; the Opening is never "in").
     *
     * @param  EloquentBuilder<PalletMovement>|null  $movements  a PalletMovement query limiting the scopes (its warehouse and customer scopes apply)
     */
    public static function months(?EloquentBuilder $movements = null, ?string $month = null): Builder
    {
        $today = CompanyTime::today();
        $openings = ($movements ?? PalletMovement::query())
            ->active()
            ->where('pallet_movement.movement_type', PalletMovementTypes::opening()->code)
            ->select(['pallet_movement.id', 'pallet_movement.customer_id', 'pallet_movement.warehouse_id', 'pallet_movement.storage_status', 'pallet_movement.pallets', 'pallet_movement.movement_date']);

        $scoped = fn (string $alias) => DB::table('pallet_day as '.$alias)
            ->whereColumn($alias.'.warehouse_id', 'o.warehouse_id')
            ->whereColumn($alias.'.customer_id', 'o.customer_id')
            ->whereColumn($alias.'.storage_status', 'o.storage_status');

        $months = DB::query()->fromRaw("generate_series(date_trunc('month', o.movement_date::timestamp), ?::timestamp, interval '1 month') g", [$today->startOfMonth()->toDateString()])
            ->selectRaw("g::date AS month, LEAST((g + interval '1 month - 1 day')::date, ?::date) AS last_day", [$today->toDateString()]);

        $before = $scoped('b')->whereColumn('b.day', '<', 'm.month')->orderByDesc('b.day')->limit(1)->select('b.closing');

        $totals = $scoped('d')->whereColumn('d.day', '>=', 'm.month')->whereColumn('d.day', '<=', 'm.last_day')
            ->selectRaw(self::flows('COALESCE(SUM(d.%1$s), 0) AS %1$s'));

        // Each day's closing: the last one on or before it.
        $closings = DB::query()->fromRaw("generate_series(m.month::timestamp, m.last_day::timestamp, interval '1 day') g")
            ->leftJoinLateral($scoped('c')->whereRaw('c.day <= g::date')->orderByDesc('c.day')->limit(1)->select('c.closing'), 'x')
            ->selectRaw('MAX(COALESCE(x.closing, 0)) AS peak, SUM(COALESCE(x.closing, 0)) AS pallet_days, COUNT(*) AS days');

        $rows = DB::query()
            ->fromSub($openings->toBase(), 'o')
            ->joinLateral($months, 'm')
            ->leftJoinLateral($before, 'before')
            ->joinLateral($totals, 't')
            ->joinLateral($closings, 'k')
            ->when($month !== null, fn (Builder $query) => $query->where('m.month', $month.'-01'))
            ->select(['o.id as opening_id', 'o.customer_id', 'o.warehouse_id', 'o.storage_status', 'm.month', 'k.peak', 'k.pallet_days', 'k.days'])
            ->selectRaw('COALESCE(before.closing, 0) + CASE WHEN o.movement_date >= m.month AND o.movement_date <= m.last_day THEN o.pallets ELSE 0 END AS opening')
            ->selectRaw(self::flows('t.%1$s'));

        return DB::query()->fromSub($rows, 'f')
            ->select('f.*')
            ->selectRaw('f.opening + f.pallets_in - f.pallets_out + f.adjusted AS closing')
            ->selectRaw('ROUND(f.pallet_days::numeric / f.days, 1) AS average');
    }

    private static function flows(string $format): string
    {
        return implode(', ', array_map(fn (string $column) => sprintf($format, $column), self::FLOWS));
    }
}
