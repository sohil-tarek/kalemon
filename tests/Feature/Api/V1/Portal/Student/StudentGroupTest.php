<?php

namespace Tests\Feature\Api\V1\Portal\Student;

use App\Enums\ContentStatus;
use App\Enums\GroupTeacherRole;
use App\Enums\TeachingMode;
use App\Models\Course;
use App\Models\Division;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\TeacherPost;
use App\Models\TeacherSession;
use App\Models\TeacherSessionAttendance;
use App\Models\TeacherTask;
use App\Models\TeacherTaskProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StudentGroupTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private Learner $student;

    private Course $course;

    private Division $level;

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

        $this->level = Division::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'status' => ContentStatus::Published,
            'code' => 'L1',
            'name' => 'المستوى الأول · تعلّم الحروف',
            'sort_order' => 1,
            'is_visible_to_students' => true,
        ]);

        $this->teacher = InstitutionMember::factory()->create([
            'institution_id' => $this->school->id,
            'user_id' => User::factory()->school()->create(['name' => 'هدى سالم'])->id,
        ]);

        $this->group = LearnerGroup::factory()->create([
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'name' => 'بارق L1-أ',
            'promo_code' => 'BQL1A234',
            'teaching_mode' => TeachingMode::InClass,
        ]);
        $this->group->syncDivisions([$this->level->uid]);
        $this->group->teachers()->attach($this->teacher->id, ['role' => GroupTeacherRole::Lead->value]);
        $this->group->learners()->attach($this->student->id);

        Sanctum::actingAs($this->student->user, ['learner', 'portal:student']);
    }

    #[Test]
    public function a_student_reads_the_group_dashboard_the_group_page_needs(): void
    {
        $classmate = Learner::factory()->student($this->school)->create([
            'user_id' => User::factory()->learner()->create()->id,
        ]);
        $this->group->learners()->attach($classmate->id);

        $present = $this->classSession('أصوات من حولنا', now()->subDays(3)->setTime(13, 0), now()->subDays(3)->setTime(13, 45));
        $late = $this->classSession('نادي الأصوات: مراجعة', now()->subDays(7)->setTime(13, 0), now()->subDays(7)->setTime(13, 45));
        $next = $this->classSession('نادي الأصوات: صوت «م»', now()->addDay()->setTime(13, 0), now()->addDay()->setTime(13, 45));

        TeacherSessionAttendance::query()->create([
            'teacher_session_id' => $present->id,
            'learner_id' => $this->student->id,
            'status' => 'present',
        ]);
        TeacherSessionAttendance::query()->create([
            'teacher_session_id' => $late->id,
            'learner_id' => $this->student->id,
            'status' => 'late',
        ]);

        $done = $this->task('مهمة منجزة');
        for ($i = 1; $i <= 5; $i++) {
            $this->task('مهمة '.$i);
        }
        TeacherTaskProgress::query()->create([
            'teacher_task_id' => $done->id,
            'learner_id' => $this->student->id,
            'state' => 'done',
            'completed_at' => now(),
        ]);

        TeacherPost::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'author_member_id' => $this->teacher->id,
            'body' => 'غداً نبدأ صوت «م».',
            'type' => 'announcement',
        ]);
        TeacherPost::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'author_member_id' => $this->teacher->id,
            'body' => 'راجعوا بطاقات كلماتي.',
            'type' => 'reminder',
        ]);

        $this->getJson('/api/v1/portal/student/group')
            ->assertOk()
            ->assertJsonPath('data.type', 'groups')
            ->assertJsonPath('data.id', (string) $this->group->id)
            ->assertJsonPath('data.attributes.name', 'بارق L1-أ')
            ->assertJsonPath('data.attributes.code', 'BQL1A234')
            ->assertJsonPath('data.attributes.course.name', 'بارق')
            ->assertJsonPath('data.attributes.course.code', 'BAREQ')
            ->assertJsonPath('data.attributes.level', 'المستوى الأول · تعلّم الحروف')
            ->assertJsonPath('data.attributes.teacher.name', 'هدى سالم')
            ->assertJsonPath('data.attributes.mode', 'class')
            ->assertJsonPath('data.attributes.mode_label', 'داخل الفصل')
            ->assertJsonPath('data.attributes.student_count', 2)
            ->assertJsonPath('data.attributes.next_session.id', $next->id)
            ->assertJsonPath('data.attributes.next_session.title', 'نادي الأصوات: صوت «م»')
            ->assertJsonPath('data.attributes.attendance.percent', 100)
            ->assertJsonPath('data.attributes.attendance.attended', 2)
            ->assertJsonPath('data.attributes.attendance.total', 2)
            ->assertJsonPath('data.attributes.attendance.counts.present', 1)
            ->assertJsonPath('data.attributes.attendance.counts.late', 1)
            ->assertJsonPath('data.attributes.attendance.counts.early', 0)
            ->assertJsonPath('data.attributes.attendance.counts.excused', 0)
            ->assertJsonPath('data.attributes.attendance.counts.absent', 0)
            ->assertJsonPath('data.attributes.attendance.sessions.0.title', 'أصوات من حولنا')
            ->assertJsonPath('data.attributes.attendance.sessions.0.status', 'present')
            ->assertJsonPath('data.attributes.attendance.sessions.1.title', 'نادي الأصوات: مراجعة')
            ->assertJsonPath('data.attributes.attendance.sessions.1.status', 'late')
            ->assertJsonPath('data.attributes.tasks.done', 1)
            ->assertJsonPath('data.attributes.tasks.total', 6)
            ->assertJsonPath('data.attributes.tasks.percent', 17)
            ->assertJsonPath('data.attributes.posts.0.type', 'reminder')
            ->assertJsonPath('data.attributes.posts.0.body', 'راجعوا بطاقات كلماتي.')
            ->assertJsonPath('data.attributes.posts.1.type', 'announcement')
            ->assertJsonPath('data.attributes.posts.1.body', 'غداً نبدأ صوت «م».')
            ->assertJsonPath('data.attributes.posts.1.author_name', 'هدى سالم');
    }

    #[Test]
    public function a_student_lists_groups_for_the_course_switcher(): void
    {
        $noor = Course::factory()->published()->create(['name' => 'نور', 'code' => 'NOOR']);
        $this->school->courses()->attach($noor->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $other = LearnerGroup::factory()->create([
            'institution_id' => $this->school->id,
            'course_id' => $noor->id,
            'name' => 'نور L1-أ',
            'teaching_mode' => TeachingMode::Hybrid,
        ]);
        $other->learners()->attach($this->student->id);

        $this->getJson('/api/v1/portal/student/groups')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.attributes.name', 'بارق L1-أ')
            ->assertJsonPath('data.0.attributes.course.code', 'BAREQ')
            ->assertJsonPath('data.1.attributes.name', 'نور L1-أ')
            ->assertJsonPath('data.1.attributes.course.code', 'NOOR');

        $this->getJson('/api/v1/portal/student/group?course=noor')
            ->assertOk()
            ->assertJsonPath('data.id', (string) $other->id)
            ->assertJsonPath('data.attributes.name', 'نور L1-أ')
            ->assertJsonPath('data.attributes.mode', 'hybrid');
    }

    #[Test]
    public function a_student_without_a_group_and_an_archived_group_are_not_found(): void
    {
        $this->group->learners()->detach($this->student->id);

        $this->getJson('/api/v1/portal/student/group')->assertNotFound();
        $this->getJson('/api/v1/portal/student/groups')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->group->learners()->attach($this->student->id);
        $this->group->update(['archived_at' => now()]);

        $this->getJson('/api/v1/portal/student/group')->assertNotFound();
    }

    #[Test]
    public function another_students_group_is_hidden_and_a_teacher_cannot_open_the_student_group(): void
    {
        $outsider = Learner::factory()->student($this->school)->create([
            'user_id' => User::factory()->learner()->create()->id,
        ]);
        $foreign = LearnerGroup::factory()->create([
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'name' => 'بارق L1-ب',
        ]);
        $foreign->learners()->attach($outsider->id);

        $this->getJson('/api/v1/portal/student/group?course=bareq')
            ->assertOk()
            ->assertJsonPath('data.id', (string) $this->group->id)
            ->assertJsonMissing(['name' => 'بارق L1-ب']);

        Sanctum::actingAs($this->teacher->user, ['school', 'portal:teacher']);
        $this->getJson('/api/v1/portal/student/group')->assertForbidden();
    }

    #[Test]
    public function a_guest_cannot_read_the_student_group(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/portal/student/group')->assertUnauthorized();
        $this->getJson('/api/v1/portal/student/groups')->assertUnauthorized();
    }

    private function classSession(string $title, mixed $start, mixed $end): TeacherSession
    {
        return TeacherSession::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'title' => $title,
            'start_at' => $start,
            'end_at' => $end,
            'mode' => 'onsite',
        ]);
    }

    private function task(string $title): TeacherTask
    {
        return TeacherTask::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'item_id' => 'el-'.$title,
            'item_kind' => 'element',
            'title' => $title,
            'kind' => 'core',
            'audience' => 'all',
            'start_at' => now()->subDay(),
        ]);
    }
}
