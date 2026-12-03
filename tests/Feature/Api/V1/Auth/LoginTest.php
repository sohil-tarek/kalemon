<?php

namespace Tests\Feature\Api\V1\Auth;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_platform_user_logs_in_and_gets_a_platform_token(): void
    {
        $user = User::factory()->owner()->create(['email' => 'sara@kalemon.app']);

        $response = $this->postJson('/api/v1/auth/login', ['email' => 'SARA@kalemon.app', 'password' => 'password', 'device_name' => 'phpunit']);

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.api+json')
            ->assertJsonPath('data.type', 'users')
            ->assertJsonPath('data.id', (string) $user->id)
            ->assertJsonPath('data.attributes.platform_role', 'owner')
            ->assertJsonPath('meta.token_type', 'Bearer')
            ->assertJsonPath('meta.audience', 'platform');

        $this->assertSame(['platform'], $user->tokens()->first()->abilities);
    }

    #[Test]
    public function a_wrong_password_is_rejected_with_a_translated_error(): void
    {
        User::factory()->create(['email' => 'sara@kalemon.app']);

        $this->postJson('/api/v1/auth/login', ['email' => 'sara@kalemon.app', 'password' => 'wrong'], ['Accept-Language' => 'ar'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'INVALID_CREDENTIALS')
            ->assertJsonPath('errors.0.detail', 'البريد الإلكتروني أو كلمة المرور غير صحيحة.');
    }

    #[Test]
    public function missing_fields_return_one_error_per_field_with_a_pointer(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'not-an-email'], ['Accept-Language' => 'en'])
            ->assertStatus(422)
            ->assertJsonCount(2, 'errors')
            ->assertJsonPath('errors.0.code', 'VALIDATION_FAILED')
            ->assertJsonPath('errors.0.source.pointer', '/email')
            ->assertJsonPath('errors.1.source.pointer', '/password');
    }

    #[Test]
    public function suspended_and_not_yet_activated_accounts_cannot_log_in(): void
    {
        User::factory()->suspended()->create(['email' => 'off@kalemon.app']);
        User::factory()->invited()->create(['email' => 'new@kalemon.app']);

        $this->postJson('/api/v1/auth/login', ['email' => 'off@kalemon.app', 'password' => 'password'])
            ->assertForbidden()
            ->assertJsonPath('errors.0.code', 'ACCOUNT_SUSPENDED');

        $this->postJson('/api/v1/auth/login', ['email' => 'new@kalemon.app', 'password' => 'password'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'INVALID_CREDENTIALS');
    }

    #[Test]
    public function with_two_factor_on_login_needs_a_second_step(): void
    {
        $secret = Totp::generateSecret();
        $user = User::factory()->create(['email' => 'sara@kalemon.app']);
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => ['aaaaa-bbbbb'],
            'two_factor_confirmed_at' => now(),
        ])->save();

        $challenge = $this->postJson('/api/v1/auth/login', ['email' => 'sara@kalemon.app', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('meta.two_factor_required', true)
            ->assertJsonMissingPath('data')
            ->json('meta.challenge_token');

        $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => '000000'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'INVALID_TWO_FACTOR_CODE');

        $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge_token' => $challenge, 'code' => Totp::code($secret)])
            ->assertOk()
            ->assertJsonPath('meta.audience', 'platform');

        $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge_token' => $challenge, 'recovery_code' => 'aaaaa-bbbbb'])
            ->assertOk();

        $this->assertSame([], $user->fresh()->two_factor_recovery_codes);
    }

    #[Test]
    public function a_tampered_challenge_token_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge_token' => 'garbage', 'code' => '123456'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'TWO_FACTOR_CHALLENGE_EXPIRED');
    }

    #[Test]
    public function login_is_rate_limited(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/auth/login', ['email' => 'x@kalemon.app', 'password' => 'nope']);
        }

        $this->postJson('/api/v1/auth/login', ['email' => 'x@kalemon.app', 'password' => 'nope'])
            ->assertStatus(429)
            ->assertJsonPath('errors.0.code', 'TOO_MANY_REQUESTS');
    }
}
