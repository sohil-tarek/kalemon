<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Models\Course;
use App\Models\User;
use Database\Seeders\ContentTypeSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DemoCourseSeeder;
use Database\Seeders\PlatformTeamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PlatformListPageSizeTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class, DemoCourseSeeder::class]);
        $this->course = Course::query()->where('code', 'MST')->firstOrFail();
        Sanctum::actingAs(User::query()->where('email', config('kalemon.owner.email'))->firstOrFail(), ['platform']);
    }

    #[Test]
    public function platform_lists_return_twenty_rows_per_page_by_default(): void
    {
        $courseId = $this->course->id;

        $urls = [
            "/api/v1/platform/courses/{$courseId}/versions/published/divisions",
            "/api/v1/platform/courses/{$courseId}/questions",
            "/api/v1/platform/courses/{$courseId}/exams",
            '/api/v1/platform/audit-logs',
            '/api/v1/platform/learners',
            '/api/v1/platform/institutions',
            '/api/v1/platform/team',
        ];

        foreach ($urls as $url) {
            $this->getJson($url)->assertOk()->assertJsonPath('meta.per_page', 20);
        }
    }

    #[Test]
    public function the_client_can_still_choose_another_page_size(): void
    {
        $this->getJson('/api/v1/platform/team?page[size]=5')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 5);
    }

    #[Test]
    public function other_content_lists_keep_the_default_page_size(): void
    {
        $this->getJson("/api/v1/platform/courses/{$this->course->id}/versions/published/units")
            ->assertOk()
            ->assertJsonPath('meta.per_page', 25);
    }
}
