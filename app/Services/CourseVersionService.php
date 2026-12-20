<?php

namespace App\Services;

use App\Enums\AuditCategory;
use App\Enums\ChangeState;
use App\Enums\ContentStatus;
use App\Enums\CourseStatus;
use App\Enums\VersionSource;
use App\Enums\VersionStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\LessonOutcome;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\VocabularyItem;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Whole-course versioning (docs/database.md §0, decision 2; business rule 6).
 *
 * - startDraft(): copies the published tree into a new draft; every row keeps its `uid`.
 * - publish(): runs the blocking checks, archives the old published version, promotes the draft.
 * - discard(): deletes a draft that is not needed any more.
 */
class CourseVersionService
{
    public function __construct(private VersionPublishChecker $checker) {}

    public function startDraft(Course $course, ?string $changeSummary = null): CourseVersion
    {
        if ($course->draft_version_id !== null) {
            throw BusinessRuleException::make('DRAFT_ALREADY_EXISTS');
        }

        $published = $course->publishedVersion;

        if ($published === null) {
            throw BusinessRuleException::make('COURSE_NOT_PUBLISHED');
        }

        return DB::transaction(function () use ($course, $published, $changeSummary): CourseVersion {
            $draft = $course->versions()->create([
                'version_number' => $this->nextVersionNumber($course),
                'status' => VersionStatus::Draft,
                'based_on_version_id' => $published->id,
                'source' => VersionSource::Manual,
                'change_summary' => $changeSummary,
                'created_by' => request()->user()?->getKey(),
            ]);

            $this->copyTree($published, $draft);
            $course->update(['draft_version_id' => $draft->id]);

            Audit::record('version.draft_started', AuditCategory::Content, $draft, "{$course->name} › {$draft->version_number}", [
                'based_on' => $published->version_number,
            ]);

            return $draft;
        });
    }

    public function publish(CourseVersion $version, ?string $changeSummary = null): CourseVersion
    {
        if ($version->status !== VersionStatus::Draft) {
            throw BusinessRuleException::make('VERSION_NOT_EDITABLE');
        }

        $checks = $this->checker->check($version);

        if ($checks['blocking'] !== []) {
            throw BusinessRuleException::make('PUBLISH_CHECKS_FAILED', 422, meta: ['checks' => $checks]);
        }

        return DB::transaction(function () use ($version, $changeSummary, $checks): CourseVersion {
            $course = $version->course;
            $previous = $course->publishedVersion;

            $previous?->update(['status' => VersionStatus::Archived]);

            // The first published version of a course is always 1.0.
            if ($previous === null && version_compare($version->version_number, '1.0', '<')) {
                $version->version_number = '1.0';
            }

            $version->fill([
                'status' => VersionStatus::Published,
                'change_summary' => $changeSummary ?? $version->change_summary,
                'published_by' => request()->user()?->getKey(),
                'published_at' => now(),
            ])->save();

            foreach ($this->versionedModels() as $model) {
                $model::query()->inVersion($version)->where('status', ContentStatus::Draft)->update(['status' => ContentStatus::Published]);
            }

            $course->update([
                'published_version_id' => $version->id,
                'draft_version_id' => null,
                // A course taken offline stays offline until it is published again.
                'status' => $course->isOffline() ? CourseStatus::UnderConstruction : CourseStatus::Available,
            ]);

            Audit::record('version.published', AuditCategory::Content, $version, "{$course->name} › {$version->version_number}", [
                'previous' => $previous?->version_number,
                'warnings' => count($checks['warnings']),
            ]);

            return $version;
        });
    }

    /**
     * Deletes a draft. A course that has never been published keeps its only draft.
     */
    public function discard(CourseVersion $version): void
    {
        if ($version->status !== VersionStatus::Draft) {
            throw BusinessRuleException::make('VERSION_NOT_EDITABLE');
        }

        if ($version->course->published_version_id === null) {
            throw BusinessRuleException::make('CANNOT_DISCARD_ONLY_VERSION');
        }

        DB::transaction(function () use ($version): void {
            $course = $version->course;
            $course->update(['draft_version_id' => null]);

            $this->deleteTree($version);

            Audit::record('version.draft_discarded', AuditCategory::Content, $course, "{$course->name} › {$version->version_number}");

            $version->delete();
        });
    }

    /**
     * Removes every content row of a version (children first). The caller deletes the version row.
     */
    public function deleteTree(CourseVersion $version): void
    {
        $elementIds = LessonElement::query()->inVersion($version)->pluck('id');
        DB::table('element_vocabulary')->whereIn('lesson_element_id', $elementIds)->delete();

        foreach ([LessonElement::class, VocabularyItem::class, LessonOutcome::class, Lesson::class, UnitOutcome::class, Unit::class, Division::class] as $model) {
            $model::query()->inVersion($version)->delete();
        }
    }

    /**
     * 0.x → next is decided at publish; 1.0 → 1.1; 1.9 → 1.10.
     */
    private function nextVersionNumber(Course $course): string
    {
        $latest = $course->versions()->pluck('version_number')
            ->sort(fn (string $a, string $b): int => version_compare($a, $b))
            ->last() ?? '0.0';

        [$major, $minor] = array_map('intval', explode('.', $latest) + [1 => 0]);

        return $major.'.'.($minor + 1);
    }

    /**
     * Copies every versioned row from one version into another, keeping uids and remapping ids.
     */
    private function copyTree(CourseVersion $from, CourseVersion $to): void
    {
        $divisionIds = $this->copyRows(Division::class, $from, $to);
        $unitIds = $this->copyRows(Unit::class, $from, $to, ['division_id' => $divisionIds]);
        $unitOutcomeIds = $this->copyRows(UnitOutcome::class, $from, $to, ['unit_id' => $unitIds]);
        $lessonIds = $this->copyRows(Lesson::class, $from, $to, ['unit_id' => $unitIds]);
        $lessonOutcomeIds = $this->copyRows(LessonOutcome::class, $from, $to, ['lesson_id' => $lessonIds, 'unit_outcome_id' => $unitOutcomeIds]);
        $vocabularyIds = $this->copyRows(VocabularyItem::class, $from, $to, ['division_id' => $divisionIds]);
        $elementIds = $this->copyRows(LessonElement::class, $from, $to, ['lesson_id' => $lessonIds, 'lesson_outcome_id' => $lessonOutcomeIds]);

        $links = DB::table('element_vocabulary')->whereIn('lesson_element_id', array_keys($elementIds))->get();

        foreach ($links as $link) {
            DB::table('element_vocabulary')->insert([
                'lesson_element_id' => $elementIds[$link->lesson_element_id],
                'vocabulary_item_id' => $vocabularyIds[$link->vocabulary_item_id] ?? $link->vocabulary_item_id,
                'sort_order' => $link->sort_order,
            ]);
        }
    }

    /**
     * @param  class-string<Division|Unit|UnitOutcome|Lesson|LessonOutcome|VocabularyItem|LessonElement>  $model
     * @param  array<string, array<int, int>>  $remap  foreign key => [old id => new id]
     * @return array<int, int> old id => new id
     */
    private function copyRows(string $model, CourseVersion $from, CourseVersion $to, array $remap = []): array
    {
        $ids = [];

        foreach ($model::query()->inVersion($from)->orderBy('id')->get() as $row) {
            $copy = $row->replicateIntoVersion($to);

            foreach ($remap as $column => $map) {
                if ($row->{$column} !== null) {
                    $copy->{$column} = $map[$row->{$column}];
                }
            }

            if (array_key_exists('change_state', $row->getAttributes())) {
                $copy->change_state = ChangeState::Unchanged;
            }

            $copy->save();
            $ids[$row->id] = $copy->id;
        }

        return $ids;
    }

    /**
     * @return list<class-string>
     */
    private function versionedModels(): array
    {
        return [Division::class, Unit::class, UnitOutcome::class, Lesson::class, LessonOutcome::class, VocabularyItem::class, LessonElement::class];
    }
}
