<?php

namespace Tests\Feature\Api\V1\Auth;

use App\Enums\InvitationStatus;
use App\Enums\InviteeType;
use App\Enums\UserStatus;
use App\Models\InstitutionMember;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Services\InvitationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use RefreshDatabase;

    private string $token = '';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    #[Test]
    public function an_invited_school_admin_sets_a_password_and_is_logged_in(): void
    {
        $member = $this->invitedSchoolAdmin();

        $this->postJson("/api/v1/auth/invitations/{$this->token}/accept", [
            'name' => 'أحمد الكبيسي',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ])
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'أحمد الكبيسي')
            ->assertJsonPath('meta.audience', 'school');

        $this->assertSame(UserStatus::Active, $member->user->fresh()->status);
        $this->assertSame(UserStatus::Active, $member->fresh()->status);
        $this->assertSame(InvitationStatus::Accepted, Invitation::query()->firstOrFail()->status);

        $this->postJson("/api/v1/auth/invitations/{$this->token}/accept", ['password' => 'secret123', 'password_confirmation' => 'secret123'])
            ->assertStatus(410)
            ->assertJsonPath('errors.0.code', 'INVITATION_USED');
    }

    #[Test]
    public function an_expired_invitation_cannot_be_used(): void
    {
        $this->invitedSchoolAdmin();
        $this->travel(8)->days();

        $this->postJson("/api/v1/auth/invitations/{$this->token}/accept", ['password' => 'secret123', 'password_confirmation' => 'secret123'])
            ->assertStatus(410)
            ->assertJsonPath('errors.0.code', 'INVITATION_EXPIRED');
    }

    #[Test]
    public function an_unknown_token_is_a_404_and_weak_passwords_are_refused(): void
    {
        $this->postJson('/api/v1/auth/invitations/nope/accept', ['password' => 'secret123', 'password_confirmation' => 'secret123'])
            ->assertNotFound();

        $this->invitedSchoolAdmin();

        $this->postJson("/api/v1/auth/invitations/{$this->token}/accept", ['password' => 'short', 'password_confirmation' => 'short'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/password');
    }

    #[Test]
    public function resending_replaces_the_old_link(): void
    {
        $this->invitedSchoolAdmin();
        $oldToken = $this->token;
        $invitation = Invitation::query()->firstOrFail();

        app(InvitationService::class)->resend($invitation);

        $this->postJson("/api/v1/auth/invitations/{$oldToken}/accept", ['password' => 'secret123', 'password_confirmation' => 'secret123'])
            ->assertNotFound();
        $this->assertSame(1, $invitation->fresh()->resent_count);
    }

    private function invitedSchoolAdmin(): InstitutionMember
    {
        $user = User::factory()->school()->invited()->create(['email' => 'ahmed@school.example']);
        $member = InstitutionMember::factory()->admin()->create(['user_id' => $user->id, 'status' => UserStatus::Invited]);

        app(InvitationService::class)->invite($user->email, InviteeType::SchoolAdmin, $member, $member->institution, User::factory()->owner()->create()->id);

        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class, function (InvitationNotification $notification): bool {
            $this->token = $notification->token;

            return true;
        });

        return $member;
    }
}
