<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\InstitutionGuardian;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Notifications\VerifyGuardianEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ParentTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $admin;

    private Learner $yousef;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->withHeader('Accept-Language', 'ar');
        $this->school = Institution::factory()->create(['name' => 'مدرسة الرواد']);
        $this->admin = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        $this->yousef = Learner::factory()->student($this->school)->create(['name' => 'يوسف خالد', 'user_id' => User::factory()->learner()->create(['email' => 'yousef@school.edu'])->id]);
        $this->asAdmin();
    }

    private function asAdmin(): void
    {
        Sanctum::actingAs($this->admin->user, ['school', 'portal:school_admin']);
    }

    private function parent(array $overrides = []): InstitutionGuardian
    {
        $id = $this->postJson('/api/v1/portal/school/parents', [
            'full_name' => 'خالد إبراهيم', 'email' => 'khaled.i@gmail.com', 'password' => 'Kalemon-3685', 'student_id' => $this->yousef->id, ...$overrides,
        ])->assertCreated()->json('data.id');

        return InstitutionGuardian::query()->findOrFail($id);
    }

    private function verify(User $user): void
    {
        $this->get(VerifyGuardianEmail::url($user))->assertRedirectContains('/login?email_verified=1');
    }

    #[Test]
    public function the_school_adds_a_parent_who_confirms_the_email_before_logging_in(): void
    {
        $this->postJson('/api/v1/portal/school/parents', ['full_name' => 'خالد إبراهيم', 'email' => 'Khaled.I@gmail.com', 'password' => 'Kalemon-3685', 'student_id' => $this->yousef->id])
            ->assertCreated()
            ->assertJsonPath('data.type', 'parents')
            ->assertJsonPath('data.attributes.email', 'khaled.i@gmail.com')
            ->assertJsonPath('data.attributes.children.0.student_name', 'يوسف خالد')
            ->assertJsonPath('data.attributes.link_status', 'pending_email')
            ->assertJsonPath('data.attributes.source', 'manual')
            ->assertJsonPath('data.meta.available_actions', ['view', 'edit', 'link_student', 'unlink_student', 'resend_invite', 'disable']);

        $user = User::query()->where('email', 'khaled.i@gmail.com')->sole();
        Notification::assertSentTo($user, VerifyGuardianEmail::class);
        $this->assertSame(config('kalemon.terms_version'), AuditLog::query()->where('action', 'school.parent_terms_accepted')->sole()->metadata['terms_version']);

        $this->postJson('/api/v1/portal/auth/login', ['email' => 'khaled.i@gmail.com', 'password' => 'Kalemon-3685'])
            ->assertForbidden()
            ->assertJsonPath('errors.0.code', 'EMAIL_NOT_VERIFIED');

        $this->get('/api/v1/portal/auth/verify-email/'.$user->id.'/wrong')->assertRedirectContains('email_verified=0');
        $this->verify($user);

        $this->postJson('/api/v1/portal/auth/login', ['email' => 'khaled.i@gmail.com', 'password' => 'Kalemon-3685'])
            ->assertOk()
            ->assertJsonPath('meta.role', 'guardian')
            ->assertJsonPath('meta.roles.0.children.0.name', 'يوسف خالد');

        $this->asAdmin();
        $this->getJson('/api/v1/portal/school/parents')
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('data.0.attributes.link_status', 'linked')
            ->assertJsonPath('data.0.meta.available_actions', ['view', 'edit', 'link_student', 'unlink_student', 'disable']);
        $this->postJson('/api/v1/portal/school/parents/'.InstitutionGuardian::query()->value('id').'/resend-invite')
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'PARENT_ALREADY_LINKED');
        $this->getJson("/api/v1/portal/school/students/{$this->yousef->id}")->assertJsonPath('data.attributes.parent.status', 'linked');
    }

    #[Test]
    public function a_student_may_have_two_parents_and_a_parent_several_children(): void
    {
        $father = $this->parent();
        $mother = $this->parent(['full_name' => 'منى علي', 'email' => 'mona@gmail.com']);
        $sister = Learner::factory()->student($this->school)->create(['name' => 'سلمى خالد']);

        $this->postJson('/api/v1/portal/school/parents/bulk/link-student', ['parent_ids' => [$father->id, $mother->id], 'student_id' => $sister->id])
            ->assertOk()
            ->assertJsonPath('meta.succeeded', [$father->id, $mother->id]);

        $this->getJson("/api/v1/portal/school/parents/{$father->id}/children")->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/portal/school/students/{$sister->id}")->assertJsonCount(2, 'data.attributes.parents');
        $this->getJson('/api/v1/portal/school/parents?filter[search]=سلمى')->assertJsonCount(2, 'data');
    }

    #[Test]
    public function delete_needs_no_children_and_no_activity(): void
    {
        $row = $this->parent();

        $this->deleteJson("/api/v1/portal/school/parents/{$row->id}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'PARENT_HAS_CHILDREN')
            ->assertJsonPath('meta.suggested_action', 'unlink');

        $this->deleteJson("/api/v1/portal/school/parents/{$row->id}/children/{$this->yousef->id}")
            ->assertOk()
            ->assertJsonPath('data.attributes.children_count', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'school.parent_unlinked']);

        $row->guardian->forceFill(['last_active_at' => now()])->save();
        $this->deleteJson("/api/v1/portal/school/parents/{$row->id}")->assertStatus(409)->assertJsonPath('errors.0.code', 'PARENT_HAS_ACTIVITY');

        $row->guardian->forceFill(['last_active_at' => null])->save();
        $this->deleteJson("/api/v1/portal/school/parents/{$row->id}")->assertNoContent();
        $this->assertNull(User::query()->where('email', 'khaled.i@gmail.com')->first());
    }

    #[Test]
    public function disabling_cuts_the_parent_off_at_once(): void
    {
        $row = $this->parent();
        $this->verify($row->guardian);
        $token = $row->guardian->createToken('phone', ['learner', 'portal:guardian'])->plainTextToken;

        $this->postJson("/api/v1/portal/school/parents/{$row->id}/disable")->assertOk()->assertJsonPath('data.attributes.link_status', 'disabled');
        $this->assertSame(0, $row->guardian->tokens()->count());
        $this->getJson("/api/v1/portal/school/students/{$this->yousef->id}")->assertJsonPath('data.attributes.parent.status', 'disabled');

        $this->postJson('/api/v1/portal/auth/login', ['email' => 'khaled.i@gmail.com', 'password' => 'Kalemon-3685'])->assertForbidden()->assertJsonPath('errors.0.code', 'ACCOUNT_SUSPENDED');

        $this->asAdmin();
        $this->postJson("/api/v1/portal/school/parents/{$row->id}/enable")->assertOk()->assertJsonPath('data.attributes.link_status', 'linked');
    }

    #[Test]
    public function invitations_from_the_students_page_can_be_resent_or_revoked(): void
    {
        $other = Learner::factory()->student($this->school)->create();
        $this->patchJson("/api/v1/portal/school/students/{$other->id}", ['parent_contact' => 'dad@gmail.com'])->assertOk();
        $row = InstitutionGuardian::query()->sole();

        $this->getJson("/api/v1/portal/school/parents/{$row->id}")
            ->assertJsonPath('data.attributes.link_status', 'invite_sent')
            ->assertJsonPath('data.attributes.source', 'link_invite');

        $this->postJson('/api/v1/portal/school/parents/bulk/resend-invite', ['parent_ids' => [$row->id]])->assertJsonPath('meta.succeeded', [$row->id]);
        Notification::assertSentTimes(InvitationNotification::class, 2);

        $this->getJson('/api/v1/portal/school/parents/stats')
            ->assertJsonPath('data.attributes.invite_sent', 1)
            ->assertJsonPath('data.attributes.oldest_pending_invite_days', 0);

        $this->postJson("/api/v1/portal/school/parents/{$row->id}/revoke-invite")->assertNoContent();
        $this->assertSame(0, InstitutionGuardian::query()->count());
        $this->getJson("/api/v1/portal/school/students/{$other->id}")->assertJsonPath('data.attributes.parent.status', 'none');
    }

    #[Test]
    public function a_parent_links_another_child_with_a_one_time_code(): void
    {
        $row = $this->parent();
        $sister = Learner::factory()->student($this->school)->create(['name' => 'سلمى خالد']);

        $code = $this->postJson("/api/v1/portal/school/students/{$sister->id}/link-code")->assertCreated()->json('meta.code');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code);

        Sanctum::actingAs($row->guardian, ['learner', 'portal:guardian']);
        $this->postJson('/api/v1/portal/guardian/link-child', ['code' => $code])->assertForbidden()->assertJsonPath('errors.0.code', 'EMAIL_NOT_VERIFIED');

        $this->verify($row->guardian);
        Sanctum::actingAs($row->guardian->fresh(), ['learner', 'portal:guardian']);
        $this->postJson('/api/v1/portal/guardian/link-child', ['code' => 'AAAA-BBBB'])->assertStatus(422)->assertJsonPath('errors.0.code', 'LINK_CODE_INVALID');
        $this->postJson('/api/v1/portal/guardian/link-child', ['code' => strtolower($code)])
            ->assertCreated()
            ->assertJsonPath('data.attributes.name', 'سلمى خالد');
        $this->postJson('/api/v1/portal/guardian/link-child', ['code' => $code])->assertStatus(422);

        $this->getJson('/api/v1/portal/auth/me')->assertJsonCount(2, 'meta.roles.0.children');
    }

    #[Test]
    public function stats_list_and_import(): void
    {
        Storage::fake('local');
        $this->parent();
        $this->getJson('/api/v1/portal/school/parents/stats')
            ->assertJsonPath('data.attributes.total', 1)
            ->assertJsonPath('data.attributes.pending_email', 1)
            ->assertJsonPath('data.attributes.linked_pct', 0);
        $this->getJson('/api/v1/portal/school/parents?filter[segment]=pending_email')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/parents?sort=child_name')->assertOk();

        $csv = "الاسم,البريد الإلكتروني,الطالب\nسامي,sami@gmail.com,yousef@school.edu\nمجهول,x@gmail.com,nobody@school.edu\n";
        $id = $this->post('/api/v1/portal/school/parents/import/upload', ['file' => UploadedFile::fake()->createWithContent('p.csv', $csv)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.mapping.student', 2)
            ->json('data.id');
        $this->postJson("/api/v1/portal/school/parents/import/{$id}/validate")->assertJsonFragment(['row' => 3, 'field' => 'student']);
        $this->postJson("/api/v1/portal/school/parents/import/{$id}/commit")
            ->assertOk()
            ->assertJsonPath('data.attributes.result.created_count', 1)
            ->assertJsonCount(1, 'meta.credentials');

        $this->getJson('/api/v1/portal/school/parents?filter[search]=sami')->assertJsonPath('data.0.attributes.source', 'import');
        $this->postJson('/api/v1/portal/school/parents/bulk/export', ['parent_ids' => [InstitutionGuardian::query()->value('id')], 'format' => 'csv'])->assertOk();
    }
}
