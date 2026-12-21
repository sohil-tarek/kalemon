<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\PlatformRole;
use App\Models\AuditLog;
use App\Models\Axis;
use App\Models\ContentType;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Models\Learner;
use App\Models\UnitOutcome;
use App\Models\User;
use Database\Seeders\ContentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CourseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ContentTypeSeeder::class);
        Sanctum::actingAs(User::factory()->platform(PlatformRole::CentralContentEditor)->create(), ['platform']);
    }

    #[Test]
    public function the_wizard_creates_a_hidden_draft_course_with_divisions_axes_and_content_types(): void
    {
        $types = ContentType::query()->where('is_core', true)->pluck('id')->all();

        $response = $this->postJson('/api/v1/platform/courses', [
            'name' => 'المستويات',
            'code' => 'mst',
            'category' => 'all_ages',
            'content_language' => 'arabic_with_learner_language_support',
            'division_type' => 'levels',
            'division_count' => 6,
            'content_type_ids' => $types,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.attributes.code', 'MST')
            ->assertJsonPath('data.attributes.status', 'under_construction')
            ->assertJsonPath('data.attributes.visible_to_all_schools', false)
            ->assertJsonPath('data.attributes.is_published', false)
            ->assertJsonPath('data.attributes.content_type_ids', $types);

        $course = Course::query()->firstOrFail();
        $this->assertSame('0.1', $course->draftVersion->version_number);
        $this->assertSame(['L1', 'L2', 'L3', 'L4', 'L5', 'L6'], Division::query()->inVersion($course->draft_version_id)->orderBy('sort_order')->pluck('code')->all());
        $this->assertSame(['L', 'P', 'R', 'W', 'I', 'T'], $course->axes()->pluck('code')->all());
        $this->assertTrue(AuditLog::query()->where('action', 'course.created')->exists());
    }

    #[Test]
    public function grades_with_14_divisions_start_with_kindergarten(): void
    {
        $this->postJson('/api/v1/platform/courses', [
            'name' => 'K-12', 'code' => 'K12', 'category' => 'children_only', 'content_language' => 'arabic',
            'division_type' => 'grades', 'division_count' => 14,
            'axes' => [['code' => 'l', 'name' => 'الاستماع'], ['code' => 'R', 'name' => 'القراءة', 'color' => '#059669']],
        ])->assertCreated();

        $course = Course::query()->firstOrFail();
        $codes = Division::query()->inVersion($course->draft_version_id)->orderBy('sort_order')->pluck('code')->all();
        $this->assertSame(['KG1', 'KG2', 'G1'], array_slice($codes, 0, 3));
        $this->assertSame('G12', end($codes));
        $this->assertSame(['L', 'R'], $course->axes()->pluck('code')->all());
    }

    #[Test]
    public function wizard_steps_validate_on_their_own(): void
    {
        Course::factory()->create(['code' => 'MST']);

        $this->postJson('/api/v1/platform/courses/validate?step=1', ['name' => 'x', 'code' => 'mst', 'category' => 'all_ages', 'content_language' => 'ar'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/code');

        $this->postJson('/api/v1/platform/courses/validate?step=2', ['division_type' => 'levels'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/division_count');

        $this->postJson('/api/v1/platform/courses/validate?step=3', ['axes' => [['code' => 'L', 'name' => 'a'], ['code' => 'l', 'name' => 'b']]])
            ->assertStatus(422);

        $this->postJson('/api/v1/platform/courses/validate?step=2', ['division_type' => 'stages', 'division_count' => 4])->assertNoContent();
    }

    #[Test]
    public function every_platform_role_can_read_courses_but_only_builders_can_create(): void
    {
        Course::factory()->count(2)->create();
        Sanctum::actingAs(User::factory()->platform(PlatformRole::PlatformAnalytics)->create(), ['platform']);

        $this->getJson('/api/v1/platform/courses')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.meta.can.update', false);

        $this->postJson('/api/v1/platform/courses', ['name' => 'x'])->assertForbidden();
    }

    #[Test]
    public function the_course_list_can_keep_only_the_courses_a_school_has_switched_on(): void
    {
        $school = Institution::factory()->create();
        $on = Course::factory()->create(['name' => 'بارق', 'code' => 'BRQ']);
        $off = Course::factory()->create(['name' => 'نور', 'code' => 'NUR']);
        Course::factory()->create(['name' => 'حكايات', 'code' => 'HKY']);
        $school->courses()->attach($on->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $school->courses()->attach($off->id, ['is_enabled' => false, 'disabled_at' => now()]);

        $this->getJson('/api/v1/platform/courses')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->getJson('/api/v1/platform/courses?institution_id='.$school->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.code', 'BRQ');

        $this->getJson('/api/v1/platform/courses?school_id='.$school->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $on->id);

        $this->getJson('/api/v1/platform/courses?institution_id=999999')
            ->assertUnprocessable();
    }

    #[Test]
    public function the_course_list_filters_and_searches(): void
    {
        Course::factory()->create(['name' => 'المستويات', 'code' => 'MST', 'category' => 'all_ages']);
        Course::factory()->create(['name' => 'نور', 'code' => 'NUR', 'category' => 'adults']);

        $this->getJson('/api/v1/platform/courses?filter[category]=adults')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.code', 'NUR');

        $this->getJson('/api/v1/platform/courses?filter[search]=mst&include=axes,draftVersion')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.name', 'المستويات');
    }

    #[Test]
    public function the_course_list_switches_between_published_and_unpublished_courses(): void
    {
        Course::factory()->published()->create(['name' => 'منشور']);
        Course::factory()->create(['name' => 'غير منشور']);

        $this->getJson('/api/v1/platform/courses?filter[is_published]=true')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.name', 'منشور')
            ->assertJsonPath('data.0.attributes.is_published', true);

        $this->getJson('/api/v1/platform/courses?filter[is_published]=false')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.name', 'غير منشور')
            ->assertJsonPath('data.0.attributes.is_published', false);

        $this->getJson('/api/v1/platform/courses')->assertJsonCount(2, 'data');
    }

    #[Test]
    public function a_pinned_course_is_listed_first_and_can_be_unpinned(): void
    {
        Course::factory()->create(['name' => 'أ كورس']);
        $bareq = Course::factory()->create(['name' => 'بارق تعلم مدمج']);
        Course::factory()->create(['name' => 'ت كورس']);

        $this->getJson('/api/v1/platform/courses')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.name', 'أ كورس');

        $this->patchJson("/api/v1/platform/courses/{$bareq->id}", ['is_pinned' => true])
            ->assertOk()
            ->assertJsonPath('data.attributes.is_pinned', true);

        $this->getJson('/api/v1/platform/courses')
            ->assertJsonPath('data.0.attributes.name', 'بارق تعلم مدمج')
            ->assertJsonPath('data.1.attributes.name', 'أ كورس');

        $this->assertSame(['بارق تعلم مدمج', 'أ كورس', 'ت كورس'], Course::query()->ordered()->pluck('name')->all());
        $this->assertTrue(AuditLog::query()->where('action', 'course.updated')->exists());

        $this->getJson('/api/v1/platform/courses?sort=-name')
            ->assertJsonPath('data.0.attributes.name', 'بارق تعلم مدمج')
            ->assertJsonPath('data.1.attributes.name', 'ت كورس');

        $this->patchJson("/api/v1/platform/courses/{$bareq->id}", ['is_pinned' => false])
            ->assertJsonPath('data.attributes.is_pinned', false);

        $this->getJson('/api/v1/platform/courses')
            ->assertJsonPath('data.0.attributes.name', 'أ كورس');
    }

    #[Test]
    public function a_schools_courses_and_a_learners_enrollments_list_the_pinned_course_first(): void
    {
        Sanctum::actingAs(User::factory()->owner()->create(), ['platform']);
        $first = Course::factory()->create(['name' => 'أ كورس']);
        $bareq = Course::factory()->create(['name' => 'بارق تعلم مدمج', 'is_pinned' => true]);

        $school = Institution::factory()->create();
        $school->courses()->attach([$first->id => ['is_enabled' => true], $bareq->id => ['is_enabled' => true]]);

        $this->getJson("/api/v1/platform/institutions/{$school->id}/courses")
            ->assertOk()
            ->assertJsonPath('data.0.attributes.name', 'بارق تعلم مدمج')
            ->assertJsonPath('data.1.attributes.name', 'أ كورس');

        $learner = Learner::factory()->create();
        Enrollment::factory()->for($learner)->create(['course_id' => $bareq->id]);
        Enrollment::factory()->for($learner)->create(['course_id' => $first->id]);

        $this->getJson("/api/v1/platform/learners/{$learner->id}/enrollments")
            ->assertOk()
            ->assertJsonPath('data.0.attributes.course_id', $bareq->id)
            ->assertJsonPath('data.1.attributes.course_id', $first->id);
    }

    #[Test]
    public function axes_can_be_added_renamed_archived_and_deleted_only_when_unused(): void
    {
        $course = Course::factory()->create();

        $axisId = $this->postJson("/api/v1/platform/courses/{$course->id}/axes", ['code' => 'l', 'name' => 'الاستماع', 'color' => '#2563EB'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'axes')
            ->assertJsonPath('data.attributes.code', 'L')
            ->json('data.id');

        $this->postJson("/api/v1/platform/courses/{$course->id}/axes", ['code' => 'L', 'name' => 'مكرر'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/code');

        $this->patchJson("/api/v1/platform/courses/{$course->id}/axes/{$axisId}", ['name' => 'السماع'])
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'السماع');

        $this->postJson("/api/v1/platform/courses/{$course->id}/axes/{$axisId}/archive")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'archived');

        $this->deleteJson("/api/v1/platform/courses/{$course->id}/axes/{$axisId}")->assertNoContent();

        $usedAxis = Axis::factory()->for($course)->create(['code' => 'P']);
        UnitOutcome::factory()->create(['axis_id' => $usedAxis->id]);
        $this->deleteJson("/api/v1/platform/courses/{$course->id}/axes/{$usedAxis->id}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'AXIS_IN_USE');

        $otherCourse = Course::factory()->create();
        $this->patchJson("/api/v1/platform/courses/{$otherCourse->id}/axes/{$usedAxis->id}", ['name' => 'x'])->assertNotFound();
    }
}
