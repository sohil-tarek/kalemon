<?php

namespace App\Services\Import;

use App\Actions\Courses\CreateCourse;
use App\Enums\ActiveStatus;
use App\Enums\ChangeState;
use App\Enums\ContentStatus;
use App\Enums\DivisionType;
use App\Enums\VersionSource;
use App\Models\Axis;
use App\Models\ContentType;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Services\CourseVersionService;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes a validated import plan into a new draft version (rule 20):
 * - create_course: the course and its draft 0.1 via the "New course" action;
 * - update_course: a new draft copied from the published version.
 * Rows are matched by code — new ones are added, known ones updated. Nothing is deleted.
 * Must run inside a DB transaction (the caller opens it).
 */
class ImportApplier
{
    /** @var array<string, int> */
    private array $axisIds = [];

    public function __construct(private CreateCourse $createCourse, private CourseVersionService $versions) {}

    /**
     * @param  array<string, mixed>  $plan
     */
    public function apply(array $plan, ?Course $course, string $changeSummary): CourseVersion
    {
        if ($plan['course'] !== null) {
            $course = $this->createCourse->handle([
                ...$plan['course'],
                'division_type' => DivisionType::from($plan['course']['division_type']),
                'divisions' => collect($plan['divisions'])->sortBy(fn (array $d): int => $d['order'] ?? PHP_INT_MAX)->values()
                    ->map(fn (array $d): array => ['code' => $d['code'], 'name' => $d['name']])->all(),
                'axes' => $plan['axes'] !== [] ? $plan['axes'] : null,
                'content_type_ids' => ContentType::query()->where('is_core', true)->where('status', ActiveStatus::Active)->pluck('id')->all(),
            ]);
            $version = $course->draftVersion()->firstOrFail();
        } else {
            $version = $this->versions->startDraft($course, $changeSummary);
            $this->addAxes($course, $plan['axes']);
        }

        $version->update(['source' => VersionSource::ExcelImport, 'change_summary' => $changeSummary]);
        $this->axisIds = $course->axes()->pluck('id', 'code')->all();
        $brand = $course->loadMissing('brand')->brand->code;

        $divisions = $this->divisions($version, $plan['divisions']);
        $units = $this->units($version, $plan['units'], $divisions);
        $unitOutcomes = $this->unitOutcomes($version, $plan['unit_outcomes'], $units, $brand);
        $lessons = $this->lessons($version, $plan['lessons'], $units);
        $this->lessonOutcomes($version, $plan['lesson_outcomes'], $lessons, $unitOutcomes);

        return $version;
    }

    /**
     * @param  list<array<string, mixed>>  $axes
     */
    private function addAxes(Course $course, array $axes): void
    {
        $next = (int) $course->axes()->max('sort_order');

        foreach ($axes as $axis) {
            $course->axes()->create([...$axis, 'sort_order' => ++$next, 'status' => ActiveStatus::Active]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, Division>
     */
    private function divisions(CourseVersion $version, array $rows): array
    {
        $all = Division::query()->inVersion($version)->get()->keyBy('code')->all();
        $next = (int) collect($all)->max('sort_order');

        foreach ($rows as $row) {
            $division = $all[$row['code']] ?? new Division(['course_version_id' => $version->id, 'code' => $row['code'], 'status' => ContentStatus::Draft, 'is_visible_to_students' => false]);
            $division->fill(array_filter(['name' => $row['name'], 'sort_order' => $row['order'] ?? ($division->exists ? null : ++$next)], fn ($v) => $v !== null));
            $division->save();
            $all[$row['code']] = $division;
        }

        return $all;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, Division>  $divisions
     * @return array<string, Unit>
     */
    private function units(CourseVersion $version, array $rows, array $divisions): array
    {
        $all = Unit::query()->inVersion($version)->get()->keyBy('code')->all();

        foreach ($rows as $row) {
            $unit = $all[$row['code']] ?? new Unit([
                'course_version_id' => $version->id, 'code' => $row['code'], 'status' => ContentStatus::Draft,
                'division_id' => $divisions[$row['division_code']]->id, 'introduced_in_version_id' => $version->id,
            ]);

            $order = $row['order'] ?? ($unit->exists ? null : $this->nextOrder($all, 'division_id', $unit->division_id));
            $unit->fill(array_filter([
                'title' => $row['title'],
                'dominant_axis_id' => $row['dominant_axis'] === null ? null : $this->axisIds[$row['dominant_axis']],
                'sort_order' => $order,
            ], fn ($v) => $v !== null));
            $this->save($unit);
            $all[$row['code']] = $unit;
        }

        return $all;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, Unit>  $units
     * @return array<string, UnitOutcome> keyed "unit code|axis code"
     */
    private function unitOutcomes(CourseVersion $version, array $rows, array $units, string $brand): array
    {
        $codes = array_flip($this->axisIds);
        $unitCodes = collect($units)->mapWithKeys(fn (Unit $unit): array => [$unit->id => $unit->code])->all();
        $all = UnitOutcome::query()->inVersion($version)->get()
            ->keyBy(fn (UnitOutcome $o): string => $unitCodes[$o->unit_id].'|'.$codes[$o->axis_id])->all();

        foreach ($rows as $row) {
            $key = $row['unit_code'].'|'.$row['axis'];
            $unit = $units[$row['unit_code']];
            $outcome = $all[$key] ?? new UnitOutcome([
                'course_version_id' => $version->id, 'status' => ContentStatus::Draft, 'unit_id' => $unit->id,
                'axis_id' => $this->axisIds[$row['axis']], 'code' => "{$brand}-{$unit->code}.{$row['axis']}",
            ]);
            $outcome->text = $row['text'];

            if (! $outcome->exists || $outcome->isDirty()) {
                $outcome->save();
                $this->touch($unit);
            }

            $all[$key] = $outcome;
        }

        return $all;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, Unit>  $units
     * @return array<string, Lesson>
     */
    private function lessons(CourseVersion $version, array $rows, array $units): array
    {
        $all = Lesson::query()->inVersion($version)->get()->keyBy('code')->all();

        foreach ($rows as $row) {
            $lesson = $all[$row['code']] ?? new Lesson([
                'course_version_id' => $version->id, 'code' => $row['code'], 'status' => ContentStatus::Draft,
                'unit_id' => $units[$row['unit_code']]->id,
            ]);

            $order = $row['order'] ?? ($lesson->exists ? null : $this->nextOrder($all, 'unit_id', $lesson->unit_id));
            $lesson->fill(array_filter(['title' => $row['title'], 'function' => $row['function'], 'sort_order' => $order], fn ($v) => $v !== null));

            if ($this->save($lesson)) {
                $this->touch($units[$row['unit_code']]);
            }

            $all[$row['code']] = $lesson;
        }

        return $all;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, Lesson>  $lessons
     * @param  array<string, UnitOutcome>  $unitOutcomes
     */
    private function lessonOutcomes(CourseVersion $version, array $rows, array $lessons, array $unitOutcomes): void
    {
        $lessonCodes = collect($lessons)->mapWithKeys(fn (Lesson $lesson): array => [$lesson->id => $lesson->code])->all();
        $unitCodes = Unit::query()->inVersion($version)->pluck('code', 'id')->all();
        $all = LessonOutcome::query()->inVersion($version)->get()
            ->keyBy(fn (LessonOutcome $o): string => $lessonCodes[$o->lesson_id].'|'.$o->number)->all();

        foreach ($rows as $row) {
            $lesson = $lessons[$row['lesson_code']];
            $feeds = $unitOutcomes[$unitCodes[$lesson->unit_id].'|'.$row['feeds']];
            $outcome = $all[$row['lesson_code'].'|'.$row['number']] ?? new LessonOutcome([
                'course_version_id' => $version->id, 'status' => ContentStatus::Draft, 'lesson_id' => $lesson->id, 'number' => $row['number'],
            ]);
            $outcome->fill(['text' => $row['text'], 'unit_outcome_id' => $feeds->id]);

            if (! $outcome->exists || $outcome->isDirty()) {
                $outcome->save();
                $this->touch($lesson);
            }
        }
    }

    /**
     * Saves a unit or lesson, marking it added / modified in this draft. Returns true when it changed.
     */
    private function save(Unit|Lesson $row): bool
    {
        if ($row->exists && ! $row->isDirty()) {
            return false;
        }

        $row->change_state = $row->exists
            ? ($row->change_state === ChangeState::Unchanged ? ChangeState::Modified : $row->change_state)
            : ChangeState::Added;
        $row->save();

        return true;
    }

    /**
     * Something inside this unit / lesson changed: show it as modified in the draft.
     */
    private function touch(Unit|Lesson $row): void
    {
        if ($row->change_state === ChangeState::Unchanged) {
            $row->forceFill(['change_state' => ChangeState::Modified])->save();
        }
    }

    /**
     * @param  array<string, Model>  $rows
     */
    private function nextOrder(array $rows, string $parentColumn, ?int $parentId): int
    {
        return (int) collect($rows)->where($parentColumn, $parentId)->max('sort_order') + 1;
    }
}
