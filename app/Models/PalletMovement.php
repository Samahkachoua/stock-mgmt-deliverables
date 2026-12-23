<?php

namespace App\Models;

use App\Models\Concerns\CustomerScoped;
use App\Models\Concerns\HasNumericKey;
use App\Models\Concerns\WarehouseScoped;
use App\Support\Pallets\PalletMovementTypes;
use App\Support\Pallets\PalletScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One row of the daily tracker: pallets (and boxes, pieces, CBM, wrapping,
 * handled-only pallets, overtime) in or out of one warehouse for one customer
 * and storage status, on one day, linking the operations it belongs to (one,
 * or several ticked together: its quantities are their total). Also a
 * scope's Opening and a count's adjustment. Only pallets make the balance
 * (pallet_day). Deleted rows stay, with deleted_at: use active().
 * Written only by App\Services\Pallets\PalletLedgerService.
 *
 * @property string $id
 * @property CarbonImmutable $movement_date
 * @property string $warehouse_id
 * @property string $customer_id
 * @property string $storage_status
 * @property string $movement_type
 * @property string|null $external_doc_no
 * @property string|null $other_warehouse_id
 * @property int $pallets
 * @property int $loose_boxes
 * @property int $pieces
 * @property string|null $cbm
 * @property int $pallets_wrapped
 * @property int $handled_pallets
 * @property int $overtime
 * @property int|null $counted_pallets
 * @property int|null $system_pallets
 * @property string|null $reason_code
 * @property string|null $remarks
 * @property string $source
 * @property string $created_by
 * @property CarbonImmutable|null $deleted_at
 */
class PalletMovement extends Model
{
    use CustomerScoped, HasNumericKey, WarehouseScoped;

    public const MANUAL = 'MANUAL';

    public const IMPORT = 'IMPORT';

    protected $table = 'pallet_movement';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'movement_date' => 'immutable_date',
            'pallets' => 'integer',
            'loose_boxes' => 'integer',
            'pieces' => 'integer',
            'pallets_wrapped' => 'integer',
            'handled_pallets' => 'integer',
            'overtime' => 'integer',
            'counted_pallets' => 'integer',
            'system_pallets' => 'integer',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    /**
     * Rows not deleted.
     *
     * @param  Builder<PalletMovement>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('deleted_at');
    }

    public function type(): PalletMovementType
    {
        return PalletMovementTypes::get($this->movement_type);
    }

    public function scope(): PalletScope
    {
        return new PalletScope((string) $this->warehouse_id, (string) $this->customer_id, $this->storage_status);
    }

    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    /** What it does to the balance: +pallets in, -pallets out. */
    public function effect(): int
    {
        return $this->type()->isIn() ? $this->pallets : -$this->pallets;
    }

    /**
     * Its operations (stock_transaction.id), in the order they were linked.
     *
     * @return list<string>
     */
    public function transactionIds(): array
    {
        return DB::table('pallet_movement_operation')->where('movement_id', $this->id)->orderBy('id')->pluck('transaction_id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
