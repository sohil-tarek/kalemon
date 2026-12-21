<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Enums\InstitutionRole;
use App\Enums\StudentImportStatus;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\SchoolBadge;
use App\Models\SchoolImport;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Services\Portal\SchoolDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'ar');
        $this->school = Institution::factory()->create(['name' => 'مدرسة الرواد الدولية', 'timezone' => 'Africa/Cairo', 'student_seats' => 500, 'teacher_seats' => 20]);
        $this->admin = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        Cache::flush();
        Sanctum::actingAs($this->admin->user, ['school', 'portal:school_admin']);
    }

    #[Test]
    public function the_dashboard_has_every_section_for_the_principal(): void
    {
        Carbon::setTestNow('2026-11-25 10:00:00');
        $course = Course::factory()->create(['name' => 'بارق']);
        $group = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $course->id]);
        $teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id, 'pending_grading_count' => 7]);
        $group->teachers()->attach($teacher->id, ['role' => 'lead']);
        $students = Learner::factory()->count(4)->student($this->school)->create();
        $group->learners()->attach($students->take(3)->pluck('id'));
        DB::table('learner_activity_days')->insert(['learner_id' => $students[0]->id, 'institution_id' => $this->school->id, 'day' => '2026-11-25']);
        DB::table('learner_activity_days')->insert(['learner_id' => $students[1]->id, 'institution_id' => $this->school->id, 'day' => '2026-11-21']);

        $data = $this->getJson('/api/v1/portal/school/dashboard')->assertOk()->json('data.attributes');

        $this->assertSame('مدرسة الرواد الدولية', $data['header']['school_name']);
        $this->assertSame(['name' => 'الفصل الأول', 'start_date' => '2026-09-01', 'end_date' => '2027-01-31'], array_intersect_key($data['header']['term'], array_flip(['name', 'start_date', 'end_date'])));
        $this->assertSame(13, $data['header']['term']['current_week']);
        $this->assertSame(['count' => 4, 'seats' => 500], $data['school_size']['students']);
        $this->assertSame(['count' => 1, 'seats' => 20], $data['school_size']['teachers']);
        $this->assertSame(1, $data['this_week']['students_active_today']['count']);
        $this->assertSame(50, $data['this_week']['students_active_week']['pct']);
        $this->assertNull($data['this_week']['class_attendance_7d_pct']['value']);
        $this->assertSame(['id' => $teacher->id, 'name' => $teacher->user->name, 'count' => 7, 'hint' => 'يُفضَّل تصحيح ثانٍ من مشرف'], $data['teachers']['highest_grading_load']);
        $this->assertSame(1, $data['teachers']['inactive_this_week']['count']);

        $this->getJson('/api/v1/portal/school/students?filter[segment]=active_week')->assertOk()->assertJsonCount(2, 'data');
        Carbon::setTestNow();
    }

    #[Test]
    public function mastery_bands_per_course_add_up_to_100(): void
    {
        $course = Course::factory()->published()->create(['name' => 'نور']);
        $version = $course->publishedVersion;
        $outcome = UnitOutcome::factory()->create(['unit_id' => Unit::factory()->create(['division_id' => Division::factory()->create(['course_version_id' => $version->id])->id])->id]);
        $group = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $course->id]);
        $students = Learner::factory()->count(3)->student($this->school)->create();
        $group->learners()->attach($students->take(2)->pluck('id'));
        foreach ($students as $i => $s) {
            DB::table('enrollments')->insert(['learner_id' => $s->id, 'course_id' => $course->id, 'progress_percent' => $i === 2 ? 0 : 40, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('outcome_mastery')->insert([
            ['learner_id' => $students[0]->id, 'unit_outcome_uid' => $outcome->uid, 'mastery_level' => 85, 'updated_at' => now()],
            ['learner_id' => $students[1]->id, 'unit_outcome_uid' => $outcome->uid, 'mastery_level' => 97, 'updated_at' => now()],
        ]);

        $row = $this->getJson('/api/v1/portal/school/dashboard')->assertOk()->json('data.attributes.mastery_by_course.0');
        $this->assertSame(3, $row['students']);
        $this->assertSame(1, $row['groups']);
        $this->assertSame(1, $row['self_learners']);
        $this->assertSame(['not_started' => 34, 'in_progress' => 0, 'mastered' => 33, 'exceeded' => 33], $row['bands']);
        $this->assertSame(100, array_sum(SchoolDashboard::percentages(['a' => 1, 'b' => 1, 'c' => 1, 'd' => 4])));
    }

    #[Test]
    public function needs_your_decision_is_live_and_skips_empty_cards(): void
    {
        $this->getJson('/api/v1/portal/school/dashboard/pending')->assertOk()->assertJsonCount(0, 'data');

        $teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        SchoolBadge::query()->create(['institution_id' => $this->school->id, 'name' => 'قارئ', 'approval_status' => 'pending', 'uploaded_by_member_id' => $teacher->id]);
        Storage::fake('local');
        Storage::disk('local')->put('imports/x.csv', "full_name,email\nعمر,omar@school.test\n");
        $import = SchoolImport::query()->forceCreate(['institution_id' => $this->school->id, 'kind' => 'students', 'disk' => 'local', 'path' => 'imports/x.csv', 'original_name' => 'طلاب الصف الخامس.xlsx', 'headers' => ['name'], 'mapping' => [], 'status' => StudentImportStatus::FailedValidation, 'report' => ['error_count' => 3]]);
        $course = Course::factory()->create(['name' => 'بارق', 'is_pinned' => true]);
        $student = Learner::factory()->student($this->school)->create();
        Enrollment::factory()->create(['learner_id' => $student->id, 'course_id' => $course->id]);

        $cards = collect($this->getJson('/api/v1/portal/school/dashboard/pending')->assertOk()->json('data'))->keyBy('key');
        $this->assertSame(1, $cards['pending_badges']['count']);
        $this->assertSame([$teacher->user->name], $cards['pending_badges']['context']['uploaded_by']);
        $this->assertSame(3, $cards['import_errors']['count']);
        $this->assertSame("/school/students?import={$import->id}", $cards['import_errors']['href']);
        $this->assertSame(1, $cards['students_without_group']['count']);
        $this->assertSame(['بارق'], $cards['students_without_group']['context']['courses']);

        $this->getJson("/api/v1/portal/school/students/import/{$import->id}")->assertOk()->assertJsonPath('data.attributes.status', 'failed_validation');
    }

    #[Test]
    public function a_scoped_supervisor_gets_scoped_numbers_and_no_staff_card(): void
    {
        $course = Course::factory()->create();
        $mine = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $course->id, 'grade_level' => 5]);
        $other = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $course->id, 'grade_level' => 10]);
        $mine->learners()->attach(Learner::factory()->count(2)->student($this->school)->create()->pluck('id'));
        $other->learners()->attach(Learner::factory()->count(5)->student($this->school)->create()->pluck('id'));

        $supervisor = InstitutionMember::factory()->create(['institution_id' => $this->school->id, 'role' => InstitutionRole::StageSupervisor, 'scope_type' => 'grades', 'scope_values' => [4, 5, 6]]);
        Sanctum::actingAs($supervisor->user, ['school', 'portal:staff']);

        $data = $this->getJson('/api/v1/portal/school/dashboard')->assertOk()->json('data.attributes');
        $this->assertTrue($data['scope']['is_scoped']);
        $this->assertSame(['count' => 2, 'seats' => null], $data['school_size']['students']);
        $this->assertArrayNotHasKey('staff', $data['school_size']);
        $this->assertSame(1, $data['school_size']['groups']['count']);
    }

    #[Test]
    public function the_calendar_drives_the_term_week(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->getJson('/api/v1/portal/school/calendar')->assertOk()->assertJsonPath('data.attributes.is_default', true)->assertJsonPath('data.attributes.weekend_days', [5, 6]);

        $this->patchJson('/api/v1/portal/school/calendar', ['terms' => [
            ['name' => 'الفصل الأول', 'start_date' => '2026-09-14', 'end_date' => '2027-01-20'],
            ['name' => 'الفصل الثاني', 'start_date' => '2027-01-10', 'end_date' => '2027-06-10'],
        ]])->assertStatus(422);

        $this->patchJson('/api/v1/portal/school/calendar', [
            'terms' => [['name' => 'الفصل الأول', 'start_date' => '2026-09-14', 'end_date' => '2027-01-20'], ['name' => 'الفصل الثاني', 'start_date' => '2027-02-07', 'end_date' => '2027-06-10']],
            'holidays' => [['name' => 'إجازة منتصف الفصل', 'start_date' => '2026-11-01', 'end_date' => '2026-11-05']],
            'weekend_days' => [5, 6],
        ])->assertOk()
            ->assertJsonPath('data.attributes.current_term.current_week', 13)
            ->assertJsonPath('data.attributes.is_default', false);

        $coordinator = InstitutionMember::factory()->create(['institution_id' => $this->school->id, 'role' => InstitutionRole::Coordinator]);
        Sanctum::actingAs($coordinator->user, ['school', 'portal:staff']);
        $this->patchJson('/api/v1/portal/school/calendar', ['weekend_days' => [5]])->assertForbidden();
        Carbon::setTestNow();
    }
}
