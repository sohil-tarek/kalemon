<?php

namespace App\Policies;

use App\Enums\LearnerStatus;
use App\Enums\PlatformRole;
use App\Models\Learner;
use App\Models\User;

/**
 * Independent learners belong to the platform. The owner manages them; technical support
 * may look them up (e.g. to help with access). Analytics sees only aggregate numbers.
 */
class LearnerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::TechnicalSupport);
    }

    public function view(User $user, Learner $learner): bool
    {
        return $this->viewAny($user) && $learner->isIndependent();
    }

    public function create(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }

    public function update(User $user, Learner $learner): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner) && $learner->isIndependent();
    }

    public function suspend(User $user, Learner $learner): bool
    {
        return $this->update($user, $learner) && $learner->status !== LearnerStatus::Suspended;
    }

    public function activate(User $user, Learner $learner): bool
    {
        return $this->update($user, $learner) && $learner->status === LearnerStatus::Suspended;
    }

    public function resendInvitation(User $user, Learner $learner): bool
    {
        return $this->update($user, $learner) && $learner->status === LearnerStatus::PendingInvite;
    }

    public function manageEnrollments(User $user, Learner $learner): bool
    {
        return $this->update($user, $learner);
    }

    /**
     * Personal-data export (تصدير بياناته). Logged with category `access`.
     */
    public function export(User $user, Learner $learner): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner) && $learner->isIndependent();
    }
}
