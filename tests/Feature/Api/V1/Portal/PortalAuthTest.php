<?php

namespace Tests\Feature\Api\V1\Portal;

use App\Enums\InviteeType;
use App\Enums\LearnerStatus;
use App\Enums\UserStatus;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Services\InvitationService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PortalAuthTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $email, ?string $role = null, string $password = 'password'): TestResponse
    {
        return $this->postJson('/api/v1/portal/auth/login', array_filter(['email' => $email, 'password' => $password, 'role' => $role, 'device_name' => 'school-web']));
    }

    #[Test]
    public function each_kind_of_account_logs_in_and_gets_its_role(): void
    {
        $school = Institution::factory()->create(['name' => 'مدرسة النور']);
        $teacher = InstitutionMember::factory()->create(['institution_id' => $school->id]);
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $school->id]);
        $student = Learner::factory()->student($school)->create(['user_id' => User::factory()->learner()->create()->id]);
        $child = Learner::factory()->student($school)->create(['name' => 'يوسف']);
        $guardian = User::factory()->guardian()->create();
        $child->update(['guardian_id' => $guardian->id]);

        $this->login($teacher->user->email)
            ->assertOk()
            ->assertJsonPath('meta.role', 'teacher')
            ->assertJsonPath('meta.roles.0.institution.name', 'مدرسة النور')
            ->assertJsonPath('meta.token_type', 'Bearer');

        $this->login($admin->user->email, 'school_admin')->assertOk()->assertJsonPath('meta.role', 'school_admin');

        $this->login($student->user->email, 'student')
            ->assertOk()
            ->assertJsonPath('meta.role', 'student')
            ->assertJsonPath('meta.roles.0.learner_id', $student->id);

        $this->login($guardian->email, 'guardian')
            ->assertOk()
            ->assertJsonPath('meta.role', 'guardian')
            ->assertJsonPath('meta.roles.0.children.0.name', 'يوسف');
    }

    #[Test]
    public function the_portal_has_no_two_factor_step(): void
    {
        $member = InstitutionMember::factory()->create();
        $member->user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();

        $this->login($member->user->email)
            ->assertOk()
            ->assertJsonMissingPath('meta.two_factor_required')
            ->assertJsonPath('meta.role', 'teacher');

        $this->postJson('/api/v1/portal/auth/two-factor/challenge', ['challenge_token' => 'x'])->assertNotFound();
    }

    #[Test]
    public function the_role_must_match_the_account(): void
    {
        $member = InstitutionMember::factory()->admin()->create();
        InstitutionMember::factory()->admin()->create(['user_id' => $member->user_id]);
        InstitutionMember::factory()->create(['user_id' => $member->user_id]);

        $this->login($member->user->email, 'school_admin')
            ->assertOk()
            ->assertJsonPath('meta.role', 'school_admin')
            ->assertJsonCount(2, 'meta.roles');

        $this->login($member->user->email, 'teacher')->assertOk()->assertJsonCount(1, 'meta.roles');

        $this->login($member->user->email, 'guardian')
            ->assertForbidden()
            ->assertJsonPath('errors.0.code', 'ROLE_MISMATCH')
            ->assertJsonPath('meta.role', 'guardian');

        $teacherOnly = InstitutionMember::factory()->create();
        $this->login($teacherOnly->user->email, 'school_admin')->assertForbidden()->assertJsonPath('errors.0.code', 'ROLE_MISMATCH');

        $this->login($teacherOnly->user->email, 'boss')
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/role');

        // Without a role, an admin-and-teacher account logs in as school_admin.
        $this->login($member->user->email)->assertOk()->assertJsonPath('meta.role', 'school_admin');
    }

    #[Test]
    public function without_a_role_the_login_finds_it_and_the_token_keeps_it(): void
    {
        $teacher = InstitutionMember::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create();
        $student = Learner::factory()->student()->create(['user_id' => User::factory()->learner()->create()->id]);
        $guardian = Learner::factory()->create()->guardian;

        foreach ([
            [$teacher->user->email, 'teacher'],
            [$admin->user->email, 'school_admin'],
            [$student->user->email, 'student'],
            [$guardian->email, 'guardian'],
        ] as [$email, $role]) {
            $token = $this->login($email)->assertOk()->assertJsonPath('meta.role', $role)->json('meta.token');

            $this->app['auth']->forgetGuards();
            $this->withToken($token)->getJson('/api/v1/portal/auth/me')->assertOk()->assertJsonPath('meta.role', $role);
            $this->app['auth']->forgetGuards();
        }

        // An admin whose school is suspended but who teaches elsewhere logs in as teacher.
        $both = InstitutionMember::factory()->admin()->create(['institution_id' => Institution::factory()->suspended()]);
        InstitutionMember::factory()->create(['user_id' => $both->user_id]);
        $this->login($both->user->email)->assertOk()->assertJsonPath('meta.role', 'teacher');

        $this->login(User::factory()->owner()->create()->email)->assertForbidden()->assertJsonPath('errors.0.code', 'USE_PLATFORM_LOGIN');
    }

    #[Test]
    public function the_token_carries_the_role(): void
    {
        $member = InstitutionMember::factory()->admin()->create();
        InstitutionMember::factory()->create(['user_id' => $member->user_id]);

        $token = $this->login($member->user->email, 'teacher')->json('meta.token');
        $this->assertContains('portal:teacher', $member->user->tokens()->sole()->abilities);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/portal/auth/me')
            ->assertOk()
            ->assertJsonPath('meta.role', 'teacher')
            ->assertJsonCount(1, 'meta.roles');

        // A school token without a portal role (e.g. from the admin login) is refused.
        $plain = $member->user->createToken('old', ['school'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->getJson('/api/v1/portal/auth/me')->assertForbidden();
    }

    #[Test]
    public function the_portal_refuses_team_accounts_and_blocked_schools(): void
    {
        $this->login(User::factory()->owner()->create()->email)
            ->assertForbidden()
            ->assertJsonPath('errors.0.code', 'USE_PLATFORM_LOGIN');

        $this->login(User::factory()->owner()->create()->email, 'teacher', 'wrong')
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'INVALID_CREDENTIALS');

        $suspendedSchool = InstitutionMember::factory()->create(['institution_id' => Institution::factory()->suspended()]);
        $this->login($suspendedSchool->user->email)->assertForbidden()->assertJsonPath('errors.0.code', 'SCHOOL_SUSPENDED');

        $suspendedMember = InstitutionMember::factory()->create(['status' => UserStatus::Suspended]);
        $this->login($suspendedMember->user->email)->assertForbidden()->assertJsonPath('errors.0.code', 'PORTAL_NO_ACCESS');

        $student = Learner::factory()->student()->create(['user_id' => User::factory()->learner()->create()->id, 'status' => LearnerStatus::Suspended]);
        $this->login($student->user->email, 'student')->assertForbidden()->assertJsonPath('errors.0.code', 'ACCOUNT_SUSPENDED');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[Test]
    public function platform_tokens_cannot_use_the_portal_and_portal_tokens_cannot_use_the_admin_api(): void
    {
        $ownerToken = $this->postJson('/api/v1/auth/login', ['email' => User::factory()->owner()->create()->email, 'password' => 'password'])->json('meta.token');
        $this->withToken($ownerToken)->getJson('/api/v1/portal/auth/me')->assertForbidden()->assertJsonPath('errors.0.code', 'FORBIDDEN');

        $teacherToken = $this->login(InstitutionMember::factory()->create()->user->email)->json('meta.token');
        $this->app['auth']->forgetGuards();
        $this->withToken($teacherToken)->getJson('/api/v1/platform/badges')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($teacherToken)->getJson('/api/v1/portal/auth/me')->assertOk()->assertJsonPath('meta.role', 'teacher')->assertJsonMissingPath('meta.token');
    }

    #[Test]
    public function me_profile_password_and_logout(): void
    {
        $member = InstitutionMember::factory()->create();
        $other = $member->user->createToken('phone', ['school', 'portal:teacher'])->plainTextToken;
        $token = $this->login($member->user->email)->json('meta.token');

        $this->withToken($token)->patchJson('/api/v1/portal/auth/me', ['name' => 'منى علي', 'locale' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'منى علي')
            ->assertJsonPath('data.attributes.locale', 'en');

        $this->withToken($token)->putJson('/api/v1/portal/auth/password', ['current_password' => 'wrong', 'password' => 'newpass123', 'password_confirmation' => 'newpass123'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/current_password');

        $this->withToken($token)->putJson('/api/v1/portal/auth/password', ['current_password' => 'password', 'password' => 'newpass123', 'password_confirmation' => 'newpass123'])
            ->assertOk();
        $this->assertSame(1, $member->user->tokens()->count(), 'Other devices are logged out.');
        $this->assertDatabaseHas('audit_logs', ['action' => 'portal.password_changed', 'actor_id' => $member->user_id]);

        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/v1/portal/auth/me')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/portal/auth/logout')->assertNoContent();
        $this->assertSame(0, $member->user->tokens()->count());
    }

    #[Test]
    public function an_invited_teacher_reads_the_invitation_then_accepts_it(): void
    {
        Notification::fake();
        $school = Institution::factory()->create(['name' => 'مدرسة الرواد']);
        $member = InstitutionMember::factory()->create([
            'institution_id' => $school->id,
            'user_id' => User::factory()->school()->invited()->create(['email' => 'new@school.edu'])->id,
            'status' => UserStatus::Invited,
        ]);
        app(InvitationService::class)->invite('new@school.edu', InviteeType::Teacher, $member, $school, User::factory()->owner()->create()->id);

        $token = '';
        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class, function (InvitationNotification $notification) use (&$token): bool {
            $token = $notification->token;
            $this->assertStringStartsWith(config('kalemon.portal_frontend_url'), $notification->toMail(new AnonymousNotifiable)->actionUrl);

            return true;
        });

        $this->login('new@school.edu')->assertStatus(422);

        $this->getJson("/api/v1/portal/auth/invitations/{$token}")
            ->assertOk()
            ->assertJsonPath('data.attributes.invitee_type', 'teacher')
            ->assertJsonPath('data.attributes.institution.name', 'مدرسة الرواد');

        $this->postJson("/api/v1/portal/auth/invitations/{$token}/accept", ['name' => 'منى', 'password' => 'secret123', 'password_confirmation' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('meta.role', 'teacher');

        $this->getJson("/api/v1/portal/auth/invitations/{$token}")->assertStatus(410);
    }

    #[Test]
    public function team_invitations_are_not_opened_by_the_portal(): void
    {
        Notification::fake();
        $user = User::factory()->owner()->invited()->create();
        app(InvitationService::class)->invite($user->email, InviteeType::PlatformUser, $user, null, User::factory()->owner()->create()->id);

        $token = '';
        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class, function (InvitationNotification $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });

        $this->getJson("/api/v1/portal/auth/invitations/{$token}")->assertNotFound();
        $this->postJson("/api/v1/portal/auth/invitations/{$token}/accept", ['password' => 'secret123', 'password_confirmation' => 'secret123'])->assertNotFound();
    }

    #[Test]
    public function password_reset_links_open_the_portal_and_only_for_portal_accounts(): void
    {
        Notification::fake();
        $member = InstitutionMember::factory()->create();
        $owner = User::factory()->owner()->create();

        $this->postJson('/api/v1/portal/auth/forgot-password', ['email' => $owner->email])->assertStatus(202);
        Notification::assertNotSentTo($owner, ResetPassword::class);

        $this->postJson('/api/v1/portal/auth/forgot-password', ['email' => $member->user->email])->assertStatus(202);

        $resetToken = '';
        Notification::assertSentTo($member->user, ResetPassword::class, function (ResetPassword $notification) use (&$resetToken, $member): bool {
            $resetToken = $notification->token;
            $this->assertStringStartsWith(config('kalemon.portal_frontend_url'), $notification->toMail($member->user)->actionUrl);

            return true;
        });

        $this->postJson('/api/v1/portal/auth/reset-password', [
            'token' => $resetToken, 'email' => $member->user->email, 'password' => 'newpass123', 'password_confirmation' => 'newpass123',
        ])->assertOk();

        $this->login($member->user->email, 'teacher', 'newpass123')->assertOk();
    }
}
