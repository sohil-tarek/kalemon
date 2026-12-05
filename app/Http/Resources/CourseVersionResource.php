<?php

namespace App\Http\Resources;

use App\Models\Course;
use App\Models\CourseVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * @mixin CourseVersion
 */
class CourseVersionResource extends JsonApiResource
{
    /**
     * @var array<string, class-string>
     */
    public $relationships = [
        'divisions' => DivisionResource::class,
        'course' => CourseResource::class,
    ];

    /**
     * Courses already in memory for versions rendered inside a course response, so `meta.can`
     * does not load the course again per version (and no extra relationship is serialised).
     *
     * @var \WeakMap<CourseVersion, Course>|null
     */
    private static ?\WeakMap $knownCourses = null;

    public static function knownCourse(CourseVersion $version, Course $course): void
    {
        self::$knownCourses ??= new \WeakMap;
        self::$knownCourses[$version] = $course;
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        return [
            'course_id' => $this->course_id,
            'version_number' => $this->version_number,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'source' => $this->source->value,
            'source_label' => $this->source->label(),
            'change_summary' => $this->change_summary,
            'based_on_version_id' => $this->based_on_version_id,
            'published_at' => $this->published_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'divisions_count' => fn (): int => $this->divisions_count ?? $this->divisions()->count(),
            'units_count' => fn (): int => $this->units_count ?? $this->units()->count(),
            'lessons_count' => fn (): int => $this->lessons_count ?? $this->lessons()->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toMeta(Request $request): array
    {
        $viewer = $request->user();

        if ($viewer === null) {
            return [];
        }

        $isDraft = $this->isEditable();
        $course = $this->resource->relationLoaded('course')
            ? $this->resource->course
            : (self::$knownCourses[$this->resource] ?? $this->resource->course);

        return ['can' => [
            'edit_content' => $isDraft && $viewer->can('update', $course),
            'publish' => $isDraft && $viewer->can('publish', $course),
            'discard' => $isDraft && $course->published_version_id !== null && $viewer->can('manageVersions', $course),
        ]];
    }
}
