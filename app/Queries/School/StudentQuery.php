<?php

namespace App\Queries\School;

use App\Enums\TeachingMode;
use App\Models\Institution;
use App\Models\Learner;
use App\Services\Portal\SchoolCalendar;
use App\Services\Portal\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The students of one school, with what the students page shows (no N+1), plus its counters.
 */
class StudentQuery
{
    public const SEGMENTS = ['all', 'class', 'hybrid', 'self', 'no_group', 'no_parent', 'never', 'active_today', 'active_week'];

    /**
     * @return Builder<Learner>
     */
    public function base(Institution $school): Builder
    {
        return Learner::query()
            ->where('institution_id', $school->id)
            ->with([
                'user:id,email,last_active_at,status',
                'groups:id,name,course_id,teaching_mode',
                'groups.course:id,name',
                'guardianLinks.guardian:id,name,status,email_verified_at',
                'guardianLinks.guardian.guardianSchools:id,guardian_id,institution_id,status',
                'guardian:id,name',
            ]);
    }

    /**
     * @param  Builder<Learner>  $query
     */
    public function search(Builder $query, string $term): void
    {
        $like = '%'.trim($term).'%';

        $query->where(fn (Builder $inner) => $inner
            ->whereLike('learners.name', $like)
            ->orWhereHas('user', fn (Builder $user) => $user->whereLike('email', $like))
            ->orWhereHas('groups', fn (Builder $group) => $group->whereLike('learner_groups.name', $like)));
    }

    /**
     * @param  Builder<Learner>  $query
     */
    public function segment(Builder $query, string $segment): void
    {
        match ($segment) {
            'class', 'hybrid', 'self' => $query->whereHas('groups', fn (Builder $group) => $group->where('teaching_mode', TeachingMode::fromPortal($segment))),
            'no_group' => $query->whereDoesntHave('groups'),
            'no_parent' => $this->withoutParent($query),
            'never' => $query->where(fn (Builder $inner) => $inner->whereNull('user_id')->orWhereHas('user', fn (Builder $user) => $user->whereNull('last_active_at'))),
            // From the dashboard cards: used the platform today / in the last 7 days (school timezone).
            'active_today', 'active_week' => $query->whereIn('learners.id', DB::table('learner_activity_days')
                ->where('day', '>=', SchoolCalendar::today(app(SchoolContext::class)->school())->subDays($segment === 'active_today' ? 0 : 6)->toDateString())
                ->select('learner_id')),
            default => null,
        };
    }

    /**
     * @param  Builder<Learner>  $query
     */
    public function addedThisWeek(Builder $query): void
    {
        $query->where('learners.created_at', '>=', now()->subDays(7));
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(Institution $school): array
    {
        $students = fn (): Builder => Learner::query()->where('institution_id', $school->id);
        $total = $students()->count();
        $pct = fn (int $count): int => $total === 0 ? 0 : (int) round($count * 100 / $total);

        $byMode = [];
        foreach (['class', 'hybrid', 'self'] as $mode) {
            $query = $students();
            $this->segment($query, $mode);
            $byMode[$mode] = $query->count();
        }

        $noGroup = $students();
        $this->segment($noGroup, 'no_group');
        $noParent = $students();
        $this->withoutParent($noParent);
        $never = $students();
        $this->segment($never, 'never');
        $added = $students();
        $this->addedThisWeek($added);

        $noParentCount = $noParent->count();

        return [
            'total' => $total,
            'added_last_7_days' => $added->count(),
            'by_mode' => $byMode,
            'by_mode_pct' => array_map($pct, $byMode),
            'no_group' => $noGroup->count(),
            'no_parent' => $noParentCount,
            'no_parent_pct' => $pct($noParentCount),
            'never_logged_in' => $never->count(),
            'seats' => ['total' => $school->student_seats, 'used' => $school->usedStudentSeats()],
        ];
    }

    /**
     * @param  Builder<Learner>  $query
     */
    private function withoutParent(Builder $query): void
    {
        $query->whereNull('guardian_id')->whereDoesntHave('guardianLinks');
    }
}
