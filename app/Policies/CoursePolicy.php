<?php

namespace App\Policies;

use App\Enums\PlatformRole;
use App\Models\Course;
use App\Models\User;

/**
 * Courses: every platform role may read; the owner and central editors build content;
 * only the owner decides visibility, publishes, archives and deletes (docs/api-conventions.md §10).
 * An archived course is read-only for everyone until it is restored.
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
        return $this->isBuilder($user) && ! $course->isArchived();
    }

    public function manageAxes(User $user, Course $course): bool
    {
        return $this->isBuilder($user) && ! $course->isArchived();
    }

    public function manageVersions(User $user, Course $course): bool
    {
        return $this->isBuilder($user) && ! $course->isArchived();
    }

    public function changeVisibility(User $user, Course $course): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner) && ! $course->isArchived();
    }

    public function publish(User $user, Course $course): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner) && ! $course->isArchived();
    }

    /**
     * Archive and restore (أرشفة / استعادة): the owner.
     */
    public function archive(User $user, Course $course): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }

    /**
     * Delete a course that was never published and is not used anywhere: the owner.
     */
    public function delete(User $user, Course $course): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }

    private function isBuilder(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::CentralContentEditor);
    }
}
