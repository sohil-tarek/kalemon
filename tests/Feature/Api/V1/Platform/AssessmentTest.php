<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\ContentStatus;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Division;
use App\Models\Exam;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\LessonOutcome;
use App\Models\Question;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\User;
use Database\Seeders\ContentTypeSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DemoCourseSeeder;
use Database\Seeders\PlatformTeamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AssessmentTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class, DemoCourseSeeder::class]);
        $this->course = Course::query()->where('code', 'MST')->firstOrFail();
        $this->base = "/api/v1/platform/courses/{$this->course->id}";
        $this->actingAsEmail('mona@kalemon.app');
    }

    #[Test]
    public function an_editor_adds_a_question_and_its_links_come_from_the_lesson_outcome(): void
    {
        $outcome = $this->lessonOutcome('L1-01-01', 1);

        $id = $this->postJson("{$this->base}/questions", [
            'lesson_outcome_uid' => $outcome->uid,
            'type' => 'multiple_choice',
            'prompt' => 'أيّ كلمة تبدأ بصوت «م»؟',
            'options' => [['text' => 'مِلح', 'is_correct' => true], ['text' => 'بَحر'], ['text' => 'سَمك']],
        ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'questions')
            ->assertJsonPath('data.attributes.status', 'draft')
            ->assertJsonPath('data.attributes.unit_outcome_uid', $outcome->unitOutcome->uid)
            ->assertJsonPath('data.attributes.axis_id', $outcome->unitOutcome->axis_id)
            ->assertJsonCount(3, 'data.attributes.options')
            ->json('data.id');

        $this->postJson("{$this->base}/questions/{$id}/publish")->assertOk()->assertJsonPath('data.attributes.status', 'published');
        $this->assertTrue(AuditLog::query()->where('action', 'question.published')->exists());

        $this->getJson("{$this->base}/questions?filter[lesson_outcome_uid]={$outcome->uid}&filter[status]=published")
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $this->getJson("{$this->base}/questions?filter[search]=مِلح")->assertJsonCount(0, 'data');
        $this->getJson("{$this->base}/questions?filter[search]=أيّ كلمة")->assertJsonCount(1, 'data');
    }

    #[Test]
    public function the_options_must_fit_the_question_type(): void
    {
        $uid = $this->lessonOutcome('L1-01-01', 1)->uid;
        $post = fn (string $type, array $options) => $this->postJson("{$this->base}/questions", ['lesson_outcome_uid' => $uid, 'type' => $type, 'prompt' => 'سؤال', 'options' => $options]);

        $post('multiple_choice', [['text' => 'أ', 'is_correct' => true], ['text' => 'ب', 'is_correct' => true]])
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/options/correct');
        $post('true_false', [['text' => 'صح', 'is_correct' => true], ['text' => 'خطأ'], ['text' => 'ربما']])->assertUnprocessable();
        $post('ordering', [['text' => 'أ', 'correct_position' => 1], ['text' => 'ب', 'correct_position' => 1]])->assertUnprocessable();
        $post('matching', [['text' => 'أ', 'match_key' => 'a'], ['text' => 'A', 'match_key' => 'a'], ['text' => 'ب', 'match_key' => 'b'], ['text' => 'C', 'match_key' => 'c']])->assertUnprocessable();
        $post('voice_recording', [['text' => 'أ']])->assertUnprocessable();

        $post('ordering', [['text' => 'أ', 'correct_position' => 2], ['text' => 'ب', 'correct_position' => 1]])->assertCreated();
        $post('matching', [['text' => 'أ', 'match_key' => 'a'], ['text' => 'A', 'match_key' => 'a'], ['text' => 'ب', 'match_key' => 'b'], ['text' => 'B', 'match_key' => 'b']])->assertCreated();
        $post('voice_recording', [])->assertCreated();

        $this->postJson("{$this->base}/questions", ['lesson_outcome_uid' => str_repeat('0', 26), 'type' => 'voice_recording', 'prompt' => 'سؤال'])
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/lesson_outcome_uid');
    }

    #[Test]
    public function a_question_used_by_an_exam_cannot_be_deleted_only_archived(): void
    {
        $used = Exam::query()->where('scope', 'lesson')->firstOrFail()->questions()->firstOrFail();

        $this->deleteJson("{$this->base}/questions/{$used->id}")->assertStatus(409)->assertJsonPath('errors.0.code', 'QUESTION_IN_USE');
        $this->postJson("{$this->base}/questions/{$used->id}/archive")->assertOk()->assertJsonPath('data.attributes.status', 'archived');
        $this->postJson("{$this->base}/questions/{$used->id}/restore")->assertOk()->assertJsonPath('data.attributes.status', 'draft');

        $free = Question::query()->where('course_id', $this->course->id)->doesntHave('exams')->firstOrFail();
        $this->deleteJson("{$this->base}/questions/{$free->id}")->assertNoContent();
        $this->assertModelMissing($free);
    }

    #[Test]
    public function a_question_of_another_course_is_not_found(): void
    {
        $other = Course::query()->whereKeyNot($this->course->id)->firstOrFail();
        $question = Question::query()->where('course_id', $this->course->id)->firstOrFail();

        $this->getJson("/api/v1/platform/courses/{$other->id}/questions/{$question->id}")->assertNotFound();
    }

    #[Test]
    public function the_unit_exam_cannot_be_published_until_the_bank_is_ready(): void
    {
        $exam = Exam::query()->where('scope', 'unit')->firstOrFail();

        $readiness = $this->getJson("{$this->base}/exams/{$exam->id}/readiness")
            ->assertOk()
            ->assertJsonPath('meta.ready', false)
            ->assertJsonPath('meta.total_questions', 8)
            ->json('meta.outcomes');

        $listening = collect($readiness)->firstWhere('quota', 3);
        $this->assertSame(9, $listening['needed']);

        $this->postJson("{$this->base}/exams/{$exam->id}/publish")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'BANK_NOT_READY')
            ->assertJsonPath('meta.readiness.ready', false);

        $this->patchJson("{$this->base}/exams/{$exam->id}", ['max_attempts' => 1])->assertOk();
        $this->getJson("{$this->base}/exams/{$exam->id}/readiness")->assertJsonPath('meta.ready', true);
        $this->postJson("{$this->base}/exams/{$exam->id}/publish")->assertOk()->assertJsonPath('data.attributes.status', 'published');

        $this->patchJson("{$this->base}/exams/{$exam->id}", ['quotas' => []])->assertStatus(409)->assertJsonPath('errors.0.code', 'EXAM_NOT_EDITABLE');
        $this->patchJson("{$this->base}/exams/{$exam->id}", ['title' => 'اختبار الوحدة الأولى'])->assertOk();
    }

    #[Test]
    public function an_editor_builds_an_auto_exam_with_quotas_inside_its_scope(): void
    {
        $unit = Unit::query()->where('course_version_id', $this->course->published_version_id)->where('code', 'L1-01')->firstOrFail();
        Exam::query()->where('scope', 'unit')->where('unit_uid', $unit->uid)->delete();
        $outcomes = UnitOutcome::query()->where('unit_id', $unit->id)->pluck('uid');

        $id = $this->postJson("{$this->base}/exams", [
            'title' => 'مراجعة الأصوات',
            'scope' => 'unit',
            'unit_uid' => $unit->uid,
            'selection_method' => 'auto_by_outcomes',
            'max_attempts' => 1,
            'quotas' => $outcomes->map(fn (string $uid): array => ['unit_outcome_uid' => $uid, 'question_count' => 2])->all(),
        ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'exams')
            ->assertJsonPath('data.attributes.division_uid', $unit->loadMissing('division')->division->uid)
            ->assertJsonPath('data.attributes.question_count', 2 * $outcomes->count())
            ->assertJsonPath('data.attributes.pass_rate', null)
            ->json('data.id');

        $this->getJson("{$this->base}/exams/{$id}")->assertOk()->assertJsonCount($outcomes->count(), 'data.attributes.quotas');

        $this->postJson("{$this->base}/exams", [
            'title' => 'خارج النطاق',
            'scope' => 'lesson',
            'lesson_uid' => $this->lessonOutcome('L1-01-01', 1)->lesson->uid,
            'selection_method' => 'auto_by_outcomes',
            'quotas' => [['unit_outcome_uid' => $this->lessonOutcome('L1-01-02', 2)->unitOutcome->uid, 'question_count' => 1]],
        ])->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/quotas');

        $this->postJson("{$this->base}/exams", ['title' => 'بلا نطاق', 'scope' => 'unit', 'selection_method' => 'manual'])
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/unit_uid');
    }

    #[Test]
    public function a_division_or_unit_keeps_at_most_one_exam_of_that_scope(): void
    {
        $unit = Unit::query()->where('course_version_id', $this->course->published_version_id)->where('code', 'L1-01')->firstOrFail();
        $division = Division::query()->where('course_version_id', $this->course->published_version_id)->where('code', 'L1')->firstOrFail();
        $lesson = Lesson::query()->where('course_version_id', $this->course->published_version_id)->where('code', 'L1-01-01')->firstOrFail();

        $this->postJson("{$this->base}/exams", [
            'title' => 'اختبار وحدة ثانٍ',
            'scope' => 'unit',
            'unit_uid' => $unit->uid,
            'selection_method' => 'manual',
        ])->assertStatus(409)->assertJsonPath('errors.0.code', 'UNIT_EXAM_EXISTS');

        $divisionExam = $this->postJson("{$this->base}/exams", [
            'title' => 'اختبار المستوى',
            'scope' => 'division',
            'division_uid' => $division->uid,
            'selection_method' => 'manual',
        ])->assertCreated()->json('data.id');

        $this->postJson("{$this->base}/exams", [
            'title' => 'اختبار مستوى ثانٍ',
            'scope' => 'division',
            'division_uid' => $division->uid,
            'selection_method' => 'manual',
        ])->assertStatus(409)->assertJsonPath('errors.0.code', 'DIVISION_EXAM_EXISTS');

        $this->postJson("{$this->base}/exams/{$divisionExam}/archive")->assertOk();
        $this->postJson("{$this->base}/exams", [
            'title' => 'اختبار مستوى بعد الأرشفة',
            'scope' => 'division',
            'division_uid' => $division->uid,
            'selection_method' => 'manual',
        ])->assertStatus(409)->assertJsonPath('errors.0.code', 'DIVISION_EXAM_EXISTS');

        $this->patchJson("{$this->base}/exams/{$divisionExam}", ['title' => 'اختبار المستوى المحدّث'])->assertOk();
        $this->deleteJson("{$this->base}/exams/{$divisionExam}")->assertNoContent();

        $this->postJson("{$this->base}/exams", [
            'title' => 'اختبار المستوى من جديد',
            'scope' => 'division',
            'division_uid' => $division->uid,
            'selection_method' => 'manual',
        ])->assertCreated();

        $unitExam = Exam::query()->where('scope', 'unit')->where('unit_uid', $unit->uid)->firstOrFail();
        $this->postJson("{$this->base}/exams/{$unitExam->id}/duplicate")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'UNIT_EXAM_EXISTS');

        $this->postJson("{$this->base}/exams", [
            'title' => 'اختبار درس إضافي',
            'scope' => 'lesson',
            'lesson_uid' => $lesson->uid,
            'selection_method' => 'manual',
        ])->assertCreated();
    }

    #[Test]
    public function a_manual_exam_is_duplicated_and_a_draft_copy_can_be_deleted(): void
    {
        $exam = Exam::query()->where('scope', 'lesson')->firstOrFail();
        $count = $exam->questions()->count();

        $copy = $this->postJson("{$this->base}/exams/{$exam->id}/duplicate")
            ->assertCreated()
            ->assertJsonPath('data.attributes.status', 'draft')
            ->assertJsonPath('data.attributes.duplicated_from_id', $exam->id)
            ->assertJsonCount($count, 'data.attributes.question_ids')
            ->json('data.id');

        $this->deleteJson("{$this->base}/exams/{$exam->id}")->assertStatus(409)->assertJsonPath('errors.0.code', 'EXAM_IN_USE');
        $this->deleteJson("{$this->base}/exams/{$copy}")->assertNoContent();
        $this->assertDatabaseMissing('exams', ['id' => $copy]);
    }

    #[Test]
    public function a_manual_pick_must_come_from_the_exam_scope_and_be_published_to_publish(): void
    {
        $lesson = $this->lessonOutcome('L1-01-01', 1)->lesson;
        $inScope = Question::query()->whereIn('lesson_outcome_uid', LessonOutcome::query()->where('lesson_id', $lesson->id)->pluck('uid'))->pluck('id');
        $outside = Question::query()->where('course_id', $this->course->id)->whereNotIn('id', $inScope)->value('id');

        $this->postJson("{$this->base}/exams", ['title' => 'يدوي', 'scope' => 'lesson', 'lesson_uid' => $lesson->uid, 'selection_method' => 'manual', 'question_ids' => [$outside]])
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/question_ids');

        Question::query()->whereKey($inScope->first())->update(['status' => ContentStatus::Draft]);
        $id = $this->postJson("{$this->base}/exams", ['title' => 'يدوي', 'scope' => 'lesson', 'lesson_uid' => $lesson->uid, 'selection_method' => 'manual', 'question_ids' => $inScope->all()])
            ->assertCreated()
            ->assertJsonPath('data.attributes.question_count', $inScope->count())
            ->json('data.id');

        $this->postJson("{$this->base}/exams/{$id}/publish")->assertStatus(409)->assertJsonPath('errors.0.code', 'BANK_NOT_READY');
    }

    #[Test]
    public function analytics_can_read_the_bank_but_not_change_it(): void
    {
        $this->actingAsEmail('reem@kalemon.app');

        $this->getJson("{$this->base}/questions")->assertOk();
        $this->getJson("{$this->base}/exams?filter[scope]=unit")->assertOk()->assertJsonCount(1, 'data');
        $this->postJson("{$this->base}/questions", ['lesson_outcome_uid' => $this->lessonOutcome('L1-01-01', 1)->uid, 'type' => 'voice_recording', 'prompt' => 'سؤال'])->assertForbidden();
    }

    #[Test]
    public function a_published_exam_goes_back_to_draft_and_can_then_be_edited_and_deleted(): void
    {
        $exam = Exam::query()->where('scope', 'unit')->firstOrFail();
        $this->patchJson("{$this->base}/exams/{$exam->id}", ['max_attempts' => 1])->assertOk();
        $this->postJson("{$this->base}/exams/{$exam->id}/publish")->assertOk();

        $this->patchJson("{$this->base}/exams/{$exam->id}", ['quotas' => []])->assertStatus(409)->assertJsonPath('errors.0.code', 'EXAM_NOT_EDITABLE');

        $this->postJson("{$this->base}/exams/{$exam->id}/unpublish")->assertOk()->assertJsonPath('data.attributes.status', 'draft');
        $this->assertTrue(AuditLog::query()->where('action', 'exam.unpublished')->exists());
        $this->postJson("{$this->base}/exams/{$exam->id}/unpublish")->assertStatus(409)->assertJsonPath('errors.0.code', 'EXAM_NOT_PUBLISHED');

        $this->patchJson("{$this->base}/exams/{$exam->id}", ['max_attempts' => 2])->assertOk();
        $this->postJson("{$this->base}/exams/{$exam->id}/publish")->assertStatus(409)->assertJsonPath('errors.0.code', 'BANK_NOT_READY');

        $this->deleteJson("{$this->base}/exams/{$exam->id}")->assertNoContent();
        $this->assertModelMissing($exam);
    }

    #[Test]
    public function an_exam_linked_from_a_lesson_element_cannot_be_deleted(): void
    {
        $exam = Exam::query()->where('scope', 'lesson')->firstOrFail();

        $this->deleteJson("{$this->base}/exams/{$exam->id}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'EXAM_IN_USE')
            ->assertJsonPath('meta.reasons', ['lesson_elements']);
    }

    #[Test]
    public function a_question_picked_in_a_training_element_cannot_be_deleted(): void
    {
        $question = Question::query()->where('course_id', $this->course->id)->doesntHave('exams')->firstOrFail();
        $element = LessonElement::query()->where('course_version_id', $this->course->published_version_id)
            ->whereHas('contentType', fn ($q) => $q->where('symbol', 'ت'))->firstOrFail();
        $element->update(['data' => [...$element->data, 'questions' => [$question->id]]]);

        $this->deleteJson("{$this->base}/questions/{$question->id}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'QUESTION_IN_USE')
            ->assertJsonPath('meta.reasons', ['lesson_elements']);

        $element->update(['data' => [...$element->data, 'questions' => []]]);
        $this->deleteJson("{$this->base}/questions/{$question->id}")->assertNoContent();
    }

    #[Test]
    public function a_published_auto_exam_keeps_the_questions_it_needs(): void
    {
        $exam = Exam::query()->where('scope', 'unit')->firstOrFail();
        $this->patchJson("{$this->base}/exams/{$exam->id}", ['max_attempts' => 1])->assertOk();
        $this->postJson("{$this->base}/exams/{$exam->id}/publish")->assertOk();

        // The quota of 3 needs all 3 published questions of its outcome.
        $tight = $exam->quotas()->get()->first(fn ($quota): bool => Question::query()->where('status', 'published')->where('unit_outcome_uid', $quota->unit_outcome_uid)->count() === $quota->question_count * 1);
        $question = Question::query()->where('status', 'published')->where('unit_outcome_uid', $tight->unit_outcome_uid)->firstOrFail();
        $question->exams()->detach();

        $this->deleteJson("{$this->base}/questions/{$question->id}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'QUESTION_IN_USE')
            ->assertJsonPath('meta.reasons.0', 'auto_exams')
            ->assertJsonPath('meta.exams.0.id', $exam->id);
        $this->postJson("{$this->base}/questions/{$question->id}/archive")->assertStatus(409)->assertJsonPath('meta.reasons', ['auto_exams']);

        // Back to draft: the exam no longer holds its questions.
        $this->postJson("{$this->base}/exams/{$exam->id}/unpublish")->assertOk();
        $this->postJson("{$this->base}/questions/{$question->id}/archive")->assertOk();
    }

    #[Test]
    public function division_and_unit_endpoints_return_their_matching_scope_exam(): void
    {
        $versionBase = "{$this->base}/versions/published";
        $division = Division::query()->where('course_version_id', $this->course->published_version_id)->where('code', 'L1')->firstOrFail();
        $otherDivision = Division::query()->where('course_version_id', $this->course->published_version_id)->where('code', 'L2')->firstOrFail();
        $unitWithExam = Unit::query()->where('course_version_id', $this->course->published_version_id)->where('code', 'L1-01')->firstOrFail();
        $unitWithoutExam = Unit::query()->where('course_version_id', $this->course->published_version_id)->where('code', 'L1-02')->firstOrFail();
        $unitExam = Exam::query()->where('scope', 'unit')->where('unit_uid', $unitWithExam->uid)->firstOrFail();

        $divisionExamId = (int) $this->postJson("{$this->base}/exams", [
            'title' => 'اختبار المستوى الأول',
            'scope' => 'division',
            'division_uid' => $division->uid,
            'selection_method' => 'manual',
        ])->assertCreated()->json('data.id');

        $divisionsResponse = $this->getJson("{$versionBase}/divisions?include=units")->assertOk();
        $divisions = collect($divisionsResponse->json('data'))->keyBy('id');
        $includedUnits = collect($divisionsResponse->json('included'))->where('type', 'units')->keyBy('id');

        $this->assertSame($divisionExamId, $divisions[$division->uid]['attributes']['exam']['id']);
        $this->assertSame('division', $divisions[$division->uid]['attributes']['exam']['scope']);
        $this->assertSame('اختبار المستوى الأول', $divisions[$division->uid]['attributes']['exam']['title']);
        $this->assertNull($divisions[$otherDivision->uid]['attributes']['exam']);

        $this->assertSame($unitExam->id, $includedUnits[$unitWithExam->uid]['attributes']['exam']['id']);
        $this->assertSame('unit', $includedUnits[$unitWithExam->uid]['attributes']['exam']['scope']);
        $this->assertNull($includedUnits[$unitWithoutExam->uid]['attributes']['exam']);

        $this->getJson("{$versionBase}/divisions/{$division->uid}")
            ->assertOk()
            ->assertJsonPath('data.attributes.exam.id', $divisionExamId)
            ->assertJsonPath('data.attributes.exam.scope', 'division');

        $unitsResponse = $this->getJson("{$versionBase}/units?filter[division]={$division->uid}")->assertOk();
        $units = collect($unitsResponse->json('data'))->keyBy('id');
        $this->assertSame($unitExam->id, $units[$unitWithExam->uid]['attributes']['exam']['id']);
        $this->assertNull($units[$unitWithoutExam->uid]['attributes']['exam']);

        $this->getJson("{$versionBase}/units/{$unitWithExam->uid}")
            ->assertOk()
            ->assertJsonPath('data.attributes.exam.id', $unitExam->id)
            ->assertJsonPath('data.attributes.exam.scope', 'unit');

        $versionResponse = $this->getJson("{$versionBase}?include=divisions")->assertOk();
        $versionDivisions = collect($versionResponse->json('included'))->where('type', 'divisions')->keyBy('id');
        $this->assertSame($divisionExamId, $versionDivisions[$division->uid]['attributes']['exam']['id']);
        $this->assertNull($versionDivisions[$otherDivision->uid]['attributes']['exam']);

        // Archived exams still occupy the single slot and stay visible on platform endpoints.
        $this->postJson("{$this->base}/exams/{$divisionExamId}/archive")->assertOk();
        $this->getJson("{$versionBase}/divisions/{$division->uid}")
            ->assertOk()
            ->assertJsonPath('data.attributes.exam.id', $divisionExamId)
            ->assertJsonPath('data.attributes.exam.status', 'archived');
    }

    private function lessonOutcome(string $lessonCode, int $number): LessonOutcome
    {
        $lesson = Lesson::query()->where('course_version_id', $this->course->published_version_id)->where('code', $lessonCode)->firstOrFail();

        return LessonOutcome::query()->with(['unitOutcome', 'lesson'])->where('lesson_id', $lesson->id)->where('number', $number)->firstOrFail();
    }

    private function actingAsEmail(string $email): void
    {
        Sanctum::actingAs(User::query()->where('email', $email)->firstOrFail(), ['platform']);
    }
}
