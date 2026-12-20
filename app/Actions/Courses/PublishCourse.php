<?php

namespace App\Actions\Courses;

use App\Enums\AuditCategory;
use App\Enums\CourseStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Course;
use App\Services\CourseVersionService;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Publish / unpublish a whole course (نشر الكورس / إلغاء نشره).
 *
 * Unpublishing takes the course offline: its published version stays, so schools and learners
 * that already have it keep working, but it cannot be switched on for a new school or a new
 * learner until it is published again. Nothing is deleted.
 */
class PublishCourse
{
    public function __construct(private CourseVersionService $versions) {}

    /**
     * An offline course goes back online. A course that was never published publishes its
     * draft, which runs the publish checks first.
     */
    public function publish(Course $course, ?string $changeSummary = null): Course
    {
        if ($course->isLive()) {
            throw BusinessRuleException::make('COURSE_ALREADY_PUBLISHED');
        }

        if ($course->isOffline()) {
            return DB::transaction(function () use ($course): Course {
                $course->update(['status' => CourseStatus::Available]);
                Audit::record('course.published', AuditCategory::Content, $course, $course->name);

                return $course;
            });
        }

        $draft = $course->draftVersion ?? throw BusinessRuleException::make('NO_DRAFT_VERSION', 404);
        $this->versions->publish($draft, $changeSummary);

        return $course->refresh();
    }

    public function unpublish(Course $course): Course
    {
        if (! $course->isLive()) {
            throw BusinessRuleException::make('COURSE_NOT_LIVE');
        }

        return DB::transaction(function () use ($course): Course {
            $course->update(['status' => CourseStatus::UnderConstruction]);
            Audit::record('course.unpublished', AuditCategory::Content, $course, $course->name);

            return $course;
        });
    }
}
