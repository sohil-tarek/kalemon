<?php

namespace App\Policies;

use App\Enums\PlatformRole;
use App\Models\Badge;
use App\Models\User;

/**
 * Badge library: the whole platform team reads; the owner and central content editors add,
 * change and switch status; only the owner deletes.
 */
class BadgePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformUser();
    }

    public function view(User $user, Badge $badge): bool
    {
        return $user->isPlatformUser();
    }

    public function create(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::CentralContentEditor);
    }

    public function update(User $user, Badge $badge): bool
    {
        return $this->create($user);
    }

    public function changeStatus(User $user, Badge $badge): bool
    {
        return $this->create($user);
    }

    public function delete(User $user, Badge $badge): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }
}
