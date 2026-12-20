<?php

namespace App\Actions\Institutions;

use App\Enums\AuditCategory;
use App\Enums\EnrollmentStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Switches a course on for a school (تفعيل كورس). Only published courses can be switched on
 * (rule 10). Progress archived by an earlier switch-off is restored.
 */
class EnableInstitutionCourse
{
    public function handle(Institution $institution, Course $course): Institution
    {
        if ($course->isArchived()) {
            throw BusinessRuleException::make('COURSE_ARCHIVED');
        }

        if ($course->published_version_id === null) {
            throw BusinessRuleException::make('COURSE_NOT_PUBLISHED');
        }

        if ($course->isOffline()) {
            throw BusinessRuleException::make('COURSE_OFFLINE');
        }

        return DB::transaction(function () use ($institution, $course): Institution {
            $institution->courses()->syncWithoutDetaching([$course->id => [
                'is_enabled' => true,
                'enabled_at' => now(),
                'disabled_at' => null,
                'enabled_by' => request()->user()?->getKey(),
            ]]);

            $restored = Enrollment::query()
                ->where('course_id', $course->id)
                ->whereIn('learner_id', $institution->learners()->select('id'))
                ->where('status', EnrollmentStatus::Archived)
                ->update(['status' => EnrollmentStatus::Active, 'archived_at' => null]);

            Audit::record('institution.course_enabled', AuditCategory::Institutions, $institution, "{$institution->name} › {$course->name}", [
                'course_id' => $course->id,
                'restored_enrollments' => $restored,
            ]);

            return $institution;
        });
    }
}
