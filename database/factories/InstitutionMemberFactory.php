<?php

namespace Database\Factories;

use App\Enums\InstitutionRole;
use App\Enums\UserStatus;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InstitutionMember>
 */
class InstitutionMemberFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'institution_id' => Institution::factory(),
            'user_id' => User::factory()->school(),
            'role' => InstitutionRole::Teacher,
            'status' => UserStatus::Active,
        ];
    }

    public function admin(): static
    {
        return $this->state(fn (): array => ['role' => InstitutionRole::SchoolAdmin]);
    }
}
