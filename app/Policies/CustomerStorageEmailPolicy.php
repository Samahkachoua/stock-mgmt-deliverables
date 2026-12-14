<?php

namespace App\Policies;

use App\Models\CustomerStorageEmail;
use App\Models\User;

class CustomerStorageEmailPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('masterdata.manage');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('masterdata.manage');
    }

    public function update(User $user, CustomerStorageEmail $row): bool
    {
        return $user->hasPermission('masterdata.manage');
    }
}
