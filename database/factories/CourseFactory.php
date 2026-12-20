<?php

namespace Database\Factories;

use App\Enums\CourseCategory;
use App\Enums\CourseStatus;
use App\Enums\DivisionType;
use App\Models\Brand;
use App\Models\Course;
use App\Models\CourseVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Course>
 */
class CourseFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'brand_id' => Brand::factory(),
            'name' => fake()->unique()->words(2, true),
            'code' => strtoupper(fake()->unique()->lexify('???')),
            'description' => fake()->sentence(),
            'category' => CourseCategory::AllAges,
            'content_language' => 'arabic_with_learner_language_support',
            'division_type' => DivisionType::Levels,
            'status' => CourseStatus::UnderConstruction,
            'visible_to_all_schools' => false,
            'is_pinned' => false,
        ];
    }

    /**
     * Published and online, as publishing a version leaves it: a published 1.0 and status available.
     */
    public function published(): static
    {
        return $this->state(fn (): array => ['status' => CourseStatus::Available])
            ->afterCreating(function (Course $course): void {
                $course->update(['published_version_id' => CourseVersion::factory()->published()->for($course)->create()->id]);
            });
    }
}
