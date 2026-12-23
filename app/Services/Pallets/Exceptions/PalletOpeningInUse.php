<?php

namespace App\Services\Pallets\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * The Opening can't be deleted while movements stand on it.
 */
final class PalletOpeningInUse extends StockException {}
