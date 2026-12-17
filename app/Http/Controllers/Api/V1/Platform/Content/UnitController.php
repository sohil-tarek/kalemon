<?php

namespace App\Http\Controllers\Api\V1\Platform\Content;

use App\Http\Requests\Platform\Content\UnitRequest;
use App\Http\Resources\UnitResource;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Unit;
use App\Support\ContentImage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * Units (الوحدات). Filter by division: filter[division]=<uid>. Includes: outcomes, lessons, lessons.elements.
 */
class UnitController extends ContentController
{
    protected function model(): string
    {
        return Unit::class;
    }

    protected function resource(): string
    {
        return UnitResource::class;
    }

    protected function parameter(): string
    {
        return 'unit';
    }

    protected function parent(): ?array
    {
        return ['division', 'divisions', 'division_id'];
    }

    protected function scopeList(Builder $query): void
    {
        $query->with('division:id,uid');
    }

    protected function includes(): array
    {
        return ['outcomes', 'lessons', 'lessons.elements'];
    }

    #[Authorize('update', 'course')]
    public function store(UnitRequest $request, Course $course, CourseVersion $version): JsonResponse
    {
        $division = Division::query()->inVersion($version)->where('uid', $request->input('division_uid'))->firstOrFail();

        return $this->created($this->editor->create($version, Unit::class, [
            ...$request->safe()->except(['division_uid', 'image']),
            ...$this->uploadedImage($request),
            'division_id' => $division->id,
            'sort_order' => (int) $division->units()->max('sort_order') + 1,
            'introduced_in_version_id' => $version->id,
        ]));
    }

    #[Authorize('update', 'course')]
    public function update(UnitRequest $request, Course $course, CourseVersion $version, Unit $unit): UnitResource
    {
        $previous = $unit->image_path;
        $unit = $this->editor->update($unit, [
            ...$request->safe()->except('image'),
            ...$this->uploadedImage($request),
        ]);
        ContentImage::forget($previous === $unit->image_path ? null : $previous);

        return new UnitResource($unit);
    }
}
