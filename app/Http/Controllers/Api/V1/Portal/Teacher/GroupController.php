<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\ExamAttempt;
use App\Models\Learner;
use App\Models\TeacherSession;
use App\Models\TeacherSessionAttendance;
use App\Models\TeacherTask;
use App\Services\Portal\LinkCodes;
use App\Services\Portal\SchoolContext;
use App\Services\Portal\TeacherClassroom;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GroupController extends Controller
{
    use TeacherJson;

    public function __construct(private TeacherScope $scope, private TeacherClassroom $classroom) {}

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('q', ''));
        $groups = $this->scope->groups()->with(['course', 'learners'])->orderBy('name')->get()
            ->filter(function ($group) use ($search): bool {
                if ($search === '') {
                    return true;
                }
                $hay = mb_strtolower($group->name.' '.$group->promo_code.' '.$group->learners->pluck('name')->implode(' '));

                return str_contains($hay, mb_strtolower($search));
            })
            ->map(fn ($group): array => $this->row('teacher-groups', $group->id, $this->classroom->groupCard($group)))
            ->values()
            ->all();

        return $this->list($groups);
    }

    public function stats(): JsonResponse
    {
        return $this->json('teacher-group-stats', $this->scope->schoolId(), $this->classroom->stats());
    }

    public function show(string $group): JsonResponse
    {
        $found = $this->scope->group($group);

        return $this->json('teacher-groups', $found->id, $this->classroom->groupCard($found));
    }

    public function students(Request $request, string $group): JsonResponse
    {
        $found = $this->scope->group($group);
        $students = $found->learners()->orderBy('name')->get();
        $payload = collect($this->classroom->students($found, $request->query('q'), $request->query('presence')))
            ->map(function (array $row) use ($students): array {
                $id = $students->firstWhere('name', $row['name'])?->id ?? 0;

                return $this->row('students', $id, $row);
            })->all();

        return $this->list($payload);
    }

    public function presence(string $group): JsonResponse
    {
        $found = $this->scope->group($group);

        return $this->json('teacher-presence', $found->id, ['students' => $this->classroom->presence($found)]);
    }

    public function skillMap(Request $request, string $group): JsonResponse
    {
        $found = $this->scope->group($group);

        return $this->json('teacher-skill-map', $found->id, $this->classroom->skillMap($found, $request->query('skill')));
    }

    public function curriculum(string $group): JsonResponse
    {
        $found = $this->scope->group($group);

        return $this->json('teacher-curriculum', $found->id, $this->classroom->curriculum($found));
    }

    public function taskReport(Request $request, string $group): JsonResponse
    {
        $found = $this->scope->group($group);

        return $this->json('teacher-task-report', $found->id, $this->classroom->taskReport($found, $request->query('from'), $request->query('to')));
    }

    public function student(string $group, string $student): JsonResponse
    {
        $found = $this->scope->group($group);
        $learner = $this->scope->student($found, $student);

        return $this->json('students', $learner->id, $this->classroom->studentProfile($found, $learner));
    }

    public function reports(string $group, string $student): JsonResponse
    {
        $learner = $this->scope->student($this->scope->group($group), $student);
        $rows = collect($this->classroom->reports($learner))->map(fn (array $row): array => $this->row('exam-attempts', $row['id'], $row))->all();

        return $this->list($rows);
    }

    public function tasks(string $group, string $student): JsonResponse
    {
        $found = $this->scope->group($group);
        $learner = $this->scope->student($found, $student);
        $rows = TeacherTask::query()->where('learner_group_id', $found->id)->orderBy('start_at')->get()
            ->filter(fn (TeacherTask $task): bool => $this->classroom->taskAudience($task)->contains('id', $learner->id))
            ->map(fn (TeacherTask $task): array => $this->row('teacher-tasks', $task->id, [
                ...$this->classroom->taskRow($task),
                'state' => $this->classroom->taskState($task, $learner),
            ]))->values()->all();

        return $this->list($rows);
    }

    public function attendance(string $group, string $student): JsonResponse
    {
        $found = $this->scope->group($group);
        $learner = $this->scope->student($found, $student);
        $sessions = TeacherSession::query()->where('learner_group_id', $found->id)->orderByDesc('start_at')->get();
        $marked = TeacherSessionAttendance::query()->where('learner_id', $learner->id)->whereIn('teacher_session_id', $sessions->pluck('id'))->get()->keyBy('teacher_session_id');

        $rows = $sessions->map(fn (TeacherSession $session): array => $this->row('teacher-attendance', $session->id, [
            'title' => $session->title,
            'start_at' => $session->start_at->toIso8601String(),
            'status' => $marked->get($session->id)?->status ?? 'absent',
            'watched_recording_at' => $marked->get($session->id)?->watched_recording_at?->toIso8601String(),
        ]))->all();

        return $this->list($rows);
    }

    public function audit(Request $request, string $group, string $student): JsonResponse
    {
        $learner = $this->scope->student($this->scope->group($group), $student);
        $query = AuditLog::query()
            ->where('institution_id', $this->scope->schoolId())
            ->where(function ($inner) use ($learner): void {
                $inner->where(fn ($target) => $target->where('target_type', Learner::class)->where('target_id', $learner->id))
                    ->orWhere('actor_id', $learner->user_id);
            })
            ->when($request->query('q'), fn ($q, $search) => $q->where('action', 'like', '%'.$search.'%'))
            ->when($request->query('from'), fn ($q, $from) => $q->whereDate('occurred_at', '>=', $from))
            ->when($request->query('to'), fn ($q, $to) => $q->whereDate('occurred_at', '<=', $to))
            ->latest('occurred_at');

        $rows = $query->limit(100)->get()->map(fn (AuditLog $event): array => $this->row('audit-events', $event->id, [
            'action' => $event->action,
            'detail' => $event->target_label,
            'at' => $event->occurred_at?->toIso8601String(),
        ]))->all();

        return $this->list($rows);
    }

    public function guardianInvite(string $group, string $student, LinkCodes $codes): JsonResponse
    {
        $learner = $this->scope->student($this->scope->group($group), $student);
        $meta = $codes->generate($learner, app(SchoolContext::class)->school());

        return $this->json('students', $learner->id, [
            'name' => $learner->name,
            'code' => $meta['code'],
            'expires_at' => $meta['expires_at'],
        ], $meta, 201);
    }

    public function submissionReport(string $submission): JsonResponse
    {
        $attempt = ExamAttempt::query()->with('learner')->findOrFail((int) $submission);
        $groupIds = $this->scope->groups()->pluck('learner_groups.id');
        $allowed = $attempt->learner?->groups()->whereIn('learner_groups.id', $groupIds)->exists();
        abort_unless($allowed, 404);

        return $this->json('submission-reports', $attempt->id, $this->classroom->submissionReport($attempt));
    }
}
