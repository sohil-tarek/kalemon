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
use App\Models\Exam;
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
     * @return array<string, mixed>
     */
    public function tree(Learner $learner, Course $course): array
    {
        $enrollment = Enrollment::query()
            ->where('learner_id', $learner->id)
            ->where('course_id', $course->id)
            ->where('status', EnrollmentStatus::Active)
            ->first();

        $published = $course->published_version_id === null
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
        $visible = $published->where('is_visible_to_students', true)->values();
        $divisions = $visible->isNotEmpty() ? $visible : $published;

        $currentUnitUid = $enrollment?->current_unit_uid;
        $currentDivisionUid = $enrollment?->current_division_uid;
        if ($currentUnitUid === null) {
            $firstUnit = $divisions->first()?->units->first();
            $currentUnitUid = $firstUnit?->uid;
            $currentDivisionUid = $divisions->first()?->uid;
        }

        $exams = Exam::query()
            ->where('course_id', $course->id)
            ->where('status', ContentStatus::Published)
            ->whereIn('scope', [ExamScope::Division, ExamScope::Unit])
            ->orderBy('id')
            ->get();
        $divisionExams = $exams->where('scope', ExamScope::Division)->keyBy('division_uid');
        $unitExams = $exams->where('scope', ExamScope::Unit)->keyBy('unit_uid');

        $seenCurrent = false;
        $divisionRows = $divisions->map(function (Division $division) use ($currentUnitUid, $divisionExams, $unitExams, &$seenCurrent): array {
            $units = $division->units->map(function (Unit $unit) use ($currentUnitUid, $unitExams, &$seenCurrent): array {
                $locked = $seenCurrent;
                if ($unit->uid === $currentUnitUid) {
                    $seenCurrent = true;
                    $locked = false;
                }

                return [
                    'uid' => $unit->uid,
                    'code' => $unit->code,
                    'title' => $unit->title,
                    'image_url' => ContentImage::url($unit->image_path),
                    'locked' => $locked,
                    'current' => $unit->uid === $currentUnitUid,
                    'exam' => ExamResource::summary($unitExams->get($unit->uid)),
                    'lessons' => $unit->lessons->map(fn (Lesson $lesson): array => [
                        'uid' => $lesson->uid,
                        'code' => $lesson->code,
                        'title' => $lesson->title,
                        'image_url' => ContentImage::url($lesson->image_path),
                        'locked' => $locked,
                    ])->values()->all(),
                ];
            })->values()->all();

            return [
                'uid' => $division->uid,
                'code' => $division->code,
                'name' => $division->name,
                'image_url' => ContentImage::url($division->image_path),
                'exam' => ExamResource::summary($divisionExams->get($division->uid)),
                'units' => $units,
            ];
        })->values()->all();

        return [
            'name' => $course->name,
            'code' => $course->code,
            'progress_percent' => (float) ($enrollment?->progress_percent ?? 0),
            'current' => [
                'division_uid' => $currentDivisionUid,
                'unit_uid' => $currentUnitUid,
            ],
            'divisions' => $divisionRows,
        ];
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
     * The divisions after the one that holds the student's current unit are locked, like their
     * units in the tree.
     *
     * @param  array<string, mixed>  $tree
     * @return list<array<string, mixed>>
     */
    private function divisionRows(array $tree): array
    {
        $seenCurrent = false;

        return array_map(function (array $division) use (&$seenCurrent): array {
            $units = collect($division['units']);
            $locked = $seenCurrent;
            $current = $units->contains('current', true);
            $seenCurrent = $seenCurrent || $current;

            return [
                'uid' => $division['uid'],
                'code' => $division['code'],
                'name' => $division['name'],
                'image_url' => $division['image_url'],
                'locked' => $locked,
                'current' => $current,
                'units_count' => $units->count(),
                'lessons_count' => $units->sum(fn (array $unit): int => count($unit['lessons'])),
            ];
        }, $tree['divisions']);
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
