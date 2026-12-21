<?php

namespace App\Services\Reports;

use App\Enums\GroupTeacherRole;
use App\Enums\InstitutionRole;
use App\Enums\StaffScopeType;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\LearnerGroup;
use Illuminate\Database\Eloquent\Builder;

/**
 * The groups a report covers: the viewer's scope (enforced here, not only in the app) narrowed
 * by the filters. A staff member scoped to «منهج بارق» or «الصفوف 4-6» only ever sees those
 * groups; grade / stage scopes use the group's `grade_level` (groups without one are left out).
 */
class ReportScope
{
    /** Grades of each stage. */
    public const STAGE_GRADES = ['kindergarten' => [], 'primary' => [1, 2, 3, 4, 5, 6], 'middle' => [7, 8, 9], 'secondary' => [10, 11, 12]];

    public function __construct(public readonly Institution $school, public readonly InstitutionMember $viewer, public readonly ReportFilters $filters) {}

    /**
     * @return Builder<LearnerGroup>
     */
    public function groups(): Builder
    {
        $query = LearnerGroup::query()->open()->where('learner_groups.institution_id', $this->school->id);
        $this->applyViewerScope($query);

        if ($this->filters->course !== null) {
            $query->where('learner_groups.course_id', $this->filters->course);
        }
        if ($this->filters->group !== null) {
            $query->whereKey($this->filters->group);
        }
        if ($this->filters->teacher !== null) {
            $query->whereHas('teachers', fn (Builder $t) => $t->where('institution_members.id', $this->filters->teacher));
        }
        if ($this->filters->teachingMode() !== null) {
            $query->where('learner_groups.teaching_mode', $this->filters->teachingMode());
        }

        return $query;
    }

    /**
     * The whole school, with no filter and no limiting scope (then students without a group count too).
     */
    public function isWholeSchool(): bool
    {
        return ! $this->isScoped()
            && $this->filters->course === null && $this->filters->group === null
            && $this->filters->teacher === null && $this->filters->mode === null;
    }

    public function isScoped(): bool
    {
        return ! ($this->viewer->role === InstitutionRole::SchoolAdmin || $this->viewer->has_all_permissions)
            && ($this->viewer->scope_type ?? StaffScopeType::WholeSchool) !== StaffScopeType::WholeSchool;
    }

    /**
     * Lead teachers of the groups in scope (for the teachers report).
     *
     * @return list<int>
     */
    public function leadTeacherIds(): array
    {
        return $this->groups()->join('learner_group_teacher', 'learner_group_teacher.learner_group_id', '=', 'learner_groups.id')
            ->whereIn('learner_group_teacher.role', [GroupTeacherRole::Lead->value, GroupTeacherRole::Assistant->value])
            ->distinct()
            ->pluck('learner_group_teacher.institution_member_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  Builder<LearnerGroup>  $query
     */
    private function applyViewerScope(Builder $query): void
    {
        if (! $this->isScoped()) {
            return;
        }

        $values = $this->viewer->scope_values ?? [];

        match ($this->viewer->scope_type) {
            StaffScopeType::Courses => $query->whereIn('learner_groups.course_id', $values),
            StaffScopeType::Grades => $query->whereHas('grades', fn (Builder $grades) => $grades->whereIn('grade_level', $values)),
            StaffScopeType::Stage => $query->whereHas('grades', fn (Builder $grades) => $grades->whereIn('grade_level', array_merge(...array_map(fn ($s) => self::STAGE_GRADES[$s] ?? [], $values ?: ['none'])))),
            default => null,
        };
    }
}
