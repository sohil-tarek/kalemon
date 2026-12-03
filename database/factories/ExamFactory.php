<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Enums\ExamSelection;
use App\Models\Course;
use App\Models\Exam;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Exam>
 */
class ExamFactory extends Factory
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
            'title' => fake()->words(3, true),
            'scope' => ExamScope::Unit,
            'selection_method' => ExamSelection::AutoByOutcomes,
            'pass_threshold' => 70,
            'max_attempts' => 3,
            'time_limit_minutes' => null,
            'shuffle_questions' => true,
            'counts_toward_mastery' => true,
            'status' => ContentStatus::Draft,
        ];
    }
}
