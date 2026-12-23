<?php

namespace App\Services\Portal;

use App\Models\AuditLog;
use App\Models\Badge;
use App\Models\BadgeAward;
use App\Models\Certificate;
use App\Models\ExamAttempt;
use App\Models\Learner;
use App\Models\LearnerElementProgress;
use App\Models\LessonOutcome;
use App\Models\OutcomeMastery;
use App\Models\SchoolBadge;
use App\Models\TeacherMessage;
use App\Models\TeacherSession;
use App\Models\TeacherSessionAttendance;
use App\Models\TeacherSubmission;
use App\Models\TeacherTask;
use App\Models\TeacherTaskProgress;
use Illuminate\Support\Collection;

/**
 * Progress, certificates, reports and the 7-day activity feed.
 */
class StudentAchievements
{
    public function __construct(
        private StudentCourses $courses,
        private StudentDashboard $dashboard,
        private StudentGroup $groups,
        private StudentTasks $tasks,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function progress(Learner $learner): array
    {
        $course = $this->dashboard->activeCourse($learner);
        $resume = $this->dashboard->resume($learner);
        $mastered = OutcomeMastery::query()
            ->where('learner_id', $learner->id)
            ->where('mastery_level', '>=', 80)
            ->pluck('unit_outcome_uid');
        $canDos = [];
        if ($course?->published_version_id !== null) {
            $canDos = LessonOutcome::query()
                ->where('course_version_id', $course->published_version_id)
                ->whereHas('unitOutcome', fn ($query) => $query->whereIn('uid', $mastered))
                ->get()
                ->map(fn (LessonOutcome $outcome): array => [
                    'id' => $outcome->uid,
                    'statement' => $outcome->text,
                ])
                ->all();
        }

        $awards = BadgeAward::query()
            ->where('learner_id', $learner->id)
            ->whereNull('revoked_at')
            ->with('badge')
            ->get();
        $badges = Badge::query()->orderBy('id')->get()->map(function (Badge $badge) use ($awards): array {
            $award = $awards->firstWhere('badge_id', $badge->id);

            return [
                'id' => $badge->id,
                'name' => $badge->name_ar,
                'unlocked' => $award !== null,
                'reason' => $award?->reason,
                'granted_at' => $award?->awarded_at?->toIso8601String(),
            ];
        });
        $schoolBadges = $learner->institution_id === null
            ? collect()
            : SchoolBadge::query()
                ->where('institution_id', $learner->institution_id)
                ->where('approval_status', SchoolBadge::APPROVED)
                ->where('status', SchoolBadge::AVAILABLE)
                ->orderBy('id')
                ->get()
                ->map(function (SchoolBadge $badge) use ($awards): array {
                    $award = $awards->firstWhere('school_badge_id', $badge->id);

                    return [
                        'id' => 's'.$badge->id,
                        'name' => $badge->name,
                        'unlocked' => $award !== null,
                        'reason' => $award?->reason,
                        'granted_at' => $award?->awarded_at?->toIso8601String(),
                    ];
                });
        $badges = $badges->concat($schoolBadges)->values()->all();

        $certificates = Certificate::query()->issued()->where('learner_id', $learner->id)->latest('issued_at')->get();

        return [
            'stars' => (int) $learner->stars,
            'can_do_count' => count($canDos),
            'badges_unlocked' => collect($badges)->where('unlocked', true)->count(),
            'badges_total' => count($badges),
            'level' => $resume['division_uid'],
            'unit_uid' => $resume['unit_uid'],
            'lesson_uid' => $resume['lesson_uid'],
            'skills' => [
                ['key' => 'listening', 'label' => 'أسمعُ', 'stars' => 0],
                ['key' => 'speaking', 'label' => 'أتكلّمُ', 'stars' => 0],
                ['key' => 'reading', 'label' => 'أقرأُ', 'stars' => 0],
                ['key' => 'writing', 'label' => 'أكتبُ', 'stars' => 0],
            ],
            'can_dos' => $canDos,
            'badges' => $badges,
            'certificates' => $certificates->map(fn (Certificate $certificate): array => [
                'id' => $certificate->id,
                'title' => $certificate->title,
                'issued_at' => $certificate->issued_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * @return list<Certificate>
     */
    public function certificates(Learner $learner)
    {
        return Certificate::query()->issued()->where('learner_id', $learner->id)->latest('issued_at')->get();
    }

    public function certificate(Learner $learner, string $certificateId): Certificate
    {
        $certificate = Certificate::query()
            ->issued()
            ->where('learner_id', $learner->id)
            ->whereKey((int) $certificateId)
            ->first();
        abort_if($certificate === null, 404);

        return $certificate;
    }

    /**
     * @return array<string, mixed>
     */
    public function report(Learner $learner, string $period = 'month'): array
    {
        $from = match ($period) {
            'week' => now()->subWeek(),
            'term' => now()->subMonths(4),
            default => now()->subMonth(),
        };

        $tasks = $this->tasks->tasks($learner);
        $done = TeacherTaskProgress::query()
            ->where('learner_id', $learner->id)
            ->whereIn('teacher_task_id', $tasks->pluck('id'))
            ->whereIn('state', ['done', 'done_late'])
            ->count();
        $groupIds = $this->groups->groups($learner)->pluck('id');
        $sessions = TeacherSession::query()
            ->whereIn('learner_group_id', $groupIds)
            ->where('end_at', '<', now())
            ->where('start_at', '>=', $from)
            ->get();
        $attendance = TeacherSessionAttendance::query()
            ->where('learner_id', $learner->id)
            ->whereIn('teacher_session_id', $sessions->pluck('id'))
            ->get();
        $attended = $attendance->whereIn('status', ['present', 'late', 'early', 'excused'])->count();
        $attempts = ExamAttempt::query()
            ->where('learner_id', $learner->id)
            ->whereNotNull('submitted_at')
            ->where('submitted_at', '>=', $from)
            ->with('exam')
            ->latest('submitted_at')
            ->get();
        $passed = $attempts->where('passed', true)->count();
        $comment = TeacherSubmission::query()
            ->where('learner_id', $learner->id)
            ->where('status', 'graded')
            ->latest('graded_at')
            ->first();

        $taskTotal = $tasks->count();
        $sessionTotal = $sessions->count();

        return [
            'period' => $period,
            'quizzes_passed' => $passed,
            'attendance_percent' => $sessionTotal === 0 ? 0 : (int) round($attended / $sessionTotal * 100),
            'tasks_percent' => $taskTotal === 0 ? 0 : (int) round($done / $taskTotal * 100),
            'summary' => 'أنجزت '.$done.' من '.$taskTotal.' مهمة، وحضرت '.$attended.' من '.$sessionTotal.' حصص.',
            'headline' => $done > 0 ? 'بداية جيدة، وأنت تتقدّم' : 'ابدأ بمهمة اليوم',
            'tasks' => [
                'done' => $done,
                'open' => max(0, $taskTotal - $done),
            ],
            'attendance' => [
                'attended' => $attended,
                'total' => $sessionTotal,
            ],
            'quizzes' => $attempts->map(fn (ExamAttempt $attempt): array => [
                'id' => $attempt->id,
                'title' => $attempt->exam?->title,
                'passed' => $attempt->passed,
                'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            ])->all(),
            'last_comment' => $comment === null ? null : [
                'submission_id' => $comment->id,
                'text' => $comment->grade['comment_text'] ?? null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function activity(Learner $learner, ?string $category = null, int $page = 1): array
    {
        $from = now()->subDays(7);
        $rows = $this->activityRows($learner, $from);

        if ($category !== null && $category !== '' && $category !== 'all') {
            $rows = $rows->where('category', $category)->values();
        }

        $perPage = 50;
        $slice = $rows->forPage($page, $perPage)->values();

        return [
            'from' => $from->toDateString(),
            'days' => 7,
            'counts' => [
                'all' => $rows->count(),
                'lessons' => $rows->where('category', 'lessons')->count(),
                'tasks' => $rows->where('category', 'tasks')->count(),
                'sessions' => $rows->where('category', 'sessions')->count(),
                'messages' => $rows->where('category', 'messages')->count(),
                'account' => $rows->where('category', 'account')->count(),
            ],
            'events' => $slice->all(),
            'page' => $page,
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function activityRows(Learner $learner, mixed $from): Collection
    {
        $audit = AuditLog::query()
            ->where('actor_id', $learner->user_id)
            ->where('occurred_at', '>=', $from)
            ->get()
            ->map(function (AuditLog $log): array {
                $bucket = match (true) {
                    str_contains($log->action, 'lesson') || str_contains($log->action, 'element') => 'lessons',
                    str_contains($log->action, 'task') => 'tasks',
                    str_contains($log->action, 'session') => 'sessions',
                    str_contains($log->action, 'message') => 'messages',
                    default => 'account',
                };

                return [
                    'id' => $log->id,
                    'category' => $bucket,
                    'action' => $log->action,
                    'detail' => $log->target_label,
                    'at' => $log->occurred_at?->toIso8601String(),
                ];
            });

        $messages = TeacherMessage::query()
            ->whereHas('thread', fn ($query) => $query->where('learner_id', $learner->id)->where('participant_role', 'student'))
            ->where('created_at', '>=', $from)
            ->get()
            ->map(fn (TeacherMessage $message): array => [
                'id' => 'message-'.$message->id,
                'category' => 'messages',
                'action' => $message->direction === 'out' ? 'message.received' : 'message.sent',
                'detail' => $message->audio_url ? 'رسالة صوتية' : $message->body,
                'at' => $message->created_at?->toIso8601String(),
            ]);

        $tasks = $this->tasks->tasks($learner)
            ->filter(fn (TeacherTask $task): bool => $task->start_at !== null && $task->start_at->gte($from))
            ->map(fn (TeacherTask $task): array => [
                'id' => 'task-'.$task->id,
                'category' => 'tasks',
                'action' => 'task.assigned',
                'detail' => $task->title,
                'at' => $task->start_at?->toIso8601String(),
            ]);

        $lessons = LearnerElementProgress::query()
            ->where('learner_id', $learner->id)
            ->where('completed_at', '>=', $from)
            ->get()
            ->map(fn (LearnerElementProgress $progress): array => [
                'id' => 'element-'.$progress->id,
                'category' => 'lessons',
                'action' => 'element.completed',
                'detail' => $progress->element_uid,
                'at' => $progress->completed_at?->toIso8601String(),
            ]);

        $records = TeacherSessionAttendance::query()
            ->where('learner_id', $learner->id)
            ->where('created_at', '>=', $from)
            ->get();
        $sessionTitles = TeacherSession::query()
            ->whereIn('id', $records->pluck('teacher_session_id'))
            ->pluck('title', 'id');
        $sessions = $records->map(fn (TeacherSessionAttendance $record): array => [
            'id' => 'session-'.$record->id,
            'category' => 'sessions',
            'action' => 'session.attendance',
            'detail' => $sessionTitles[$record->teacher_session_id] ?? null,
            'at' => $record->created_at?->toIso8601String(),
        ]);

        return $audit->concat($messages)->concat($tasks)->concat($lessons)->concat($sessions)
            ->sortByDesc('at')
            ->values();
    }
}
