<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Http\Controllers\Controller;
use App\Models\TeacherSession;
use App\Models\TeacherSubmission;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\TeacherClassroom;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    use TeacherJson;

    public function __construct(private TeacherScope $scope, private TeacherClassroom $classroom) {}

    public function show(): JsonResponse
    {
        $groups = $this->scope->groups()->with(['course', 'learners'])->get();
        $groupIds = $groups->pluck('id');
        $todaySessions = TeacherSession::query()
            ->whereIn('learner_group_id', $groupIds)
            ->whereDate('start_at', now()->toDateString())
            ->with('group:id,name')
            ->orderBy('start_at')
            ->get();
        $next = TeacherSession::query()
            ->whereIn('learner_group_id', $groupIds)
            ->where('start_at', '>=', now())
            ->orderBy('start_at')
            ->first();
        $pending = TeacherSubmission::query()
            ->whereIn('learner_group_id', $groupIds)
            ->where('status', 'pending')
            ->with(['learner:id,name', 'group:id,name'])
            ->oldest('submitted_at')
            ->get();
        $atRisk = $this->classroom->atRiskDetails();
        [$from, $to] = $this->classroom->weekBounds(null, null);

        $weekly = $groups->map(function ($group) use ($from, $to): array {
            $report = $this->classroom->taskReport($group, $from, $to);
            $counts = ['done' => 0, 'done_late' => 0, 'opened_incomplete' => 0, 'not_started' => 0];
            foreach ($report['rows'] as $row) {
                foreach ($row['cells'] as $cell) {
                    if ($cell['state'] !== null) {
                        $counts[$cell['state']]++;
                    }
                }
            }
            $total = array_sum($counts);
            $segments = $total === 0
                ? ['done' => 0, 'done_late' => 0, 'opened_incomplete' => 0, 'not_started' => 0]
                : [
                    'done' => round($counts['done'] / $total, 2),
                    'done_late' => round($counts['done_late'] / $total, 2),
                    'opened_incomplete' => round($counts['opened_incomplete'] / $total, 2),
                    'not_started' => round($counts['not_started'] / $total, 2),
                ];

            return [
                'group_id' => $group->id,
                'group_name' => $group->name,
                'name' => $group->name,
                'percent' => $total === 0 ? 0 : (int) round(($counts['done'] + $counts['done_late']) * 100 / $total),
                'tasks_count' => count($report['tasks']),
                'tasks' => count($report['tasks']),
                'students_count' => $group->learners->count(),
                'students' => $group->learners->count(),
                'opened_incomplete' => $counts['opened_incomplete'],
                'states' => $counts,
                'segments' => $segments,
                'empty_reason' => $total === 0 && $group->teaching_mode->portalValue() === 'hybrid' ? 'blended_no_tasks' : null,
            ];
        })->values()->all();

        $oldest = $pending->first();
        $nextRow = $next === null ? null : $this->classroom->sessionRow($next);

        return $this->json('teacher-dashboard', $this->scope->memberId(), [
            'greeting_name' => app(SchoolContext::class)->member->user->name,
            'today' => now()->toDateString(),
            'date' => now()->toDateString(),
            'groups_count' => $groups->count(),
            'attention' => [
                'grading' => [
                    'pending_count' => $pending->count(),
                    'count' => $pending->count(),
                    'oldest' => $oldest === null ? null : [
                        'student' => $oldest->learner?->name,
                        'group' => $oldest->group?->name,
                        'submitted_at' => $oldest->submitted_at?->toIso8601String(),
                    ],
                ],
                'at_risk' => [
                    'count' => $atRisk->count(),
                    'reasons' => [
                        'failed_attempts' => $atRisk->filter(fn (array $row): bool => in_array('failed_attempts', $row['keys'], true))->count(),
                        'open_tasks' => $atRisk->filter(fn (array $row): bool => in_array('open_tasks', $row['keys'], true))->count(),
                        'repeated_absence' => $atRisk->filter(fn (array $row): bool => in_array('repeated_absence', $row['keys'], true))->count(),
                    ],
                ],
                'next_session' => $nextRow === null ? null : [
                    ...$nextRow,
                    'group' => $nextRow['group_name'],
                    'starts_at' => $nextRow['start_at'],
                    'minutes_until' => max(0, now()->diffInMinutes($next->start_at, false)),
                ],
            ],
            'weekly_tasks' => $weekly,
            'badge_nudge' => null,
            'today_sessions' => $todaySessions->map(fn (TeacherSession $session): array => [
                'id' => $session->id,
                'time' => $session->start_at->format('H:i'),
                'title' => $session->title,
                'group' => $session->group?->name ?? $groups->firstWhere('id', $session->learner_group_id)?->name,
                'mode' => $session->mode,
            ])->all(),
        ]);
    }

    public function atRisk(): JsonResponse
    {
        $rows = $this->classroom->atRiskDetails()->map(fn (array $row): array => $this->row('students', $row['student']->id, [
            'name' => $row['student']->name,
            'reasons' => $row['reasons'],
        ]))->all();

        return $this->list($rows);
    }
}
