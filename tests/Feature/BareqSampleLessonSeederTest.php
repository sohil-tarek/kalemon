<?php

namespace Tests\Feature;

use App\Models\Lesson;
use Database\Seeders\ContentTypeSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DemoCourseSeeder;
use Database\Seeders\PlatformTeamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BareqSampleLessonSeederTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function running_the_command_again_prints_the_lesson_to_open(): void
    {
        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class, DemoCourseSeeder::class]);

        $lesson = Lesson::query()->where('code', 'L1-01-01')->firstOrFail();

        $this->artisan('kalemon:seed-bareq-lesson')
            ->assertSuccessful()
            ->expectsOutputToContain($lesson->uid)
            ->expectsOutputToContain('L1-01-01')
            ->expectsOutputToContain('صَوْتُ «م»');
    }
}
