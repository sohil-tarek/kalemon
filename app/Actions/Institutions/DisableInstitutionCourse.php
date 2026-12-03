<?php

namespace App\Actions\Institutions;

use App\Enums\AuditCategory;
use App\Enums\EnrollmentStatus;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Switches a course off for a school. Students' progress in it is archived — never deleted (rule 11).
 */
class DisableInstitutionCourse
{
    public function handle(Institution $institution, Course $course): Institution
    {
        return DB::transaction(function () use ($institution, $course): Institution {
            $institution->courses()->updateExistingPivot($course->id, [
                'is_enabled' => false,
                'disabled_at' => now(),
            ]);

            $archived = Enrollment::query()
                ->where('course_id', $course->id)
                ->whereIn('learner_id', $institution->learners()->select('id'))
                ->where('status', EnrollmentStatus::Active)
                ->update(['status' => EnrollmentStatus::Archived, 'archived_at' => now()]);

            Audit::record('institution.course_disabled', AuditCategory::Institutions, $institution, "{$institution->name} › {$course->name}", [
                'course_id' => $course->id,
                'archived_enrollments' => $archived,
            ]);

            return $institution;
        });
    }
}
