<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Http\Controllers\Controller;
use App\Models\Learner;
use App\Models\TeacherTask;
use App\Services\Portal\StudentTasks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaskController extends Controller
{
    public function __construct(private StudentTasks $tasks) {}

    public function index(Request $request): JsonResponse
    {
        $learner = $this->learner($request);
        $courseKey = $request->query('course');
        $courseKey = is_string($courseKey) ? $courseKey : null;
        $tasks = $this->tasks->tasks($learner, $courseKey);
        $filter = $request->query('filter');
        $filtered = $tasks;
        if (is_string($filter) && in_array($filter, ['today', 'upcoming', 'late', 'done'], true)) {
            $filtered = $tasks->filter(fn (TeacherTask $task): bool => $this->tasks->payload($learner, $task)['bucket'] === $filter)->values();
        }
        $rows = $filtered
            ->map(fn (TeacherTask $task): array => [
                'type' => 'tasks',
                'id' => (string) $task->id,
                'attributes' => $this->tasks->payload($learner, $task),
            ])
            ->values()
            ->all();

        return new JsonResponse([
            'data' => $rows,
            'meta' => $this->tasks->meta($learner, $tasks, $courseKey),
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function show(Request $request, string $task): JsonResponse
    {
        $learner = $this->learner($request);
        $found = $this->tasks->task($learner, $task);

        return $this->one($learner, $found);
    }

    public function open(Request $request, string $task): JsonResponse
    {
        $learner = $this->learner($request);
        $found = $this->tasks->task($learner, $task);

        return new JsonResponse(['data' => [
            'type' => 'task_opens',
            'id' => (string) $found->id,
            'attributes' => $this->tasks->open($learner, $found),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function complete(Request $request, string $task): JsonResponse
    {
        $learner = $this->learner($request);
        $found = $this->tasks->complete($learner, $this->tasks->task($learner, $task));

        return $this->one($learner, $found);
    }

    public function reopen(Request $request, string $task): JsonResponse
    {
        $learner = $this->learner($request);
        $found = $this->tasks->reopen($learner, $this->tasks->task($learner, $task));

        return $this->one($learner, $found);
    }

    private function one(Learner $learner, TeacherTask $task): JsonResponse
    {
        return new JsonResponse(['data' => [
            'type' => 'tasks',
            'id' => (string) $task->id,
            'attributes' => $this->tasks->payload($learner, $task),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function learner(Request $request): Learner
    {
        return $request->user()->learner()->firstOrFail();
    }
}
