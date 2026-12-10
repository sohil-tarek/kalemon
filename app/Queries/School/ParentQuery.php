<?php

namespace App\Queries\School;

use App\Models\Institution;
use App\Models\InstitutionGuardian;
use App\Models\Learner;
use App\Services\Portal\ParentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The guardians on one school's parents list, with their children in that school.
 */
class ParentQuery
{
    /**
     * @return Builder<InstitutionGuardian>
     */
    public function base(Institution $school): Builder
    {
        return InstitutionGuardian::query()
            ->select('institution_guardians.*')
            ->join('users', 'users.id', '=', 'institution_guardians.guardian_id')
            ->where('institution_guardians.institution_id', $school->id)
            ->with(['guardian:id,name,email,status,email_verified_at,last_active_at']);
    }

    /**
     * Children of each guardian in this school, keyed by guardian id: [{student_id, student_name, link_status}].
     *
     * @param  list<int>  $guardianIds
     * @return array<int, list<array{student_id: int, student_name: string, link_status: string}>>
     */
    public function children(Institution $school, array $guardianIds): array
    {
        if ($guardianIds === []) {
            return [];
        }

        $links = DB::table('learner_guardians')
            ->join('learners', 'learners.id', '=', 'learner_guardians.learner_id')
            ->where('learners.institution_id', $school->id)
            ->whereIn('learner_guardians.guardian_id', $guardianIds)
            ->orderBy('learners.name')
            ->get(['learner_guardians.guardian_id', 'learners.id', 'learners.name', 'learner_guardians.status']);

        $legacy = Learner::query()->where('institution_id', $school->id)->whereIn('guardian_id', $guardianIds)->get(['id', 'name', 'guardian_id']);

        $children = [];
        foreach ($links as $link) {
            $children[$link->guardian_id][$link->id] = ['student_id' => $link->id, 'student_name' => $link->name, 'link_status' => $link->status];
        }
        foreach ($legacy as $learner) {
            $children[$learner->guardian_id][$learner->id] ??= ['student_id' => $learner->id, 'student_name' => $learner->name, 'link_status' => 'linked'];
        }

        return array_map('array_values', $children);
    }

    /**
     * Guardian name, email, or a child's name.
     *
     * @param  Builder<InstitutionGuardian>  $query
     */
    public function search(Builder $query, string $term, Institution $school): void
    {
        $like = '%'.trim($term).'%';

        $query->where(fn (Builder $inner) => $inner
            ->whereLike('users.name', $like)
            ->orWhereLike('users.email', $like)
            ->orWhereIn('institution_guardians.guardian_id', DB::table('learner_guardians')
                ->join('learners', 'learners.id', '=', 'learner_guardians.learner_id')
                ->where('learners.institution_id', $school->id)
                ->whereLike('learners.name', $like)
                ->select('learner_guardians.guardian_id')));
    }

    /**
     * By the name of the first child (alphabetically).
     *
     * @param  Builder<InstitutionGuardian>  $query
     */
    public function sortByChild(Builder $query, bool $descending, Institution $school): void
    {
        $first = DB::table('learner_guardians')
            ->join('learners', 'learners.id', '=', 'learner_guardians.learner_id')
            ->whereColumn('learner_guardians.guardian_id', 'institution_guardians.guardian_id')
            ->where('learners.institution_id', $school->id)
            ->selectRaw('MIN(learners.name)');

        $query->orderBy($first, $descending ? 'desc' : 'asc');
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(Institution $school): array
    {
        $count = function (?string $status) use ($school): int {
            $query = $this->base($school);
            if ($status !== null) {
                ParentStatus::scope($query, $status);
            }

            return $query->count();
        };

        $total = $count(null);
        $linked = $count('linked');
        $oldest = $this->base($school);
        ParentStatus::scope($oldest, 'invite_sent');
        $oldestAt = $oldest->min('institution_guardians.created_at');

        return [
            'total' => $total,
            'linked' => $linked,
            'linked_pct' => $total === 0 ? 0 : (int) round($linked * 100 / $total),
            'pending_email' => $count('pending_email'),
            'invite_sent' => $count('invite_sent'),
            'oldest_pending_invite_days' => $oldestAt === null ? null : (int) now()->diffInDays($oldestAt, true),
            'disabled' => $count('disabled'),
            'added_last_7_days' => $this->base($school)->where('institution_guardians.created_at', '>=', now()->subDays(7))->count(),
        ];
    }
}
