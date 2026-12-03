<?php

namespace App\Policies;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\User;

/**
 * Platform-team management (business.md §2.1): only the owner manages the team.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }

    public function view(User $user, User $member): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner) && $member->isPlatformUser();
    }

    public function create(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }

    public function update(User $user, User $member): bool
    {
        return $this->view($user, $member);
    }

    public function suspend(User $user, User $member): bool
    {
        return $this->view($user, $member) && $member->status !== UserStatus::Suspended;
    }

    public function activate(User $user, User $member): bool
    {
        return $this->view($user, $member) && $member->status === UserStatus::Suspended;
    }

    public function resendInvitation(User $user, User $member): bool
    {
        return $this->view($user, $member) && $member->status === UserStatus::Invited;
    }
}
