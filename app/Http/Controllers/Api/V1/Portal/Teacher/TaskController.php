<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\TeacherTask;
use App\Services\Portal\TeacherClassroom;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    use TeacherJson;

    public function __construct(private TeacherScope $scope, private TeacherClassroom $classroom) {}

    public function index(Request $request): JsonResponse
    {
        $groupIds = $this->scope->groups()->pluck('learner_groups.id');
        $tasks = TeacherTask::query()
            ->whereIn('learner_group_id', $groupIds)
            ->when($request->query('group_id'), fn ($query, $id) => $query->where('learner_group_id', (int) $id))
            ->when($request->query('from'), fn ($query, $from) => $query->whereDate('start_at', '>=', $from))
            ->when($request->query('to'), fn ($query, $to) => $query->whereDate('start_at', '<=', $to))
            ->orderBy('start_at')
            ->get()
            ->map(fn (TeacherTask $task): array => $this->row('teacher-tasks', $task->id, $this->classroom->taskRow($task)))
            ->all();

        return $this->list($tasks);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'group_id' => ['required', 'integer'],
            'kind' => ['required', Rule::in(['core', 'review', 'remedial'])],
            'audience' => ['required', Rule::in(['all', 'selected'])],
            'student_ids' => ['required_if:audience,selected', 'array'],
            'student_ids.*' => ['integer'],
            'item_ids' => ['required', 'array', 'min:1'],
            'item_ids.*' => ['string'],
            'start_at' => ['required', 'date'],
            'due_at' => ['nullable', 'date', 'after:start_at'],
        ]);

        $group = $this->scope->group($data['group_id']);
        if ($data['audience'] === 'selected') {
            $allowed = $group->learners()->pluck('learners.id');
            foreach ($data['student_ids'] as $studentId) {
                if (! $allowed->contains((int) $studentId)) {
                    throw BusinessRuleException::make('NOT_YOUR_STUDENT', 403);
                }
            }
        }

        $created = DB::transaction(function () use ($data, $group): array {
            $rows = [];
            foreach ($data['item_ids'] as $itemId) {
                $item = $this->classroom->findItem($group, $itemId);
                if ($item === null) {
                    throw BusinessRuleException::make('TEACHER_ITEM_NOT_FOUND', 422);
                }
                $task = TeacherTask::query()->create([
                    'institution_id' => $this->scope->schoolId(),
                    'learner_group_id' => $group->id,
                    'created_by_member_id' => $this->scope->memberId(),
                    'item_id' => $item['id'],
                    'item_kind' => $item['kind'],
                    'title' => $item['title'],
                    'kind' => $data['kind'],
                    'audience' => $data['audience'],
                    'start_at' => $data['start_at'],
                    'due_at' => $data['due_at'] ?? null,
                ]);
                if ($data['audience'] === 'selected') {
                    $task->students()->sync($data['student_ids']);
                }
                $rows[] = $this->row('teacher-tasks', $task->id, $this->classroom->taskRow($task));
            }

            return $rows;
        });

        return $this->list($created, ['created' => count($created)], 201);
    }

    public function update(Request $request, string $task): JsonResponse
    {
        $found = $this->scope->task($task);
        $data = $request->validate([
            'start_at' => ['required', 'date'],
            'due_at' => ['nullable', 'date', 'after:start_at'],
        ]);
        $found->update($data);

        return $this->json('teacher-tasks', $found->id, $this->classroom->taskRow($found->fresh()));
    }

    public function replace(Request $request, string $task): JsonResponse
    {
        $found = $this->scope->task($task);
        $data = $request->validate([
            'item_ids' => ['sometimes', 'array', 'min:1'],
            'item_ids.*' => ['string'],
            'audience' => ['sometimes', Rule::in(['all', 'selected'])],
            'student_ids' => ['required_if:audience,selected', 'array'],
            'student_ids.*' => ['integer'],
            'start_at' => ['sometimes', 'date'],
            'due_at' => ['nullable', 'date'],
        ]);

        if (isset($data['item_ids'])) {
            $nextItemId = $data['item_ids'][0];
            if ($nextItemId !== $found->item_id && $found->progress()->exists()) {
                throw BusinessRuleException::make('TASK_HAS_SUBMISSIONS', 409);
            }
            $item = $this->classroom->findItem($this->scope->group($found->learner_group_id), $nextItemId);
            if ($item === null) {
                throw BusinessRuleException::make('TEACHER_ITEM_NOT_FOUND', 422);
            }
            $found->item_id = $item['id'];
            $found->item_kind = $item['kind'];
            $found->title = $item['title'];
        }

        if (isset($data['audience'])) {
            $found->audience = $data['audience'];
            if ($data['audience'] === 'selected') {
                $found->students()->sync($data['student_ids'] ?? []);
            } else {
                $found->students()->detach();
            }
        }
        if (isset($data['start_at'])) {
            $found->start_at = $data['start_at'];
        }
        if (array_key_exists('due_at', $data)) {
            $found->due_at = $data['due_at'];
        }
        $found->save();

        return $this->json('teacher-tasks', $found->id, $this->classroom->taskRow($found->fresh()));
    }

    public function destroy(string $task): Response
    {
        $this->scope->task($task)->delete();

        return response()->noContent();
    }
}
