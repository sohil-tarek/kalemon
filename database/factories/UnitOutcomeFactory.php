<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Models\Axis;
use App\Models\Unit;
use App\Models\UnitOutcome;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UnitOutcome>
 */
class UnitOutcomeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'unit_id' => Unit::factory(),
            'course_version_id' => fn (array $attributes): int => Unit::query()->findOrFail($attributes['unit_id'])->course_version_id,
            'axis_id' => fn (array $attributes): int => Axis::factory()->create([
                'course_id' => Unit::query()->findOrFail($attributes['unit_id'])->courseVersion->course_id,
            ])->id,
            'status' => ContentStatus::Draft,
            'code' => 'B-'.fake()->unique()->bothify('L#-##.?'),
            'text' => fake()->sentence(),
        ];
    }
}
