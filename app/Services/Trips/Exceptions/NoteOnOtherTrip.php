<?php

namespace App\Services\Trips\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * A Delivery note is on another trip already ("DN-ACME-2026-000045 is
 * already on trip TRP-ACME-2026-000003"). $row is the note's id.
 */
final class NoteOnOtherTrip extends StockException {}
