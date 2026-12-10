<?php

namespace App\Services\Portal;

use App\Enums\StaffScopeType;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;

/**
 * A staff member's scope, kept structured so it can drive permissions later:
 *
 *   {type: whole_school}                    → «المدرسة كاملة»
 *   {type: grades,  values: [4, 5, 6]}      → «الصفوف 4-6»
 *   {type: stage,   values: ["middle"]}     → «المرحلة المتوسطة»
 *   {type: courses, values: [course ids]}   → «منهج بارق · نور»
 */
class StaffScope
{
    public const STAGES = ['kindergarten', 'primary', 'middle', 'secondary'];

    /**
     * Checks and cleans a scope from a request or a file. Returns [type, values] or the error key
     * (lang school.scope.*).
     *
     * @param  array<string, mixed>|null  $scope
     * @return array{0: StaffScopeType, 1: list<int|string>}|string
     */
    public static function normalise(?array $scope, Institution $school): array|string
    {
        $type = StaffScopeType::tryFrom((string) ($scope['type'] ?? 'whole_school'));
        $values = array_values(array_unique(array_filter((array) ($scope['values'] ?? []), fn ($v) => $v !== null && $v !== '')));

        return match ($type) {
            null => 'type',
            StaffScopeType::WholeSchool => [$type, []],
            StaffScopeType::Grades => self::grades($values),
            StaffScopeType::Stage => $values !== [] && array_diff($values, self::STAGES) === [] ? [$type, $values] : 'stage',
            StaffScopeType::Courses => self::courses($values, $school),
        };
    }

    /**
     * @return array{type: string, values: list<int|string>, label: string, value_labels: list<string>}
     */
    public static function present(InstitutionMember $member): array
    {
        $type = $member->scope_type ?? StaffScopeType::WholeSchool;
        $values = $member->scope_values ?? [];
        $labels = self::valueLabels($type, $values);

        return [
            'type' => $type->value,
            'values' => $values,
            'label' => self::label($type, $values, $labels),
            'value_labels' => $labels,
        ];
    }

    /**
     * Reads a scope written in a file cell: «المدرسة كاملة», «الصفوف 4-6», «الصف 5»,
     * «المرحلة المتوسطة», «منهج بارق · نور». Empty = whole school. Null when not understood.
     *
     * @return array<string, mixed>|null
     */
    public static function parse(string $text, Institution $school): ?array
    {
        $text = trim($text);

        if ($text === '' || in_array($text, ['المدرسة كاملة', 'المدرسة كلها', 'whole school', 'whole_school'], true)) {
            return ['type' => 'whole_school'];
        }

        if (preg_match('/^(?:الصفوف|الصف|grades?)\s*(.+)$/u', $text, $m) === 1) {
            if (preg_match('/^(\d{1,2})\s*[-–]\s*(\d{1,2})$/u', trim($m[1]), $range) === 1) {
                return ['type' => 'grades', 'values' => range((int) min($range[1], $range[2]), (int) max($range[1], $range[2]))];
            }

            return ['type' => 'grades', 'values' => array_map('intval', preg_split('/\s*[,،|]\s*/u', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY))];
        }

        foreach (self::STAGES as $stage) {
            if (in_array($text, [__('school.stages.'.$stage, [], 'ar'), __('school.stages.'.$stage, [], 'en'), $stage], true)) {
                return ['type' => 'stage', 'values' => [$stage]];
            }
        }

        $names = preg_split('/\s*[·|،,]\s*/u', preg_replace('/^منهج\s+/u', '', $text), -1, PREG_SPLIT_NO_EMPTY);
        $courses = $school->courses()->wherePivot('is_enabled', true)->get(['courses.id', 'courses.name'])
            ->keyBy(fn (Course $c): string => mb_strtolower(trim($c->name)));
        $ids = [];
        foreach ($names as $name) {
            $course = $courses->get(mb_strtolower(preg_replace('/^منهج\s+/u', '', $name)));
            if ($course === null) {
                return null;
            }
            $ids[] = $course->id;
        }

        return ['type' => 'courses', 'values' => $ids];
    }

    /**
     * @param  list<mixed>  $values
     * @return array{0: StaffScopeType, 1: list<int>}|string
     */
    private static function grades(array $values): array|string
    {
        foreach ($values as $value) {
            if (! is_numeric($value) || (int) $value != $value) {
                return 'grades';
            }
        }

        $grades = array_map('intval', $values);
        sort($grades);

        return $grades !== [] && min($grades) >= 1 && max($grades) <= 12 ? [StaffScopeType::Grades, array_values(array_unique($grades))] : 'grades';
    }

    /**
     * @param  list<mixed>  $values
     * @return array{0: StaffScopeType, 1: list<int>}|string
     */
    private static function courses(array $values, Institution $school): array|string
    {
        $ids = array_map('intval', $values);
        $enabled = $school->courses()->wherePivot('is_enabled', true)->whereIn('courses.id', $ids)->pluck('courses.id')->all();

        return $ids !== [] && count($enabled) === count($ids) ? [StaffScopeType::Courses, $ids] : 'courses';
    }

    /**
     * @param  list<int|string>  $values
     * @return list<string>
     */
    private static function valueLabels(StaffScopeType $type, array $values): array
    {
        return match ($type) {
            StaffScopeType::WholeSchool => [],
            StaffScopeType::Grades => array_map(fn ($g): string => (string) $g, $values),
            StaffScopeType::Stage => array_map(fn ($s): string => __('school.stages.'.$s), $values),
            StaffScopeType::Courses => (function () use ($values): array {
                $names = Course::query()->whereKey($values)->pluck('name', 'id');

                return array_values(array_filter(array_map(fn ($id): ?string => $names[$id] ?? null, $values)));
            })(),
        };
    }

    /**
     * @param  list<int|string>  $values
     * @param  list<string>  $labels
     */
    private static function label(StaffScopeType $type, array $values, array $labels): string
    {
        return match ($type) {
            StaffScopeType::WholeSchool => __('school.scope.whole_school'),
            StaffScopeType::Grades => count($values) === 1
                ? __('school.scope.grade', ['grade' => $values[0]])
                : (max($values) - min($values) + 1 === count($values)
                    ? __('school.scope.grades', ['grades' => min($values).'-'.max($values)])
                    : __('school.scope.grades', ['grades' => implode('، ', $values)])),
            StaffScopeType::Stage => implode('، ', $labels),
            StaffScopeType::Courses => __('school.scope.courses', ['courses' => implode(' · ', $labels)]),
        };
    }
}
