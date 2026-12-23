<?php

namespace App\Services\Portal;

use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\TeacherPost;
use App\Models\TeacherSession;
use App\Models\TeacherSessionAttendance;
use App\Models\TeacherTask;
use App\Models\TeacherTaskProgress;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The logged-in student's class group: dashboard, switcher list, attendance and posts.
 */
class StudentGroup
{
    /**
     * Open groups this student belongs to, ordered by course name.
     *
     * @return Collection<int, LearnerGroup>
     */
    public function groups(Learner $learner): Collection
    {
        return $learner->groups()
            ->open()
            ->with(['course'])
            ->get()
            ->sortBy(fn (LearnerGroup $group): string => (string) $group->course?->name.' '.$group->name)
            ->values();
    }

    public function group(Learner $learner, ?string $courseKey = null): LearnerGroup
    {
        $groups = $this->groups($learner);
        $explicitCourse = $courseKey !== null && $courseKey !== '';

        if (! $explicitCourse && $learner->active_course_id !== null) {
            $courseKey = (string) $learner->active_course_id;
        }

        if ($courseKey !== null && $courseKey !== '') {
            $matched = $groups->filter(function (LearnerGroup $group) use ($courseKey): bool {
                $course = $group->course;

                return $course !== null && (
                    (string) $course->id === $courseKey
                    || strcasecmp((string) $course->code, $courseKey) === 0
                );
            })->values();

            if ($explicitCourse || $matched->isNotEmpty()) {
                $groups = $matched;
            }
        }

        $group = $groups->first();
        abort_if($group === null, 404);

        return $group;
    }

    /**
     * @return array<string, mixed>
     */
    public function card(LearnerGroup $group): array
    {
        $group->loadMissing('course');

        return [
            'name' => $group->name,
            'code' => $group->promo_code,
            'course' => $this->courseCard($group),
            'mode' => $group->teaching_mode->portalValue(),
            'student_count' => $group->learners()->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboard(Learner $learner, LearnerGroup $group): array
    {
        $group->loadMissing(['course', 'teachers.user', 'courseDivisions']);
        $teacher = $group->leadTeacher();
        $divisions = $group->divisionCards();
        $attendance = $this->attendance($learner, $group);
        $tasks = $this->tasks($learner, $group);

        return [
            'name' => $group->name,
            'code' => $group->promo_code,
            'course' => $this->courseCard($group),
            'level' => $divisions[0]['name'] ?? null,
            'divisions' => $divisions,
            'teacher' => $teacher === null ? null : [
                'id' => $teacher->id,
                'name' => $teacher->user?->name,
                'short_name' => $this->shortName($teacher->user?->name),
            ],
            'mode' => $group->teaching_mode->portalValue(),
            'mode_label' => $group->teaching_mode->label(),
            'student_count' => $group->learners()->count(),
            'rhythm' => $this->rhythm($group),
            'next_session' => $this->nextSession($group),
            'attendance' => $attendance,
            'tasks' => $tasks,
            'posts' => $this->posts($group),
        ];
    }

    /**
     * @return array{id: int, name: string, code: string|null}|null
     */
    private function courseCard(LearnerGroup $group): ?array
    {
        if ($group->course === null) {
            return null;
        }

        return [
            'id' => $group->course->id,
            'name' => $group->course->name,
            'code' => $group->course->code,
        ];
    }

    /**
     * @return array{days: list<int>, day_labels: list<string>, time: string|null}
     */
    private function rhythm(LearnerGroup $group): array
    {
        $sessions = TeacherSession::query()
            ->where('learner_group_id', $group->id)
            ->orderBy('start_at')
            ->get(['start_at']);

        $days = $sessions
            ->map(fn (TeacherSession $session): int => $session->start_at->dayOfWeek)
            ->unique()
            ->sort()
            ->values();

        $time = $sessions
            ->groupBy(fn (TeacherSession $session): string => $session->start_at->format('H:i'))
            ->sortByDesc(fn (Collection $rows): int => $rows->count())
            ->keys()
            ->first();

        $keys = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

        return [
            'days' => $days->all(),
            'day_labels' => $days->map(fn (int $day): string => __('reports.weekdays.'.$keys[$day]))->all(),
            'time' => $time,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nextSession(LearnerGroup $group): ?array
    {
        $session = TeacherSession::query()
            ->where('learner_group_id', $group->id)
            ->where('end_at', '>=', now())
            ->orderBy('start_at')
            ->first();

        if ($session === null) {
            return null;
        }

        return [
            'id' => $session->id,
            'title' => $session->title,
            'start_at' => $session->start_at->toIso8601String(),
            'end_at' => $session->end_at->toIso8601String(),
            'mode' => $session->mode,
            'room' => $session->room,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function attendance(Learner $learner, LearnerGroup $group): array
    {
        $sessions = TeacherSession::query()
            ->where('learner_group_id', $group->id)
            ->where('end_at', '<', now())
            ->orderByDesc('start_at')
            ->get();

        $records = TeacherSessionAttendance::query()
            ->where('learner_id', $learner->id)
            ->whereIn('teacher_session_id', $sessions->pluck('id'))
            ->get()
            ->keyBy('teacher_session_id');

        $counts = ['present' => 0, 'late' => 0, 'early' => 0, 'excused' => 0, 'absent' => 0];
        $rows = [];

        foreach ($sessions as $session) {
            $status = $records->get($session->id)?->status ?? 'absent';

            if (! array_key_exists($status, $counts)) {
                $counts[$status] = 0;
            }
            $counts[$status]++;

            $rows[] = [
                'id' => $session->id,
                'title' => $session->title,
                'start_at' => $session->start_at->toIso8601String(),
                'status' => $status,
            ];
        }

        $total = count($rows);
        $attended = $counts['present'] + $counts['late'] + $counts['early'] + $counts['excused'];

        return [
            'percent' => $total === 0 ? 0 : (int) round(($attended / $total) * 100),
            'attended' => $attended,
            'total' => $total,
            'counts' => $counts,
            'sessions' => $rows,
        ];
    }

    /**
     * @return array{done: int, total: int, percent: int}
     */
    private function tasks(Learner $learner, LearnerGroup $group): array
    {
        $tasks = TeacherTask::query()
            ->where('learner_group_id', $group->id)
            ->where('start_at', '<=', now())
            ->with('students')
            ->get()
            ->filter(function (TeacherTask $task) use ($learner): bool {
                if ($task->audience !== 'selected') {
                    return true;
                }

                return $task->students->contains('id', $learner->id);
            });

        $doneIds = TeacherTaskProgress::query()
            ->where('learner_id', $learner->id)
            ->whereIn('teacher_task_id', $tasks->pluck('id'))
            ->whereIn('state', ['done', 'done_late'])
            ->pluck('teacher_task_id');

        $total = $tasks->count();
        $done = $doneIds->count();

        return [
            'done' => $done,
            'total' => $total,
            'percent' => $total === 0 ? 0 : (int) round(($done / $total) * 100),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function posts(LearnerGroup $group): array
    {
        return TeacherPost::query()
            ->where('learner_group_id', $group->id)
            ->with('author.user:id,name')
            ->latest()
            ->get()
            ->map(fn (TeacherPost $post): array => [
                'id' => $post->id,
                'type' => $post->type,
                'body' => $post->body,
                'author_name' => $post->author?->user?->name,
                'created_at' => $post->created_at?->toIso8601String(),
            ])
            ->all();
    }

    private function shortName(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        return Str::of($name)->trim()->explode(' ')->first();
    }
}
