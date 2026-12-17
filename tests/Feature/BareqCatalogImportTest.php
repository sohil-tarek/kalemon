<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Unit;
use Database\Seeders\ContentTypeSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\PlatformTeamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BareqCatalogImportTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_catalog_loads_levels_units_and_lessons_without_elements(): void
    {
        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class]);

        $this->artisan('kalemon:import-bareq-catalog')
            ->assertSuccessful()
            ->expectsOutputToContain('منهج بارق')
            ->expectsOutputToContain('115 lessons, 0 elements');

        $course = Course::query()->where('code', 'BQ')->firstOrFail();
        $published = $course->published_version_id;

        $this->assertSame(4, Division::query()->where('course_version_id', $published)->count());
        $this->assertSame(23, Unit::query()->where('course_version_id', $published)->count());
        $this->assertSame(115, Lesson::query()->where('course_version_id', $published)->count());
        $this->assertSame(0, LessonElement::query()->where('course_version_id', $published)->count());
        $this->assertSame(115, Lesson::query()->where('course_version_id', $course->draft_version_id)->count());
        $this->assertTrue(
            Lesson::query()->where('course_version_id', $published)->where('code', 'L1-01-01')->where('title', 'الدرس الأول: من أنتَ؟')->exists()
        );

        $this->artisan('kalemon:import-bareq-catalog')->assertSuccessful();

        $this->assertSame(1, Course::query()->where('code', 'BQ')->count());
        $this->assertSame(115, Lesson::query()->where('course_version_id', $published)->count());
    }

    #[Test]
    public function the_catalog_loads_when_the_configured_owner_email_is_not_a_user(): void
    {
        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class]);
        config(['kalemon.owner.email' => 'missing-owner@example.com']);

        $this->artisan('kalemon:import-bareq-catalog')
            ->assertSuccessful()
            ->expectsOutputToContain('115 lessons, 0 elements');

        $this->assertNotNull(Course::query()->where('code', 'BQ')->first());
    }
}
