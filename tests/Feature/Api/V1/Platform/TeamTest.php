<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\AuditCategory;
use App\Enums\InvitationStatus;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TeamTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->owner = User::factory()->owner()->create(['name' => 'سارة', 'email' => 'sara@kalemon.app']);
        Sanctum::actingAs($this->owner, ['platform']);
    }

    #[Test]
    public function the_owner_lists_only_platform_users_with_filters_sorting_and_pagination(): void
    {
        User::factory()->platform(PlatformRole::CentralContentEditor)->create(['name' => 'منى', 'email' => 'mona@kalemon.app']);
        User::factory()->platform(PlatformRole::TechnicalSupport)->suspended()->create(['name' => 'خالد']);
        User::factory()->school()->create(['name' => 'not on the team']);

        $this->getJson('/api/v1/platform/team')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.attributes.name', 'خالد')
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/v1/platform/team?filter[status]=active&sort=-name')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.attributes.name', 'منى');

        $this->getJson('/api/v1/platform/team?filter[search]=mona@')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.platform_role', 'central_content_editor');

        $this->getJson('/api/v1/platform/team?page[size]=1&page[number]=2')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 3);
    }

    #[Test]
    public function unknown_filters_are_a_400(): void
    {
        $this->getJson('/api/v1/platform/team?filter[password]=x')
            ->assertStatus(400)
            ->assertJsonPath('errors.0.code', 'BAD_REQUEST');
    }

    #[Test]
    public function other_platform_roles_cannot_manage_the_team(): void
    {
        Sanctum::actingAs(User::factory()->platform(PlatformRole::CentralContentEditor)->create(), ['platform']);

        $this->getJson('/api/v1/platform/team')->assertForbidden()->assertJsonPath('errors.0.code', 'FORBIDDEN');
        $this->postJson('/api/v1/platform/team', ['name' => 'x', 'email' => 'x@kalemon.app', 'platform_role' => 'owner'])->assertForbidden();
    }

    #[Test]
    public function a_school_account_is_not_found_through_the_team_endpoints(): void
    {
        $schoolUser = User::factory()->school()->create();

        $this->getJson("/api/v1/platform/team/{$schoolUser->id}")->assertNotFound();
    }

    #[Test]
    public function inviting_a_member_creates_an_invited_account_emails_a_link_and_is_audited(): void
    {
        $response = $this->postJson('/api/v1/platform/team', [
            'name' => 'منى',
            'email' => ' Mona@Kalemon.app ',
            'platform_role' => 'central_content_editor',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.attributes.email', 'mona@kalemon.app')
            ->assertJsonPath('data.attributes.status', 'invited')
            ->assertJsonPath('data.meta.can.resend_invitation', true);

        $member = User::query()->where('email', 'mona@kalemon.app')->firstOrFail();
        $this->assertSame(InvitationStatus::Pending, Invitation::query()->whereMorphedTo('invitable', $member)->firstOrFail()->status);
        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class);
        $this->assertTrue(AuditLog::query()->where('action', 'team.member_invited')->where('category', AuditCategory::Team)->where('actor_id', $this->owner->id)->exists());

        $this->postJson('/api/v1/platform/team', ['name' => 'x', 'email' => 'mona@kalemon.app', 'platform_role' => 'owner'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/email');
    }

    #[Test]
    public function changing_a_role_records_before_and_after(): void
    {
        $member = User::factory()->platform(PlatformRole::TechnicalSupport)->create();

        $this->patchJson("/api/v1/platform/team/{$member->id}", ['platform_role' => 'platform_analytics'])
            ->assertOk()
            ->assertJsonPath('data.attributes.platform_role', 'platform_analytics');

        $log = AuditLog::query()->where('action', 'team.member_role_changed')->firstOrFail();
        $this->assertSame(['platform_role' => 'technical_support'], $log->metadata['before']);
        $this->assertSame(['platform_role' => 'platform_analytics'], $log->metadata['after']);
    }

    #[Test]
    public function the_owner_cannot_demote_or_suspend_themselves(): void
    {
        $this->patchJson("/api/v1/platform/team/{$this->owner->id}", ['platform_role' => 'platform_analytics'])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'CANNOT_CHANGE_OWN_ACCOUNT');

        $this->postJson("/api/v1/platform/team/{$this->owner->id}/suspend")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'CANNOT_CHANGE_OWN_ACCOUNT');

        $this->patchJson("/api/v1/platform/team/{$this->owner->id}", ['name' => 'سارة أحمد'])->assertOk();
    }

    #[Test]
    public function the_last_active_owner_cannot_be_suspended_or_demoted(): void
    {
        $secondOwner = User::factory()->owner()->create();

        $this->postJson("/api/v1/platform/team/{$secondOwner->id}/suspend")->assertOk();

        // Safety net: even if the acting owner's own account is no longer active,
        // the only remaining active owner can never be removed.
        $actingOwner = User::factory()->owner()->create();
        Sanctum::actingAs($actingOwner, ['platform']);
        $actingOwner->newQuery()->whereKey($actingOwner->id)->update(['status' => UserStatus::Suspended]);

        $this->postJson("/api/v1/platform/team/{$this->owner->id}/suspend")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'LAST_OWNER');

        $this->patchJson("/api/v1/platform/team/{$this->owner->id}", ['platform_role' => 'technical_support'])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'LAST_OWNER');
    }

    #[Test]
    public function suspending_logs_the_member_out_and_activating_restores_them(): void
    {
        $member = User::factory()->platform(PlatformRole::CentralContentEditor)->create();
        $member->createToken('phone', ['platform']);

        $this->postJson("/api/v1/platform/team/{$member->id}/suspend")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'suspended')
            ->assertJsonPath('data.meta.can.activate', true)
            ->assertJsonPath('data.meta.can.suspend', false);
        $this->assertSame(0, $member->tokens()->count());

        $this->postJson("/api/v1/platform/team/{$member->id}/suspend")->assertForbidden();

        $this->postJson("/api/v1/platform/team/{$member->id}/activate")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'active');

        $this->assertSame(['team.member_suspended', 'team.member_activated'], AuditLog::query()->orderBy('id')->pluck('action')->all());
    }

    #[Test]
    public function an_invitation_can_be_resent_only_while_the_member_is_invited(): void
    {
        $this->postJson('/api/v1/platform/team', ['name' => 'ريم', 'email' => 'reem@kalemon.app', 'platform_role' => 'platform_analytics'])->assertCreated();
        $member = User::query()->where('email', 'reem@kalemon.app')->firstOrFail();

        $this->postJson("/api/v1/platform/team/{$member->id}/resend-invitation")
            ->assertOk()
            ->assertJsonStructure(['meta' => ['invitation_expires_at']]);

        $this->assertSame(1, Invitation::query()->whereMorphedTo('invitable', $member)->firstOrFail()->resent_count);
        Notification::assertSentToTimes(new AnonymousNotifiable, InvitationNotification::class, 2);

        $active = User::factory()->platform(PlatformRole::TechnicalSupport)->create();
        $this->postJson("/api/v1/platform/team/{$active->id}/resend-invitation")->assertForbidden();
    }
}
