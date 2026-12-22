<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Enums\ContentStatus;
use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CurriculumController extends Controller
{
    use TeacherJson;

    public function __construct(private TeacherScope $scope) {}

    public function index(Request $request): JsonResponse
    {
        $courseId = (int) $request->validate(['course_id' => ['required', 'integer']])['course_id'];
        $this->assertCourse($courseId);
        $course = Course::query()->findOrFail($courseId);
        $levels = [];
        if ($course->published_version_id !== null) {
            $levels = Division::query()
                ->where('course_version_id', $course->published_version_id)
                ->where('status', '!=', ContentStatus::Archived)
                ->orderBy('sort_order')
                ->with([
                    'units' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
                    'units.lessons' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
                    'units.lessons.outcomes',
                ])
                ->get()
                ->map(fn (Division $division): array => [
                    'id' => $division->uid,
                    'title' => $division->name,
                    'units' => $division->units->map(fn ($unit): array => [
                        'id' => $unit->uid,
                        'title' => $unit->title,
                        'lessons' => $unit->lessons->map(fn (Lesson $lesson): array => [
                            'id' => $lesson->id,
                            'uid' => $lesson->uid,
                            'title' => $lesson->title,
                            'can_do' => $lesson->outcomes->first()?->text,
                        ])->all(),
                    ])->all(),
                ])->all();
        }

        return $this->json('teacher-curriculum-tree', $course->id, [
            'course_id' => $course->id,
            'name' => $course->name,
            'levels' => $levels,
        ]);
    }

    public function lesson(string $lessonKey): JsonResponse
    {
        $found = $this->findLesson($lessonKey);

        return $this->json('lessons', $found->id, [
            'uid' => $found->uid,
            'title' => $found->title,
            'items' => $this->lessonItems($found),
        ]);
    }

    public function items(string $lessonKey): JsonResponse
    {
        $found = $this->findLesson($lessonKey);

        return $this->json('lesson-items', $found->id, ['items' => $this->lessonItems($found)]);
    }

    private function findLesson(string $lessonKey): Lesson
    {
        $courseIds = $this->scope->groups()->pluck('course_id');
        $query = Lesson::query()->whereHas('unit.division', function ($query) use ($courseIds): void {
            $query->whereIn('course_version_id', Course::query()->whereIn('id', $courseIds)->pluck('published_version_id'));
        });

        return ctype_digit($lessonKey) ? $query->whereKey((int) $lessonKey)->firstOrFail() : $query->where('uid', $lessonKey)->firstOrFail();
    }

    /**
     * @return list<array{id: string, title: string}>
     */
    private function lessonItems(Lesson $lesson): array
    {
        return LessonElement::query()->where('lesson_id', $lesson->id)->where('status', '!=', ContentStatus::Archived)
            ->orderBy('sort_order')->get(['uid', 'title'])
            ->map(fn (LessonElement $element): array => ['id' => $element->uid, 'title' => $element->title])
            ->all();
    }

    private function assertCourse(int $courseId): void
    {
        abort_unless($this->scope->groups()->where('course_id', $courseId)->exists(), 404);
    }
}
