<?php

namespace Tests\Feature\Api\V1\Portal\Student;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Enums\ExamSelection;
use App\Enums\QuestionType;
use App\Models\AttemptAnswer;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Institution;
use App\Models\Learner;
use App\Models\LearnerElementAttempt;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Question;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StudentQuizGradingTest extends TestCase
{
    use RefreshDatabase;

    private const PORTAL = '/api/v1/portal/student';

    private Course $course;

    private Exam $exam;

    private Lesson $lesson;

    protected function setUp(): void
    {
        parent::setUp();

        $school = Institution::factory()->create();
        $student = Learner::factory()->student($school)->create(['user_id' => User::factory()->learner()->create()->id]);
        $this->course = Course::factory()->published()->create();
        $school->courses()->attach($this->course->id, ['is_enabled' => true, 'enabled_at' => now()]);
        Enrollment::factory()->create(['learner_id' => $student->id, 'course_id' => $this->course->id]);
        $version = ['course_version_id' => $this->course->published_version_id, 'status' => ContentStatus::Published];
        $division = Division::factory()->create([...$version, 'is_visible_to_students' => true]);
        $unit = Unit::factory()->create([...$version, 'division_id' => $division->id]);
        $this->lesson = Lesson::factory()->create([...$version, 'unit_id' => $unit->id]);
        $this->exam = Exam::factory()->create([
            'course_id' => $this->course->id,
            'scope' => ExamScope::Lesson,
            'lesson_uid' => $this->lesson->uid,
            'selection_method' => ExamSelection::Manual,
            'status' => ContentStatus::Published,
            'pass_threshold' => 70,
            'max_attempts' => 10,
        ]);
        Sanctum::actingAs($student->user, ['learner', 'portal:student']);
    }

    #[Test]
    public function multiple_select_needs_exactly_the_correct_options(): void
    {
        $question = $this->question(QuestionType::MultipleSelect, 2, [['is_correct' => true], ['is_correct' => true], []]);
        [$a, $b, $c] = $question->options->modelKeys();

        $this->assertScore(100, [$question->id => ['option_ids' => [$b, $a]]]);
        $this->assertScore(0, [$question->id => ['option_id' => $a]]);
        $this->assertScore(0, [$question->id => ['option_ids' => [$a, $a]]]);
        $this->assertScore(0, [$question->id => ['option_ids' => [$a, $b, $c]]]);
    }

    #[Test]
    public function ordering_needs_every_option_in_its_position(): void
    {
        $question = $this->question(QuestionType::Ordering, 2, [['correct_position' => 3], ['correct_position' => 1], ['correct_position' => 2]]);
        [$third, $first, $second] = $question->options->modelKeys();

        $this->assertScore(100, [$question->id => ['option_ids' => [$first, $second, $third]]]);
        $this->assertScore(100, [$question->id => ['answer' => [$first, $second, $third]]]);
        $this->assertScore(0, [$question->id => ['option_ids' => [$third, $first, $second]]]);
        $this->assertScore(0, [$question->id => ['option_ids' => [$first, $second]]]);
        $this->assertScore(0, [$question->id => ['answer' => []]]);
    }

    #[Test]
    public function matching_and_drag_drop_need_every_pair(): void
    {
        foreach ([QuestionType::Matching, QuestionType::DragDrop] as $type) {
            $this->exam->questions()->detach();
            $question = $this->question($type, 2, [
                ['match_key' => '1', 'side' => 'first'], ['match_key' => '1', 'side' => 'second'],
                ['match_key' => '2', 'side' => 'second'], ['match_key' => '2', 'side' => 'first'],
            ]);
            [$firstA, $secondA, $secondB, $firstB] = $question->options->modelKeys();
            $pair = fn (int $first, int $second): array => ['first_id' => $first, 'second_id' => $second];

            $this->assertScore(100, [$question->id => ['pairs' => [$pair($firstB, $secondB), $pair($firstA, $secondA)]]]);
            $this->assertScore(100, [$question->id => ['answer' => ['pairs' => [$pair($firstA, $secondA), $pair($firstB, $secondB)]]]]);
            $this->assertScore(0, [$question->id => ['pairs' => [$pair($firstA, $secondB), $pair($firstB, $secondA)]]]);
            $this->assertScore(0, [$question->id => ['pairs' => [$pair($firstA, $secondA)]]]);
            $this->assertScore(0, [$question->id => ['pairs' => [$pair($firstA, $secondA), $pair($firstA, $secondA)]]]);
        }
    }

    #[Test]
    public function the_score_is_the_marks_earned_out_of_the_total_marks(): void
    {
        $easy = $this->question(QuestionType::TrueFalse, 1, [['is_correct' => true], []]);
        $hard = $this->question(QuestionType::MultipleChoice, 3, [['is_correct' => true], []]);
        $right = fn (Question $question): array => ['option_id' => $question->options[0]->id];

        // One of two is right, but it is worth 3 of the 4 marks. The unanswered one counts as wrong.
        $this->assertScore(75, [$hard->id => $right($hard)], ['passed' => true, 'correct' => 1, 'total' => 2, 'earned_marks' => 3, 'total_marks' => 4]);
        $this->assertScore(25, [$easy->id => $right($easy), $hard->id => ['option_id' => $hard->options[1]->id]], ['passed' => false, 'earned_marks' => 1]);
    }

    #[Test]
    public function a_voice_recording_is_left_out_until_it_is_graded(): void
    {
        $choice = $this->question(QuestionType::MultipleChoice, 1, [['is_correct' => true], []]);
        $voice = $this->question(QuestionType::VoiceRecording, 3, []);

        $attempt = $this->assertScore(100, [
            $choice->id => ['option_id' => $choice->options[0]->id],
            $voice->id => ['answer' => ['audio_url' => 'https://example.com/a.mp3']],
        ], ['passed' => true, 'total_marks' => 1, 'pending_count' => 1]);

        $answer = AttemptAnswer::query()->where('exam_attempt_id', $attempt)->where('question_id', $voice->id)->firstOrFail();
        $this->assertNull($answer->is_correct);

        // Once it has a grade, it takes part in the marks.
        $answer->update(['is_correct' => false]);
        $this->getJson(self::PORTAL."/quiz-attempts/{$attempt}")
            ->assertJsonPath('data.attributes.total_marks', 4)
            ->assertJsonPath('data.attributes.earned_marks', 1)
            ->assertJsonPath('data.attributes.pending_count', 0);
    }

    #[Test]
    public function an_exam_of_voice_recordings_only_has_no_score_yet(): void
    {
        $voice = $this->question(QuestionType::VoiceRecording, 3, []);

        $this->assertScore(null, [$voice->id => ['answer' => ['audio_url' => 'https://example.com/a.mp3']]], ['passed' => null, 'pending_count' => 1]);
    }

    #[Test]
    public function a_lesson_quiz_is_graded_the_same_way(): void
    {
        $select = $this->question(QuestionType::MultipleSelect, 2, [['is_correct' => true], ['is_correct' => true], []]);
        $ordering = $this->question(QuestionType::Ordering, 2, [['correct_position' => 2], ['correct_position' => 1]]);
        $matching = $this->question(QuestionType::Matching, 4, [
            ['match_key' => 'a', 'side' => 'first'], ['match_key' => 'a', 'side' => 'second'],
            ['match_key' => 'b', 'side' => 'first'], ['match_key' => 'b', 'side' => 'second'],
        ]);
        $this->question(QuestionType::VoiceRecording, 3, []);

        [$a, $b] = $select->options->modelKeys();
        [$last, $first] = $ordering->options->modelKeys();
        $m = $matching->options->modelKeys();

        $this->postJson($this->lessonAttemptsUrl(), ['kind' => 'quiz', 'answers' => [
            ['question_id' => $select->id, 'option_ids' => [$a, $b]],
            ['question_id' => $ordering->id, 'option_ids' => [$last, $first]],
            ['question_id' => $matching->id, 'pairs' => [['first_id' => $m[0], 'second_id' => $m[1]], ['first_id' => $m[2], 'second_id' => $m[3]]]],
        ]])
            ->assertOk()
            ->assertJsonPath('data.attributes.score', 75)
            ->assertJsonPath('data.attributes.passed', true);
    }

    #[Test]
    public function the_report_lists_lesson_quizzes_with_exam_attempts_and_their_results(): void
    {
        $easy = $this->question(QuestionType::TrueFalse, 1, [['is_correct' => true], []]);
        $hard = $this->question(QuestionType::MultipleChoice, 3, [['is_correct' => true], []]);
        $right = ['option_id' => $hard->options[0]->id];
        $url = $this->lessonAttemptsUrl();

        foreach ([ExamScope::Unit, ExamScope::Division] as $i => $scope) {
            $this->travelTo(now()->addMinute());
            $examAttempts[$i] = $this->assertScore(75, [$hard->id => $right]);
            $this->exam->update(['scope' => $scope]);
            $this->exam = Exam::factory()->create([...$this->exam->only(['course_id', 'lesson_uid', 'selection_method', 'status', 'pass_threshold', 'max_attempts']), 'scope' => ExamScope::Lesson]);
            $this->exam->questions()->attach([$easy->id => ['sort_order' => 1], $hard->id => ['sort_order' => 2]]);
        }

        $this->travelTo(now()->addMinute());
        $lessonAttempt = $this->postJson($url, ['kind' => 'quiz', 'answers' => [['question_id' => $hard->id, ...$right]]])->assertOk()->json('data.attributes.id');
        $this->travelTo(now()->addMinute());
        $this->postJson($url, ['kind' => 'quiz', 'answers' => [['question_id' => $easy->id, 'option_id' => $easy->options[0]->id]]])->assertOk();
        $this->postJson($url, ['kind' => 'writing', 'text' => 'نص'])->assertOk();

        // Graded when it was sent: a later change of the question does not change the result.
        $hard->options()->update(['is_correct' => false]);

        $report = $this->getJson(self::PORTAL.'/report?period=week')->assertOk()
            ->assertJsonCount(4, 'data.attributes.quizzes')
            ->assertJsonPath('data.attributes.quizzes_passed', 3)
            ->assertJsonPath('data.attributes.quizzes.0.passed', false)
            ->json('data.attributes.quizzes');

        $this->assertSame(['lesson', 'lesson', 'level', 'unit'], array_column($report, 'source'));
        $this->assertSame([$lessonAttempt, 'lesson_attempt', true, 1, 2, 75], [$report[1]['id'], $report[1]['attempt_type'], $report[1]['passed'], $report[1]['correct'], $report[1]['total'], $report[1]['percent']]);
        $this->assertSame([(int) $examAttempts[0], 'quiz_attempt', true, 1, 2, 75], [$report[3]['id'], $report[3]['attempt_type'], $report[3]['passed'], $report[3]['correct'], $report[3]['total'], $report[3]['percent']]);
        $this->assertNotNull($report[1]['exam_id']);
        $this->assertNotNull($report[1]['title']);
        $this->assertNotNull($report[1]['submitted_at']);

        $this->travel(10)->days();
        $this->getJson(self::PORTAL.'/report?period=week')->assertJsonCount(0, 'data.attributes.quizzes')->assertJsonPath('data.attributes.quizzes_passed', 0);
        $this->getJson(self::PORTAL.'/report?period=month')->assertJsonCount(4, 'data.attributes.quizzes');
    }

    #[Test]
    public function a_student_opens_the_result_of_a_lesson_quiz(): void
    {
        $choice = $this->question(QuestionType::MultipleChoice, 1, [['is_correct' => true], []]);
        $skipped = $this->question(QuestionType::TrueFalse, 1, [['is_correct' => true], []]);
        $url = $this->lessonAttemptsUrl();
        $answers = ['kind' => 'quiz', 'answers' => [['question_id' => $choice->id, 'option_id' => $choice->options[0]->id]]];
        $this->postJson($url, $answers)->assertOk();
        $id = $this->postJson($url, $answers)->assertOk()->assertJsonPath('data.attributes.exam_id', $this->exam->id)->json('data.attributes.id');

        $check = fn () => $this->getJson(self::PORTAL."/lesson-attempts/{$id}")
            ->assertOk()
            ->assertJsonPath('data.type', 'lesson_attempts')
            ->assertJsonPath('data.attributes.exam_id', $this->exam->id)
            ->assertJsonPath('data.attributes.title', $this->exam->title)
            ->assertJsonPath('data.attributes.attempt_no', 2)
            ->assertJsonPath('data.attributes.score', 50)
            ->assertJsonPath('data.attributes.passed', false)
            ->assertJsonPath('data.attributes.correct', 1)
            ->assertJsonPath('data.attributes.total', 2)
            ->assertJsonPath('data.attributes.questions.0.is_correct', true)
            ->assertJsonPath('data.attributes.questions.0.answer.option_id', $choice->options[0]->id)
            ->assertJsonPath('data.attributes.questions.0.options.0.is_correct', true)
            ->assertJsonPath('data.attributes.questions.1.id', $skipped->id)
            ->assertJsonPath('data.attributes.questions.1.answered', false);
        $check();

        // Attempts saved before results were stored are graded from their answers.
        LearnerElementAttempt::query()->whereKey($id)->update(['results' => null]);
        $check();

        $recording = $this->postJson($url, ['kind' => 'recording', 'audio_url' => 'https://example.com/a.mp3'])->assertOk()->json('data.attributes.id');
        $this->getJson(self::PORTAL."/lesson-attempts/{$recording}")->assertNotFound();
        $this->getJson(self::PORTAL.'/lesson-attempts/'.LearnerElementAttempt::factory()->create()->id)->assertNotFound();
    }

    #[Test]
    public function the_migration_links_older_lesson_quizzes_to_their_exam(): void
    {
        $this->lessonAttemptsUrl();
        $element = LessonElement::query()->where('exam_id', $this->exam->id)->firstOrFail();
        $old = LearnerElementAttempt::factory()->create(['course_id' => $this->course->id, 'element_uid' => $element->uid]);
        $writing = LearnerElementAttempt::factory()->create(['course_id' => $this->course->id, 'element_uid' => $element->uid, 'kind' => 'writing']);

        $migration = require glob(database_path('migrations/*_add_exam_result_to_learner_element_attempts_table.php'))[0];
        $migration->down();
        $migration->up();

        $this->assertSame($this->exam->id, $old->fresh()->exam_id);
        $this->assertNull($writing->fresh()->exam_id);
    }

    /**
     * Puts the exam in a lesson and returns the url its attempts are sent to.
     */
    private function lessonAttemptsUrl(): string
    {
        $element = LessonElement::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'status' => ContentStatus::Published,
            'lesson_id' => $this->lesson->id,
            'exam_id' => $this->exam->id,
        ]);

        return self::PORTAL."/lessons/{$this->lesson->uid}/elements/{$element->uid}/attempts";
    }

    /**
     * @param  list<array<string, mixed>>  $options
     */
    private function question(QuestionType $type, int $mark, array $options): Question
    {
        $question = Question::factory()->published()->create(['course_id' => $this->course->id, 'type' => $type, 'mark' => $mark]);

        foreach ($options as $i => $option) {
            $question->options()->create(['text' => "خيار {$i}", 'sort_order' => $i + 1, ...$option]);
        }

        $this->exam->questions()->attach($question->id, ['sort_order' => $this->exam->questions()->count() + 1]);

        return $question->load('options');
    }

    /**
     * Takes the exam with these answers (question id => body) and returns the attempt id.
     *
     * @param  array<int, array<string, mixed>>  $answers
     * @param  array<string, mixed>  $attributes
     */
    private function assertScore(?int $score, array $answers, array $attributes = []): string
    {
        $attempt = (string) $this->postJson(self::PORTAL."/quizzes/{$this->exam->id}/attempts")->assertCreated()->json('data.id');

        foreach ($answers as $questionId => $answer) {
            $this->postJson(self::PORTAL."/quiz-attempts/{$attempt}/answers", ['question_id' => $questionId, ...$answer])->assertOk();
        }

        $response = $this->postJson(self::PORTAL."/quiz-attempts/{$attempt}/finish")->assertOk();

        foreach (['score' => $score, ...$attributes] as $key => $value) {
            $response->assertJsonPath("data.attributes.{$key}", $value);
        }

        return $attempt;
    }
}
