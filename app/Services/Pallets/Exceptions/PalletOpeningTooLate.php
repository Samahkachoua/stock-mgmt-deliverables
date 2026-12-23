<?php

namespace App\Services\Pallets\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * The Opening would be dated after the scope's first movement.
 */
final class PalletOpeningTooLate extends StockException {}
