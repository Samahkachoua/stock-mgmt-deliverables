<?php

namespace App\Services\Pallets\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * A month can't be closed or reopened: not ended yet, already closed, an
 * earlier month still open, a later month closed, no reason given.
 */
final class PalletMonthCloseRefused extends StockException {}
