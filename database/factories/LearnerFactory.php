<?php

namespace Database\Factories;

use App\Enums\LearnerStatus;
use App\Models\Institution;
use App\Models\Learner;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Learner>
 */
class LearnerFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => null,
            'institution_id' => null,
            'guardian_id' => User::factory()->guardian(),
            'name' => fake()->name(),
            'birth_year' => (int) now()->subYears(fake()->numberBetween(6, 12))->format('Y'),
            'is_adult' => false,
            'status' => LearnerStatus::Active,
        ];
    }

    /**
     * An adult independent learner with their own login and no guardian.
     */
    public function adult(): static
    {
        return $this->state(fn (): array => [
            'user_id' => User::factory()->learner(),
            'guardian_id' => null,
            'birth_year' => null,
            'is_adult' => true,
        ]);
    }

    /**
     * A school student (no guardian; the school manages the account).
     */
    public function student(Institution|int|null $institution = null): static
    {
        return $this->state(fn (): array => [
            'institution_id' => $institution ?? Institution::factory(),
            'guardian_id' => null,
        ]);
    }
}
