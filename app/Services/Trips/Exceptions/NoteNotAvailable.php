<?php

namespace App\Services\Trips\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * A Delivery note can't go on this trip: another customer, warehouse or date,
 * or not Dispatched / Delivered ("DN-ACME-2026-000045 isn't dispatched or
 * delivered, or was cancelled meanwhile, and can't be added"). $row is the note's id.
 */
final class NoteNotAvailable extends StockException {}
