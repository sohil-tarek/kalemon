<?php

namespace Tests\Feature\Console;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SyncOwnerTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_leaves_an_existing_owner_password_alone_by_default(): void
    {
        $owner = User::factory()->owner()->create(['email' => 'sara@kalemon.app', 'password' => 'OldPassword1']);
        config(['kalemon.owner.email' => 'sara@kalemon.app', 'kalemon.owner.password' => 'password']);

        $this->artisan('kalemon:sync-owner')->assertSuccessful();

        $this->assertTrue(Hash::check('OldPassword1', $owner->fresh()->password));
    }

    #[Test]
    public function the_reset_switch_sets_the_password_from_the_environment_and_reactivates_the_owner(): void
    {
        $owner = User::factory()->owner()->suspended()->create(['email' => 'sara@kalemon.app', 'password' => 'RandomUnknown1']);
        $owner->createToken('old', ['platform']);
        config(['kalemon.owner.email' => 'sara@kalemon.app', 'kalemon.owner.password' => 'password', 'kalemon.owner.reset_password' => true]);

        $this->artisan('kalemon:sync-owner')->assertSuccessful();

        $owner->refresh();
        $this->assertTrue(Hash::check('password', $owner->password));
        $this->assertSame(UserStatus::Active, $owner->status);
        $this->assertSame(PlatformRole::Owner, $owner->platform_role);
        $this->assertSame(0, $owner->tokens()->count());

        $this->postJson('/api/v1/auth/login', ['email' => 'sara@kalemon.app', 'password' => 'password'])->assertOk();
    }

    #[Test]
    public function it_creates_a_missing_owner_and_refuses_to_reset_without_a_password(): void
    {
        config(['kalemon.owner.email' => 'new-owner@example.com', 'kalemon.owner.password' => 'Secret12345']);
        $this->artisan('kalemon:sync-owner')->assertSuccessful();
        $this->assertTrue(User::query()->where('email', 'new-owner@example.com')->exists());

        config(['kalemon.owner.password' => null]);
        $this->artisan('kalemon:sync-owner --reset-password')->assertFailed();
    }
}
