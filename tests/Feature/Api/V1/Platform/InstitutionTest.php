<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\EnrollmentStatus;
use App\Enums\InstitutionRole;
use App\Enums\LearnerStatus;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Invitation;
use App\Models\Learner;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Database\Seeders\CountrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InstitutionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->seed(CountrySeeder::class);
        $this->owner = User::factory()->owner()->create();
        Sanctum::actingAs($this->owner, ['platform']);
    }

    #[Test]
    public function the_list_shows_seat_usage_and_supports_filters_and_includes(): void
    {
        $school = Institution::factory()->create(['name' => 'المدرسة الدولية', 'student_seats' => 320]);
        Learner::factory()->count(3)->student($school)->create(['status' => LearnerStatus::Active]);
        Learner::factory()->student($school)->create(['status' => LearnerStatus::Inactive]);
        InstitutionMember::factory()->count(2)->for($school)->create();
        InstitutionMember::factory()->admin()->for($school)->create();
        Institution::factory()->trial()->create(['name' => 'مدرسة جاكرتا', 'country_code' => 'ID']);

        $this->getJson('/api/v1/platform/institutions?filter[status]=active&include=country,admins.user')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.name', 'المدرسة الدولية')
            ->assertJsonPath('data.0.attributes.used_student_seats', 3)
            ->assertJsonPath('data.0.attributes.used_teacher_seats', 2)
            ->assertJsonPath('data.0.relationships.country.data.id', 'AE')
            ->assertJsonPath('data.0.meta.can.update', true)
            ->assertJsonFragment(['type' => 'countries', 'id' => 'AE']);

        $this->getJson('/api/v1/platform/institutions?filter[country_code]=ID')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.status', 'trial');
    }

    #[Test]
    public function support_and_analytics_can_read_but_not_change_institutions(): void
    {
        $school = Institution::factory()->create();
        Sanctum::actingAs(User::factory()->platform(PlatformRole::PlatformAnalytics)->create(), ['platform']);

        $this->getJson("/api/v1/platform/institutions/{$school->id}")
            ->assertOk()
            ->assertJsonPath('data.meta.can.update', false);
        $this->patchJson("/api/v1/platform/institutions/{$school->id}", ['name' => 'x'])->assertForbidden();

        Sanctum::actingAs(User::factory()->platform(PlatformRole::CentralContentEditor)->create(), ['platform']);
        $this->getJson('/api/v1/platform/institutions')->assertForbidden();
    }

    #[Test]
    public function the_wizard_creates_the_school_switches_courses_on_and_invites_the_admin(): void
    {
        $course = $this->publishedCourse();

        $response = $this->postJson('/api/v1/platform/institutions', $this->wizardPayload([
            'trial' => ['enabled' => true, 'days' => 30],
            'contract_start' => now()->addDays(30)->toDateString(),
            'contract_end' => now()->addDays(30)->addYear()->toDateString(),
            'course_ids' => [$course->id],
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.attributes.status', 'trial')
            ->assertJsonPath('data.attributes.trial_ends_at', now()->addDays(30)->toDateString())
            ->assertJsonPath('data.attributes.enabled_courses_count', 1);

        $institution = Institution::query()->firstOrFail();
        $admin = $institution->admins()->with('user')->firstOrFail();
        $this->assertSame('ahmed@school.example', $admin->user->email);
        $this->assertSame(UserStatus::Invited, $admin->status);
        $this->assertTrue(Invitation::query()->whereMorphedTo('invitable', $admin)->exists());
        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class);

        $this->assertSame(
            ['institution.created', 'institution.course_enabled', 'institution.admin_invited'],
            AuditLog::query()->orderBy('id')->pluck('action')->all(),
        );
    }

    #[Test]
    public function the_wizard_rejects_unpublished_courses_and_a_contract_that_starts_during_the_trial(): void
    {
        $draftOnly = Course::factory()->create();

        $this->postJson('/api/v1/platform/institutions', $this->wizardPayload([
            'course_ids' => [$draftOnly->id],
        ]))->assertStatus(422)->assertJsonPath('errors.0.source.pointer', '/course_ids/0');

        $this->postJson('/api/v1/platform/institutions', $this->wizardPayload([
            'trial' => ['enabled' => true, 'days' => 30],
            'contract_start' => now()->toDateString(),
        ]))->assertStatus(422)->assertJsonPath('errors.0.source.pointer', '/contract_start');

        $this->assertSame(0, Institution::query()->count());
    }

    #[Test]
    public function each_wizard_step_can_be_checked_on_its_own(): void
    {
        $this->postJson('/api/v1/platform/institutions/validate?step=1', ['name' => 'مدرسة', 'country_code' => 'AE', 'timezone' => 'Asia/Dubai'])
            ->assertNoContent();

        $this->postJson('/api/v1/platform/institutions/validate?step=1', ['name' => 'مدرسة', 'country_code' => 'XX', 'timezone' => 'Mars/Base'])
            ->assertStatus(422)
            ->assertJsonCount(2, 'errors');

        $this->postJson('/api/v1/platform/institutions/validate?step=2', ['student_seats' => 10, 'teacher_seats' => 2, 'contract_start' => '2027-01-01', 'contract_end' => '2026-01-01'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/contract_end');

        $this->assertSame(0, Institution::query()->count());
    }

    #[Test]
    public function seats_cannot_drop_below_what_is_in_use(): void
    {
        $school = Institution::factory()->create(['student_seats' => 10]);
        Learner::factory()->count(4)->student($school)->create(['status' => LearnerStatus::Active]);

        $this->patchJson("/api/v1/platform/institutions/{$school->id}", ['student_seats' => 3])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'SEATS_BELOW_USAGE')
            ->assertJsonPath('meta.used', 4);

        $this->patchJson("/api/v1/platform/institutions/{$school->id}", ['student_seats' => 4, 'name' => 'اسم جديد'])
            ->assertOk()
            ->assertJsonPath('data.attributes.student_seats', 4);

        $log = AuditLog::query()->where('action', 'institution.updated')->firstOrFail();
        $this->assertSame(10, $log->metadata['before']['student_seats']);
    }

    #[Test]
    public function suspending_and_reactivating_respects_an_unfinished_trial(): void
    {
        $school = Institution::factory()->trial(10)->create();

        $this->postJson("/api/v1/platform/institutions/{$school->id}/suspend", ['reason' => 'عدم السداد'])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'suspended');
        $this->postJson("/api/v1/platform/institutions/{$school->id}/suspend")->assertForbidden();

        $this->postJson("/api/v1/platform/institutions/{$school->id}/activate")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'trial');

        $this->assertSame('عدم السداد', AuditLog::query()->where('action', 'institution.suspended')->firstOrFail()->metadata['reason']);
    }

    #[Test]
    public function switching_a_course_off_archives_progress_and_switching_it_on_restores_it(): void
    {
        $school = Institution::factory()->create();
        $course = $this->publishedCourse();
        $student = Learner::factory()->student($school)->create();
        $independent = Learner::factory()->create();
        $schoolEnrollment = Enrollment::factory()->create(['learner_id' => $student->id, 'course_id' => $course->id]);
        $otherEnrollment = Enrollment::factory()->create(['learner_id' => $independent->id, 'course_id' => $course->id]);

        $this->postJson("/api/v1/platform/institutions/{$school->id}/courses/{$course->id}/enable")
            ->assertOk()
            ->assertJsonPath('data.meta.enablement.is_enabled', true);

        $this->postJson("/api/v1/platform/institutions/{$school->id}/courses/{$course->id}/disable")
            ->assertOk()
            ->assertJsonPath('data.meta.enablement.is_enabled', false);

        $this->assertSame(EnrollmentStatus::Archived, $schoolEnrollment->fresh()->status);
        $this->assertSame(EnrollmentStatus::Active, $otherEnrollment->fresh()->status);
        $this->assertSame(1, AuditLog::query()->where('action', 'institution.course_disabled')->firstOrFail()->metadata['archived_enrollments']);

        $this->postJson("/api/v1/platform/institutions/{$school->id}/courses/{$course->id}/enable")->assertOk();
        $this->assertSame(EnrollmentStatus::Active, $schoolEnrollment->fresh()->status);

        $this->getJson("/api/v1/platform/institutions/{$school->id}/courses")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.code', $course->code);
    }

    #[Test]
    public function an_unpublished_course_cannot_be_switched_on(): void
    {
        $school = Institution::factory()->create();
        $course = Course::factory()->create();

        $this->postJson("/api/v1/platform/institutions/{$school->id}/courses/{$course->id}/enable")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'COURSE_NOT_PUBLISHED');
    }

    #[Test]
    public function the_owner_can_add_admins_and_resend_their_invitation(): void
    {
        $school = Institution::factory()->create();

        $adminId = $this->postJson("/api/v1/platform/institutions/{$school->id}/admins", ['name' => 'هدى', 'email' => 'Huda@School.example'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.role', 'school_admin')
            ->json('data.id');

        $this->postJson("/api/v1/platform/institutions/{$school->id}/admins/{$adminId}/resend-invitation")
            ->assertOk()
            ->assertJsonStructure(['meta' => ['invitation_expires_at']]);
        Notification::assertSentToTimes(new AnonymousNotifiable, InvitationNotification::class, 2);

        $this->getJson("/api/v1/platform/institutions/{$school->id}/admins?include=user")
            ->assertOk()
            ->assertJsonPath('data.0.relationships.user.data.type', 'users')
            ->assertJsonFragment(['email' => 'huda@school.example']);

        $teacher = InstitutionMember::factory()->for($school)->create(['role' => InstitutionRole::Teacher]);
        $this->postJson("/api/v1/platform/institutions/{$school->id}/admins/{$teacher->id}/resend-invitation")->assertNotFound();

        $otherSchool = Institution::factory()->create();
        $this->postJson("/api/v1/platform/institutions/{$otherSchool->id}/admins/{$adminId}/resend-invitation")->assertNotFound();
    }

    private function publishedCourse(): Course
    {
        $course = Course::factory()->create();
        $version = CourseVersion::factory()->published()->for($course)->create();
        $course->update(['published_version_id' => $version->id]);

        return $course;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function wizardPayload(array $overrides = []): array
    {
        return array_replace([
            'name' => 'المدرسة الدولية',
            'country_code' => 'AE',
            'timezone' => 'Asia/Dubai',
            'student_seats' => 320,
            'teacher_seats' => 20,
            'contract_start' => now()->toDateString(),
            'contract_end' => now()->addYear()->toDateString(),
            'course_ids' => [],
            'school_admin' => ['name' => 'أحمد الكبيسي', 'email' => 'Ahmed@School.example'],
        ], $overrides);
    }
}
