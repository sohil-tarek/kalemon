<?php

namespace App\Policies;

use App\Enums\PlatformRole;
use App\Models\Course;
use App\Models\User;

/**
 * Courses: every platform role may read; the owner and central editors build content;
 * only the owner decides visibility and publishes (docs/api-conventions.md §10).
 */
class CoursePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformUser();
    }

    public function view(User $user, Course $course): bool
    {
        return $user->isPlatformUser();
    }

    public function create(User $user): bool
    {
        return $this->isBuilder($user);
    }

    public function update(User $user, Course $course): bool
    {
        return $this->isBuilder($user);
    }

    public function manageAxes(User $user, Course $course): bool
    {
        return $this->isBuilder($user);
    }

    public function manageVersions(User $user, Course $course): bool
    {
        return $this->isBuilder($user);
    }

    public function changeVisibility(User $user, Course $course): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }

    public function publish(User $user, Course $course): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }

    private function isBuilder(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::CentralContentEditor);
    }
}
