<?php

namespace App\Actions\Courses;

use App\Enums\AuditCategory;
use App\Enums\VersionStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\ExamAttempt;
use App\Models\ExcelImport;
use App\Services\CourseVersionService;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a course with everything in it — only while it was never published and nobody uses it
 * (no school has it, no learner is enrolled, no exam was attempted). Otherwise: COURSE_IN_USE,
 * archive it instead. Same rule as units and lessons: published content is never deleted.
 */
class DeleteCourse
{
    public function __construct(private CourseVersionService $versions) {}

    public function handle(Course $course): void
    {
        $reasons = array_keys(array_filter([
            'published' => $course->published_version_id !== null
                || $course->versions()->whereIn('status', [VersionStatus::Published, VersionStatus::Archived])->exists(),
            'institutions' => $course->institutions()->exists(),
            'enrollments' => Enrollment::query()->where('course_id', $course->id)->exists(),
            'groups' => DB::table('learner_groups')->where('course_id', $course->id)->exists(),
            'exam_attempts' => ExamAttempt::query()->whereIn('exam_id', $course->exams()->select('id'))->exists(),
        ]));

        if ($reasons !== []) {
            throw BusinessRuleException::make('COURSE_IN_USE', meta: ['reasons' => $reasons]);
        }

        DB::transaction(function () use ($course): void {
            Audit::record('course.deleted', AuditCategory::Content, null, "{$course->name} ({$course->code})", ['course_id' => $course->id]);

            // Question bank and exams.
            $examIds = $course->exams()->pluck('id');
            DB::table('exam_questions')->whereIn('exam_id', $examIds)->delete();
            DB::table('exam_outcome_quotas')->whereIn('exam_id', $examIds)->delete();
            $course->exams()->delete();
            DB::table('question_options')->whereIn('question_id', $course->questions()->select('id'))->delete();
            $course->questions()->delete();

            // Versions and their content trees.
            $course->update(['draft_version_id' => null, 'published_version_id' => null]);
            ExcelImport::query()->where('course_id', $course->id)->update(['course_id' => null, 'resulting_version_id' => null]);
            $versions = $course->versions()->get();
            $course->versions()->update(['based_on_version_id' => null]);

            foreach ($versions as $version) {
                $this->versions->deleteTree($version);
            }

            DB::table('units')->whereIn('introduced_in_version_id', $versions->modelKeys())->update(['introduced_in_version_id' => null]);
            $course->versions()->delete();

            $course->axes()->delete();
            $course->contentTypes()->detach();
            $course->delete();
        });
    }
}
