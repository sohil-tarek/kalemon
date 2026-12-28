<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\LearnerGroup;
use App\Models\TeacherGradingItem;
use App\Models\TeacherSubmission;
use App\Models\TeacherUpload;
use App\Services\Assessment\SkillMastery;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SubmissionController extends Controller
{
    use TeacherJson;

    public function __construct(private TeacherScope $scope) {}

    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status', 'pending');
        $rows = $this->query()
            ->when(in_array($status, ['pending', 'graded', 'supervisor'], true), function ($query) use ($status): void {
                $query->where('status', $status === 'supervisor' ? 'supervisor_review' : $status);
            })
            ->when($request->query('group_id'), fn ($query, $id) => $query->where('learner_group_id', (int) $id))
            ->when($request->query('type'), fn ($query, $type) => $query->where('type', $type))
            ->with(['learner:id,name', 'group:id,name,course_id', 'group.course:id,name', 'item'])
            ->latest('submitted_at')
            ->get()
            ->map(fn (TeacherSubmission $submission): array => $this->row('teacher-submissions', $submission->id, $this->summary($submission)))
            ->all();

        return $this->list($rows, [
            'counts' => [
                'pending' => $this->query()->where('status', 'pending')->count(),
                'graded' => $this->query()->where('status', 'graded')->count(),
                'supervisor' => $this->query()->where('status', 'supervisor_review')->count(),
            ],
        ]);
    }

    public function pendingCount(): JsonResponse
    {
        return $this->json('teacher-submission-count', 'pending', [
            'count' => $this->query()->where('status', 'pending')->count(),
        ]);
    }

    public function samples(): JsonResponse
    {
        $group = $this->scope->groups()->with(['learners', 'course'])->whereHas('learners')->orderBy('id')->first();
        if ($group === null) {
            throw BusinessRuleException::make('NO_GROUP_STUDENTS', 422);
        }

        $student = $group->learners->sortBy('id')->first();
        $item = $this->sampleItem($group);
        $created = 0;

        foreach ($this->sampleRows($item, $student->id, $group->id) as $row) {
            $exists = TeacherSubmission::query()
                ->where('grading_item_id', $item->id)
                ->where('learner_id', $student->id)
                ->where('type', $row['type'])
                ->where('status', $row['status'])
                ->where('body', $row['body'])
                ->exists();
            if ($exists) {
                continue;
            }

            TeacherSubmission::query()->create($row);
            $created++;
        }

        $rows = $this->query()
            ->where('grading_item_id', $item->id)
            ->with(['learner:id,name', 'group:id,name,course_id', 'group.course:id,name', 'item'])
            ->latest('submitted_at')
            ->get()
            ->map(fn (TeacherSubmission $submission): array => $this->row('teacher-submissions', $submission->id, $this->summary($submission)))
            ->all();

        return $this->list($rows, [
            'created' => $created,
            'counts' => [
                'pending' => $this->query()->where('status', 'pending')->count(),
                'graded' => $this->query()->where('status', 'graded')->count(),
                'supervisor' => $this->query()->where('status', 'supervisor_review')->count(),
            ],
        ], $created > 0 ? 201 : 200);
    }

    public function show(string $submission): JsonResponse
    {
        $found = $this->find($submission);

        return $this->json('teacher-submissions', $found->id, $this->detail($found));
    }

    public function grade(Request $request, string $submission): JsonResponse
    {
        $found = $this->find($submission);
        $data = $request->validate([
            'criteria_met' => ['present', 'array'],
            'criteria_met.*' => ['string'],
            'annotations' => ['sometimes', 'array'],
            'comment_text' => ['nullable', 'string', 'max:2000'],
            'comment_audio_upload_id' => ['nullable', 'integer'],
            'next_activity_id' => ['nullable', 'string', 'max:40'],
        ]);

        $criteria = $found->item->criteria;
        $met = collect($data['criteria_met'])->map(fn ($id): string => (string) $id);
        $total = $criteria->count();
        $metCount = $criteria->filter(fn ($criterion): bool => $met->contains((string) $criterion->id))->count();
        $verdict = $total > 0 && $metCount === $total ? 'mastered' : ($total > 0 && $metCount === $total - 1 ? 'near_mastery' : 'needs_practice');
        $audioUrl = null;
        if (! empty($data['comment_audio_upload_id'])) {
            $upload = TeacherUpload::query()->where('member_id', $this->scope->memberId())->findOrFail((int) $data['comment_audio_upload_id']);
            $audioUrl = Storage::disk(config('kalemon.media.disk'))->url($upload->path);
        }

        $found->update([
            'status' => 'graded',
            'graded_at' => now(),
            'graded_by' => $request->user()->id,
            'grade' => [
                'criteria_met' => $met->values()->all(),
                'verdict' => $verdict,
                'counts_toward_mastery' => $found->item->counts_toward_mastery && $verdict === 'mastered',
                'annotations' => $data['annotations'] ?? [],
                'comment_text' => $data['comment_text'] ?? null,
                'comment_audio_url' => $audioUrl,
                'next_activity_id' => $data['next_activity_id'] ?? null,
                'graded_at' => now()->toIso8601String(),
            ],
        ]);

        app(SkillMastery::class)->refresh($found->learner, $found->item->course_id);

        $next = $this->query()->where('status', 'pending')->where('id', '!=', $found->id)->oldest('submitted_at')->value('id');

        return $this->json('teacher-submissions', $found->id, [
            'verdict' => $verdict,
            'counts_toward_mastery' => $found->item->counts_toward_mastery && $verdict === 'mastered',
            'next_submission_id' => $next,
            'grade' => $found->fresh()->grade,
        ]);
    }

    public function reopen(string $submission): JsonResponse
    {
        $found = $this->find($submission);
        if ($found->attempt >= $found->item->max_attempts) {
            throw BusinessRuleException::make('SUBMISSION_ATTEMPTS_EXHAUSTED', 409, ['max' => $found->item->max_attempts]);
        }
        $found->update([
            'attempt' => $found->attempt + 1,
            'status' => 'pending',
            'submitted_at' => null,
        ]);
        app(SkillMastery::class)->refresh($found->learner, $found->item->course_id);

        return $this->json('teacher-submissions', $found->id, $this->detail($found->fresh(['learner', 'group', 'item.criteria'])));
    }

    public function report(string $submission): JsonResponse
    {
        $grading = $this->query()->whereKey((int) $submission)->first();
        if ($grading !== null) {
            return $this->json('teacher-submissions', $grading->id, $this->detail($grading));
        }

        return app(GroupController::class)->submissionReport($submission);
    }

    private function query()
    {
        return TeacherSubmission::query()
            ->where('institution_id', $this->scope->schoolId())
            ->whereIn('learner_group_id', $this->scope->groups()->select('learner_groups.id'));
    }

    private function find(string $id): TeacherSubmission
    {
        return $this->query()->with(['learner', 'group.course', 'item.criteria'])->whereKey((int) $id)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(TeacherSubmission $submission): array
    {
        return [
            'student_name' => $submission->learner?->name,
            'task' => $submission->item?->title,
            'title' => $submission->item?->title,
            'item_title' => $submission->item?->title,
            'type' => $submission->type,
            'response_type' => $submission->type,
            'kind' => $submission->type === 'audio' ? 'recording' : 'writing',
            'group_id' => $submission->learner_group_id,
            'group_name' => $submission->group?->name,
            'course_name' => $submission->group?->course?->name,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'status' => $submission->status,
            'attempt' => $submission->attempt,
        ];
    }

    private function sampleItem(LearnerGroup $group): TeacherGradingItem
    {
        $existing = TeacherGradingItem::query()
            ->where('member_id', $this->scope->memberId())
            ->where('title', 'شجرة أسرتي')
            ->whereHas('groups', fn ($query) => $query->where('learner_groups.id', $group->id))
            ->with('criteria')
            ->first();

        if ($existing !== null) {
            if ($existing->criteria->isEmpty()) {
                $existing->criteria()->createMany([
                    ['label' => 'جملة كاملة عن الأسرة', 'sort_order' => 0],
                    ['label' => 'الإملاء سليم', 'sort_order' => 1],
                    ['label' => 'يستخدم كلمة من الدرس', 'sort_order' => 2],
                ]);
            }
            if (! $existing->published) {
                $existing->update(['published' => true]);
            }

            return $existing->fresh('criteria');
        }

        $item = TeacherGradingItem::query()->create([
            'institution_id' => $this->scope->schoolId(),
            'member_id' => $this->scope->memberId(),
            'course_id' => $group->course_id,
            'lesson_id' => null,
            'title' => 'شجرة أسرتي',
            'prompt' => 'اكتب عن أسرتك في جملتين',
            'response_types' => ['text', 'audio'],
            'grading_mode' => 'skill_scale',
            'max_attempts' => 8,
            'counts_toward_mastery' => true,
            'published' => true,
        ]);
        $item->groups()->sync([$group->id]);
        $item->criteria()->createMany([
            ['label' => 'جملة كاملة عن الأسرة', 'sort_order' => 0],
            ['label' => 'الإملاء سليم', 'sort_order' => 1],
            ['label' => 'يستخدم كلمة من الدرس', 'sort_order' => 2],
        ]);

        return $item->fresh('criteria');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sampleRows(TeacherGradingItem $item, int $learnerId, int $groupId): array
    {
        $base = [
            'institution_id' => $this->scope->schoolId(),
            'grading_item_id' => $item->id,
            'learner_id' => $learnerId,
            'learner_group_id' => $groupId,
            'attempt' => 1,
        ];

        return [
            [
                ...$base,
                'type' => 'text',
                'status' => 'pending',
                'body' => 'هذه أسرتي. أبي وأمي وأخي.',
                'submitted_at' => now()->subHours(5),
            ],
            [
                ...$base,
                'type' => 'audio',
                'status' => 'pending',
                'body' => 'تسجيل تجريبي: هذه أسرتي.',
                'audio_url' => 'https://upload.wikimedia.org/wikipedia/commons/c/c8/Example.ogg',
                'duration_sec' => 12,
                'submitted_at' => now()->subHours(2),
            ],
            [
                ...$base,
                'type' => 'text',
                'status' => 'graded',
                'body' => 'أسرتي صغيرة وأنا أحبها.',
                'submitted_at' => now()->subDay(),
                'graded_at' => now()->subHours(20),
                'grade' => [
                    'criteria_met' => $item->criteria->pluck('id')->map(fn ($id): string => (string) $id)->all(),
                    'verdict' => 'mastered',
                    'counts_toward_mastery' => true,
                    'comment_text' => 'أحسنت',
                    'graded_at' => now()->subHours(20)->toIso8601String(),
                ],
            ],
            [
                ...$base,
                'type' => 'text',
                'status' => 'supervisor_review',
                'body' => 'عندي أم وأب.',
                'submitted_at' => now()->subHours(8),
                'grade' => [
                    'criteria_met' => [],
                    'verdict' => 'needs_practice',
                    'counts_toward_mastery' => false,
                    'comment_text' => 'يحتاج مراجعة المشرف',
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(TeacherSubmission $submission): array
    {
        $submission->loadMissing(['learner', 'group.course', 'item.criteria']);

        return [
            ...$this->summary($submission),
            'body' => $submission->body,
            'audio_url' => $submission->audio_url,
            'max_attempts' => $submission->item?->max_attempts,
            'item' => [
                'id' => $submission->item?->id,
                'title' => $submission->item?->title,
                'prompt' => $submission->item?->prompt,
                'grading_mode' => $submission->item?->grading_mode,
                'counts_toward_mastery' => $submission->item?->counts_toward_mastery,
                'criteria' => $submission->item?->criteria->map(fn ($criterion): array => [
                    'id' => (string) $criterion->id,
                    'label' => $criterion->label,
                ])->all(),
            ],
            'grade' => $submission->grade,
        ];
    }
}
