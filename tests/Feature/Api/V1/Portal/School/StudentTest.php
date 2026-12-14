<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Enums\GuardianLinkStatus;
use App\Enums\LearnerStatus;
use App\Enums\TeachingMode;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Notifications\StudentCredentialsNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StudentTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $admin;

    private LearnerGroup $nourHybrid;

    private LearnerGroup $nourClass;

    private LearnerGroup $manabetSelf;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->school = Institution::factory()->create(['name' => 'مدرسة الرواد الدولية', 'student_seats' => 50]);
        $this->admin = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        $nour = Course::factory()->create(['name' => 'نور']);
        $manabet = Course::factory()->create(['name' => 'منابت']);
        $this->nourHybrid = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $nour->id, 'name' => 'نور · الصف الخامس', 'teaching_mode' => TeachingMode::Hybrid]);
        $this->nourClass = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $nour->id, 'name' => 'نور · الصف السادس', 'teaching_mode' => TeachingMode::InClass]);
        $this->manabetSelf = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $manabet->id, 'name' => 'منابت ذاتي', 'teaching_mode' => TeachingMode::SelfPaced]);
        $this->actAs($this->admin->user, 'school_admin');
    }

    private function actAs(User $user, string $role): void
    {
        Sanctum::actingAs($user, [$user->type->value === 'school' ? 'school' : 'learner', 'portal:'.$role]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'full_name' => 'عمر طارق',
            'email' => 'omar.t@alrowad.edu',
            'password' => 'Kalemon-8975',
            'age' => 10,
            'group_ids' => [$this->nourHybrid->id, $this->manabetSelf->id],
            ...$overrides,
        ];
    }

    private function student(array $overrides = []): Learner
    {
        $id = $this->postJson('/api/v1/portal/school/students', $this->payload($overrides))->assertCreated()->json('data.id');

        return Learner::query()->findOrFail($id);
    }

    #[Test]
    public function the_admin_adds_a_student_with_groups_and_a_parent_invitation(): void
    {
        $this->postJson('/api/v1/portal/school/students', $this->payload(['parent_contact' => 'Tarek@Mail.com', 'send_credentials_to_parent' => true]))
            ->assertCreated()
            ->assertJsonPath('data.type', 'students')
            ->assertJsonPath('data.attributes.full_name', 'عمر طارق')
            ->assertJsonPath('data.attributes.email', 'omar.t@alrowad.edu')
            ->assertJsonPath('data.attributes.avatar_initial', 'ع')
            ->assertJsonPath('data.attributes.age', 10)
            ->assertJsonPath('data.attributes.is_minor', true)
            ->assertJsonPath('data.attributes.enrollments.0.course_name', 'نور')
            ->assertJsonPath('data.attributes.enrollments.0.learning_mode', 'hybrid')
            ->assertJsonPath('data.attributes.enrollments.1.learning_mode', 'self')
            ->assertJsonPath('data.attributes.parent.status', 'invited')
            ->assertJsonPath('data.attributes.parent.contact', 'tarek@mail.com')
            ->assertJsonPath('data.attributes.last_login_at', null)
            ->assertJsonPath('data.attributes.source', 'manual')
            ->assertJsonPath('data.attributes.is_new', true)
            ->assertJsonPath('data.attributes.status', 'active')
            ->assertJsonPath('data.meta.can.delete', true);

        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class);
        Notification::assertSentTo(new AnonymousNotifiable, StudentCredentialsNotification::class, fn ($n): bool => $n->password === 'Kalemon-8975');
        $this->assertSame($this->school->id, AuditLog::query()->where('action', 'school.student_created')->sole()->institution_id);

        // The student logs in to the portal with the password the school set.
        $this->postJson('/api/v1/portal/auth/login', ['email' => 'omar.t@alrowad.edu', 'password' => 'Kalemon-8975'])
            ->assertOk()
            ->assertJsonPath('meta.role', 'student');
    }

    #[Test]
    public function creating_checks_email_age_groups_and_parent_contact(): void
    {
        User::factory()->create(['email' => 'taken@x.com']);
        $teacher = User::factory()->school()->create(['email' => 'teacher@x.com']);
        $other = LearnerGroup::factory()->create();

        $this->postJson('/api/v1/portal/school/students', $this->payload([
            'email' => 'taken@x.com', 'age' => 5, 'password' => 'short', 'group_ids' => [$other->id], 'parent_contact' => 'not a contact',
        ]))
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/email'])
            ->assertJsonFragment(['pointer' => '/age'])
            ->assertJsonFragment(['pointer' => '/password'])
            ->assertJsonFragment(['pointer' => '/group_ids/0'])
            ->assertJsonFragment(['pointer' => '/parent_contact']);

        $this->postJson('/api/v1/portal/school/students', $this->payload(['group_ids' => [$this->nourHybrid->id, $this->nourClass->id]]))
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/group_ids']);

        $this->postJson('/api/v1/portal/school/students', $this->payload(['parent_contact' => $teacher->email]))
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/parent_contact']);

        $this->postJson('/api/v1/portal/school/students', $this->payload(['parent_contact' => '+20 100 123 4567', 'send_credentials_to_parent' => true]))
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/send_credentials_to_parent']);

        $this->postJson('/api/v1/portal/school/students', $this->payload(['parent_contact' => '+20 100 123 4567']))
            ->assertCreated()
            ->assertJsonPath('data.attributes.parent.status', 'invited')
            ->assertJsonPath('data.attributes.parent.contact', '+201001234567');
    }

    #[Test]
    public function seats_are_respected(): void
    {
        $this->school->update(['student_seats' => 1]);
        $this->student();

        $this->postJson('/api/v1/portal/school/students', $this->payload(['email' => 'second@x.com']))
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'SEATS_EXCEEDED');
    }

    #[Test]
    public function list_filters_search_sort_and_stats(): void
    {
        $omar = $this->student();
        $this->student(['full_name' => 'ليان', 'email' => 'layan@x.com', 'group_ids' => [$this->nourClass->id], 'parent_contact' => 'p@x.com']);
        $this->student(['full_name' => 'آدم', 'email' => 'adam@x.com', 'group_ids' => []]);
        $omar->user->forceFill(['last_active_at' => now()])->save();
        Learner::query()->where('name', 'آدم')->update(['created_at' => now()->subDays(20)]);
        Learner::factory()->student()->create(['name' => 'طالب مدرسة تانية']);

        $this->getJson('/api/v1/portal/school/students')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('links.next', null);

        $this->getJson('/api/v1/portal/school/students?page[size]=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 2);

        $this->getJson('/api/v1/portal/school/students?sort=name')->assertJsonPath('data.0.attributes.full_name', 'آدم');
        $this->getJson('/api/v1/portal/school/students?filter[search]=الصف السادس')->assertJsonCount(1, 'data')->assertJsonPath('data.0.attributes.full_name', 'ليان');
        $this->getJson('/api/v1/portal/school/students?filter[search]=adam@')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/students?filter[segment]=class')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/students?filter[segment]=hybrid')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/students?filter[segment]=no_group')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/students?filter[segment]=no_parent')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/portal/school/students?filter[segment]=never')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/portal/school/students?filter[added]=week')->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/portal/school/students/stats')
            ->assertOk()
            ->assertJsonPath('data.attributes.total', 3)
            ->assertJsonPath('data.attributes.added_last_7_days', 2)
            ->assertJsonPath('data.attributes.by_mode', ['class' => 1, 'hybrid' => 1, 'self' => 1])
            ->assertJsonPath('data.attributes.by_mode_pct', ['class' => 33, 'hybrid' => 33, 'self' => 33])
            ->assertJsonPath('data.attributes.no_group', 1)
            ->assertJsonPath('data.attributes.no_parent', 2)
            ->assertJsonPath('data.attributes.no_parent_pct', 67)
            ->assertJsonPath('data.attributes.never_logged_in', 2);

        $this->getJson('/api/v1/portal/school/groups?for=student-assign')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.type', 'groups')
            ->assertJsonPath('data.0.attributes.students_count', 1);
    }

    #[Test]
    public function update_disable_enable_and_delete_rules(): void
    {
        $student = $this->student();

        $this->patchJson("/api/v1/portal/school/students/{$student->id}", ['full_name' => 'عمر طارق محمود', 'age' => 11, 'group_ids' => [$this->nourClass->id]])
            ->assertOk()
            ->assertJsonPath('data.attributes.full_name', 'عمر طارق محمود')
            ->assertJsonPath('data.attributes.age', 11)
            ->assertJsonCount(1, 'data.attributes.enrollments');

        $this->postJson("/api/v1/portal/school/students/{$student->id}/disable")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'disabled')
            ->assertJsonPath('data.meta.can.enable', true);
        $this->assertSame(1, $student->groups()->count(), 'A disabled student keeps their groups.');

        $this->postJson('/api/v1/portal/auth/login', ['email' => 'omar.t@alrowad.edu', 'password' => 'Kalemon-8975'])->assertForbidden();
        $this->actAs($this->admin->user, 'school_admin');

        $this->postJson("/api/v1/portal/school/students/{$student->id}/enable")->assertOk()->assertJsonPath('data.attributes.status', 'active');

        $student->user->forceFill(['last_active_at' => now()])->save();
        $this->deleteJson("/api/v1/portal/school/students/{$student->id}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'STUDENT_HAS_LOGGED_IN')
            ->assertJsonPath('meta.suggested_action', 'disable');

        $fresh = $this->student(['email' => 'mistake@x.com']);
        $this->deleteJson("/api/v1/portal/school/students/{$fresh->id}")->assertNoContent();
        $this->assertModelMissing($fresh);
        $this->assertNull(User::query()->where('email', 'mistake@x.com')->first());

        // Another school's student is not reachable.
        $foreign = Learner::factory()->student()->create();
        $this->getJson("/api/v1/portal/school/students/{$foreign->id}")->assertNotFound();
    }

    #[Test]
    public function bulk_move_disable_delete_and_export(): void
    {
        $a = $this->student(['email' => 'a@x.com', 'group_ids' => [$this->nourHybrid->id]]);
        $b = $this->student(['email' => 'b@x.com', 'group_ids' => []]);
        $foreign = Learner::factory()->student()->create();

        $this->postJson('/api/v1/portal/school/students/bulk/move-group', ['student_ids' => [$a->id, $b->id, $foreign->id], 'group_id' => $this->nourClass->id])
            ->assertOk()
            ->assertJsonPath('meta.succeeded', [$a->id, $b->id])
            ->assertJsonPath('meta.failed.0.reason', 'not_found');
        $this->assertSame([$this->nourClass->id], $a->groups()->pluck('learner_groups.id')->all(), 'Moved out of the other group of the same course.');

        $this->postJson('/api/v1/portal/school/students/bulk/export', ['student_ids' => [$a->id, $b->id], 'format' => 'csv'])
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8');
        $xlsx = $this->postJson('/api/v1/portal/school/students/bulk/export', ['student_ids' => [$a->id]]);
        $xlsx->assertOk();
        $this->assertStringStartsWith('PK', $xlsx->getContent());

        $a->user->forceFill(['last_active_at' => now()])->save();
        $this->postJson('/api/v1/portal/school/students/bulk/delete', ['student_ids' => [$a->id, $b->id]])
            ->assertOk()
            ->assertJsonPath('meta.succeeded', [$b->id])
            ->assertJsonPath('meta.failed.0.id', $a->id)
            ->assertJsonPath('meta.failed.0.reason', 'has_logged_in');

        $this->postJson('/api/v1/portal/school/students/bulk/disable', ['student_ids' => [$a->id]])->assertOk();
        $this->assertSame(LearnerStatus::Suspended, $a->fresh()->status);
    }

    #[Test]
    public function import_upload_validate_and_commit(): void
    {
        Storage::fake('local');
        User::factory()->create(['email' => 'exists@x.com']);
        $csv = "الاسم,البريد الإلكتروني,العمر,المجموعة,ولي الأمر\n"
            ."سارة علي,sara@x.com,9,نور · الصف الخامس,mom@x.com\n"
            ."خالد,exists@x.com,10,,\n"
            ."منى,mona@x.com,25,مجموعة وهمية,\n"
            ."\n"
            ."زيد,zaid@x.com,12,نور · الصف الخامس|منابت ذاتي,\n";

        $id = $this->post('/api/v1/portal/school/students/import/upload', ['file' => UploadedFile::fake()->createWithContent('students.csv', $csv)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.status', 'uploaded')
            ->assertJsonPath('data.attributes.mapping.full_name', 0)
            ->assertJsonPath('data.attributes.mapping.email', 1)
            ->assertJsonPath('data.attributes.mapping.age', 2)
            ->assertJsonPath('data.attributes.mapping.group', 3)
            ->assertJsonPath('data.attributes.mapping.parent_contact', 4)
            ->assertJsonPath('data.attributes.mapping.password', null)
            ->assertJsonCount(4, 'data.attributes.preview')
            ->json('data.id');

        $this->postJson("/api/v1/portal/school/students/import/{$id}/commit")->assertStatus(409)->assertJsonPath('errors.0.code', 'STUDENT_IMPORT_NOT_VALIDATED');

        $this->postJson("/api/v1/portal/school/students/import/{$id}/validate")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'failed_validation')
            ->assertJsonPath('data.attributes.report.rows_count', 4)
            ->assertJsonPath('data.attributes.report.valid_count', 2)
            ->assertJsonFragment(['row' => 3, 'field' => 'email'])
            ->assertJsonFragment(['row' => 4, 'field' => 'age'])
            ->assertJsonFragment(['row' => 4, 'field' => 'group']);

        $this->postJson("/api/v1/portal/school/students/import/{$id}/commit")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'imported')
            ->assertJsonPath('data.attributes.result.created_count', 2)
            ->assertJsonPath('data.attributes.result.skipped_count', 2)
            ->assertJsonCount(2, 'meta.credentials')
            ->assertJsonPath('meta.credentials.0.email', 'sara@x.com');

        $sara = Learner::query()->where('name', 'سارة علي')->firstOrFail();
        $this->assertSame('import', $sara->source->value);
        $this->assertSame(GuardianLinkStatus::Invited, $sara->guardianLinks()->sole()->status);
        $this->assertSame(2, Learner::query()->where('name', 'زيد')->firstOrFail()->groups()->count());

        $this->postJson("/api/v1/portal/school/students/import/{$id}/commit")->assertStatus(409)->assertJsonPath('errors.0.code', 'IMPORT_ALREADY_APPLIED');
    }

    #[Test]
    public function only_school_admins_of_an_open_school_reach_the_page(): void
    {
        $teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        $this->actAs($teacher->user, 'teacher');
        $this->getJson('/api/v1/portal/school/students')->assertForbidden();

        $this->school->update(['status' => 'suspended']);
        $this->actAs($this->admin->user, 'school_admin');
        $this->getJson('/api/v1/portal/school/students')->assertForbidden()->assertJsonPath('errors.0.code', 'PORTAL_NO_ACCESS');

        $this->school->update(['status' => 'active']);
        $other = InstitutionMember::factory()->admin()->create(['user_id' => $this->admin->user_id]);
        Learner::factory()->student($other->institution_id)->create();
        $this->getJson('/api/v1/portal/school/students')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/portal/school/students', ['X-Institution-Id' => (string) $other->institution_id])->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/students', ['X-Institution-Id' => '999999'])->assertForbidden();
    }

    #[Test]
    public function a_parent_who_accepts_sees_the_child_in_the_portal(): void
    {
        $student = $this->student(['parent_contact' => 'dad@x.com']);

        $token = null;
        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class, function (InvitationNotification $n) use (&$token): bool {
            $token = $n->token;

            return true;
        });

        $this->postJson("/api/v1/portal/auth/invitations/{$token}/accept", ['name' => 'طارق محمود', 'password' => 'secret123', 'password_confirmation' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('meta.role', 'guardian')
            ->assertJsonPath('meta.roles.0.children.0.learner_id', $student->id);

        $this->actAs($this->admin->user, 'school_admin');
        $this->getJson("/api/v1/portal/school/students/{$student->id}")
            ->assertJsonPath('data.attributes.parent.status', 'linked')
            ->assertJsonPath('data.attributes.parent.name', 'طارق محمود');
    }
}
