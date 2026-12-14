<?php

namespace App\Policies;

use App\Models\Trip;
use App\Models\User;

/**
 * Trips: trip.view / trip.create / trip.edit (editing includes the payment
 * status), always in one of the user's warehouses. TripService checks the
 * same again: the buttons are only UI.
 */
class TripPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('trip.view');
    }

    public function view(User $user, Trip $trip): bool
    {
        return $user->hasPermission('trip.view') && $user->canAccessWarehouse((string) $trip->warehouse_id);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('trip.create');
    }

    public function update(User $user, Trip $trip): bool
    {
        return $user->hasPermission('trip.edit') && $user->canAccessWarehouse((string) $trip->warehouse_id);
    }
}
