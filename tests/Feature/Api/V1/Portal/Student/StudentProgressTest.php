<?php

namespace Tests\Feature\Api\V1\Portal\Student;

use App\Enums\ContentStatus;
use App\Enums\ElementPhase;
use App\Enums\ExamSelection;
use App\Enums\FieldDataKind;
use App\Models\ContentType;
use App\Models\ContentTypeField;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StudentProgressTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private Learner $student;

    private Course $course;

    private Division $level;

    private Unit $unit;

    private Lesson $lesson;

    private LessonElement $element;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'ar');
        $this->school = Institution::factory()->create();
        $this->student = Learner::factory()->student($this->school)->create([
            'name' => 'علي',
            'user_id' => User::factory()->learner()->create()->id,
        ]);
        $this->course = Course::factory()->published()->create([
            'name' => 'بارق',
            'code' => 'BAREQ',
        ]);
        $this->school->courses()->attach($this->course->id, ['is_enabled' => true, 'enabled_at' => now()]);

        $versionId = $this->course->published_version_id;
        $this->level = Division::factory()->create([
            'course_version_id' => $versionId,
            'status' => ContentStatus::Published,
            'code' => 'L1',
            'name' => 'تعلم الحروف',
            'sort_order' => 1,
            'is_visible_to_students' => true,
        ]);
        $this->unit = Unit::factory()->create([
            'course_version_id' => $versionId,
            'division_id' => $this->level->id,
            'status' => ContentStatus::Published,
            'title' => 'أصوات حولي',
            'sort_order' => 1,
        ]);
        $this->lesson = Lesson::factory()->create([
            'course_version_id' => $versionId,
            'unit_id' => $this->unit->id,
            'status' => ContentStatus::Published,
            'code' => 'L1-01-01',
            'title' => 'صوت م',
            'sort_order' => 1,
        ]);
        $this->element = LessonElement::factory()->create([
            'lesson_id' => $this->lesson->id,
            'course_version_id' => $versionId,
            'status' => ContentStatus::Published,
            'title' => 'تهيأ للدرس',
            'phase' => ElementPhase::WarmUp,
            'sort_order' => 1,
        ]);

        Enrollment::factory()->create([
            'learner_id' => $this->student->id,
            'course_id' => $this->course->id,
            'current_division_uid' => $this->level->uid,
            'current_unit_uid' => $this->unit->uid,
            'progress_percent' => 0,
        ]);

        Sanctum::actingAs($this->student->user, ['learner', 'portal:student']);
    }

    #[Test]
    public function a_student_reads_course_progress_for_continue_learning(): void
    {
        $this->getJson('/api/v1/portal/student/courses/bareq/progress')
            ->assertOk()
            ->assertJsonPath('data.type', 'course_progress')
            ->assertJsonPath('data.attributes.current.division_uid', $this->level->uid)
            ->assertJsonPath('data.attributes.current.unit_uid', $this->unit->uid)
            ->assertJsonPath('data.attributes.current.lesson_uid', $this->lesson->uid)
            ->assertJsonPath('data.attributes.items_done', 0)
            ->assertJsonPath('data.attributes.items_total', 1)
            ->assertJsonPath('data.attributes.progress_percent', 0)
            ->assertJsonPath('data.attributes.lessons.0.uid', $this->lesson->uid)
            ->assertJsonPath('data.attributes.lessons.0.items_done', 0)
            ->assertJsonPath('data.attributes.lessons.0.items_total', 1);
    }

    #[Test]
    public function completing_an_element_updates_lesson_and_course_progress(): void
    {
        $this->postJson('/api/v1/portal/student/lessons/'.$this->lesson->uid.'/elements/'.$this->element->uid.'/complete')
            ->assertOk()
            ->assertJsonPath('data.type', 'lesson_progress')
            ->assertJsonPath('data.attributes.lesson_uid', $this->lesson->uid)
            ->assertJsonPath('data.attributes.items_done', 1)
            ->assertJsonPath('data.attributes.items_total', 1)
            ->assertJsonPath('data.attributes.progress_percent', 100)
            ->assertJsonPath('data.attributes.completed_element_uids.0', $this->element->uid);

        $this->getJson('/api/v1/portal/student/courses/bareq/progress')
            ->assertOk()
            ->assertJsonPath('data.attributes.items_done', 1)
            ->assertJsonPath('data.attributes.progress_percent', 100);

        $this->getJson('/api/v1/portal/student/courses/bareq/lessons/'.$this->lesson->uid)
            ->assertOk()
            ->assertJsonPath('data.attributes.elements.0.completed', true);

        $this->getJson('/api/v1/portal/student/courses')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.progress_percent', 100);
    }

    #[Test]
    public function a_student_saves_a_quiz_attempt_for_an_element(): void
    {
        $type = ContentType::factory()->create(['name' => 'اختبار']);
        ContentTypeField::factory()->create([
            'content_type_id' => $type->id,
            'field_key' => 'exam',
            'data_kind' => FieldDataKind::Exam,
        ]);
        $exam = Exam::factory()->create([
            'course_id' => $this->course->id,
            'title' => 'اختبر نفسك',
            'selection_method' => ExamSelection::Manual,
            'status' => ContentStatus::Published,
            'pass_threshold' => 80,
        ]);
        $question = Question::factory()->published()->create([
            'course_id' => $this->course->id,
            'prompt' => 'ما هذا؟',
        ]);
        $correct = QuestionOption::factory()->correct()->create([
            'question_id' => $question->id,
            'text' => 'كتاب',
            'sort_order' => 1,
        ]);
        $exam->questions()->attach($question->id, ['sort_order' => 1]);
        $element = LessonElement::factory()->create([
            'lesson_id' => $this->lesson->id,
            'course_version_id' => $this->course->published_version_id,
            'content_type_id' => $type->id,
            'status' => ContentStatus::Published,
            'title' => 'اختبار الدرس',
            'exam_id' => $exam->id,
            'data' => ['exam' => $exam->id],
        ]);

        $this->postJson('/api/v1/portal/student/lessons/'.$this->lesson->uid.'/elements/'.$element->uid.'/attempts', [
            'kind' => 'quiz',
            'answers' => [
                ['question_id' => $question->id, 'option_id' => $correct->id],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.type', 'element_attempts')
            ->assertJsonPath('data.attributes.kind', 'quiz')
            ->assertJsonPath('data.attributes.element_uid', $element->uid)
            ->assertJsonPath('data.attributes.score', 100)
            ->assertJsonPath('data.attributes.passed', true);
    }

    #[Test]
    public function a_locked_element_cannot_be_completed(): void
    {
        $later = Unit::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'division_id' => $this->level->id,
            'status' => ContentStatus::Published,
            'title' => 'في الجزيرة',
            'sort_order' => 2,
        ]);
        $lockedLesson = Lesson::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'unit_id' => $later->id,
            'status' => ContentStatus::Published,
            'title' => 'صوت ب',
        ]);
        $lockedElement = LessonElement::factory()->create([
            'lesson_id' => $lockedLesson->id,
            'course_version_id' => $this->course->published_version_id,
            'status' => ContentStatus::Published,
        ]);

        $this->postJson('/api/v1/portal/student/lessons/'.$lockedLesson->uid.'/elements/'.$lockedElement->uid.'/complete')
            ->assertNotFound();
    }

    #[Test]
    public function a_teacher_cannot_read_student_progress(): void
    {
        $teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        Sanctum::actingAs($teacher->user, ['school', 'portal:teacher']);

        $this->getJson('/api/v1/portal/student/courses/bareq/progress')->assertForbidden();
    }
}
