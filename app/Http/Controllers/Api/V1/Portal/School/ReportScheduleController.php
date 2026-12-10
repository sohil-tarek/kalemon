<?php

namespace App\Http\Controllers\Api\V1\Portal\School;

use App\Actions\School\ManageReportSchedules;
use App\Enums\InstitutionRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Portal\School\ReportScheduleRequest;
use App\Models\InstitutionMember;
use App\Models\ReportSchedule;
use App\Services\Portal\SchoolContext;
use App\Services\Reports\ReportBuilder;
use App\Services\Reports\ReportFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Scheduled reports of the school (a sensitive action: it emails data). Audited.
 */
class ReportScheduleController extends Controller
{
    public function index(): JsonResponse
    {
        $schedules = ReportSchedule::query()->where('institution_id', $this->context()->schoolId())->orderBy('id')->get();

        return new JsonResponse([
            'data' => $schedules->map(fn (ReportSchedule $s): array => $this->present($s))->all(),
            'meta' => ['active_count' => $schedules->where('status', ReportSchedule::ACTIVE)->count(), 'timezone' => $this->context()->school()->timezone],
        ], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * Who can receive scheduled reports: active staff of the school (teachers and parents never).
     */
    public function recipients(): JsonResponse
    {
        $staff = InstitutionMember::query()->where('institution_id', $this->context()->schoolId())
            ->whereIn('role', InstitutionRole::staff())->where('status', UserStatus::Active)
            ->with('user:id,name,email')->get()->sortBy(fn (InstitutionMember $m) => $m->user?->name)->values();

        return new JsonResponse(['data' => $staff->map(fn (InstitutionMember $m): array => [
            'id' => $m->id,
            'name' => $m->user?->name,
            'email' => $m->user?->email,
            'role' => $m->role->value,
        ])->all()], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function store(ReportScheduleRequest $request, ManageReportSchedules $manage, ReportBuilder $reports): JsonResponse
    {
        $reports->ensureAllowed($request->validated('report_id'), $this->context()->member);

        return new JsonResponse(['data' => $this->present($manage->create($this->context()->school(), $request->scheduleData()))], 201, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function update(ReportScheduleRequest $request, string $schedule, ManageReportSchedules $manage, ReportBuilder $reports): JsonResponse
    {
        $found = $this->find($schedule);
        $reports->ensureAllowed($request->validated('report_id', $found->report_id), $this->context()->member);

        return new JsonResponse(['data' => $this->present($manage->update($found, $request->scheduleData(), $this->context()->school()))], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function pause(string $schedule, ManageReportSchedules $manage): JsonResponse
    {
        return new JsonResponse(['data' => $this->present($manage->pause($this->find($schedule), $this->context()->school()))], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function resume(string $schedule, ManageReportSchedules $manage): JsonResponse
    {
        return new JsonResponse(['data' => $this->present($manage->resume($this->find($schedule), $this->context()->school()))], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function destroy(string $schedule, ManageReportSchedules $manage): Response
    {
        $manage->delete($this->find($schedule), $this->context()->school());

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ReportSchedule $s): array
    {
        $school = $this->context()->school();
        $recipients = InstitutionMember::query()->whereKey($s->recipient_ids ?? [])->with('user:id,name')->get()
            ->map(fn (InstitutionMember $m): array => ['id' => $m->id, 'name' => $m->user?->name])->values()->all();
        $weekday = $s->weekday === null ? null : ReportSchedule::WEEKDAYS[$s->weekday];

        return [
            'type' => 'report-schedules',
            'id' => (string) $s->id,
            'attributes' => [
                'report_id' => $s->report_id,
                'report_title' => __("reports.catalog.{$s->report_id}.title"),
                'frequency' => $s->frequency,
                'format' => $s->format,
                'send_at' => ($weekday ?? 'first_of_month').'_'.$s->send_time,
                'send_at_label' => ($weekday === null ? __('reports.first_of_month') : __('reports.weekdays.'.$weekday)).' '.$s->send_time,
                'timezone' => $school->timezone,
                'recipients' => $recipients,
                'filters' => $s->filters,
                'filters_label' => ReportFilters::from($s->filters ?? [])->label($school),
                'status' => $s->status,
                'paused_reason' => $s->paused_reason,
                'next_run_at' => $s->status === ReportSchedule::ACTIVE ? $s->next_run_at?->toIso8601String() : null,
                'last_run_at' => $s->last_run_at?->toIso8601String(),
            ],
        ];
    }

    private function context(): SchoolContext
    {
        return app(SchoolContext::class);
    }

    private function find(string $id): ReportSchedule
    {
        return ReportSchedule::query()->where('institution_id', $this->context()->schoolId())->findOrFail((int) $id);
    }
}
