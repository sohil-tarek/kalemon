<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Models\CourseVersion;
use App\Models\Division;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Division>
 */
class DivisionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'course_version_id' => CourseVersion::factory(),
            'status' => ContentStatus::Draft,
            'code' => 'L'.fake()->unique()->numberBetween(1, 999),
            'name' => fake()->words(2, true),
            'sort_order' => 0,
            'is_visible_to_students' => false,
        ];
    }
}
