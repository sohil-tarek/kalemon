<?php

namespace App\Support;

use App\Models\Course;
use Illuminate\Database\Eloquent\Model;

/**
 * Finds versioned content of a course by its stable uid, preferring the draft (newest)
 * and falling back to the published version. Questions and exams point to content this way,
 * so they keep working across versions.
 */
class CourseContent
{
    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return TModel|null
     */
    public static function find(Course $course, string $model, ?string $uid): ?Model
    {
        if ($uid === null) {
            return null;
        }

        foreach (array_filter([$course->draft_version_id, $course->published_version_id]) as $versionId) {
            $row = $model::query()->where('course_version_id', $versionId)->where('uid', $uid)->first();

            if ($row !== null) {
                return $row;
            }
        }

        return null;
    }
}
