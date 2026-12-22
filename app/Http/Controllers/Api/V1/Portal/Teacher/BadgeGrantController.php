<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Enums\BadgeStatus;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Badge;
use App\Models\BadgeAward;
use App\Models\Learner;
use App\Models\SchoolBadge;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class BadgeGrantController extends Controller
{
    use TeacherJson;

    public function __construct(private TeacherScope $scope) {}

    public function index(Request $request): JsonResponse
    {
        $groupIds = $this->scope->groups()->pluck('learner_groups.id');
        $studentIds = DB::table('learner_group_learner')->whereIn('learner_group_id', $groupIds)->pluck('learner_id');
        $page = BadgeAward::query()
            ->where('awarded_by', $request->user()->id)
            ->whereIn('learner_id', $studentIds)
            ->whereNull('revoked_at')
            ->with(['learner:id,name', 'badge:id,name_ar'])
            ->latest('awarded_at')
            ->paginate(20);

        $rows = collect($page->items())->map(fn (BadgeAward $award): array => $this->row('badge-grants', $award->id, $this->attributes($award)))->all();

        return $this->list($rows, [
            'page' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'badge_id' => ['required', 'string'],
            'student_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:480'],
        ]);

        $student = Learner::query()->where('institution_id', $this->scope->schoolId())->findOrFail($data['student_id']);
        $group = $this->scope->groups()->whereHas('learners', fn ($query) => $query->where('learners.id', $student->id))->first();
        if ($group === null) {
            throw BusinessRuleException::make('NOT_YOUR_STUDENT', 403);
        }

        [$badgeId, $schoolBadgeId, $name] = $this->resolveBadge($data['badge_id']);
        $exists = BadgeAward::query()
            ->where('learner_id', $student->id)
            ->whereNull('revoked_at')
            ->when($badgeId !== null, fn ($query) => $query->where('badge_id', $badgeId))
            ->when($schoolBadgeId !== null, fn ($query) => $query->where('school_badge_id', $schoolBadgeId))
            ->exists();
        if ($exists) {
            throw BusinessRuleException::make('BADGE_ALREADY_GRANTED', 409);
        }

        $award = BadgeAward::query()->create([
            'badge_id' => $badgeId,
            'school_badge_id' => $schoolBadgeId,
            'learner_id' => $student->id,
            'learner_group_id' => $group->id,
            'awarded_by' => $request->user()->id,
            'reason' => $data['reason'],
            'awarded_at' => now(),
            'revocable_until' => now()->addDay()->endOfDay(),
        ]);
        $award->setRelation('learner', $student);

        return $this->json('badge-grants', $award->id, $this->attributes($award, $name), [], 201);
    }

    public function destroy(Request $request, string $grant): Response
    {
        $award = BadgeAward::query()->where('awarded_by', $request->user()->id)->whereKey((int) $grant)->firstOrFail();
        if ($award->revocable_until === null || now()->gt($award->revocable_until)) {
            throw BusinessRuleException::make('BADGE_REVOKE_CLOSED', 409);
        }
        $award->delete();

        return response()->noContent();
    }

    /**
     * @return array{0: int|null, 1: int|null, 2: string}
     */
    private function resolveBadge(string $badgeId): array
    {
        if (preg_match('/^p(\d+)$/', $badgeId, $match) === 1) {
            $badge = Badge::query()->findOrFail((int) $match[1]);
            if (! $badge->canBeAwarded() || $badge->status !== BadgeStatus::Active) {
                throw BusinessRuleException::make('BADGE_NOT_APPROVED', 409);
            }
            $stopped = DB::table('school_badge_stops')->where('institution_id', $this->scope->schoolId())->where('badge_id', $badge->id)->exists();
            if ($stopped) {
                throw BusinessRuleException::make('BADGE_NOT_APPROVED', 409);
            }

            return [$badge->id, null, $badge->name_ar];
        }

        if (preg_match('/^s(\d+)$/', $badgeId, $match) === 1) {
            $badge = SchoolBadge::query()->where('institution_id', $this->scope->schoolId())->findOrFail((int) $match[1]);
            if (! $badge->isUsable()) {
                throw BusinessRuleException::make('BADGE_NOT_APPROVED', 409);
            }

            return [null, $badge->id, $badge->name];
        }

        throw BusinessRuleException::make('BADGE_NOT_APPROVED', 422);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(BadgeAward $award, ?string $name = null): array
    {
        $badgeName = $name;
        if ($badgeName === null) {
            $badgeName = $award->badge?->name_ar ?? SchoolBadge::query()->find($award->school_badge_id)?->name;
        }
        $group = $award->learner_group_id === null ? null : $this->scope->groups()->whereKey($award->learner_group_id)->first();

        return [
            'badge_id' => $award->school_badge_id ? 's'.$award->school_badge_id : 'p'.$award->badge_id,
            'badge_name' => $badgeName,
            'student_id' => $award->learner_id,
            'student_name' => $award->learner?->name,
            'group_id' => $award->learner_group_id,
            'group_name' => $group?->name,
            'course_name' => $group?->course?->name,
            'reason' => $award->reason,
            'granted_at' => $award->awarded_at?->toIso8601String(),
            'revocable_until' => $award->revocable_until?->toIso8601String(),
            'can_revoke' => $award->revocable_until !== null && now()->lte($award->revocable_until),
        ];
    }
}
