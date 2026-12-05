<?php

namespace App\Actions\Courses;

use App\Enums\AuditCategory;
use App\Enums\CourseStatus;
use App\Exceptions\BusinessRuleException;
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
     * Back to "available" when it has a published version, otherwise "under construction".
     */
    public function restore(Course $course): Course
    {
        if (! $course->isArchived()) {
            throw BusinessRuleException::make('COURSE_NOT_ARCHIVED');
        }

        return DB::transaction(function () use ($course): Course {
            $course->update(['status' => $course->published_version_id !== null ? CourseStatus::Available : CourseStatus::UnderConstruction]);
            Audit::record('course.restored', AuditCategory::Content, $course, $course->name);

            return $course;
        });
    }
}
