<?php

namespace App\Queries\School;

use App\Models\AuditLog;
use App\Models\Certificate;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportScope;
use App\Support\SchoolAuditCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * The school audit log (سجل التدقيق) as one member may see it.
 *
 * Whole-school viewers (principal, full permissions, whole-school scope) see every event of the
 * school. A staff member with a limited scope sees their own actions plus events whose subject is
 * a group, student, teacher or certificate inside their scope — never school-wide settings.
 */
class SchoolAuditQuery
{
    public const PERIODS = ['today', '7d', '30d', 'all'];

    /**
     * @return Builder<AuditLog>
     */
    public function visible(Institution $school, InstitutionMember $viewer): Builder
    {
        $query = AuditLog::query()->where('audit_logs.institution_id', $school->id);
        $scope = new ReportScope($school, $viewer, new ReportFilters);

        if (! $scope->isScoped()) {
            return $query;
        }

        $groupIds = $scope->groups()->pluck('learner_groups.id')->all();
        $learnerIds = DB::table('learner_group_learner')->whereIn('learner_group_id', $groupIds)->pluck('learner_id')->all();
        $teacherIds = DB::table('learner_group_teacher')->whereIn('learner_group_id', $groupIds)->pluck('institution_member_id')->all();
        $certificateIds = Certificate::query()->whereIn('learner_id', $learnerIds)->pluck('id')->all();

        return $query->where(function (Builder $q) use ($viewer, $groupIds, $learnerIds, $teacherIds, $certificateIds): void {
            $q->where('audit_logs.actor_id', $viewer->user_id);
            foreach ([
                (new LearnerGroup)->getMorphClass() => $groupIds,
                (new Learner)->getMorphClass() => $learnerIds,
                (new InstitutionMember)->getMorphClass() => $teacherIds,
                (new Certificate)->getMorphClass() => $certificateIds,
            ] as $type => $ids) {
                if ($ids !== []) {
                    $q->orWhere(fn (Builder $t) => $t->where('audit_logs.target_type', $type)->whereIn('audit_logs.target_id', $ids));
                }
            }
        });
    }

    /**
     * filters: search, category, period (today | 7d | 30d | all), from, to (Y-m-d; either one
     * makes the period «custom» and wins over `period`), actor (user id or "system").
     *
     * @param  Builder<AuditLog>  $query
     * @param  array<string, mixed>  $filters
     * @return array{0: Builder<AuditLog>, 1: string}
     */
    public function filter(Builder $query, array $filters, Institution $school): array
    {
        [$from, $to, $period] = $this->range($filters, $school);
        $query->when($from !== null, fn (Builder $q) => $q->where('audit_logs.occurred_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('audit_logs.occurred_at', '<=', $to));

        $category = $filters['category'] ?? 'all';
        if (in_array($category, SchoolAuditCategory::ALL, true)) {
            $query->where('audit_logs.school_category', $category);
        }

        $actor = $filters['actor'] ?? null;
        if ($actor === 'system') {
            $query->whereNull('audit_logs.actor_id');
        } elseif (is_numeric($actor)) {
            $query->where('audit_logs.actor_id', (int) $actor);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $actions = $this->actionsMatching($search);
            $query->where(function (Builder $q) use ($like, $actions, $search): void {
                $q->whereHas('actor', fn (Builder $a) => $a->where('name', 'like', $like))
                    ->orWhere('audit_logs.target_label', 'like', $like)
                    ->when($actions !== [], fn (Builder $w) => $w->orWhereIn('audit_logs.action', $actions))
                    ->when(mb_stripos(__('audit.system'), $search) !== false, fn (Builder $w) => $w->orWhereNull('audit_logs.actor_id'));
            });
        }

        return [$query, $period];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: ?Carbon, 1: ?Carbon, 2: string}
     */
    public function range(array $filters, Institution $school): array
    {
        $tz = $school->timezone ?: config('app.timezone');
        $parse = function (mixed $value, bool $end) use ($tz): ?Carbon {
            if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                return null;
            }
            $day = Carbon::createFromFormat('Y-m-d', $value, $tz);

            return ($end ? $day->endOfDay() : $day->startOfDay())->utc();
        };
        $from = $parse($filters['from'] ?? null, false);
        $to = $parse($filters['to'] ?? null, true);

        if ($from !== null || $to !== null) {
            return [$from, $to, 'custom'];
        }

        $period = in_array($filters['period'] ?? null, self::PERIODS, true) ? $filters['period'] : '7d';
        $today = Carbon::now($tz)->startOfDay();

        return match ($period) {
            'today' => [$today->utc(), null, $period],
            '7d' => [$today->subDays(6)->utc(), null, $period],
            '30d' => [$today->subDays(29)->utc(), null, $period],
            default => [null, null, 'all'],
        };
    }

    /**
     * School action keys whose sentence (ar or en) contains the text.
     *
     * @return list<string>
     */
    public function actionsMatching(string $search): array
    {
        $keys = [];
        foreach (['ar', 'en'] as $locale) {
            foreach ((array) Lang::get('audit', [], $locale) as $key => $sentence) {
                if (is_string($sentence) && str_starts_with((string) $key, 'school.') && mb_stripos(str_replace([':actor', ':target'], '', $sentence), $search) !== false) {
                    $keys[] = (string) $key;
                }
            }
        }

        return array_values(array_unique($keys));
    }
}
