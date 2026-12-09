<?php

namespace App\Services\Portal;

use App\Models\InstitutionMember;

/**
 * What happens to a teacher's answers waiting for grading (`pending_grading_count`) when the
 * teacher is disabled, deleted or their groups change.
 *
 * Deliberately empty for now: the rules come with the teacher account page (grading). Every place
 * that changes a teacher already calls this class, so only this class will change then.
 */
class TeacherGradingHook
{
    public function teacherDisabled(InstitutionMember $teacher): void
    {
        // Decided later (teacher account page): hand pending items to another teacher, or keep them.
    }

    public function teacherDeleted(InstitutionMember $teacher): void
    {
        // Decided later. Today a teacher can only be deleted before their first login.
    }

    /**
     * @param  list<int>  $groupIds
     */
    public function teacherGroupsChanged(InstitutionMember $teacher, array $groupIds): void
    {
        // Decided later: whether pending items follow the group or stay with the teacher.
    }
}
