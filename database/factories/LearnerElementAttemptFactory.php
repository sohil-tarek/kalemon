<?php

namespace Database\Factories;

use App\Models\Course;
use App\Models\Learner;
use App\Models\LearnerElementAttempt;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<LearnerElementAttempt>
 */
class LearnerElementAttemptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'learner_id' => Learner::factory(),
            'course_id' => Course::factory(),
            'lesson_uid' => (string) Str::ulid(),
            'element_uid' => (string) Str::ulid(),
            'kind' => 'quiz',
            'payload' => [],
            'score' => null,
            'passed' => null,
        ];
    }
}
