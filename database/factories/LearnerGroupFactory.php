<?php

namespace Database\Factories;

use App\Enums\TeachingMode;
use App\Models\Course;
use App\Models\Institution;
use App\Models\LearnerGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LearnerGroup>
 */
class LearnerGroupFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'institution_id' => Institution::factory(),
            'course_id' => Course::factory(),
            'name' => 'الصف '.fake()->numberBetween(1, 6).' ('.fake()->randomElement(['أ', 'ب', 'ج']).')',
            'teaching_mode' => TeachingMode::Hybrid,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (LearnerGroup $group): void {
            if ($group->grade_level !== null) {
                $group->syncGrades([(int) $group->grade_level]);
            }
        });
    }
}
