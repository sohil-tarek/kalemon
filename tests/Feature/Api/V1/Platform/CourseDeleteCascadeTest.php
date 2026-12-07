<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Models\ContentType;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\ExamAttempt;
use App\Models\Learner;
use App\Models\Question;
use App\Models\UnitOutcome;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * BACKEND_REQUESTS #8 and #9: a new course gets every active content type when none is sent,
 * and deleting a never-published course removes everything under it — published questions and
 * exams included — leaving no orphan rows. Learner attempts block the delete.
 */
class CourseDeleteCascadeTest extends TestCase
{
    use RefreshDatabase;

    private int $courseId;

    private string $lesson;

    private string $outcome;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Sanctum::actingAs(User::query()->where('email', config('kalemon.owner.email'))->firstOrFail(), ['platform']);

        $this->courseId = $this->postJson('/api/v1/platform/courses', [
            'name' => 'كورس كامل', 'code' => 'FULL', 'category' => 'all_ages', 'content_language' => 'ar', 'division_type' => 'levels', 'division_count' => 1,
        ])->assertCreated()->json('data.id');

        $base = "/api/v1/platform/courses/{$this->courseId}/versions/draft";
        $draft = CourseVersion::query()->findOrFail(Course::query()->findOrFail($this->courseId)->draft_version_id);
        $unit = $this->postJson("{$base}/units", ['division_uid' => Division::query()->inVersion($draft)->value('uid'), 'code' => 'F-01', 'title' => 'وحدة'])->json('data.id');
        $this->postJson("{$base}/unit-outcomes", ['unit_uid' => $unit, 'axis_id' => Course::query()->findOrFail($this->courseId)->axes()->value('id'), 'text' => 'ناتج'])->assertCreated();
        $this->lesson = $this->postJson("{$base}/lessons", ['unit_uid' => $unit, 'code' => 'F-01-01', 'title' => 'درس'])->json('data.id');
        $this->outcome = $this->postJson("{$base}/lesson-outcomes", ['lesson_uid' => $this->lesson, 'unit_outcome_uid' => UnitOutcome::query()->inVersion($draft)->value('uid'), 'text' => 'ناتج درس'])->json('data.id');
    }

    #[Test]
    public function a_course_created_without_content_types_gets_every_active_type(): void
    {
        $course = Course::query()->findOrFail($this->courseId);

        $this->assertEqualsCanonicalizing(
            ContentType::query()->where('status', 'active')->pluck('id')->all(),
            $course->contentTypes()->pluck('content_types.id')->all(),
        );

        $explicit = $this->postJson('/api/v1/platform/courses', [
            'name' => 'كورس مختار', 'code' => 'PICK', 'category' => 'all_ages', 'content_language' => 'ar', 'division_type' => 'levels', 'division_count' => 1,
            'content_type_ids' => [ContentType::query()->where('symbol', 'ف')->value('id')],
        ])->json('data.id');
        $this->assertSame(1, Course::query()->findOrFail($explicit)->contentTypes()->count());
    }

    #[Test]
    public function deleting_a_never_published_course_leaves_no_orphans_even_with_published_questions_and_exams(): void
    {
        $questionIds = [];
        foreach (range(1, 3) as $i) {
            $id = $this->postJson("/api/v1/platform/courses/{$this->courseId}/questions", [
                'lesson_outcome_uid' => $this->outcome, 'type' => 'true_false', 'prompt' => "سؤال {$i}",
                'options' => [['text' => 'صح', 'is_correct' => true], ['text' => 'خطأ']],
            ])->assertCreated()->json('data.id');
            $this->postJson("/api/v1/platform/courses/{$this->courseId}/questions/{$id}/publish")->assertOk();
            $questionIds[] = (int) $id;
        }

        $exam = $this->postJson("/api/v1/platform/courses/{$this->courseId}/exams", [
            'title' => 'اختبر نفسك', 'scope' => 'lesson', 'lesson_uid' => $this->lesson, 'selection_method' => 'manual', 'question_ids' => $questionIds,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/platform/courses/{$this->courseId}/exams/{$exam}/publish")->assertOk();

        $versionIds = CourseVersion::query()->where('course_id', $this->courseId)->pluck('id')->all();

        $this->postJson("/api/v1/platform/courses/{$this->courseId}/archive")->assertOk();
        $this->deleteJson("/api/v1/platform/courses/{$this->courseId}")->assertNoContent();

        foreach (['courses' => 'id', 'axes' => 'course_id', 'course_versions' => 'course_id', 'questions' => 'course_id', 'exams' => 'course_id',
            'content_type_course' => 'course_id', 'institution_course' => 'course_id'] as $table => $column) {
            $this->assertSame(0, DB::table($table)->where($column, $this->courseId)->count(), "{$table} still has rows of the deleted course.");
        }

        foreach (['divisions', 'units', 'unit_outcomes', 'lessons', 'lesson_outcomes', 'lesson_elements', 'vocabulary_items'] as $table) {
            $this->assertSame(0, DB::table($table)->whereIn('course_version_id', $versionIds)->count(), "{$table} still has rows of the deleted course.");
        }

        $this->assertSame(0, DB::table('question_options')->whereIn('question_id', $questionIds)->count());
        $this->assertSame(0, DB::table('exam_questions')->where('exam_id', $exam)->count());
        $this->assertSame(0, DB::table('exam_outcome_quotas')->where('exam_id', $exam)->count());
    }

    #[Test]
    public function learner_attempts_block_the_delete(): void
    {
        $question = $this->postJson("/api/v1/platform/courses/{$this->courseId}/questions", [
            'lesson_outcome_uid' => $this->outcome, 'type' => 'true_false', 'prompt' => 'سؤال',
            'options' => [['text' => 'صح', 'is_correct' => true], ['text' => 'خطأ']],
        ])->json('data.id');
        $exam = $this->postJson("/api/v1/platform/courses/{$this->courseId}/exams", [
            'title' => 'اختبار', 'scope' => 'lesson', 'lesson_uid' => $this->lesson, 'selection_method' => 'manual', 'question_ids' => [(int) $question],
        ])->json('data.id');

        ExamAttempt::query()->create([
            'exam_id' => $exam, 'learner_id' => Learner::query()->value('id'), 'attempt_no' => 1,
            'course_version_id' => Course::query()->findOrFail($this->courseId)->draft_version_id, 'started_at' => now(),
        ]);

        $this->deleteJson("/api/v1/platform/courses/{$this->courseId}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'COURSE_IN_USE')
            ->assertJsonPath('meta.reasons', ['exam_attempts']);
        $this->assertModelExists(Question::query()->findOrFail($question));
    }
}
