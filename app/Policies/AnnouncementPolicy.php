<?php

namespace App\Policies;

use App\Models\Announcement;
use App\Models\User;

/**
 * Settings › Announcements: each action has its own permission
 * (announcement.view / create / edit / delete).
 */
class AnnouncementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('announcement.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('announcement.create');
    }

    public function update(User $user, Announcement $announcement): bool
    {
        return $user->hasPermission('announcement.edit');
    }

    public function delete(User $user, Announcement $announcement): bool
    {
        return $user->hasPermission('announcement.delete');
    }
}
