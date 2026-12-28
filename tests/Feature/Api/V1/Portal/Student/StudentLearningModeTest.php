<?php

namespace Tests\Feature\Api\V1\Portal\Student;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Enums\ExamSelection;
use App\Enums\TeachingMode;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Question;
use App\Models\TeacherTask;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Two divisions with two units of two lessons; every lesson has two elements. Content is named by
 * its place: unit "1.2" is the second unit of the first division, lesson "1.2.1" its first lesson.
 */
class StudentLearningModeTest extends TestCase
{
    use RefreshDatabase;

    private const PORTAL = '/api/v1/portal/student';

    private Course $course;

    private Learner $student;

    private LearnerGroup $group;

    private InstitutionMember $teacher;

    /** @var array<string, Division|Unit|Lesson> */
    private array $places = [];

    protected function setUp(): void
    {
        parent::setUp();

        $school = Institution::factory()->create();
        $this->course = Course::factory()->published()->create();
        $school->courses()->attach($this->course->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $this->student = Learner::factory()->student($school)->create(['user_id' => User::factory()->learner()->create()->id]);
        $this->teacher = InstitutionMember::factory()->create(['institution_id' => $school->id]);
        $this->group = LearnerGroup::factory()->create(['institution_id' => $school->id, 'course_id' => $this->course->id, 'teaching_mode' => TeachingMode::SelfPaced]);
        $this->group->learners()->attach($this->student->id);

        $version = ['course_version_id' => $this->course->published_version_id, 'status' => ContentStatus::Published];

        foreach ([1, 2] as $d) {
            $division = $this->places["{$d}"] = Division::factory()->create([...$version, 'sort_order' => $d, 'is_visible_to_students' => true]);

            foreach ([1, 2] as $u) {
                $unit = $this->places["{$d}.{$u}"] = Unit::factory()->create([...$version, 'division_id' => $division->id, 'sort_order' => $u]);

                foreach ([1, 2] as $l) {
                    $lesson = $this->places["{$d}.{$u}.{$l}"] = Lesson::factory()->create([...$version, 'unit_id' => $unit->id, 'sort_order' => $l]);
                    LessonElement::factory()->count(2)->sequence(['sort_order' => 1], ['sort_order' => 2])->create([...$version, 'lesson_id' => $lesson->id, 'data' => ['text' => 'محتوى']]);
                }
            }
        }

        Sanctum::actingAs($this->student->user, ['learner', 'portal:student']);
    }

    #[Test]
    public function self_and_hybrid_groups_open_one_lesson_after_the_other(): void
    {
        foreach ([TeachingMode::SelfPaced, TeachingMode::Hybrid] as $mode) {
            $this->group->update(['teaching_mode' => $mode]);
            $this->assertOpen(['1', '1.1', '1.1.1']);
        }

        $this->getJson(self::PORTAL.'/lessons/'.$this->places['1.1.2']->uid)->assertNotFound();

        [$first, $second] = $this->elements('1.1.1');
        $this->complete($first);
        $this->assertOpen(['1', '1.1', '1.1.1']);
        $this->complete($second);
        $this->assertOpen(['1', '1.1', '1.1.1', '1.1.2']);
        $this->getJson(self::PORTAL.'/lessons/'.$this->places['1.1.2']->uid)->assertOk()->assertJsonPath('data.attributes.elements.1.locked', false);
    }

    #[Test]
    public function the_next_lesson_opens_after_the_lesson_exam_is_passed(): void
    {
        $exam = $this->exam('1.1.1');
        $this->completeLesson('1.1.1');
        $this->assertOpen(['1', '1.1', '1.1.1']);

        $this->take($exam, correct: false);
        $this->assertOpen(['1', '1.1', '1.1.1']);

        $this->take($exam);
        $this->assertOpen(['1', '1.1', '1.1.1', '1.1.2']);
    }

    #[Test]
    public function passing_the_exam_does_not_replace_the_lesson_elements(): void
    {
        $this->take($this->exam('1.1.1'));
        $this->assertOpen(['1', '1.1', '1.1.1']);
        $this->completeLesson('1.1.1');
        $this->assertOpen(['1', '1.1', '1.1.1', '1.1.2']);
    }

    #[Test]
    public function a_quiz_element_is_the_lesson_exam_and_must_be_passed(): void
    {
        $exam = $this->exam('1.1.1');
        [$element, $quiz] = $this->elements('1.1.1');
        $quiz->update(['exam_id' => $exam->id]);
        $question = $exam->questions()->with('options')->firstOrFail();
        $send = fn (int $option) => $this->postJson(self::PORTAL."/lessons/{$this->places['1.1.1']->uid}/elements/{$quiz->uid}/attempts", [
            'kind' => 'quiz',
            'answers' => [['question_id' => $question->id, 'option_id' => $question->options[$option]->id]],
        ])->assertOk();

        $this->complete($element);
        $this->complete($quiz);
        $send(1);
        $this->assertOpen(['1', '1.1', '1.1.1']);
        $send(0);
        $this->assertOpen(['1', '1.1', '1.1.1', '1.1.2']);
    }

    #[Test]
    public function units_and_divisions_open_after_their_exams_are_passed(): void
    {
        $firstUnitExam = $this->exam('1.1');
        $lastUnitExam = $this->exam('1.2');
        $divisionExam = $this->exam('1');

        $this->postJson(self::PORTAL."/quizzes/{$firstUnitExam->id}/attempts")->assertStatus(409)->assertJsonPath('errors.0.code', 'EXAM_LOCKED');
        $this->completeLesson('1.1.1');
        $this->completeLesson('1.1.2');
        $open = ['1', '1.1', '1.1.1', '1.1.2'];
        $this->assertOpen($open);
        $this->getJson(self::PORTAL.'/units/'.$this->places['1.1']->uid)->assertJsonPath('data.attributes.exam.locked', false);

        $this->take($firstUnitExam);
        $this->assertOpen([...$open, '1.2', '1.2.1']);
        $this->assertSame($this->places['1.2']->uid, Enrollment::query()->where('learner_id', $this->student->id)->value('current_unit_uid'));

        $this->completeLesson('1.2.1');
        $this->completeLesson('1.2.2');
        $open = [...$open, '1.2', '1.2.1', '1.2.2'];
        $this->getJson(self::PORTAL.'/divisions/'.$this->places['1']->uid)->assertJsonPath('data.attributes.exam.locked', true);
        $this->take($lastUnitExam);
        $this->assertOpen($open);
        $this->getJson(self::PORTAL.'/divisions/'.$this->places['1']->uid)->assertJsonPath('data.attributes.exam.locked', false);

        $this->take($divisionExam);
        $this->assertOpen([...$open, '2', '2.1', '2.1.1']);
    }

    #[Test]
    public function a_placed_student_keeps_everything_before_their_unit(): void
    {
        $this->exam('1.1');
        $this->exam('1');
        $enrollment = Enrollment::factory()->create([
            'learner_id' => $this->student->id,
            'course_id' => $this->course->id,
            'current_division_uid' => $this->places['2']->uid,
            'current_unit_uid' => $this->places['2.1']->uid,
        ]);
        $before = ['1', '1.1', '1.1.1', '1.1.2', '1.2', '1.2.1', '1.2.2'];
        $this->assertOpen([...$before, '2', '2.1', '2.1.1']);

        // A place that is no longer in the course does not open everything.
        $enrollment->update(['current_unit_uid' => '01JF0000000000000000000000', 'current_division_uid' => null]);
        $this->assertOpen(['1', '1.1', '1.1.1']);
    }

    #[Test]
    public function an_empty_unit_and_an_unpublished_exam_do_not_hold_the_student_back(): void
    {
        $this->exam('1.1.1')->update(['status' => ContentStatus::Draft]);
        LessonElement::query()->where('lesson_id', $this->places['1.1.2']->id)->delete();
        $this->completeLesson('1.1.1');

        $this->assertOpen(['1', '1.1', '1.1.1', '1.1.2', '1.2', '1.2.1']);
    }

    #[Test]
    public function in_class_mode_only_the_assigned_element_and_its_place_are_open(): void
    {
        $this->inClass();
        [$assigned, $sibling] = $this->elements('2.1.2');
        $this->assertOpen([]);
        $this->task($assigned->uid);
        $this->assertOpen(['2', '2.1', '2.1.2']);

        $this->getJson(self::PORTAL.'/lessons/'.$this->places['2.1.2']->uid)
            ->assertOk()
            ->assertJsonCount(2, 'data.attributes.elements')
            ->assertJsonPath('data.attributes.elements.0.locked', false)
            ->assertJsonPath('data.attributes.elements.0.data.text', 'محتوى')
            ->assertJsonPath('data.attributes.elements.1.locked', true)
            ->assertJsonPath('data.attributes.elements.1.data', []);
        $this->getJson(self::PORTAL.'/elements/'.$assigned->uid)->assertOk();
        $this->getJson(self::PORTAL.'/elements/'.$sibling->uid)->assertNotFound();
        $this->getJson(self::PORTAL.'/resume')->assertOk()->assertJsonPath('data.attributes.element_uid', $assigned->uid);

        // Finishing it opens nothing else.
        $this->complete($assigned);
        $this->assertOpen(['2', '2.1', '2.1.2']);
    }

    #[Test]
    public function in_class_mode_content_is_open_from_the_start_until_the_optional_end(): void
    {
        $this->inClass();
        [$element, $noEnd] = $this->elements('1.1.1');
        $task = $this->task($element->uid, ['start_at' => now()->addHour(), 'due_at' => now()->addHours(3)]);

        $this->assertOpen([]);
        $this->getJson(self::PORTAL."/tasks/{$task->id}/open")->assertStatus(409)->assertJsonPath('errors.0.code', 'TASK_NOT_OPEN');

        $this->travel(2)->hours();
        $this->assertOpen(['1', '1.1', '1.1.1']);
        $this->getJson(self::PORTAL."/tasks/{$task->id}/open")->assertOk();
        $this->complete($element);

        // Closed for everyone, also for a student who opened or finished it.
        $this->travel(2)->hours();
        $this->assertOpen([]);
        $this->getJson(self::PORTAL.'/elements/'.$element->uid)->assertNotFound();
        $this->getJson(self::PORTAL."/tasks/{$task->id}")->assertJsonPath('data.attributes.open', false)->assertJsonPath('data.attributes.closed', true);
        $this->getJson(self::PORTAL."/tasks/{$task->id}/open")->assertStatus(409)->assertJsonPath('errors.0.code', 'TASK_CLOSED');
        $this->postJson(self::PORTAL."/tasks/{$task->id}/complete")->assertStatus(409);

        $this->task($noEnd->uid);
        $this->travel(1)->years();
        $this->assertOpen(['1', '1.1', '1.1.1']);
    }

    #[Test]
    public function in_class_mode_a_task_for_selected_students_opens_only_for_them(): void
    {
        $this->inClass();
        $task = $this->task($this->elements('1.1.1')[0]->uid, ['audience' => 'selected']);
        $this->assertOpen([]);
        $task->students()->attach($this->student->id);
        $this->assertOpen(['1', '1.1', '1.1.1']);
    }

    #[Test]
    public function in_class_mode_an_exam_opens_only_when_it_is_assigned_and_not_closed(): void
    {
        $this->inClass();
        $exam = $this->exam('1.2');
        $this->postJson(self::PORTAL."/quizzes/{$exam->id}/attempts")->assertStatus(409)->assertJsonPath('errors.0.code', 'EXAM_LOCKED');

        $this->task('exam:'.$exam->id, ['item_kind' => 'exam', 'due_at' => now()->addHour()]);
        $this->assertOpen(['1', '1.2']);
        $this->getJson(self::PORTAL.'/units/'.$this->places['1.2']->uid)->assertJsonPath('data.attributes.exam.locked', false);
        $attempt = $this->postJson(self::PORTAL."/quizzes/{$exam->id}/attempts")->assertCreated()->json('data.id');

        // Closed while the student is taking it: no more answers, but it can be handed in.
        $this->travel(2)->hours();
        $this->postJson(self::PORTAL."/quiz-attempts/{$attempt}/answers", ['question_id' => $exam->questions()->value('questions.id')])
            ->assertStatus(409)->assertJsonPath('errors.0.code', 'EXAM_LOCKED');
        $this->postJson(self::PORTAL."/quiz-attempts/{$attempt}/finish")->assertOk();
        $this->assertNotNull(ExamAttempt::query()->findOrFail($attempt)->submitted_at);
    }

    #[Test]
    public function only_class_mode_limits_the_exam_attempts(): void
    {
        $exam = $this->exam('1.1.1');
        $exam->update(['max_attempts' => 2]);
        $quiz = $this->elements('1.1.1')[1];
        $quiz->update(['exam_id' => $exam->id]);
        $start = fn () => $this->postJson(self::PORTAL."/quizzes/{$exam->id}/attempts");
        $assertLimit = function (?int $limit) use ($quiz): void {
            $this->getJson(self::PORTAL.'/units/'.$this->places['1.1']->uid)->assertJsonPath('data.attributes.lessons.0.exam.max_attempts', $limit);
            $this->getJson(self::PORTAL.'/elements/'.$quiz->uid)->assertJsonPath('data.attributes.exam.max_attempts', $limit);
        };

        foreach ([TeachingMode::SelfPaced, TeachingMode::Hybrid] as $mode) {
            $this->group->update(['teaching_mode' => $mode]);
            $this->take($exam, correct: false);
            $this->take($exam, correct: false);
            $assertLimit(null);
        }

        $attempt = $start()->assertCreated()->assertJsonPath('data.attributes.attempt_no', 5)->assertJsonPath('data.attributes.max_attempts', null)->json('data.id');
        $this->postJson(self::PORTAL."/quiz-attempts/{$attempt}/finish")->assertOk();

        ExamAttempt::query()->delete();
        $this->inClass();
        $this->task('exam:'.$exam->id, ['item_kind' => 'exam']);
        $assertLimit(2);
        $this->take($exam, correct: false);
        $this->take($exam, correct: false);
        $start()->assertStatus(409)->assertJsonPath('errors.0.code', 'QUIZ_ATTEMPTS_EXHAUSTED');
    }

    /**
     * Exactly these places are open; everything else is listed as locked.
     *
     * @param  list<string>  $expected
     */
    private function assertOpen(array $expected): void
    {
        $names = array_flip(array_map(fn ($place): string => $place->uid, $this->places));
        $open = [];
        $listed = 0;

        foreach ($this->getJson(self::PORTAL."/courses/{$this->course->id}")->assertOk()->json('data.attributes.divisions') as $division) {
            foreach ([$division, ...$division['units'], ...array_merge(...array_column($division['units'], 'lessons'))] as $row) {
                $listed++;

                if ($row['locked'] === false) {
                    $open[] = (string) $names[$row['uid']];
                }
            }
        }

        $this->assertSame(count($this->places), $listed);
        $this->assertEqualsCanonicalizing($expected, $open);
    }

    private function inClass(): void
    {
        $this->group->update(['teaching_mode' => TeachingMode::InClass]);
    }

    /**
     * @return list<LessonElement>
     */
    private function elements(string $lesson): array
    {
        return LessonElement::query()->where('lesson_id', $this->places[$lesson]->id)->orderBy('sort_order')->get()->all();
    }

    private function complete(LessonElement $element): void
    {
        $this->postJson(self::PORTAL."/elements/{$element->uid}/complete")->assertOk();
    }

    private function completeLesson(string $lesson): void
    {
        array_map($this->complete(...), $this->elements($lesson));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function task(string $itemId, array $attributes = []): TeacherTask
    {
        return TeacherTask::query()->create([
            'institution_id' => $this->group->institution_id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'item_id' => $itemId,
            'item_kind' => 'element',
            'title' => 'مهمة',
            'kind' => 'core',
            'audience' => 'all',
            'start_at' => now()->subMinute(),
            ...$attributes,
        ]);
    }

    /**
     * A published exam with one question for this division, unit or lesson.
     */
    private function exam(string $place): Exam
    {
        [$scope, $column] = match (substr_count($place, '.')) {
            0 => [ExamScope::Division, 'division_uid'],
            1 => [ExamScope::Unit, 'unit_uid'],
            default => [ExamScope::Lesson, 'lesson_uid'],
        };
        $exam = Exam::factory()->create([
            'course_id' => $this->course->id,
            'scope' => $scope,
            $column => $this->places[$place]->uid,
            'selection_method' => ExamSelection::Manual,
            'status' => ContentStatus::Published,
        ]);
        $question = Question::factory()->published()->create(['course_id' => $this->course->id]);
        $question->options()->create(['text' => 'صح', 'is_correct' => true, 'sort_order' => 1]);
        $question->options()->create(['text' => 'خطأ', 'sort_order' => 2]);
        $exam->questions()->attach($question->id, ['sort_order' => 1]);

        return $exam;
    }

    private function take(Exam $exam, bool $correct = true): void
    {
        $question = $exam->questions()->with('options')->firstOrFail();
        $attempt = $this->postJson(self::PORTAL."/quizzes/{$exam->id}/attempts")->assertCreated()->json('data.id');
        $this->postJson(self::PORTAL."/quiz-attempts/{$attempt}/answers", ['question_id' => $question->id, 'option_id' => $question->options[$correct ? 0 : 1]->id])->assertOk();
        $this->postJson(self::PORTAL."/quiz-attempts/{$attempt}/finish")->assertOk()->assertJsonPath('data.attributes.passed', $correct);
    }
}
