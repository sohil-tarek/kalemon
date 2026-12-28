<?php

namespace App\Services\Portal;

use App\Enums\ContentStatus;
use App\Enums\CourseStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\ExamScope;
use App\Http\Resources\ExamResource;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Learner;
use App\Models\Lesson;
use App\Models\Unit;
use App\Support\ContentImage;
use Illuminate\Support\Collection;

/**
 * Courses the logged-in student may open, with the published tree and lock state.
 */
class StudentCourses
{
    public function __construct(private StudentAccess $access) {}

    /**
     * @return Collection<int, Course>
     */
    public function courses(Learner $learner): Collection
    {
        $ids = $this->courseIds($learner);

        return Course::query()
            ->whereIn('id', $ids)
            ->where('status', CourseStatus::Available)
            ->whereNotNull('published_version_id')
            ->orderByDesc('is_pinned')
            ->orderBy('name')
            ->get();
    }

    public function course(Learner $learner, string $courseKey): Course
    {
        $course = $this->courses($learner)->first(function (Course $course) use ($courseKey): bool {
            return (string) $course->id === $courseKey
                || strcasecmp((string) $course->code, $courseKey) === 0;
        });

        abort_if($course === null, 404);

        return $course;
    }

    /**
     * @return array<string, mixed>
     */
    public function card(Learner $learner, Course $course): array
    {
        $tree = $this->tree($learner, $course);

        return [
            'name' => $course->name,
            'code' => $course->code,
            'levels_count' => count($tree['divisions']),
            'units_count' => collect($tree['divisions'])->sum(fn (array $division): int => count($division['units'])),
            'lessons_count' => collect($tree['divisions'])->sum(
                fn (array $division): int => collect($division['units'])->sum(fn (array $unit): int => count($unit['lessons']))
            ),
            'progress_percent' => $tree['progress_percent'],
            'current' => $tree['current'],
        ];
    }

    /**
     * What the student may open in this course now.
     */
    public function access(Learner $learner, Course $course): ContentAccess
    {
        return $this->access->resolve($learner, $course, $this->visibleDivisions($course), $this->enrollment($learner, $course));
    }

    /**
     * @return array<string, mixed>
     */
    public function tree(Learner $learner, Course $course): array
    {
        $enrollment = $this->enrollment($learner, $course);
        $divisions = $this->visibleDivisions($course);
        $access = $this->access->resolve($learner, $course, $divisions, $enrollment);
        $exam = function (ExamScope $scope, string $column, string $uid) use ($access): ?array {
            $found = $access->publishedExams->where('scope', $scope)->where($column, $uid)->last();

            return $found === null ? null : [
                ...ExamResource::summary($found),
                'max_attempts' => $access->maxAttempts($found->max_attempts),
                'locked' => ! $access->examOpen($found->id),
            ];
        };

        return [
            'name' => $course->name,
            'code' => $course->code,
            'progress_percent' => (float) ($enrollment?->progress_percent ?? 0),
            'current' => [
                'division_uid' => $access->currentDivisionUid,
                'unit_uid' => $access->currentUnitUid,
                'lesson_uid' => $access->currentLessonUid,
            ],
            'divisions' => $divisions->map(fn (Division $division): array => [
                'uid' => $division->uid,
                'code' => $division->code,
                'name' => $division->name,
                'image_url' => ContentImage::url($division->image_path),
                'locked' => ! $access->divisionOpen($division->uid),
                'current' => $division->uid === $access->currentDivisionUid,
                'exam' => $exam(ExamScope::Division, 'division_uid', $division->uid),
                'units' => $division->units->map(fn (Unit $unit): array => [
                    'uid' => $unit->uid,
                    'code' => $unit->code,
                    'title' => $unit->title,
                    'image_url' => ContentImage::url($unit->image_path),
                    'locked' => ! $access->unitOpen($unit->uid),
                    'current' => $unit->uid === $access->currentUnitUid,
                    'exam' => $exam(ExamScope::Unit, 'unit_uid', $unit->uid),
                    'lessons' => $unit->lessons->map(fn (Lesson $lesson): array => [
                        'uid' => $lesson->uid,
                        'code' => $lesson->code,
                        'title' => $lesson->title,
                        'image_url' => ContentImage::url($lesson->image_path),
                        'locked' => ! $access->lessonOpen($lesson->uid),
                        'exam' => $exam(ExamScope::Lesson, 'lesson_uid', $lesson->uid),
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    private function enrollment(Learner $learner, Course $course): ?Enrollment
    {
        return Enrollment::query()
            ->where('learner_id', $learner->id)
            ->where('course_id', $course->id)
            ->where('status', EnrollmentStatus::Active)
            ->first();
    }

    /**
     * The published divisions students may see, with their units and lessons in order.
     *
     * @return Collection<int, Division>
     */
    private function visibleDivisions(Course $course): Collection
    {
        if ($course->published_version_id === null) {
            return collect();
        }

        $published = Division::query()
            ->where('course_version_id', $course->published_version_id)
            ->where('status', '!=', ContentStatus::Archived)
            ->orderBy('sort_order')
            ->with([
                'units' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
                'units.lessons' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
            ])
            ->get();
        $visible = $published->where('is_visible_to_students', true)->values();

        return ($visible->isNotEmpty() ? $visible : $published)->toBase();
    }

    /**
     * The course's divisions only: no exam, units or lessons (see division()).
     *
     * @return list<array<string, mixed>>
     */
    public function divisions(Learner $learner, Course $course): array
    {
        return $this->divisionRows($this->tree($learner, $course));
    }

    /**
     * One division the student may see, with its exam and its units (without their lessons).
     *
     * @return array{course: Course, division: array<string, mixed>}
     */
    public function division(Learner $learner, string $divisionUid): array
    {
        $course = $this->courseOf($learner, Division::class, $divisionUid);

        $tree = $this->tree($learner, $course);
        $division = collect($this->divisionRows($tree))->firstWhere('uid', $divisionUid);
        abort_if($division === null, 404);

        $content = collect($tree['divisions'])->firstWhere('uid', $divisionUid);

        return [
            'course' => $course,
            'division' => [
                ...$division,
                'exam' => $content['exam'],
                'units' => array_map(fn (array $unit): array => [
                    ...array_diff_key($unit, ['lessons' => true]),
                    'lessons_count' => count($unit['lessons']),
                ], $content['units']),
            ],
        ];
    }

    /**
     * One unit the student may see, with its exam and its lessons.
     *
     * @return array{course: Course, unit: array<string, mixed>}
     */
    public function unit(Learner $learner, string $unitUid): array
    {
        $course = $this->courseOf($learner, Unit::class, $unitUid);

        foreach ($this->tree($learner, $course)['divisions'] as $division) {
            $unit = collect($division['units'])->firstWhere('uid', $unitUid);

            if ($unit !== null) {
                return [
                    'course' => $course,
                    'unit' => [
                        ...$unit,
                        'division_uid' => $division['uid'],
                        'lessons_count' => count($unit['lessons']),
                    ],
                ];
            }
        }

        abort(404);
    }

    /**
     * The student's course whose published version holds this division or unit.
     *
     * @param  class-string<Division|Unit>  $model
     */
    private function courseOf(Learner $learner, string $model, string $uid): Course
    {
        $courses = $this->courses($learner);
        $versionId = $model::query()
            ->where('uid', $uid)
            ->whereIn('course_version_id', $courses->pluck('published_version_id'))
            ->value('course_version_id');
        abort_if($versionId === null, 404);

        return $courses->firstWhere('published_version_id', $versionId);
    }

    /**
     * @param  array<string, mixed>  $tree
     * @return list<array<string, mixed>>
     */
    private function divisionRows(array $tree): array
    {
        return array_map(fn (array $division): array => [
            'uid' => $division['uid'],
            'code' => $division['code'],
            'name' => $division['name'],
            'image_url' => $division['image_url'],
            'locked' => $division['locked'],
            'current' => $division['current'],
            'units_count' => count($division['units']),
            'lessons_count' => array_sum(array_map(fn (array $unit): int => count($unit['lessons']), $division['units'])),
        ], $tree['divisions']);
    }

    /**
     * @return list<int>
     */
    private function courseIds(Learner $learner): array
    {
        $enrolled = Enrollment::query()
            ->where('learner_id', $learner->id)
            ->where('status', EnrollmentStatus::Active)
            ->pluck('course_id');

        $grouped = $learner->groups()->open()->pluck('learner_groups.course_id');
        $ids = $enrolled->merge($grouped)->unique()->filter()->values();

        if ($learner->institution_id === null) {
            return $ids->map(fn ($id): int => (int) $id)->all();
        }

        $enabled = $learner->institution()->firstOrFail()->courses()
            ->wherePivot('is_enabled', true)
            ->pluck('courses.id');

        return $ids->intersect($enabled)->map(fn ($id): int => (int) $id)->values()->all();
    }
}
