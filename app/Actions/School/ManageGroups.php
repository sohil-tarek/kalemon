<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Enums\UserStatus;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\LearnerGroup;
use App\Services\Portal\TeacherGradingHook;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Class groups of a school. The single place that assigns teachers to groups: the teachers page
 * (bulk assign) and the groups page use it.
 */
class ManageGroups
{
    public function __construct(private TeacherGradingHook $grading) {}

    /**
     * Adds the teachers to the group (and the group's course to their courses). Disabled teachers
     * are skipped.
     *
     * @param  Collection<int, InstitutionMember>  $teachers
     * @return array{assigned: list<int>, failed: list<array{id: int, reason: string}>}
     */
    public function assignTeachers(LearnerGroup $group, Collection $teachers, Institution $school): array
    {
        $assigned = [];
        $failed = [];

        DB::transaction(function () use ($group, $teachers, $school, &$assigned, &$failed): void {
            foreach ($teachers as $teacher) {
                if ($teacher->status === UserStatus::Suspended) {
                    $failed[] = ['id' => $teacher->id, 'reason' => 'disabled'];

                    continue;
                }

                $group->teachers()->syncWithoutDetaching([$teacher->id]);
                $teacher->courses()->syncWithoutDetaching([$group->course_id]);
                $this->grading->teacherGroupsChanged($teacher, $teacher->groups()->pluck('learner_groups.id')->all());
                $assigned[] = $teacher->id;
            }

            if ($assigned !== []) {
                Audit::record('school.group_teachers_assigned', AuditCategory::Institutions, $group, $group->name, [
                    'teacher_ids' => $assigned,
                ], $school->id);
            }
        });

        return ['assigned' => $assigned, 'failed' => $failed];
    }
}
