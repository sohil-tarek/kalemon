<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Http\Controllers\Controller;
use App\Models\TeacherSession;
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
        $todaySessions = TeacherSession::query()
            ->whereIn('learner_group_id', $groups->pluck('id'))
            ->whereDate('start_at', now()->toDateString())
            ->orderBy('start_at')
            ->get();
        $next = TeacherSession::query()
            ->whereIn('learner_group_id', $groups->pluck('id'))
            ->where('start_at', '>=', now())
            ->orderBy('start_at')
            ->first();
        $atRisk = $this->classroom->atRiskStudents();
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

            return [
                'group_id' => $group->id,
                'name' => $group->name,
                'percent' => $total === 0 ? 0 : (int) round(($counts['done'] + $counts['done_late']) * 100 / $total),
                'tasks' => count($report['tasks']),
                'students' => $group->learners->count(),
                'opened_incomplete' => $counts['opened_incomplete'],
                'states' => $counts,
            ];
        })->values()->all();

        $hour = (int) now()->format('G');
        $greeting = $hour < 12 ? 'صباح الخير' : ($hour < 17 ? 'مساء الخير' : 'مساء الخير');

        return $this->json('teacher-dashboard', $this->scope->memberId(), [
            'greeting_name' => app(SchoolContext::class)->member->user->name,
            'greeting' => $greeting,
            'date' => now()->toDateString(),
            'groups_count' => $groups->count(),
            'attention' => [
                'grading' => ['count' => 0, 'oldest' => null],
                'at_risk' => ['count' => $atRisk->count()],
                'next_session' => $next === null ? null : $this->classroom->sessionRow($next),
            ],
            'weekly_tasks' => $weekly,
            'badge_nudge' => null,
            'today_sessions' => $todaySessions->map(fn (TeacherSession $session): array => $this->classroom->sessionRow($session))->all(),
        ]);
    }

    public function atRisk(): JsonResponse
    {
        $rows = $this->classroom->atRiskStudents()->map(fn ($student): array => $this->row('students', $student->id, [
            'name' => $student->name,
            'reasons' => ['مهام مفتوحة'],
        ]))->all();

        return $this->list($rows);
    }
}
