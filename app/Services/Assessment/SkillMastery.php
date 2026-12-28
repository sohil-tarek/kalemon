<?php

namespace App\Services\Assessment;

use App\Enums\ContentStatus;
use App\Enums\QuestionType;
use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Learner;
use App\Models\LearnerElementAttempt;
use App\Models\Lesson;
use App\Models\OutcomeMastery;
use App\Models\Question;
use App\Models\TeacherSubmission;
use App\Models\UnitOutcome;
use Illuminate\Support\Collection;

/**
 * How well a learner masters each unit outcome (0–100), and the skills (axes) made of them.
 *
 * - Exams that count toward mastery: marks earned ÷ total marks of the outcome's questions, from the
 *   learner's best attempt at each exam (exam attempts and lesson quizzes together).
 * - A teacher's «mastered» grade on an item that counts: a full result (100) for the outcome of the
 *   item's skill in the lesson's unit; with exam results too, the level is the average of the two.
 *
 * A skill's level is the average of its outcomes that have a level.
 */
class SkillMastery
{
    /** Axis code => skill. */
    public const SKILLS = [
        'L' => 'listening',
        'P' => 'pronunciation',
        'R' => 'reading',
        'W' => 'writing',
        'I' => 'interaction',
        'T' => 'appreciation',
    ];

    public const MAX_STARS = 5;

    /** The four skills the student sees: key => [skill, label]. */
    private const STUDENT_SKILLS = [
        'listening' => ['listening', 'أسمعُ'],
        'speaking' => ['pronunciation', 'أتكلّمُ'],
        'reading' => ['reading', 'أقرأُ'],
        'writing' => ['writing', 'أكتبُ'],
    ];

    /**
     * Works out the learner's levels in this course again from all their results.
     */
    public function refresh(Learner $learner, int $courseId): void
    {
        $examLevels = $this->examLevels($learner, $courseId);
        $graded = $this->gradedOutcomeUids($learner, $courseId);
        $uids = $examLevels->keys()->concat($graded)->unique()->values();

        foreach ($uids as $uid) {
            $level = $examLevels->get($uid);

            if ($graded->contains($uid)) {
                $level = $level === null ? 100.0 : ($level + 100) / 2;
            }

            OutcomeMastery::query()->updateOrCreate(
                ['learner_id' => $learner->id, 'unit_outcome_uid' => $uid],
                ['mastery_level' => round($level, 2)],
            );
        }

        OutcomeMastery::query()
            ->where('learner_id', $learner->id)
            ->whereNotIn('unit_outcome_uid', $uids)
            ->whereIn('unit_outcome_uid', UnitOutcome::query()
                ->select('uid')
                ->whereHas('courseVersion', fn ($query) => $query->where('course_id', $courseId)))
            ->delete();
    }

    /**
     * The student's four skills in a course: one star for every 20%.
     *
     * @return list<array{key: string, label: string, stars: int, percent: int}>
     */
    public function studentSkills(Learner $learner, ?Course $course): array
    {
        $outcomes = $this->outcomesBySkill($course);
        $levels = OutcomeMastery::query()
            ->where('learner_id', $learner->id)
            ->whereIn('unit_outcome_uid', array_merge(...array_values($outcomes)))
            ->pluck('mastery_level', 'unit_outcome_uid');
        $skills = [];

        foreach (self::STUDENT_SKILLS as $key => [$skill, $label]) {
            $percent = (float) $levels->only($outcomes[$skill] ?? [])->avg();
            $skills[] = [
                'key' => $key,
                'label' => $label,
                'stars' => (int) floor($percent / (100 / self::MAX_STARS)),
                'percent' => (int) round($percent),
            ];
        }

        return $skills;
    }

    /**
     * The unit outcome uids of the published version, by skill.
     *
     * @return array<string, list<string>>
     */
    public function outcomesBySkill(?Course $course): array
    {
        if ($course?->published_version_id === null) {
            return [];
        }

        $map = [];
        $outcomes = UnitOutcome::query()
            ->where('course_version_id', $course->published_version_id)
            ->where('status', '!=', ContentStatus::Archived)
            ->with('axis:id,code')
            ->get();

        foreach ($outcomes as $outcome) {
            $skill = self::SKILLS[$outcome->axis?->code] ?? null;

            if ($skill !== null) {
                $map[$skill][] = $outcome->uid;
            }
        }

        return $map;
    }

    /**
     * @return Collection<string, float> unit outcome uid => percent
     */
    private function examLevels(Learner $learner, int $courseId): Collection
    {
        $counts = fn ($query) => $query->where('course_id', $courseId)->where('counts_toward_mastery', true);
        $examAttempts = ExamAttempt::query()
            ->where('learner_id', $learner->id)
            ->whereNotNull('submitted_at')
            ->whereHas('exam', $counts)
            ->with(['exam', 'answers'])
            ->get();
        $lessonAttempts = LearnerElementAttempt::query()
            ->where('learner_id', $learner->id)
            ->where('kind', 'quiz')
            ->whereHas('exam', $counts)
            ->with('exam')
            ->get();
        $marks = [];

        foreach ($examAttempts->toBase()->concat($lessonAttempts)->groupBy('exam_id') as $attempts) {
            $best = $attempts->sortByDesc(fn (ExamAttempt|LearnerElementAttempt $attempt): float => (float) ($attempt->score ?? -1))->first();

            foreach ($this->results($best) as [$question, $correct]) {
                if ($correct === null) {
                    continue;
                }

                $uid = $question->unit_outcome_uid;
                $marks[$uid]['total'] = ($marks[$uid]['total'] ?? 0) + $question->mark;
                $marks[$uid]['earned'] = ($marks[$uid]['earned'] ?? 0) + ($correct ? $question->mark : 0);
            }
        }

        return collect($marks)->filter(fn (array $sum): bool => $sum['total'] > 0)->map(fn (array $sum): float => $sum['earned'] / $sum['total'] * 100);
    }

    /**
     * Each question of the attempt with its result: null = waits for grading.
     *
     * @return list<array{0: Question, 1: bool|null}>
     */
    private function results(ExamAttempt|LearnerElementAttempt $attempt): array
    {
        /** @var Exam $exam */
        $exam = $attempt->exam;
        $questions = $exam->attemptQuestions();

        if ($attempt instanceof ExamAttempt) {
            $answers = $attempt->answers->keyBy('question_id');

            return $questions->map(function (Question $question) use ($answers): array {
                $correct = $answers->get($question->id)?->is_correct;

                return [$question, $question->type === QuestionType::VoiceRecording ? $correct : (bool) $correct];
            })->all();
        }

        if ($attempt->results !== null) {
            return $questions
                ->filter(fn (Question $question): bool => array_key_exists($question->id, $attempt->results))
                ->map(fn (Question $question): array => [$question, $attempt->results[$question->id]])
                ->values()
                ->all();
        }

        // Saved before results were stored: graded from the answers.
        $sent = collect($attempt->payload['answers'] ?? [])->keyBy('question_id');

        return $questions
            ->map(fn (Question $question): array => [$question, ExamGrader::isCorrect($question->type, $question->options->toArray(), $sent->get($question->id) ?? [])])
            ->all();
    }

    /**
     * Unit outcomes a teacher's grade marked as mastered.
     *
     * @return Collection<int, string>
     */
    private function gradedOutcomeUids(Learner $learner, int $courseId): Collection
    {
        return TeacherSubmission::query()
            ->where('learner_id', $learner->id)
            ->where('status', 'graded')
            ->whereHas('item', fn ($query) => $query->where('course_id', $courseId)->whereNotNull('lesson_id'))
            ->with('item')
            ->get()
            ->filter(fn (TeacherSubmission $submission): bool => (bool) ($submission->grade['counts_toward_mastery'] ?? false))
            ->map(function (TeacherSubmission $submission): ?string {
                $skill = $submission->item->skill ?? ($submission->type === 'audio' ? 'pronunciation' : 'writing');

                return UnitOutcome::query()
                    ->where('unit_id', Lesson::query()->whereKey($submission->item->lesson_id)->value('unit_id'))
                    ->where('status', '!=', ContentStatus::Archived)
                    ->whereHas('axis', fn ($query) => $query->where('code', array_search($skill, self::SKILLS, true)))
                    ->value('uid');
            })
            ->filter()
            ->unique()
            ->values();
    }
}
