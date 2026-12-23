<?php

namespace App\Livewire\Pallets\Concerns;

use App\Models\Customer;
use App\Models\User;
use App\Services\Pallets\PalletLedgerService;
use App\Support\CompanyTime;
use App\Support\DateRange;
use App\Support\Format;
use App\Support\Pallets\PalletLedger;
use App\Support\Pallets\PalletMovements;
use App\Support\Pallets\PalletScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;

/**
 * The start of every daily tracker form: Customer, Warehouse, Storage status
 * (view: x-tracker-scope) and Date, with what may be chosen and what is wrong.
 */
trait PicksScope
{
    public string $customerId = '';

    public string $warehouseId = '';

    public string $storageStatus = '';

    public string $date = '';

    /** Customer, warehouse and storage status, once all three are chosen. */
    protected function scope(): ?PalletScope
    {
        return $this->missingScope() === [] ? new PalletScope($this->warehouseId, $this->customerId, $this->storageStatus) : null;
    }

    /**
     * What isn't chosen yet, property => message.
     *
     * @return array<string, string>
     */
    protected function missingScope(): array
    {
        return array_filter([
            'customerId' => array_key_exists($this->customerId, $this->customerOptions()) ? null : __('tracker.errors.customer_required'),
            'warehouseId' => array_key_exists($this->warehouseId, $this->warehouseOptions()) ? null : __('tracker.errors.warehouse_not_allowed'),
            'storageStatus' => array_key_exists($this->storageStatus, PalletMovements::storageOptions()) ? null : __('tracker.errors.storage_required'),
        ]);
    }

    /** The chosen names, for messages: customer, status, warehouse. Only with a complete scope(). */
    protected function scopeNames(): array
    {
        return [
            'customer' => $this->customerOptions()[$this->customerId],
            'status' => PalletMovements::storageOptions()[$this->storageStatus],
            'warehouse' => $this->warehouseOptions()[$this->warehouseId],
        ];
    }

    protected function day(): ?CarbonImmutable
    {
        $day = DateRange::day($this->date);

        return $day === '' ? null : CarbonImmutable::parse($day);
    }

    /** Why nothing can be dated on the chosen day: in the future, in a closed month or before the opening. */
    protected function dateProblem(): ?string
    {
        $date = $this->day();

        if ($date === null) {
            return null;
        }

        if ($date->toDateString() > CompanyTime::today()->toDateString()) {
            return __('tracker.errors.future_date');
        }

        $warehouse = $this->warehouseOptions()[$this->warehouseId] ?? null;

        if ($warehouse !== null && app(PalletLedgerService::class)->isClosed($this->warehouseId, $date)) {
            return __('tracker.errors.month_closed', ['month' => Format::month($date), 'warehouse' => $warehouse]);
        }

        $scope = $this->scope();
        $opening = $scope === null ? null : PalletLedger::opening($scope);

        return $opening !== null && $date->toDateString() < $opening->movement_date->toDateString()
            ? __('tracker.errors.before_opening', ['date' => Format::date($opening->movement_date)])
            : null;
    }

    /**
     * Active customers, id => name.
     *
     * @return array<string, string>
     */
    protected function customerOptions(): array
    {
        return once(fn () => Customer::query()->where('active', true)->orderBy('name')->pluck('name', 'id')->all());
    }

    /**
     * The user's warehouses, id => name.
     *
     * @return array<string, string>
     */
    protected function warehouseOptions(): array
    {
        return $this->user()->assignedWarehouses()->pluck('name', 'id')->all();
    }

    protected function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
