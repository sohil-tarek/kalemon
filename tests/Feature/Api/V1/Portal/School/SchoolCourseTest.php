<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Enums\ExamSelection;
use App\Enums\FieldDataKind;
use App\Models\ContentType;
use App\Models\ContentTypeField;
use App\Models\Course;
use App\Models\Division;
use App\Models\Exam;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SchoolCourseTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function school_id_returns_only_the_courses_that_school_has_switched_on(): void
    {
        $school = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $school->id]);
        $on = Course::factory()->create(['name' => 'بارق']);
        $off = Course::factory()->create(['name' => 'نور']);
        Course::factory()->create(['name' => 'حكايات']);
        $school->courses()->attach($on->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $school->courses()->attach($off->id, ['is_enabled' => false, 'disabled_at' => now()]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/courses')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $on->id);

        $this->getJson('/api/v1/portal/school/courses?school_id='.$school->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.name', 'بارق');

        $this->getJson('/api/v1/portal/school/courses?school_id=999999')
            ->assertUnprocessable();
    }

    #[Test]
    public function school_id_of_another_school_is_refused(): void
    {
        $school = Institution::factory()->create();
        $other = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $school->id]);
        $course = Course::factory()->create(['name' => 'بارق']);
        $other->courses()->attach($course->id, ['is_enabled' => true, 'enabled_at' => now()]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/courses?school_id='.$other->id)
            ->assertForbidden();
    }

    #[Test]
    public function an_admin_of_two_schools_can_ask_for_the_other_school_by_school_id(): void
    {
        $first = Institution::factory()->create();
        $second = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $first->id]);
        InstitutionMember::factory()->admin()->create(['institution_id' => $second->id, 'user_id' => $admin->user_id]);
        $firstCourse = Course::factory()->create(['name' => 'بارق']);
        $secondCourse = Course::factory()->create(['name' => 'نور']);
        $first->courses()->attach($firstCourse->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $second->courses()->attach($secondCourse->id, ['is_enabled' => true, 'enabled_at' => now()]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/courses')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $firstCourse->id);

        $this->getJson('/api/v1/portal/school/courses?school_id='.$second->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $secondCourse->id);
    }

    #[Test]
    public function a_school_can_read_the_published_divisions_units_lessons_and_lesson_content(): void
    {
        $school = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $school->id]);
        $course = Course::factory()->published()->create(['name' => 'بارق', 'code' => 'BRQ']);
        $school->courses()->attach($course->id, ['is_enabled' => true, 'enabled_at' => now()]);
        Storage::fake('public');

        $division = Division::factory()->create([
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
            'code' => 'L1',
            'name' => 'المستوى الأول',
            'sort_order' => 1,
            'image_path' => 'content/2026/12/level.jpg',
        ]);
        $unit = Unit::factory()->create([
            'division_id' => $division->id,
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
            'code' => 'U1',
            'title' => 'الوحدة الأولى',
            'sort_order' => 1,
            'image_path' => 'content/2026/12/unit.jpg',
        ]);
        $lesson = Lesson::factory()->create([
            'unit_id' => $unit->id,
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
            'code' => 'LS1',
            'title' => 'الدرس الأول',
            'sort_order' => 1,
            'image_path' => 'content/2026/12/lesson.jpg',
        ]);
        $element = LessonElement::factory()->create([
            'lesson_id' => $lesson->id,
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
            'title' => 'فيديو',
            'sort_order' => 1,
            'data' => ['field_1' => 12],
        ]);
        Lesson::factory()->create([
            'unit_id' => $unit->id,
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Archived,
            'title' => 'درس مؤرشف',
        ]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/courses?school_id='.$school->id)
            ->assertOk()
            ->assertJsonPath('data.0.attributes.divisions.0.image_url', Storage::disk('public')->url('content/2026/12/level.jpg'));

        $this->getJson('/api/v1/portal/school/courses/'.$course->id.'?school_id='.$school->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.code', 'BRQ')
            ->assertJsonPath('data.attributes.divisions.0.code', 'L1')
            ->assertJsonPath('data.attributes.divisions.0.image_url', Storage::disk('public')->url('content/2026/12/level.jpg'))
            ->assertJsonPath('data.attributes.divisions.0.units.0.title', 'الوحدة الأولى')
            ->assertJsonPath('data.attributes.divisions.0.units.0.image_url', Storage::disk('public')->url('content/2026/12/unit.jpg'))
            ->assertJsonPath('data.attributes.divisions.0.units.0.lessons.0.uid', $lesson->uid)
            ->assertJsonPath('data.attributes.divisions.0.units.0.lessons.0.image_url', Storage::disk('public')->url('content/2026/12/lesson.jpg'))
            ->assertJsonCount(1, 'data.attributes.divisions.0.units.0.lessons');

        $this->getJson('/api/v1/portal/school/courses/'.$course->id.'/lessons/'.$lesson->uid.'?school_id='.$school->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.title', 'الدرس الأول')
            ->assertJsonPath('data.attributes.image_url', Storage::disk('public')->url('content/2026/12/lesson.jpg'))
            ->assertJsonPath('data.attributes.unit_uid', $unit->uid)
            ->assertJsonPath('data.attributes.elements.0.uid', $element->uid)
            ->assertJsonPath('data.attributes.elements.0.data.field_1', 12);

        $element->update(['image_path' => 'content/2026/12/element.jpg']);

        $this->getJson('/api/v1/portal/school/elements/'.$element->uid.'?school_id='.$school->id)
            ->assertOk()
            ->assertJsonPath('data.id', $element->uid)
            ->assertJsonPath('data.attributes.title', 'فيديو')
            ->assertJsonPath('data.attributes.image_url', Storage::disk('public')->url('content/2026/12/element.jpg'))
            ->assertJsonPath('data.attributes.data.field_1', 12)
            ->assertJsonPath('data.attributes.type.id', $element->content_type_id)
            ->assertJsonPath('data.attributes.type.name', $element->contentType->name)
            ->assertJsonPath('data.attributes.lesson_uid', $lesson->uid);

        $this->getJson('/api/v1/portal/school/elements/'.$element->id.'?school_id='.$school->id)
            ->assertOk()
            ->assertJsonPath('data.id', $element->uid)
            ->assertJsonPath('data.attributes.exam', null);
    }

    #[Test]
    public function an_exam_element_returns_the_exam_and_its_questions(): void
    {
        $school = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $school->id]);
        $course = Course::factory()->published()->create();
        $school->courses()->attach($course->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $lesson = Lesson::factory()->create([
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
        ]);
        $type = ContentType::factory()->create(['name' => 'اختبار']);
        ContentTypeField::factory()->create([
            'content_type_id' => $type->id,
            'field_key' => 'exam',
            'data_kind' => FieldDataKind::Exam,
        ]);
        $exam = Exam::factory()->create([
            'course_id' => $course->id,
            'title' => 'اختبر نفسك',
            'selection_method' => ExamSelection::Manual,
            'status' => ContentStatus::Published,
            'pass_threshold' => 80,
        ]);
        $question = Question::factory()->published()->create([
            'course_id' => $course->id,
            'prompt' => 'ما هذا؟',
        ]);
        QuestionOption::factory()->correct()->create(['question_id' => $question->id, 'text' => 'كتاب', 'sort_order' => 1]);
        $exam->questions()->attach($question->id, ['sort_order' => 1]);
        $element = LessonElement::factory()->create([
            'lesson_id' => $lesson->id,
            'course_version_id' => $course->published_version_id,
            'content_type_id' => $type->id,
            'status' => ContentStatus::Published,
            'title' => 'اختبار الدرس',
            'exam_id' => $exam->id,
            'data' => ['exam' => $exam->id],
        ]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/elements/'.$element->uid.'?school_id='.$school->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.exam.id', $exam->id)
            ->assertJsonPath('data.attributes.exam.title', 'اختبر نفسك')
            ->assertJsonPath('data.attributes.exam.pass_threshold', 80)
            ->assertJsonPath('data.attributes.exam.questions.0.prompt', 'ما هذا؟')
            ->assertJsonPath('data.attributes.exam.questions.0.options.0.text', 'كتاب')
            ->assertJsonPath('data.attributes.exam.questions.0.options.0.is_correct', true);
    }

    #[Test]
    public function a_course_the_school_has_not_switched_on_is_hidden(): void
    {
        $school = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $school->id]);
        $course = Course::factory()->published()->create();

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/courses/'.$course->id)
            ->assertNotFound();
    }

    #[Test]
    public function an_element_of_a_course_the_school_has_not_switched_on_is_hidden(): void
    {
        $school = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $school->id]);
        $course = Course::factory()->published()->create();
        $lesson = Lesson::factory()->create([
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
        ]);
        $element = LessonElement::factory()->create([
            'lesson_id' => $lesson->id,
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
        ]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/elements/'.$element->uid)
            ->assertNotFound();
    }

    #[Test]
    public function school_courses_list_returns_published_division_and_unit_exams(): void
    {
        $school = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $school->id]);
        $course = Course::factory()->published()->create(['name' => 'بارق', 'code' => 'BRQ']);
        $school->courses()->attach($course->id, ['is_enabled' => true, 'enabled_at' => now()]);

        $division = Division::factory()->create([
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);
        $unit = Unit::factory()->create([
            'division_id' => $division->id,
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);
        $divisionExam = Exam::factory()->create([
            'course_id' => $course->id,
            'title' => 'اختبار المستوى',
            'scope' => ExamScope::Division,
            'division_uid' => $division->uid,
            'status' => ContentStatus::Published,
        ]);
        $unitExam = Exam::factory()->create([
            'course_id' => $course->id,
            'title' => 'اختبار الوحدة',
            'scope' => ExamScope::Unit,
            'division_uid' => $division->uid,
            'unit_uid' => $unit->uid,
            'status' => ContentStatus::Published,
        ]);
        $otherUnit = Unit::factory()->create([
            'division_id' => $division->id,
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
            'sort_order' => 2,
        ]);
        Exam::factory()->create([
            'course_id' => $course->id,
            'scope' => ExamScope::Unit,
            'division_uid' => $division->uid,
            'unit_uid' => $otherUnit->uid,
            'status' => ContentStatus::Draft,
        ]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/courses?school_id='.$school->id)
            ->assertOk()
            ->assertJsonPath('data.0.attributes.divisions.0.exam.id', $divisionExam->id)
            ->assertJsonPath('data.0.attributes.divisions.0.exam.scope', 'division')
            ->assertJsonPath('data.0.attributes.divisions.0.units.0.uid', $unit->uid)
            ->assertJsonPath('data.0.attributes.divisions.0.units.0.exam.id', $unitExam->id)
            ->assertJsonPath('data.0.attributes.divisions.0.units.0.exam.scope', 'unit')
            ->assertJsonPath('data.0.attributes.divisions.0.units.1.exam', null);

        $this->getJson('/api/v1/portal/school/courses/'.$course->id.'?school_id='.$school->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.divisions.0.exam.id', $divisionExam->id)
            ->assertJsonPath('data.attributes.divisions.0.exam.scope', 'division')
            ->assertJsonPath('data.attributes.divisions.0.units.0.uid', $unit->uid)
            ->assertJsonPath('data.attributes.divisions.0.units.0.exam.id', $unitExam->id)
            ->assertJsonPath('data.attributes.divisions.0.units.0.exam.scope', 'unit')
            ->assertJsonPath('data.attributes.divisions.0.units.1.exam', null);
    }

    #[Test]
    public function a_school_can_fetch_a_published_exam_and_its_questions(): void
    {
        $school = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $school->id]);
        $course = Course::factory()->published()->create();
        $school->courses()->attach($course->id, ['is_enabled' => true, 'enabled_at' => now()]);

        $exam = Exam::factory()->create([
            'course_id' => $course->id,
            'title' => 'اختبار الوحدة',
            'scope' => ExamScope::Unit,
            'selection_method' => ExamSelection::Manual,
            'status' => ContentStatus::Published,
            'pass_threshold' => 75,
        ]);
        $question = Question::factory()->published()->create([
            'course_id' => $course->id,
            'prompt' => 'اختر الإجابة الصحيحة',
        ]);
        QuestionOption::factory()->correct()->create([
            'question_id' => $question->id,
            'text' => 'الإجابة الأولى',
            'sort_order' => 1,
        ]);
        $exam->questions()->attach($question->id, ['sort_order' => 1]);

        $draft = Exam::factory()->create([
            'course_id' => $course->id,
            'status' => ContentStatus::Draft,
        ]);

        $disabledCourse = Course::factory()->published()->create();
        $hiddenExam = Exam::factory()->create([
            'course_id' => $disabledCourse->id,
            'status' => ContentStatus::Published,
        ]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/exams/'.$exam->id.'?school_id='.$school->id)
            ->assertOk()
            ->assertJsonPath('data.type', 'exams')
            ->assertJsonPath('data.id', (string) $exam->id)
            ->assertJsonPath('data.attributes.id', $exam->id)
            ->assertJsonPath('data.attributes.title', 'اختبار الوحدة')
            ->assertJsonPath('data.attributes.scope', 'unit')
            ->assertJsonPath('data.attributes.pass_threshold', 75)
            ->assertJsonPath('data.attributes.questions.0.id', $question->id)
            ->assertJsonPath('data.attributes.questions.0.prompt', 'اختر الإجابة الصحيحة')
            ->assertJsonPath('data.attributes.questions.0.options.0.text', 'الإجابة الأولى')
            ->assertJsonPath('data.attributes.questions.0.options.0.is_correct', true);

        $this->getJson('/api/v1/portal/school/exams/'.$draft->id.'?school_id='.$school->id)
            ->assertNotFound();

        $this->getJson('/api/v1/portal/school/exams/'.$hiddenExam->id.'?school_id='.$school->id)
            ->assertNotFound();
    }
}
