<?php

namespace App\Policies;

use App\Enums\PlatformRole;
use App\Models\SupportTicket;
use App\Models\User;

/**
 * Support tickets belong to technical support and the owner.
 */
class SupportTicketPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isSupport($user);
    }

    public function view(User $user, SupportTicket $ticket): bool
    {
        return $this->isSupport($user);
    }

    public function create(User $user): bool
    {
        return $this->isSupport($user);
    }

    public function update(User $user, SupportTicket $ticket): bool
    {
        return $this->isSupport($user);
    }

    private function isSupport(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::TechnicalSupport);
    }
}
