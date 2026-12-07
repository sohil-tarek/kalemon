<?php

namespace App\Services;

use App\Enums\ContentStatus;
use App\Enums\FieldDataKind;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Question;
use App\Models\UnitOutcome;
use App\Models\VocabularyItem;

/**
 * The checks a draft must pass before it can be published (business rules 3, 7, 8).
 *
 * Blocking: no divisions; elements without a lesson outcome; required content-type fields
 * left empty (e.g. a video's transcript); vocabulary without human audio.
 * Warnings: outcome gaps; unit outcomes with no published questions in the bank.
 */
class VersionPublishChecker
{
    /**
     * Checks the whole version, or only one lesson (its elements, their vocabulary and the
     * unit outcomes its lesson outcomes feed) when `$lesson` is given.
     *
     * @return array{blocking: list<array<string, mixed>>, warnings: list<array<string, mixed>>}
     */
    public function check(CourseVersion $version, ?Lesson $lesson = null): array
    {
        $blocking = [];
        $warnings = [];

        if ($lesson === null && ! Division::query()->inVersion($version)->exists()) {
            $blocking[] = $this->issue('NO_DIVISIONS');
        }

        if ($lesson !== null && ! $lesson->outcomes()->exists()) {
            $warnings[] = $this->issue('LESSON_WITHOUT_OUTCOMES', $lesson->uid, $lesson->title);
        }

        $elements = LessonElement::query()->inVersion($version)
            ->when($lesson, fn ($query) => $query->where('lesson_id', $lesson->id))
            ->where('status', '!=', ContentStatus::Archived)
            ->with(['contentType.fields', 'lesson'])
            ->withCount('vocabularyItems')
            ->get();

        foreach ($elements as $element) {
            if ($element->lesson_outcome_id === null) {
                $blocking[] = $this->issue('ELEMENT_WITHOUT_OUTCOME', $element->uid, "{$element->lesson->code} › {$element->title}");
            }

            foreach ($element->contentType->fields->where('is_required', true) as $field) {
                // Vocabulary picked from the level list is stored as links, not in `data`.
                $linkedVocabulary = $field->data_kind === FieldDataKind::BankItems && $element->vocabulary_items_count > 0;

                if (! $linkedVocabulary && blank($element->data[$field->field_key] ?? null)) {
                    $blocking[] = [
                        ...$this->issue('REQUIRED_FIELD_MISSING', $element->uid, "{$element->lesson->code} › {$element->title} › {$field->name}", [
                            'field' => $field->name,
                            'key' => $field->field_key,
                            'element' => $element->title,
                        ]),
                        'field_key' => $field->field_key,
                    ];
                }
            }
        }

        VocabularyItem::query()->inVersion($version)
            ->when($lesson, fn ($query) => $query->whereHas('elements', fn ($elements) => $elements->where('lesson_id', $lesson->id)))
            ->where('status', '!=', ContentStatus::Archived)
            ->where('has_human_audio', false)
            ->each(function (VocabularyItem $item) use (&$blocking): void {
                $blocking[] = $this->issue('VOCABULARY_WITHOUT_HUMAN_AUDIO', $item->uid, $item->word);
            });

        $outcomes = UnitOutcome::query()->inVersion($version)
            ->when($lesson, fn ($query) => $query->whereIn('id', $lesson->outcomes()->select('unit_outcome_id')))
            ->where('status', '!=', ContentStatus::Archived)
            ->get();
        $gapIds = UnitOutcome::query()->inVersion($version)->gaps()->pluck('id')->all();
        $bankCounts = Question::query()
            ->where('course_id', $version->course_id)
            ->where('status', ContentStatus::Published)
            ->whereIn('unit_outcome_uid', $outcomes->pluck('uid'))
            ->selectRaw('unit_outcome_uid, count(*) as total')
            ->groupBy('unit_outcome_uid')
            ->pluck('total', 'unit_outcome_uid');

        foreach ($outcomes as $outcome) {
            if (in_array($outcome->id, $gapIds, true)) {
                $warnings[] = $this->issue('OUTCOME_GAP', $outcome->uid, $outcome->code);
            }

            if ((int) ($bankCounts[$outcome->uid] ?? 0) === 0) {
                $warnings[] = $this->issue('OUTCOME_WITHOUT_QUESTIONS', $outcome->uid, $outcome->code);
            }
        }

        return ['blocking' => $blocking, 'warnings' => $warnings];
    }

    /**
     * @param  array<string, string>  $replace
     * @return array{code: string, detail: string, target_uid: string|null, label: string|null}
     */
    private function issue(string $code, ?string $targetUid = null, ?string $label = null, array $replace = []): array
    {
        return [
            'code' => $code,
            'detail' => __('checks.'.$code, $replace),
            'target_uid' => $targetUid,
            'label' => $label,
        ];
    }
}
