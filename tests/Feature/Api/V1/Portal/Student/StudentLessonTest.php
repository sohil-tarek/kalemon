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
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StudentLessonTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private Learner $student;

    private Course $course;

    private Division $level;

    private Unit $unit;

    private Lesson $lesson;

    private LessonElement $element;

    private ContentType $type;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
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
            'image_path' => 'content/2026/12/lesson.jpg',
        ]);
        $this->type = ContentType::factory()->create([
            'name' => 'صور',
            'symbol' => 'IMG',
            'image_path' => 'content/2026/12/type.jpg',
        ]);
        $this->element = LessonElement::factory()->create([
            'lesson_id' => $this->lesson->id,
            'course_version_id' => $versionId,
            'content_type_id' => $this->type->id,
            'status' => ContentStatus::Published,
            'title' => 'تهيأ للدرس',
            'phase' => ElementPhase::WarmUp,
            'sort_order' => 1,
            'image_path' => 'content/2026/12/element.jpg',
            'data' => ['caption' => 'شاطئ'],
        ]);

        Enrollment::factory()->create([
            'learner_id' => $this->student->id,
            'course_id' => $this->course->id,
            'current_division_uid' => $this->level->uid,
            'current_unit_uid' => $this->unit->uid,
            'progress_percent' => 18,
        ]);

        Sanctum::actingAs($this->student->user, ['learner', 'portal:student']);
    }

    #[Test]
    public function a_student_opens_a_lesson_with_its_elements(): void
    {
        LessonElement::factory()->create([
            'lesson_id' => $this->lesson->id,
            'course_version_id' => $this->course->published_version_id,
            'status' => ContentStatus::Archived,
            'title' => 'عنصر مؤرشف',
            'sort_order' => 2,
        ]);

        $this->getJson('/api/v1/portal/student/courses/bareq/lessons/'.$this->lesson->uid)
            ->assertOk()
            ->assertJsonPath('data.type', 'lessons')
            ->assertJsonPath('data.id', $this->lesson->uid)
            ->assertJsonPath('data.attributes.title', 'صوت م')
            ->assertJsonPath('data.attributes.code', 'L1-01-01')
            ->assertJsonPath('data.attributes.unit_uid', $this->unit->uid)
            ->assertJsonPath('data.attributes.image_url', Storage::disk('public')->url('content/2026/12/lesson.jpg'))
            ->assertJsonCount(1, 'data.attributes.elements')
            ->assertJsonPath('data.attributes.elements.0.uid', $this->element->uid)
            ->assertJsonPath('data.attributes.elements.0.title', 'تهيأ للدرس')
            ->assertJsonPath('data.attributes.elements.0.content_type_id', $this->type->id)
            ->assertJsonPath('data.attributes.elements.0.type.name', 'صور')
            ->assertJsonPath('data.attributes.elements.0.type.symbol', 'IMG')
            ->assertJsonPath('data.attributes.elements.0.type.image_url', Storage::disk('public')->url('content/2026/12/type.jpg'))
            ->assertJsonPath('data.attributes.elements.0.phase', 'warm_up')
            ->assertJsonPath('data.attributes.elements.0.image_url', Storage::disk('public')->url('content/2026/12/element.jpg'))
            ->assertJsonPath('data.attributes.elements.0.data.caption', 'شاطئ');
    }

    #[Test]
    public function a_locked_lesson_is_not_found(): void
    {
        $later = Unit::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'division_id' => $this->level->id,
            'status' => ContentStatus::Published,
            'title' => 'في الجزيرة',
            'sort_order' => 2,
        ]);
        $locked = Lesson::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'unit_id' => $later->id,
            'status' => ContentStatus::Published,
            'title' => 'صوت ب',
        ]);

        $this->getJson('/api/v1/portal/student/courses/'.$this->course->id.'/lessons/'.$locked->uid)
            ->assertNotFound();
    }

    #[Test]
    public function a_lesson_of_a_course_the_student_does_not_study_is_not_found(): void
    {
        $other = Course::factory()->published()->create(['code' => 'OTHER']);
        $lesson = Lesson::factory()->create([
            'course_version_id' => $other->published_version_id,
            'status' => ContentStatus::Published,
        ]);

        $this->getJson('/api/v1/portal/student/courses/'.$other->id.'/lessons/'.$lesson->uid)
            ->assertNotFound();
    }

    #[Test]
    public function a_student_opens_one_element_with_its_type_and_content(): void
    {
        $this->getJson('/api/v1/portal/student/elements/'.$this->element->uid)
            ->assertOk()
            ->assertJsonPath('data.type', 'lesson_elements')
            ->assertJsonPath('data.id', $this->element->uid)
            ->assertJsonPath('data.attributes.title', 'تهيأ للدرس')
            ->assertJsonPath('data.attributes.image_url', Storage::disk('public')->url('content/2026/12/element.jpg'))
            ->assertJsonPath('data.attributes.data.caption', 'شاطئ')
            ->assertJsonPath('data.attributes.type.id', $this->type->id)
            ->assertJsonPath('data.attributes.type.name', 'صور')
            ->assertJsonPath('data.attributes.lesson_uid', $this->lesson->uid)
            ->assertJsonPath('data.attributes.exam', null);
    }

    #[Test]
    public function an_exam_element_returns_the_exam_and_its_questions(): void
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
        QuestionOption::factory()->correct()->create([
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

        $this->getJson('/api/v1/portal/student/elements/'.$element->uid)
            ->assertOk()
            ->assertJsonPath('data.attributes.exam.id', $exam->id)
            ->assertJsonPath('data.attributes.exam.title', 'اختبر نفسك')
            ->assertJsonPath('data.attributes.exam.pass_threshold', 80)
            ->assertJsonPath('data.attributes.exam.questions.0.prompt', 'ما هذا؟')
            ->assertJsonPath('data.attributes.exam.questions.0.options.0.text', 'كتاب')
            ->assertJsonPath('data.attributes.exam.questions.0.options.0.is_correct', true);
    }

    #[Test]
    public function a_teacher_cannot_open_a_student_lesson(): void
    {
        $teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        Sanctum::actingAs($teacher->user, ['school', 'portal:teacher']);

        $this->getJson('/api/v1/portal/student/courses/bareq/lessons/'.$this->lesson->uid)
            ->assertForbidden();
    }
}
