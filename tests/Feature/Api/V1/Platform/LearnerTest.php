<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\AuditCategory;
use App\Enums\CourseCategory;
use App\Enums\InviteeType;
use App\Enums\LearnerStatus;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Models\Invitation;
use App\Models\Learner;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Database\Seeders\CountrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LearnerTest extends TestCase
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
    public function the_list_shows_only_independent_learners_with_filters(): void
    {
        $course = $this->publishedCourse();
        $lina = Learner::factory()->create(['name' => 'لينا حدّاد', 'country_code' => 'CA']);
        Enrollment::factory()->create(['learner_id' => $lina->id, 'course_id' => $course->id]);
        Learner::factory()->adult()->create(['name' => 'مريم شولتز', 'country_code' => 'DE']);
        Learner::factory()->student(Institution::factory()->create())->create(['name' => 'school student']);

        $this->getJson('/api/v1/platform/learners')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.attributes.name', 'لينا حدّاد')
            ->assertJsonPath('data.0.attributes.active_enrollments_count', 1);

        $this->getJson('/api/v1/platform/learners?filter[is_adult]=true')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.name', 'مريم شولتز');

        $this->getJson("/api/v1/platform/learners?filter[course_id]={$course->id}&include=enrollments.course")
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.relationships.enrollments.data.0.type', 'enrollments')
            ->assertJsonFragment(['type' => 'courses', 'id' => (string) $course->id]);

        $guardianEmail = $lina->guardian->email;
        $this->getJson('/api/v1/platform/learners?filter[search]='.urlencode($guardianEmail))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.guardian_email', $guardianEmail);
    }

    #[Test]
    public function school_students_are_never_reachable_here(): void
    {
        $student = Learner::factory()->student(Institution::factory()->create())->create();

        $this->getJson("/api/v1/platform/learners/{$student->id}")->assertNotFound();
        $this->getJson("/api/v1/platform/learners/{$student->id}/export")->assertNotFound();
    }

    #[Test]
    public function a_child_is_created_with_a_guardian_invitation_and_enrolled_at_the_first_unit(): void
    {
        $course = $this->publishedCourse(withStructure: true);

        $response = $this->postJson('/api/v1/platform/learners', [
            'name' => 'لينا حدّاد',
            'is_adult' => false,
            'birth_year' => (int) now()->subYears(9)->format('Y'),
            'country_code' => 'CA',
            'guardian_email' => 'Haddad.Family@Example.com',
            'course_ids' => [$course->id],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.attributes.status', 'pending_invite')
            ->assertJsonPath('data.attributes.age', 9)
            ->assertJsonPath('data.attributes.guardian_email', 'haddad.family@example.com')
            ->assertJsonPath('data.attributes.email', null);

        $learner = Learner::query()->firstOrFail();
        $enrollment = $learner->enrollments()->firstOrFail();
        $this->assertSame('L1', Division::query()->where('uid', $enrollment->current_division_uid)->value('code'));
        $this->assertSame('L1-01', Unit::query()->where('uid', $enrollment->current_unit_uid)->value('code'));

        $invitation = Invitation::query()->whereMorphedTo('invitable', $learner)->firstOrFail();
        $this->assertSame(InviteeType::Guardian, $invitation->invitee_type);
        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class);
        $this->assertTrue(AuditLog::query()->where('action', 'learner.created')->where('category', AuditCategory::Access)->exists());
    }

    #[Test]
    public function a_second_child_of_an_active_guardian_is_active_straight_away(): void
    {
        $course = $this->publishedCourse();
        $guardian = User::factory()->guardian()->create(['email' => 'family@example.com']);

        $this->postJson('/api/v1/platform/learners', [
            'name' => 'سامي',
            'is_adult' => false,
            'birth_year' => (int) now()->subYears(7)->format('Y'),
            'guardian_email' => 'family@example.com',
            'course_ids' => [$course->id],
        ])->assertCreated()->assertJsonPath('data.attributes.status', 'active');

        $this->assertSame($guardian->id, Learner::query()->firstOrFail()->guardian_id);
        Notification::assertNothingSent();
    }

    #[Test]
    public function an_adult_gets_their_own_invited_login(): void
    {
        $course = $this->publishedCourse();

        $this->postJson('/api/v1/platform/learners', [
            'name' => 'مريم شولتز',
            'is_adult' => true,
            'country_code' => 'DE',
            'email' => 'maryam@example.com',
            'course_ids' => [$course->id],
        ])->assertCreated()
            ->assertJsonPath('data.attributes.email', 'maryam@example.com')
            ->assertJsonPath('data.attributes.is_adult', true);

        $user = User::query()->where('email', 'maryam@example.com')->firstOrFail();
        $this->assertSame(UserStatus::Invited, $user->status);
        $this->assertSame($user->id, Learner::query()->firstOrFail()->user_id);
    }

    #[Test]
    public function validation_follows_the_learner_kind(): void
    {
        $course = $this->publishedCourse();
        User::factory()->owner()->create(['email' => 'staff@kalemon.app']);

        $this->postJson('/api/v1/platform/learners', ['name' => 'طفل', 'is_adult' => false, 'course_ids' => [$course->id]])
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/birth_year'])
            ->assertJsonFragment(['pointer' => '/guardian_email']);

        $this->postJson('/api/v1/platform/learners', ['name' => 'بالغ', 'is_adult' => true, 'course_ids' => [$course->id]])
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/email']);

        $this->postJson('/api/v1/platform/learners', [
            'name' => 'طفل', 'is_adult' => false, 'birth_year' => 2018, 'guardian_email' => 'staff@kalemon.app', 'course_ids' => [$course->id],
        ])->assertStatus(422)->assertJsonFragment(['pointer' => '/guardian_email']);

        $this->assertSame(0, Learner::query()->count());
    }

    #[Test]
    public function a_course_for_children_cannot_be_given_to_an_adult(): void
    {
        $kidsCourse = $this->publishedCourse(category: CourseCategory::ChildrenOnly);
        $adult = Learner::factory()->adult()->create();

        $this->postJson("/api/v1/platform/learners/{$adult->id}/enrollments", ['course_id' => $kidsCourse->id])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'COURSE_AUDIENCE_MISMATCH');
    }

    #[Test]
    public function enrollments_can_be_added_archived_and_reactivated(): void
    {
        $course = $this->publishedCourse();
        $learner = Learner::factory()->create();

        $enrollmentId = $this->postJson("/api/v1/platform/learners/{$learner->id}/enrollments", ['course_id' => $course->id])
            ->assertCreated()
            ->json('data.id');

        $this->postJson("/api/v1/platform/learners/{$learner->id}/enrollments", ['course_id' => $course->id])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'ALREADY_ENROLLED');

        Enrollment::query()->whereKey($enrollmentId)->update(['progress_percent' => 35]);

        $this->postJson("/api/v1/platform/learners/{$learner->id}/enrollments/{$enrollmentId}/archive")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'archived');

        $this->postJson("/api/v1/platform/learners/{$learner->id}/enrollments", ['course_id' => $course->id])
            ->assertCreated()
            ->assertJsonPath('data.id', $enrollmentId)
            ->assertJsonPath('data.attributes.progress_percent', 35);

        $this->getJson("/api/v1/platform/learners/{$learner->id}/enrollments?include=course")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    #[Test]
    public function suspending_an_adult_logs_them_out_and_activation_restores_the_right_status(): void
    {
        $adult = Learner::factory()->adult()->create();
        $adult->user->createToken('phone', ['learner']);

        $this->postJson("/api/v1/platform/learners/{$adult->id}/suspend")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'suspended');
        $this->assertSame(0, $adult->user->tokens()->count());

        $this->postJson("/api/v1/platform/learners/{$adult->id}/activate")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'active');

        $child = Learner::factory()->create(['guardian_id' => User::factory()->guardian()->invited()->create()->id, 'status' => LearnerStatus::Suspended]);
        $this->postJson("/api/v1/platform/learners/{$child->id}/activate")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'pending_invite');
    }

    #[Test]
    public function the_invitation_is_resent_to_the_guardian(): void
    {
        $guardian = User::factory()->guardian()->invited()->create(['email' => 'parent@example.com']);
        $child = Learner::factory()->create(['guardian_id' => $guardian->id, 'status' => LearnerStatus::PendingInvite]);

        $this->postJson("/api/v1/platform/learners/{$child->id}/resend-invitation")
            ->assertOk()
            ->assertJsonPath('meta.sent_to', 'parent@example.com');

        $active = Learner::factory()->create();
        $this->postJson("/api/v1/platform/learners/{$active->id}/resend-invitation")->assertForbidden();
    }

    #[Test]
    public function the_owner_can_export_a_learners_data_and_it_is_logged(): void
    {
        $learner = Learner::factory()->create(['name' => 'لينا حدّاد']);
        Enrollment::factory()->create(['learner_id' => $learner->id]);

        $this->get("/api/v1/platform/learners/{$learner->id}/export")
            ->assertOk()
            ->assertHeader('Content-Disposition')
            ->assertJsonPath('learner.name', 'لينا حدّاد')
            ->assertJsonPath('guardian.email', $learner->guardian->email)
            ->assertJsonCount(1, 'enrollments');

        $this->assertTrue(AuditLog::query()->where('action', 'learner.data_exported')->where('category', AuditCategory::Access)->exists());
    }

    #[Test]
    public function support_can_look_up_learners_but_not_change_or_export_them(): void
    {
        $learner = Learner::factory()->create();
        Sanctum::actingAs(User::factory()->platform(PlatformRole::TechnicalSupport)->create(), ['platform']);

        $this->getJson("/api/v1/platform/learners/{$learner->id}")
            ->assertOk()
            ->assertJsonPath('data.meta.can.export', false);
        $this->patchJson("/api/v1/platform/learners/{$learner->id}", ['name' => 'x'])->assertForbidden();
        $this->get("/api/v1/platform/learners/{$learner->id}/export")->assertForbidden();

        Sanctum::actingAs(User::factory()->platform(PlatformRole::PlatformAnalytics)->create(), ['platform']);
        $this->getJson('/api/v1/platform/learners')->assertForbidden();
    }

    private function publishedCourse(bool $withStructure = false, CourseCategory $category = CourseCategory::AllAges): Course
    {
        $course = Course::factory()->create(['category' => $category]);
        $version = CourseVersion::factory()->published()->for($course)->create();
        $course->update(['published_version_id' => $version->id]);

        if ($withStructure) {
            $level2 = Division::factory()->create(['course_version_id' => $version->id, 'code' => 'L2', 'sort_order' => 2]);
            $level1 = Division::factory()->create(['course_version_id' => $version->id, 'code' => 'L1', 'sort_order' => 1]);
            Unit::factory()->create(['division_id' => $level1->id, 'code' => 'L1-02', 'sort_order' => 2]);
            Unit::factory()->create(['division_id' => $level1->id, 'code' => 'L1-01', 'sort_order' => 1]);
            Unit::factory()->create(['division_id' => $level2->id, 'code' => 'L2-01', 'sort_order' => 1]);
        }

        return $course;
    }
}
