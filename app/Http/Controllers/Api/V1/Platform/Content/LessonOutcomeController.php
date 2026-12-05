<?php

namespace App\Http\Controllers\Api\V1\Platform\Content;

use App\Http\Requests\Platform\Content\LessonOutcomeRequest;
use App\Http\Resources\LessonOutcomeResource;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\UnitOutcome;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Illuminate\Validation\ValidationException;

/**
 * Lesson outcomes (نواتج الدرس). Each one feeds one outcome of the same unit; its axis comes
 * from there. Numbers (①, ②…) are given automatically. Filter by lesson: filter[lesson]=<uid>.
 */
class LessonOutcomeController extends ContentController
{
    protected function model(): string
    {
        return LessonOutcome::class;
    }

    protected function resource(): string
    {
        return LessonOutcomeResource::class;
    }

    protected function parameter(): string
    {
        return 'lessonOutcome';
    }

    protected function parent(): ?array
    {
        return ['lesson', 'lessons', 'lesson_id'];
    }

    protected function scopeList(Builder $query): void
    {
        $query->with(['lesson:id,uid', 'unitOutcome:id,uid,axis_id'])->withCount('elements');
    }

    protected function includes(): array
    {
        return ['unitOutcome'];
    }

    #[Authorize('update', 'course')]
    public function store(LessonOutcomeRequest $request, Course $course, CourseVersion $version): JsonResponse
    {
        $lesson = Lesson::query()->inVersion($version)->where('uid', $request->input('lesson_uid'))->firstOrFail();
        $feeds = $this->unitOutcomeOf($lesson, $request->input('unit_outcome_uid'));

        return $this->created($this->editor->create($version, LessonOutcome::class, [
            'lesson_id' => $lesson->id,
            'unit_outcome_id' => $feeds->id,
            'number' => (int) $lesson->outcomes()->max('number') + 1,
            'text' => $request->input('text'),
        ]));
    }

    #[Authorize('update', 'course')]
    public function update(LessonOutcomeRequest $request, Course $course, CourseVersion $version, LessonOutcome $lessonOutcome): LessonOutcomeResource
    {
        $changes = $request->safe()->only('text');

        if ($request->has('unit_outcome_uid')) {
            $changes['unit_outcome_id'] = $this->unitOutcomeOf($lessonOutcome->lesson, $request->input('unit_outcome_uid'))->id;
        }

        return new LessonOutcomeResource($this->editor->update($lessonOutcome, $changes));
    }

    /**
     * A lesson outcome may only feed an outcome of its own unit.
     */
    private function unitOutcomeOf(Lesson $lesson, string $uid): UnitOutcome
    {
        return $lesson->unit->outcomes()->where('uid', $uid)->first()
            ?? throw ValidationException::withMessages(['unit_outcome_uid' => __('validation.custom.unit_outcome_uid.same_unit')]);
    }
}
