<?php

namespace App\Actions\Assessment;

use App\Enums\AuditCategory;
use App\Enums\ContentStatus;
use App\Enums\ExamSelection;
use App\Enums\MediaKind;
use App\Enums\QuestionType;
use App\Enums\VersionStatus;
use App\Models\Axis;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\Question;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Moves bank questions to the skill they really test. A question gets its skill (axis) from its
 * lesson outcome, so it moves to an outcome of the right skill in the same lesson; missing unit and
 * lesson outcomes are added. plan() only reads; apply() saves exactly what plan() returned.
 */
class RelinkQuestionSkills
{
    private const UNIT_TEXTS = [
        'L' => 'يستمع ويميّز ما يسمعه في :title.',
        'P' => 'ينطق جمل :title بوضوح.',
        'R' => 'يقرأ نصوص :title ويفهم أفكارها.',
        'W' => 'يكتب جملًا من :title.',
    ];

    private const LESSON_TEXTS = [
        'L' => 'يميّز ما يسمعه في «:title».',
        'P' => 'يقول جملة من «:title» بوضوح.',
        'R' => 'يقرأ «:title» ويفهم أفكاره.',
        'W' => 'يرتّب كلمات جملة من «:title» ويكتبها.',
    ];

    /**
     * @return array{unit_outcomes: array<string, array{unit: Unit, axis: Axis, code: string, text: string}>, lesson_outcomes: array<string, array{lesson: Lesson, axis: Axis, text: string}>, moves: list<array{question: Question, from: string, to: string, lesson: Lesson, outcome: LessonOutcome|null}>, kept: int, replace: Collection<int, Question>}
     */
    public function plan(Course $course): array
    {
        if ($course->exams()->where('selection_method', ExamSelection::AutoByOutcomes)->exists()) {
            throw new RuntimeException("Course {$course->id} has automatic exams: moving questions would change what they draw.");
        }

        $axes = Axis::query()->where('course_id', $course->id)->get()->keyBy('code');
        $lessons = Lesson::query()
            ->where('course_version_id', $course->published_version_id)
            ->with(['unit.outcomes', 'outcomes.unitOutcome.axis'])
            ->get();
        $lessonByOutcome = $lessons->flatMap(fn (Lesson $lesson): Collection => $lesson->outcomes->map(
            fn (LessonOutcome $outcome): array => ['uid' => $outcome->uid, 'lesson' => $lesson],
        ))->pluck('lesson', 'uid');
        $plan = ['unit_outcomes' => [], 'lesson_outcomes' => [], 'moves' => [], 'kept' => 0, 'replace' => collect()];

        $questions = Question::query()
            ->where('course_id', $course->id)
            ->where('status', '!=', ContentStatus::Archived)
            ->with(['axis', 'options.media'])
            ->orderBy('id')
            ->get();

        foreach ($questions as $question) {
            $target = $this->skillOf($question);

            if ($target === null) {
                $plan['replace']->push($question);

                continue;
            }

            /** @var Lesson|null $lesson */
            $lesson = $lessonByOutcome->get($question->lesson_outcome_uid);
            $axis = $axes->get($target);

            if ($target === $question->axis?->code || $lesson === null || $axis === null) {
                $plan['kept']++;

                continue;
            }

            $outcome = $lesson->outcomes->first(
                fn (LessonOutcome $outcome): bool => $outcome->status !== ContentStatus::Archived && $outcome->unitOutcome->axis_id === $axis->id,
            );

            if ($outcome === null) {
                $unit = $lesson->unit;
                $plan['lesson_outcomes']["{$lesson->uid}.{$target}"] ??= [
                    'lesson' => $lesson,
                    'axis' => $axis,
                    'text' => $this->text(self::LESSON_TEXTS[$target], $lesson->title),
                ];

                if (! $unit->outcomes->contains('axis_id', $axis->id)) {
                    $sibling = $unit->outcomes->first()?->code;
                    $plan['unit_outcomes']["{$unit->uid}.{$target}"] ??= [
                        'unit' => $unit,
                        'axis' => $axis,
                        'code' => ($sibling === null ? "B-{$unit->code}" : Str::beforeLast($sibling, '.')).".{$target}",
                        'text' => $this->text(self::UNIT_TEXTS[$target], $unit->title),
                    ];
                }
            }

            $plan['moves'][] = ['question' => $question, 'from' => (string) $question->axis?->code, 'to' => $target, 'lesson' => $lesson, 'outcome' => $outcome];
        }

        return $plan;
    }

    /**
     * New outcomes go into the published version and, when there is one, the open draft (same uid),
     * so the next publish keeps them.
     *
     * @param  array<string, mixed>  $plan
     */
    public function apply(Course $course, array $plan): void
    {
        DB::transaction(function () use ($course, $plan): void {
            $versions = CourseVersion::query()
                ->where('course_id', $course->id)
                ->where(fn ($query) => $query->whereKey($course->published_version_id)->orWhere('status', VersionStatus::Draft))
                ->pluck('id');

            foreach ($plan['unit_outcomes'] as $row) {
                $uid = (string) Str::ulid();

                foreach (Unit::query()->whereIn('course_version_id', $versions)->where('uid', $row['unit']->uid)->get() as $unit) {
                    UnitOutcome::query()->firstOrCreate(
                        ['unit_id' => $unit->id, 'axis_id' => $row['axis']->id],
                        ['course_version_id' => $unit->course_version_id, 'uid' => strtolower($uid), 'status' => ContentStatus::Published, 'code' => $row['code'], 'text' => $row['text']],
                    );
                }
            }

            $created = [];

            foreach ($plan['lesson_outcomes'] as $key => $row) {
                $uid = strtolower((string) Str::ulid());

                foreach (Lesson::query()->whereIn('course_version_id', $versions)->where('uid', $row['lesson']->uid)->get() as $lesson) {
                    $outcome = LessonOutcome::query()->create([
                        'course_version_id' => $lesson->course_version_id,
                        'uid' => $uid,
                        'status' => ContentStatus::Published,
                        'lesson_id' => $lesson->id,
                        'unit_outcome_id' => UnitOutcome::query()->where('unit_id', $lesson->unit_id)->where('axis_id', $row['axis']->id)->valueOrFail('id'),
                        'number' => (int) LessonOutcome::query()->where('lesson_id', $lesson->id)->max('number') + 1,
                        'text' => $row['text'],
                    ]);

                    if ($lesson->course_version_id === $course->published_version_id) {
                        $created[$key] = $outcome;
                    }
                }
            }

            foreach ($plan['moves'] as $move) {
                $question = $move['question'];
                $outcome = $move['outcome'] ?? $created["{$move['lesson']->uid}.{$move['to']}"];
                $previous = $question->lesson_outcome_uid;
                $question->update([
                    'lesson_outcome_uid' => $outcome->uid,
                    'unit_outcome_uid' => $outcome->unitOutcome->uid,
                    'axis_id' => $outcome->unitOutcome->axis_id,
                ]);

                Audit::record('question.updated', AuditCategory::Content, $question, $course->code.' › '.mb_strimwidth((string) $question->prompt, 0, 60, '…'), [
                    'fields' => ['lesson_outcome_uid', 'unit_outcome_uid', 'axis_id'],
                    'previous_lesson_outcome_uid' => $previous,
                ]);
            }
        });
    }

    /**
     * The axis code of the skill a question tests; null = it does not test the language.
     */
    private function skillOf(Question $question): ?string
    {
        $prompt = (string) $question->prompt;
        $hasAudio = $question->prompt_audio_media_id !== null
            || $question->options->contains(fn ($option): bool => $option->media?->kind === MediaKind::Audio);

        return match (true) {
            str_contains($prompt, 'ناتج درس'), str_contains($prompt, 'اسحب كل ناتج') => null,
            $question->type === QuestionType::VoiceRecording => 'P',
            $hasAudio, $question->type === QuestionType::AudioDiscrimination, str_contains($prompt, 'التسجيل') => 'L',
            str_contains($prompt, 'رتّب كلمات الجملة') => 'W',
            default => 'R',
        };
    }

    private function text(string $template, string $title): string
    {
        return str_replace(':title', trim((string) preg_replace('/\s+/u', ' ', ltrim($title, '. '))), $template);
    }
}
