<?php

namespace Database\Factories;

use App\Models\Learner;
use App\Models\LearnerCanDoRating;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<LearnerCanDoRating>
 */
class LearnerCanDoRatingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'learner_id' => Learner::factory(),
            'lesson_outcome_uid' => (string) Str::ulid(),
            'rating' => 'easy',
        ];
    }
}
