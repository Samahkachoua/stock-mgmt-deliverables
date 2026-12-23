<?php

namespace App\Support\Pallets;

use App\Models\PalletMovementType;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * The daily tracker's movement types (pallet_movement_type), cached. Call
 * flush() after changing the table.
 */
final class PalletMovementTypes
{
    public const CACHE_KEY = 'pallets.types';

    /** @var array<string, PalletMovementType>|null */
    private static ?array $resolved = null;

    /**
     * @return array<string, PalletMovementType> keyed by code, in display_order
     */
    public static function all(): array
    {
        return self::$resolved ??= Cache::rememberForever(self::CACHE_KEY, fn () => PalletMovementType::query()
            ->orderBy('display_order')
            ->get()
            ->keyBy('code')
            ->all());
    }

    public static function find(?string $code): ?PalletMovementType
    {
        return $code === null ? null : (self::all()[$code] ?? null);
    }

    public static function get(string $code): PalletMovementType
    {
        return self::find($code) ?? throw new InvalidArgumentException("Unknown pallet movement type [$code].");
    }

    /** The scope's starting pallets (OPENING). */
    public static function opening(): PalletMovementType
    {
        foreach (self::all() as $type) {
            if ($type->is_opening) {
                return $type;
            }
        }

        throw new InvalidArgumentException('No opening pallet movement type.');
    }

    /** The adjustment type of a direction (a count above the balance: IN). */
    public static function adjustment(string $direction): PalletMovementType
    {
        foreach (self::all() as $type) {
            if ($type->is_adjustment && $type->direction === $direction) {
                return $type;
            }
        }

        throw new InvalidArgumentException("No $direction pallet adjustment type.");
    }

    /**
     * The types a movement form offers: those that link an operation, of one
     * direction or both.
     *
     * @return array<string, PalletMovementType>
     */
    public static function linking(?string $direction = null): array
    {
        return array_filter(self::all(), fn (PalletMovementType $type) => $type->linksDocument()
            && ($direction === null || $type->direction === $direction));
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
        self::$resolved = null;
    }
}
