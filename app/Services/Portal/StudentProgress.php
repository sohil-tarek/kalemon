<?php

namespace App\Services\Portal;

use App\Enums\ContentStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\QuestionType;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Learner;
use App\Models\LearnerElementAttempt;
use App\Models\LearnerElementProgress;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Services\Assessment\ExamGrader;
use App\Services\Assessment\SkillMastery;
use Illuminate\Support\Collection;

/**
 * Course and lesson progress for the student pages, including complete and attempts.
 */
class StudentProgress
{
    public function __construct(
        private StudentCourses $courses,
        private StudentLessons $lessons,
        private LessonContent $content,
        private SkillMastery $mastery,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function course(Learner $learner, string $courseKey): array
    {
        $course = $this->courses->course($learner, $courseKey);
        $snapshot = $this->snapshot($learner, $course);

        return [
            'current' => $snapshot['current'],
            'progress_percent' => $snapshot['progress_percent'],
            'items_done' => $snapshot['items_done'],
            'items_total' => $snapshot['items_total'],
            'lessons' => $snapshot['lessons'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function complete(Learner $learner, string $lessonKey, string $elementKey): array
    {
        $element = $this->lessons->elementInLesson($learner, $lessonKey, $elementKey);
        $lesson = $element->lesson;
        $course = $this->lessons->courseForLesson($lesson);

        LearnerElementProgress::query()->firstOrCreate(
            [
                'learner_id' => $learner->id,
                'element_uid' => $element->uid,
            ],
            [
                'course_id' => $course->id,
                'lesson_uid' => $lesson->uid,
                'completed_at' => now(),
            ],
        );

        $this->syncEnrollment($learner, $course);

        return $this->lessonProgress($learner, $lesson, $course);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function attempt(Learner $learner, string $lessonKey, string $elementKey, array $input): array
    {
        $element = $this->lessons->elementInLesson($learner, $lessonKey, $elementKey);
        $lesson = $element->lesson;
        $course = $this->lessons->courseForLesson($lesson);
        $grade = $this->grade($element, $input);

        $attempt = LearnerElementAttempt::query()->create([
            'learner_id' => $learner->id,
            'course_id' => $course->id,
            'lesson_uid' => $lesson->uid,
            'element_uid' => $element->uid,
            'kind' => $input['kind'],
            'payload' => $input,
            ...$grade,
        ]);

        if ($attempt->exam_id !== null) {
            $this->mastery->refresh($learner, $course->id);
        }

        if ($attempt->passed) {
            $this->syncEnrollment($learner, $course);
        }

        return [
            'id' => $attempt->id,
            'exam_id' => $attempt->exam_id,
            'kind' => $attempt->kind,
            'element_uid' => $attempt->element_uid,
            'lesson_uid' => $attempt->lesson_uid,
            'score' => $attempt->score === null ? null : (float) $attempt->score,
            'passed' => $attempt->passed,
            'payload' => $attempt->payload,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function lessonProgress(Learner $learner, Lesson $lesson, Course $course): array
    {
        $elements = $this->lessonElements($lesson);
        $done = $this->completedUids($learner, $course);
        $completed = $elements->pluck('uid')->filter(fn (string $uid): bool => $done->contains($uid))->values();
        $total = $elements->count();
        $itemsDone = $completed->count();

        return [
            'lesson_uid' => $lesson->uid,
            'items_done' => $itemsDone,
            'items_total' => $total,
            'progress_percent' => $total === 0 ? 0.0 : round($itemsDone / $total * 100, 2),
            'completed_element_uids' => $completed->all(),
            'course' => $this->course($learner, (string) $course->id),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Learner $learner, Course $course): array
    {
        $tree = $this->courses->tree($learner, $course);
        $done = $this->completedUids($learner, $course);
        $lessons = [];
        $itemsDone = 0;
        $itemsTotal = 0;
        $currentLessonUid = null;
        $lastOpenLessonUid = null;

        foreach ($tree['divisions'] as $division) {
            foreach ($division['units'] as $unit) {
                foreach ($unit['lessons'] as $lessonRow) {
                    $lesson = Lesson::query()
                        ->where('course_version_id', $course->published_version_id)
                        ->where('uid', $lessonRow['uid'])
                        ->first();
                    $elements = $lesson === null ? collect() : $this->lessonElements($lesson);
                    $lessonDone = $elements->filter(fn (LessonElement $element): bool => $done->contains($element->uid))->count();
                    $lessonTotal = $elements->count();
                    $itemsDone += $lessonDone;
                    $itemsTotal += $lessonTotal;
                    $lessons[] = [
                        'uid' => $lessonRow['uid'],
                        'items_done' => $lessonDone,
                        'items_total' => $lessonTotal,
                        'completed' => $lessonTotal > 0 && $lessonDone === $lessonTotal,
                        'locked' => $lessonRow['locked'],
                    ];

                    if ($lessonRow['locked'] === false) {
                        $lastOpenLessonUid = $lessonRow['uid'];
                        if ($currentLessonUid === null && ($lessonTotal === 0 || $lessonDone < $lessonTotal)) {
                            $currentLessonUid = $lessonRow['uid'];
                        }
                    }
                }
            }
        }

        $percent = $itemsTotal === 0
            ? (float) (Enrollment::query()
                ->where('learner_id', $learner->id)
                ->where('course_id', $course->id)
                ->where('status', EnrollmentStatus::Active)
                ->value('progress_percent') ?? 0)
            : round($itemsDone / $itemsTotal * 100, 2);

        return [
            'current' => [
                'division_uid' => $tree['current']['division_uid'],
                'unit_uid' => $tree['current']['unit_uid'],
                'lesson_uid' => $tree['current']['lesson_uid'] ?? $currentLessonUid ?? $lastOpenLessonUid,
            ],
            'progress_percent' => $percent,
            'items_done' => $itemsDone,
            'items_total' => $itemsTotal,
            'lessons' => $lessons,
        ];
    }

    /**
     * Saves the student's progress and, when they move by finishing content, the place they reached.
     * In class mode the teacher's tasks open content, so the saved place stays as it is.
     */
    public function syncEnrollment(Learner $learner, Course $course): void
    {
        $snapshot = $this->snapshot($learner, $course);
        $place = $this->courses->access($learner, $course)->sequential
            ? [
                'current_division_uid' => $snapshot['current']['division_uid'],
                'current_unit_uid' => $snapshot['current']['unit_uid'],
            ]
            : [];

        Enrollment::query()->updateOrCreate(
            [
                'learner_id' => $learner->id,
                'course_id' => $course->id,
            ],
            [
                'status' => EnrollmentStatus::Active,
                ...$place,
                'progress_percent' => $snapshot['progress_percent'],
            ],
        );
    }

    /**
     * @return Collection<int, LessonElement>
     */
    private function lessonElements(Lesson $lesson): Collection
    {
        return LessonElement::query()
            ->where('lesson_id', $lesson->id)
            ->where('status', '!=', ContentStatus::Archived)
            ->orderBy('sort_order')
            ->get();
    }

    /**
     * @return Collection<int, string>
     */
    private function completedUids(Learner $learner, Course $course): Collection
    {
        return LearnerElementProgress::query()
            ->where('learner_id', $learner->id)
            ->where('course_id', $course->id)
            ->pluck('element_uid');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{exam_id?: int, results?: array<int, bool|null>, score: float|null, passed: bool|null}
     */
    private function grade(LessonElement $element, array $input): array
    {
        if (($input['kind'] ?? null) !== 'quiz') {
            return ['score' => null, 'passed' => null];
        }

        $exam = $this->content->element($element)['exam'] ?? null;
        if (! is_array($exam) || ($exam['questions'] ?? []) === []) {
            return ['score' => null, 'passed' => null];
        }

        $answers = collect($input['answers'] ?? [])->keyBy('question_id');
        $results = [];

        foreach ($exam['questions'] as $question) {
            $results[$question['id']] = ExamGrader::isCorrect(QuestionType::from($question['type']), $question['options'], $answers->get($question['id']) ?? []);
        }

        $score = ExamGrader::score(array_map(fn (array $question): array => [
            'mark' => $question['mark'],
            'correct' => $results[$question['id']],
        ], $exam['questions']))['score'];

        return [
            'exam_id' => $exam['id'],
            'results' => $results,
            'score' => $score,
            'passed' => $score === null ? null : $score >= (float) ($exam['pass_threshold'] ?? 0),
        ];
    }
}
