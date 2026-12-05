<?php

namespace App\Services\Import;

/**
 * The layout of the course Excel template (docs/business.md, "excel_imports"). Every sheet maps
 * to one table. Sheets are found by their Arabic name or their English key; headers by their
 * English key (anything after a space or "(" is ignored, so "code (الرمز)" reads as "code").
 */
class CourseWorkbook
{
    /**
     * key => [Arabic sheet name, columns => Arabic label, required columns]
     *
     * @var array<string, array{0: string, 1: array<string, string>, 2: list<string>}>
     */
    public const SHEETS = [
        'course' => ['الكورس', ['name' => 'الاسم', 'code' => 'الرمز', 'division_type' => 'نوع التقسيم', 'category' => 'الفئة', 'content_language' => 'لغة المحتوى'], ['name', 'code', 'division_type', 'category', 'content_language']],
        'axes' => ['المحاور', ['code' => 'الرمز', 'name' => 'الاسم', 'color' => 'اللون'], ['code', 'name']],
        'divisions' => ['الأقسام', ['code' => 'الرمز', 'name' => 'الاسم', 'order' => 'الترتيب'], ['code', 'name']],
        'units' => ['الوحدات', ['code' => 'رمز الوحدة', 'division_code' => 'رمز القسم', 'title' => 'العنوان', 'dominant_axis' => 'المحور الغالب', 'order' => 'الترتيب'], ['code', 'division_code', 'title']],
        'unit_outcomes' => ['نواتج الوحدات', ['unit_code' => 'رمز الوحدة', 'axis' => 'المحور', 'text' => 'النص'], ['unit_code', 'axis', 'text']],
        'lessons' => ['الدروس', ['code' => 'رمز الدرس', 'unit_code' => 'رمز الوحدة', 'title' => 'العنوان', 'function' => 'الوظيفة', 'order' => 'الترتيب'], ['code', 'unit_code', 'title']],
        'lesson_outcomes' => ['نواتج الدروس', ['lesson_code' => 'رمز الدرس', 'number' => 'الرقم', 'text' => 'النص', 'feeds' => 'يغذّي'], ['lesson_code', 'number', 'text', 'feeds']],
    ];

    /**
     * Turns raw sheets into records keyed by column, each with its Excel row number in `_row`.
     *
     * @param  array<string, list<list<string|null>>>  $raw
     * @return array{records: array<string, list<array<string, mixed>>>, present: list<string>, problems: list<array{sheet: string, row: int|null, column: string|null, code: string}>, unknown: list<string>}
     */
    public static function parse(array $raw): array
    {
        $byName = [];
        foreach ($raw as $name => $rows) {
            $byName[mb_strtolower(trim($name))] = $rows;
        }

        $records = [];
        $present = [];
        $problems = [];
        $known = [];

        foreach (self::SHEETS as $key => [$arabic, $columns, $required]) {
            $rows = $byName[mb_strtolower($arabic)] ?? $byName[$key] ?? null;
            $known[] = mb_strtolower($arabic);
            $known[] = $key;
            $records[$key] = [];

            if ($rows === null) {
                continue;
            }

            $present[] = $key;
            $header = array_map(fn (?string $cell): string => self::headerKey($cell), $rows[0] ?? []);

            foreach ($required as $column) {
                if (! in_array($column, $header, true)) {
                    $problems[] = ['sheet' => $key, 'row' => 1, 'column' => $column, 'code' => 'missing_column'];
                }
            }

            foreach (array_slice($rows, 1, null, true) as $i => $row) {
                $record = ['_row' => $i + 1, ...array_fill_keys(array_keys($columns), null)];
                $filled = false;

                foreach ($header as $c => $column) {
                    if (isset($columns[$column])) {
                        $record[$column] = $row[$c] ?? null;
                        $filled = $filled || ($row[$c] ?? null) !== null;
                    }
                }

                if ($filled) {
                    $records[$key][] = $record;
                }
            }
        }

        $unknown = array_values(array_filter(array_keys($byName), fn (string $name): bool => ! in_array($name, $known, true)));

        return ['records' => $records, 'present' => $present, 'problems' => $problems, 'unknown' => $unknown];
    }

    /**
     * The downloadable template: headers plus one example row per sheet.
     *
     * @return array<string, list<list<string|int|null>>>
     */
    public static function template(bool $withCourseSheet = true): array
    {
        $examples = [
            'course' => ['المستويات', 'MST', 'levels', 'all_ages', 'العربية'],
            'axes' => ['L', 'الاستماع', '#2563EB'],
            'divisions' => ['L1', 'المستوى الأول', 1],
            'units' => ['L1-01', 'L1', 'أصواتٌ وحروف', 'L', 1],
            'unit_outcomes' => ['L1-01', 'L', 'يميّز الأصوات في بداية الكلمة.'],
            'lessons' => ['L1-01-01', 'L1-01', 'صَوْتُ «م»', 'core', 1],
            'lesson_outcomes' => ['L1-01-01', 1, 'يميّز صوت «م» في بداية الكلمة.', 'L'],
        ];

        $sheets = [];
        foreach (self::SHEETS as $key => [$arabic, $columns]) {
            if ($key === 'course' && ! $withCourseSheet) {
                continue;
            }

            $sheets[$arabic] = [
                array_map(fn (string $column, string $label): string => "{$column} ({$label})", array_keys($columns), $columns),
                $examples[$key],
            ];
        }

        return $sheets;
    }

    private static function headerKey(?string $cell): string
    {
        $cell = mb_strtolower(trim((string) $cell));

        return (string) preg_split('/[\s(]/u', $cell)[0];
    }
}
