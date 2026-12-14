<?php

namespace App\Services\Trips\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * A trip's header is not complete or not allowed (no note ticked, unknown
 * driver, cost out of range, a warehouse the user can't use). $field is the
 * form field: customer, warehouse, date, notes, driver, cost, note.
 */
final class TripInvalid extends StockException {}
