<?php

namespace App\Actions\Courses;

use App\Enums\AuditCategory;
use App\Exceptions\BusinessRuleException;
use App\Models\Course;
use App\Support\Audit;
use BackedEnum;
use Illuminate\Support\Facades\DB;

/**
 * Edits a course's details and the content types it may use. The code is fixed once the
 * course has been published (outcome codes and imports depend on it).
 */
class UpdateCourse
{
    /**
     * @param  array<string, mixed>  $changes
     * @param  list<int>|null  $contentTypeIds
     */
    public function handle(Course $course, array $changes, ?array $contentTypeIds = null): Course
    {
        if (isset($changes['code'])) {
            $changes['code'] = strtoupper($changes['code']);

            if ($changes['code'] !== $course->code && $course->published_version_id !== null) {
                throw BusinessRuleException::make('COURSE_CODE_LOCKED');
            }
        }

        return DB::transaction(function () use ($course, $changes, $contentTypeIds): Course {
            $course->fill($changes);
            $dirty = array_keys($course->getDirty());
            $before = collect($dirty)->mapWithKeys(fn (string $key): array => [$key => $this->plain($course->getOriginal($key))])->all();
            $course->save();

            $typeChanges = $contentTypeIds === null ? null : $course->contentTypes()->sync($contentTypeIds);
            $typesChanged = $typeChanges !== null && ($typeChanges['attached'] !== [] || $typeChanges['detached'] !== []);

            if ($dirty !== [] || $typesChanged) {
                Audit::record('course.updated', AuditCategory::Content, $course, $course->name, array_filter([
                    'before' => $before ?: null,
                    'after' => collect($dirty)->mapWithKeys(fn (string $key): array => [$key => $this->plain($course->{$key})])->all() ?: null,
                    'content_types' => $typesChanged ? $typeChanges : null,
                ]));
            }

            return $course;
        });
    }

    private function plain(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
