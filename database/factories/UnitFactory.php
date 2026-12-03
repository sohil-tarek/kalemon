<?php

namespace Database\Factories;

use App\Enums\ChangeState;
use App\Enums\ContentStatus;
use App\Models\Division;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Unit>
 */
class UnitFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'division_id' => Division::factory(),
            'course_version_id' => fn (array $attributes): int => Division::query()->findOrFail($attributes['division_id'])->course_version_id,
            'status' => ContentStatus::Draft,
            'change_state' => ChangeState::Added,
            'code' => 'U-'.fake()->unique()->numberBetween(1, 9999),
            'title' => fake()->words(3, true),
            'sort_order' => 0,
        ];
    }
}
