<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\VersionStatus;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Unit;
use App\Models\User;
use App\Models\VocabularyItem;
use Database\Seeders\ContentTypeSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DemoCourseSeeder;
use Database\Seeders\PlatformTeamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CourseVersionTest extends TestCase
{
    use RefreshDatabase;

    private Course $levels;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class, DemoCourseSeeder::class]);
        $this->levels = Course::query()->where('code', 'MST')->firstOrFail();
        $this->owner = User::query()->where('email', config('kalemon.owner.email'))->firstOrFail();
        Sanctum::actingAs($this->owner, ['platform']);
    }

    #[Test]
    public function starting_a_draft_copies_the_whole_tree_with_the_same_uids(): void
    {
        $published = $this->levels->publishedVersion;

        $response = $this->postJson("/api/v1/platform/courses/{$this->levels->id}/versions", ['change_summary' => 'تعديل 3 وحدات'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.version_number', '1.1')
            ->assertJsonPath('data.attributes.status', 'draft')
            ->assertJsonPath('data.meta.can.publish', true);

        $draft = CourseVersion::query()->findOrFail($response->json('data.id'));

        foreach ([Division::class, Unit::class, Lesson::class, LessonElement::class, VocabularyItem::class] as $model) {
            $this->assertEquals(
                $model::query()->inVersion($published)->pluck('uid')->sort()->values(),
                $model::query()->inVersion($draft)->pluck('uid')->sort()->values(),
                class_basename($model).' uids differ',
            );
        }

        $draftLesson = Lesson::query()->inVersion($draft)->where('code', 'L1-01-01')->firstOrFail();
        $this->assertSame($draft->id, $draftLesson->unit->course_version_id);
        $this->assertSame($draft->id, $draftLesson->elements()->firstOrFail()->lessonOutcome->course_version_id);

        $draftVocabularyIds = VocabularyItem::query()->inVersion($draft)->pluck('id');
        $this->assertSame(3, DB::table('element_vocabulary')->whereIn('vocabulary_item_id', $draftVocabularyIds)->count());

        $this->postJson("/api/v1/platform/courses/{$this->levels->id}/versions")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'DRAFT_ALREADY_EXISTS');
    }

    #[Test]
    public function the_draft_keyword_compare_and_publish_work_together(): void
    {
        $this->postJson("/api/v1/platform/courses/{$this->levels->id}/versions")->assertCreated();
        $draft = $this->levels->fresh()->draftVersion;

        Lesson::query()->inVersion($draft)->where('code', 'L1-01-01')->update(['title' => 'صَوْتُ «م» (مُحدّث)']);

        $this->getJson("/api/v1/platform/courses/{$this->levels->id}/versions/draft?include=divisions")
            ->assertOk()
            ->assertJsonPath('data.id', (string) $draft->id)
            ->assertJsonCount(6, 'data.relationships.divisions.data');

        $changes = $this->getJson("/api/v1/platform/courses/{$this->levels->id}/versions/compare?from=published&to=draft")
            ->assertOk()
            ->assertJsonPath('meta.from', '1.0')
            ->assertJsonPath('meta.to', '1.1')
            ->json('meta.changes');
        $this->assertSame(['title'], $changes['lessons']['modified'][0]['fields']);
        $this->assertSame([], $changes['units']['added']);

        $this->getJson("/api/v1/platform/courses/{$this->levels->id}/versions/draft/publish-checks")
            ->assertOk()
            ->assertJsonPath('meta.blocking', [])
            ->assertJsonFragment(['code' => 'OUTCOME_GAP', 'label' => 'B-L1-01.W']);

        $this->postJson("/api/v1/platform/courses/{$this->levels->id}/versions/draft/publish")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'published');

        $course = $this->levels->fresh();
        $this->assertSame($draft->id, $course->published_version_id);
        $this->assertNull($course->draft_version_id);
        $this->assertSame(VersionStatus::Archived, $this->levels->versions()->where('version_number', '1.0')->firstOrFail()->status);
        $this->assertTrue(AuditLog::query()->where('action', 'version.published')->exists());
    }

    #[Test]
    public function blocking_checks_stop_publishing(): void
    {
        $this->postJson("/api/v1/platform/courses/{$this->levels->id}/versions")->assertCreated();
        $draft = $this->levels->fresh()->draftVersion;
        LessonElement::query()->inVersion($draft)->firstOrFail()->update(['lesson_outcome_id' => null]);
        VocabularyItem::query()->inVersion($draft)->firstOrFail()->update(['has_human_audio' => false]);

        $this->postJson("/api/v1/platform/courses/{$this->levels->id}/versions/draft/publish")
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'PUBLISH_CHECKS_FAILED')
            ->assertJsonFragment(['code' => 'ELEMENT_WITHOUT_OUTCOME'])
            ->assertJsonFragment(['code' => 'VOCABULARY_WITHOUT_HUMAN_AUDIO']);

        $this->assertSame($draft->id, $this->levels->fresh()->draft_version_id);
    }

    #[Test]
    public function the_first_publish_of_a_new_course_becomes_1_0_and_makes_it_available(): void
    {
        $this->postJson('/api/v1/platform/courses', [
            'name' => 'نور', 'code' => 'NR2', 'category' => 'adults', 'content_language' => 'arabic',
            'division_type' => 'stages', 'division_count' => 2,
        ])->assertCreated();
        $course = Course::query()->where('code', 'NR2')->firstOrFail();

        $this->postJson("/api/v1/platform/courses/{$course->id}/versions/draft/publish")
            ->assertOk()
            ->assertJsonPath('data.attributes.version_number', '1.0');

        $this->assertSame('available', $course->fresh()->status->value);

        $this->patchJson("/api/v1/platform/courses/{$course->id}", ['code' => 'NEW'])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'COURSE_CODE_LOCKED');
    }

    #[Test]
    public function editors_build_drafts_but_only_the_owner_publishes_and_sets_visibility(): void
    {
        Sanctum::actingAs(User::query()->where('email', 'mona@kalemon.app')->firstOrFail(), ['platform']);

        $this->postJson("/api/v1/platform/courses/{$this->levels->id}/versions")
            ->assertCreated()
            ->assertJsonPath('data.meta.can.publish', false);
        $this->postJson("/api/v1/platform/courses/{$this->levels->id}/versions/draft/publish")->assertForbidden();
        $this->patchJson("/api/v1/platform/courses/{$this->levels->id}/visibility", ['visible_to_all_schools' => false])->assertForbidden();
    }

    #[Test]
    public function visibility_applies_to_the_published_version_and_the_draft(): void
    {
        $this->postJson("/api/v1/platform/courses/{$this->levels->id}/versions")->assertCreated();
        $level6 = Division::query()->inVersion($this->levels->published_version_id)->where('code', 'L6')->firstOrFail();

        $this->patchJson("/api/v1/platform/courses/{$this->levels->id}/visibility", [
            'visible_to_all_schools' => false,
            'divisions' => [['uid' => $level6->uid, 'is_visible_to_students' => true]],
        ])->assertOk()->assertJsonPath('data.attributes.visible_to_all_schools', false);

        $this->assertSame(2, Division::query()->where('uid', $level6->uid)->where('is_visible_to_students', true)->count());
    }

    #[Test]
    public function a_draft_can_be_discarded_unless_it_is_the_only_version(): void
    {
        $this->postJson("/api/v1/platform/courses/{$this->levels->id}/versions")->assertCreated();
        $draftId = $this->levels->fresh()->draft_version_id;

        $this->deleteJson("/api/v1/platform/courses/{$this->levels->id}/versions/draft")->assertNoContent();

        $this->assertNull($this->levels->fresh()->draft_version_id);
        $this->assertSame(0, Lesson::query()->where('course_version_id', $draftId)->count());
        $this->assertNull(CourseVersion::query()->find($draftId));

        $noor = Course::query()->where('code', 'NUR')->firstOrFail();
        $this->deleteJson("/api/v1/platform/courses/{$noor->id}/versions/draft")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'CANNOT_DISCARD_ONLY_VERSION');

        $this->deleteJson("/api/v1/platform/courses/{$this->levels->id}/versions/published")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'VERSION_NOT_EDITABLE');
    }
}
