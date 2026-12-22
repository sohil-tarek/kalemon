<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Http\Controllers\Controller;
use App\Models\TeacherPost;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PostController extends Controller
{
    use TeacherJson;

    public function __construct(private TeacherScope $scope) {}

    public function index(string $group): JsonResponse
    {
        $found = $this->scope->group($group);
        $audience = $found->learners()->count();
        $rows = TeacherPost::query()->where('learner_group_id', $found->id)->with('author.user:id,name')->latest()->get()
            ->map(fn (TeacherPost $post): array => $this->row('teacher-posts', $post->id, $this->attributes($post, $audience)))
            ->all();

        return $this->list($rows);
    }

    public function store(Request $request, string $group): JsonResponse
    {
        $found = $this->scope->group($group);
        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'type' => ['required', Rule::in(['announcement', 'reminder'])],
            'to_guardians' => ['sometimes', 'boolean'],
        ]);
        $post = TeacherPost::query()->create([
            'institution_id' => $this->scope->schoolId(),
            'learner_group_id' => $found->id,
            'author_member_id' => $this->scope->memberId(),
            'body' => $data['body'],
            'type' => $data['type'],
            'to_guardians' => (bool) ($data['to_guardians'] ?? false),
        ]);

        return $this->json('teacher-posts', $post->id, $this->attributes($post->load('author.user'), $found->learners()->count()), [], 201);
    }

    public function update(Request $request, string $post): JsonResponse
    {
        $found = $this->scope->post($post);
        $data = $request->validate([
            'body' => ['sometimes', 'string', 'max:2000'],
            'type' => ['sometimes', Rule::in(['announcement', 'reminder'])],
            'to_guardians' => ['sometimes', 'boolean'],
        ]);
        $found->update($data);

        return $this->json('teacher-posts', $found->id, $this->attributes($found->fresh()->load('author.user'), $found->group->learners()->count()));
    }

    public function destroy(string $post): Response
    {
        $this->scope->post($post)->delete();

        return response()->noContent();
    }

    public function readers(string $post): JsonResponse
    {
        $found = TeacherPost::query()->where('institution_id', $this->scope->schoolId())
            ->whereIn('learner_group_id', $this->scope->groups()->select('learner_groups.id'))
            ->whereKey((int) $post)
            ->firstOrFail();
        $readIds = DB::table('teacher_post_reads')->where('teacher_post_id', $found->id)->pluck('learner_id');
        $students = $found->group->learners()->orderBy('name')->get();

        return $this->json('teacher-post-readers', $found->id, [
            'read' => $students->whereIn('id', $readIds)->map(fn ($student): array => ['id' => $student->id, 'name' => $student->name])->values()->all(),
            'unread' => $students->whereNotIn('id', $readIds)->map(fn ($student): array => ['id' => $student->id, 'name' => $student->name])->values()->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(TeacherPost $post, int $audience): array
    {
        return [
            'group_id' => $post->learner_group_id,
            'author_name' => $post->author?->user?->name,
            'body' => $post->body,
            'type' => $post->type,
            'to_guardians' => $post->to_guardians,
            'created_at' => $post->created_at?->toIso8601String(),
            'read_count' => DB::table('teacher_post_reads')->where('teacher_post_id', $post->id)->count(),
            'audience_count' => $audience,
        ];
    }
}
