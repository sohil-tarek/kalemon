<?php

namespace App\Http\Resources;

use App\Enums\ExamSelection;
use App\Models\Exam;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/**
 * An exam with its selection (quotas or question ids) and its result stats.
 *
 * @mixin Exam
 */
class ExamResource extends JsonApiResource
{
    /**
     * Lightweight exam representation embedded in division and unit responses
     * without running extra queries per exam.
     *
     * @return array<string, mixed>|null
     */
    public static function summary(?Exam $exam): ?array
    {
        if ($exam === null) {
            return null;
        }

        return [
            'id' => $exam->id,
            'course_id' => $exam->course_id,
            'title' => $exam->title,
            'scope' => $exam->scope->value,
            'scope_label' => $exam->scope->label(),
            'division_uid' => $exam->division_uid,
            'unit_uid' => $exam->unit_uid,
            'selection_method' => $exam->selection_method->value,
            'selection_method_label' => $exam->selection_method->label(),
            'pass_threshold' => $exam->pass_threshold,
            'max_attempts' => $exam->max_attempts,
            'time_limit_minutes' => $exam->time_limit_minutes,
            'shuffle_questions' => $exam->shuffle_questions,
            'counts_toward_mastery' => $exam->counts_toward_mastery,
            'status' => $exam->status->value,
            'status_label' => $exam->status->label(),
            'created_at' => $exam->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        $auto = $this->selection_method === ExamSelection::AutoByOutcomes;

        return [
            'course_id' => $this->course_id,
            'title' => $this->title,
            'scope' => $this->scope->value,
            'scope_label' => $this->scope->label(),
            'division_uid' => $this->division_uid,
            'unit_uid' => $this->unit_uid,
            'lesson_uid' => $this->lesson_uid,
            'selection_method' => $this->selection_method->value,
            'selection_method_label' => $this->selection_method->label(),
            'pass_threshold' => $this->pass_threshold,
            'max_attempts' => $this->max_attempts,
            'time_limit_minutes' => $this->time_limit_minutes,
            'shuffle_questions' => $this->shuffle_questions,
            'counts_toward_mastery' => $this->counts_toward_mastery,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'quotas' => fn (): array => $auto
                ? $this->quotas()->get()->map->only(['unit_outcome_uid', 'question_count'])->all()
                : [],
            'question_ids' => fn (): array => $auto ? [] : $this->questions()->pluck('questions.id')->all(),
            'question_count' => fn (): int => $auto ? (int) $this->quotas()->sum('question_count') : $this->questions()->count(),
            'attempts_count' => fn (): int => $this->attempts()->count(),
            'pass_rate' => fn (): ?float => ($total = $this->attempts()->whereNotNull('submitted_at')->count()) === 0
                ? null
                : round($this->attempts()->where('passed', true)->count() / $total * 100, 1),
            'average_score' => fn (): ?float => ($avg = $this->attempts()->whereNotNull('score')->avg('score')) === null ? null : round((float) $avg, 1),
            'duplicated_from_id' => $this->duplicated_from_id,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
