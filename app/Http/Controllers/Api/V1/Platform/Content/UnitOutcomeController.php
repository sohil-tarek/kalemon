<?php

namespace App\Http\Controllers\Api\V1\Platform\Content;

use App\Exceptions\BusinessRuleException;
use App\Http\Requests\Platform\Content\UnitOutcomeRequest;
use App\Http\Resources\UnitOutcomeResource;
use App\Models\Axis;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Unit;
use App\Models\UnitOutcome;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * Unit learning outcomes (نواتج تعلّم الوحدة): at most one per axis per unit (rule 2).
 * The code is generated: brand-unit.axis, e.g. B-L1-01.L. Filter by unit: filter[unit]=<uid>.
 */
class UnitOutcomeController extends ContentController
{
    protected function model(): string
    {
        return UnitOutcome::class;
    }

    protected function resource(): string
    {
        return UnitOutcomeResource::class;
    }

    protected function parameter(): string
    {
        return 'unitOutcome';
    }

    protected function parent(): ?array
    {
        return ['unit', 'units', 'unit_id'];
    }

    protected function includes(): array
    {
        return ['axis', 'lessonOutcomes'];
    }

    protected function scopeList(Builder $query): void
    {
        $query->with('unit:id,uid')->withCount('lessonOutcomes');
    }

    #[Authorize('update', 'course')]
    public function store(UnitOutcomeRequest $request, Course $course, CourseVersion $version): JsonResponse
    {
        $unit = Unit::query()->inVersion($version)->where('uid', $request->input('unit_uid'))->firstOrFail();
        $axis = Axis::query()->findOrFail($request->integer('axis_id'));
        $this->ensureAxisFree($unit, $axis);

        return $this->created($this->editor->create($version, UnitOutcome::class, [
            'unit_id' => $unit->id,
            'axis_id' => $axis->id,
            'code' => $this->code($course, $unit, $axis),
            'text' => $request->input('text'),
        ]));
    }

    #[Authorize('update', 'course')]
    public function update(UnitOutcomeRequest $request, Course $course, CourseVersion $version, UnitOutcome $unitOutcome): UnitOutcomeResource
    {
        $changes = $request->validated();

        if (isset($changes['axis_id']) && $changes['axis_id'] !== $unitOutcome->axis_id) {
            $axis = Axis::query()->findOrFail($changes['axis_id']);
            $this->ensureAxisFree($unitOutcome->unit, $axis, $unitOutcome);
            $changes['code'] = $this->code($course, $unitOutcome->unit, $axis);
        }

        return new UnitOutcomeResource($this->editor->update($unitOutcome, $changes));
    }

    private function ensureAxisFree(Unit $unit, Axis $axis, ?UnitOutcome $except = null): void
    {
        $taken = $unit->outcomes()->where('axis_id', $axis->id)->when($except, fn (Builder $query) => $query->whereKeyNot($except->id))->exists();

        if ($taken) {
            throw BusinessRuleException::make('OUTCOME_AXIS_TAKEN');
        }
    }

    private function code(Course $course, Unit $unit, Axis $axis): string
    {
        return "{$course->brand->code}-{$unit->code}.{$axis->code}";
    }
}
