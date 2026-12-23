<?php

namespace App\Services\Pallets\Exceptions;

use App\Services\Stock\Exceptions\StockException;

/**
 * The operation picked can't be linked by this movement: another customer,
 * warehouse or kind, or a status the type doesn't allow (a Delivery note not
 * dispatched, a cancelled Transfer). $field is "document".
 */
final class PalletDocumentInvalid extends StockException {}
