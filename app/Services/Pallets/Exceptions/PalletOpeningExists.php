<?php

namespace App\Services\Pallets\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * The scope already has its Opening; corrections are made with an adjustment.
 */
final class PalletOpeningExists extends StockException {}
