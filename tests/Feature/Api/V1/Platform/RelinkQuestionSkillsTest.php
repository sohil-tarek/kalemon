<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\ContentStatus;
use App\Enums\ExamSelection;
use App\Enums\QuestionType;
use App\Models\AuditLog;
use App\Models\Axis;
use App\Models\Course;
use App\Models\Division;
use App\Models\Exam;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\Question;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Services\CourseVersionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RelinkQuestionSkillsTest extends TestCase
{
    use RefreshDatabase;

    private Course $course;

    private Lesson $lesson;

    private LessonOutcome $listening;

    protected function setUp(): void
    {
        parent::setUp();

        $this->course = Course::factory()->published()->create();
        $version = ['course_version_id' => $this->course->published_version_id, 'status' => ContentStatus::Published];
        $division = Division::factory()->create($version);
        $unit = Unit::factory()->create([...$version, 'division_id' => $division->id, 'code' => 'L1-U2', 'title' => 'الوحدة الثانية']);
        $this->lesson = Lesson::factory()->create([...$version, 'unit_id' => $unit->id, 'title' => '...الدرس الأول: أسرتي']);

        foreach (['L', 'P', 'R', 'W'] as $code) {
            Axis::factory()->create(['course_id' => $this->course->id, 'code' => $code]);
        }

        $unitOutcome = UnitOutcome::factory()->create([...$version, 'unit_id' => $unit->id, 'axis_id' => $this->axis('L'), 'code' => 'B-L1-U2.L']);
        $this->listening = LessonOutcome::factory()->create([...$version, 'lesson_id' => $this->lesson->id, 'unit_outcome_id' => $unitOutcome->id, 'number' => 1]);
    }

    #[Test]
    public function a_preview_saves_nothing(): void
    {
        $question = $this->question('ما الفكرة الرئيسة في «أسرتي»؟');

        $this->artisan('questions:relink-skills', ['courses' => [$this->course->id]])
            ->expectsOutputToContain('Preview only')
            ->assertSuccessful();

        $this->assertSame($this->listening->uid, $question->fresh()->lesson_outcome_uid);
        $this->assertSame([1, 1, 0], [UnitOutcome::query()->count(), LessonOutcome::query()->count(), AuditLog::query()->where('action', 'question.updated')->count()]);
    }

    #[Test]
    public function applying_moves_each_question_to_its_skill_in_both_versions(): void
    {
        app(CourseVersionService::class)->startDraft($this->course->fresh(), 'مسودة');
        $reading = $this->question('ما الفكرة الرئيسة في «أسرتي»؟');
        $alsoReading = $this->question('صل الكلمة بمعناها', QuestionType::Matching);
        $voice = $this->question('قل جملة من درس «أسرتي».', QuestionType::VoiceRecording);
        $listening = $this->question('ما اسم المتحدث في التسجيل؟');
        $weak = $this->question('ناتج درس «أسرتي» هو ___', QuestionType::Dropdown);

        $this->artisan('questions:relink-skills', ['courses' => [$this->course->id], '--apply' => true])->assertSuccessful();

        $this->assertSame(
            ['R', 'R', 'P', 'L', 'L'],
            array_map(fn (Question $question): string => $question->fresh()->axis->code, [$reading, $alsoReading, $voice, $listening, $weak]),
        );
        $outcome = LessonOutcome::query()->where('uid', $reading->fresh()->lesson_outcome_uid)->where('course_version_id', $this->course->published_version_id)->sole();
        $this->assertSame($this->lesson->id, $outcome->lesson_id);
        $this->assertSame('يقرأ «الدرس الأول: أسرتي» ويفهم أفكاره.', $outcome->text);
        $this->assertSame('B-L1-U2.R', $outcome->unitOutcome->code);
        $this->assertSame($outcome->unitOutcome->uid, $reading->fresh()->unit_outcome_uid);

        // The draft has the same outcomes, so publishing it keeps the links.
        $this->assertSame(2, LessonOutcome::query()->where('uid', $outcome->uid)->count());
        $this->assertSame(2, UnitOutcome::query()->where('uid', $outcome->unitOutcome->uid)->count());
        $this->assertSame($this->listening->uid, AuditLog::query()->where('action', 'question.updated')->firstOrFail()->metadata['previous_lesson_outcome_uid']);

        // Running it again finds nothing to do.
        $this->artisan('questions:relink-skills', ['courses' => [$this->course->id], '--apply' => true])->assertSuccessful();
        $this->assertSame(6, LessonOutcome::query()->count());
    }

    #[Test]
    public function a_course_with_automatic_exams_is_refused(): void
    {
        $question = $this->question('ما الفكرة الرئيسة في «أسرتي»؟');
        Exam::factory()->create(['course_id' => $this->course->id, 'selection_method' => ExamSelection::AutoByOutcomes]);

        $this->artisan('questions:relink-skills', ['courses' => [$this->course->id], '--apply' => true])->assertFailed();
        $this->assertSame($this->listening->uid, $question->fresh()->lesson_outcome_uid);
    }

    private function axis(string $code): int
    {
        return Axis::query()->where('course_id', $this->course->id)->where('code', $code)->valueOrFail('id');
    }

    private function question(string $prompt, QuestionType $type = QuestionType::MultipleChoice): Question
    {
        return Question::factory()->published()->create(['lesson_outcome_uid' => $this->listening->uid, 'prompt' => $prompt, 'type' => $type]);
    }
}
