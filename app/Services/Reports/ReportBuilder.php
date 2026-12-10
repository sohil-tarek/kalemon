<?php

namespace App\Services\Reports;

use App\Enums\InstitutionRole;
use App\Exceptions\BusinessRuleException;
use App\Models\AuditLog;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Queries\AuditLogQuery;
use App\Services\Portal\SchoolPermissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The school reports (school portal · /school/reports). One document shape for every report
 * (columns + rows) so one component draws them all.
 *
 * Product rule, enforced here: mastery levels and growth, never averages per student and never
 * a ranking. Rows are groups, teachers or school indicators — never single students — and no
 * report compares students. Averages exist only per group (learning days a week, attendance).
 *
 * Reports read the daily rollups (learner_activity_days, learner_progress_days, the teachers'
 * kept counters), never the base tables, and each (report + scope + filters) is cached briefly.
 */
class ReportBuilder
{
    public const CACHE_SECONDS = 600;

    public const WEEKS = 8;

    /** report id => [permission, is default] — R-34 is not used. */
    public const CATALOG = [
        'R-30' => [SchoolPermissions::REPORTS_VIEW, false],
        'R-31' => [SchoolPermissions::REPORTS_VIEW, true],
        'R-32' => [SchoolPermissions::REPORTS_VIEW, false],
        'R-33' => [SchoolPermissions::REPORTS_VIEW, false],
        'R-35' => [SchoolPermissions::REPORTS_TEACHERS, false],
        'R-36' => [SchoolPermissions::REPORTS_AUDIT, false],
    ];

    public function __construct(private SchoolPermissions $permissions) {}

    /**
     * The reports this member may open.
     *
     * @return list<array<string, mixed>>
     */
    public function catalog(InstitutionMember $viewer): array
    {
        return collect(self::CATALOG)
            ->filter(fn (array $def): bool => $this->permissions->allows($viewer, $def[0]))
            ->map(fn (array $def, string $id): array => [
                'report_id' => $id,
                'title' => __("reports.catalog.{$id}.title"),
                'description' => __("reports.catalog.{$id}.description"),
                'is_default' => $def[1],
            ])->values()->all();
    }

    public function ensureAllowed(string $reportId, InstitutionMember $viewer): void
    {
        if (! isset(self::CATALOG[$reportId])) {
            throw BusinessRuleException::make('REPORT_NOT_FOUND', 404);
        }

        if (! $this->permissions->allows($viewer, self::CATALOG[$reportId][0])) {
            throw BusinessRuleException::make('FORBIDDEN', 403);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function build(string $reportId, ReportScope $scope, int $auditLimit = 10): array
    {
        $this->ensureAllowed($reportId, $scope->viewer);

        $key = implode(':', ['report', $reportId, $scope->school->id, $scope->viewer->id, $scope->filters->cacheKey(), $auditLimit, app()->getLocale()]);

        return Cache::remember($key, $reportId === 'R-36' ? 30 : self::CACHE_SECONDS, function () use ($reportId, $scope, $auditLimit): array {
            [$from, $to] = $scope->filters->range($scope->school);

            $body = match ($reportId) {
                'R-30' => $this->schoolDashboard($scope),
                'R-31' => $this->growth($scope),
                'R-32' => $this->usage($scope),
                'R-33' => $this->attendance($scope),
                'R-35' => $this->teachers($scope),
                'R-36' => $this->audit($scope, $auditLimit),
            };

            return [
                'report_id' => $reportId,
                'title' => __("reports.catalog.{$reportId}.title"),
                'subtitle' => __("reports.subtitles.{$reportId}"),
                'applied_filters' => $scope->filters->toArray(),
                'applied_filters_label' => $scope->filters->label($scope->school),
                'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
                ...$body,
                'generated_at' => now()->toIso8601String(),
            ];
        });
    }

    /**
     * R-30 — school indicators, current vs previous period, 8-week trend.
     *
     * @return array<string, mixed>
     */
    private function schoolDashboard(ReportScope $scope): array
    {
        [$from, $to] = $scope->filters->range($scope->school);
        [$prevFrom, $prevTo] = $scope->filters->previousRange($scope->school);
        $students = $this->studentIds($scope);

        $enrolled = fn (Carbon $at): int => $scope->isWholeSchool()
            ? Learner::query()->where('institution_id', $scope->school->id)->where('created_at', '<=', $at->copy()->endOfDay())->count()
            : Learner::query()->whereIn('id', $students)->where('created_at', '<=', $at->copy()->endOfDay())->count();
        $activeWeekly = function (Carbon $end) use ($students): ?int {
            if ($students === []) {
                return null;
            }
            $active = DB::table('learner_activity_days')->whereIn('learner_id', $students)
                ->whereBetween('day', [$end->copy()->subDays(6)->toDateString(), $end->toDateString()])
                ->distinct()->count('learner_id');

            return (int) round($active * 100 / count($students));
        };
        $grew = function (Carbon $start, Carbon $end) use ($students, $scope): ?int {
            $growth = $this->growthByLearner($students, $start, $end);
            if ($growth === []) {
                return null;
            }
            $count = count(array_filter($growth, fn (float $d): bool => $d >= $scope->school->report_growth_threshold));

            return (int) round($count * 100 / count($growth));
        };
        $weeks = $this->weeks($to);
        $activeTrend = array_map(fn (array $w): ?int => $activeWeekly($w[1]), $weeks);

        $rows = [
            ['indicator' => __('reports.indicators.enrolled'), 'current' => ['value' => $enrolled($to), 'unit' => 'count'], 'previous' => ['value' => $enrolled($prevTo), 'unit' => 'count'], 'trend' => array_map(fn (array $w): int => $enrolled($w[1]), $weeks)],
            ['indicator' => __('reports.indicators.active_weekly'), 'current' => ['value' => $activeWeekly($to), 'unit' => 'pct'], 'previous' => ['value' => $activeWeekly($prevTo), 'unit' => 'pct'], 'trend' => $activeTrend],
            ['indicator' => __('reports.indicators.attendance'), 'current' => ['value' => null, 'unit' => 'pct'], 'previous' => ['value' => null, 'unit' => 'pct'], 'trend' => array_fill(0, self::WEEKS, null)],
            ['indicator' => __('reports.indicators.advanced', ['threshold' => $this->thresholdLabel($scope)]), 'current' => ['value' => $grew($from, $to), 'unit' => 'pct'], 'previous' => ['value' => $grew($prevFrom, $prevTo), 'unit' => 'pct'], 'trend' => array_fill(0, self::WEEKS, null)],
        ];

        return [
            'columns' => [
                ['key' => 'indicator', 'label' => __('reports.columns.indicator'), 'type' => 'text'],
                ['key' => 'current', 'label' => __('reports.columns.current'), 'type' => 'indicator_value'],
                ['key' => 'previous', 'label' => __('reports.columns.previous'), 'type' => 'indicator_value'],
                ['key' => 'trend', 'label' => __('reports.columns.trend'), 'type' => 'trend'],
            ],
            'rows' => $rows,
            'footnote' => __('reports.footnotes.R-30'),
            'links' => ['details' => '/school'],
            'data_notes' => [__('reports.no_attendance_yet')],
        ];
    }

    /**
     * R-31 — growth per group: students who advanced the threshold (count · %), learning days a week.
     *
     * @return array<string, mixed>
     */
    private function growth(ReportScope $scope): array
    {
        [$from, $to] = $scope->filters->range($scope->school);
        $groups = $this->groupsWithStudents($scope);
        $days = $this->activityDays(array_merge(...array_values($groups->pluck('student_ids')->all()) ?: [[]]), $to->copy()->subWeeks(self::WEEKS)->addDay()->min($from), $to);

        $rows = $groups->map(function (array $g) use ($from, $to, $days, $scope): array {
            $growth = $this->growthByLearner($g['student_ids'], $from, $to, $g['course_id']);
            $advanced = count(array_filter($growth, fn (float $d): bool => $d >= $scope->school->report_growth_threshold));

            return [
                'group' => ['id' => $g['id'], 'name' => $g['name']],
                'courses' => $g['course_name'],
                'students' => count($g['student_ids']),
                'advanced' => $growth === [] ? null : ['count' => $advanced, 'pct' => (int) round($advanced * 100 / count($g['student_ids']))],
                'learning_days_weekly' => $this->daysPerWeek($g['student_ids'], $days, $from, $to),
                'trend' => $this->weeklyDaysTrend($g['student_ids'], $days, $to),
            ];
        })->values()->all();

        return [
            'columns' => [
                ['key' => 'group', 'label' => __('reports.columns.group'), 'type' => 'link_group'],
                ['key' => 'courses', 'label' => __('reports.columns.courses'), 'type' => 'text'],
                ['key' => 'students', 'label' => __('reports.columns.students'), 'type' => 'number'],
                ['key' => 'advanced', 'label' => __('reports.columns.advanced', ['threshold' => $this->thresholdLabel($scope)]), 'type' => 'count_pct'],
                ['key' => 'learning_days_weekly', 'label' => __('reports.columns.learning_days_weekly'), 'type' => 'decimal'],
                ['key' => 'trend', 'label' => __('reports.columns.trend'), 'type' => 'trend'],
            ],
            'rows' => $rows,
            'footnote' => __('reports.footnotes.groups'),
            'settings' => ['growth_threshold' => $scope->school->report_growth_threshold],
        ];
    }

    /**
     * R-32 — learning days a week per group against the school's target.
     *
     * @return array<string, mixed>
     */
    private function usage(ReportScope $scope): array
    {
        [$from, $to] = $scope->filters->range($scope->school);
        $target = $scope->school->report_weekly_days_target;
        $groups = $this->groupsWithStudents($scope);
        $days = $this->activityDays(array_merge(...array_values($groups->pluck('student_ids')->all()) ?: [[]]), $to->copy()->subWeeks(self::WEEKS)->addDay()->min($from), $to);
        $weeks = max(1, ($from->diffInDays($to) + 1) / 7);

        $rows = $groups->map(fn (array $g): array => [
            'group' => ['id' => $g['id'], 'name' => $g['name']],
            'courses' => $g['course_name'],
            'learning_mode' => $g['mode'],
            'learning_days_weekly' => $this->daysPerWeek($g['student_ids'], $days, $from, $to),
            'below_target' => count(array_filter($g['student_ids'], fn (int $id): bool => $this->countDays($days[$id] ?? [], $from, $to) / $weeks < $target)),
            'trend' => $this->weeklyDaysTrend($g['student_ids'], $days, $to),
        ])->values()->all();

        return [
            'columns' => [
                ['key' => 'group', 'label' => __('reports.columns.group'), 'type' => 'link_group'],
                ['key' => 'courses', 'label' => __('reports.columns.courses'), 'type' => 'text'],
                ['key' => 'learning_mode', 'label' => __('reports.columns.learning_mode'), 'type' => 'mode'],
                ['key' => 'learning_days_weekly', 'label' => __('reports.columns.learning_days_weekly'), 'type' => 'decimal'],
                ['key' => 'below_target', 'label' => __('reports.columns.below_target'), 'type' => 'number'],
                ['key' => 'trend', 'label' => __('reports.columns.trend'), 'type' => 'trend'],
            ],
            'rows' => $rows,
            'subtitle_note' => __('reports.target', ['days' => $target]),
            'footnote' => __('reports.footnotes.groups'),
            'settings' => ['weekly_days_target' => $target],
        ];
    }

    /**
     * R-33 — attendance per group. Sessions are not recorded yet: the shape is final, the
     * values are null until they are. Follows the period filter like every report.
     *
     * @return array<string, mixed>
     */
    private function attendance(ReportScope $scope): array
    {
        $rows = $this->groupsWithStudents($scope)->map(fn (array $g): array => [
            'group' => ['id' => $g['id'], 'name' => $g['name']],
            'courses' => $g['course_name'],
            'sessions' => null,
            'attendance_pct' => null,
            'repeated_absence' => null,
            'trend' => array_fill(0, self::WEEKS, null),
        ])->values()->all();

        return [
            'columns' => [
                ['key' => 'group', 'label' => __('reports.columns.group'), 'type' => 'link_group'],
                ['key' => 'courses', 'label' => __('reports.columns.courses'), 'type' => 'text'],
                ['key' => 'sessions', 'label' => __('reports.columns.sessions'), 'type' => 'number'],
                ['key' => 'attendance_pct', 'label' => __('reports.columns.attendance_pct'), 'type' => 'pct'],
                ['key' => 'repeated_absence', 'label' => __('reports.columns.repeated_absence'), 'type' => 'number'],
                ['key' => 'trend', 'label' => __('reports.columns.trend'), 'type' => 'trend'],
            ],
            'rows' => $rows,
            'footnote' => __('reports.footnotes.groups'),
            'data_notes' => [__('reports.no_attendance_yet')],
        ];
    }

    /**
     * R-35 — teachers: groups, last login, median grading time (median, never average), pending
     * grading (the same kept counter as the teachers page).
     *
     * @return array<string, mixed>
     */
    private function teachers(ReportScope $scope): array
    {
        $query = InstitutionMember::query()
            ->where('institution_id', $scope->school->id)
            ->where('role', InstitutionRole::Teacher)
            ->with(['user:id,name,last_active_at', 'groups:id,name']);

        if (! $scope->isWholeSchool()) {
            $query->whereIn('id', $scope->leadTeacherIds());
        }

        $rows = $query->get()->sortBy(fn (InstitutionMember $t) => $t->user?->name)->map(fn (InstitutionMember $t): array => [
            'teacher' => ['id' => $t->id, 'name' => $t->user?->name],
            'groups' => $t->groups->pluck('name')->implode('، '),
            'last_login_at' => $t->user?->last_active_at?->toIso8601String(),
            'grading_median_days' => null,
            'pending_grading' => $t->pending_grading_count,
        ])->values()->all();

        return [
            'columns' => [
                ['key' => 'teacher', 'label' => __('reports.columns.teacher'), 'type' => 'link_teacher'],
                ['key' => 'groups', 'label' => __('reports.columns.groups'), 'type' => 'text'],
                ['key' => 'last_login_at', 'label' => __('reports.columns.last_login'), 'type' => 'datetime'],
                ['key' => 'grading_median_days', 'label' => __('reports.columns.grading_median'), 'type' => 'decimal'],
                ['key' => 'pending_grading', 'label' => __('reports.columns.pending_grading'), 'type' => 'number'],
            ],
            'rows' => $rows,
            'subtitle_note' => __('reports.grading_target'),
            'footnote' => __('reports.footnotes.R-35'),
            'data_notes' => [__('reports.no_grading_yet')],
        ];
    }

    /**
     * R-36 — the latest events of the school's audit log (a preview; the full log is /school/audit).
     *
     * @return array<string, mixed>
     */
    private function audit(ReportScope $scope, int $limit): array
    {
        $rows = AuditLog::query()->where('institution_id', $scope->school->id)->with('actor:id,name')
            ->latest('occurred_at')->latest('id')->limit(max(1, min($limit, 50)))->get()
            ->map(fn (AuditLog $log): array => [
                'event' => AuditLogQuery::sentence($log),
                'actor' => $log->actor === null ? ['type' => 'system', 'name' => __('audit.system')] : ['type' => 'user', 'id' => $log->actor->id, 'name' => $log->actor->name],
                'at' => $log->occurred_at?->toIso8601String(),
            ])->values()->all();

        return [
            'columns' => [
                ['key' => 'event', 'label' => __('reports.columns.event'), 'type' => 'text'],
                ['key' => 'actor', 'label' => __('reports.columns.actor'), 'type' => 'actor'],
                ['key' => 'at', 'label' => __('reports.columns.at'), 'type' => 'datetime'],
            ],
            'rows' => $rows,
            'footnote' => __('reports.footnotes.R-36'),
            'links' => ['full_log' => '/school/audit'],
        ];
    }

    /**
     * @return Collection<int, array{id: int, name: string, course_id: int, course_name: ?string, mode: string, student_ids: list<int>}>
     */
    private function groupsWithStudents(ReportScope $scope): Collection
    {
        $groups = $scope->groups()->with('course:id,name')->orderBy('learner_groups.name')->get();
        $members = DB::table('learner_group_learner')->whereIn('learner_group_id', $groups->pluck('id'))->get()->groupBy('learner_group_id');

        return $groups->map(fn (LearnerGroup $g): array => [
            'id' => $g->id,
            'name' => $g->name,
            'course_id' => $g->course_id,
            'course_name' => $g->course?->name,
            'mode' => $g->teaching_mode->portalValue(),
            'student_ids' => ($members[$g->id] ?? collect())->pluck('learner_id')->map(fn ($id) => (int) $id)->all(),
        ]);
    }

    /**
     * @return list<int>
     */
    private function studentIds(ReportScope $scope): array
    {
        if ($scope->isWholeSchool()) {
            return Learner::query()->where('institution_id', $scope->school->id)->pluck('id')->all();
        }

        return DB::table('learner_group_learner')->whereIn('learner_group_id', $scope->groups()->select('learner_groups.id'))
            ->distinct()->pluck('learner_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * learner id => list of active days (Y-m-d).
     *
     * @param  list<int>  $learnerIds
     * @return array<int, list<string>>
     */
    private function activityDays(array $learnerIds, Carbon $from, Carbon $to): array
    {
        if ($learnerIds === []) {
            return [];
        }

        $days = [];
        DB::table('learner_activity_days')->whereIn('learner_id', array_unique($learnerIds))
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->orderBy('day')
            ->each(function ($row) use (&$days): void {
                $days[(int) $row->learner_id][] = substr((string) $row->day, 0, 10);
            });

        return $days;
    }

    /**
     * @param  list<string>  $days
     */
    private function countDays(array $days, Carbon $from, Carbon $to): int
    {
        $start = $from->toDateString();
        $end = $to->toDateString();

        return count(array_filter($days, fn (string $d): bool => $d >= $start && $d <= $end));
    }

    /**
     * Group average of learning days per week (an average per group, never per student shown).
     *
     * @param  list<int>  $studentIds
     * @param  array<int, list<string>>  $days
     */
    private function daysPerWeek(array $studentIds, array $days, Carbon $from, Carbon $to): ?float
    {
        if ($studentIds === []) {
            return null;
        }

        $weeks = max(1, ($from->diffInDays($to) + 1) / 7);
        $total = array_sum(array_map(fn (int $id): int => $this->countDays($days[$id] ?? [], $from, $to), $studentIds));

        return round($total / count($studentIds) / $weeks, 1);
    }

    /**
     * 8 weekly points of the group's learning days a week, oldest first.
     *
     * @param  list<int>  $studentIds
     * @param  array<int, list<string>>  $days
     * @return list<float|null>
     */
    private function weeklyDaysTrend(array $studentIds, array $days, Carbon $to): array
    {
        return array_map(fn (array $w): ?float => $this->daysPerWeek($studentIds, $days, $w[0], $w[1]), $this->weeks($to));
    }

    /**
     * @return list<array{0: Carbon, 1: Carbon}> 8 weeks ending on $to, oldest first
     */
    private function weeks(Carbon $to): array
    {
        $weeks = [];
        for ($i = self::WEEKS - 1; $i >= 0; $i--) {
            $end = $to->copy()->subWeeks($i);
            $weeks[] = [$end->copy()->subDays(6), $end];
        }

        return $weeks;
    }

    /**
     * Levels gained in the period per learner (latest snapshot ≤ end minus latest ≤ start, or the
     * first one inside the period). Learners without snapshots are left out.
     *
     * @param  list<int>  $learnerIds
     * @return array<int, float>
     */
    private function growthByLearner(array $learnerIds, Carbon $from, Carbon $to, ?int $courseId = null): array
    {
        if ($learnerIds === []) {
            return [];
        }

        $rows = DB::table('learner_progress_days')
            ->whereIn('learner_id', $learnerIds)
            ->when($courseId !== null, fn ($q) => $q->where('course_id', $courseId))
            ->where('day', '<=', $to->toDateString())
            ->orderBy('day')
            ->get(['learner_id', 'course_id', 'day', 'level_position']);

        $growth = [];
        foreach ($rows->groupBy(fn ($r) => $r->learner_id.':'.$r->course_id) as $series) {
            $start = $series->filter(fn ($r) => substr((string) $r->day, 0, 10) <= $from->toDateString())->last()
                ?? $series->first();
            $end = $series->last();
            $id = (int) $end->learner_id;
            $growth[$id] = max($growth[$id] ?? 0.0, (float) $end->level_position - (float) $start->level_position);
        }

        return $growth;
    }

    private function thresholdLabel(ReportScope $scope): string
    {
        $t = $scope->school->report_growth_threshold;

        return $t == 0.5 ? __('reports.half_level') : __('reports.levels', ['n' => rtrim(rtrim(number_format($t, 2), '0'), '.')]);
    }
}
