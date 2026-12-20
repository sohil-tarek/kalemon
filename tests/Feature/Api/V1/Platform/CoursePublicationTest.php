<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\PlatformRole;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Institution;
use App\Models\Learner;
use App\Models\User;
use Database\Seeders\ContentTypeSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DemoCourseSeeder;
use Database\Seeders\PlatformTeamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CoursePublicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->owner()->create(), ['platform']);
    }

    #[Test]
    public function the_owner_unpublishes_and_publishes_a_course_again(): void
    {
        $course = $this->publishedCourse();

        $this->postJson("/api/v1/platform/courses/{$course->id}/unpublish")
            ->assertOk()
            ->assertJsonPath('data.attributes.is_published', false)
            ->assertJsonPath('data.attributes.status', 'under_construction')
            ->assertJsonPath('data.attributes.published_version_id', $course->published_version_id);

        $this->getJson('/api/v1/platform/courses?filter[is_published]=false')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/platform/courses?filter[is_published]=true')->assertJsonCount(0, 'data');

        $this->postJson("/api/v1/platform/courses/{$course->id}/unpublish")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'COURSE_NOT_LIVE');

        $this->postJson("/api/v1/platform/courses/{$course->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.attributes.is_published', true)
            ->assertJsonPath('data.attributes.status', 'available');

        $this->postJson("/api/v1/platform/courses/{$course->id}/publish")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'COURSE_ALREADY_PUBLISHED');

        $this->assertSame(
            ['course.unpublished', 'course.published'],
            AuditLog::query()->whereIn('action', ['course.unpublished', 'course.published'])->orderBy('id')->pluck('action')->all(),
        );
    }

    #[Test]
    public function a_course_that_was_never_published_publishes_its_draft_only_when_the_checks_pass(): void
    {
        $course = Course::factory()->create();

        $this->postJson("/api/v1/platform/courses/{$course->id}/publish")
            ->assertNotFound()
            ->assertJsonPath('errors.0.code', 'NO_DRAFT_VERSION');

        // An empty draft fails the blocking publish checks, so nothing is published.
        $course->update(['draft_version_id' => CourseVersion::factory()->for($course)->create()->id]);

        $this->postJson("/api/v1/platform/courses/{$course->id}/publish", ['change_summary' => 'أول نشر'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'PUBLISH_CHECKS_FAILED');

        $this->assertNull($course->refresh()->published_version_id);
    }

    #[Test]
    public function an_offline_course_cannot_be_switched_on_for_new_schools_or_learners(): void
    {
        $course = $this->publishedCourse();
        $this->postJson("/api/v1/platform/courses/{$course->id}/unpublish")->assertOk();

        $school = Institution::factory()->create();
        $this->postJson("/api/v1/platform/institutions/{$school->id}/courses/{$course->id}/enable")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'COURSE_OFFLINE');

        $learner = Learner::factory()->create();
        $this->postJson("/api/v1/platform/learners/{$learner->id}/enrollments", ['course_id' => $course->id])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'COURSE_OFFLINE');
    }

    #[Test]
    public function archiving_and_restoring_keeps_an_offline_course_offline(): void
    {
        $course = $this->publishedCourse();
        $this->postJson("/api/v1/platform/courses/{$course->id}/unpublish")->assertOk();

        $this->postJson("/api/v1/platform/courses/{$course->id}/archive")->assertOk();
        $this->postJson("/api/v1/platform/courses/{$course->id}/restore")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'under_construction')
            ->assertJsonPath('data.attributes.is_published', false);

        $online = $this->publishedCourse();
        $this->postJson("/api/v1/platform/courses/{$online->id}/archive")->assertOk();
        $this->postJson("/api/v1/platform/courses/{$online->id}/restore")
            ->assertJsonPath('data.attributes.status', 'available');
    }

    #[Test]
    public function publishing_a_new_version_keeps_an_offline_course_offline(): void
    {
        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class, DemoCourseSeeder::class]);
        $course = Course::query()->where('code', 'MST')->firstOrFail();

        $this->postJson("/api/v1/platform/courses/{$course->id}/unpublish")->assertOk();
        $this->postJson("/api/v1/platform/courses/{$course->id}/versions")->assertCreated();
        $this->postJson("/api/v1/platform/courses/{$course->id}/versions/draft/publish")->assertOk();

        $this->assertTrue($course->refresh()->isOffline());
        $this->assertSame('1.1', $course->publishedVersion->version_number);
    }

    #[Test]
    public function only_the_owner_publishes_or_unpublishes(): void
    {
        $course = $this->publishedCourse();
        Sanctum::actingAs(User::factory()->platform(PlatformRole::CentralContentEditor)->create(), ['platform']);

        $this->postJson("/api/v1/platform/courses/{$course->id}/unpublish")->assertForbidden();
        $this->postJson("/api/v1/platform/courses/{$course->id}/publish")->assertForbidden();
    }

    private function publishedCourse(): Course
    {
        return Course::factory()->published()->create();
    }
}
