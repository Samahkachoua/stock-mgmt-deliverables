<?php

namespace App\Services\Pallets\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * A daily tracker movement isn't complete or not allowed: no customer,
 * warehouse, storage status, type or date, a date in the future, quantities
 * that aren't whole numbers, no pallets and no loose boxes, wrapping or
 * overtime alone, a missing reason. $field is the form field.
 */
final class PalletEntryInvalid extends StockException {}
