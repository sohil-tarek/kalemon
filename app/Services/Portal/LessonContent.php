<?php

namespace App\Services\Portal;

use App\Enums\ContentStatus;
use App\Enums\ExamSelection;
use App\Enums\FieldDataKind;
use App\Models\CourseVersion;
use App\Models\Exam;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\MediaAsset;
use App\Models\Question;
use App\Support\BareqLessonPlayer;
use App\Support\ContentImage;
use App\Support\WidgetArchive;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Published lesson and element payloads for portal readers.
 */
class LessonContent
{
    /**
     * @return array<string, mixed>
     */
    public function lesson(Lesson $lesson): array
    {
        $lesson->load([
            'unit:id,uid',
            'elements' => fn ($query) => $query->where('status', '!=', ContentStatus::Archived)->orderBy('sort_order'),
            'elements.contentType',
        ]);

        return [
            'code' => $lesson->code,
            'title' => $lesson->title,
            'image_url' => ContentImage::url($lesson->image_path),
            'unit_uid' => $lesson->unit->uid,
            'elements' => $lesson->elements->map(fn (LessonElement $element): array => [
                'uid' => $element->uid,
                'title' => $element->title,
                'content_type_id' => $element->content_type_id,
                'type' => $this->type($element),
                'phase' => $element->phase->value,
                'required' => (bool) ($element->data['required'] ?? false),
                'sort_order' => $element->sort_order,
                'image_url' => ContentImage::url($element->image_path),
                'data' => BareqLessonPlayer::withPublicUrl($element->data ?? []),
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function element(LessonElement $element): array
    {
        $element->loadMissing(['contentType.fields', 'lesson:id,uid,status']);
        $widget = WidgetArchive::forElement($element);

        return [
            'title' => $element->title,
            'image_url' => ContentImage::url($element->image_path),
            'data' => BareqLessonPlayer::withPublicUrl($element->data ?? []),
            'files' => $this->files($element),
            'widget_url' => WidgetArchive::url($widget?->path),
            'type' => $this->type($element),
            'phase' => $element->phase->value,
            'required' => (bool) ($element->data['required'] ?? false),
            'sort_order' => $element->sort_order,
            'lesson_uid' => $element->lesson->uid,
            'exam' => $this->exam($element),
        ];
    }

    /**
     * @return array{id: int, name: string, symbol: string|null, image_url: string|null}
     */
    private function type(LessonElement $element): array
    {
        $element->loadMissing('contentType');

        return [
            'id' => $element->contentType->id,
            'name' => $element->contentType->name,
            'symbol' => $element->contentType->symbol,
            'image_url' => ContentImage::url($element->contentType->image_path),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function exam(LessonElement $element): ?array
    {
        $examId = $element->exam_id ?? $this->examIdFromData($element);

        if ($examId === null) {
            return null;
        }

        $courseId = CourseVersion::query()->whereKey($element->course_version_id)->value('course_id');
        $exam = Exam::query()
            ->whereKey($examId)
            ->where('course_id', $courseId)
            ->with(['quotas', 'questions.options'])
            ->first();

        if ($exam === null) {
            return null;
        }

        return [
            'id' => $exam->id,
            'title' => $exam->title,
            'scope' => $exam->scope->value,
            'division_uid' => $exam->division_uid,
            'unit_uid' => $exam->unit_uid,
            'lesson_uid' => $exam->lesson_uid,
            'selection_method' => $exam->selection_method->value,
            'pass_threshold' => $exam->pass_threshold,
            'max_attempts' => $exam->max_attempts,
            'time_limit_minutes' => $exam->time_limit_minutes,
            'shuffle_questions' => $exam->shuffle_questions,
            'counts_toward_mastery' => $exam->counts_toward_mastery,
            'status' => $exam->status->value,
            'quotas' => $exam->quotas->map(fn ($quota): array => [
                'unit_outcome_uid' => $quota->unit_outcome_uid,
                'question_count' => $quota->question_count,
            ])->values()->all(),
            'questions' => $this->examQuestions($exam)->map(fn (Question $question): array => $this->question($question))->values()->all(),
        ];
    }

    private function examIdFromData(LessonElement $element): ?int
    {
        foreach ($element->contentType->fields as $field) {
            if ($field->data_kind !== FieldDataKind::Exam) {
                continue;
            }

            $value = $element->data[$field->field_key] ?? null;

            if (is_numeric($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * @return Collection<int, Question>
     */
    private function examQuestions(Exam $exam): Collection
    {
        if ($exam->selection_method === ExamSelection::Manual) {
            return $exam->questions
                ->filter(fn (Question $question): bool => $question->status === ContentStatus::Published)
                ->values();
        }

        return Question::query()
            ->where('course_id', $exam->course_id)
            ->where('status', ContentStatus::Published)
            ->whereIn('unit_outcome_uid', $exam->quotas->pluck('unit_outcome_uid'))
            ->with('options')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function question(Question $question): array
    {
        return [
            'id' => $question->id,
            'type' => $question->type->value,
            'mark' => $question->mark,
            'prompt' => $question->prompt,
            'prompt_image_url' => $this->mediaFile($question->prompt_image_media_id)['url'] ?? null,
            'prompt_audio_url' => $this->mediaFile($question->prompt_audio_media_id)['url'] ?? null,
            'explanation' => $question->explanation,
            'explanation_image_url' => $this->mediaFile($question->explanation_image_media_id)['url'] ?? null,
            'lesson_outcome_uid' => $question->lesson_outcome_uid,
            'unit_outcome_uid' => $question->unit_outcome_uid,
            'options' => $question->options->map(fn ($option): array => [
                'id' => $option->id,
                'text' => $option->text,
                'image_url' => $this->mediaFile($option->media_id)['url'] ?? null,
                'is_correct' => $option->is_correct,
                'correct_position' => $option->correct_position,
                'match_key' => $option->match_key,
                'side' => $option->side?->value,
                'sort_order' => $option->sort_order,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function files(LessonElement $element): array
    {
        $data = $element->data ?? [];
        $files = [];

        foreach ($element->contentType->fields as $field) {
            $value = $data[$field->field_key] ?? null;

            if (in_array($field->data_kind, [FieldDataKind::Image, FieldDataKind::VideoFile, FieldDataKind::AudioFile, FieldDataKind::ArchiveFile, FieldDataKind::TranscriptFile], true)) {
                $files[$field->field_key] = $this->mediaFile($value);
            }

            if ($field->data_kind === FieldDataKind::ImageText && is_array($value)) {
                $files[$field->field_key] = collect($value)->map(fn (mixed $item): ?array => $this->mediaFile(is_array($item) ? ($item['image'] ?? null) : null))->all();
            }
        }

        return $files;
    }

    /**
     * @return array{id: int, url: string|null, kind: string}|null
     */
    private function mediaFile(mixed $value): ?array
    {
        if (! is_numeric($value)) {
            return null;
        }

        $media = MediaAsset::query()->find((int) $value);

        if ($media === null) {
            return null;
        }

        return [
            'id' => $media->id,
            'kind' => $media->kind->value,
            'url' => $media->external_url ?? ($media->path !== null ? Storage::disk($media->disk)->url($media->path) : null),
        ];
    }
}
