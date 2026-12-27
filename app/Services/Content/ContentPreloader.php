<?php

namespace App\Services\Content;

use App\Enums\ExamScope;
use App\Http\Resources\Concerns\Preloaded;
use App\Models\Axis;
use App\Models\ContentType;
use App\Models\Division;
use App\Models\Exam;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\LessonOutcome;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\VocabularyItem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SplObjectStorage;

/**
 * Prepares content-tree rows (and every row included under them) for rendering in a fixed
 * number of queries: per type, one query per count and one per parent lookup — instead of
 * 1–3 queries per row. Without it, one unit with its lessons took ~80 queries; on the
 * server every query is a network round trip to the database.
 */
class ContentPreloader
{
    /**
     * Relations each resource renders when they are loaded (their resource's `$relationships`).
     *
     * @var array<class-string, list<string>>
     */
    private const RENDERED = [
        Division::class => ['units', 'vocabularyItems'],
        Unit::class => ['outcomes', 'lessons'],
        UnitOutcome::class => ['axis', 'lessonOutcomes'],
        Lesson::class => ['outcomes', 'elements'],
        LessonOutcome::class => ['unitOutcome'],
        LessonElement::class => ['lesson', 'contentType', 'lessonOutcome', 'vocabularyItems'],
    ];

    /**
     * @param  iterable<Model>  $rows  the rows being rendered
     * @param  list<string>  $includes  the requested includes (e.g. "lessons.elements")
     */
    public function prepare(iterable $rows, array $includes = []): void
    {
        $seen = new SplObjectStorage;
        $byClass = [];
        $topLevel = new SplObjectStorage;

        foreach ($rows as $row) {
            $topLevel->attach($row);
            $this->collect($row, $byClass, $seen);

            foreach ($includes as $path) {
                $this->collectPath([$row], explode('.', $path), $byClass, $seen);
            }
        }

        // Preparing a type can load relations that are rendered too (e.g. an element's lesson
        // outcome), so repeat with the newly reached rows until there are none.
        while ($byClass !== []) {
            $batch = $byClass;
            $byClass = [];

            foreach ($batch as $class => $models) {
                $this->prepareType($class, new Collection($models));
            }

            foreach ($batch as $class => $models) {
                foreach ($models as $model) {
                    // A top-level row renders only the requested includes (already followed above);
                    // an included row also renders whatever relations it has loaded.
                    if ($topLevel->contains($model)) {
                        continue;
                    }

                    foreach (self::RENDERED[$class] ?? [] as $relation) {
                        if ($model->relationLoaded($relation)) {
                            $this->collectPath([$model], [$relation], $byClass, $seen);
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  class-string  $class
     * @param  Collection<int, Model>  $models
     */
    private function prepareType(string $class, Collection $models): void
    {
        match ($class) {
            Axis::class => $this->count($models, ['unitOutcomes']),
            ContentType::class => $this->count($models, ['elements']),
            Division::class => $this->divisions($models),
            Unit::class => $this->units($models),
            UnitOutcome::class => $this->unitOutcomes($models),
            Lesson::class => $this->lessons($models),
            LessonOutcome::class => $this->lessonOutcomes($models),
            LessonElement::class => $this->elements($models),
            VocabularyItem::class => $this->parentUid($models, 'division', 'divisions', 'division_uid'),
            default => null,
        };
    }

    /**
     * @param  Collection<int, Division>  $divisions
     */
    private function divisions(Collection $divisions): void
    {
        $this->count($divisions, ['units']);
        $this->scopeExams($divisions, ExamScope::Division, 'division_uid');
    }

    /**
     * @param  Collection<int, Unit>  $units
     */
    private function units(Collection $units): void
    {
        $this->count($units, ['lessons', 'outcomes']);
        $this->parentUid($units, 'division', 'divisions', 'division_uid');

        $gaps = UnitOutcome::query()->whereIn('unit_id', $units->modelKeys())->gaps()
            ->groupBy('unit_id')->selectRaw('unit_id, count(*) as total')->pluck('total', 'unit_id');

        foreach ($units as $unit) {
            Preloaded::put($unit, ['gaps_count' => (int) ($gaps[$unit->id] ?? 0)]);
        }

        $this->scopeExams($units, ExamScope::Unit, 'unit_uid');
    }

    /**
     * Preloads the division or unit exam for each row in one query.
     *
     * @param  Collection<int, Model>  $rows
     */
    private function scopeExams(Collection $rows, ExamScope $scope, string $column): void
    {
        $uids = $rows->pluck('uid')->filter()->unique()->values()->all();
        $exams = $uids === []
            ? collect()
            : Exam::query()
                ->where('scope', $scope)
                ->whereIn($column, $uids)
                ->orderBy('id')
                ->get()
                ->keyBy($column);

        foreach ($rows as $row) {
            Preloaded::put($row, ['exam' => $exams->get($row->uid)]);
        }
    }

    /**
     * @param  Collection<int, UnitOutcome>  $outcomes
     */
    private function unitOutcomes(Collection $outcomes): void
    {
        $this->count($outcomes, ['lessonOutcomes']);
        $this->parentUid($outcomes, 'unit', 'units', 'unit_uid');
    }

    /**
     * @param  Collection<int, Lesson>  $lessons
     */
    private function lessons(Collection $lessons): void
    {
        $this->count($lessons, ['elements', 'outcomes']);
        $this->parentUid($lessons, 'unit', 'units', 'unit_uid');
    }

    /**
     * @param  Collection<int, LessonOutcome>  $outcomes
     */
    private function lessonOutcomes(Collection $outcomes): void
    {
        $this->count($outcomes, ['elements']);
        $this->parentUid($outcomes, 'lesson', 'lessons', 'lesson_uid');

        // Loaded as a relation (not just its uid): the resource used to load it itself, and a loaded
        // relation shows up as a relationship link in included rows — keep the response identical.
        $outcomes = $outcomes->filter(fn (LessonOutcome $outcome): bool => array_key_exists('unit_outcome_id', $outcome->getAttributes()));
        $outcomes->loadMissing('unitOutcome');

        foreach ($outcomes as $outcome) {
            Preloaded::put($outcome, ['unit_outcome_uid' => $outcome->unitOutcome->uid, 'axis_id' => (int) $outcome->unitOutcome->axis_id]);
        }
    }

    /**
     * @param  Collection<int, LessonElement>  $elements
     */
    private function elements(Collection $elements): void
    {
        $this->parentUid($elements, 'lesson', 'lessons', 'lesson_uid');
        // Relations, as the resource used to load them (they appear as relationship links in included rows).
        $elements->loadMissing(['lessonOutcome', 'vocabularyItems']);
    }

    /**
     * The uids of the rows' parents (or other referenced rows): taken from the relation when it is
     * already loaded, otherwise one query for all of them.
     *
     * @param  Collection<int, Model>  $rows
     */
    private function parentUid(Collection $rows, string $relation, string $table, string $key): void
    {
        $foreignKey = $rows->first()?->{$relation}()->getForeignKeyName();
        // Rows loaded with only a few columns (e.g. "lesson:id,uid") are lookups, not rendered rows.
        $rows = $rows->filter(fn (Model $row): bool => $row->relationLoaded($relation) || array_key_exists($foreignKey, $row->getAttributes()));
        $missing = $rows->filter(fn (Model $row): bool => ! $row->relationLoaded($relation) && $row->{$foreignKey} !== null);
        $uids = $missing->isEmpty() ? collect() : DB::table($table)->whereIn('id', $missing->pluck($foreignKey)->unique()->values()->all())->pluck('uid', 'id');

        foreach ($rows as $row) {
            Preloaded::put($row, [$key => match (true) {
                $row->relationLoaded($relation) => $row->getRelation($relation)?->uid,
                $row->{$foreignKey} === null => null,
                default => $uids[$row->{$foreignKey}],
            }]);
        }
    }

    /**
     * Counts the relations in one query each, unless the list query already counted them.
     *
     * @param  Collection<int, Model>  $rows
     * @param  list<string>  $relations
     */
    private function count(Collection $rows, array $relations): void
    {
        $missing = array_values(array_filter($relations, fn (string $relation): bool => $rows->contains(
            fn (Model $row): bool => $row->getAttribute(Str::snake($relation).'_count') === null,
        )));

        if ($missing !== []) {
            $rows->loadCount($missing);
        }
    }

    /**
     * @param  array<class-string, list<Model>>  $byClass
     * @param  SplObjectStorage<Model, null>  $seen
     */
    private function collect(Model $row, array &$byClass, SplObjectStorage $seen): void
    {
        if (! $seen->contains($row)) {
            $seen->attach($row);
            $byClass[$row::class][] = $row;
        }
    }

    /**
     * Follows one include path ("lessons.elements") through the loaded relations.
     *
     * @param  iterable<Model>  $parents
     * @param  list<string>  $path
     * @param  array<class-string, list<Model>>  $byClass
     * @param  SplObjectStorage<Model, null>  $seen
     */
    private function collectPath(iterable $parents, array $path, array &$byClass, SplObjectStorage $seen): void
    {
        $relation = array_shift($path);
        $children = [];

        foreach ($parents as $parent) {
            if ($relation === null || ! $parent->relationLoaded($relation)) {
                continue;
            }

            $related = $parent->getRelation($relation);

            foreach ($related instanceof Model ? [$related] : ($related ?? []) as $child) {
                $this->collect($child, $byClass, $seen);
                $children[] = $child;
            }
        }

        if ($path !== [] && $children !== []) {
            $this->collectPath($children, $path, $byClass, $seen);
        }
    }
}
