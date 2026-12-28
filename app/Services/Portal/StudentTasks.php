<?php

namespace App\Services\Portal;

use App\Exceptions\BusinessRuleException;
use App\Models\Exam;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\TeacherSession;
use App\Models\TeacherSubmission;
use App\Models\TeacherTask;
use App\Models\TeacherTaskProgress;
use Illuminate\Support\Collection;

/**
 * Tasks the logged-in student was assigned, with list buckets, details, and completion.
 */
class StudentTasks
{
    public function __construct(
        private StudentGroup $groups,
        private StudentLessons $lessons,
        private StudentCourses $courses,
    ) {}

    /**
     * @return Collection<int, TeacherTask>
     */
    public function tasks(Learner $learner, ?string $courseKey = null): Collection
    {
        $groupIds = $this->groupIds($learner, $courseKey);

        return TeacherTask::query()
            ->whereIn('learner_group_id', $groupIds)
            ->with(['group.course', 'students'])
            ->orderBy('start_at')
            ->get()
            ->filter(fn (TeacherTask $task): bool => $this->assignedTo($task, $learner))
            ->values();
    }

    public function task(Learner $learner, string $taskId): TeacherTask
    {
        $task = $this->tasks($learner)->first(fn (TeacherTask $task): bool => (string) $task->id === $taskId);
        abort_if($task === null, 404);

        return $task;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(Learner $learner, TeacherTask $task): array
    {
        $task->loadMissing(['group.course', 'group.teachers.user']);
        $progress = $this->progress($learner, $task);
        $done = $progress !== null && in_array($progress->state, ['done', 'done_late'], true);
        $closed = StudentAccess::taskIsClosed($task);
        $open = $task->start_at->lte(now()) && ! $closed;
        $bucket = $this->bucket($task, $done);
        $item = $this->item($task);
        $submission = $this->submission($learner, $task);
        $teacher = $task->group?->leadTeacher()
            ?? InstitutionMember::query()->with('user')->find($task->created_by_member_id);

        return [
            'title' => $task->title,
            'detail' => $item['detail'],
            'kind' => $task->kind,
            'item_kind' => $task->item_kind,
            'item_id' => $task->item_id,
            'lesson_uid' => $item['lesson_uid'],
            'target' => $item['target'],
            'course' => $task->group?->course === null ? null : [
                'id' => $task->group->course->id,
                'name' => $task->group->course->name,
                'code' => $task->group->course->code,
            ],
            'group_id' => $task->learner_group_id,
            'group_name' => $task->group?->name,
            'teacher_name' => $teacher?->user?->name,
            'start_at' => $task->start_at->toIso8601String(),
            'due_at' => $task->due_at?->toIso8601String(),
            'open' => $open,
            'closed' => $closed,
            'done' => $done,
            'done_at' => $progress?->completed_at?->toIso8601String(),
            'state' => $progress?->state ?? 'not_started',
            'bucket' => $bucket,
            'has_feedback' => $submission?->status === 'graded',
            'feedback' => $submission?->status === 'graded' ? $submission->grade : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(Learner $learner, Collection $tasks, ?string $courseKey = null): array
    {
        $rows = $tasks->map(fn (TeacherTask $task): array => [
            'task' => $task,
            'payload' => $this->payload($learner, $task),
        ]);
        $counts = [
            'all' => $rows->count(),
            'today' => $rows->filter(fn (array $row): bool => $row['payload']['bucket'] === 'today')->count(),
            'late' => $rows->filter(fn (array $row): bool => $row['payload']['bucket'] === 'late')->count(),
            'upcoming' => $rows->filter(fn (array $row): bool => $row['payload']['bucket'] === 'upcoming')->count(),
            'done' => $rows->filter(fn (array $row): bool => $row['payload']['bucket'] === 'done')->count(),
        ];
        $counts['percent'] = $counts['all'] === 0 ? 0 : (int) round(($counts['done'] / $counts['all']) * 100);

        $focus = $rows->first(fn (array $row): bool => $row['payload']['bucket'] === 'today' && $row['payload']['open'] && ! $row['payload']['done'])
            ?? $rows->first(fn (array $row): bool => $row['payload']['bucket'] === 'late' && $row['payload']['open'] && ! $row['payload']['done']);

        return [
            'counts' => $counts,
            'focus' => $focus === null ? null : [
                'id' => (string) $focus['task']->id,
                'title' => $focus['payload']['title'],
                'detail' => $focus['payload']['detail'],
            ],
            'sessions' => $this->sessions($learner, $courseKey),
        ];
    }

    /**
     * Lesson and element content for ابدأ / افتح المهمة.
     *
     * @return array<string, mixed>
     */
    public function open(Learner $learner, TeacherTask $task): array
    {
        $this->ensureOpen($task);

        $payload = $this->payload($learner, $task);
        $target = $payload['target'];
        $course = $task->group?->course;
        $lesson = null;
        $element = null;

        if ($course !== null && is_string($target['lesson_uid'] ?? null)) {
            $lessonModel = $this->lessons->assignedLesson($learner, $course, $target['lesson_uid']);
            $lesson = $this->lessons->lessonPayload($lessonModel, $learner);

            if (is_string($target['element_uid'] ?? null)) {
                $elementModel = $this->lessons->assignedElement($learner, $target['element_uid']);
                $element = $this->lessons->elementPayload($elementModel, $learner);
                $element['uid'] = $elementModel->uid;
            }
        }

        return [
            'target' => $target,
            'lesson' => $lesson,
            'element' => $element,
            'course' => $course === null ? null : $this->courses->tree($learner, $course),
        ];
    }

    public function complete(Learner $learner, TeacherTask $task): TeacherTask
    {
        $this->ensureOpen($task);

        $late = $task->due_at !== null && now()->gt($task->due_at);

        TeacherTaskProgress::query()->updateOrCreate(
            [
                'teacher_task_id' => $task->id,
                'learner_id' => $learner->id,
            ],
            [
                'state' => $late ? 'done_late' : 'done',
                'opened_at' => now(),
                'completed_at' => now(),
            ],
        );

        return $task;
    }

    public function reopen(Learner $learner, TeacherTask $task): TeacherTask
    {
        TeacherTaskProgress::query()
            ->where('teacher_task_id', $task->id)
            ->where('learner_id', $learner->id)
            ->delete();

        return $task;
    }

    private function ensureOpen(TeacherTask $task): void
    {
        if ($task->start_at->gt(now())) {
            throw BusinessRuleException::make('TASK_NOT_OPEN', 409);
        }

        if (StudentAccess::taskIsClosed($task)) {
            throw BusinessRuleException::make('TASK_CLOSED', 409);
        }
    }

    /**
     * @return list<int>
     */
    private function groupIds(Learner $learner, ?string $courseKey): array
    {
        $groups = $this->groups->groups($learner);

        if ($courseKey !== null && $courseKey !== '') {
            $groups = $groups->filter(function (LearnerGroup $group) use ($courseKey): bool {
                $course = $group->course;

                return $course !== null && (
                    (string) $course->id === $courseKey
                    || strcasecmp((string) $course->code, $courseKey) === 0
                );
            });
        }

        return $groups->pluck('id')->all();
    }

    private function assignedTo(TeacherTask $task, Learner $learner): bool
    {
        if ($task->audience !== 'selected') {
            return true;
        }

        return $task->students->contains('id', $learner->id);
    }

    private function progress(Learner $learner, TeacherTask $task): ?TeacherTaskProgress
    {
        return TeacherTaskProgress::query()
            ->where('teacher_task_id', $task->id)
            ->where('learner_id', $learner->id)
            ->first();
    }

    private function bucket(TeacherTask $task, bool $done): string
    {
        if ($done) {
            return 'done';
        }

        if ($task->start_at->isToday()) {
            return 'today';
        }

        return $task->start_at->lt(now()->startOfDay()) ? 'late' : 'upcoming';
    }

    /**
     * @return array{detail: string|null, lesson_uid: string|null, target: array<string, mixed>}
     */
    private function item(TeacherTask $task): array
    {
        $course = $task->group?->course;
        $courseKey = $course?->code ?: ($course === null ? null : (string) $course->id);

        if ($task->item_kind === 'exam') {
            return [
                'detail' => $task->title,
                'lesson_uid' => $this->examLessonUid($task),
                'target' => $this->examTarget($task, $courseKey),
            ];
        }

        $versionId = $course?->published_version_id;
        $element = LessonElement::query()
            ->with(['lesson.unit.division'])
            ->where('uid', $task->item_id)
            ->when($versionId, fn ($query) => $query->where('course_version_id', $versionId))
            ->first();

        if ($element === null) {
            return [
                'detail' => $task->title,
                'lesson_uid' => null,
                'target' => $this->courseTarget($courseKey),
            ];
        }

        $lesson = $element->lesson;
        $unit = $lesson?->unit;
        $division = $unit?->division;

        return [
            'detail' => trim(($lesson?->title ?? '').' · '.$element->title, ' ·'),
            'lesson_uid' => $lesson?->uid,
            'target' => [
                'kind' => 'lesson',
                'course_key' => $courseKey,
                'division_uid' => $division?->uid,
                'division_code' => $division?->code,
                'unit_uid' => $unit?->uid,
                'lesson_uid' => $lesson?->uid,
                'lesson_code' => $lesson?->code,
                'element_uid' => $element->uid,
                'element_sort_order' => $element->sort_order,
                'exam_id' => null,
                'path' => $this->lessonPath($courseKey, $division?->uid, $unit?->uid, $lesson?->uid, $element->uid),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function examTarget(TeacherTask $task, ?string $courseKey): array
    {
        $examId = (int) str_replace('exam:', '', $task->item_id);
        $exam = Exam::query()->whereKey($examId)->first();
        $lesson = $exam?->lesson_uid === null
            ? null
            : Lesson::query()->with(['unit.division'])->where('uid', $exam->lesson_uid)->first();

        if ($lesson === null) {
            return [
                ...$this->courseTarget($courseKey),
                'kind' => 'exam',
                'exam_id' => $exam?->id,
            ];
        }

        return [
            'kind' => 'exam',
            'course_key' => $courseKey,
            'division_uid' => $lesson->unit?->division?->uid ?? $exam?->division_uid,
            'division_code' => $lesson->unit?->division?->code,
            'unit_uid' => $lesson->unit?->uid ?? $exam?->unit_uid,
            'lesson_uid' => $lesson->uid,
            'lesson_code' => $lesson->code,
            'element_uid' => null,
            'element_sort_order' => null,
            'exam_id' => $exam?->id,
            'path' => $this->lessonPath($courseKey, $lesson->unit?->division?->uid, $lesson->unit?->uid, $lesson->uid, null),
        ];
    }

    private function examLessonUid(TeacherTask $task): ?string
    {
        $examId = (int) str_replace('exam:', '', $task->item_id);

        return Exam::query()->whereKey($examId)->value('lesson_uid');
    }

    /**
     * @return array<string, mixed>
     */
    private function courseTarget(?string $courseKey): array
    {
        return [
            'kind' => 'course',
            'course_key' => $courseKey,
            'division_uid' => null,
            'division_code' => null,
            'unit_uid' => null,
            'lesson_uid' => null,
            'lesson_code' => null,
            'element_uid' => null,
            'element_sort_order' => null,
            'exam_id' => null,
            'path' => $courseKey === null ? '/student/courses' : '/student/courses/'.$courseKey,
        ];
    }

    private function lessonPath(?string $courseKey, ?string $divisionUid, ?string $unitUid, ?string $lessonUid, ?string $elementUid): string
    {
        if ($courseKey === null || $divisionUid === null || $unitUid === null || $lessonUid === null) {
            return $courseKey === null ? '/student/courses' : '/student/courses/'.$courseKey;
        }

        $path = '/student/courses/'.$courseKey.'/levels/'.$divisionUid.'/units/'.$unitUid.'/lessons/'.$lessonUid;

        return $elementUid === null ? $path : $path.'?item='.$elementUid;
    }

    private function submission(Learner $learner, TeacherTask $task): ?TeacherSubmission
    {
        return TeacherSubmission::query()
            ->where('teacher_task_id', $task->id)
            ->where('learner_id', $learner->id)
            ->latest('id')
            ->first();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sessions(Learner $learner, ?string $courseKey): array
    {
        return TeacherSession::query()
            ->whereIn('learner_group_id', $this->groupIds($learner, $courseKey))
            ->orderBy('start_at')
            ->get()
            ->map(fn (TeacherSession $session): array => [
                'id' => $session->id,
                'title' => $session->title,
                'start_at' => $session->start_at->toIso8601String(),
                'end_at' => $session->end_at->toIso8601String(),
                'mode' => $session->mode,
            ])
            ->all();
    }
}
