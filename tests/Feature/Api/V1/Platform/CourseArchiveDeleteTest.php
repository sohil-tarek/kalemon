<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Models\AuditLog;
use App\Models\Axis;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Exam;
use App\Models\Institution;
use App\Models\Question;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CourseArchiveDeleteTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        $this->course = Course::query()->where('code', 'MST')->firstOrFail();
        $this->actingAsEmail(config('kalemon.owner.email'));
    }

    #[Test]
    public function an_archived_course_stays_readable_but_nothing_in_it_can_change_until_restored(): void
    {
        $base = "/api/v1/platform/courses/{$this->course->id}";
        $unit = Unit::query()->where('course_version_id', $this->course->published_version_id)->value('uid');

        $this->postJson("{$base}/archive")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'archived')
            ->assertJsonPath('data.meta.can.update', false)
            ->assertJsonPath('data.meta.can.restore', true)
            ->assertJsonPath('data.meta.can.archive', false);
        $this->assertTrue(AuditLog::query()->where('action', 'course.archived')->exists());

        $this->getJson($base)->assertOk();
        $this->getJson("{$base}/versions/published/units/{$unit}?include=lessons")->assertOk();

        foreach ([
            ['patchJson', $base, ['name' => 'جديد']],
            ['postJson', "{$base}/versions", []],
            ['postJson', "{$base}/axes", ['code' => 'Z', 'name' => 'محور']],
            ['patchJson', "{$base}/versions/published/units/{$unit}", ['title' => 'x']],
            ['postJson', "{$base}/questions", []],
            ['postJson', "{$base}/archive", []],
        ] as [$method, $url, $body]) {
            $this->{$method}($url, $body)->assertStatus(409)->assertJsonPath('errors.0.code', 'COURSE_ARCHIVED');
        }

        $school = Institution::query()->firstOrFail();
        $this->postJson("/api/v1/platform/institutions/{$school->id}/courses/{$this->course->id}/enable")
            ->assertStatus(409)->assertJsonPath('errors.0.code', 'COURSE_ARCHIVED');

        $this->getJson('/api/v1/platform/courses?filter[status]=archived')->assertJsonCount(1, 'data');

        $this->postJson("{$base}/restore")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'available')
            ->assertJsonPath('data.meta.can.update', true);
        $this->postJson("{$base}/restore")->assertStatus(409)->assertJsonPath('errors.0.code', 'COURSE_NOT_ARCHIVED');
        $this->patchJson($base, ['name' => 'المستويات'])->assertOk();
    }

    #[Test]
    public function a_published_or_used_course_cannot_be_deleted(): void
    {
        $this->deleteJson("/api/v1/platform/courses/{$this->course->id}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'COURSE_IN_USE')
            ->assertJsonPath('meta.reasons.0', 'published');

        $this->assertModelExists($this->course);
    }

    #[Test]
    public function a_never_published_course_is_deleted_with_everything_in_it(): void
    {
        $id = $this->postJson('/api/v1/platform/courses', [
            'name' => 'كورس للحذف', 'code' => 'DEL', 'category' => 'all_ages', 'content_language' => 'ar', 'division_type' => 'levels', 'division_count' => 2,
        ])->assertCreated()->json('data.id');
        $course = Course::query()->findOrFail($id);
        $draft = CourseVersion::query()->findOrFail($course->draft_version_id);

        // Build a little content, a question and an exam in the draft.
        $division = Division::query()->inVersion($draft)->firstOrFail();
        $unitUid = $this->postJson("/api/v1/platform/courses/{$id}/versions/draft/units", ['division_uid' => $division->uid, 'code' => 'D-01', 'title' => 'وحدة'])
            ->assertCreated()->json('data.id');
        $axis = $course->axes()->firstOrFail();
        $this->postJson("/api/v1/platform/courses/{$id}/versions/draft/unit-outcomes", ['unit_uid' => $unitUid, 'axis_id' => $axis->id, 'text' => 'ناتج'])->assertCreated();
        $lessonUid = $this->postJson("/api/v1/platform/courses/{$id}/versions/draft/lessons", ['unit_uid' => $unitUid, 'code' => 'D-01-01', 'title' => 'درس'])
            ->assertCreated()->json('data.id');
        $outcomeUid = $this->postJson("/api/v1/platform/courses/{$id}/versions/draft/lesson-outcomes", [
            'lesson_uid' => $lessonUid, 'unit_outcome_uid' => UnitOutcome::query()->inVersion($draft)->value('uid'), 'number' => 1, 'text' => 'ناتج درس',
        ])->assertCreated()->json('data.id');
        $questionId = $this->postJson("/api/v1/platform/courses/{$id}/questions", ['lesson_outcome_uid' => $outcomeUid, 'type' => 'voice_recording', 'prompt' => 'سؤال'])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/v1/platform/courses/{$id}/exams", ['title' => 'اختبار', 'scope' => 'lesson', 'lesson_uid' => $lessonUid, 'selection_method' => 'manual', 'question_ids' => [(int) $questionId]])
            ->assertCreated();

        $this->actingAsEmail('mona@kalemon.app');
        $this->deleteJson("/api/v1/platform/courses/{$id}")->assertForbidden();

        $this->actingAsEmail(config('kalemon.owner.email'));
        $this->postJson("/api/v1/platform/courses/{$id}/archive")->assertOk();
        $this->deleteJson("/api/v1/platform/courses/{$id}")->assertNoContent();

        $this->assertModelMissing($course);
        $this->assertSame(0, CourseVersion::query()->where('course_id', $id)->count());
        $this->assertSame(0, Division::query()->where('course_version_id', $draft->id)->count());
        $this->assertSame(0, Axis::query()->where('course_id', $id)->count());
        $this->assertSame(0, Question::query()->where('course_id', $id)->count());
        $this->assertSame(0, Exam::query()->where('course_id', $id)->count());
        $this->assertTrue(AuditLog::query()->where('action', 'course.deleted')->exists());
        $this->assertModelExists($this->course);
    }

    #[Test]
    public function only_the_owner_archives(): void
    {
        $this->actingAsEmail('mona@kalemon.app');

        $this->postJson("/api/v1/platform/courses/{$this->course->id}/archive")->assertForbidden();
        $this->getJson("/api/v1/platform/courses/{$this->course->id}")
            ->assertJsonPath('data.meta.can.archive', false)
            ->assertJsonPath('data.meta.can.delete', false);
    }

    private function actingAsEmail(string $email): void
    {
        Sanctum::actingAs(User::query()->where('email', $email)->firstOrFail(), ['platform']);
    }
}
