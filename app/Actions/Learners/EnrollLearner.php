<?php

namespace App\Actions\Learners;

use App\Enums\AuditCategory;
use App\Enums\CourseCategory;
use App\Enums\EnrollmentStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Learner;
use App\Models\Unit;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Enrolls a learner in a published course, starting at its first division and unit.
 * A previously archived enrollment is reactivated with its progress intact.
 */
class EnrollLearner
{
    public function handle(Learner $learner, Course $course): Enrollment
    {
        if ($course->published_version_id === null) {
            throw BusinessRuleException::make('COURSE_NOT_PUBLISHED');
        }

        if ($course->isOffline()) {
            throw BusinessRuleException::make('COURSE_OFFLINE');
        }

        $this->ensureAudienceMatches($learner, $course);

        $existing = $learner->enrollments()->where('course_id', $course->id)->first();

        if ($existing?->status === EnrollmentStatus::Active) {
            throw BusinessRuleException::make('ALREADY_ENROLLED');
        }

        return DB::transaction(function () use ($learner, $course, $existing): Enrollment {
            if ($existing !== null) {
                $existing->update(['status' => EnrollmentStatus::Active, 'archived_at' => null]);
                $enrollment = $existing;
            } else {
                $firstDivision = Division::query()->inVersion($course->published_version_id)->orderBy('sort_order')->first();
                $firstUnit = $firstDivision === null ? null : Unit::query()
                    ->where('division_id', $firstDivision->id)
                    ->orderBy('sort_order')
                    ->first();

                $enrollment = $learner->enrollments()->create([
                    'course_id' => $course->id,
                    'current_division_uid' => $firstDivision?->uid,
                    'current_unit_uid' => $firstUnit?->uid,
                    'progress_percent' => 0,
                    'status' => EnrollmentStatus::Active,
                ]);
            }

            Audit::record('learner.enrolled', AuditCategory::Access, $learner, "{$learner->name} › {$course->name}", [
                'course_id' => $course->id,
                'reactivated' => $existing !== null,
            ]);

            return $enrollment;
        });
    }

    private function ensureAudienceMatches(Learner $learner, Course $course): void
    {
        $mismatch = ($course->category === CourseCategory::ChildrenOnly && $learner->is_adult)
            || ($course->category === CourseCategory::Adults && ! $learner->is_adult);

        if ($mismatch) {
            throw BusinessRuleException::make('COURSE_AUDIENCE_MISMATCH', replace: ['audience' => $course->category->label()]);
        }
    }
}
