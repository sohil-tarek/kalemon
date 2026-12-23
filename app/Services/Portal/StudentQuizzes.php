<?php

namespace App\Services\Portal;

use App\Enums\ContentStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\AttemptAnswer;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Learner;
use App\Models\Question;
use App\Models\QuestionOption;
use Illuminate\Support\Collection;

/**
 * Quiz attempts for the student player and the result screen.
 */
class StudentQuizzes
{
    public function __construct(private StudentCourses $courses) {}

    /**
     * @return array<string, mixed>
     */
    public function start(Learner $learner, string $quizId): array
    {
        $exam = $this->exam($learner, $quizId);
        $open = ExamAttempt::query()
            ->where('exam_id', $exam->id)
            ->where('learner_id', $learner->id)
            ->whereNull('submitted_at')
            ->latest('id')
            ->first();

        if ($open !== null) {
            return $this->payload($open, false);
        }

        $used = ExamAttempt::query()
            ->where('exam_id', $exam->id)
            ->where('learner_id', $learner->id)
            ->whereNotNull('submitted_at')
            ->count();

        if ($exam->max_attempts !== null && $used >= $exam->max_attempts) {
            throw BusinessRuleException::make('QUIZ_ATTEMPTS_EXHAUSTED', 409);
        }

        $attempt = ExamAttempt::query()->create([
            'exam_id' => $exam->id,
            'learner_id' => $learner->id,
            'course_version_id' => $exam->course->published_version_id,
            'attempt_no' => $used + 1,
            'started_at' => now(),
        ]);

        return $this->payload($attempt, false);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function answer(Learner $learner, string $attemptId, array $input): array
    {
        $attempt = $this->attempt($learner, $attemptId);
        if ($attempt->submitted_at !== null) {
            throw BusinessRuleException::make('QUIZ_ATTEMPT_FINISHED', 409);
        }

        $questionId = (int) $input['question_id'];
        $existing = AttemptAnswer::query()
            ->where('exam_attempt_id', $attempt->id)
            ->where('question_id', $questionId)
            ->first();
        if ($existing !== null) {
            throw BusinessRuleException::make('QUIZ_ANSWER_LOCKED', 409);
        }

        $question = $this->questions($attempt->exam)->firstWhere('id', $questionId);
        abort_if($question === null, 404);

        $answer = $input['answer'] ?? [];
        if (! is_array($answer)) {
            $answer = ['value' => $answer];
        }
        if (isset($input['option_id'])) {
            $answer['option_id'] = $input['option_id'];
        }

        $optionId = $answer['option_id'] ?? null;
        $correct = false;
        if ($optionId !== null) {
            $correct = QuestionOption::query()
                ->where('question_id', $question->id)
                ->whereKey((int) $optionId)
                ->where('is_correct', true)
                ->exists();
        }

        AttemptAnswer::query()->create([
            'exam_attempt_id' => $attempt->id,
            'question_id' => $question->id,
            'sort_order' => $attempt->answers()->count() + 1,
            'answer' => $answer,
            'is_correct' => $correct,
            'answered_at' => now(),
        ]);

        return [
            'question_id' => $question->id,
            'locked' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function finish(Learner $learner, string $attemptId): array
    {
        $attempt = $this->attempt($learner, $attemptId);
        if ($attempt->submitted_at !== null) {
            return $this->payload($attempt->fresh(['answers', 'exam']), true);
        }

        $questions = $this->questions($attempt->exam);
        $answers = $attempt->answers()->get()->keyBy('question_id');
        $correct = $questions->filter(fn (Question $question): bool => (bool) $answers->get($question->id)?->is_correct)->count();
        $total = $questions->count();
        $score = $total === 0 ? 0.0 : round($correct / $total * 100, 2);
        $passed = $score >= (float) $attempt->exam->pass_threshold;

        $attempt->update([
            'score' => $score,
            'passed' => $passed,
            'submitted_at' => now(),
        ]);

        if ($passed) {
            $learner->increment('stars');
        }

        return $this->payload($attempt->fresh(['answers', 'exam']), true);
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Learner $learner, string $attemptId): array
    {
        return $this->payload($this->attempt($learner, $attemptId), true);
    }

    private function exam(Learner $learner, string $quizId): Exam
    {
        $exam = Exam::query()
            ->whereKey((int) $quizId)
            ->where('status', ContentStatus::Published)
            ->with('course')
            ->first();
        abort_if($exam === null, 404);

        $allowed = $this->courses->courses($learner)->contains(fn ($course): bool => $course->id === $exam->course_id);
        abort_if(! $allowed, 404);

        return $exam;
    }

    private function attempt(Learner $learner, string $attemptId): ExamAttempt
    {
        $attempt = ExamAttempt::query()
            ->where('learner_id', $learner->id)
            ->whereKey((int) $attemptId)
            ->with(['exam.course', 'answers'])
            ->first();
        abort_if($attempt === null, 404);

        return $attempt;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ExamAttempt $attempt, bool $reveal): array
    {
        $attempt->loadMissing(['exam', 'answers']);
        $questions = $this->questions($attempt->exam);
        $answers = $attempt->answers->keyBy('question_id');
        $correct = $questions->filter(fn (Question $question): bool => (bool) $answers->get($question->id)?->is_correct)->count();
        $total = $questions->count();

        return [
            'id' => $attempt->id,
            'exam_id' => $attempt->exam_id,
            'title' => $attempt->exam->title,
            'attempt_no' => $attempt->attempt_no,
            'pass_threshold' => $attempt->exam->pass_threshold,
            'max_attempts' => $attempt->exam->max_attempts,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'passed' => $attempt->passed,
            'correct' => $reveal ? $correct : null,
            'total' => $total,
            'questions' => $questions->map(function (Question $question) use ($answers, $reveal): array {
                $answer = $answers->get($question->id);

                return [
                    'id' => $question->id,
                    'prompt' => $question->prompt,
                    'answered' => $answer !== null,
                    'answer' => $answer?->answer,
                    'is_correct' => $reveal ? $answer?->is_correct : null,
                    'options' => $question->options->map(fn (QuestionOption $option): array => [
                        'id' => $option->id,
                        'text' => $option->text,
                        'is_correct' => $reveal ? $option->is_correct : null,
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * @return Collection<int, Question>
     */
    private function questions(Exam $exam)
    {
        $exam->loadMissing(['questions.options', 'quotas']);

        if ($exam->selection_method->value === 'manual') {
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
}
