<?php

namespace App\Queries\School;

use App\Enums\InstitutionRole;
use App\Enums\UserStatus;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The staff of one school (principal + coordinators, supervisors, administrators).
 */
class StaffQuery
{
    /**
     * @return Builder<InstitutionMember>
     */
    public function base(Institution $school): Builder
    {
        return InstitutionMember::query()
            ->where('institution_members.institution_id', $school->id)
            ->whereIn('institution_members.role', InstitutionRole::staff())
            ->with('user:id,name,gender,email,last_active_at');
    }

    /**
     * Name, email or role (by its label, e.g. «مشرف»).
     *
     * @param  Builder<InstitutionMember>  $query
     */
    public function search(Builder $query, string $term): void
    {
        $term = trim($term);
        $like = '%'.$term.'%';
        $roles = array_values(array_filter(InstitutionRole::staff(), fn (InstitutionRole $role): bool => $term !== ''
            && (str_contains(__('enums.institution_role.'.$role->value, [], 'ar'), $term)
                || str_contains(mb_strtolower(__('enums.institution_role.'.$role->value, [], 'en')), mb_strtolower($term))
                || str_contains($role->staffValue(), mb_strtolower($term)))));

        $query->where(fn (Builder $inner) => $inner
            ->whereHas('user', fn (Builder $user) => $user->where(fn (Builder $u) => $u->whereLike('name', $like)->orWhereLike('email', $like)))
            ->when($roles !== [], fn (Builder $q) => $q->orWhereIn('institution_members.role', $roles)));
    }

    /**
     * all, active, disabled, never
     *
     * @param  Builder<InstitutionMember>  $query
     */
    public function segment(Builder $query, string $segment): void
    {
        match ($segment) {
            'active' => $query->where('institution_members.status', '!=', UserStatus::Suspended)->whereHas('user', fn (Builder $u) => $u->whereNotNull('last_active_at')),
            'disabled' => $query->where('institution_members.status', UserStatus::Suspended),
            'never' => $query->where('institution_members.status', '!=', UserStatus::Suspended)->whereHas('user', fn (Builder $u) => $u->whereNull('last_active_at')),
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
     * Highest role first (principal, coordinator, …) unless descending is false.
     *
     * @param  Builder<InstitutionMember>  $query
     */
    public function sortByRole(Builder $query, bool $descending): void
    {
        $cases = collect(InstitutionRole::staff())->map(fn (InstitutionRole $r): string => "WHEN '{$r->value}' THEN {$r->rank()}")->implode(' ');
        $query->orderByRaw("CASE institution_members.role {$cases} ELSE 0 END ".($descending ? 'asc' : 'desc'));
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(Institution $school): array
    {
        $staff = fn (): Builder => InstitutionMember::query()->where('institution_id', $school->id)->whereIn('role', InstitutionRole::staff());
        $count = function (string $segment) use ($staff): int {
            $query = $staff();
            $this->segment($query, $segment);

            return $query->count();
        };
        $full = $staff()->where('has_all_permissions', true)->with('user:id,name')->orderBy('id')->get();
        $added = $staff();
        $this->addedThisWeek($added);
        $used = $school->usedStaffSeats();

        return [
            'total' => $staff()->count(),
            'distinct_roles' => $staff()->distinct()->count('role'),
            'active' => $count('active'),
            'disabled' => $count('disabled'),
            'never_logged_in' => $count('never'),
            'full_permissions' => $full->count(),
            'full_permission_names' => $full->map(fn (InstitutionMember $m): ?string => $m->user?->name)->filter()->values()->all(),
            'added_last_7_days' => $added->count(),
            'seats' => ['used' => $used, 'limit' => $school->staff_seats, 'available' => max(0, $school->staff_seats - $used)],
        ];
    }

    /**
     * Active accounts with all permissions in the school (for the "last one" rule).
     */
    public function activeFullPermissions(Institution $school): int
    {
        return $this->base($school)->where('has_all_permissions', true)->where('institution_members.status', UserStatus::Active)->count();
    }
}
