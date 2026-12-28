<?php

namespace App\Services\Portal;

use App\Models\Course;
use App\Models\Learner;
use App\Models\LearnerElementProgress;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\TeacherMessage;
use App\Models\TeacherPost;
use App\Models\TeacherTask;
use Illuminate\Support\Carbon;

/**
 * Home, resume, active course and the week calendar.
 */
class StudentDashboard
{
    public function __construct(
        private StudentCourses $courses,
        private StudentProgress $progress,
        private StudentTasks $tasks,
        private StudentGroup $groups,
        private StudentSessions $sessions,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function dashboard(Learner $learner): array
    {
        $resume = $this->resume($learner);
        $group = $this->safeGroup($learner);
        $todayTasks = $this->tasks->tasks($learner)
            ->filter(fn (TeacherTask $task): bool => $this->tasks->payload($learner, $task)['bucket'] === 'today')
            ->map(fn (TeacherTask $task): array => $this->tasks->payload($learner, $task))
            ->values()
            ->all();
        $next = $group === null ? null : $this->groups->dashboard($learner, $group)['next_session'];
        $lastMessage = $this->lastMessage($learner);
        $announcement = $group === null ? null : TeacherPost::query()
            ->where('learner_group_id', $group->id)
            ->latest()
            ->first();
        $attendance = $group === null ? ['attended' => 0, 'total' => 0] : $this->groups->dashboard($learner, $group)['attendance'];

        return [
            'greeting' => 'أهلاً يا '.$this->firstName($learner->name).'!',
            'part_of_day' => $this->partOfDay(),
            'student_name' => $learner->name,
            'stars' => (int) $learner->stars,
            'resume' => $resume,
            'kpis' => [
                'tasks_today' => count($todayTasks),
                'next_session' => $next['start_at'] ?? null,
                'attendance' => [
                    'attended' => $attendance['attended'] ?? 0,
                    'total' => $attendance['total'] ?? 0,
                ],
                'stars' => (int) $learner->stars,
            ],
            'next_session' => $next,
            'last_message' => $lastMessage,
            'announcement' => $announcement === null ? null : [
                'id' => $announcement->id,
                'body' => $announcement->body,
                'created_at' => $announcement->created_at?->toIso8601String(),
            ],
            'skills' => [
                ['key' => 'listening', 'label' => 'أسمعُ', 'stars' => 0],
                ['key' => 'speaking', 'label' => 'أتكلّمُ', 'stars' => 0],
                ['key' => 'reading', 'label' => 'أقرأُ', 'stars' => 0],
                ['key' => 'writing', 'label' => 'أكتبُ', 'stars' => 0],
            ],
            'today_tasks' => $todayTasks,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function resume(Learner $learner): array
    {
        $course = $this->activeCourse($learner);
        if ($course === null) {
            return [
                'course_id' => null,
                'division_uid' => null,
                'unit_uid' => null,
                'lesson_uid' => null,
                'element_uid' => null,
                'percent' => 0,
                'remaining_items' => 0,
            ];
        }

        $snapshot = $this->progress->course($learner, (string) $course->id);
        $lessonUid = $snapshot['current']['lesson_uid'] ?? null;
        $elementUid = null;
        $done = 0;
        $total = 0;

        if (is_string($lessonUid)) {
            $lesson = Lesson::query()
                ->where('course_version_id', $course->published_version_id)
                ->where('uid', $lessonUid)
                ->first();
            if ($lesson !== null) {
                $elements = LessonElement::query()
                    ->where('lesson_id', $lesson->id)
                    ->orderBy('sort_order')
                    ->get();
                $completed = LearnerElementProgress::query()
                    ->where('learner_id', $learner->id)
                    ->whereIn('element_uid', $elements->pluck('uid'))
                    ->pluck('element_uid');
                $total = $elements->count();
                $done = $completed->count();
                $access = $this->courses->access($learner, $course);
                $openElements = $elements->each->setRelation('lesson', $lesson)->filter($access->elementOpen(...));
                $elementUid = $openElements->first(fn (LessonElement $element): bool => ! $completed->contains($element->uid))?->uid
                    ?? $openElements->first()?->uid;
            }
        }

        return [
            'course_id' => $course->id,
            'course_code' => $course->code,
            'division_uid' => $snapshot['current']['division_uid'] ?? null,
            'unit_uid' => $snapshot['current']['unit_uid'] ?? null,
            'lesson_uid' => $lessonUid,
            'element_uid' => $elementUid,
            'percent' => $total === 0 ? 0 : (int) round($done / $total * 100),
            'remaining_items' => max(0, $total - $done),
            'items_done' => $done,
            'items_total' => $total,
        ];
    }

    public function setActiveCourse(Learner $learner, int $courseId): Course
    {
        $course = $this->courses->course($learner, (string) $courseId);
        $learner->update(['active_course_id' => $course->id]);

        return $course;
    }

    public function activeCourse(Learner $learner): ?Course
    {
        if ($learner->active_course_id !== null) {
            $course = $this->courses->courses($learner)->firstWhere('id', $learner->active_course_id);
            if ($course !== null) {
                return $course;
            }
        }

        return $this->courses->courses($learner)->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function week(Learner $learner, ?string $from, ?string $to): array
    {
        $start = $from !== null ? Carbon::parse($from)->startOfDay() : now()->startOfWeek(Carbon::SUNDAY);
        $end = $to !== null ? Carbon::parse($to)->endOfDay() : $start->copy()->addDays(6)->endOfDay();

        $tasks = $this->tasks->tasks($learner)
            ->filter(fn (TeacherTask $task): bool => $task->start_at->between($start, $end))
            ->map(fn (TeacherTask $task): array => $this->tasks->payload($learner, $task) + ['id' => $task->id])
            ->values()
            ->all();

        $sessions = $this->sessions->sessions($learner, $start->toDateString(), $end->toDateString());

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'tasks' => $tasks,
            'sessions' => $sessions,
        ];
    }

    private function safeGroup(Learner $learner): mixed
    {
        try {
            return $this->groups->group($learner);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lastMessage(Learner $learner): ?array
    {
        $message = TeacherMessage::query()
            ->whereHas('thread', fn ($query) => $query->where('learner_id', $learner->id)->where('participant_role', 'student'))
            ->latest('id')
            ->first();

        if ($message === null) {
            return null;
        }

        return [
            'id' => $message->id,
            'thread_id' => $message->teacher_thread_id,
            'body' => $message->body,
            'sent_at' => $message->created_at?->toIso8601String(),
        ];
    }

    private function firstName(string $name): string
    {
        return explode(' ', trim($name))[0] ?: $name;
    }

    private function partOfDay(): string
    {
        $hour = (int) now()->format('G');

        return match (true) {
            $hour < 12 => 'صباح النور',
            $hour < 17 => 'نهارك سعيد',
            default => 'مساء النور',
        };
    }
}
