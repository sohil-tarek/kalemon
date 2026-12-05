<?php

namespace App\Services\Import;

use App\Actions\Courses\CreateCourse;
use App\Enums\CourseCategory;
use App\Enums\DivisionType;
use App\Enums\ImportGoal;
use App\Enums\LessonFunction;
use App\Models\Course;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Support\Xlsx\XlsxReader;
use RuntimeException;

/**
 * Checks an uploaded course workbook (step 2 of the import wizard) and builds the plan the
 * applier follows. Rows are matched to existing content by code: new codes are added, known
 * codes are changed, and nothing is ever deleted (rule 20).
 *
 * The report lists errors and warnings by sheet, row and column, each with a machine `code`
 * and a translated message, plus a per-sheet summary of added / changed / unchanged rows.
 */
class ImportValidator
{
    private const MAX_ERRORS = 300;

    /** @var list<array<string, mixed>> */
    private array $errors = [];

    /** @var list<array<string, mixed>> */
    private array $warnings = [];

    /** @var array<string, array{added: int, changed: int, unchanged: int}> */
    private array $summary = [];

    public function __construct(private XlsxReader $reader) {}

    /**
     * @return array{report: array<string, mixed>, plan: array<string, mixed>}
     */
    public function validateFile(string $path, ImportGoal $goal, ?Course $course): array
    {
        try {
            $sheets = $this->reader->read($path);
        } catch (RuntimeException $e) {
            $this->reset();
            $this->error(null, null, null, in_array($e->getMessage(), ['too_many_rows', 'workbook_too_large'], true) ? $e->getMessage() : 'unreadable');

            return ['report' => $this->report(), 'plan' => []];
        }

        return $this->validate($sheets, $goal, $course);
    }

    /**
     * @param  array<string, list<list<string|null>>>  $sheets
     * @return array{report: array<string, mixed>, plan: array<string, mixed>}
     */
    public function validate(array $sheets, ImportGoal $goal, ?Course $course): array
    {
        $this->reset();
        $parsed = CourseWorkbook::parse($sheets);
        $data = $parsed['records'];

        foreach ($parsed['problems'] as $problem) {
            $this->error($problem['sheet'], $problem['row'], $problem['column'], $problem['code']);
        }

        foreach ($parsed['unknown'] as $name) {
            $this->warning(null, null, null, 'unknown_sheet', ['sheet' => $name]);
        }

        if ($this->errors !== []) {
            return ['report' => $this->report(), 'plan' => []];
        }

        $existing = $this->existing($goal, $course);
        $plan = ['course' => null, 'axes' => [], 'divisions' => [], 'units' => [], 'unit_outcomes' => [], 'lessons' => [], 'lesson_outcomes' => []];

        if ($goal === ImportGoal::CreateCourse) {
            $plan['course'] = $this->course($data['course']);

            if ($data['divisions'] === []) {
                $this->error('divisions', null, null, 'sheet_empty');
            }
        } elseif ($data['course'] !== []) {
            $this->warning('course', null, null, 'course_sheet_ignored');
        }

        if ($goal === ImportGoal::UpdateCourse && array_sum(array_map('count', $data)) - count($data['course']) === 0) {
            $this->error(null, null, null, 'nothing_to_import');
        }

        $axes = $this->axes($data['axes'], $existing, $goal, $plan);
        $divisions = $this->divisions($data['divisions'], $existing, $plan);
        $units = $this->units($data['units'], $existing, $divisions, $axes, $plan);
        $unitOutcomes = $this->unitOutcomes($data['unit_outcomes'], $existing, $units, $axes, $plan);
        $lessons = $this->lessons($data['lessons'], $existing, $units, $plan);
        $this->lessonOutcomes($data['lesson_outcomes'], $existing, $lessons, $unitOutcomes, $plan);

        return ['report' => $this->report(), 'plan' => $this->errors === [] ? $plan : []];
    }

    /**
     * What the course already has (published version), keyed by code, for update imports.
     *
     * @return array{axes: array<string, string>, divisions: array<string, array<string, mixed>>, units: array<string, array<string, mixed>>, unit_outcomes: array<string, array<string, mixed>>, lessons: array<string, array<string, mixed>>, lesson_outcomes: array<string, array<string, mixed>>}
     */
    private function existing(ImportGoal $goal, ?Course $course): array
    {
        $empty = ['axes' => [], 'divisions' => [], 'units' => [], 'unit_outcomes' => [], 'lessons' => [], 'lesson_outcomes' => []];

        if ($goal === ImportGoal::CreateCourse || $course === null) {
            return $empty;
        }

        if ($course->draft_version_id !== null) {
            $this->error(null, null, null, 'draft_exists');
        }

        $version = $course->published_version_id;

        if ($version === null) {
            $this->error(null, null, null, 'course_not_published');

            return $empty;
        }

        $axes = $course->axes()->pluck('name', 'code')->all();
        $axisCodes = $course->axes()->pluck('code', 'id')->all();
        $divisions = Division::query()->inVersion($version)->get()->keyBy('id');
        $units = Unit::query()->inVersion($version)->get()->keyBy('id');
        $unitOutcomes = UnitOutcome::query()->inVersion($version)->get()->keyBy('id');
        $lessons = Lesson::query()->inVersion($version)->get()->keyBy('id');

        return [
            'axes' => $axes,
            'divisions' => $divisions->mapWithKeys(fn (Division $d): array => [$d->code => ['name' => $d->name, 'order' => $d->sort_order]])->all(),
            'units' => $units->mapWithKeys(fn (Unit $u): array => [$u->code => [
                'division_code' => $divisions[$u->division_id]?->code, 'title' => $u->title,
                'dominant_axis' => $axisCodes[$u->dominant_axis_id] ?? null, 'order' => $u->sort_order,
            ]])->all(),
            'unit_outcomes' => $unitOutcomes->mapWithKeys(fn (UnitOutcome $o): array => [
                $units[$o->unit_id]->code.'|'.$axisCodes[$o->axis_id] => ['text' => $o->text],
            ])->all(),
            'lessons' => $lessons->mapWithKeys(fn (Lesson $l): array => [$l->code => [
                'unit_code' => $units[$l->unit_id]->code, 'title' => $l->title, 'function' => $l->function->value, 'order' => $l->sort_order,
            ]])->all(),
            'lesson_outcomes' => LessonOutcome::query()->inVersion($version)->get()->mapWithKeys(fn (LessonOutcome $o): array => [
                $lessons[$o->lesson_id]->code.'|'.$o->number => ['text' => $o->text, 'feeds' => $axisCodes[$unitOutcomes[$o->unit_outcome_id]->axis_id]],
            ])->all(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private function course(array $rows): ?array
    {
        if (count($rows) !== 1) {
            $this->error('course', null, null, 'course_one_row');

            return null;
        }

        $row = $rows[0];
        $code = strtoupper((string) $row['code']);
        $valid = $this->required('course', $row, ['name', 'code', 'division_type', 'category', 'content_language']);

        if ($row['code'] !== null && ! preg_match('/^[A-Z0-9]{2,5}$/', $code)) {
            $valid = $this->error('course', $row['_row'], 'code', 'invalid_course_code');
        } elseif ($row['code'] !== null && Course::query()->where('code', $code)->exists()) {
            $valid = $this->error('course', $row['_row'], 'code', 'course_code_taken', ['value' => $code]);
        }

        $valid = $this->enum('course', $row, 'division_type', DivisionType::class) && $valid;
        $valid = $this->enum('course', $row, 'category', CourseCategory::class) && $valid;
        $valid = $this->maxLength('course', $row, ['name' => 150, 'content_language' => 64]) && $valid;

        return $valid ? [
            'name' => $row['name'], 'code' => $code, 'division_type' => $row['division_type'],
            'category' => $row['category'], 'content_language' => $row['content_language'],
        ] : null;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $plan
     * @return array<string, true> known axis codes
     */
    private function axes(array $rows, array $existing, ImportGoal $goal, array &$plan): array
    {
        $known = array_fill_keys(array_keys($existing['axes']), true);
        $seen = [];
        $this->summary['axes'] = ['added' => 0, 'changed' => 0, 'unchanged' => 0];

        foreach ($rows as $row) {
            $code = strtoupper((string) $row['code']);

            if (! $this->required('axes', $row, ['code', 'name'])) {
                continue;
            }

            if (! preg_match('/^[A-Z]$/', $code)) {
                $this->error('axes', $row['_row'], 'code', 'invalid_axis_code');

                continue;
            }

            if (isset($seen[$code])) {
                $this->error('axes', $row['_row'], 'code', 'duplicate', ['value' => $code]);

                continue;
            }

            $seen[$code] = true;

            if (isset($existing['axes'][$code])) {
                $this->summary['axes']['unchanged']++;

                if ($existing['axes'][$code] !== $row['name']) {
                    $this->warning('axes', $row['_row'], 'name', 'axis_name_kept', ['value' => $code]);
                }

                continue;
            }

            if ($row['color'] !== null && ! preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $row['color'])) {
                $this->warning('axes', $row['_row'], 'color', 'invalid_color');
                $row['color'] = null;
            }

            $known[$code] = true;
            $plan['axes'][] = ['code' => $code, 'name' => mb_substr((string) $row['name'], 0, 100), 'color' => $row['color']];
            $this->summary['axes']['added']++;
        }

        if ($goal === ImportGoal::CreateCourse && $rows === []) {
            foreach (CreateCourse::DEFAULT_AXES as $axis) {
                $known[$axis['code']] = true;
            }

            $this->warning('axes', null, null, 'default_axes');
        }

        return $known;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $plan
     * @return array<string, true>
     */
    private function divisions(array $rows, array $existing, array &$plan): array
    {
        $known = array_fill_keys(array_keys($existing['divisions']), true);
        $seen = [];

        foreach ($rows as $row) {
            if (! $this->required('divisions', $row, ['code', 'name']) || ! $this->maxLength('divisions', $row, ['code' => 20, 'name' => 150])
                || ! $this->order('divisions', $row) || ! $this->unique('divisions', $row, 'code', $seen)) {
                continue;
            }

            $known[$row['code']] = true;
            $item = ['code' => $row['code'], 'name' => $row['name'], 'order' => $this->int($row['order'])];
            $plan['divisions'][] = $item;
            $this->count('divisions', $existing['divisions'][$row['code']] ?? null, ['name' => $item['name'], 'order' => $item['order']]);
        }

        $this->summary['divisions'] ??= ['added' => 0, 'changed' => 0, 'unchanged' => 0];

        return $known;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $existing
     * @param  array<string, true>  $divisions
     * @param  array<string, true>  $axes
     * @param  array<string, mixed>  $plan
     * @return array<string, string> unit code => division code
     */
    private function units(array $rows, array $existing, array $divisions, array $axes, array &$plan): array
    {
        $known = array_map(fn (array $unit): string => (string) $unit['division_code'], $existing['units']);
        $seen = [];

        foreach ($rows as $row) {
            if (! $this->required('units', $row, ['code', 'division_code', 'title']) || ! $this->maxLength('units', $row, ['code' => 20, 'title' => 190])
                || ! $this->order('units', $row) || ! $this->unique('units', $row, 'code', $seen)) {
                continue;
            }

            if (! isset($divisions[$row['division_code']])) {
                $this->error('units', $row['_row'], 'division_code', 'unknown_reference', ['value' => $row['division_code']]);

                continue;
            }

            $axis = $row['dominant_axis'] === null ? null : strtoupper((string) $row['dominant_axis']);

            if ($axis !== null && ! isset($axes[$axis])) {
                $this->error('units', $row['_row'], 'dominant_axis', 'unknown_reference', ['value' => $axis]);

                continue;
            }

            $current = $existing['units'][$row['code']] ?? null;

            if ($current !== null && $current['division_code'] !== $row['division_code']) {
                $this->error('units', $row['_row'], 'division_code', 'cannot_move', ['value' => $row['code']]);

                continue;
            }

            $known[$row['code']] = $row['division_code'];
            $item = ['code' => $row['code'], 'division_code' => $row['division_code'], 'title' => $row['title'], 'dominant_axis' => $axis, 'order' => $this->int($row['order'])];
            $plan['units'][] = $item;
            $this->count('units', $current, ['title' => $item['title'], 'dominant_axis' => $axis, 'order' => $item['order']]);
        }

        $this->summary['units'] ??= ['added' => 0, 'changed' => 0, 'unchanged' => 0];

        return $known;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $existing
     * @param  array<string, string>  $units
     * @param  array<string, true>  $axes
     * @param  array<string, mixed>  $plan
     * @return array<string, true> "unit code|axis" keys
     */
    private function unitOutcomes(array $rows, array $existing, array $units, array $axes, array &$plan): array
    {
        $known = array_fill_keys(array_keys($existing['unit_outcomes']), true);
        $seen = [];

        foreach ($rows as $row) {
            if (! $this->required('unit_outcomes', $row, ['unit_code', 'axis', 'text'])) {
                continue;
            }

            $axis = strtoupper((string) $row['axis']);

            if (! isset($units[$row['unit_code']])) {
                $this->error('unit_outcomes', $row['_row'], 'unit_code', 'unknown_reference', ['value' => $row['unit_code']]);

                continue;
            }

            if (! isset($axes[$axis])) {
                $this->error('unit_outcomes', $row['_row'], 'axis', 'unknown_reference', ['value' => $axis]);

                continue;
            }

            $key = $row['unit_code'].'|'.$axis;

            if (isset($seen[$key])) {
                $this->error('unit_outcomes', $row['_row'], 'axis', 'one_outcome_per_axis', ['value' => $key]);

                continue;
            }

            $seen[$key] = true;
            $known[$key] = true;
            $plan['unit_outcomes'][] = ['unit_code' => $row['unit_code'], 'axis' => $axis, 'text' => $row['text']];
            $this->count('unit_outcomes', $existing['unit_outcomes'][$key] ?? null, ['text' => $row['text']]);
        }

        $this->summary['unit_outcomes'] ??= ['added' => 0, 'changed' => 0, 'unchanged' => 0];

        return $known;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $existing
     * @param  array<string, string>  $units
     * @param  array<string, mixed>  $plan
     * @return array<string, string> lesson code => unit code
     */
    private function lessons(array $rows, array $existing, array $units, array &$plan): array
    {
        $known = array_map(fn (array $lesson): string => $lesson['unit_code'], $existing['lessons']);
        $seen = [];

        foreach ($rows as $row) {
            if (! $this->required('lessons', $row, ['code', 'unit_code', 'title']) || ! $this->maxLength('lessons', $row, ['code' => 30, 'title' => 190])
                || ! $this->order('lessons', $row) || ! $this->unique('lessons', $row, 'code', $seen)) {
                continue;
            }

            if (! isset($units[$row['unit_code']])) {
                $this->error('lessons', $row['_row'], 'unit_code', 'unknown_reference', ['value' => $row['unit_code']]);

                continue;
            }

            $row['function'] ??= LessonFunction::Core->value;

            if (! $this->enum('lessons', $row, 'function', LessonFunction::class)) {
                continue;
            }

            $current = $existing['lessons'][$row['code']] ?? null;

            if ($current !== null && $current['unit_code'] !== $row['unit_code']) {
                $this->error('lessons', $row['_row'], 'unit_code', 'cannot_move', ['value' => $row['code']]);

                continue;
            }

            $known[$row['code']] = $row['unit_code'];
            $item = ['code' => $row['code'], 'unit_code' => $row['unit_code'], 'title' => $row['title'], 'function' => $row['function'], 'order' => $this->int($row['order'])];
            $plan['lessons'][] = $item;
            $this->count('lessons', $current, ['title' => $item['title'], 'function' => $item['function'], 'order' => $item['order']]);
        }

        $this->summary['lessons'] ??= ['added' => 0, 'changed' => 0, 'unchanged' => 0];

        return $known;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $existing
     * @param  array<string, string>  $lessons
     * @param  array<string, true>  $unitOutcomes
     * @param  array<string, mixed>  $plan
     */
    private function lessonOutcomes(array $rows, array $existing, array $lessons, array $unitOutcomes, array &$plan): void
    {
        $seen = [];

        foreach ($rows as $row) {
            if (! $this->required('lesson_outcomes', $row, ['lesson_code', 'number', 'text', 'feeds'])) {
                continue;
            }

            $number = $this->int($row['number']);

            if ($number === null || $number < 1 || $number > 99) {
                $this->error('lesson_outcomes', $row['_row'], 'number', 'invalid_number');

                continue;
            }

            if (! isset($lessons[$row['lesson_code']])) {
                $this->error('lesson_outcomes', $row['_row'], 'lesson_code', 'unknown_reference', ['value' => $row['lesson_code']]);

                continue;
            }

            $key = $row['lesson_code'].'|'.$number;

            if (isset($seen[$key])) {
                $this->error('lesson_outcomes', $row['_row'], 'number', 'duplicate', ['value' => $key]);

                continue;
            }

            $seen[$key] = true;

            // "feeds" is the axis letter, or a full unit outcome code such as B-L1-01.L.
            $feeds = (string) $row['feeds'];
            $axis = strtoupper(str_contains($feeds, '.') ? substr($feeds, strrpos($feeds, '.') + 1) : $feeds);
            $unitCode = $lessons[$row['lesson_code']];

            if (! isset($unitOutcomes[$unitCode.'|'.$axis])) {
                $this->error('lesson_outcomes', $row['_row'], 'feeds', 'no_unit_outcome', ['value' => $axis, 'unit' => $unitCode]);

                continue;
            }

            $plan['lesson_outcomes'][] = ['lesson_code' => $row['lesson_code'], 'number' => $number, 'text' => $row['text'], 'feeds' => $axis];
            $this->count('lesson_outcomes', $existing['lesson_outcomes'][$key] ?? null, ['text' => $row['text'], 'feeds' => $axis]);
        }

        $this->summary['lesson_outcomes'] ??= ['added' => 0, 'changed' => 0, 'unchanged' => 0];
    }

    /**
     * Adds the row to the summary: added (new code), changed (a value differs) or unchanged.
     * Empty optional cells (null) keep the current value, so they do not count as a change.
     *
     * @param  array<string, mixed>|null  $current
     * @param  array<string, mixed>  $incoming
     */
    private function count(string $sheet, ?array $current, array $incoming): void
    {
        $this->summary[$sheet] ??= ['added' => 0, 'changed' => 0, 'unchanged' => 0];

        if ($current === null) {
            $this->summary[$sheet]['added']++;

            return;
        }

        foreach ($incoming as $field => $value) {
            if ($value !== null && (string) $value !== (string) ($current[$field] ?? '')) {
                $this->summary[$sheet]['changed']++;

                return;
            }
        }

        $this->summary[$sheet]['unchanged']++;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $columns
     */
    private function required(string $sheet, array $row, array $columns): bool
    {
        $ok = true;

        foreach ($columns as $column) {
            if (($row[$column] ?? null) === null) {
                $ok = $this->error($sheet, $row['_row'], $column, 'required');
            }
        }

        return $ok;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $limits
     */
    private function maxLength(string $sheet, array $row, array $limits): bool
    {
        $ok = true;

        foreach ($limits as $column => $max) {
            if (mb_strlen((string) ($row[$column] ?? '')) > $max) {
                $ok = $this->error($sheet, $row['_row'], $column, 'too_long', ['max' => $max]);
            }
        }

        return $ok;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  class-string<\BackedEnum>  $enum
     */
    private function enum(string $sheet, array $row, string $column, string $enum): bool
    {
        if ($enum::tryFrom((string) $row[$column]) !== null) {
            return true;
        }

        return $this->error($sheet, $row['_row'], $column, 'invalid_choice', [
            'value' => $row[$column],
            'options' => implode(', ', array_map(fn (\BackedEnum $case): string => (string) $case->value, $enum::cases())),
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function order(string $sheet, array $row): bool
    {
        if (($row['order'] ?? null) === null) {
            return true;
        }

        $order = $this->int($row['order']);

        return $order !== null && $order >= 1 && $order <= 999 ? true : $this->error($sheet, $row['_row'], 'order', 'invalid_number');
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, true>  $seen
     */
    private function unique(string $sheet, array $row, string $column, array &$seen): bool
    {
        if (isset($seen[$row[$column]])) {
            return $this->error($sheet, $row['_row'], $column, 'duplicate', ['value' => $row[$column]]);
        }

        $seen[$row[$column]] = true;

        return true;
    }

    private function int(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        return is_numeric($value) && (float) $value == (int) $value ? (int) $value : null;
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    private function error(?string $sheet, ?int $row, ?string $column, string $code, array $replace = []): false
    {
        if (count($this->errors) < self::MAX_ERRORS) {
            $this->errors[] = $this->entry($sheet, $row, $column, $code, $replace);
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    private function warning(?string $sheet, ?int $row, ?string $column, string $code, array $replace = []): void
    {
        $this->warnings[] = $this->entry($sheet, $row, $column, $code, $replace);
    }

    /**
     * @param  array<string, mixed>  $replace
     * @return array<string, mixed>
     */
    private function entry(?string $sheet, ?int $row, ?string $column, string $code, array $replace): array
    {
        return [
            'sheet' => $sheet,
            'sheet_name' => $sheet === null ? null : CourseWorkbook::SHEETS[$sheet][0],
            'row' => $row,
            'column' => $column,
            'code' => $code,
            'message' => __('imports.'.$code, ['column' => $column, ...$replace]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        return [
            'ok' => $this->errors === [],
            'error_count' => count($this->errors),
            'warning_count' => count($this->warnings),
            'errors' => $this->errors,
            'warnings' => $this->warnings,
            'summary' => $this->summary,
        ];
    }

    private function reset(): void
    {
        $this->errors = [];
        $this->warnings = [];
        $this->summary = [];
    }
}
