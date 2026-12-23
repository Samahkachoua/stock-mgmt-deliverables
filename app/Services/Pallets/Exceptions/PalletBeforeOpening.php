<?php

namespace App\Services\Pallets\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * A movement dated before the scope's Opening.
 */
final class PalletBeforeOpening extends StockException {}
