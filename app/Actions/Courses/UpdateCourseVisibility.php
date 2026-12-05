<?php

namespace App\Actions\Courses;

use App\Enums\AuditCategory;
use App\Models\Course;
use App\Models\Division;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Visibility is set once for ALL schools (rule 9): the course switch "ظاهر لكل المدارس" and the
 * per-division chips. It is a setting, not content, so it applies to the published version and
 * to the current draft at once — no new version is needed.
 */
class UpdateCourseVisibility
{
    /**
     * @param  array<string, bool>  $divisions  division uid => visible to students
     */
    public function handle(Course $course, ?bool $visibleToAllSchools, array $divisions): Course
    {
        return DB::transaction(function () use ($course, $visibleToAllSchools, $divisions): Course {
            if ($visibleToAllSchools !== null) {
                $course->update(['visible_to_all_schools' => $visibleToAllSchools]);
            }

            $versionIds = array_filter([$course->published_version_id, $course->draft_version_id]);

            foreach ($divisions as $uid => $visible) {
                Division::query()->whereIn('course_version_id', $versionIds)->where('uid', $uid)
                    ->update(['is_visible_to_students' => $visible]);
            }

            Audit::record('course.visibility_changed', AuditCategory::Content, $course, $course->name, [
                'visible_to_all_schools' => $visibleToAllSchools,
                'divisions' => $divisions,
            ]);

            return $course;
        });
    }
}
