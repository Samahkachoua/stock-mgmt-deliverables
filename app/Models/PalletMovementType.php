<?php

namespace App\Models;

use App\Support\Transactions\TransactionTypes;
use Illuminate\Database\Eloquent\Model;

/**
 * A kind of daily tracker movement (OPENING, RECEIPT, TRANSFER_IN, DELIVERY,
 * TRANSFER_OUT, ADJUSTMENT_IN, ADJUSTMENT_OUT): its direction, the operation
 * it links and the statuses that operation may have. Data, not code
 * (CLAUDE.md rule 4): read through App\Support\Pallets\PalletMovementTypes.
 *
 * @property string $code
 * @property string $direction IN or OUT
 * @property string|null $document_type transaction_type.code
 * @property string|null $document_statuses Postgres array literal, see statuses()
 * @property bool $is_opening
 * @property bool $is_adjustment
 * @property int $display_order
 */
class PalletMovementType extends Model
{
    public const IN = 'IN';

    public const OUT = 'OUT';

    protected $table = 'pallet_movement_type';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_opening' => 'boolean',
            'is_adjustment' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    /**
     * Statuses the linked operation may have ("{DISPATCHED,POSTED}" → list).
     *
     * @return list<string>
     */
    public function statuses(): array
    {
        $raw = trim((string) $this->document_statuses, '{}');

        return $raw === '' ? [] : explode(',', $raw);
    }

    /** Links an operation (Receipt, Delivery note, Transfer). */
    public function linksDocument(): bool
    {
        return $this->document_type !== null;
    }

    public function isIn(): bool
    {
        return $this->direction === self::IN;
    }

    /** Links an operation that goes between two warehouses (a Transfer). */
    public function linksTransfer(): bool
    {
        return $this->document_type !== null && TransactionTypes::get($this->document_type)->requiresDestination();
    }

    /** Entered where a transfer arrives (its To warehouse), not where it leaves. */
    public function atDestination(): bool
    {
        return $this->linksTransfer() && $this->isIn();
    }
}
