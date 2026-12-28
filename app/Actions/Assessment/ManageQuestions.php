<?php

namespace App\Actions\Assessment;

use App\Enums\AuditCategory;
use App\Enums\ContentStatus;
use App\Enums\ExamSelection;
use App\Enums\QuestionType;
use App\Exceptions\BusinessRuleException;
use App\Models\AttemptAnswer;
use App\Models\Course;
use App\Models\Exam;
use App\Models\LessonElement;
use App\Models\LessonOutcome;
use App\Models\Question;
use App\Services\Assessment\QuestionStructure;
use App\Services\Content\ElementDataRules;
use App\Support\Audit;
use App\Support\CourseContent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The question bank (بنك الأسئلة). A question is tied to a lesson outcome by uid; its unit
 * outcome and axis are taken from there, so it keeps working in every course version.
 */
class ManageQuestions
{
    /**
     * @param  array{lesson_outcome_uid: string, type: string, mark?: int, prompt?: string|null, prompt_audio_media_id?: int|null, prompt_image_media_id?: int|null, explanation?: string|null, explanation_image_media_id?: int|null, options?: list<array<string, mixed>>}  $data
     */
    public function create(Course $course, array $data): Question
    {
        return DB::transaction(function () use ($course, $data): Question {
            $question = $course->questions()->create([
                ...$this->outcomeLinks($course, $data['lesson_outcome_uid']),
                'type' => $data['type'],
                'mark' => $data['mark'] ?? 1,
                'prompt' => $data['prompt'] ?? null,
                'prompt_audio_media_id' => $data['prompt_audio_media_id'] ?? null,
                'prompt_image_media_id' => $data['prompt_image_media_id'] ?? null,
                'explanation' => $data['explanation'] ?? null,
                'explanation_image_media_id' => $data['explanation_image_media_id'] ?? null,
                'status' => ContentStatus::Draft,
                'created_by' => request()->user()?->getKey(),
            ]);

            $this->replaceOptions($question, $data['options'] ?? []);
            Audit::record('question.created', AuditCategory::Content, $question, $this->label($question));

            return $question;
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(Question $question, array $changes): Question
    {
        return DB::transaction(function () use ($question, $changes): Question {
            if (isset($changes['lesson_outcome_uid'])) {
                $question->fill($this->outcomeLinks($question->course, $changes['lesson_outcome_uid']));
            }

            $question->fill(array_intersect_key($changes, array_flip(['type', 'mark', 'prompt', 'prompt_audio_media_id', 'prompt_image_media_id', 'explanation', 'explanation_image_media_id'])));
            $dirty = array_keys($question->getDirty());
            $question->save();

            if (array_key_exists('options', $changes)) {
                $this->replaceOptions($question, $changes['options']);
                $dirty[] = 'options';
            }

            if ($dirty !== []) {
                Audit::record('question.updated', AuditCategory::Content, $question, $this->label($question), ['fields' => $dirty]);
            }

            return $question;
        });
    }

    /**
     * Makes the question available to exams. Its options must fit its type.
     */
    public function publish(Question $question): Question
    {
        $errors = QuestionStructure::errors($question->type, $question->optionsForChecks(), $question->prompt);

        if (trim((string) $question->prompt) === '' && $question->prompt_image_media_id === null) {
            $errors['prompt'] = __('assessment.prompt_content');
        }

        if ($errors !== []) {
            throw BusinessRuleException::make('QUESTION_STRUCTURE_INVALID', 422, meta: ['errors' => $errors]);
        }

        return $this->setStatus($question, ContentStatus::Published, 'question.published');
    }

    public function archive(Question $question): Question
    {
        $this->ensureBankStaysReady($question);

        return $this->setStatus($question, ContentStatus::Archived, 'question.archived');
    }

    public function restore(Question $question): Question
    {
        return $this->setStatus($question, ContentStatus::Draft, 'question.restored');
    }

    /**
     * Deletes a question no exam uses and no learner has answered (otherwise archive it).
     */
    public function delete(Question $question): void
    {
        $shortExams = $this->examsThatWouldRunShort($question);
        $reasons = array_keys(array_filter([
            'exams' => $question->exams()->exists(),
            'auto_exams' => $shortExams->isNotEmpty(),
            'lesson_elements' => $this->usedInElements($question),
            'answers' => AttemptAnswer::query()->where('question_id', $question->id)->exists(),
        ]));

        if ($reasons !== []) {
            throw BusinessRuleException::make('QUESTION_IN_USE', meta: ['reasons' => $reasons, 'exams' => $this->examList($shortExams)]);
        }

        DB::transaction(function () use ($question): void {
            Audit::record('question.deleted', AuditCategory::Content, $question->course, $this->label($question));
            $question->options()->delete();
            $question->delete();
        });
    }

    /**
     * A published question feeds published auto exams through its unit outcome. Taking it out of the
     * bank (delete / archive) is refused when an exam would no longer have quota × max_attempts questions.
     */
    private function ensureBankStaysReady(Question $question): void
    {
        $exams = $this->examsThatWouldRunShort($question);

        if ($exams->isNotEmpty()) {
            throw BusinessRuleException::make('QUESTION_IN_USE', meta: ['reasons' => ['auto_exams'], 'exams' => $this->examList($exams)]);
        }
    }

    /**
     * @return Collection<int, Exam>
     */
    private function examsThatWouldRunShort(Question $question): Collection
    {
        if ($question->status !== ContentStatus::Published) {
            return new Collection;
        }

        $available = Question::query()
            ->where('course_id', $question->course_id)
            ->where('status', ContentStatus::Published)
            ->where('unit_outcome_uid', $question->unit_outcome_uid)
            ->count();

        return Exam::query()
            ->where('course_id', $question->course_id)
            ->where('status', ContentStatus::Published)
            ->where('selection_method', ExamSelection::AutoByOutcomes)
            ->with(['quotas' => fn ($query) => $query->where('unit_outcome_uid', $question->unit_outcome_uid)])
            ->whereHas('quotas', fn ($query) => $query->where('unit_outcome_uid', $question->unit_outcome_uid))
            ->get()
            ->filter(fn (Exam $exam): bool => $available - 1 < $exam->quotas->sum('question_count') * $exam->max_attempts)
            ->values();
    }

    /**
     * @param  Collection<int, Exam>  $exams
     * @return list<array{id: int, title: string}>
     */
    private function examList(Collection $exams): array
    {
        return $exams->map(fn (Exam $exam): array => ['id' => $exam->id, 'title' => $exam->title])->all();
    }

    /**
     * Picked in a lesson element's data (training questions, story comprehension questions).
     */
    private function usedInElements(Question $question): bool
    {
        $courseVersions = $question->course()->first()?->versions()->pluck('id') ?? collect();

        foreach (LessonElement::query()->whereIn('course_version_id', $courseVersions)->whereNotNull('data')->with('contentType.fields')->lazy(200) as $element) {
            if (in_array($question->id, ElementDataRules::questionIds($element->contentType, $element->data), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{lesson_outcome_uid: string, unit_outcome_uid: string, axis_id: int}
     */
    private function outcomeLinks(Course $course, string $lessonOutcomeUid): array
    {
        $outcome = CourseContent::find($course, LessonOutcome::class, $lessonOutcomeUid)
            ?? throw ValidationException::withMessages(['lesson_outcome_uid' => __('validation.exists', ['attribute' => 'lesson_outcome_uid'])]);
        $outcome->loadMissing('unitOutcome');

        return [
            'lesson_outcome_uid' => $outcome->uid,
            'unit_outcome_uid' => $outcome->unitOutcome->uid,
            'axis_id' => $outcome->unitOutcome->axis_id,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $options
     */
    private function replaceOptions(Question $question, array $options): void
    {
        $question->options()->delete();

        // validated() builds the array rule by rule, so an option without text can come after a later
        // one: put them back in the order they were sent.
        ksort($options);

        foreach (array_values($options) as $i => $option) {
            $question->options()->create([
                'text' => $option['text'] ?? null,
                'media_id' => $option['media_id'] ?? null,
                'is_correct' => (bool) ($option['is_correct'] ?? false),
                'correct_position' => $question->type === QuestionType::Ordering ? ($option['correct_position'] ?? null) : null,
                'match_key' => $question->type->hasPairs() ? ($option['match_key'] ?? null) : null,
                'side' => $question->type->hasPairs() ? ($option['side'] ?? null) : null,
                'sort_order' => $i + 1,
            ]);
        }
    }

    private function setStatus(Question $question, ContentStatus $status, string $action): Question
    {
        return DB::transaction(function () use ($question, $status, $action): Question {
            $question->update(['status' => $status]);
            Audit::record($action, AuditCategory::Content, $question, $this->label($question));

            return $question;
        });
    }

    private function label(Question $question): string
    {
        return $question->loadMissing('course')->course->code.' › '.mb_strimwidth($question->prompt ?: __('assessment.image_prompt'), 0, 60, '…');
    }
}
