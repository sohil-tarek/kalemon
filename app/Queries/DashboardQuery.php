<?php

namespace App\Queries;

use App\Enums\AuditCategory;
use App\Enums\ContentStatus;
use App\Enums\ImportStatus;
use App\Enums\InvitationStatus;
use App\Enums\PlatformRole;
use App\Enums\ProposalStatus;
use App\Enums\SchoolRequestStatus;
use App\Models\AuditLog;
use App\Models\ContentTypeProposal;
use App\Models\Course;
use App\Models\Division;
use App\Models\ExcelImport;
use App\Models\Institution;
use App\Models\Invitation;
use App\Models\Learner;
use App\Models\Lesson;
use App\Models\SchoolRequest;
use App\Models\UnitOutcome;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The platform home (docs/business.md §7): headline numbers, course health, the decision queue
 * (يحتاج قرارك) and recent activity. Everything is derived with grouped counts, no N+1.
 */
class DashboardQuery
{
    /**
     * @return array<string, mixed>
     */
    public function get(User $viewer): array
    {
        $health = $this->courseHealth();

        return [
            'stats' => $this->stats(),
            'course_health' => $health,
            'decision_queue' => [
                'pending_imports' => ExcelImport::query()->whereIn('status', [ImportStatus::Uploaded, ImportStatus::Validated])->count(),
                'open_school_requests' => SchoolRequest::query()->where('status', SchoolRequestStatus::Open)->count(),
                'pending_content_type_proposals' => ContentTypeProposal::query()->where('status', ProposalStatus::Pending)->count(),
                'outcome_gaps' => array_sum(array_column($health, 'outcome_gaps')),
            ],
            'recent_activity' => $this->recentActivity($viewer),
            'generated_at' => now()->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stats(): array
    {
        $institutions = Institution::query()->select('status', DB::raw('count(*) as total'))->groupBy('status')->pluck('total', 'status');
        $learners = Learner::query()->toBase()->selectRaw(
            'sum(case when institution_id is null then 1 else 0 end) as independent,
             sum(case when institution_id is not null then 1 else 0 end) as students,
             sum(case when last_active_at >= ? then 1 else 0 end) as active_this_month,
             sum(case when guardian_id is not null then 1 else 0 end) as with_guardian',
            [now()->startOfMonth()],
        )->first();

        return [
            'institutions' => [
                'total' => (int) $institutions->sum(),
                'active' => (int) ($institutions['active'] ?? 0),
                'trial' => (int) ($institutions['trial'] ?? 0),
                'suspended' => (int) ($institutions['suspended'] ?? 0),
            ],
            'courses' => Course::query()->count(),
            'published_lessons' => Lesson::query()
                ->whereIn('course_version_id', Course::query()->whereNotNull('published_version_id')->select('published_version_id'))
                ->where('status', ContentStatus::Published)
                ->count(),
            'independent_learners' => (int) ($learners->independent ?? 0),
            'school_students' => (int) ($learners->students ?? 0),
            'active_this_month' => (int) ($learners->active_this_month ?? 0),
            'pending_invitations' => Invitation::query()->where('status', InvitationStatus::Pending)->where('expires_at', '>', now())->count(),
            'children_with_guardian' => (int) ($learners->with_guardian ?? 0),
        ];
    }

    /**
     * Per course, on its published version (or its draft while it was never published).
     *
     * @return list<array<string, mixed>>
     */
    private function courseHealth(): array
    {
        $courses = Course::query()->orderBy('name')->get(['id', 'code', 'name', 'status', 'published_version_id', 'draft_version_id']);
        $versions = $courses->mapWithKeys(fn (Course $course): array => [$course->id => $course->published_version_id ?? $course->draft_version_id])->filter();
        $ids = $versions->values()->all();

        $divisions = Division::query()->whereIn('course_version_id', $ids)->groupBy('course_version_id')
            ->selectRaw('course_version_id, count(*) as total')->pluck('total', 'course_version_id');
        $lessons = Lesson::query()->whereIn('course_version_id', $ids)->where('status', '!=', ContentStatus::Archived)->groupBy('course_version_id')
            ->selectRaw('course_version_id, count(*) as total, sum(case when status = ? then 1 else 0 end) as published', [ContentStatus::Published->value])
            ->get()->keyBy('course_version_id');
        $gaps = UnitOutcome::query()->whereIn('course_version_id', $ids)->where('status', '!=', ContentStatus::Archived)->doesntHave('lessonOutcomes')
            ->groupBy('course_version_id')->selectRaw('course_version_id, count(*) as total')->pluck('total', 'course_version_id');
        $institutions = DB::table('institution_course')->where('is_enabled', true)->groupBy('course_id')
            ->selectRaw('course_id, count(*) as total')->pluck('total', 'course_id');

        return $courses->map(function (Course $course) use ($versions, $divisions, $lessons, $gaps, $institutions): array {
            $version = $versions[$course->id] ?? null;

            return [
                'course_id' => $course->id,
                'code' => $course->code,
                'name' => $course->name,
                'status' => $course->status->value,
                'version_id' => $version,
                'is_published' => $course->published_version_id !== null,
                'divisions' => (int) ($divisions[$version] ?? 0),
                'lessons_total' => (int) ($lessons[$version]->total ?? 0),
                'lessons_published' => (int) ($lessons[$version]->published ?? 0),
                'outcome_gaps' => (int) ($gaps[$version] ?? 0),
                'institutions' => (int) ($institutions[$course->id] ?? 0),
            ];
        })->values()->all();
    }

    /**
     * The latest log rows. Only the owner sees access and team entries here.
     *
     * @return list<array<string, mixed>>
     */
    private function recentActivity(User $viewer): array
    {
        return AuditLog::query()
            ->with('actor:id,name')
            ->when(! $viewer->hasPlatformRole(PlatformRole::Owner), fn ($query) => $query->whereIn('category', [AuditCategory::Content, AuditCategory::Institutions]))
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (AuditLog $log): array => [
                'id' => $log->id,
                'occurred_at' => $log->occurred_at?->toIso8601ZuluString(),
                'category' => $log->category->value,
                'action' => $log->action,
                'sentence' => AuditLogQuery::sentence($log),
            ])->all();
    }
}
