<?php

namespace Tests\Feature\Api\V1\Portal\Student;

use App\Enums\ContentStatus;
use App\Enums\ElementPhase;
use App\Enums\GroupTeacherRole;
use App\Enums\TeachingMode;
use App\Models\ContentType;
use App\Models\Course;
use App\Models\Division;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\TeacherGradingItem;
use App\Models\TeacherSession;
use App\Models\TeacherSubmission;
use App\Models\TeacherTask;
use App\Models\TeacherTaskProgress;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StudentTaskTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private Learner $student;

    private Course $course;

    private Division $level;

    private Unit $unit;

    private Lesson $lesson;

    private LessonElement $element;

    private LearnerGroup $group;

    private InstitutionMember $teacher;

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
        $type = ContentType::factory()->create(['name' => 'صور', 'symbol' => 'IMG']);
        $this->element = LessonElement::factory()->create([
            'lesson_id' => $this->lesson->id,
            'course_version_id' => $versionId,
            'content_type_id' => $type->id,
            'status' => ContentStatus::Published,
            'title' => 'اكتشف الحرف م',
            'phase' => ElementPhase::Presentation,
            'sort_order' => 6,
        ]);

        $this->teacher = InstitutionMember::factory()->create([
            'institution_id' => $this->school->id,
            'user_id' => User::factory()->school()->create(['name' => 'هدى سالم'])->id,
        ]);
        $this->group = LearnerGroup::factory()->create([
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'name' => 'بارق L1-أ',
            'teaching_mode' => TeachingMode::InClass,
        ]);
        $this->group->teachers()->attach($this->teacher->id, ['role' => GroupTeacherRole::Lead->value]);
        $this->group->learners()->attach($this->student->id);

        Sanctum::actingAs($this->student->user, ['learner', 'portal:student']);
    }

    #[Test]
    public function a_student_lists_tasks_for_the_tasks_page(): void
    {
        $today = $this->task('اكتشف الحرف م', now()->setTime(8, 0), now()->addDay()->setTime(8, 0));
        $late = $this->task('راجع كلمات الدرس', now()->subDays(2)->setTime(16, 0), now()->subDay());
        $upcoming = $this->task('اختبر نفسك', now()->addDays(2)->setTime(10, 0), now()->addDays(4));
        $done = $this->task('انطق معي', now()->subDay()->setTime(16, 0), now());
        TeacherTaskProgress::query()->create([
            'teacher_task_id' => $done->id,
            'learner_id' => $this->student->id,
            'state' => 'done',
            'completed_at' => now()->subDay(),
        ]);
        $this->gradedSubmission($done);

        $classmate = Learner::factory()->student($this->school)->create([
            'user_id' => User::factory()->learner()->create()->id,
        ]);
        $this->group->learners()->attach($classmate->id);
        $hidden = $this->task('مهمة لطالب آخر', now()->setTime(9, 0), null, 'selected');
        $hidden->students()->attach($classmate->id);

        TeacherSession::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'title' => 'نادي الأصوات: صوت «م»',
            'start_at' => now()->setTime(13, 0),
            'end_at' => now()->setTime(13, 45),
            'mode' => 'onsite',
        ]);

        $this->getJson('/api/v1/portal/student/tasks')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('meta.counts.all', 4)
            ->assertJsonPath('meta.counts.today', 1)
            ->assertJsonPath('meta.counts.late', 1)
            ->assertJsonPath('meta.counts.upcoming', 1)
            ->assertJsonPath('meta.counts.done', 1)
            ->assertJsonPath('meta.counts.percent', 25)
            ->assertJsonPath('meta.focus.id', (string) $today->id)
            ->assertJsonPath('meta.sessions.0.title', 'نادي الأصوات: صوت «م»')
            ->assertJsonFragment(['id' => (string) $today->id, 'bucket' => 'today', 'open' => true])
            ->assertJsonFragment(['id' => (string) $late->id, 'bucket' => 'late'])
            ->assertJsonFragment(['id' => (string) $upcoming->id, 'bucket' => 'upcoming', 'open' => false])
            ->assertJsonFragment(['id' => (string) $done->id, 'bucket' => 'done', 'has_feedback' => true])
            ->assertJsonMissing(['title' => 'مهمة لطالب آخر']);
    }

    #[Test]
    public function a_student_opens_one_task_for_the_details_dialog(): void
    {
        $task = $this->task('اكتشف الحرف م', now()->setTime(8, 0), now()->addDay());

        $this->getJson('/api/v1/portal/student/tasks/'.$task->id)
            ->assertOk()
            ->assertJsonPath('data.type', 'tasks')
            ->assertJsonPath('data.attributes.title', 'اكتشف الحرف م')
            ->assertJsonPath('data.attributes.group_name', 'بارق L1-أ')
            ->assertJsonPath('data.attributes.teacher_name', 'هدى سالم')
            ->assertJsonPath('data.attributes.item_id', $this->element->uid)
            ->assertJsonPath('data.attributes.lesson_uid', $this->lesson->uid)
            ->assertJsonPath('data.attributes.course.code', 'BAREQ')
            ->assertJsonPath('data.attributes.open', true)
            ->assertJsonPath('data.attributes.bucket', 'today')
            ->assertJsonPath('data.attributes.target.kind', 'lesson')
            ->assertJsonPath('data.attributes.target.course_key', 'BAREQ')
            ->assertJsonPath('data.attributes.target.division_uid', $this->level->uid)
            ->assertJsonPath('data.attributes.target.unit_uid', $this->unit->uid)
            ->assertJsonPath('data.attributes.target.lesson_uid', $this->lesson->uid)
            ->assertJsonPath('data.attributes.target.element_uid', $this->element->uid)
            ->assertJsonPath('data.attributes.target.element_sort_order', 6);
    }

    #[Test]
    public function a_student_opens_the_assigned_lesson_from_start_or_open_task(): void
    {
        $task = $this->task('اكتشف الحرف م', now()->subHour(), now()->addDay());

        $this->getJson('/api/v1/portal/student/tasks/'.$task->id.'/open')
            ->assertOk()
            ->assertJsonPath('data.type', 'task_opens')
            ->assertJsonPath('data.attributes.target.kind', 'lesson')
            ->assertJsonPath('data.attributes.target.lesson_uid', $this->lesson->uid)
            ->assertJsonPath('data.attributes.target.element_uid', $this->element->uid)
            ->assertJsonPath('data.attributes.lesson.title', 'صوت م')
            ->assertJsonPath('data.attributes.lesson.elements.0.uid', $this->element->uid)
            ->assertJsonPath('data.attributes.element.title', 'اكتشف الحرف م')
            ->assertJsonPath('data.attributes.element.lesson_uid', $this->lesson->uid);
    }

    #[Test]
    public function a_student_cannot_open_a_task_before_its_day(): void
    {
        $task = $this->task('اختبر نفسك', now()->addDays(2), now()->addDays(4));

        $this->getJson('/api/v1/portal/student/tasks/'.$task->id.'/open')
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'TASK_NOT_OPEN');
    }

    #[Test]
    public function an_assigned_locked_lesson_still_opens_from_the_task(): void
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
            'sort_order' => 1,
        ]);
        $lockedElement = LessonElement::factory()->create([
            'lesson_id' => $lockedLesson->id,
            'course_version_id' => $this->course->published_version_id,
            'content_type_id' => $this->element->content_type_id,
            'status' => ContentStatus::Published,
            'title' => 'عنصر مقفول',
            'sort_order' => 1,
        ]);
        $task = TeacherTask::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'item_id' => $lockedElement->uid,
            'item_kind' => 'element',
            'title' => 'مهمة على درس لاحق',
            'kind' => 'core',
            'audience' => 'all',
            'start_at' => now()->subHour(),
        ]);

        // In a hybrid group the course order still locks the lesson; only the task opens it.
        $this->group->update(['teaching_mode' => TeachingMode::Hybrid]);

        $this->getJson('/api/v1/portal/student/courses/bareq/lessons/'.$lockedLesson->uid)
            ->assertNotFound();

        $this->getJson('/api/v1/portal/student/tasks/'.$task->id.'/open')
            ->assertOk()
            ->assertJsonPath('data.attributes.lesson.title', 'صوت ب')
            ->assertJsonPath('data.attributes.element.uid', $lockedElement->uid);
    }

    #[Test]
    public function a_student_completes_and_reopens_an_open_task(): void
    {
        $task = $this->task('اكتشف الحرف م', now()->subHour(), now()->addDay());

        $this->postJson('/api/v1/portal/student/tasks/'.$task->id.'/complete')
            ->assertOk()
            ->assertJsonPath('data.attributes.done', true)
            ->assertJsonPath('data.attributes.bucket', 'done');

        $this->assertDatabaseHas('teacher_task_progress', [
            'teacher_task_id' => $task->id,
            'learner_id' => $this->student->id,
            'state' => 'done',
        ]);

        $this->postJson('/api/v1/portal/student/tasks/'.$task->id.'/reopen')
            ->assertOk()
            ->assertJsonPath('data.attributes.done', false)
            ->assertJsonPath('data.attributes.bucket', 'today');

        $this->assertDatabaseMissing('teacher_task_progress', [
            'teacher_task_id' => $task->id,
            'learner_id' => $this->student->id,
        ]);
    }

    #[Test]
    public function a_student_cannot_complete_a_task_before_its_day(): void
    {
        $task = $this->task('اختبر نفسك', now()->addDays(2), now()->addDays(4));

        $this->postJson('/api/v1/portal/student/tasks/'.$task->id.'/complete')
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'TASK_NOT_OPEN');
    }

    #[Test]
    public function a_student_reads_teacher_feedback_on_a_graded_task(): void
    {
        $task = $this->task('انطق معي', now()->subDay(), now());
        TeacherTaskProgress::query()->create([
            'teacher_task_id' => $task->id,
            'learner_id' => $this->student->id,
            'state' => 'done',
            'completed_at' => now()->subDay(),
        ]);
        $this->gradedSubmission($task);

        $this->getJson('/api/v1/portal/student/tasks/'.$task->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.has_feedback', true)
            ->assertJsonPath('data.attributes.feedback.comment_text', 'أحسنت يا علي')
            ->assertJsonPath('data.attributes.feedback.verdict', 'needs_practice');
    }

    #[Test]
    public function another_students_task_is_hidden_and_a_teacher_cannot_open_student_tasks(): void
    {
        $outsider = Learner::factory()->student($this->school)->create([
            'user_id' => User::factory()->learner()->create()->id,
        ]);
        $foreignGroup = LearnerGroup::factory()->create([
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'name' => 'بارق L1-ب',
        ]);
        $foreignGroup->learners()->attach($outsider->id);
        $foreign = TeacherTask::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $foreignGroup->id,
            'created_by_member_id' => $this->teacher->id,
            'item_id' => $this->element->uid,
            'item_kind' => 'element',
            'title' => 'مهمة مجموعة أخرى',
            'kind' => 'core',
            'audience' => 'all',
            'start_at' => now(),
        ]);

        $this->getJson('/api/v1/portal/student/tasks/'.$foreign->id)->assertNotFound();

        Sanctum::actingAs($this->teacher->user, ['school', 'portal:teacher']);
        $this->getJson('/api/v1/portal/student/tasks')->assertForbidden();
    }

    #[Test]
    public function a_guest_cannot_read_student_tasks(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/portal/student/tasks')->assertUnauthorized();
    }

    private function task(string $title, mixed $start, mixed $due, string $audience = 'all'): TeacherTask
    {
        return TeacherTask::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'item_id' => $this->element->uid,
            'item_kind' => 'element',
            'title' => $title,
            'kind' => 'core',
            'audience' => $audience,
            'start_at' => $start,
            'due_at' => $due,
        ]);
    }

    private function gradedSubmission(TeacherTask $task): TeacherSubmission
    {
        $item = TeacherGradingItem::query()->create([
            'institution_id' => $this->school->id,
            'member_id' => $this->teacher->id,
            'course_id' => $this->course->id,
            'lesson_id' => $this->lesson->id,
            'title' => 'نطق',
            'response_types' => ['audio'],
            'grading_mode' => 'criteria',
            'published' => true,
        ]);

        return TeacherSubmission::query()->create([
            'institution_id' => $this->school->id,
            'grading_item_id' => $item->id,
            'learner_id' => $this->student->id,
            'learner_group_id' => $this->group->id,
            'teacher_task_id' => $task->id,
            'type' => 'audio',
            'status' => 'graded',
            'submitted_at' => now()->subDay(),
            'graded_at' => now()->subHours(2),
            'grade' => [
                'verdict' => 'needs_practice',
                'comment_text' => 'أحسنت يا علي',
                'comment_audio_url' => null,
                'next_activity_id' => $this->element->uid,
            ],
        ]);
    }
}
