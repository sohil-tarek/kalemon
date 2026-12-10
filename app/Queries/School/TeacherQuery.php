<?php

namespace App\Queries\School;

use App\Enums\InstitutionRole;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The teachers of one school with what the teachers page shows (no N+1), plus its counters.
 */
class TeacherQuery
{
    /**
     * @return Builder<InstitutionMember>
     */
    public function base(Institution $school): Builder
    {
        return InstitutionMember::query()
            ->where('institution_members.institution_id', $school->id)
            ->where('institution_members.role', InstitutionRole::Teacher)
            ->with(['user:id,name,gender,email,last_active_at', 'courses:id,name', 'groups:id,name'])
            ->withCount('groups');
    }

    /**
     * @param  Builder<InstitutionMember>  $query
     */
    public function search(Builder $query, string $term): void
    {
        $like = '%'.trim($term).'%';

        $query->whereHas('user', fn (Builder $user) => $user->where(fn (Builder $inner) => $inner->whereLike('name', $like)->orWhereLike('email', $like)));
    }

    /**
     * all, no_groups, supervisors, pending_grading
     *
     * @param  Builder<InstitutionMember>  $query
     */
    public function segment(Builder $query, string $segment): void
    {
        match ($segment) {
            'no_groups' => $query->whereDoesntHave('groups'),
            'supervisors' => $query->where('is_supervisor', true),
            'pending_grading' => $query->where('pending_grading_count', '>', 0),
            default => null,
        };
    }

    /**
     * @param  Builder<InstitutionMember>  $query
     */
    public function addedThisWeek(Builder $query): void
    {
        $query->where('institution_members.created_at', '>=', now()->subDays(7));
    }

    /**
     * @param  Builder<InstitutionMember>  $query
     */
    public function sortByName(Builder $query, bool $descending): void
    {
        $query->orderBy(User::query()->select('name')->whereColumn('users.id', 'institution_members.user_id'), $descending ? 'desc' : 'asc');
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(Institution $school): array
    {
        $teachers = fn (): Builder => InstitutionMember::query()
            ->where('institution_id', $school->id)
            ->where('role', InstitutionRole::Teacher);

        $noGroups = $teachers()->whereDoesntHave('groups');
        $added = $teachers();
        $this->addedThisWeek($added);

        return [
            'total' => $teachers()->count(),
            'seats' => $this->seats($school),
            'no_groups' => [
                'count' => (clone $noGroups)->count(),
                'sample_names' => $noGroups->with('user:id,name')->orderBy('id')->limit(3)->get()->map(fn (InstitutionMember $m): ?string => $m->user?->name)->filter()->values()->all(),
            ],
            'pending_grading_total' => (int) $teachers()->sum('pending_grading_count'),
            'supervisors' => $teachers()->where('is_supervisor', true)->count(),
            'added_last_7_days' => $added->count(),
        ];
    }

    /**
     * @return array{used: int, limit: int, available: int}
     */
    public function seats(Institution $school): array
    {
        $used = $school->usedTeacherSeats();

        return ['used' => $used, 'limit' => $school->teacher_seats, 'available' => max(0, $school->teacher_seats - $used)];
    }
}
