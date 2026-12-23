<?php

namespace App\Policies;

use App\Models\PalletMovement;
use App\Models\User;
use App\Services\Pallets\PalletLedgerService;

/**
 * Daily tracker movements: pallet.view / create / edit / delete / opening,
 * always in one of the user's warehouses, and changes only while the month is
 * open. PalletLedgerService checks the same again: the buttons are only UI.
 */
class PalletMovementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('pallet.view');
    }

    public function view(User $user, PalletMovement $movement): bool
    {
        return $user->hasPermission('pallet.view') && $user->canAccessWarehouse((string) $movement->warehouse_id);
    }

    public function create(User $user): bool
    {
        return ! $user->isCustomerUser() && $user->hasPermission('pallet.create');
    }

    /** Set a scope's Opening. */
    public function open(User $user): bool
    {
        return ! $user->isCustomerUser() && $user->hasPermission('pallet.opening');
    }

    /** Correct a balance after a count. */
    public function adjust(User $user): bool
    {
        return ! $user->isCustomerUser() && $user->hasPermission('pallet.adjust');
    }

    /** An Opening or an adjustment is never changed: an adjustment corrects it, or it is deleted. */
    public function update(User $user, PalletMovement $movement): bool
    {
        return $user->hasPermission('pallet.edit')
            && $movement->type()->linksDocument()
            && $movement->transactionIds() !== []
            && $this->changeable($user, $movement);
    }

    public function delete(User $user, PalletMovement $movement): bool
    {
        return $user->hasPermission('pallet.delete') && $this->changeable($user, $movement);
    }

    private function changeable(User $user, PalletMovement $movement): bool
    {
        return ! $user->isCustomerUser()
            && ! $movement->isDeleted()
            && $user->canAccessWarehouse((string) $movement->warehouse_id)
            && ! app(PalletLedgerService::class)->isClosed((string) $movement->warehouse_id, $movement->movement_date);
    }
}
