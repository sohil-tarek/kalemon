<?php

namespace App\Services\Content;

use App\Enums\AuditCategory;
use App\Enums\ChangeState;
use App\Enums\ContentStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\LessonOutcome;
use App\Models\Question;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\VocabularyItem;
use App\Support\Audit;
use App\Support\ContentImage;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The rules every edit of the content tree follows (business rules 4, 6):
 *
 * - only the draft version can be changed (VERSION_NOT_EDITABLE);
 * - a change marks the unit / lesson above it as "modified in this draft";
 * - rows that were never published can be deleted (with everything under them);
 *   published rows can only be archived (CANNOT_DELETE_PUBLISHED);
 * - every change is audited.
 */
class ContentEditor
{
    /**
     * Audit names per model, e.g. unit → content.unit_created.
     *
     * @var array<class-string, string>
     */
    private const NAMES = [
        Division::class => 'division',
        Unit::class => 'unit',
        UnitOutcome::class => 'unit_outcome',
        Lesson::class => 'lesson',
        LessonOutcome::class => 'lesson_outcome',
        LessonElement::class => 'element',
        VocabularyItem::class => 'vocabulary_item',
    ];

    public function ensureEditable(?CourseVersion $version): void
    {
        if (! $version->isEditable()) {
            throw BusinessRuleException::make('VERSION_NOT_EDITABLE');
        }
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @param  array<string, mixed>  $attributes
     * @return TModel
     */
    public function create(CourseVersion $version, string $model, array $attributes): Model
    {
        $this->ensureEditable($version);

        return DB::transaction(function () use ($version, $model, $attributes): Model {
            $row = new $model;
            $row->fill([...$attributes, 'course_version_id' => $version->id, 'status' => ContentStatus::Draft]);

            if ($this->tracksChanges($row)) {
                $row->change_state = ChangeState::Added;
            }

            $row->save();
            $row->refresh();
            $this->touchAncestors($row);
            $this->audit('created', $row);

            return $row;
        });
    }

    /**
     * @template TModel of Model
     *
     * @param  TModel  $row
     * @param  array<string, mixed>  $changes
     * @return TModel
     */
    public function update(Model $row, array $changes): Model
    {
        $this->ensureEditable($row->loadMissing('courseVersion')->courseVersion);

        return DB::transaction(function () use ($row, $changes): Model {
            $row->fill($changes);
            $dirty = array_keys($row->getDirty());

            if ($dirty === []) {
                return $row;
            }

            $before = collect($dirty)->mapWithKeys(fn (string $key): array => [$key => $this->plain($row->getOriginal($key))])->all();
            $this->markModified($row);
            $row->save();
            $this->touchAncestors($row);

            $this->audit('updated', $row, [
                'before' => $before,
                'after' => collect($dirty)->mapWithKeys(fn (string $key): array => [$key => $this->plain($row->{$key})])->all(),
            ]);

            return $row;
        });
    }

    public function archive(Model $row): Model
    {
        return $this->setStatus($row, ContentStatus::Archived, 'archived');
    }

    /**
     * Brings an archived row back. It returns as published if it exists in an earlier version.
     */
    public function restore(Model $row): Model
    {
        return $this->setStatus($row, $this->wasPublished($row) ? ContentStatus::Published : ContentStatus::Draft, 'restored');
    }

    /**
     * Deletes a row that was never published, with everything under it.
     */
    public function delete(Model $row): void
    {
        $this->ensureEditable($row->loadMissing('courseVersion')->courseVersion);

        if ($this->wasPublished($row)) {
            throw BusinessRuleException::make('CANNOT_DELETE_PUBLISHED');
        }

        $this->ensureNotInUse($row);

        DB::transaction(function () use ($row): void {
            $this->touchAncestors($row);
            $this->audit('deleted', $row);
            $this->deleteWithChildren($row);
        });
    }

    /**
     * Sets sort_order 1..n in the given order. Every uid must belong to the same parent.
     *
     * @param  class-string<Model>  $model
     * @param  list<string>  $uids
     */
    public function reorder(CourseVersion $version, string $model, array $uids, ?string $parentColumn): void
    {
        $this->ensureEditable($version);

        $rows = $model::query()->inVersion($version)->whereIn('uid', $uids)->get()->keyBy('uid');

        if ($rows->count() !== count($uids)) {
            throw BusinessRuleException::make('REORDER_UNKNOWN_ITEMS', 422);
        }

        if ($parentColumn !== null && $rows->pluck($parentColumn)->unique()->count() > 1) {
            throw BusinessRuleException::make('REORDER_MIXED_PARENTS', 422);
        }

        DB::transaction(function () use ($rows, $uids, $model, $version): void {
            foreach (array_values($uids) as $i => $uid) {
                $row = $rows[$uid];

                if ($row->sort_order !== $i + 1) {
                    $row->sort_order = $i + 1;
                    $this->markModified($row);
                    $row->save();
                }
            }

            $first = $rows->first();
            $this->touchAncestors($first);
            Audit::record('content.'.self::NAMES[$model].'_reordered', AuditCategory::Content, $version, $this->label($first), ['order' => array_values($uids)]);
        });
    }

    /**
     * Whether a row with this uid exists in any other (published or archived) version.
     */
    public function wasPublished(Model $row): bool
    {
        return $row::query()->where('uid', $row->uid)->where('course_version_id', '!=', $row->course_version_id)->exists();
    }

    /**
     * "B › المستويات › L1 › L1-01 › صوت «م»" style label for the audit log.
     */
    public function label(Model $row): string
    {
        $row->loadMissing(match (true) {
            $row instanceof Unit, $row instanceof VocabularyItem => ['courseVersion.course', 'division'],
            $row instanceof Lesson => ['courseVersion.course', 'unit'],
            $row instanceof LessonOutcome, $row instanceof LessonElement => ['courseVersion.course', 'lesson'],
            default => ['courseVersion.course'],
        });

        return match (true) {
            $row instanceof Division => "{$row->courseVersion->course->code} › {$row->code}",
            $row instanceof Unit => "{$row->courseVersion->course->code} › {$row->division->code} › {$row->code}",
            $row instanceof UnitOutcome => "{$row->courseVersion->course->code} › {$row->code}",
            $row instanceof Lesson => "{$row->courseVersion->course->code} › {$row->unit->code} › {$row->title}",
            $row instanceof LessonOutcome => "{$row->courseVersion->course->code} › {$row->lesson->code} › {$row->number}",
            $row instanceof LessonElement => "{$row->courseVersion->course->code} › {$row->lesson->code} › {$row->title}",
            $row instanceof VocabularyItem => "{$row->courseVersion->course->code} › {$row->division->code} › {$row->word}",
            default => class_basename($row),
        };
    }

    private function setStatus(Model $row, ContentStatus $status, string $event): Model
    {
        $this->ensureEditable($row->loadMissing('courseVersion')->courseVersion);

        return DB::transaction(function () use ($row, $status, $event): Model {
            $row->status = $status;
            $this->markModified($row);
            $row->save();
            $this->touchAncestors($row);
            $this->audit($event, $row);

            return $row;
        });
    }

    /**
     * Outcomes that something still points to cannot be deleted.
     */
    private function ensureNotInUse(Model $row): void
    {
        $inUse = match (true) {
            $row instanceof UnitOutcome => $row->lessonOutcomes()->exists()
                || Question::query()->where('unit_outcome_uid', $row->uid)->exists(),
            $row instanceof LessonOutcome => $row->elements()->exists()
                || Question::query()->where('lesson_outcome_uid', $row->uid)->exists(),
            default => false,
        };

        if ($inUse) {
            throw BusinessRuleException::make('OUTCOME_IN_USE');
        }
    }

    private function deleteWithChildren(Model $row): void
    {
        match (true) {
            $row instanceof Division => $this->deleteDivision($row),
            $row instanceof Unit => $this->deleteUnit($row),
            $row instanceof Lesson => $this->deleteLesson($row),
            $row instanceof LessonElement => $this->deleteElement($row),
            $row instanceof VocabularyItem => $this->deleteVocabulary($row),
            default => $row->delete(),
        };
    }

    private function deleteDivision(Division $division): void
    {
        $division->units->each(fn (Unit $unit) => $this->deleteUnit($unit));
        $division->vocabularyItems->each(fn (VocabularyItem $item) => $this->deleteVocabulary($item));
        $this->deleteRow($division);
    }

    private function deleteUnit(Unit $unit): void
    {
        $unit->lessons->each(fn (Lesson $lesson) => $this->deleteLesson($lesson));
        $unit->outcomes()->delete();
        $this->deleteRow($unit);
    }

    private function deleteLesson(Lesson $lesson): void
    {
        $lesson->elements->each(fn (LessonElement $element) => $this->deleteElement($element));
        $lesson->outcomes()->delete();
        $this->deleteRow($lesson);
    }

    private function deleteElement(LessonElement $element): void
    {
        $element->vocabularyItems()->detach();
        $this->deleteRow($element);
    }

    private function deleteRow(Model $row): void
    {
        $path = $row->getAttribute('image_path');
        $row->delete();
        ContentImage::forget(is_string($path) ? $path : null);
    }

    private function deleteVocabulary(VocabularyItem $item): void
    {
        $item->elements()->detach();
        $item->delete();
    }

    private function tracksChanges(Model $row): bool
    {
        return $row instanceof Unit || $row instanceof Lesson;
    }

    private function markModified(Model $row): void
    {
        if ($this->tracksChanges($row) && $row->change_state === ChangeState::Unchanged) {
            $row->change_state = ChangeState::Modified;
        }
    }

    /**
     * A change inside a lesson or unit shows on that lesson / unit as "modified in this draft".
     */
    private function touchAncestors(Model $row): void
    {
        if ($row instanceof LessonElement || $row instanceof LessonOutcome) {
            $row->loadMissing('lesson.unit');
        } elseif ($row instanceof Lesson || $row instanceof UnitOutcome) {
            $row->loadMissing('unit');
        }

        $lesson = match (true) {
            $row instanceof LessonElement, $row instanceof LessonOutcome => $row->lesson,
            default => null,
        };

        $unit = match (true) {
            $row instanceof Lesson, $row instanceof UnitOutcome => $row->unit,
            $lesson !== null => $lesson->unit,
            default => null,
        };

        foreach (array_filter([$lesson, $unit]) as $ancestor) {
            if ($ancestor->change_state === ChangeState::Unchanged) {
                $ancestor->forceFill(['change_state' => ChangeState::Modified])->save();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function audit(string $event, Model $row, array $metadata = []): void
    {
        Audit::record('content.'.self::NAMES[$row::class].'_'.$event, AuditCategory::Content, $row, $this->label($row), $metadata);
    }

    private function plain(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
