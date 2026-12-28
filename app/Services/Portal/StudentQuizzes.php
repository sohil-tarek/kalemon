<?php

namespace App\Services\Portal;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Enums\QuestionType;
use App\Exceptions\BusinessRuleException;
use App\Models\AttemptAnswer;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Learner;
use App\Models\LearnerElementAttempt;
use App\Models\LessonElement;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Services\Assessment\ExamGrader;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Quiz attempts for the student player and the result screen.
 */
class StudentQuizzes
{
    public function __construct(private StudentCourses $courses, private StudentProgress $progress) {}

    /**
     * @return array<string, mixed>
     */
    public function start(Learner $learner, string $quizId): array
    {
        $exam = $this->exam($learner, $quizId);
        $this->ensureOpen($learner, $exam);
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

        $maxAttempts = $this->courses->access($learner, $exam->course)->maxAttempts($exam->max_attempts);

        if ($maxAttempts !== null && $used >= $maxAttempts) {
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
        $this->ensureOpen($learner, $attempt->exam);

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
        foreach (['option_id', 'option_ids', 'pairs'] as $key) {
            if (isset($input[$key])) {
                $answer[$key] = $input[$key];
            }
        }

        AttemptAnswer::query()->create([
            'exam_attempt_id' => $attempt->id,
            'question_id' => $question->id,
            'sort_order' => $attempt->answers()->count() + 1,
            'answer' => $answer,
            'is_correct' => ExamGrader::isCorrect($question->type, $question->options->toArray(), $answer),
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
        $score = $this->result($questions, $answers)['score'];
        $passed = $score === null ? null : $score >= (float) $attempt->exam->pass_threshold;

        $attempt->update([
            'score' => $score,
            'passed' => $passed,
            'submitted_at' => now(),
        ]);

        if ($passed) {
            $learner->increment('stars');
        }
        if ($passed !== false) {
            $this->progress->syncEnrollment($learner, $attempt->exam->course);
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

    /**
     * The result of a quiz sent from the lesson player, in the shape of a quiz attempt.
     *
     * @return array<string, mixed>
     */
    public function showLesson(Learner $learner, string $attemptId): array
    {
        $attempt = LearnerElementAttempt::query()
            ->where('learner_id', $learner->id)
            ->where('kind', 'quiz')
            ->whereKey((int) $attemptId)
            ->with('exam')
            ->first();
        abort_if($attempt === null, 404);

        $questions = $attempt->exam === null ? collect() : $this->questions($attempt->exam);

        return [
            'id' => $attempt->id,
            'exam_id' => $attempt->exam_id,
            'title' => $attempt->exam?->title ?? LessonElement::query()->where('uid', $attempt->element_uid)->latest('id')->value('title'),
            'lesson_uid' => $attempt->lesson_uid,
            'element_uid' => $attempt->element_uid,
            'attempt_no' => LearnerElementAttempt::query()
                ->where('learner_id', $learner->id)
                ->where('element_uid', $attempt->element_uid)
                ->where('kind', 'quiz')
                ->where('id', '<=', $attempt->id)
                ->count(),
            'pass_threshold' => $attempt->exam?->pass_threshold,
            'submitted_at' => $attempt->created_at?->toIso8601String(),
            'passed' => $attempt->passed,
            'score' => $attempt->score === null ? null : (float) $attempt->score,
            ...$this->questionResults($questions, $this->lessonAnswers($attempt, $questions), true),
            ...$this->lessonCounts($attempt, $questions),
        ];
    }

    /**
     * Submitted quizzes since a date, newest first: exam attempts and quizzes sent from a lesson.
     * The two kinds have separate ids, so attempt_type says which result endpoint an id belongs to.
     *
     * @return list<array<string, mixed>>
     */
    public function reportRows(Learner $learner, CarbonInterface $from): array
    {
        $questionsByExam = [];
        $questions = function (?Exam $exam) use (&$questionsByExam): Collection {
            return $exam === null ? collect() : $questionsByExam[$exam->id] ??= $this->questions($exam);
        };

        $examAttempts = ExamAttempt::query()
            ->where('learner_id', $learner->id)
            ->where('submitted_at', '>=', $from)
            ->with(['exam', 'answers'])
            ->get()
            ->map(fn (ExamAttempt $attempt): array => $this->reportRow(
                $attempt,
                'quiz_attempt',
                match ($attempt->exam->scope) {
                    ExamScope::Lesson => 'lesson',
                    ExamScope::Unit => 'unit',
                    ExamScope::Division => 'level',
                },
                $attempt->exam->title,
                $attempt->submitted_at,
                $this->counts($questions($attempt->exam), $attempt->answers->keyBy('question_id')),
            ));

        $lessonAttempts = LearnerElementAttempt::query()
            ->where('learner_id', $learner->id)
            ->where('kind', 'quiz')
            ->where('created_at', '>=', $from)
            ->with('exam')
            ->get();
        $elementTitles = LessonElement::query()
            ->whereIn('uid', $lessonAttempts->whereNull('exam_id')->pluck('element_uid')->unique())
            ->orderBy('id')
            ->pluck('title', 'uid');

        return $lessonAttempts
            ->map(fn (LearnerElementAttempt $attempt): array => $this->reportRow(
                $attempt,
                'lesson_attempt',
                'lesson',
                $attempt->exam?->title ?? $elementTitles->get($attempt->element_uid),
                $attempt->created_at,
                $this->lessonCounts($attempt, $attempt->results === null ? $questions($attempt->exam) : collect()),
            ))
            ->toBase()
            ->concat($examAttempts)
            ->sortByDesc(fn (array $row): int => strtotime($row['submitted_at']))
            ->values()
            ->all();
    }

    /**
     * @param  array{correct: int, total: int}  $counts
     * @return array<string, mixed>
     */
    private function reportRow(ExamAttempt|LearnerElementAttempt $attempt, string $type, string $source, ?string $title, CarbonInterface $submittedAt, array $counts): array
    {
        return [
            'id' => $attempt->id,
            'attempt_type' => $type,
            'source' => $source,
            'exam_id' => $attempt->exam_id,
            'title' => $title,
            'passed' => $attempt->passed,
            'submitted_at' => $submittedAt->toIso8601String(),
            ...$counts,
            'percent' => $attempt->score === null ? null : (float) $attempt->score,
        ];
    }

    /**
     * The answers of a lesson quiz as attempt answers. Attempts saved without results are graded again.
     *
     * @param  Collection<int, Question>  $questions
     * @return Collection<int, AttemptAnswer>
     */
    private function lessonAnswers(LearnerElementAttempt $attempt, Collection $questions): Collection
    {
        $sent = collect($attempt->payload['answers'] ?? [])->keyBy('question_id');

        return $questions
            ->map(function (Question $question) use ($attempt, $sent): ?AttemptAnswer {
                $answer = array_filter(
                    array_diff_key($sent->get($question->id) ?? [], ['question_id' => true]),
                    fn (mixed $value): bool => $value !== null,
                );

                return $answer === [] ? null : new AttemptAnswer([
                    'question_id' => $question->id,
                    'answer' => $answer,
                    'is_correct' => $attempt->results === null
                        ? ExamGrader::isCorrect($question->type, $question->options->toArray(), $answer)
                        : ($attempt->results[$question->id] ?? null),
                ]);
            })
            ->filter()
            ->keyBy('question_id');
    }

    /**
     * @param  Collection<int, Question>  $questions  only used when the attempt has no saved results
     * @return array{correct: int, total: int}
     */
    private function lessonCounts(LearnerElementAttempt $attempt, Collection $questions): array
    {
        return $attempt->results === null
            ? $this->counts($questions, $this->lessonAnswers($attempt, $questions))
            : ['correct' => count(array_filter($attempt->results)), 'total' => count($attempt->results)];
    }

    /**
     * @param  Collection<int, Question>  $questions
     * @param  Collection<int, AttemptAnswer>  $answers
     * @return array{correct: int, total: int}
     */
    private function counts(Collection $questions, Collection $answers): array
    {
        return [
            'correct' => $questions->filter(fn (Question $question): bool => (bool) $answers->get($question->id)?->is_correct)->count(),
            'total' => $questions->count(),
        ];
    }

    /**
     * The exam must be open for the student: reached (self / hybrid) or assigned and not closed (class).
     */
    private function ensureOpen(Learner $learner, Exam $exam): void
    {
        if (! $this->courses->access($learner, $exam->course)->examOpen($exam->id)) {
            throw BusinessRuleException::make('EXAM_LOCKED', 409);
        }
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
        $attempt->loadMissing(['exam.course', 'answers', 'learner']);
        $questions = $this->questions($attempt->exam);

        return [
            'id' => $attempt->id,
            'exam_id' => $attempt->exam_id,
            'title' => $attempt->exam->title,
            'attempt_no' => $attempt->attempt_no,
            'pass_threshold' => $attempt->exam->pass_threshold,
            'max_attempts' => $this->courses->access($attempt->learner, $attempt->exam->course)->maxAttempts($attempt->exam->max_attempts),
            'started_at' => $attempt->started_at?->toIso8601String(),
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'passed' => $attempt->passed,
            'score' => $attempt->score === null ? null : (float) $attempt->score,
            ...$this->questionResults($questions, $attempt->answers->keyBy('question_id'), $reveal),
        ];
    }

    /**
     * @param  Collection<int, Question>  $questions
     * @param  Collection<int, AttemptAnswer>  $answers
     * @return array<string, mixed>
     */
    private function questionResults(Collection $questions, Collection $answers, bool $reveal): array
    {
        $counts = $this->counts($questions, $answers);
        $result = $this->result($questions, $answers);

        return [
            'correct' => $reveal ? $counts['correct'] : null,
            'total' => $counts['total'],
            'earned_marks' => $reveal ? $result['earned_marks'] : null,
            'total_marks' => $result['total_marks'],
            'pending_count' => $result['pending_count'],
            'questions' => $questions->map(function (Question $question) use ($answers, $reveal): array {
                $answer = $answers->get($question->id);

                return [
                    'id' => $question->id,
                    'type' => $question->type->value,
                    'mark' => $question->mark,
                    'prompt' => $question->prompt,
                    'answered' => $answer !== null,
                    'answer' => $answer?->answer,
                    'is_correct' => $reveal ? $answer?->is_correct : null,
                    'options' => $question->options->map(fn (QuestionOption $option): array => [
                        'id' => $option->id,
                        'text' => $option->text,
                        'side' => $option->side?->value,
                        'is_correct' => $reveal ? $option->is_correct : null,
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * An unanswered question is wrong, but a voice recording waits until it is graded.
     *
     * @param  Collection<int, Question>  $questions
     * @param  Collection<int, AttemptAnswer>  $answers
     * @return array{score: float|null, earned_marks: int, total_marks: int, pending_count: int}
     */
    private function result(Collection $questions, Collection $answers): array
    {
        return ExamGrader::score($questions->map(function (Question $question) use ($answers): array {
            $correct = $answers->get($question->id)?->is_correct;

            return [
                'mark' => $question->mark,
                'correct' => $question->type === QuestionType::VoiceRecording ? $correct : (bool) $correct,
            ];
        }));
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
