<?php

namespace App\Services\Portal;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Enums\FieldDataKind;
use App\Enums\TeachingMode;
use App\Models\ContentTypeField;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Learner;
use App\Models\LearnerElementAttempt;
use App\Models\LearnerElementProgress;
use App\Models\LearnerGroup;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\TeacherTask;
use App\Models\Unit;
use Illuminate\Support\Collection;

/**
 * What a student may open in a course, by the learning mode of their group:
 *
 * - class (داخل الفصل): only what a teacher's task opens, from start_at until due_at (when it has
 *   one). An element opens with its lesson, unit and division; its sibling elements stay locked.
 * - self / hybrid, or no group: one lesson after the other. A lesson is finished when all its
 *   elements are completed and its exam is passed; a unit when its lessons are finished and its exam
 *   is passed; a division when its units are finished and its exam is passed. An exam that is not
 *   published does not hold the student back. Everything before the unit the student was placed in is open.
 */
class StudentAccess
{
    /**
     * @param  Collection<int, Division>  $divisions  the visible divisions with units.lessons, in order
     */
    public function resolve(Learner $learner, Course $course, Collection $divisions, ?Enrollment $enrollment): ContentAccess
    {
        $exams = Exam::query()
            ->where('course_id', $course->id)
            ->where('status', ContentStatus::Published)
            ->orderBy('id')
            ->get();
        $elements = $this->elements($divisions);
        $groups = $learner->groups()->open()->where('learner_groups.course_id', $course->id)->get();
        $isClass = $groups->isNotEmpty() && $groups->every(fn (LearnerGroup $group): bool => $group->teaching_mode === TeachingMode::InClass);

        return $isClass
            ? $this->byTasks($learner, $divisions, $elements, $exams, $groups)
            : $this->bySequence($learner, $divisions, $elements, $exams, $groups, $enrollment);
    }

    /**
     * In class mode a task closes its content at due_at for everyone, opened before or not.
     */
    public static function taskIsClosed(TeacherTask $task): bool
    {
        return $task->group?->teaching_mode === TeachingMode::InClass && $task->due_at !== null && $task->due_at->lte(now());
    }

    /**
     * @param  Collection<int, Division>  $divisions
     * @param  Collection<int, LessonElement>  $elements
     * @param  Collection<int, Exam>  $exams
     * @param  Collection<int, LearnerGroup>  $groups
     */
    private function byTasks(Learner $learner, Collection $divisions, Collection $elements, Collection $exams, Collection $groups): ContentAccess
    {
        $tasks = $this->startedTasks($learner, $groups)->reject(self::taskIsClosed(...));
        $openElements = [];
        $openExams = [];

        // Latest task first: its unit is the current one.
        $places = $tasks->map(function (TeacherTask $task) use ($elements, $exams, &$openElements, &$openExams): ?array {
            if ($task->item_kind !== 'exam') {
                $element = $elements->firstWhere('uid', $task->item_id);

                if ($element === null) {
                    return null;
                }

                $openElements[$element->uid] = true;

                if ($element->exam_id !== null) {
                    $openExams[$element->exam_id] = true;
                }

                return ['lesson_id' => $element->lesson_id];
            }

            $exam = $exams->firstWhere('id', $this->examId($task));

            if ($exam === null) {
                return null;
            }

            $openExams[$exam->id] = true;

            foreach ($elements->where('exam_id', $exam->id) as $element) {
                $openElements[$element->uid] = true;
            }

            return ['lesson_uid' => $exam->lesson_uid, 'unit_uid' => $exam->unit_uid, 'division_uid' => $exam->division_uid];
        })->filter()->values();

        $openLessonIds = $elements->whereIn('uid', array_keys($openElements))->pluck('lesson_id')->flip();
        $openDivisions = $openUnits = $openLessons = [];
        $unitOfLesson = $divisionOfUnit = [];

        foreach ($divisions as $division) {
            foreach ($division->units as $unit) {
                $divisionOfUnit[$unit->uid] = $division->uid;

                foreach ($unit->lessons as $lesson) {
                    $unitOfLesson['id:'.$lesson->id] = $unitOfLesson['uid:'.$lesson->uid] = $unit->uid;

                    if ($openLessonIds->has($lesson->id) || $places->contains('lesson_uid', $lesson->uid)) {
                        $openLessons[$lesson->uid] = $openUnits[$unit->uid] = $openDivisions[$division->uid] = true;
                    }
                }

                if ($places->contains('unit_uid', $unit->uid)) {
                    $openUnits[$unit->uid] = $openDivisions[$division->uid] = true;
                }
            }

            if ($places->contains('division_uid', $division->uid)) {
                $openDivisions[$division->uid] = true;
            }
        }

        $latest = $places->first();
        $currentUnitUid = $latest === null ? null : (
            $unitOfLesson['id:'.($latest['lesson_id'] ?? '')] ?? $unitOfLesson['uid:'.($latest['lesson_uid'] ?? '')] ?? $latest['unit_uid'] ?? null
        );

        return new ContentAccess(
            sequential: false,
            divisions: $openDivisions,
            units: $openUnits,
            lessons: $openLessons,
            elements: $openElements,
            exams: $openExams,
            publishedExams: $exams,
            currentDivisionUid: $divisionOfUnit[$currentUnitUid] ?? $latest['division_uid'] ?? null,
            currentUnitUid: $currentUnitUid,
            currentLessonUid: null,
        );
    }

    /**
     * @param  Collection<int, Division>  $divisions
     * @param  Collection<int, LessonElement>  $elements
     * @param  Collection<int, Exam>  $exams
     * @param  Collection<int, LearnerGroup>  $groups
     */
    private function bySequence(Learner $learner, Collection $divisions, Collection $elements, Collection $exams, Collection $groups, ?Enrollment $enrollment): ContentAccess
    {
        $completed = LearnerElementProgress::query()->where('learner_id', $learner->id)->pluck('element_uid')->flip();
        $passed = $this->passedExamIds($learner);
        $elementsByLesson = $elements->groupBy('lesson_id');
        $isPassed = fn (Collection $required): bool => $required->isEmpty() || $required->contains(fn (int $id): bool => $passed->has($id));
        $placedUnitUid = $this->placedUnitUid($divisions, $enrollment);

        $openDivisions = $openUnits = $openLessons = $openExams = [];
        $reached = $placedUnitUid === null;
        $open = true;
        $current = [null, null, null];

        foreach ($divisions as $division) {
            if ($open) {
                $openDivisions[$division->uid] = true;
                $current = [$division->uid, $current[1], $current[2]];
            }

            foreach ($division->units as $unit) {
                $reached = $reached || $unit->uid === $placedUnitUid;

                if ($open) {
                    $openUnits[$unit->uid] = true;
                    $current = [$division->uid, $unit->uid, null];
                }

                foreach ($unit->lessons as $lesson) {
                    if (! $open) {
                        break;
                    }

                    $lessonElements = $elementsByLesson->get($lesson->id, collect());
                    $lessonExams = $this->lessonExamIds($lesson, $lessonElements, $exams);
                    $openLessons[$lesson->uid] = true;
                    $openExams += $lessonExams->flip()->map(fn (): bool => true)->all();
                    $current[2] = $lesson->uid;

                    $open = ! $reached || ($isPassed($lessonExams) && $lessonElements->every(
                        fn (LessonElement $element): bool => $completed->has($element->uid) || ($element->exam_id !== null && $passed->has($element->exam_id)),
                    ));
                }

                if ($open) {
                    $unitExams = $exams->where('scope', ExamScope::Unit)->where('unit_uid', $unit->uid)->pluck('id');
                    $openExams += $unitExams->flip()->map(fn (): bool => true)->all();
                    $open = ! $reached || $isPassed($unitExams);
                }
            }

            if ($open) {
                $divisionExams = $exams->where('scope', ExamScope::Division)->where('division_uid', $division->uid)->pluck('id');
                $openExams += $divisionExams->flip()->map(fn (): bool => true)->all();
                $open = ! $reached || $isPassed($divisionExams);
            }
        }

        // An exam a teacher assigned can be taken before the student gets there.
        foreach ($this->startedTasks($learner, $groups) as $task) {
            $examId = $task->item_kind === 'exam' ? $this->examId($task) : $elements->firstWhere('uid', $task->item_id)?->exam_id;

            if ($examId !== null && $exams->contains('id', $examId)) {
                $openExams[$examId] = true;
            }
        }

        return new ContentAccess(
            sequential: true,
            divisions: $openDivisions,
            units: $openUnits,
            lessons: $openLessons,
            elements: [],
            exams: $openExams,
            publishedExams: $exams,
            currentDivisionUid: $current[0],
            currentUnitUid: $current[1],
            currentLessonUid: $current[2],
        );
    }

    /**
     * The unit the student was placed in or has reached. When it is no longer visible: the first unit
     * of its division, or else the start of the course (null).
     *
     * @param  Collection<int, Division>  $divisions
     */
    private function placedUnitUid(Collection $divisions, ?Enrollment $enrollment): ?string
    {
        $units = $divisions->flatMap(fn (Division $division): Collection => $division->units);

        if ($enrollment?->current_unit_uid !== null && $units->contains('uid', $enrollment->current_unit_uid)) {
            return $enrollment->current_unit_uid;
        }

        return $divisions->firstWhere('uid', $enrollment?->current_division_uid)?->units->first()?->uid;
    }

    /**
     * The elements of these lessons; exam_id is filled from the exam field when only that is set.
     *
     * @param  Collection<int, Division>  $divisions
     * @return Collection<int, LessonElement>
     */
    private function elements(Collection $divisions): Collection
    {
        $lessonIds = $divisions
            ->flatMap(fn (Division $division): Collection => $division->units)
            ->flatMap(fn (Unit $unit): Collection => $unit->lessons)
            ->pluck('id');
        $elements = LessonElement::query()
            ->whereIn('lesson_id', $lessonIds)
            ->where('status', '!=', ContentStatus::Archived)
            ->get(['id', 'uid', 'lesson_id', 'exam_id', 'content_type_id'])
            ->toBase();
        $examFields = ContentTypeField::query()->where('data_kind', FieldDataKind::Exam)->get(['content_type_id', 'field_key'])->groupBy('content_type_id');
        $unlinked = $elements->filter(fn (LessonElement $element): bool => $element->exam_id === null && $examFields->has($element->content_type_id));

        if ($unlinked->isNotEmpty()) {
            $withData = LessonElement::query()->whereIn('id', $unlinked->pluck('id'))->get(['id', 'data'])->keyBy('id');

            foreach ($unlinked as $element) {
                foreach ($examFields->get($element->content_type_id) as $field) {
                    $value = $withData->get($element->id)?->data[$field->field_key] ?? null;

                    if (is_numeric($value)) {
                        $element->exam_id = (int) $value;

                        break;
                    }
                }
            }
        }

        return $elements;
    }

    /**
     * The published exams of a lesson: made for it, or placed in it as an element. Passing one is enough.
     *
     * @param  Collection<int, LessonElement>  $lessonElements
     * @param  Collection<int, Exam>  $exams
     * @return Collection<int, int>
     */
    private function lessonExamIds(Lesson $lesson, Collection $lessonElements, Collection $exams): Collection
    {
        $linked = $lessonElements->pluck('exam_id')->filter();

        return $exams
            ->filter(fn (Exam $exam): bool => ($exam->scope === ExamScope::Lesson && $exam->lesson_uid === $lesson->uid) || $linked->contains($exam->id))
            ->pluck('id')
            ->values();
    }

    /**
     * Exams the student passed. An exam that is handed in but has nothing graded yet (voice
     * recordings only: passed = null) does not hold them back.
     *
     * @return Collection<int, int> exam id => position
     */
    private function passedExamIds(Learner $learner): Collection
    {
        $attempts = ExamAttempt::query()
            ->where('learner_id', $learner->id)
            ->whereNotNull('submitted_at')
            ->where(fn ($query) => $query->where('passed', true)->orWhereNull('passed'))
            ->pluck('exam_id');
        $lessonAttempts = LearnerElementAttempt::query()
            ->where('learner_id', $learner->id)
            ->where('kind', 'quiz')
            ->whereNotNull('exam_id')
            ->where(fn ($query) => $query->where('passed', true)->orWhereNull('passed'))
            ->pluck('exam_id');

        return $attempts->concat($lessonAttempts)->unique()->values()->flip();
    }

    /**
     * The student's tasks in these groups whose start has come, latest first.
     *
     * @param  Collection<int, LearnerGroup>  $groups
     * @return Collection<int, TeacherTask>
     */
    private function startedTasks(Learner $learner, Collection $groups): Collection
    {
        if ($groups->isEmpty()) {
            return collect();
        }

        return TeacherTask::query()
            ->whereIn('learner_group_id', $groups->pluck('id'))
            ->where('start_at', '<=', now())
            ->where(fn ($query) => $query
                ->where('audience', '!=', 'selected')
                ->orWhereHas('students', fn ($students) => $students->whereKey($learner->id)))
            ->with('group')
            ->orderByDesc('start_at')
            ->orderByDesc('id')
            ->get()
            ->toBase();
    }

    private function examId(TeacherTask $task): int
    {
        return (int) str_replace('exam:', '', $task->item_id);
    }
}
