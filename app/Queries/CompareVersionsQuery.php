<?php

namespace App\Queries;

use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\LessonOutcome;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\VocabularyItem;

/**
 * What changed between two versions of a course ("مقارنة النسخ"), matched by uid.
 */
class CompareVersionsQuery
{
    /**
     * The fields that count as a change, per content type (ids and timestamps are ignored).
     *
     * @var array<string, array{0: class-string, 1: list<string>, 2: string}>
     */
    private const TYPES = [
        'divisions' => [Division::class, ['code', 'name', 'sort_order', 'is_visible_to_students', 'status'], 'name'],
        'units' => [Unit::class, ['code', 'title', 'dominant_axis_id', 'sort_order', 'status'], 'title'],
        'unit_outcomes' => [UnitOutcome::class, ['code', 'text', 'axis_id', 'status'], 'code'],
        'lessons' => [Lesson::class, ['code', 'title', 'function', 'sort_order', 'status'], 'title'],
        'lesson_outcomes' => [LessonOutcome::class, ['number', 'text', 'status'], 'text'],
        'lesson_elements' => [LessonElement::class, ['title', 'phase', 'sort_order', 'data', 'content_type_id', 'exam_id', 'status'], 'title'],
        'vocabulary_items' => [VocabularyItem::class, ['word', 'word_vocalized', 'has_human_audio', 'status'], 'word'],
    ];

    /**
     * @return array<string, array{added: list<array<string, string>>, removed: list<array<string, string>>, modified: list<array<string, mixed>>}>
     */
    public function handle(CourseVersion $from, CourseVersion $to): array
    {
        $result = [];

        foreach (self::TYPES as $type => [$model, $fields, $labelField]) {
            // Only the compared columns: elements carry large `data` JSON, everything else is not needed.
            // Both versions in one query, split afterwards.
            $columns = array_values(array_unique(['id', 'uid', 'course_version_id', $labelField, ...$fields]));
            $rows = $model::query()->whereIn('course_version_id', [$from->id, $to->id])->get($columns);
            $old = $rows->where('course_version_id', $from->id)->keyBy('uid');
            $new = $rows->where('course_version_id', $to->id)->keyBy('uid');

            $label = fn ($row): array => ['uid' => $row->uid, 'label' => (string) $row->{$labelField}];

            $modified = [];

            foreach ($new->intersectByKeys($old) as $uid => $row) {
                $changed = array_values(array_filter($fields, fn (string $field): bool => $this->plain($row->{$field}) !== $this->plain($old[$uid]->{$field})));

                if ($changed !== []) {
                    $modified[] = [...$label($row), 'fields' => $changed];
                }
            }

            $result[$type] = [
                'added' => $new->diffKeys($old)->map($label)->values()->all(),
                'removed' => $old->diffKeys($new)->map($label)->values()->all(),
                'modified' => $modified,
            ];
        }

        return $result;
    }

    private function plain(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : (is_array($value) ? json_encode($value) : $value);
    }
}
