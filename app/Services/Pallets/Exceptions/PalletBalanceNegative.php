<?php

namespace App\Services\Pallets\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * Pallets would go below 0 on some day (rule 5): "Only 12 pallets available
 * in Jeddah on 3 Dec 2026". Carries what is available, so the form and the
 * API (409) can say so; -1 when a later day would go short (edit or delete).
 */
final class PalletBalanceNegative extends StockException
{
    /**
     * @param  array<string, string|int|float>  $params
     */
    public function __construct(string $key, array $params, public readonly int $available = -1)
    {
        parent::__construct($key, $params, null, 'pallets');
    }
}
