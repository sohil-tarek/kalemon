<?php

namespace Database\Factories;

use App\Enums\InstitutionStatus;
use App\Models\Country;
use App\Models\Institution;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Institution>
 */
class InstitutionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'country_code' => fn (): string => Country::query()->firstOrCreate(
                ['code' => 'AE'],
                ['name_ar' => 'الإمارات', 'name_en' => 'United Arab Emirates'],
            )->code,
            'timezone' => 'Asia/Dubai',
            'status' => InstitutionStatus::Active,
            'student_seats' => 320,
            'teacher_seats' => 20,
            'contract_start' => now()->startOfYear()->toDateString(),
            'contract_end' => now()->endOfYear()->toDateString(),
        ];
    }

    public function trial(int $days = 30): static
    {
        return $this->state(fn (): array => [
            'status' => InstitutionStatus::Trial,
            'trial_ends_at' => now()->addDays($days)->toDateString(),
        ]);
    }

    public function suspended(): static
    {
        return $this->state(fn (): array => ['status' => InstitutionStatus::Suspended]);
    }
}
