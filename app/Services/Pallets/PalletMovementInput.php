<?php

namespace App\Services\Pallets;

use Carbon\CarbonImmutable;

/**
 * A daily tracker movement as the form (or the import) gives it: quantities
 * as typed, checked by PalletLedgerService. Empty quantities mean 0; an empty
 * CBM means "not recorded". The operations are $transactionId and / or
 * $transactionIds (several ticked together: the quantities are their total).
 */
final class PalletMovementInput
{
    public function __construct(
        public readonly string $customerId,
        public readonly string $warehouseId,
        public readonly string $storageStatus,
        public readonly CarbonImmutable $date,
        public readonly string $type,
        public readonly ?string $transactionId,
        public readonly string $pallets = '',
        public readonly string $looseBoxes = '',
        public readonly string $pieces = '',
        public readonly string $cbm = '',
        public readonly string $palletsWrapped = '',
        public readonly string $handledPallets = '',
        public readonly string $overtime = '',
        public readonly ?string $remarks = null,
        public readonly ?string $requestId = null,
        /** @var list<string> */
        public readonly array $transactionIds = [],
    ) {}

    /**
     * Every operation the movement belongs to, once each, as given.
     *
     * @return list<string>
     */
    public function operations(): array
    {
        $ids = [...($this->transactionId === null ? [] : [$this->transactionId]), ...$this->transactionIds];

        return array_values(array_unique(array_filter($ids, fn (string $id) => $id !== '')));
    }
}
