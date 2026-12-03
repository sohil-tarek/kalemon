<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Enums\ElementPhase;
use App\Models\ContentType;
use App\Models\Lesson;
use App\Models\LessonElement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LessonElement>
 */
class LessonElementFactory extends Factory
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
            'content_type_id' => ContentType::factory(),
            'lesson_outcome_id' => null,
            'status' => ContentStatus::Draft,
            'title' => fake()->words(3, true),
            'phase' => ElementPhase::Presentation,
            'sort_order' => 0,
            'data' => [],
        ];
    }
}
