<?php

namespace Database\Factories;

use App\Enums\ActiveStatus;
use App\Models\Axis;
use App\Models\Course;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Axis>
 */
class AxisFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'course_id' => Course::factory(),
            'code' => fake()->unique()->randomElement(['L', 'P', 'R', 'W', 'I', 'T', 'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H']),
            'name' => fake()->word(),
            'color' => fake()->hexColor(),
            'sort_order' => 0,
            'status' => ActiveStatus::Active,
        ];
    }
}
