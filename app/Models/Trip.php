<?php

namespace App\Models;

use App\Models\Concerns\CustomerScoped;
use App\Models\Concerns\HasNumericKey;
use App\Models\Concerns\WarehouseScoped;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A truck run (Outbound › Trips): one customer, one warehouse, one delivery
 * date, its driver, a cost typed by hand, a note and whether it is paid. It
 * carries Delivery notes or Transfers leaving its warehouse (trip_type; table
 * trip_note), never both, and changes nothing on them.
 * Written only by App\Services\Trips\TripService.
 *
 * @property string $id
 * @property string $doc_no
 * @property string $customer_id
 * @property string $warehouse_id
 * @property string $trip_type
 * @property CarbonImmutable $trip_date
 * @property string $driver_id
 * @property string $cost
 * @property string|null $note
 * @property string $payment_status
 * @property string $created_by
 */
class Trip extends Model
{
    use CustomerScoped, HasNumericKey, WarehouseScoped;

    /** What a trip carries (trip.trip_type). */
    public const DELIVERY = 'DELIVERY';

    public const TRANSFER = 'TRANSFER';

    /** Trip types in the order the form and the filter show them. */
    public const TYPES = [self::DELIVERY, self::TRANSFER];

    /** The operations each trip type carries: transaction_type.code. */
    public const TRANSACTION_TYPES = [self::DELIVERY => 'OUT', self::TRANSFER => 'TRANSFER'];

    public const NOT_PAID = 'NOT_PAID';

    public const PAID = 'PAID';

    /** Payment statuses in the order the form and the filter show them. */
    public const PAYMENT_STATUSES = [self::NOT_PAID, self::PAID];

    protected $table = 'trip';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'trip_date' => 'immutable_date',
            'paid_at' => 'immutable_datetime',
        ];
    }

    /** transaction_type.code of the operations it carries: OUT or TRANSFER. */
    public function transactionType(): string
    {
        return self::TRANSACTION_TYPES[$this->trip_type] ?? self::TRANSACTION_TYPES[self::DELIVERY];
    }

    public function isPaid(): bool
    {
        return $this->payment_status === self::PAID;
    }

    /**
     * @return BelongsTo<Driver, $this>
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }
}
