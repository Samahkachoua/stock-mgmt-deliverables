<?php

namespace App\Support\Pallets;

use App\Models\PalletMovement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reads the daily tracker's balances (pallet_day, kept by fn_pallet_recalc).
 * A day without movements keeps the closing of the last day before it; in
 * and out on the same day are netted: only a day's closing counts (rule 4).
 */
final class PalletLedger
{
    /** Closing of the last day before $date that has movements; 0 when none. */
    public static function closingBefore(PalletScope $scope, CarbonImmutable $date): int
    {
        return (int) (DB::table('pallet_day')
            ->where($scope->where())
            ->where('day', '<', $date->toDateString())
            ->orderByDesc('day')
            ->value('closing') ?? 0);
    }

    /** The balance at the end of $date. */
    public static function balanceOn(PalletScope $scope, CarbonImmutable $date): int
    {
        return self::closingBefore($scope, $date->addDay());
    }

    /**
     * The form's panel for one day: Opening · In · Out · Adjusted · Closing.
     * $except is a movement being edited: left out, as if it weren't there.
     *
     * @return array{opening: int, in: int, out: int, adjusted: int, closing: int}
     */
    public static function day(PalletScope $scope, CarbonImmutable $date, ?PalletMovement $except = null): array
    {
        $day = self::storedDay($scope, $date);

        if ($except === null || $except->isDeleted() || ! $except->scope()->equals($scope)) {
            return $day;
        }

        $from = $except->movement_date->toDateString();

        if ($from > $date->toDateString()) {
            return $day;
        }

        if ($from < $date->toDateString()) {
            $day['opening'] -= $except->effect();
        } else {
            $day[$except->type()->isIn() ? 'in' : 'out'] -= $except->pallets;
        }

        $day['closing'] -= $except->effect();

        return $day;
    }

    /**
     * @return array{opening: int, in: int, out: int, adjusted: int, closing: int}
     */
    private static function storedDay(PalletScope $scope, CarbonImmutable $date): array
    {
        $row = DB::table('pallet_day')->where($scope->where())->where('day', $date->toDateString())->first();

        if ($row === null) {
            $balance = self::closingBefore($scope, $date);

            return ['opening' => $balance, 'in' => 0, 'out' => 0, 'adjusted' => 0, 'closing' => $balance];
        }

        return [
            'opening' => (int) $row->opening,
            'in' => (int) $row->pallets_in,
            'out' => (int) $row->pallets_out,
            'adjusted' => (int) $row->adjusted,
            'closing' => (int) $row->closing,
        ];
    }

    /**
     * How many pallets may go out on $date without that day or any later day
     * ending below 0 (rule 5): the lowest closing from $date on. $except is a
     * movement being edited: left out, as if it weren't there.
     */
    public static function availableOn(PalletScope $scope, CarbonImmutable $date, ?PalletMovement $except = null): int
    {
        $day = $date->toDateString();
        $closings = DB::table('pallet_day')
            ->where($scope->where())
            ->where('day', '>=', $day)
            ->orderBy('day')
            ->pluck('closing', 'day')
            ->map(fn ($closing) => (int) $closing)
            ->all();

        // No movement on $date: it ends on the balance it starts with.
        if (! isset($closings[$day])) {
            $closings[$day] = self::closingBefore($scope, $date);
        }

        if ($except !== null && ! $except->isDeleted() && $except->scope()->equals($scope)) {
            $from = $except->movement_date->toDateString();
            $effect = $except->effect();

            foreach ($closings as $closingDay => $closing) {
                if ($closingDay >= $from) {
                    $closings[$closingDay] = $closing - $effect;
                }
            }
        }

        return max(0, min($closings));
    }

    /** The scope's Opening, or null when none is set yet. */
    public static function opening(PalletScope $scope): ?PalletMovement
    {
        return PalletMovement::query()
            ->withoutGlobalScopes()
            ->active()
            ->where($scope->where())
            ->where('movement_type', PalletMovementTypes::opening()->code)
            ->first();
    }
}
