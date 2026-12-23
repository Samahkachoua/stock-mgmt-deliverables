<?php

namespace App\Support\Pallets;

use App\Support\CompanyTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A warehouse's daily tracker months for the Month close page: from its first
 * movement to this month, newest first. A closed month locks every month
 * before it too. Months close in order: only the oldest open one that has
 * ended can be closed, only the latest closed one reopened.
 *
 * @phpstan-type MonthRow array{month: CarbonImmutable, entries: int, state: string, closed_by: string|null, closed_at: CarbonImmutable|null, reopened: array{by: string, at: CarbonImmutable, reason: string}|null, closable: bool, reopenable: bool}
 */
final class PalletMonths
{
    /** This month: still running, can't be closed yet. */
    public const RUNNING = 'running';

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    /**
     * @return list<MonthRow>
     */
    public static function of(string $warehouseId): array
    {
        $entries = DB::table('pallet_movement')
            ->where('warehouse_id', $warehouseId)
            ->whereNull('deleted_at')
            ->groupByRaw('1')
            ->selectRaw("to_char(movement_date, 'YYYY-MM-01') AS month, COUNT(*) AS entries")
            ->pluck('entries', 'month')
            ->all();

        // The last close of each month: still closed, or reopened since.
        $closes = DB::table('pallet_month_close as c')
            ->join('app_user as u', 'u.id', '=', 'c.closed_by')
            ->leftJoin('app_user as r', 'r.id', '=', 'c.reopened_by')
            ->where('c.warehouse_id', $warehouseId)
            ->orderBy('c.id')
            ->get(['c.month', 'c.closed_at', 'c.reopened_at', 'c.reopen_reason', 'u.full_name as closed_by', 'r.full_name as reopened_by'])
            ->keyBy(fn ($close) => substr((string) $close->month, 0, 10));

        $known = [...array_keys($entries), ...$closes->keys()->all()];

        if ($known === []) {
            return [];
        }

        $current = CompanyTime::today()->startOfMonth()->toDateString();
        $lastClosed = (string) $closes->whereNull('reopened_at')->keys()->max();
        $rows = [];
        $closable = true;

        for ($month = CarbonImmutable::parse(min($known)); ($key = $month->toDateString()) <= $current; $month = $month->addMonth()) {
            $close = $closes[$key] ?? null;
            $state = match (true) {
                $key <= $lastClosed => self::CLOSED,
                $key === $current => self::RUNNING,
                default => self::OPEN,
            };
            $closed = $close !== null && $close->reopened_at === null;

            $rows[] = [
                'month' => $month,
                'entries' => (int) ($entries[$key] ?? 0),
                'state' => $state,
                'closed_by' => $closed ? (string) $close->closed_by : null,
                'closed_at' => $closed ? self::local($close->closed_at) : null,
                'reopened' => $close !== null && $state !== self::CLOSED
                    ? ['by' => (string) $close->reopened_by, 'at' => self::local($close->reopened_at), 'reason' => (string) $close->reopen_reason]
                    : null,
                'closable' => $state === self::OPEN && $closable,
                'reopenable' => $key === $lastClosed,
            ];

            $closable = $closable && $state !== self::OPEN;
        }

        return array_reverse($rows);
    }

    private static function local(string $instant): CarbonImmutable
    {
        return CarbonImmutable::parse($instant)->setTimezone(CompanyTime::zone());
    }
}
