<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Http\Controllers\Controller;
use App\Models\TeacherMessageTemplate;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MessageTemplateController extends Controller
{
    use TeacherJson;

    public function __construct(private TeacherScope $scope) {}

    public function index(): JsonResponse
    {
        $rows = TeacherMessageTemplate::query()->where('member_id', $this->scope->memberId())->latest()->get()
            ->map(fn (TeacherMessageTemplate $template): array => $this->row('teacher-message-templates', $template->id, [
                'title' => $template->title,
                'body' => $template->body,
            ]))->all();

        return $this->list($rows);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:4000'],
        ]);
        $template = TeacherMessageTemplate::query()->create([
            ...$data,
            'institution_id' => $this->scope->schoolId(),
            'member_id' => $this->scope->memberId(),
        ]);

        return $this->json('teacher-message-templates', $template->id, $data, [], 201);
    }

    public function update(Request $request, string $template): JsonResponse
    {
        $found = $this->find($template);
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:120'],
            'body' => ['sometimes', 'string', 'max:4000'],
        ]);
        $found->update($data);

        return $this->json('teacher-message-templates', $found->id, [
            'title' => $found->title,
            'body' => $found->body,
        ]);
    }

    public function destroy(string $template): Response
    {
        $this->find($template)->delete();

        return response()->noContent();
    }

    private function find(string $id): TeacherMessageTemplate
    {
        return TeacherMessageTemplate::query()->where('member_id', $this->scope->memberId())->findOrFail((int) $id);
    }
}
