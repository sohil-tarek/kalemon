<?php

namespace App\Http\Controllers\Api\V1\Platform\Content;

use App\Http\Requests\Platform\Content\DivisionRequest;
use App\Http\Resources\DivisionResource;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Support\ContentImage;
use App\Support\JsonApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * Divisions (levels / grades / stages) of a version. Includes: units, units.lessons, vocabularyItems.
 */
class DivisionController extends ContentController
{
    protected function model(): string
    {
        return Division::class;
    }

    protected function resource(): string
    {
        return DivisionResource::class;
    }

    protected function parameter(): string
    {
        return 'division';
    }

    protected function scopeList(Builder $query): void
    {
        $query->withCount('units');
    }

    protected function includes(): array
    {
        return ['units', 'units.lessons', 'vocabularyItems'];
    }

    protected function pageSize(): int
    {
        return JsonApiPagination::PLATFORM_LIST_SIZE;
    }

    #[Authorize('update', 'course')]
    public function store(DivisionRequest $request, Course $course, CourseVersion $version): JsonResponse
    {
        return $this->created($this->editor->create($version, Division::class, [
            ...$request->safe()->except('image'),
            ...$this->uploadedImage($request),
            'sort_order' => (int) Division::query()->inVersion($version)->max('sort_order') + 1,
            'is_visible_to_students' => false,
        ]));
    }

    #[Authorize('update', 'course')]
    public function update(DivisionRequest $request, Course $course, CourseVersion $version, Division $division): DivisionResource
    {
        $previous = $division->image_path;
        $division = $this->editor->update($division, [
            ...$request->safe()->except('image'),
            ...$this->uploadedImage($request),
        ]);
        ContentImage::forget($previous === $division->image_path ? null : $previous);

        return new DivisionResource($division);
    }
}
