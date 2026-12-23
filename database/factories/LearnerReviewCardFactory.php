<?php

namespace Database\Factories;

use App\Models\Learner;
use App\Models\LearnerReviewCard;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LearnerReviewCard>
 */
class LearnerReviewCardFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'learner_id' => Learner::factory(),
            'vocabulary_item_id' => 1,
            'interval_days' => 1,
            'known_count' => 0,
            'due_at' => now(),
        ];
    }
}
