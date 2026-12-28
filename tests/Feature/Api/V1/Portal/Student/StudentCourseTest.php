<?php

namespace Tests\Feature\Api\V1\Portal\Student;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StudentCourseTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private Learner $student;

    private Course $course;

    private Division $level;

    private Unit $unit;

    private Lesson $lesson;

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
            'title' => 'صوت م',
            'sort_order' => 1,
        ]);

        LessonElement::factory()->create([
            'course_version_id' => $versionId,
            'lesson_id' => $this->lesson->id,
            'status' => ContentStatus::Published,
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
    public function a_student_lists_only_their_courses(): void
    {
        $other = Course::factory()->published()->create(['name' => 'كورس آخر']);
        $this->school->courses()->attach($other->id, ['is_enabled' => true, 'enabled_at' => now()]);

        $this->getJson('/api/v1/portal/student/courses')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $this->course->id)
            ->assertJsonPath('data.0.attributes.name', 'بارق')
            ->assertJsonPath('data.0.attributes.code', 'BAREQ')
            ->assertJsonPath('data.0.attributes.levels_count', 1)
            ->assertJsonPath('data.0.attributes.units_count', 1)
            ->assertJsonPath('data.0.attributes.lessons_count', 1)
            ->assertJsonPath('data.0.attributes.progress_percent', 18);
    }

    #[Test]
    public function a_student_opens_a_course_tree_by_code(): void
    {
        $later = Unit::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'division_id' => $this->level->id,
            'status' => ContentStatus::Published,
            'title' => 'في الجزيرة',
            'sort_order' => 2,
        ]);
        Lesson::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'unit_id' => $later->id,
            'status' => ContentStatus::Published,
            'title' => 'صوت ب',
            'sort_order' => 1,
        ]);

        $this->getJson('/api/v1/portal/student/courses/bareq')
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'بارق')
            ->assertJsonPath('data.attributes.current.division_uid', $this->level->uid)
            ->assertJsonPath('data.attributes.current.unit_uid', $this->unit->uid)
            ->assertJsonPath('data.attributes.divisions.0.uid', $this->level->uid)
            ->assertJsonPath('data.attributes.divisions.0.units.0.uid', $this->unit->uid)
            ->assertJsonPath('data.attributes.divisions.0.units.0.locked', false)
            ->assertJsonPath('data.attributes.divisions.0.units.0.lessons.0.uid', $this->lesson->uid)
            ->assertJsonPath('data.attributes.divisions.0.units.1.locked', true)
            ->assertJsonPath('data.attributes.divisions.0.units.1.lessons.0.locked', true);
    }

    #[Test]
    public function a_student_lists_the_divisions_of_a_course_without_their_content(): void
    {
        $version = ['course_version_id' => $this->course->published_version_id, 'status' => ContentStatus::Published];
        $next = Division::factory()->create([...$version, 'name' => 'المستوى الثاني', 'sort_order' => 2, 'is_visible_to_students' => true]);
        Division::factory()->create([...$version, 'sort_order' => 3, 'is_visible_to_students' => false]);
        Exam::factory()->create([
            'course_id' => $this->course->id,
            'scope' => ExamScope::Division,
            'division_uid' => $this->level->uid,
            'status' => ContentStatus::Published,
        ]);

        foreach (['bareq', $this->course->id] as $key) {
            $this->getJson("/api/v1/portal/student/courses/{$key}/divisions")
                ->assertOk()
                ->assertJsonCount(2, 'data')
                ->assertJsonPath('meta.course.code', 'BAREQ')
                ->assertJsonPath('data.0.type', 'divisions')
                ->assertJsonPath('data.0.id', $this->level->uid)
                ->assertJsonPath('data.0.attributes.name', 'تعلم الحروف')
                ->assertJsonPath('data.0.attributes.current', true)
                ->assertJsonPath('data.0.attributes.locked', false)
                ->assertJsonPath('data.0.attributes.units_count', 1)
                ->assertJsonPath('data.0.attributes.lessons_count', 1)
                ->assertJsonMissingPath('data.0.attributes.exam')
                ->assertJsonMissingPath('data.0.attributes.units')
                ->assertJsonPath('data.1.id', $next->uid)
                ->assertJsonPath('data.1.attributes.current', false)
                ->assertJsonPath('data.1.attributes.locked', true);
        }

        $other = Course::factory()->published()->create();
        $this->getJson("/api/v1/portal/student/courses/{$other->id}/divisions")->assertNotFound();
    }

    #[Test]
    public function a_student_opens_a_division_with_its_exam_and_units(): void
    {
        $version = ['course_version_id' => $this->course->published_version_id, 'status' => ContentStatus::Published];
        $later = Unit::factory()->create([...$version, 'division_id' => $this->level->id, 'sort_order' => 2]);
        $next = Division::factory()->create([...$version, 'sort_order' => 2, 'is_visible_to_students' => true]);
        Unit::factory()->create([...$version, 'division_id' => $next->id]);
        $hidden = Division::factory()->create([...$version, 'sort_order' => 3, 'is_visible_to_students' => false]);
        $exam = ['course_id' => $this->course->id, 'division_uid' => $this->level->uid, 'status' => ContentStatus::Published];
        $divisionExam = Exam::factory()->create([...$exam, 'scope' => ExamScope::Division]);
        $unitExam = Exam::factory()->create([...$exam, 'scope' => ExamScope::Unit, 'unit_uid' => $this->unit->uid]);

        $this->getJson('/api/v1/portal/student/divisions/'.$this->level->uid)
            ->assertOk()
            ->assertJsonPath('data.type', 'divisions')
            ->assertJsonPath('data.id', $this->level->uid)
            ->assertJsonPath('meta.course.id', $this->course->id)
            ->assertJsonPath('data.attributes.exam.id', $divisionExam->id)
            ->assertJsonCount(2, 'data.attributes.units')
            ->assertJsonPath('data.attributes.units.0.uid', $this->unit->uid)
            ->assertJsonPath('data.attributes.units.0.exam.id', $unitExam->id)
            ->assertJsonPath('data.attributes.units.0.lessons_count', 1)
            ->assertJsonPath('data.attributes.units.0.current', true)
            ->assertJsonMissingPath('data.attributes.units.0.lessons')
            ->assertJsonPath('data.attributes.units.1.uid', $later->uid)
            ->assertJsonPath('data.attributes.units.1.locked', true);

        $this->getJson('/api/v1/portal/student/divisions/'.$next->uid)
            ->assertOk()
            ->assertJsonPath('data.attributes.exam', null)
            ->assertJsonPath('data.attributes.locked', true)
            ->assertJsonPath('data.attributes.units.0.locked', true);

        $otherCourse = Course::factory()->published()->create();
        $foreign = Division::factory()->create(['course_version_id' => $otherCourse->published_version_id, 'status' => ContentStatus::Published, 'is_visible_to_students' => true]);

        foreach ([$hidden->uid, $foreign->uid, 'missing'] as $uid) {
            $this->getJson('/api/v1/portal/student/divisions/'.$uid)->assertNotFound();
        }
    }

    #[Test]
    public function a_student_opens_a_unit_with_its_exam_and_lessons(): void
    {
        $version = ['course_version_id' => $this->course->published_version_id, 'status' => ContentStatus::Published];
        $second = Lesson::factory()->create([...$version, 'unit_id' => $this->unit->id, 'sort_order' => 2]);
        $locked = Unit::factory()->create([...$version, 'division_id' => $this->level->id, 'sort_order' => 2]);
        Lesson::factory()->create([...$version, 'unit_id' => $locked->id]);
        $exam = Exam::factory()->create([
            'course_id' => $this->course->id,
            'scope' => ExamScope::Unit,
            'division_uid' => $this->level->uid,
            'unit_uid' => $this->unit->uid,
            'status' => ContentStatus::Published,
        ]);

        $this->getJson('/api/v1/portal/student/units/'.$this->unit->uid)
            ->assertOk()
            ->assertJsonPath('data.type', 'units')
            ->assertJsonPath('data.id', $this->unit->uid)
            ->assertJsonPath('meta.course.id', $this->course->id)
            ->assertJsonPath('data.attributes.division_uid', $this->level->uid)
            ->assertJsonPath('data.attributes.exam.id', $exam->id)
            ->assertJsonPath('data.attributes.lessons_count', 2)
            ->assertJsonCount(2, 'data.attributes.lessons')
            ->assertJsonPath('data.attributes.lessons.0.uid', $this->lesson->uid)
            ->assertJsonPath('data.attributes.lessons.0.locked', false)
            ->assertJsonPath('data.attributes.lessons.1.uid', $second->uid);

        $this->getJson('/api/v1/portal/student/units/'.$locked->uid)
            ->assertOk()
            ->assertJsonPath('data.attributes.exam', null)
            ->assertJsonPath('data.attributes.locked', true)
            ->assertJsonPath('data.attributes.lessons.0.locked', true);

        $hiddenDivision = Division::factory()->create([...$version, 'sort_order' => 3, 'is_visible_to_students' => false]);
        $hidden = Unit::factory()->create([...$version, 'division_id' => $hiddenDivision->id]);
        $otherCourse = Course::factory()->published()->create();
        $otherDivision = Division::factory()->create(['course_version_id' => $otherCourse->published_version_id, 'status' => ContentStatus::Published, 'is_visible_to_students' => true]);
        $foreign = Unit::factory()->create(['course_version_id' => $otherCourse->published_version_id, 'division_id' => $otherDivision->id, 'status' => ContentStatus::Published]);

        foreach ([$hidden->uid, $foreign->uid, 'missing'] as $uid) {
            $this->getJson('/api/v1/portal/student/units/'.$uid)->assertNotFound();
        }
    }

    #[Test]
    public function a_hidden_level_is_not_shown_to_the_student(): void
    {
        Division::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'status' => ContentStatus::Published,
            'name' => 'مستوى مخفي',
            'sort_order' => 2,
            'is_visible_to_students' => false,
        ]);

        $this->getJson('/api/v1/portal/student/courses/'.$this->course->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.attributes.divisions');
    }

    #[Test]
    public function a_course_the_student_does_not_study_is_not_found(): void
    {
        $other = Course::factory()->published()->create(['code' => 'OTHER']);

        $this->getJson('/api/v1/portal/student/courses/'.$other->id)->assertNotFound();
    }

    #[Test]
    public function a_teacher_cannot_open_the_student_course_list(): void
    {
        $teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        Sanctum::actingAs($teacher->user, ['school', 'portal:teacher']);

        $this->getJson('/api/v1/portal/student/courses')->assertForbidden();
    }

    #[Test]
    public function a_student_in_a_group_sees_that_group_course(): void
    {
        Enrollment::query()->where('learner_id', $this->student->id)->delete();
        $group = LearnerGroup::factory()->create([
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
        ]);
        $group->learners()->attach($this->student->id);

        $this->getJson('/api/v1/portal/student/courses')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.code', 'BAREQ');
    }

    #[Test]
    public function a_student_course_tree_returns_published_division_and_unit_exams(): void
    {
        $divisionExam = Exam::factory()->create([
            'course_id' => $this->course->id,
            'title' => 'اختبار المستوى',
            'scope' => ExamScope::Division,
            'division_uid' => $this->level->uid,
            'status' => ContentStatus::Published,
        ]);
        $unitExam = Exam::factory()->create([
            'course_id' => $this->course->id,
            'title' => 'اختبار الوحدة',
            'scope' => ExamScope::Unit,
            'division_uid' => $this->level->uid,
            'unit_uid' => $this->unit->uid,
            'status' => ContentStatus::Published,
        ]);
        $secondUnit = Unit::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'division_id' => $this->level->id,
            'status' => ContentStatus::Published,
            'sort_order' => 2,
        ]);
        Exam::factory()->create([
            'course_id' => $this->course->id,
            'scope' => ExamScope::Unit,
            'division_uid' => $this->level->uid,
            'unit_uid' => $secondUnit->uid,
            'status' => ContentStatus::Draft,
        ]);

        $this->getJson('/api/v1/portal/student/courses/BAREQ')
            ->assertOk()
            ->assertJsonPath('data.attributes.divisions.0.exam.id', $divisionExam->id)
            ->assertJsonPath('data.attributes.divisions.0.exam.scope', 'division')
            ->assertJsonPath('data.attributes.divisions.0.units.0.exam.id', $unitExam->id)
            ->assertJsonPath('data.attributes.divisions.0.units.0.exam.scope', 'unit')
            ->assertJsonPath('data.attributes.divisions.0.units.1.exam', null);
    }
}
