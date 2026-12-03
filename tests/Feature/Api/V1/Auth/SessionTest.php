<?php

namespace Tests\Feature\Api\V1\Auth;

use App\Enums\AuditCategory;
use App\Models\AuditLog;
use App\Models\InstitutionMember;
use App\Models\User;
use App\Support\Totp;
use Database\Seeders\CountrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SessionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function me_returns_the_user_and_token_abilities(): void
    {
        $user = User::factory()->owner()->create();
        $token = $user->createToken('phpunit', ['platform'])->plainTextToken;

        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}", 'Accept-Language' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.attributes.email', $user->email)
            ->assertJsonPath('data.attributes.platform_role_label', 'مالكة المنصة')
            ->assertJsonPath('meta.abilities', ['platform']);
    }

    #[Test]
    public function logout_revokes_the_current_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('phpunit', ['platform'])->plainTextToken;

        $this->postJson('/api/v1/auth/logout', [], ['Authorization' => "Bearer {$token}"])->assertNoContent();

        $this->assertSame(0, $user->tokens()->count());
    }

    #[Test]
    public function guests_get_a_json_api_401(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/vnd.api+json')
            ->assertJsonPath('errors.0.code', 'UNAUTHENTICATED');
    }

    #[Test]
    public function a_suspended_user_is_locked_out_and_loses_their_tokens(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('phpunit', ['platform'])->plainTextToken;
        $user->update(['status' => 'suspended']);

        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])
            ->assertForbidden()
            ->assertJsonPath('errors.0.code', 'ACCOUNT_SUSPENDED');

        $this->assertSame(0, $user->tokens()->count());
    }

    #[Test]
    public function a_school_token_cannot_call_platform_routes(): void
    {
        Sanctum::actingAs(User::factory()->school()->create(), ['school']);

        $this->getJson('/api/v1/platform/anything')->assertStatus(404);
        $this->getJson('/api/v1/enums')->assertOk();
    }

    #[Test]
    public function two_factor_setup_confirms_with_a_real_code_and_is_audited(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['platform']);

        $setup = $this->postJson('/api/v1/auth/two-factor/enable')->assertOk()->json('meta');
        $this->assertStringStartsWith('otpauth://totp/', $setup['otpauth_uri']);

        $this->postJson('/api/v1/auth/two-factor/confirm', ['code' => '000000'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'INVALID_TWO_FACTOR_CODE');

        $this->postJson('/api/v1/auth/two-factor/confirm', ['code' => Totp::code($setup['secret'])])
            ->assertOk()
            ->assertJsonCount(8, 'meta.recovery_codes');

        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
        $this->assertTrue(AuditLog::query()->where('action', 'user.two_factor_enabled')->where('category', AuditCategory::Access)->exists());

        $this->postJson('/api/v1/auth/two-factor/enable')
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'TWO_FACTOR_ALREADY_ENABLED');
    }

    #[Test]
    public function school_admins_cannot_turn_two_factor_off(): void
    {
        $member = InstitutionMember::factory()->admin()->create();
        $member->user->forceFill(['two_factor_secret' => Totp::generateSecret(), 'two_factor_confirmed_at' => now()])->save();
        Sanctum::actingAs($member->user, ['school']);

        $this->deleteJson('/api/v1/auth/two-factor', ['password' => 'password'])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'TWO_FACTOR_MANDATORY');
    }

    #[Test]
    public function enums_and_countries_are_served_with_labels_in_the_requested_language(): void
    {
        $this->seed(CountrySeeder::class);
        Sanctum::actingAs(User::factory()->create(), ['platform']);

        $enums = collect($this->getJson('/api/v1/enums', ['Accept-Language' => 'ar'])->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['value' => 'trial', 'label' => 'تجريبية'], $enums['institution_status']['attributes']['options'][1]);

        $this->getJson('/api/v1/countries', ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.0.type', 'countries')
            ->assertJsonPath('data.0.id', 'AU');
    }
}
