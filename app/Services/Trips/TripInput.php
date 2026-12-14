<?php

namespace App\Services\Trips;

use Carbon\CarbonImmutable;

/**
 * What the trip form sends to TripService::save().
 */
final readonly class TripInput
{
    /**
     * @param  string  $type  Trip::DELIVERY or Trip::TRANSFER (fixed once the trip exists)
     * @param  list<string>  $noteIds  the ticked Delivery notes or Transfers (stock_transaction.id)
     * @param  string  $cost  as typed, e.g. "300" or "450.50"
     * @param  string|null  $requestId  the form's submission token (new trips)
     */
    public function __construct(
        public string $customerId,
        public string $warehouseId,
        public CarbonImmutable $date,
        public array $noteIds,
        public string $driverId,
        public string $cost,
        public ?string $note,
        public string $paymentStatus,
        public ?string $requestId = null,
        public string $type = 'DELIVERY',
    ) {}
}
