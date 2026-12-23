<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\TeacherSession;
use App\Services\Meetings\BigBlueButton;
use App\Services\Portal\TeacherClassroom;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SessionController extends Controller
{
    use TeacherJson;

    public function __construct(
        private TeacherScope $scope,
        private TeacherClassroom $classroom,
        private BigBlueButton $meetings,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $groupIds = $this->scope->groups()->pluck('learner_groups.id');
        $rows = TeacherSession::query()
            ->whereIn('learner_group_id', $groupIds)
            ->when($request->query('group_id'), fn ($query, $id) => $query->where('learner_group_id', (int) $id))
            ->when($request->query('from'), fn ($query, $from) => $query->whereDate('start_at', '>=', $from))
            ->when($request->query('to'), fn ($query, $to) => $query->whereDate('start_at', '<=', $to))
            ->orderBy('start_at')
            ->get()
            ->map(fn (TeacherSession $session): array => $this->row('teacher-sessions', $session->id, $this->classroom->sessionRow($session)))
            ->all();

        return $this->list($rows);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, true);
        $group = $this->scope->group($data['group_id']);
        $series = null;
        $until = null;
        if (($data['recurrence']['freq'] ?? null) === 'weekly') {
            $series = (string) Str::uuid();
            $until = Carbon::parse($data['recurrence']['until'])->endOfDay();
        }

        $start = Carbon::parse($data['start_at']);
        $end = Carbon::parse($data['end_at']);
        $created = [];
        do {
            $session = TeacherSession::query()->create([
                'institution_id' => $this->scope->schoolId(),
                'learner_group_id' => $group->id,
                'created_by_member_id' => $this->scope->memberId(),
                'series_id' => $series,
                'title' => $data['title'],
                'start_at' => $start,
                'end_at' => $end,
                'mode' => $data['mode'],
                'room' => $data['room'] ?? null,
                'recorded' => $data['mode'] === 'onsite' ? false : (bool) ($data['recorded'] ?? true),
            ]);
            $created[] = $session;
            $start->addWeek();
            $end->addWeek();
        } while ($until !== null && $start->lte($until) && count($created) < 52);

        $first = $created[0];

        return $this->json('teacher-sessions', $first->id, $this->classroom->sessionRow($first), ['created' => count($created)], 201);
    }

    public function update(Request $request, string $session): JsonResponse
    {
        $found = $this->scope->session($session);
        $data = $this->validated($request, false);
        $found->update(array_filter([
            'title' => $data['title'] ?? null,
            'start_at' => $data['start_at'] ?? null,
            'end_at' => $data['end_at'] ?? null,
            'mode' => $data['mode'] ?? null,
            'room' => array_key_exists('room', $data) ? $data['room'] : $found->room,
            'recorded' => $data['recorded'] ?? null,
        ], fn ($value) => $value !== null));

        return $this->json('teacher-sessions', $found->id, $this->classroom->sessionRow($found->fresh()));
    }

    public function destroy(Request $request, string $session): Response
    {
        $found = $this->scope->session($session);
        if ($request->query('scope') === 'following' && $found->series_id !== null) {
            TeacherSession::query()->where('series_id', $found->series_id)->where('start_at', '>=', $found->start_at)->delete();
        } else {
            $found->delete();
        }

        return response()->noContent();
    }

    public function join(Request $request, string $session): JsonResponse
    {
        $found = $this->scope->session($session);
        if ($found->mode === 'onsite') {
            throw BusinessRuleException::make('SESSION_ONSITE', 422);
        }

        $joinUrl = $this->meetings->moderatorJoinUrl(
            $found,
            (string) $request->user()->name,
            'teacher-'.$this->scope->memberId(),
        );

        return $this->json('teacher-sessions', $found->id, ['join_url' => $joinUrl]);
    }

    public function attendance(string $session): JsonResponse
    {
        $found = $this->scope->session($session);

        return $this->json('teacher-attendance', $found->id, ['students' => $this->classroom->attendance($found)]);
    }

    public function saveAttendance(Request $request, string $session): JsonResponse
    {
        $found = $this->scope->session($session);
        $records = $request->validate([
            'records' => ['required', 'array'],
            'records.*.student_id' => ['required', 'integer'],
            'records.*.status' => ['required', Rule::in(['present', 'late', 'absent'])],
            'records.*.note' => ['nullable', 'string', 'max:240'],
        ])['records'];

        $allowed = $found->group->learners()->pluck('learners.id');
        foreach ($records as $record) {
            if (! $allowed->contains((int) $record['student_id'])) {
                throw BusinessRuleException::make('NOT_YOUR_STUDENT', 403);
            }
            $found->attendance()->updateOrCreate(
                ['learner_id' => (int) $record['student_id']],
                ['status' => $record['status'], 'note' => $record['note'] ?? null],
            );
        }

        return $this->json('teacher-attendance', $found->id, ['students' => $this->classroom->attendance($found->fresh())]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'group_id' => [$creating ? 'required' : 'sometimes', 'integer'],
            'title' => [$required, 'string', 'max:190'],
            'start_at' => [$required, 'date'],
            'end_at' => [$required, 'date', 'after:start_at'],
            'mode' => [$required, Rule::in(['virtual', 'onsite'])],
            'room' => ['required_if:mode,onsite', 'nullable', 'string', 'max:80'],
            'recorded' => ['sometimes', 'boolean'],
            'recurrence' => ['sometimes', 'array'],
            'recurrence.freq' => ['required_with:recurrence', Rule::in(['weekly'])],
            'recurrence.until' => ['required_if:recurrence.freq,weekly', 'date'],
        ]);
    }
}
