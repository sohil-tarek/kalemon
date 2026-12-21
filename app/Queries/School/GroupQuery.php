<?php

namespace App\Queries\School;

use App\Enums\GroupDuration;
use App\Enums\GroupTeacherRole;
use App\Enums\TeachingMode;
use App\Models\Institution;
use App\Models\LearnerGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The class groups of one school with what the groups page shows (no N+1), plus its counters.
 */
class GroupQuery
{
    /**
     * @return Builder<LearnerGroup>
     */
    public function base(Institution $school): Builder
    {
        return LearnerGroup::query()
            ->where('learner_groups.institution_id', $school->id)
            ->with(['course:id,code,name,published_version_id', 'teachers.user:id,name', 'grades', 'courseDivisions'])
            ->withCount('learners');
    }

    /**
     * all (= not archived, the default), active, needs_teacher, temporary, archived
     *
     * @param  Builder<LearnerGroup>  $query
     */
    public function status(Builder $query, string $status): void
    {
        match ($status) {
            'archived' => $query->whereNotNull('learner_groups.archived_at'),
            'needs_teacher' => $query->open()->whereDoesntHave('teachers', fn (Builder $t) => $t->where('learner_group_teacher.role', GroupTeacherRole::Lead->value)),
            'active' => $query->open()->whereHas('teachers', fn (Builder $t) => $t->where('learner_group_teacher.role', GroupTeacherRole::Lead->value)),
            'temporary' => $query->open()->where('learner_groups.duration_type', GroupDuration::Temporary),
            default => $query->open(),
        };
    }

    /**
     * `none` (no lead teacher) or a teacher id (lead or assistant).
     *
     * @param  Builder<LearnerGroup>  $query
     */
    public function teacher(Builder $query, string $value): void
    {
        $value === 'none'
            ? $query->whereDoesntHave('teachers', fn (Builder $t) => $t->where('learner_group_teacher.role', GroupTeacherRole::Lead->value))
            : $query->whereHas('teachers', fn (Builder $t) => $t->where('institution_members.id', (int) $value));
    }

    /**
     * @param  Builder<LearnerGroup>  $query
     */
    public function mode(Builder $query, string $mode): void
    {
        $teachingMode = TeachingMode::fromPortal($mode);

        if ($teachingMode !== null) {
            $query->where('learner_groups.teaching_mode', $teachingMode);
        }
    }

    /**
     * Group name, course name or teacher name.
     *
     * @param  Builder<LearnerGroup>  $query
     */
    public function search(Builder $query, string $term): void
    {
        $like = '%'.trim($term).'%';

        $query->where(fn (Builder $inner) => $inner
            ->whereLike('learner_groups.name', $like)
            ->orWhereHas('course', fn (Builder $c) => $c->whereLike('name', $like))
            ->orWhereHas('teachers.user', fn (Builder $u) => $u->whereLike('name', $like)));
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(Institution $school): array
    {
        $groups = fn (): Builder => LearnerGroup::query()->where('institution_id', $school->id);
        $open = $groups()->open()->count();
        $students = DB::table('learner_group_learner')
            ->join('learner_groups', 'learner_groups.id', '=', 'learner_group_learner.learner_group_id')
            ->where('learner_groups.institution_id', $school->id)
            ->whereNull('learner_groups.archived_at');
        $needsTeacher = $groups();
        $this->status($needsTeacher, 'needs_teacher');

        return [
            'active' => $open,
            'temporary' => $groups()->open()->where('duration_type', GroupDuration::Temporary)->count(),
            'students_total' => (clone $students)->distinct()->count('learner_group_learner.learner_id'),
            'students_avg_per_group' => $open === 0 ? 0 : (int) round((clone $students)->count() / $open),
            'needs_teacher' => [
                'count' => (clone $needsTeacher)->count(),
                'sample_names' => $needsTeacher->orderBy('name')->limit(3)->pluck('name')->all(),
            ],
            'archived' => $groups()->whereNotNull('archived_at')->count(),
        ];
    }
}
