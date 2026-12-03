<?php

namespace App\Policies;

use App\Enums\InstitutionStatus;
use App\Enums\PlatformRole;
use App\Models\Institution;
use App\Models\User;

/**
 * Institutions: the owner manages them; support and analytics may read (business.md §2.1).
 */
class InstitutionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::TechnicalSupport, PlatformRole::PlatformAnalytics);
    }

    public function view(User $user, Institution $institution): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }

    public function update(User $user, Institution $institution): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }

    public function suspend(User $user, Institution $institution): bool
    {
        return $this->update($user, $institution) && $institution->status !== InstitutionStatus::Suspended;
    }

    public function activate(User $user, Institution $institution): bool
    {
        return $this->update($user, $institution) && $institution->status === InstitutionStatus::Suspended;
    }

    public function manageCourses(User $user, Institution $institution): bool
    {
        return $this->update($user, $institution);
    }

    public function manageAdmins(User $user, Institution $institution): bool
    {
        return $this->update($user, $institution);
    }
}
