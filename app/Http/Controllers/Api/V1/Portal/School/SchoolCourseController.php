<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Enums\ContentStatus;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Unit;
use App\Services\Portal\SchoolContext;
use App\Support\BareqLessonPlayer;
use App\Support\ContentImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Published course content a school can read: divisions, units, lessons and lesson elements.
 */
class SchoolCourseController extends Controller
{
    /**
     * One switched-on course, with the published divisions, units and lessons.
     */
    public function show(Request $request, Course $course): JsonResponse
    {
        $this->assertEnabled($request, $course);

        $divisions = $course->published_version_id === null
            ? collect()
            : Division::query()
                ->where('course_version_id', $course->published_version_id)
                ->where('status', '!=', ContentStatus::Archived)
                ->orderBy('sort_order')
                ->with([
                    'units' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
                    'units.lessons' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
                ])
                ->get();

        return new JsonResponse(['data' => [
            'type' => 'courses',
            'id' => (string) $course->id,
            'attributes' => [
                'name' => $course->name,
                'code' => $course->code,
                'divisions' => $divisions->map(fn (Division $division): array => [
                    'uid' => $division->uid,
                    'code' => $division->code,
                    'name' => $division->name,
                    'image_url' => ContentImage::url($division->image_path),
                    'units' => $division->units->map(fn (Unit $unit): array => [
                        'uid' => $unit->uid,
                        'code' => $unit->code,
                        'title' => $unit->title,
                        'image_url' => ContentImage::url($unit->image_path),
                        'lessons' => $unit->lessons->map(fn (Lesson $lesson): array => [
                            'uid' => $lesson->uid,
                            'code' => $lesson->code,
                            'title' => $lesson->title,
                            'image_url' => ContentImage::url($lesson->image_path),
                        ])->values()->all(),
                    ])->values()->all(),
                ])->values()->all(),
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * One published lesson of a switched-on course, with its content elements.
     */
    public function lesson(Request $request, Course $course, Lesson $lesson): JsonResponse
    {
        $this->assertEnabled($request, $course);

        if ($course->published_version_id === null
            || $lesson->course_version_id !== $course->published_version_id
            || $lesson->status === ContentStatus::Archived) {
            abort(404);
        }

        $lesson->load([
            'unit:id,uid',
            'elements' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
        ]);

        return new JsonResponse(['data' => [
            'type' => 'lessons',
            'id' => $lesson->uid,
            'attributes' => [
                'code' => $lesson->code,
                'title' => $lesson->title,
                'image_url' => ContentImage::url($lesson->image_path),
                'unit_uid' => $lesson->unit->uid,
                'elements' => $lesson->elements->map(fn (LessonElement $element): array => [
                    'uid' => $element->uid,
                    'title' => $element->title,
                    'content_type_id' => $element->content_type_id,
                    'phase' => $element->phase->value,
                    'sort_order' => $element->sort_order,
                    'image_url' => ContentImage::url($element->image_path),
                    'data' => BareqLessonPlayer::withPublicUrl($element->data ?? []),
                ])->values()->all(),
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function assertEnabled(Request $request, Course $course): void
    {
        $school = app(SchoolContext::class)->schoolFor($request);

        $enabled = $school->courses()
            ->wherePivot('is_enabled', true)
            ->whereKey($course->id)
            ->exists();

        abort_unless($enabled, 404);
    }
}
