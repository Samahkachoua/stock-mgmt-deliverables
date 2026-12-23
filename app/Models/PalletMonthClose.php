<?php

namespace App\Models;

use App\Models\Concerns\HasNumericKey;
use App\Models\Concerns\WarehouseScoped;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A month closed for a warehouse in the daily tracker: its movements can't be
 * added, changed or deleted while reopened_at is null. Reopening stamps the
 * row; closing again adds a new one.
 * Written only by App\Services\Pallets\PalletLedgerService.
 *
 * @property string $id
 * @property string $warehouse_id
 * @property CarbonImmutable $month the 1st of the month
 * @property CarbonImmutable $closed_at
 * @property string $closed_by
 * @property CarbonImmutable|null $reopened_at
 * @property string|null $reopened_by
 * @property string|null $reopen_reason
 */
class PalletMonthClose extends Model
{
    use HasNumericKey, WarehouseScoped;

    protected $table = 'pallet_month_close';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'month' => 'immutable_date',
            'closed_at' => 'immutable_datetime',
            'reopened_at' => 'immutable_datetime',
        ];
    }
}
