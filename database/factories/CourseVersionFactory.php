<?php

namespace Database\Factories;

use App\Enums\VersionSource;
use App\Enums\VersionStatus;
use App\Models\Course;
use App\Models\CourseVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CourseVersion>
 */
class CourseVersionFactory extends Factory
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
            'version_number' => '0.1',
            'status' => VersionStatus::Draft,
            'source' => VersionSource::Manual,
        ];
    }

    public function published(string $versionNumber = '1.0'): static
    {
        return $this->state(fn (): array => [
            'version_number' => $versionNumber,
            'status' => VersionStatus::Published,
            'published_at' => now(),
        ]);
    }
}
