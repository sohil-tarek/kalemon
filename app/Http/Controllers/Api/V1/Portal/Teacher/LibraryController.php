<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\TeacherGradingItem;
use App\Models\TeacherQuiz;
use App\Models\TeacherResource;
use App\Services\Assessment\SkillMastery;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class LibraryController extends Controller
{
    use TeacherJson;

    public function __construct(private TeacherScope $scope) {}

    public function quizzes(Request $request): JsonResponse
    {
        $rows = TeacherQuiz::query()->where('member_id', $this->scope->memberId())
            ->when($request->query('course_id'), fn ($query, $id) => $query->where('course_id', (int) $id))
            ->with('groups:id,name')->latest()->get()
            ->map(fn (TeacherQuiz $quiz): array => $this->row('teacher-quizzes', $quiz->id, $this->quizAttributes($quiz)))
            ->all();

        return $this->list($rows);
    }

    public function storeQuiz(Request $request): JsonResponse
    {
        $data = $this->quizData($request, true);
        $quiz = TeacherQuiz::query()->create([
            ...collect($data)->except('group_ids')->all(),
            'institution_id' => $this->scope->schoolId(),
            'member_id' => $this->scope->memberId(),
            'published' => false,
        ]);
        $quiz->groups()->sync($this->ownGroupIds($data['group_ids'] ?? []));

        return $this->json('teacher-quizzes', $quiz->id, $this->quizAttributes($quiz->load('groups')), [], 201);
    }

    public function showQuiz(string $quiz): JsonResponse
    {
        $found = $this->quiz($quiz);

        return $this->json('teacher-quizzes', $found->id, $this->quizAttributes($found));
    }

    public function updateQuiz(Request $request, string $quiz): JsonResponse
    {
        $found = $this->quiz($quiz);
        $data = $this->quizData($request, false);
        $found->update(collect($data)->except('group_ids')->all());
        if (array_key_exists('group_ids', $data)) {
            $found->groups()->sync($this->ownGroupIds($data['group_ids']));
        }

        return $this->json('teacher-quizzes', $found->id, $this->quizAttributes($found->fresh('groups')));
    }

    public function destroyQuiz(string $quiz): Response
    {
        $this->quiz($quiz)->delete();

        return response()->noContent();
    }

    public function publishQuiz(string $quiz): JsonResponse
    {
        $found = $this->quiz($quiz);
        $found->update(['published' => true]);

        return $this->json('teacher-quizzes', $found->id, $this->quizAttributes($found->fresh('groups')));
    }

    public function unpublishQuiz(string $quiz): JsonResponse
    {
        $found = $this->quiz($quiz);
        $found->update(['published' => false]);

        return $this->json('teacher-quizzes', $found->id, $this->quizAttributes($found->fresh('groups')));
    }

    public function duplicateQuiz(string $quiz): JsonResponse
    {
        $found = $this->quiz($quiz);
        $copy = $found->replicate();
        $copy->title = $found->title.' (نسخة)';
        $copy->published = false;
        $copy->save();
        $copy->groups()->sync($found->groups()->pluck('learner_groups.id'));

        return $this->json('teacher-quizzes', $copy->id, $this->quizAttributes($copy->load('groups')), [], 201);
    }

    public function quizGroups(Request $request, string $quiz): JsonResponse
    {
        $found = $this->quiz($quiz);
        $ids = $request->validate(['group_ids' => ['required', 'array'], 'group_ids.*' => ['integer']])['group_ids'];
        $found->groups()->sync($this->ownGroupIds($ids));

        return $this->json('teacher-quizzes', $found->id, $this->quizAttributes($found->fresh('groups')));
    }

    public function gradingItems(): JsonResponse
    {
        $rows = TeacherGradingItem::query()->where('member_id', $this->scope->memberId())->with(['groups:id,name', 'criteria'])->latest()->get()
            ->map(fn (TeacherGradingItem $item): array => $this->row('teacher-grading-items', $item->id, $this->itemAttributes($item)))
            ->all();

        return $this->list($rows);
    }

    public function storeGradingItem(Request $request): JsonResponse
    {
        $data = $this->itemData($request, true);
        $item = TeacherGradingItem::query()->create([
            ...collect($data)->except(['criteria', 'group_ids'])->all(),
            'institution_id' => $this->scope->schoolId(),
            'member_id' => $this->scope->memberId(),
            'published' => (bool) ($data['published'] ?? false),
        ]);
        $this->syncCriteria($item, $data['criteria'] ?? []);
        $item->groups()->sync($this->ownGroupIds($data['group_ids'] ?? []));

        return $this->json('teacher-grading-items', $item->id, $this->itemAttributes($item->load(['groups', 'criteria'])), [], 201);
    }

    public function updateGradingItem(Request $request, string $item): JsonResponse
    {
        $found = $this->gradingItem($item);
        $data = $this->itemData($request, false);
        $found->update(collect($data)->except(['criteria', 'group_ids'])->all());
        if (isset($data['criteria'])) {
            $found->criteria()->delete();
            $this->syncCriteria($found, $data['criteria']);
        }
        if (isset($data['group_ids'])) {
            $found->groups()->sync($this->ownGroupIds($data['group_ids']));
        }

        return $this->json('teacher-grading-items', $found->id, $this->itemAttributes($found->fresh(['groups', 'criteria'])));
    }

    public function destroyGradingItem(string $item): Response
    {
        $found = $this->gradingItem($item);
        if ($found->submissions()->exists()) {
            throw BusinessRuleException::make('GRADING_ITEM_HAS_SUBMISSIONS', 409);
        }
        $found->delete();

        return response()->noContent();
    }

    public function publishGradingItem(string $item): JsonResponse
    {
        $found = $this->gradingItem($item);
        $found->update(['published' => true]);

        return $this->json('teacher-grading-items', $found->id, $this->itemAttributes($found->fresh(['groups', 'criteria'])));
    }

    public function unpublishGradingItem(string $item): JsonResponse
    {
        $found = $this->gradingItem($item);
        $found->update(['published' => false]);

        return $this->json('teacher-grading-items', $found->id, $this->itemAttributes($found->fresh(['groups', 'criteria'])));
    }

    public function resources(): JsonResponse
    {
        $rows = TeacherResource::query()->where('member_id', $this->scope->memberId())->with('groups:id,name')->latest()->get()
            ->map(fn (TeacherResource $resource): array => $this->row('teacher-resources', $resource->id, $this->resourceAttributes($resource)))
            ->all();

        return $this->list($rows);
    }

    public function storeResource(Request $request): JsonResponse
    {
        $data = $this->resourceData($request, true);
        $resource = TeacherResource::query()->create([
            ...collect($data)->except('group_ids')->all(),
            'institution_id' => $this->scope->schoolId(),
            'member_id' => $this->scope->memberId(),
            'published' => (bool) ($data['published'] ?? false),
            'school_library' => 'none',
        ]);
        $resource->groups()->sync($this->ownGroupIds($data['group_ids'] ?? []));

        return $this->json('teacher-resources', $resource->id, $this->resourceAttributes($resource->load('groups')), [], 201);
    }

    public function updateResource(Request $request, string $resource): JsonResponse
    {
        $found = $this->resource($resource);
        $data = $this->resourceData($request, false);
        $found->update(collect($data)->except('group_ids')->all());
        if (isset($data['group_ids'])) {
            $found->groups()->sync($this->ownGroupIds($data['group_ids']));
        }

        return $this->json('teacher-resources', $found->id, $this->resourceAttributes($found->fresh('groups')));
    }

    public function destroyResource(string $resource): Response
    {
        $this->resource($resource)->delete();

        return response()->noContent();
    }

    public function publishResource(string $resource): JsonResponse
    {
        $found = $this->resource($resource);
        $found->update(['published' => true]);

        return $this->json('teacher-resources', $found->id, $this->resourceAttributes($found->fresh('groups')));
    }

    public function unpublishResource(string $resource): JsonResponse
    {
        $found = $this->resource($resource);
        $found->update(['published' => false]);

        return $this->json('teacher-resources', $found->id, $this->resourceAttributes($found->fresh('groups')));
    }

    public function shareResource(string $resource): JsonResponse
    {
        $found = $this->resource($resource);
        $found->update(['school_library' => 'pending']);

        return $this->json('teacher-resources', $found->id, $this->resourceAttributes($found->fresh('groups')));
    }

    public function unshareResource(string $resource): JsonResponse
    {
        $found = $this->resource($resource);
        $found->update(['school_library' => 'none']);

        return $this->json('teacher-resources', $found->id, $this->resourceAttributes($found->fresh('groups')));
    }

    public function schoolLibrary(): JsonResponse
    {
        $rows = TeacherResource::query()->where('institution_id', $this->scope->schoolId())
            ->whereIn('school_library', ['pending', 'approved'])
            ->with(['groups:id,name', 'owner.user:id,name'])
            ->latest()->get()
            ->map(fn (TeacherResource $resource): array => $this->row('teacher-resources', $resource->id, [
                ...$this->resourceAttributes($resource),
                'shared_by' => $resource->member_id === $this->scope->memberId() ? 'أنت' : $resource->owner?->user?->name,
            ]))->all();

        return $this->list($rows);
    }

    public function adopt(Request $request, string $resource): JsonResponse
    {
        $source = TeacherResource::query()->where('institution_id', $this->scope->schoolId())->where('school_library', 'approved')->findOrFail((int) $resource);
        $ids = $request->validate(['group_ids' => ['required', 'array'], 'group_ids.*' => ['integer']])['group_ids'];
        $copy = $source->replicate();
        $copy->member_id = $this->scope->memberId();
        $copy->school_library = 'none';
        $copy->published = false;
        $copy->save();
        $copy->groups()->sync($this->ownGroupIds($ids));

        return $this->json('teacher-resources', $copy->id, $this->resourceAttributes($copy->load('groups')), [], 201);
    }

    private function quiz(string $id): TeacherQuiz
    {
        return TeacherQuiz::query()->where('member_id', $this->scope->memberId())->with('groups')->findOrFail((int) $id);
    }

    private function gradingItem(string $id): TeacherGradingItem
    {
        return TeacherGradingItem::query()->where('member_id', $this->scope->memberId())->findOrFail((int) $id);
    }

    private function resource(string $id): TeacherResource
    {
        return TeacherResource::query()->where('member_id', $this->scope->memberId())->findOrFail((int) $id);
    }

    /**
     * @param  list<int|string>  $ids
     * @return list<int>
     */
    private function ownGroupIds(array $ids): array
    {
        $allowed = $this->scope->groups()->pluck('learner_groups.id');

        return collect($ids)->map(fn ($id): int => (int) $id)->filter(fn (int $id): bool => $allowed->contains($id))->values()->all();
    }

    /**
     * @param  list<string>  $labels
     */
    private function syncCriteria(TeacherGradingItem $item, array $labels): void
    {
        foreach (array_values($labels) as $index => $label) {
            $item->criteria()->create(['label' => $label, 'sort_order' => $index]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function quizData(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$required, 'string', 'max:190'],
            'kind' => [$required, Rule::in(['quiz', 'practice', 'bundle'])],
            'duration_min' => ['nullable', 'integer', 'min:1'],
            'course_id' => [$required, 'integer'],
            'lesson_id' => ['nullable', 'integer'],
            'questions' => ['sometimes', 'array'],
            'group_ids' => ['sometimes', 'array'],
            'closes_at' => ['nullable', 'date'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function itemData(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$required, 'string', 'max:190'],
            'prompt' => ['nullable', 'string'],
            'course_id' => [$required, 'integer'],
            'lesson_id' => [$creating ? 'required' : 'sometimes', 'integer'],
            'response_types' => [$required, 'array', 'min:1'],
            'response_types.*' => [Rule::in(['audio', 'text', 'image', 'handwriting'])],
            'limits' => ['sometimes', 'array'],
            'grading_mode' => [$required, Rule::in(['skill_scale', 'accept_retry', 'score_10'])],
            'criteria' => ['sometimes', 'array'],
            'criteria.*' => ['string', 'max:190'],
            'max_attempts' => ['sometimes', 'integer', 'min:1', 'max:8'],
            'counts_toward_mastery' => ['sometimes', 'boolean'],
            'skill' => ['nullable', Rule::in(SkillMastery::SKILLS)],
            'after_item_id' => ['nullable', 'string'],
            'group_ids' => [$creating ? 'required' : 'sometimes', 'array', 'min:1'],
            'published' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function resourceData(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$required, 'string', 'max:190'],
            'kind' => [$required, Rule::in(['video', 'pdf', 'link'])],
            'url' => ['nullable', 'string', 'max:500'],
            'upload_id' => ['nullable', 'integer'],
            'course_id' => ['nullable', 'integer'],
            'lesson_id' => ['nullable', 'integer'],
            'group_ids' => ['sometimes', 'array'],
            'published' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function quizAttributes(TeacherQuiz $quiz): array
    {
        return [
            'title' => $quiz->title,
            'kind' => $quiz->kind,
            'duration_min' => $quiz->duration_min,
            'question_count' => count($quiz->questions ?? []),
            'course_id' => $quiz->course_id,
            'lesson_id' => $quiz->lesson_id,
            'published' => $quiz->published,
            'closes_at' => $quiz->closes_at?->toIso8601String(),
            'groups' => $quiz->groups->map(fn ($group): array => ['id' => $group->id, 'name' => $group->name])->all(),
            'questions' => $quiz->questions,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function itemAttributes(TeacherGradingItem $item): array
    {
        return [
            'title' => $item->title,
            'prompt' => $item->prompt,
            'course_id' => $item->course_id,
            'lesson_id' => $item->lesson_id,
            'response_types' => $item->response_types,
            'grading_mode' => $item->grading_mode,
            'criteria' => $item->criteria->map(fn ($criterion): array => ['id' => (string) $criterion->id, 'label' => $criterion->label])->all(),
            'max_attempts' => $item->max_attempts,
            'counts_toward_mastery' => $item->counts_toward_mastery,
            'skill' => $item->skill,
            'published' => $item->published,
            'pending_count' => $item->submissions()->where('status', 'pending')->count(),
            'groups' => $item->groups->map(fn ($group): array => ['id' => $group->id, 'name' => $group->name])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resourceAttributes(TeacherResource $resource): array
    {
        return [
            'title' => $resource->title,
            'kind' => $resource->kind,
            'url' => $resource->url,
            'course_id' => $resource->course_id,
            'lesson_id' => $resource->lesson_id,
            'published' => $resource->published,
            'school_library' => $resource->school_library,
            'groups' => $resource->groups->map(fn ($group): array => ['id' => $group->id, 'name' => $group->name])->all(),
        ];
    }
}
