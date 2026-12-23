<?php

namespace App\Services\Pallets\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * The operation already has a movement of this type for this warehouse and
 * storage status ("DN-ACME-2026-000045 is already in the tracker as Frozen").
 */
final class PalletDocumentTaken extends StockException {}
