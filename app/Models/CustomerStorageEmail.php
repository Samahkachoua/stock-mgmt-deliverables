<?php

namespace App\Models;

use App\Models\Concerns\CustomerScoped;
use App\Models\Concerns\HasNumericKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer's warehouse address for some storage statuses (Settings ›
 * Storage emails). When an Order of the customer is confirmed, the address
 * gets the Delivery note with only the lines whose item has one of these
 * statuses (App\Support\Deliveries\StorageEmailNotifier).
 *
 * @property string $id
 * @property string $customer_id
 * @property string $email trimmed, lower case
 * @property list<string> $storage_statuses storage_status codes, at least one
 * @property bool $active
 */
class CustomerStorageEmail extends Model
{
    use CustomerScoped, HasNumericKey;

    protected $table = 'customer_storage_email';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'customer_id',
        'email',
        'storage_statuses',
        'active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'storage_statuses' => 'array',
            'active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
