<?php

namespace Tests\Feature\Api\V1\Portal\Student;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Enums\ExamSelection;
use App\Enums\QuestionType;
use App\Models\Axis;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Institution;
use App\Models\Learner;
use App\Models\LearnerElementAttempt;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\OutcomeMastery;
use App\Models\Question;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StudentSkillMasteryTest extends TestCase
{
    use RefreshDatabase;

    private const PORTAL = '/api/v1/portal/student';

    private Course $course;

    private Learner $student;

    private Lesson $lesson;

    private Exam $exam;

    /** @var array<string, UnitOutcome> */
    private array $outcomes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $school = Institution::factory()->create();
        $this->course = Course::factory()->published()->create();
        $school->courses()->attach($this->course->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $this->student = Learner::factory()->student($school)->create(['user_id' => User::factory()->learner()->create()->id]);
        Enrollment::factory()->create(['learner_id' => $this->student->id, 'course_id' => $this->course->id]);

        $version = ['course_version_id' => $this->course->published_version_id, 'status' => ContentStatus::Published];
        $division = Division::factory()->create([...$version, 'is_visible_to_students' => true]);
        $unit = Unit::factory()->create([...$version, 'division_id' => $division->id]);
        $this->lesson = Lesson::factory()->create([...$version, 'unit_id' => $unit->id]);

        foreach (['L', 'P', 'R', 'W'] as $code) {
            $axis = Axis::factory()->create(['course_id' => $this->course->id, 'code' => $code]);
            $this->outcomes[$code] = UnitOutcome::factory()->create([...$version, 'unit_id' => $unit->id, 'axis_id' => $axis->id]);
        }

        $this->exam = $this->exam();
        Sanctum::actingAs($this->student->user, ['learner', 'portal:student']);
    }

    #[Test]
    public function an_exam_gives_each_skill_the_marks_of_its_own_questions(): void
    {
        $listening = $this->question('L', 3);
        $hard = $this->question('L', 1);
        $reading = $this->question('R', 1);
        $this->question('P', 3, QuestionType::VoiceRecording);
        $this->assertSkills(['listening' => [0, 0], 'speaking' => [0, 0], 'reading' => [0, 0], 'writing' => [0, 0]]);

        $this->take([$listening, $reading]);

        // Listening: 3 of 4 marks. The voice question waits for grading, writing has no questions.
        $this->assertSkills(['listening' => [3, 75], 'speaking' => [0, 0], 'reading' => [5, 100], 'writing' => [0, 0]]);
        $this->assertSame(2, OutcomeMastery::query()->count());

        // The best attempt counts: a worse one changes nothing, a better one does.
        $this->take([]);
        $this->assertSkills(['listening' => [3, 75], 'reading' => [5, 100]]);
        $this->take([$listening, $hard, $reading]);
        $this->assertSkills(['listening' => [5, 100]]);
        $this->getJson(self::PORTAL.'/progress')->assertJsonPath('data.attributes.can_do_count', 0);
    }

    #[Test]
    public function exams_that_do_not_count_toward_mastery_change_nothing(): void
    {
        $this->exam->update(['counts_toward_mastery' => false]);
        $this->take([$this->question('L', 1)]);
        $this->assertSkills(['listening' => [0, 0]]);
    }

    #[Test]
    public function a_lesson_quiz_counts_and_older_results_can_be_recalculated(): void
    {
        $right = $this->question('L', 1);
        $this->question('L', 1);
        $element = LessonElement::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'status' => ContentStatus::Published,
            'lesson_id' => $this->lesson->id,
            'exam_id' => $this->exam->id,
        ]);
        $this->postJson(self::PORTAL."/lessons/{$this->lesson->uid}/elements/{$element->uid}/attempts", [
            'kind' => 'quiz',
            'answers' => [['question_id' => $right->id, 'option_id' => $right->options[0]->id]],
        ])->assertOk();
        $this->assertSkills(['listening' => [2, 50]]);

        OutcomeMastery::query()->delete();
        LearnerElementAttempt::query()->update(['results' => null]);
        $this->artisan('mastery:recalculate')->assertSuccessful();
        $this->assertSkills(['listening' => [2, 50]]);
    }

    /**
     * The same skills on the home page and the progress page.
     *
     * @param  array<string, array{0: int, 1: int}>  $expected  key => [stars, percent]
     */
    private function assertSkills(array $expected): void
    {
        foreach (['/dashboard', '/progress'] as $page) {
            $skills = collect($this->getJson(self::PORTAL.$page)->assertOk()->json('data.attributes.skills'))->keyBy('key');
            $this->assertSame(['listening', 'speaking', 'reading', 'writing'], $skills->keys()->all());

            foreach ($expected as $key => $values) {
                $this->assertSame($values, [$skills[$key]['stars'], $skills[$key]['percent']], "{$page} {$key}");
            }
        }
    }

    private function exam(): Exam
    {
        return Exam::factory()->create([
            'course_id' => $this->course->id,
            'scope' => ExamScope::Lesson,
            'lesson_uid' => $this->lesson->uid,
            'selection_method' => ExamSelection::Manual,
            'status' => ContentStatus::Published,
            'counts_toward_mastery' => true,
        ]);
    }

    private function question(string $axis, int $mark, QuestionType $type = QuestionType::MultipleChoice): Question
    {
        $question = Question::factory()->published()->create([
            'course_id' => $this->course->id,
            'unit_outcome_uid' => $this->outcomes[$axis]->uid,
            'axis_id' => $this->outcomes[$axis]->axis_id,
            'type' => $type,
            'mark' => $mark,
        ]);

        if ($type !== QuestionType::VoiceRecording) {
            $question->options()->create(['text' => 'صح', 'is_correct' => true, 'sort_order' => 1]);
            $question->options()->create(['text' => 'خطأ', 'sort_order' => 2]);
        }

        $this->exam->questions()->attach($question->id, ['sort_order' => $this->exam->questions()->count() + 1]);

        return $question->load('options');
    }

    /**
     * @param  list<Question>  $right  answered correctly; the others stay unanswered
     */
    private function take(array $right): void
    {
        $attempt = $this->postJson(self::PORTAL."/quizzes/{$this->exam->id}/attempts")->assertCreated()->json('data.id');

        foreach ($right as $question) {
            $this->postJson(self::PORTAL."/quiz-attempts/{$attempt}/answers", ['question_id' => $question->id, 'option_id' => $question->options[0]->id])->assertOk();
        }

        $this->postJson(self::PORTAL."/quiz-attempts/{$attempt}/finish")->assertOk();
    }
}
