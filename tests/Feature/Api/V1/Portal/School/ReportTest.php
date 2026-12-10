<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Actions\School\ManageReportSchedules;
use App\Enums\InstitutionRole;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\ReportSchedule;
use App\Notifications\ScheduledReportNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Mpdf\Mpdf;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $admin;

    private Course $bareq;

    private Course $noor;

    private LearnerGroup $bareqGroup;

    private LearnerGroup $noorGroup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'ar');
        $this->school = Institution::factory()->create(['timezone' => 'Asia/Riyadh']);
        $this->admin = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        $this->bareq = Course::factory()->create(['name' => 'بارق']);
        $this->noor = Course::factory()->create(['name' => 'نور']);
        $this->bareqGroup = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $this->bareq->id, 'name' => 'بارق L1-أ', 'grade_level' => 5]);
        $this->noorGroup = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $this->noor->id, 'name' => 'نور الصف الثامن', 'grade_level' => 8]);
        Cache::flush();
        Sanctum::actingAs($this->admin->user, ['school', 'portal:school_admin']);
    }

    /**
     * @return list<Learner>
     */
    private function students(LearnerGroup $group, int $count): array
    {
        $students = Learner::factory()->count($count)->student($this->school)->create()->all();
        $group->learners()->attach(array_map(fn (Learner $l) => $l->id, $students));

        return $students;
    }

    private function active(Learner $learner, int $daysAgo): void
    {
        DB::table('learner_activity_days')->insertOrIgnore(['learner_id' => $learner->id, 'institution_id' => $this->school->id, 'day' => now('Asia/Riyadh')->subDays($daysAgo)->toDateString()]);
    }

    private function progress(Learner $learner, Course $course, int $daysAgo, float $position): void
    {
        DB::table('learner_progress_days')->insert(['learner_id' => $learner->id, 'course_id' => $course->id, 'day' => now('Asia/Riyadh')->subDays($daysAgo)->toDateString(), 'level_position' => $position]);
    }

    private function staff(array $attributes = []): InstitutionMember
    {
        return InstitutionMember::factory()->create(['institution_id' => $this->school->id, 'role' => InstitutionRole::Coordinator, ...$attributes]);
    }

    #[Test]
    public function the_catalog_follows_the_permissions(): void
    {
        $this->getJson('/api/v1/portal/school/reports/catalog')
            ->assertOk()
            ->assertJsonCount(6, 'data')
            ->assertJsonPath('data.1.id', 'R-31')
            ->assertJsonPath('data.1.attributes.is_default', true);

        $coordinator = $this->staff();
        Sanctum::actingAs($coordinator->user, ['school', 'portal:staff']);
        $ids = collect($this->getJson('/api/v1/portal/school/reports/catalog')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame(['R-30', 'R-31', 'R-32', 'R-33'], $ids, 'Teachers and audit reports need a delegation.');
        $this->getJson('/api/v1/portal/school/reports/R-35')->assertForbidden();
        $this->getJson('/api/v1/portal/school/reports/R-34')->assertNotFound();

        $coordinator->update(['delegated_permissions' => ['reports_sensitive']]);
        $this->getJson('/api/v1/portal/school/reports/R-35')->assertOk();

        $teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        Sanctum::actingAs($teacher->user, ['school', 'portal:teacher']);
        $this->getJson('/api/v1/portal/school/reports/catalog')->assertForbidden();
    }

    #[Test]
    public function growth_counts_students_per_group_never_per_student(): void
    {
        [$a, $b, $c, $d] = $this->students($this->bareqGroup, 4);
        $this->progress($a, $this->bareq, 40, 1.0);
        $this->progress($a, $this->bareq, 0, 1.8);   // +0.8 → advanced
        $this->progress($b, $this->bareq, 40, 1.0);
        $this->progress($b, $this->bareq, 0, 1.2);   // +0.2
        $this->progress($c, $this->bareq, 10, 2.0);
        $this->progress($c, $this->bareq, 0, 2.5);   // +0.5 inside the period → advanced
        foreach ([0, 1, 2, 3, 8, 9] as $day) {
            $this->active($a, $day);
        }
        $this->active($d, 2);

        $report = $this->getJson('/api/v1/portal/school/reports/R-31?period=last_30_days&course=all')
            ->assertOk()
            ->assertJsonPath('data.attributes.applied_filters_label', 'آخر 30 يومًا · المدرسة كاملة')
            ->assertJsonPath('data.attributes.columns.3.label', 'تقدّموا نصف مستوى فأكثر')
            ->json('data.attributes');

        $row = collect($report['rows'])->firstWhere('group.id', $this->bareqGroup->id);
        $this->assertSame(4, $row['students']);
        $this->assertSame(['count' => 2, 'pct' => 50], $row['advanced']);
        $this->assertEqualsWithDelta(7 / 4 / (30 / 7), $row['learning_days_weekly'], 0.1);
        $this->assertCount(8, $row['trend']);
        $this->assertArrayNotHasKey('student', $row);

        $empty = collect($report['rows'])->firstWhere('group.id', $this->noorGroup->id);
        $this->assertNull($empty['advanced'], 'No data shows «—», not 0.');
    }

    #[Test]
    public function usage_compares_with_the_school_target(): void
    {
        $this->school->update(['report_weekly_days_target' => 1]);
        [$a, $b] = $this->students($this->bareqGroup, 2);
        foreach ([0, 1, 2, 3, 4, 5, 6] as $day) {
            $this->active($a, $day);
        }

        $row = collect($this->getJson('/api/v1/portal/school/reports/R-32?period=last_7_days&group='.$this->bareqGroup->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.subtitle_note', 'الهدف: 1 أيام تعلّم أسبوعيًا')
            ->assertJsonCount(1, 'data.attributes.rows')
            ->json('data.attributes.rows'))->first();

        $this->assertSame(3.5, $row['learning_days_weekly']);
        $this->assertSame(1, $row['below_target']);
        $this->assertContains($row['learning_mode'], ['class', 'hybrid', 'self']);
    }

    #[Test]
    public function the_school_dashboard_and_attendance_show_dashes_without_data(): void
    {
        [$a, $b] = $this->students($this->bareqGroup, 2);
        $this->active($a, 1);

        $rows = $this->getJson('/api/v1/portal/school/reports/R-30')->assertOk()->json('data.attributes.rows');
        $this->assertSame(2, $rows[0]['current']['value']);
        $this->assertSame(50, $rows[1]['current']['value']);
        $this->assertNull($rows[2]['current']['value']);

        $this->getJson('/api/v1/portal/school/reports/R-33')
            ->assertOk()
            ->assertJsonPath('data.attributes.rows.0.attendance_pct', null)
            ->assertJsonPath('data.attributes.data_notes.0', 'لا توجد بيانات حضور بعد — تظهر عند تسجيل الحصص.');
    }

    #[Test]
    public function a_scoped_supervisor_sees_only_their_groups(): void
    {
        $this->students($this->bareqGroup, 1);
        $this->students($this->noorGroup, 1);
        $supervisor = $this->staff(['role' => InstitutionRole::StageSupervisor, 'scope_type' => 'stage', 'scope_values' => ['middle']]);
        Sanctum::actingAs($supervisor->user, ['school', 'portal:staff']);

        $this->getJson('/api/v1/portal/school/reports/R-31')
            ->assertOk()
            ->assertJsonCount(1, 'data.attributes.rows')
            ->assertJsonPath('data.attributes.rows.0.group.id', $this->noorGroup->id);
        $this->getJson('/api/v1/portal/school/reports/filters')
            ->assertOk()
            ->assertJsonPath('data.attributes.is_scoped', true)
            ->assertJsonCount(1, 'data.attributes.groups');
    }

    #[Test]
    public function teachers_report_and_audit_preview(): void
    {
        $sami = InstitutionMember::factory()->create(['institution_id' => $this->school->id, 'pending_grading_count' => 7]);
        $this->bareqGroup->teachers()->attach($sami->id, ['role' => 'lead']);

        $this->getJson('/api/v1/portal/school/reports/R-35')
            ->assertOk()
            ->assertJsonPath('data.attributes.rows.0.pending_grading', 7)
            ->assertJsonPath('data.attributes.rows.0.grading_median_days', null);

        $this->postJson('/api/v1/portal/school/reports/R-31/export', ['format' => 'xlsx', 'filters' => ['period' => 'this_year']])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertTrue(AuditLog::query()->where('action', 'school.report_exported')->where('institution_id', $this->school->id)->exists());

        $this->getJson('/api/v1/portal/school/reports/R-36?limit=5')
            ->assertOk()
            ->assertJsonPath('data.attributes.rows.0.actor.type', 'user');

        if (! class_exists(Mpdf::class)) {
            $this->postJson('/api/v1/portal/school/reports/R-31/export', ['format' => 'pdf'])
                ->assertStatus(503)
                ->assertJsonPath('errors.0.code', 'PDF_NOT_AVAILABLE');
        }
    }

    #[Test]
    public function schedules_are_created_sent_per_recipient_and_pause_without_recipients(): void
    {
        Notification::fake();
        $coordinator = $this->staff();
        $teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);

        $this->postJson('/api/v1/portal/school/reports/schedules', [
            'report_id' => 'R-31', 'frequency' => 'monthly', 'format' => 'xlsx', 'send_at' => 'sunday_07:00', 'recipient_ids' => [$coordinator->id],
        ])->assertStatus(422)->assertJsonFragment(['pointer' => '/send_at']);

        $this->postJson('/api/v1/portal/school/reports/schedules', [
            'report_id' => 'R-31', 'frequency' => 'weekly', 'format' => 'xlsx', 'send_at' => 'sunday_07:00', 'recipient_ids' => [$teacher->id],
        ])->assertStatus(422);

        $id = $this->postJson('/api/v1/portal/school/reports/schedules', [
            'report_id' => 'R-31', 'frequency' => 'weekly', 'format' => 'pdf', 'send_at' => 'sunday_07:00',
            'recipient_ids' => [$this->admin->id, $coordinator->id], 'filters' => ['period' => 'this_term'],
        ])
            ->assertCreated()
            ->assertJsonPath('data.attributes.send_at', 'sunday_07:00')
            ->assertJsonPath('data.attributes.filters.period', 'this_term')
            ->assertJsonPath('data.attributes.status', 'active')
            ->json('data.id');

        $schedule = ReportSchedule::query()->findOrFail($id);
        $local = $schedule->next_run_at->copy()->setTimezone('Asia/Riyadh');
        $this->assertTrue($local->isSunday());
        $this->assertSame('07:00', $local->format('H:i'));

        $this->getJson('/api/v1/portal/school/reports/schedules')->assertOk()->assertJsonPath('meta.active_count', 1);
        $this->getJson('/api/v1/portal/school/reports/schedules/recipients')->assertOk()->assertJsonCount(2, 'data');

        $schedule->update(['next_run_at' => now()->subMinute()]);
        $this->artisan('reports:send-scheduled')->assertSuccessful();
        Notification::assertSentTo($this->admin->user, ScheduledReportNotification::class);
        Notification::assertSentTo($coordinator->user, ScheduledReportNotification::class);
        $this->assertTrue($schedule->fresh()->next_run_at->isFuture());

        $coordinator->update(['status' => UserStatus::Suspended]);
        $this->admin->delete();
        app(ManageReportSchedules::class)->send($schedule->fresh());
        $schedule->refresh();
        $this->assertSame('paused', $schedule->status);
        $this->assertSame('no_recipients', $schedule->paused_reason);
        $this->assertSame([], $schedule->recipient_ids);
    }

    #[Test]
    public function schedules_can_be_paused_resumed_and_deleted(): void
    {
        $coordinator = $this->staff();
        $id = $this->postJson('/api/v1/portal/school/reports/schedules', [
            'report_id' => 'R-32', 'frequency' => 'quarterly', 'format' => 'xlsx', 'send_at' => 'first_of_month', 'recipient_ids' => [$coordinator->id],
        ])->assertCreated()->assertJsonPath('data.attributes.send_at', 'first_of_month_07:00')->json('data.id');

        $next = ReportSchedule::query()->findOrFail($id)->next_run_at->setTimezone('Asia/Riyadh');
        $this->assertContains($next->month, [1, 4, 7, 10]);
        $this->assertSame(1, $next->day);

        $this->postJson("/api/v1/portal/school/reports/schedules/{$id}/pause")->assertOk()->assertJsonPath('data.attributes.next_run_at', null);
        $this->postJson("/api/v1/portal/school/reports/schedules/{$id}/resume")->assertOk()->assertJsonPath('data.attributes.status', 'active');
        $this->patchJson("/api/v1/portal/school/reports/schedules/{$id}", ['frequency' => 'weekly', 'send_at' => 'thursday_15:30'])
            ->assertOk()->assertJsonPath('data.attributes.send_at', 'thursday_15:30');
        $this->deleteJson("/api/v1/portal/school/reports/schedules/{$id}")->assertNoContent();
        $this->assertTrue(AuditLog::query()->where('action', 'school.report_schedule_deleted')->exists());
    }

    #[Test]
    public function the_progress_snapshot_stores_level_positions(): void
    {
        [$a] = $this->students($this->bareqGroup, 1);
        DB::table('enrollments')->insert(['learner_id' => $a->id, 'course_id' => $this->bareq->id, 'progress_percent' => 50, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('reports:snapshot-progress')->assertSuccessful();
        $this->assertDatabaseHas('learner_progress_days', ['learner_id' => $a->id, 'course_id' => $this->bareq->id]);
    }
}
