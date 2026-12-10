<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Enums\InstitutionRole;
use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\ReportSchedule;
use App\Notifications\ScheduledReportNotification;
use App\Services\Reports\ReportBuilder;
use App\Services\Reports\ReportExporter;
use App\Services\Reports\ReportFilters;
use App\Services\Reports\ReportScope;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Scheduled reports: emailed to school staff (only staff) weekly / monthly / quarterly, in the
 * school's timezone, with a snapshot of the filters. Each recipient gets the report as THEIR scope
 * and permissions allow (a recipient who may not see it is skipped). Disabled or removed staff
 * are dropped from the recipients; with nobody left the schedule pauses itself.
 */
class ManageReportSchedules
{
    public function __construct(private ReportBuilder $reports, private ReportExporter $exporter) {}

    /**
     * @param  array<string, mixed>  $data  report_id, frequency, format, weekday?, send_time, recipient_ids, filters
     */
    public function create(Institution $school, array $data): ReportSchedule
    {
        return DB::transaction(function () use ($school, $data): ReportSchedule {
            $schedule = new ReportSchedule([...$data, 'institution_id' => $school->id, 'status' => ReportSchedule::ACTIVE, 'created_by' => request()->user()?->getKey()]);
            $schedule->next_run_at = self::nextRun($schedule, $school);
            $schedule->save();

            Audit::record('school.report_schedule_created', AuditCategory::Access, $schedule, $data['report_id'], $this->snapshot($schedule), $school->id);

            return $schedule;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ReportSchedule $schedule, array $data, Institution $school): ReportSchedule
    {
        return DB::transaction(function () use ($schedule, $data, $school): ReportSchedule {
            $before = $this->snapshot($schedule);
            $schedule->fill($data);
            if ($schedule->frequency !== 'weekly') {
                $schedule->weekday = null;
            }
            $schedule->next_run_at = self::nextRun($schedule, $school);
            $schedule->save();

            Audit::record('school.report_schedule_updated', AuditCategory::Access, $schedule, $schedule->report_id, ['before' => $before, 'after' => $this->snapshot($schedule)], $school->id);

            return $schedule;
        });
    }

    public function pause(ReportSchedule $schedule, Institution $school, string $reason = 'manual'): ReportSchedule
    {
        $schedule->update(['status' => ReportSchedule::PAUSED, 'paused_reason' => $reason]);
        Audit::record('school.report_schedule_paused', AuditCategory::Access, $schedule, $schedule->report_id, ['reason' => $reason], $school->id);

        return $schedule;
    }

    public function resume(ReportSchedule $schedule, Institution $school): ReportSchedule
    {
        if ($this->activeRecipients($schedule) === []) {
            throw BusinessRuleException::make('SCHEDULE_NO_RECIPIENTS', 409);
        }

        $schedule->fill(['status' => ReportSchedule::ACTIVE, 'paused_reason' => null]);
        $schedule->next_run_at = self::nextRun($schedule, $school);
        $schedule->save();
        Audit::record('school.report_schedule_resumed', AuditCategory::Access, $schedule, $schedule->report_id, [], $school->id);

        return $schedule;
    }

    public function delete(ReportSchedule $schedule, Institution $school): void
    {
        Audit::record('school.report_schedule_deleted', AuditCategory::Access, null, $schedule->report_id, $this->snapshot($schedule), $school->id);
        $schedule->delete();
    }

    /**
     * Sends every schedule that is due (run by the scheduler every few minutes).
     */
    public function sendDue(): int
    {
        $sent = 0;

        ReportSchedule::query()->where('status', ReportSchedule::ACTIVE)->where('next_run_at', '<=', now())
            ->with('institution')->get()
            ->each(function (ReportSchedule $schedule) use (&$sent): void {
                try {
                    $sent += $this->send($schedule);
                } catch (Throwable $e) {
                    report($e);
                }
            });

        return $sent;
    }

    /**
     * Sends one schedule now; returns the number of emails.
     */
    public function send(ReportSchedule $schedule): int
    {
        $school = $schedule->institution;
        $recipients = $this->activeRecipients($schedule);

        if ($recipients !== $schedule->recipient_ids) {
            $schedule->recipient_ids = $recipients;
            if ($recipients === []) {
                $schedule->save();
                $this->pause($schedule, $school, 'no_recipients');

                return 0;
            }
        }

        $sent = 0;
        $format = $schedule->format === 'pdf' && ! ReportExporter::pdfAvailable() ? 'xlsx' : $schedule->format;

        foreach (InstitutionMember::query()->whereKey($recipients)->with('user')->get() as $member) {
            $scope = new ReportScope($school, $member, ReportFilters::from($schedule->filters ?? []));

            try {
                $report = $this->reports->build($schedule->report_id, $scope);
            } catch (BusinessRuleException) {
                continue; // this recipient may not see this report
            }

            $file = $this->exporter->export($report, $format);
            $member->user->notify(new ScheduledReportNotification($report['title'], $report['applied_filters_label'], $school->name, base64_encode($file['content']), $file['filename'], $file['mime']));
            $sent++;
        }

        $schedule->last_run_at = now();
        $schedule->next_run_at = self::nextRun($schedule, $school, now()->addMinute());
        $schedule->save();

        Audit::record('school.report_schedule_sent', AuditCategory::Access, $schedule, $schedule->report_id, ['emails' => $sent], $school->id);

        return $sent;
    }

    /**
     * Staff of the school still active (not teachers, not disabled, not removed).
     *
     * @return list<int>
     */
    public function activeRecipients(ReportSchedule $schedule): array
    {
        $ids = array_map('intval', $schedule->recipient_ids ?? []);
        $active = InstitutionMember::query()
            ->where('institution_id', $schedule->institution_id)
            ->whereIn('role', InstitutionRole::staff())
            ->where('status', UserStatus::Active)
            ->whereKey($ids)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_filter($ids, fn (int $id): bool => in_array($id, $active, true)));
    }

    /**
     * Next send time (UTC) after $after, in the school's timezone: weekly on the weekday, monthly
     * on the 1st, quarterly on the 1st of Jan / Apr / Jul / Oct — at send_time.
     */
    public static function nextRun(ReportSchedule $schedule, Institution $school, ?Carbon $after = null): Carbon
    {
        $tz = $school->timezone ?: config('app.timezone');
        $after = ($after ?? now())->copy()->setTimezone($tz);
        [$h, $m] = array_map('intval', explode(':', $schedule->send_time ?: '07:00'));

        $candidate = match ($schedule->frequency) {
            'weekly' => (function () use ($after, $schedule, $h, $m): Carbon {
                $day = $after->copy()->setTime($h, $m);
                while ($day->dayOfWeek !== (int) $schedule->weekday || $day->lte($after)) {
                    $day->addDay()->setTime($h, $m);
                }

                return $day;
            })(),
            'quarterly' => (function () use ($after, $h, $m): Carbon {
                $day = $after->copy()->startOfMonth()->setTime($h, $m);
                while (! in_array($day->month, [1, 4, 7, 10], true) || $day->lte($after)) {
                    $day->addMonthNoOverflow()->startOfMonth()->setTime($h, $m);
                }

                return $day;
            })(),
            default => (function () use ($after, $h, $m): Carbon {
                $day = $after->copy()->startOfMonth()->setTime($h, $m);

                return $day->lte($after) ? $day->addMonthNoOverflow()->startOfMonth()->setTime($h, $m) : $day;
            })(),
        };

        return $candidate->utc();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(ReportSchedule $schedule): array
    {
        return [
            'report_id' => $schedule->report_id,
            'frequency' => $schedule->frequency,
            'format' => $schedule->format,
            'weekday' => $schedule->weekday,
            'send_time' => $schedule->send_time,
            'recipient_ids' => $schedule->recipient_ids,
            'filters' => $schedule->filters,
        ];
    }
}
