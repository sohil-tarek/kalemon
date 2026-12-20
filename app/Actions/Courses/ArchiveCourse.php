<?php

namespace App\Actions\Courses;

use App\Enums\AuditCategory;
use App\Enums\CourseStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\AuditLog;
use App\Models\Course;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Archive / restore a course (أرشفة الكورس). Nothing is deleted: an archived course and its
 * content stay readable, but nothing in it can change and it cannot be switched on for a new school.
 * Schools that already have it keep it.
 */
class ArchiveCourse
{
    public function archive(Course $course): Course
    {
        if ($course->isArchived()) {
            throw BusinessRuleException::make('COURSE_ARCHIVED');
        }

        return DB::transaction(function () use ($course): Course {
            $from = $course->status;
            $course->update(['status' => CourseStatus::Archived]);
            Audit::record('course.archived', AuditCategory::Content, $course, $course->name, ['from' => $from->value]);

            return $course;
        });
    }

    /**
     * Back to the status it had when archived; "available" when it has a published version and
     * no earlier status is known, otherwise "under construction".
     */
    public function restore(Course $course): Course
    {
        if (! $course->isArchived()) {
            throw BusinessRuleException::make('COURSE_NOT_ARCHIVED');
        }

        return DB::transaction(function () use ($course): Course {
            $course->update(['status' => $this->statusBeforeArchiving($course)]);
            Audit::record('course.restored', AuditCategory::Content, $course, $course->name);

            return $course;
        });
    }

    private function statusBeforeArchiving(Course $course): CourseStatus
    {
        if ($course->published_version_id === null) {
            return CourseStatus::UnderConstruction;
        }

        $from = AuditLog::query()
            ->where('action', 'course.archived')
            ->where('target_type', $course->getMorphClass())
            ->where('target_id', $course->getKey())
            ->latest('id')
            ->value('metadata')['from'] ?? null;

        return CourseStatus::tryFrom((string) $from) === CourseStatus::UnderConstruction
            ? CourseStatus::UnderConstruction
            : CourseStatus::Available;
    }
}
