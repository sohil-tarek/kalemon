<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Exceptions\BusinessRuleException;
use App\Models\Certificate;
use App\Models\CertificateEvent;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\User;
use App\Notifications\CertificateDecisionNotification;
use App\Support\Audit;
use App\Support\CertificateTemplate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * School portal · certificates (/school/badges, «الشهادات» tab).
 *
 * Three types: level_completion and course_completion are issued by the system (see autoIssue),
 * excellence by hand. Who may issue by hand follows the school's policy: teacher_free,
 * teacher_with_approval (waits in «بانتظار اعتمادك» before the student sees it) or admin_only.
 * Each type can be switched off. A certificate keeps a snapshot of the template it was issued
 * with. The school can revoke one (with a reason): its share link stops working.
 */
class ManageCertificates
{
    public const POLICIES = ['teacher_free', 'teacher_with_approval', 'admin_only'];

    public const PERIODS = ['7d' => 7, '30d' => 30, '90d' => 90, '365d' => 365];

    /**
     * @return list<array{type: string, enabled: bool, label: string, trigger: string}>
     */
    public function types(Institution $school): array
    {
        return array_map(fn (string $type): array => [
            'type' => $type,
            'enabled' => $this->enabled($school, $type),
            'label' => __('school_badges.types.'.$type),
            'trigger' => __('school_badges.triggers.'.$type),
        ], Certificate::TYPES);
    }

    public function enabled(Institution $school, string $type): bool
    {
        return (bool) (($school->certificate_types ?? [])[$type] ?? true);
    }

    /**
     * @param  array<string, bool>  $types
     */
    public function setTypes(Institution $school, array $types): void
    {
        $before = array_column($this->types($school), 'enabled', 'type');
        $after = array_merge($before, array_intersect_key($types, array_flip(Certificate::TYPES)));
        if ($before === $after) {
            return;
        }

        DB::transaction(function () use ($school, $before, $after): void {
            $school->update(['certificate_types' => $after]);
            Audit::record('school.certificate_types_changed', AuditCategory::Content, $school, $school->name, ['before' => $before, 'after' => $after], $school->id);
        });
    }

    public function setPolicy(Institution $school, string $policy): void
    {
        $before = $school->certificate_issue_policy;
        if ($before === $policy) {
            return;
        }

        DB::transaction(function () use ($school, $before, $policy): void {
            $school->update(['certificate_issue_policy' => $policy]);
            Audit::record('school.certificate_policy_changed', AuditCategory::Content, $school, $school->name, ['before' => $before, 'after' => $policy], $school->id);
        });
    }

    /**
     * @param  array<string, mixed>  $template
     */
    public function setTemplate(Institution $school, array $template): void
    {
        $before = CertificateTemplate::of($school);
        $after = array_replace_recursive($before, $template);

        DB::transaction(function () use ($school, $before, $after): void {
            $school->update(['certificate_template' => $after]);
            Audit::record('school.certificate_template_changed', AuditCategory::Content, $school, $school->name, ['before' => $before, 'after' => $after], $school->id);
        });
    }

    /**
     * An excellence certificate issued by hand — by the administration (issued at once) or by a
     * teacher of one of the student's groups (per the policy).
     */
    public function issueExcellence(Institution $school, Learner $learner, string $reason, User $issuer, ?InstitutionMember $teacher = null): Certificate
    {
        if (! $this->enabled($school, 'excellence')) {
            throw BusinessRuleException::make('CERTIFICATE_TYPE_DISABLED', 409);
        }

        $groups = $learner->groups()->open()->with(['course:id,name', 'teachers.user:id,name'])->get();
        $pending = false;

        if ($teacher !== null) {
            if ($school->certificate_issue_policy === 'admin_only') {
                throw BusinessRuleException::make('CERTIFICATE_ISSUE_ADMIN_ONLY', 403);
            }
            $groups = $groups->filter(fn (LearnerGroup $g): bool => $g->teachers->contains('id', $teacher->id));
            if ($groups->isEmpty()) {
                throw BusinessRuleException::make('NOT_YOUR_STUDENT', 403);
            }
            $pending = $school->certificate_issue_policy === 'teacher_with_approval';
        }

        $group = $groups->first();

        return DB::transaction(function () use ($school, $learner, $reason, $issuer, $teacher, $pending, $group): Certificate {
            $certificate = Certificate::query()->create([
                'institution_id' => $school->id,
                'learner_id' => $learner->id,
                'learner_group_id' => $group?->id,
                'student_name' => $learner->name,
                'group_name' => $group?->name,
                'course_id' => $group?->course_id,
                'type' => 'excellence',
                'title' => __('school_badges.titles.excellence', [], 'ar'),
                'description' => Str::limit($reason, 480, ''),
                'issued_by_type' => $teacher === null ? 'admin' : 'teacher',
                'issued_by' => $issuer->id,
                'approval_status' => $pending ? 'pending' : 'approved',
                'issued_at' => $pending ? null : now(),
                'template' => CertificateTemplate::snapshot($school, $group),
            ]);

            Audit::record($pending ? 'school.certificate_requested' : 'school.certificate_issued', AuditCategory::Content, $certificate, $learner->name, ['type' => 'excellence'], $school->id);

            return $certificate;
        });
    }

    public function approve(Institution $school, Certificate $certificate): Certificate
    {
        $this->ensurePending($certificate);

        DB::transaction(function () use ($school, $certificate): void {
            $certificate->update(['approval_status' => 'approved', 'issued_at' => now(), 'decided_by' => request()->user()?->getKey(), 'decided_at' => now()]);
            Audit::record('school.certificate_approved', AuditCategory::Content, $certificate, $certificate->student_name, [], $school->id);
        });
        $certificate->issuer?->notify(new CertificateDecisionNotification($certificate, 'approved'));

        return $certificate;
    }

    public function reject(Institution $school, Certificate $certificate, string $note): Certificate
    {
        $this->ensurePending($certificate);

        DB::transaction(function () use ($school, $certificate, $note): void {
            $certificate->update(['approval_status' => 'rejected', 'rejection_note' => $note, 'decided_by' => request()->user()?->getKey(), 'decided_at' => now()]);
            Audit::record('school.certificate_rejected', AuditCategory::Content, $certificate, $certificate->student_name, ['note' => $note], $school->id);
        });
        $certificate->issuer?->notify(new CertificateDecisionNotification($certificate, 'rejected'));

        return $certificate;
    }

    /**
     * Withdraws an issued certificate: hidden from the student and guardians, share link dead.
     */
    public function revoke(Institution $school, Certificate $certificate, string $reason): Certificate
    {
        if (! $certificate->isIssued()) {
            throw BusinessRuleException::make('CERTIFICATE_NOT_ISSUED', 409);
        }

        DB::transaction(function () use ($school, $certificate, $reason): void {
            $certificate->update(['revoked_at' => now(), 'revoked_by' => request()->user()?->getKey(), 'revoke_reason' => $reason, 'share_token' => null]);
            Audit::record('school.certificate_revoked', AuditCategory::Content, $certificate, $certificate->student_name, ['reason' => $reason], $school->id);
        });

        return $certificate;
    }

    /**
     * Turns the share link on (a long random token, kept until revoked) and records the share.
     * A first share without a download goes straight to `shared`.
     */
    public function share(Certificate $certificate, ?User $actor, string $actorType): Certificate
    {
        $this->ensureIssued($certificate);

        if ($certificate->share_token === null) {
            $certificate->share_token = Str::random(48);
        }
        $this->record($certificate, 'shared', $actor, $actorType);

        return $certificate;
    }

    /**
     * Kills the current link; the next share makes a new one.
     */
    public function unshare(Certificate $certificate): Certificate
    {
        $certificate->update(['share_token' => null]);

        return $certificate;
    }

    public function downloaded(Certificate $certificate, ?User $actor, string $actorType): void
    {
        $this->ensureIssued($certificate);
        $this->record($certificate, 'downloaded', $actor, $actorType);
    }

    /**
     * The automatic engine: a level is mastered when every outcome of every unit of the level
     * (published version of the course) reaches the school's threshold (80% by default); the
     * course when every level that has outcomes is mastered. Never issues the same certificate
     * twice (a rejected or revoked one is not reissued).
     *
     * @return int certificates issued
     */
    public function autoIssue(?Institution $only = null): int
    {
        $issued = 0;
        $structure = [];

        $schools = Institution::query()->when($only !== null, fn ($q) => $q->whereKey($only->id))->get();
        foreach ($schools as $school) {
            $levelOn = $this->enabled($school, 'level_completion');
            $courseOn = $this->enabled($school, 'course_completion');
            if (! $levelOn && ! $courseOn) {
                continue;
            }

            $threshold = (float) $school->level_mastery_threshold;

            DB::table('enrollments')->join('learners', 'learners.id', '=', 'enrollments.learner_id')
                ->where('learners.institution_id', $school->id)->where('enrollments.status', 'active')
                ->select('enrollments.learner_id', 'enrollments.course_id')->orderBy('enrollments.id')
                ->chunk(500, function ($rows) use ($school, $threshold, $levelOn, $courseOn, &$structure, &$issued): void {
                    foreach ($rows as $row) {
                        $levels = $structure[$row->course_id] ??= $this->levels((int) $row->course_id);
                        if ($levels === []) {
                            continue;
                        }

                        $mastery = DB::table('outcome_mastery')->where('learner_id', $row->learner_id)
                            ->whereIn('unit_outcome_uid', array_merge(...array_column($levels, 'outcomes')))
                            ->pluck('mastery_level', 'unit_outcome_uid');
                        $mastered = array_filter($levels, fn (array $l): bool => collect($l['outcomes'])->every(fn (string $uid): bool => (float) ($mastery[$uid] ?? 0) >= $threshold));

                        $existing = Certificate::query()->where('learner_id', $row->learner_id)->where('course_id', $row->course_id)
                            ->whereIn('type', ['level_completion', 'course_completion'])->get(['type', 'division_uid']);

                        foreach ($mastered as $level) {
                            if ($levelOn && ! $existing->contains(fn ($c) => $c->type === 'level_completion' && $c->division_uid === $level['uid'])) {
                                $this->issueAuto($school, (int) $row->learner_id, (int) $row->course_id, 'level_completion', $level);
                                $issued++;
                            }
                        }
                        if ($courseOn && count($mastered) === count($levels) && ! $existing->contains('type', 'course_completion')) {
                            $this->issueAuto($school, (int) $row->learner_id, (int) $row->course_id, 'course_completion', null);
                            $issued++;
                        }
                    }
                });
        }

        return $issued;
    }

    /**
     * KPIs of the certificates tab.
     *
     * @return array<string, mixed>
     */
    public function stats(Institution $school, string $period): array
    {
        $since = self::since($period);
        $base = Certificate::query()->where('institution_id', $school->id)->issued()
            ->when($since !== null, fn ($q) => $q->where('issued_at', '>=', $since));
        $byType = (clone $base)->groupBy('type')->pluck(DB::raw('count(*)'), 'type');
        $withEvent = fn (string $event): int => (clone $base)->whereHas('events', fn ($q) => $q->where('event', $event))->count();

        return [
            'period' => $period,
            'issued' => (int) $byType->sum(),
            'by_type' => [
                'level' => (int) ($byType['level_completion'] ?? 0),
                'course' => (int) ($byType['course_completion'] ?? 0),
                'excellence' => (int) ($byType['excellence'] ?? 0),
            ],
            'downloaded' => $withEvent('downloaded'),
            'shared' => $withEvent('shared'),
            'shared_by_guardians' => (clone $base)->whereHas('events', fn ($q) => $q->where('event', 'shared')->where('actor_type', 'guardian'))->count(),
            'pending_approval' => Certificate::query()->where('institution_id', $school->id)->where('approval_status', 'pending')->count(),
        ];
    }

    public static function since(string $period): ?Carbon
    {
        return isset(self::PERIODS[$period]) ? now()->subDays(self::PERIODS[$period])->startOfDay() : null;
    }

    /**
     * Levels of the course's published version with their outcome uids (levels without outcomes
     * are left out: they cannot be mastered).
     *
     * @return list<array{uid: string, name: string, outcomes: list<string>}>
     */
    private function levels(int $courseId): array
    {
        $version = Course::query()->whereKey($courseId)->value('published_version_id');
        if ($version === null) {
            return [];
        }

        $outcomes = DB::table('unit_outcomes')->join('units', 'units.id', '=', 'unit_outcomes.unit_id')
            ->where('unit_outcomes.course_version_id', $version)
            ->select('units.division_id', 'unit_outcomes.uid')->get()->groupBy('division_id');

        return DB::table('divisions')->where('course_version_id', $version)->orderBy('sort_order')->get(['id', 'uid', 'name'])
            ->filter(fn ($d): bool => isset($outcomes[$d->id]))
            ->map(fn ($d): array => ['uid' => $d->uid, 'name' => $d->name, 'outcomes' => $outcomes[$d->id]->pluck('uid')->all()])
            ->values()->all();
    }

    /**
     * @param  array{uid: string, name: string}|null  $level
     */
    private function issueAuto(Institution $school, int $learnerId, int $courseId, string $type, ?array $level): void
    {
        $learner = Learner::query()->findOrFail($learnerId);
        $course = Course::query()->findOrFail($courseId);
        $group = $learner->groups()->open()->where('learner_groups.course_id', $courseId)->with('teachers.user:id,name')->first();
        $stage = $course->division_type?->value === 'stages';

        $certificate = Certificate::query()->create([
            'institution_id' => $school->id,
            'learner_id' => $learner->id,
            'learner_group_id' => $group?->id,
            'student_name' => $learner->name,
            'group_name' => $group?->name,
            'course_id' => $course->id,
            'division_uid' => $level['uid'] ?? null,
            'type' => $type,
            'title' => __('school_badges.titles.'.($type === 'level_completion' && $stage ? 'stage_completion' : $type), [], 'ar'),
            'description' => $type === 'level_completion'
                ? __('school_badges.descriptions.level', ['course' => $course->name, 'level' => $level['name'] ?? ''], 'ar')
                : __('school_badges.descriptions.course', ['course' => $course->name], 'ar'),
            'issued_by_type' => 'system',
            'approval_status' => 'approved',
            'issued_at' => now(),
            'template' => CertificateTemplate::snapshot($school, $group),
        ]);

        Audit::record('school.certificate_issued', AuditCategory::Content, $certificate, $learner->name, ['type' => $type, 'by' => 'system'], $school->id);
    }

    private function record(Certificate $certificate, string $event, ?User $actor, string $actorType): void
    {
        DB::transaction(function () use ($certificate, $event, $actor, $actorType): void {
            CertificateEvent::query()->create(['certificate_id' => $certificate->id, 'event' => $event, 'actor_id' => $actor?->id, 'actor_type' => $actorType, 'occurred_at' => now()]);
            if (Certificate::STATUS_RANK[$event] > Certificate::STATUS_RANK[$certificate->status]) {
                $certificate->status = $event;
            }
            $certificate->save();
        });
    }

    private function ensurePending(Certificate $certificate): void
    {
        if ($certificate->approval_status !== 'pending') {
            throw BusinessRuleException::make('CERTIFICATE_NOT_PENDING', 409);
        }
    }

    private function ensureIssued(Certificate $certificate): void
    {
        if (! $certificate->isIssued()) {
            throw BusinessRuleException::make('CERTIFICATE_NOT_ISSUED', 409);
        }
    }
}
