<?php

namespace App\Services\Assessment;

use App\Enums\ContentStatus;
use App\Enums\ExamSelection;
use App\Models\Exam;
use App\Models\Question;

/**
 * Bank readiness (جاهزية البنك, rule 15): in auto mode each outcome needs at least
 * quota × max_attempts published questions, so every attempt can get a different set.
 * In manual mode every picked question must be published.
 */
class ExamReadiness
{
    /**
     * @return array{ready: bool, total_questions: int, outcomes: list<array<string, mixed>>, issues: list<string>}
     */
    public function check(Exam $exam): array
    {
        return $exam->selection_method === ExamSelection::AutoByOutcomes ? $this->auto($exam) : $this->manual($exam);
    }

    /**
     * @return array{ready: bool, total_questions: int, outcomes: list<array<string, mixed>>, issues: list<string>}
     */
    private function auto(Exam $exam): array
    {
        $quotas = $exam->quotas()->get();
        $available = Question::query()
            ->where('course_id', $exam->course_id)
            ->where('status', ContentStatus::Published)
            ->whereIn('unit_outcome_uid', $quotas->pluck('unit_outcome_uid'))
            ->selectRaw('unit_outcome_uid, count(*) as total')
            ->groupBy('unit_outcome_uid')
            ->pluck('total', 'unit_outcome_uid');

        $outcomes = $quotas->map(function ($quota) use ($exam, $available): array {
            $needed = $quota->question_count * $exam->max_attempts;
            $have = (int) ($available[$quota->unit_outcome_uid] ?? 0);

            return [
                'unit_outcome_uid' => $quota->unit_outcome_uid,
                'quota' => $quota->question_count,
                'needed' => $needed,
                'available' => $have,
                'ready' => $have >= $needed,
            ];
        })->values()->all();

        $issues = $quotas->isEmpty() ? [__('assessment.no_quotas')] : [];

        return [
            'ready' => $issues === [] && collect($outcomes)->every(fn (array $outcome): bool => $outcome['ready']),
            'total_questions' => (int) $quotas->sum('question_count'),
            'outcomes' => $outcomes,
            'issues' => $issues,
        ];
    }

    /**
     * @return array{ready: bool, total_questions: int, outcomes: list<array<string, mixed>>, issues: list<string>}
     */
    private function manual(Exam $exam): array
    {
        $questions = $exam->questions()->get(['questions.id', 'questions.status']);
        $issues = [];

        if ($questions->isEmpty()) {
            $issues[] = __('assessment.no_questions');
        }

        if ($questions->contains(fn (Question $question): bool => $question->status !== ContentStatus::Published)) {
            $issues[] = __('assessment.unpublished_questions');
        }

        return ['ready' => $issues === [], 'total_questions' => $questions->count(), 'outcomes' => [], 'issues' => $issues];
    }
}
