<?php

namespace Database\Factories;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => UserType::Platform,
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'platform_role' => PlatformRole::CentralContentEditor,
            'status' => UserStatus::Active,
            'locale' => 'ar',
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * A platform-team member with the given role.
     */
    public function platform(PlatformRole $role): static
    {
        return $this->state(fn (): array => ['type' => UserType::Platform, 'platform_role' => $role]);
    }

    public function owner(): static
    {
        return $this->platform(PlatformRole::Owner);
    }

    public function school(): static
    {
        return $this->state(fn (): array => ['type' => UserType::School, 'platform_role' => null]);
    }

    public function guardian(): static
    {
        return $this->state(fn (): array => ['type' => UserType::Guardian, 'platform_role' => null, 'name' => null]);
    }

    public function learner(): static
    {
        return $this->state(fn (): array => ['type' => UserType::Learner, 'platform_role' => null]);
    }

    /**
     * An invited account that has not set a password yet.
     */
    public function invited(): static
    {
        return $this->state(fn (): array => ['status' => UserStatus::Invited, 'password' => null]);
    }

    public function suspended(): static
    {
        return $this->state(fn (): array => ['status' => UserStatus::Suspended]);
    }
}
