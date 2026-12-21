<?php

namespace App\Services\Portal;

use App\Enums\InstitutionRole;
use App\Enums\StudentImportStatus;
use App\Enums\UserStatus;
use App\Models\Certificate;
use App\Models\Institution;
use App\Models\InstitutionGuardian;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\SchoolBadge;
use App\Models\SchoolImport;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The school home page (/school): one read-only document with every section, filtered by the
 * viewer's permissions (a section they may not see is absent, not empty) and computed on their
 * scope (a supervisor of grades 4–6 sees the numbers of grades 4–6). Heavy numbers come from the
 * daily rollups and are cached 10 minutes per viewer; «يحتاج قرارك» is live (pending()).
 */
class SchoolDashboard
{
    public const CACHE_SECONDS = 600;

    public const GRADING_TARGET_DAYS = 3;

    public function __construct(private SchoolPermissions $permissions) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Institution $school, InstitutionMember $viewer): array
    {
        $key = 'school-dashboard:'.$school->id.':'.$viewer->id.':'.app()->getLocale();

        return Cache::remember($key, self::CACHE_SECONDS, function () use ($school, $viewer): array {
            $scope = new ReportScope($school, $viewer, new ReportFilters);
            $students = $this->studentIds($school, $scope);
            $can = fn (string $permission): bool => $this->permissions->allows($viewer, $permission);

            return array_filter([
                'header' => $this->header($school, $viewer, $scope, $students),
                'school_size' => $this->size($school, $scope, $students, $can),
                'this_week' => $this->week($school, $scope, $students, $can),
                'mastery_by_course' => $can(SchoolPermissions::REPORTS_VIEW) ? $this->mastery($school, $scope, $students) : null,
                'teachers' => $can(SchoolPermissions::TEACHERS_VIEW) ? $this->teachers($school, $scope) : null,
                'scope' => ['is_scoped' => $scope->isScoped()],
                'generated_at' => now()->toIso8601String(),
            ], fn ($v) => $v !== null);
        });
    }

    /**
     * «يحتاج قرارك»: live counters; a card with nothing in it is left out.
     *
     * @return list<array<string, mixed>>
     */
    public function pending(Institution $school, InstitutionMember $viewer): array
    {
        $can = fn (string $permission): bool => $this->permissions->allows($viewer, $permission);
        $scope = new ReportScope($school, $viewer, new ReportFilters);
        $cards = [];

        if ($can(SchoolPermissions::PARENTS_UPDATE)) {
            $requests = InstitutionGuardian::query()->join('users', 'users.id', '=', 'institution_guardians.guardian_id')
                ->where('institution_guardians.institution_id', $school->id)
                ->tap(fn ($q) => ParentStatus::scope($q, 'awaiting'));
            $count = (clone $requests)->count();
            if ($count > 0) {
                $cards[] = $this->card('parent_link_requests', $count, ['oldest_at' => Carbon::parse((clone $requests)->min('institution_guardians.created_at'))->toIso8601String()], '/school/parents?filter[segment]=awaiting');
            }
        }

        $kinds = array_filter([
            'students' => $can(SchoolPermissions::STUDENTS_IMPORT),
            'teachers' => $can(SchoolPermissions::TEACHERS_IMPORT),
            'staff' => $can(SchoolPermissions::STAFF_IMPORT),
            'parents' => $can(SchoolPermissions::PARENTS_IMPORT),
        ]);
        if ($kinds !== []) {
            $failed = SchoolImport::query()->where('institution_id', $school->id)->whereIn('kind', array_keys($kinds))
                ->where('status', StudentImportStatus::FailedValidation)->where('updated_at', '>=', now()->subDays(14))
                ->latest('updated_at')->get();
            foreach ($failed as $import) {
                $cards[] = $this->card('import_errors', (int) ($import->report['error_count'] ?? 0), [
                    'import_id' => $import->id, 'kind' => $import->kind, 'file_name' => $import->original_name,
                ], "/school/{$import->kind}?import={$import->id}");
            }
        }

        if ($can(SchoolPermissions::BADGES_APPROVE)) {
            $badges = SchoolBadge::query()->where('institution_id', $school->id)->where('approval_status', SchoolBadge::PENDING)->with('uploader.user:id,name')->get();
            if ($badges->isNotEmpty()) {
                $cards[] = $this->card('pending_badges', $badges->count(), ['uploaded_by' => $badges->map(fn ($b) => $b->uploader?->user?->name)->filter()->unique()->values()->all()], '/school/badges');
            }
        }

        if ($can(SchoolPermissions::CERTIFICATES_APPROVE)) {
            $certificates = Certificate::query()->where('institution_id', $school->id)->where('approval_status', 'pending')->count();
            if ($certificates > 0) {
                $cards[] = $this->card('pending_certificates', $certificates, [], '/school/badges?tab=certificates');
            }
        }

        if ($can(SchoolPermissions::GROUPS_ASSIGN) && ! $scope->isScoped()) {
            $noGroup = Learner::query()->where('institution_id', $school->id)->whereIn('status', Institution::SEAT_LEARNER_STATUSES)->whereDoesntHave('groups');
            $count = (clone $noGroup)->count();
            if ($count > 0) {
                $cards[] = $this->card('students_without_group', $count, [
                    'added_this_week' => (clone $noGroup)->where('created_at', '>=', now()->subDays(7))->count(),
                    'courses' => DB::table('courses')
                        ->whereIn('courses.id', DB::table('enrollments')
                            ->whereIn('enrollments.learner_id', (clone $noGroup)->select('learners.id'))
                            ->select('enrollments.course_id'))
                        ->orderByDesc('courses.is_pinned')
                        ->orderBy('courses.name')
                        ->pluck('courses.name')
                        ->all(),
                ], '/school/students?filter[segment]=no_group');
            }
        }

        return $cards;
    }

    /**
     * @return array<string, mixed>
     */
    private function header(Institution $school, InstitutionMember $viewer, ReportScope $scope, array $students): array
    {
        return [
            'greeting_name' => $viewer->user?->name,
            'greeting_gender' => $viewer->user?->gender,
            'role' => ['value' => $viewer->role->value, 'label' => $viewer->role->label()],
            'school_name' => $school->name,
            'term' => SchoolCalendar::current($school),
            'chips' => [
                'students' => count($students),
                'teachers' => $this->teacherQuery($school, $scope)->count(),
                'parents' => $this->verifiedParents($school, $students, $scope),
            ],
        ];
    }

    /**
     * @param  list<int>  $students
     * @param  callable(string): bool  $can
     * @return array<string, mixed>
     */
    private function size(Institution $school, ReportScope $scope, array $students, callable $can): array
    {
        $groups = $scope->groups()->get(['learner_groups.id', 'learner_groups.course_id']);
        $teachers = $this->teacherQuery($school, $scope)->count();
        $staff = InstitutionMember::query()->where('institution_id', $school->id)->whereIn('role', InstitutionRole::staff())->where('status', UserStatus::Active)
            ->get(['role'])->countBy(fn ($m) => $m->role->value);
        $parents = $this->verifiedParents($school, $students, $scope);
        $withParent = $students === [] ? 0 : Learner::query()->whereIn('id', $students)
            ->where(fn ($q) => $q->whereNotNull('guardian_id')->orWhereHas('guardianLinks', fn ($l) => $l->where('status', 'linked')))->count();
        $staffCount = $scope->isScoped() ? null : (int) $staff->sum();

        return array_filter([
            'total_users' => count($students) + $teachers + (int) ($staffCount ?? 0) + $parents,
            'groups' => $can(SchoolPermissions::GROUPS_VIEW) ? ['count' => $groups->count(), 'courses' => $groups->pluck('course_id')->unique()->count()] : null,
            'students' => $can(SchoolPermissions::STUDENTS_VIEW) ? ['count' => count($students), 'seats' => $scope->isScoped() ? null : $school->student_seats] : null,
            'teachers' => $can(SchoolPermissions::TEACHERS_VIEW) ? ['count' => $teachers, 'seats' => $scope->isScoped() ? null : $school->teacher_seats] : null,
            'staff' => $can(SchoolPermissions::STAFF_VIEW) && $staffCount !== null ? [
                'count' => $staffCount,
                'by_role' => collect(InstitutionRole::staff())->filter(fn ($r) => ($staff[$r->value] ?? 0) > 0)
                    ->map(fn ($r) => ['role' => $r->value, 'label' => $r->label(), 'count' => (int) $staff[$r->value]])->values()->all(),
            ] : null,
            'parents' => $can(SchoolPermissions::PARENTS_VIEW) ? [
                'verified' => $parents,
                'students_with_parent' => $withParent,
                'pct_of_students' => $students === [] ? null : (int) round($withParent * 100 / count($students)),
            ] : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * @param  list<int>  $students
     * @param  callable(string): bool  $can
     * @return array<string, mixed>
     */
    private function week(Institution $school, ReportScope $scope, array $students, callable $can): array
    {
        $today = SchoolCalendar::today($school);
        $active = fn (int $daysBack): int => $students === [] ? 0 : DB::table('learner_activity_days')->whereIn('learner_id', $students)
            ->where('day', '>=', $today->copy()->subDays($daysBack)->toDateString())->distinct()->count('learner_id');
        $teachers = $this->teacherQuery($school, $scope);
        $teacherCount = (clone $teachers)->count();
        $activeTeachers = (clone $teachers)->whereHas('user', fn ($u) => $u->where('last_active_at', '>=', $today->copy()->subDays(6)->utc()))->count();
        $week = $active(6);

        return array_filter([
            'students_active_today' => $can(SchoolPermissions::STUDENTS_VIEW) ? ['count' => $active(0), 'of' => count($students), 'href' => '/school/students?filter[segment]=active_today'] : null,
            'students_active_week' => $can(SchoolPermissions::STUDENTS_VIEW) ? ['count' => $week, 'pct' => $students === [] ? null : (int) round($week * 100 / count($students)), 'href' => '/school/students?filter[segment]=active_week'] : null,
            'teachers_active_week' => $can(SchoolPermissions::TEACHERS_VIEW) ? ['count' => $activeTeachers, 'of' => $teacherCount, 'href' => '/school/teachers'] : null,
            'class_attendance_7d_pct' => $can(SchoolPermissions::REPORTS_VIEW) ? ['value' => null, 'note' => __('school.dashboard.attendance_note'), 'href' => '/school/reports?report=R-33'] : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * Mastery bands per course, per enrollment (a student in two courses counts in both). Bands
     * from the average mastery of the outcomes the student has worked on (published version):
     * not_started (nothing yet), in_progress (< the school threshold, 80), mastered (threshold–94),
     * exceeded (≥ 95). Percentages always add up to 100.
     *
     * @param  list<int>  $students
     * @return list<array<string, mixed>>
     */
    private function mastery(Institution $school, ReportScope $scope, array $students): array
    {
        if ($students === []) {
            return [];
        }

        $threshold = (float) $school->level_mastery_threshold;
        $groups = $scope->groups()->get(['learner_groups.id', 'learner_groups.course_id']);
        $groupStudents = DB::table('learner_group_learner')->join('learner_groups', 'learner_groups.id', '=', 'learner_group_learner.learner_group_id')
            ->whereIn('learner_groups.id', $groups->pluck('id'))->get(['learner_groups.course_id', 'learner_group_learner.learner_id']);

        $enrollments = DB::table('enrollments')->join('courses', 'courses.id', '=', 'enrollments.course_id')
            ->whereIn('enrollments.learner_id', $students)->where('enrollments.status', 'active')
            ->get(['enrollments.learner_id', 'enrollments.course_id', 'enrollments.progress_percent', 'courses.name', 'courses.code', 'courses.published_version_id']);

        $result = [];
        foreach ($enrollments->groupBy('course_id') as $courseId => $rows) {
            $first = $rows->first();
            $averages = $first->published_version_id === null ? collect() : DB::table('outcome_mastery')
                ->join('unit_outcomes', 'unit_outcomes.uid', '=', 'outcome_mastery.unit_outcome_uid')
                ->where('unit_outcomes.course_version_id', $first->published_version_id)
                ->whereIn('outcome_mastery.learner_id', $rows->pluck('learner_id'))
                ->groupBy('outcome_mastery.learner_id')
                ->selectRaw('outcome_mastery.learner_id as learner_id, avg(outcome_mastery.mastery_level) as avg_mastery')
                ->pluck('avg_mastery', 'learner_id');

            $bands = ['not_started' => 0, 'in_progress' => 0, 'mastered' => 0, 'exceeded' => 0];
            foreach ($rows as $row) {
                $avg = $averages[$row->learner_id] ?? null;
                $band = match (true) {
                    $avg === null && (float) $row->progress_percent <= 0 => 'not_started',
                    $avg === null, (float) $avg < $threshold => 'in_progress',
                    (float) $avg < 95 => 'mastered',
                    default => 'exceeded',
                };
                $bands[$band]++;
            }

            $inGroups = $groupStudents->where('course_id', (int) $courseId)->pluck('learner_id')->unique();
            $result[] = [
                'course' => ['id' => (int) $courseId, 'code' => $first->code, 'name' => $first->name],
                'students' => $rows->count(),
                'groups' => $groups->where('course_id', (int) $courseId)->count(),
                'self_learners' => $rows->pluck('learner_id')->diff($inGroups)->count(),
                'bands' => self::percentages($bands),
                'band_counts' => $bands,
                'href' => '/school/reports?report=R-31&course='.$courseId,
            ];
        }

        usort($result, fn ($a, $b) => $b['students'] <=> $a['students']);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function teachers(Institution $school, ReportScope $scope): array
    {
        $since = SchoolCalendar::today($school)->subDays(6)->utc();
        $teachers = $this->teacherQuery($school, $scope)->with('user:id,name,last_active_at')->get();
        $inactive = $teachers->filter(fn ($t) => $t->user?->last_active_at === null || $t->user->last_active_at->lt($since))
            ->sortBy(fn ($t) => $t->user?->name)->values();
        $top = $teachers->filter(fn ($t) => $t->pending_grading_count > 0)->sortByDesc('pending_grading_count')->first();

        return [
            'median_grading_days' => null,
            'target_days' => self::GRADING_TARGET_DAYS,
            'grading_note' => __('school.dashboard.grading_note'),
            'inactive_this_week' => [
                'count' => $inactive->count(),
                'teachers' => $inactive->take(5)->map(fn ($t) => ['id' => $t->id, 'name' => $t->user?->name, 'last_active_at' => $t->user?->last_active_at?->toIso8601String()])->all(),
                'href' => '/school/teachers',
            ],
            'highest_grading_load' => $top === null ? null : [
                'id' => $top->id, 'name' => $top->user?->name, 'count' => $top->pending_grading_count,
                'hint' => __('school.dashboard.second_grader_hint'),
            ],
        ];
    }

    /**
     * @return list<int>
     */
    private function studentIds(Institution $school, ReportScope $scope): array
    {
        if (! $scope->isScoped()) {
            return Learner::query()->where('institution_id', $school->id)->whereIn('status', Institution::SEAT_LEARNER_STATUSES)
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        return DB::table('learner_group_learner')->whereIn('learner_group_id', $scope->groups()->select('learner_groups.id'))
            ->distinct()->pluck('learner_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @return Builder<InstitutionMember>
     */
    private function teacherQuery(Institution $school, ReportScope $scope)
    {
        $query = InstitutionMember::query()->where('institution_id', $school->id)->where('role', InstitutionRole::Teacher)
            ->whereIn('status', Institution::SEAT_MEMBER_STATUSES);

        if ($scope->isScoped()) {
            $query->whereIn('id', DB::table('learner_group_teacher')->whereIn('learner_group_id', $scope->groups()->select('learner_groups.id'))->select('institution_member_id'));
        }

        return $query;
    }

    /**
     * Guardians with a confirmed email, active in the school (and, when scoped, of scoped students).
     *
     * @param  list<int>  $students
     */
    private function verifiedParents(Institution $school, array $students, ReportScope $scope): int
    {
        $query = InstitutionGuardian::query()->join('users', 'users.id', '=', 'institution_guardians.guardian_id')
            ->where('institution_guardians.institution_id', $school->id)
            ->tap(fn ($q) => ParentStatus::scope($q, 'linked'));

        if ($scope->isScoped()) {
            $guardians = Learner::query()->whereIn('id', $students)->whereNotNull('guardian_id')->pluck('guardian_id')
                ->merge(DB::table('learner_guardians')->whereIn('learner_id', $students)->pluck('guardian_id'))->unique();
            $query->whereIn('institution_guardians.guardian_id', $guardians);
        }

        return $query->count();
    }

    /**
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    public static function percentages(array $counts): array
    {
        $total = array_sum($counts);
        if ($total === 0) {
            return array_map(fn () => 0, $counts);
        }

        // Largest remainder: rounded shares that always add up to 100.
        $exact = array_map(fn (int $c): float => $c * 100 / $total, $counts);
        $floors = array_map(fn (float $v): int => (int) floor($v), $exact);
        $left = 100 - array_sum($floors);
        $remainders = array_map(fn (float $v, int $f): float => $v - $f, $exact, $floors);
        $keys = array_keys($counts);
        arsort($remainders);
        foreach (array_slice(array_keys($remainders), 0, $left) as $i) {
            $floors[$keys[$i]]++;
        }

        return $floors;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function card(string $key, int $count, array $context, string $href): array
    {
        return ['key' => $key, 'count' => $count, 'context' => $context, 'href' => $href];
    }
}
