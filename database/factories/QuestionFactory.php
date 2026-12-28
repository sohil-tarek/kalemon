<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Enums\QuestionType;
use App\Models\LessonOutcome;
use App\Models\Question;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Question>
 */
class QuestionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lesson_outcome_uid' => fn (): string => LessonOutcome::factory()->create()->uid,
            'unit_outcome_uid' => fn (array $attributes): string => LessonOutcome::query()->where('uid', $attributes['lesson_outcome_uid'])->firstOrFail()->unitOutcome->uid,
            'axis_id' => fn (array $attributes): int => LessonOutcome::query()->where('uid', $attributes['lesson_outcome_uid'])->firstOrFail()->unitOutcome->axis_id,
            'course_id' => fn (array $attributes): int => LessonOutcome::query()->where('uid', $attributes['lesson_outcome_uid'])->firstOrFail()->courseVersion->course_id,
            'type' => QuestionType::MultipleChoice,
            'mark' => 1,
            'prompt' => fake()->sentence().'؟',
            'status' => ContentStatus::Draft,
        ];
    }

    public function published(): static
    {
        return $this->state(fn (): array => ['status' => ContentStatus::Published]);
    }
}
