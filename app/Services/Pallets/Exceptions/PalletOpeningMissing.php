<?php

namespace App\Services\Pallets\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * The scope has no Opening yet: its first movement must be its Opening
 * ("Set the opening for Acme · Frozen in Jeddah first").
 */
final class PalletOpeningMissing extends StockException {}
