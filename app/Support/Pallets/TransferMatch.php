<?php

namespace App\Support\Pallets;

use App\Support\Format;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Both sides of a transfer in the daily tracker (rule 6): Transfer out where
 * it leaves, Transfer in where it arrives, linked by the Transfer. A movement
 * may count several transfers together (one total for two transfers on one
 * truck), so transfers are compared in groups: the transfers counted together
 * on either side, and the ones counted with those, form one group, whose
 * pallets out and in must agree. A side missing or different pallets is only
 * a warning, never a block.
 */
final class TransferMatch
{
    public const IN_MISSING = 'in_missing';

    public const OUT_MISSING = 'out_missing';

    public const PALLETS_DIFFER = 'pallets_differ';

    /**
     * Pallets out and in per storage status for the group of $transactionId,
     * and the first problem found (null when every status has both sides with
     * the same pallets, or when the transfer has no movement at all).
     *
     * @return array{statuses: array<string, array{out: int|null, in: int|null}>, problem: string|null}
     */
    public static function for(string $transactionId): array
    {
        $statuses = [];

        self::groups()
            ->whereRaw('? = ANY (g.transaction_ids)', [$transactionId])
            ->orderBy('g.storage_status')
            ->get()
            ->each(function ($row) use (&$statuses) {
                $statuses[(string) $row->storage_status] = [
                    'out' => $row->out_pallets === null ? null : (int) $row->out_pallets,
                    'in' => $row->in_pallets === null ? null : (int) $row->in_pallets,
                ];
            });

        return ['statuses' => $statuses, 'problem' => self::problem($statuses)];
    }

    /**
     * What to warn about next to one side counting $pallets for these
     * transfers ("Transfer in not recorded yet", "Pallets differ (out 10, in
     * 8)"); null when the other side has the same. $exceptMovementId: the
     * movement being edited (its saved pallets are the $pallets given).
     *
     * @param  list<string>  $transactionIds
     */
    public static function notice(array $transactionIds, string $storageStatus, bool $isIn, int $pallets, ?string $exceptMovementId = null): ?string
    {
        if ($transactionIds === []) {
            return null;
        }

        // Every other movement of those transfers, each once.
        $sides = DB::table('pallet_movement as m')
            ->join('pallet_movement_type as t', 't.code', '=', 'm.movement_type')
            ->whereIn('m.id', DB::table('pallet_movement_operation')->whereIn('transaction_id', $transactionIds)->where('active', true)->select('movement_id'))
            ->where('m.storage_status', $storageStatus)
            ->when($exceptMovementId !== null, fn (Builder $query) => $query->where('m.id', '<>', $exceptMovementId))
            ->groupBy('t.direction')
            ->selectRaw('t.direction, SUM(m.pallets) AS pallets')
            ->pluck('pallets', 'direction')
            ->all();

        $other = $sides[$isIn ? 'OUT' : 'IN'] ?? null;

        if ($other === null) {
            return __('tracker.transfer_problems.'.($isIn ? self::OUT_MISSING : self::IN_MISSING));
        }

        $mine = (int) ($sides[$isIn ? 'IN' : 'OUT'] ?? 0) + $pallets;

        return (int) $other === $mine ? null : __('tracker.transfer_problems.'.self::PALLETS_DIFFER, [
            'out' => Format::qty($isIn ? (int) $other : $mine),
            'in' => Format::qty($isIn ? $mine : (int) $other),
        ]);
    }

    /**
     * Groups of transfers with a movement in the warehouse that month whose
     * two sides don't match (one missing, or other pallets) in some storage status.
     */
    public static function unmatchedCount(string $warehouseId, CarbonImmutable $month): int
    {
        $transfers = DB::table('pallet_movement_operation as po')
            ->join('pallet_movement as m', 'm.id', '=', 'po.movement_id')
            ->where('po.warehouse_id', $warehouseId)
            ->where('po.active', true)
            ->whereBetween('m.movement_date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->select('po.transaction_id');

        return self::unmatched()
            ->whereRaw('g.transaction_ids && ARRAY('.$transfers->toSql().')', $transfers->getBindings())
            ->distinct()
            ->count('g.group_id');
    }

    /**
     * Every group and storage status whose two sides don't match, see groups().
     * Not limited to the user's warehouses: the caller limits g.transaction_ids.
     */
    public static function unmatched(): Builder
    {
        return self::groups()->whereRaw('g.out_pallets IS DISTINCT FROM g.in_pallets');
    }

    /**
     * One row per group of transfers and storage status: group_id (its first
     * transfer), transaction_ids (a Postgres array), out_pallets / in_pallets
     * (null: that side not recorded) and out_date / in_date (first movement).
     * A movement counting several transfers counts once.
     */
    public static function groups(): Builder
    {
        return DB::query()->fromRaw(<<<'SQL'
            (WITH RECURSIVE links AS (
                SELECT o.movement_id, o.transaction_id
                  FROM pallet_movement_operation o
                  JOIN pallet_movement_type mt ON mt.code = o.movement_type
                  JOIN transaction_type tt ON tt.code = mt.document_type AND tt.requires_destination_warehouse
                 WHERE o.active
            ), pairs AS (
                SELECT DISTINCT a.transaction_id AS t, b.transaction_id AS u
                  FROM links a JOIN links b ON b.movement_id = a.movement_id
            ), reach (t, u) AS (
                SELECT t, u FROM pairs
                UNION
                SELECT r.t, p.u FROM reach r JOIN pairs p ON p.t = r.u
            ), grp AS (
                SELECT t AS transaction_id, MIN(u) AS group_id FROM reach GROUP BY t
            ), moves AS (
                SELECT DISTINCT g.group_id, m.id, m.storage_status, mt.direction, m.pallets, m.movement_date
                  FROM links l
                  JOIN grp g ON g.transaction_id = l.transaction_id
                  JOIN pallet_movement m ON m.id = l.movement_id
                  JOIN pallet_movement_type mt ON mt.code = m.movement_type
            )
            SELECT mv.group_id, mv.storage_status,
                   (SELECT array_agg(g2.transaction_id ORDER BY g2.transaction_id) FROM grp g2 WHERE g2.group_id = mv.group_id) AS transaction_ids,
                   SUM(mv.pallets) FILTER (WHERE mv.direction = 'OUT') AS out_pallets,
                   SUM(mv.pallets) FILTER (WHERE mv.direction = 'IN') AS in_pallets,
                   MIN(mv.movement_date) FILTER (WHERE mv.direction = 'OUT') AS out_date,
                   MIN(mv.movement_date) FILTER (WHERE mv.direction = 'IN') AS in_date
              FROM moves mv
             GROUP BY mv.group_id, mv.storage_status) AS g
            SQL)->select('g.*');
    }

    /**
     * @param  array<string, array{out: int|null, in: int|null}>  $statuses
     */
    private static function problem(array $statuses): ?string
    {
        foreach ($statuses as $sides) {
            if ($sides['in'] === null) {
                return self::IN_MISSING;
            }

            if ($sides['out'] === null) {
                return self::OUT_MISSING;
            }

            if ($sides['in'] !== $sides['out']) {
                return self::PALLETS_DIFFER;
            }
        }

        return null;
    }
}
