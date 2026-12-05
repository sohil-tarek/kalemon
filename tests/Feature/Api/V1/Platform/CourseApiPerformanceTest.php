<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Models\Course;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Guards the course API against per-row queries: the number of queries must not grow with the
 * number of courses, versions or axes on the page.
 */
class CourseApiPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Sanctum::actingAs(User::query()->where('email', config('kalemon.owner.email'))->firstOrFail(), ['platform']);
        $this->course = Course::query()->where('code', 'MST')->firstOrFail();
    }

    #[Test]
    public function versions_list_and_includes_work_when_a_course_has_a_draft_and_a_published_version(): void
    {
        $this->postJson("/api/v1/platform/courses/{$this->course->id}/versions")->assertCreated();

        $this->getJson("/api/v1/platform/courses/{$this->course->id}/versions")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.meta.can.discard', true)
            ->assertJsonPath('data.1.attributes.status', 'published');

        $this->getJson("/api/v1/platform/courses/{$this->course->id}?include=versions,axes")
            ->assertOk()
            ->assertJsonCount(2, 'data.relationships.versions.data');

        $this->getJson('/api/v1/platform/courses?include=versions,publishedVersion,draftVersion,axes,brand')->assertOk();
    }

    #[Test]
    public function the_course_list_runs_the_same_queries_for_few_or_many_courses(): void
    {
        $url = '/api/v1/platform/courses?include=versions,publishedVersion,draftVersion,axes,brand&page[size]=50';
        $this->postJson('/api/v1/platform/courses', ['name' => 'كورس 0', 'code' => 'Q0', 'category' => 'all_ages', 'content_language' => 'ar', 'division_type' => 'levels', 'division_count' => 2])->assertCreated();
        $few = $this->queriesFor($url);

        for ($i = 1; $i <= 8; $i++) {
            $this->postJson('/api/v1/platform/courses', ['name' => "كورس {$i}", 'code' => "Q{$i}", 'category' => 'all_ages', 'content_language' => 'ar', 'division_type' => 'levels', 'division_count' => 2])->assertCreated();
        }

        $this->assertSame($few, $this->queriesFor($url));
        $this->assertLessThanOrEqual(3, $this->queriesFor('/api/v1/platform/courses'));
    }

    #[Test]
    public function version_endpoints_use_a_fixed_number_of_queries(): void
    {
        $this->postJson("/api/v1/platform/courses/{$this->course->id}/versions")->assertCreated();
        $base = "/api/v1/platform/courses/{$this->course->id}";

        $this->assertLessThanOrEqual(2, $this->queriesFor("{$base}/versions"));
        $this->assertLessThanOrEqual(3, $this->queriesFor("{$base}/versions/draft"));
        $this->assertLessThanOrEqual(4, $this->queriesFor("{$base}/versions/draft?include=divisions"));
        $this->assertLessThanOrEqual(10, $this->queriesFor("{$base}/versions/compare?from=published&to=draft"));
    }

    private function queriesFor(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
