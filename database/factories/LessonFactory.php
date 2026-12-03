<?php

namespace Database\Factories;

use App\Enums\ChangeState;
use App\Enums\ContentStatus;
use App\Enums\LessonFunction;
use App\Models\Lesson;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lesson>
 */
class LessonFactory extends Factory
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
            'status' => ContentStatus::Draft,
            'change_state' => ChangeState::Added,
            'code' => 'LS-'.fake()->unique()->numberBetween(1, 99999),
            'title' => fake()->words(3, true),
            'function' => LessonFunction::Core,
            'sort_order' => 0,
        ];
    }
}
