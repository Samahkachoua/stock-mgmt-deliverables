<?php

namespace App\Support\Pallets;

/**
 * What a daily tracker balance belongs to: one warehouse, one customer, one
 * storage status. Every movement and every pallet_day row has one.
 */
final class PalletScope
{
    public function __construct(
        public readonly string $warehouseId,
        public readonly string $customerId,
        public readonly string $storageStatus,
    ) {}

    public function key(): string
    {
        return $this->warehouseId.':'.$this->customerId.':'.$this->storageStatus;
    }

    public function equals(self $other): bool
    {
        return $this->key() === $other->key();
    }

    /**
     * The columns that name it, for a query's where().
     *
     * @return array{warehouse_id: string, customer_id: string, storage_status: string}
     */
    public function where(string $prefix = ''): array
    {
        return [
            $prefix.'warehouse_id' => $this->warehouseId,
            $prefix.'customer_id' => $this->customerId,
            $prefix.'storage_status' => $this->storageStatus,
        ];
    }
}
