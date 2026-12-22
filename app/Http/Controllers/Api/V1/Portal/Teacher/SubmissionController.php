<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\TeacherSubmission;
use App\Models\TeacherUpload;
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
            ->with(['learner:id,name', 'group:id,name', 'item'])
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
            'type' => $submission->type,
            'group_name' => $submission->group?->name,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'status' => $submission->status,
            'attempt' => $submission->attempt,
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
