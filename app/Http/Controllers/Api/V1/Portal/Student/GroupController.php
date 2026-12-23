<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Http\Controllers\Controller;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\TeacherPost;
use App\Services\Portal\StudentGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GroupController extends Controller
{
    public function __construct(private StudentGroup $groups) {}

    public function index(Request $request): JsonResponse
    {
        $learner = $this->learner($request);
        $rows = $this->groups->groups($learner)
            ->map(fn (LearnerGroup $group): array => [
                'type' => 'groups',
                'id' => (string) $group->id,
                'attributes' => $this->groups->card($group),
            ])
            ->values()
            ->all();

        return new JsonResponse(['data' => $rows], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function show(Request $request): JsonResponse
    {
        $learner = $this->learner($request);
        $courseKey = $request->query('course');
        $group = $this->groups->group($learner, is_string($courseKey) ? $courseKey : null);

        return new JsonResponse(['data' => [
            'type' => 'groups',
            'id' => (string) $group->id,
            'attributes' => $this->groups->dashboard($learner, $group),
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function announcements(Request $request): JsonResponse
    {
        $learner = $this->learner($request);
        $courseKey = $request->query('course');
        $group = $this->groups->group($learner, is_string($courseKey) ? $courseKey : null);
        $reads = DB::table('teacher_post_reads')
            ->where('learner_id', $learner->id)
            ->pluck('teacher_post_id');
        $rows = collect($this->groups->dashboard($learner, $group)['posts'])
            ->map(fn (array $post): array => [
                'type' => 'announcements',
                'id' => (string) $post['id'],
                'attributes' => $post + ['read' => $reads->contains($post['id'])],
            ])
            ->values()
            ->all();

        return new JsonResponse(['data' => $rows], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function readAnnouncement(Request $request, string $announcement): JsonResponse
    {
        $learner = $this->learner($request);
        $group = $this->groups->group($learner);
        $post = TeacherPost::query()
            ->where('learner_group_id', $group->id)
            ->whereKey((int) $announcement)
            ->firstOrFail();

        DB::table('teacher_post_reads')->updateOrInsert(
            ['teacher_post_id' => $post->id, 'learner_id' => $learner->id],
            ['read_at' => now()],
        );

        return new JsonResponse(['data' => [
            'type' => 'announcements',
            'id' => (string) $post->id,
            'attributes' => ['read' => true],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    private function learner(Request $request): Learner
    {
        return $request->user()->learner()->firstOrFail();
    }
}
