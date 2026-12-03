<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\UnitOutcome;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LessonOutcome>
 */
class LessonOutcomeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lesson_id' => Lesson::factory(),
            'course_version_id' => fn (array $attributes): int => Lesson::query()->findOrFail($attributes['lesson_id'])->course_version_id,
            'unit_outcome_id' => fn (array $attributes): int => UnitOutcome::factory()->create([
                'unit_id' => Lesson::query()->findOrFail($attributes['lesson_id'])->unit_id,
            ])->id,
            'status' => ContentStatus::Draft,
            'number' => fake()->unique()->numberBetween(1, 999),
            'text' => fake()->sentence(),
        ];
    }
}
