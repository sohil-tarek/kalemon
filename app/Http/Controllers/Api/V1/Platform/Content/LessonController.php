<?php

namespace App\Http\Controllers\Api\V1\Platform\Content;

use App\Http\Requests\Platform\Content\LessonRequest;
use App\Http\Resources\LessonResource;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Lesson;
use App\Models\Unit;
use App\Services\VersionPublishChecker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * Lessons (الدروس). Filter by unit: filter[unit]=<uid>. Includes: outcomes, elements.
 */
class LessonController extends ContentController
{
    protected function model(): string
    {
        return Lesson::class;
    }

    protected function resource(): string
    {
        return LessonResource::class;
    }

    protected function parameter(): string
    {
        return 'lesson';
    }

    protected function parent(): ?array
    {
        return ['unit', 'units', 'unit_id'];
    }

    protected function scopeList(Builder $query): void
    {
        $query->with('unit:id,uid');
    }

    protected function includes(): array
    {
        return ['outcomes', 'elements'];
    }

    #[Authorize('update', 'course')]
    public function store(LessonRequest $request, Course $course, CourseVersion $version): JsonResponse
    {
        $unit = Unit::query()->inVersion($version)->where('uid', $request->input('unit_uid'))->firstOrFail();

        return $this->created($this->editor->create($version, Lesson::class, [
            ...$request->safe()->except('unit_uid'),
            'unit_id' => $unit->id,
            'sort_order' => (int) $unit->lessons()->max('sort_order') + 1,
        ]));
    }

    #[Authorize('update', 'course')]
    public function update(LessonRequest $request, Course $course, CourseVersion $version, Lesson $lesson): LessonResource
    {
        return new LessonResource($this->editor->update($lesson, $request->validated()));
    }

    /**
     * The publish checks for this lesson only (rule 7): {blocking, warnings}.
     */
    #[Authorize('view', 'course')]
    public function publishChecks(Course $course, CourseVersion $version, Lesson $lesson, VersionPublishChecker $checker): JsonResponse
    {
        return new JsonResponse(['meta' => $checker->check($version, $lesson)], 200, ['Content-Type' => 'application/vnd.api+json']);
    }
}
