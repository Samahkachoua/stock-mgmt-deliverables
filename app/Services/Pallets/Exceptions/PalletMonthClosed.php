<?php

namespace App\Services\Pallets\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * The month is closed for that warehouse: its movements can't be added,
 * changed or deleted ("November 2026 is closed for Jeddah").
 */
final class PalletMonthClosed extends StockException {}
