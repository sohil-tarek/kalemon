<?php

namespace Tests\Feature\Api\V1\Portal\Teacher;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Models\Axis;
use App\Models\Badge;
use App\Models\Course;
use App\Models\Division;
use App\Models\Exam;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TeacherModuleTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $teacher;

    private InstitutionMember $otherTeacher;

    private Course $course;

    private LearnerGroup $group;

    private Learner $student;

    private LessonElement $element;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'ar');
        $this->school = Institution::factory()->create(['certificate_issue_policy' => 'teacher_free']);
        $this->teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        $this->otherTeacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        $this->course = Course::factory()->published()->create(['name' => 'بارق']);
        $version = $this->course->publishedVersion;
        $division = Division::factory()->create(['course_version_id' => $version->id, 'name' => 'المستوى الثاني', 'sort_order' => 1]);
        $unit = Unit::factory()->create(['course_version_id' => $version->id, 'division_id' => $division->id, 'title' => 'أسرتي']);
        $lesson = Lesson::factory()->create(['course_version_id' => $version->id, 'unit_id' => $unit->id, 'title' => 'مفردات الأسرة']);
        $this->element = LessonElement::factory()->create([
            'course_version_id' => $version->id,
            'lesson_id' => $lesson->id,
            'title' => 'تدرب: اقرأ الكلمة',
        ]);
        Axis::factory()->create(['course_id' => $this->course->id, 'code' => 'L', 'name' => 'الاستماع']);

        $this->group = LearnerGroup::factory()->create([
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'name' => 'بارق L2-أ',
        ]);
        $this->group->teachers()->attach($this->teacher->id, ['role' => 'lead']);
        $this->student = Learner::factory()->student($this->school)->create(['name' => 'عائشة يونس']);
        $this->group->learners()->attach($this->student->id);

        $this->asTeacher();
    }

    private function asTeacher(?InstitutionMember $member = null): void
    {
        Sanctum::actingAs(($member ?? $this->teacher)->user, ['school', 'portal:teacher']);
    }

    #[Test]
    public function a_teacher_sees_only_their_groups_and_the_dashboard(): void
    {
        $foreign = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $this->course->id]);
        $foreign->teachers()->attach($this->otherTeacher->id, ['role' => 'lead']);

        $this->getJson('/api/v1/portal/teacher/groups')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.name', 'بارق L2-أ')
            ->assertJsonPath('data.0.attributes.code', $this->group->promo_code);

        $this->getJson('/api/v1/portal/teacher/groups/stats')
            ->assertOk()
            ->assertJsonPath('data.attributes.groups_count', 1)
            ->assertJsonPath('data.attributes.students_count', 1);

        $this->getJson('/api/v1/portal/teacher/groups/'.$foreign->id)->assertNotFound();

        $this->getJson('/api/v1/portal/teacher/dashboard')
            ->assertOk()
            ->assertJsonPath('data.attributes.groups_count', 1)
            ->assertJsonPath('data.attributes.greeting_name', $this->teacher->user->name);

        $this->getJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/students')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.name', 'عائشة يونس');

        $this->getJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/curriculum')
            ->assertOk()
            ->assertJsonPath('data.attributes.levels.0.units.0.lessons.0.items.0.id', $this->element->uid);

        $this->getJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/skill-map')
            ->assertOk()
            ->assertJsonPath('data.attributes.students.0.skills.listening', 'not_started');
    }

    #[Test]
    public function a_teacher_can_assign_reschedule_and_delete_a_task(): void
    {
        $created = $this->postJson('/api/v1/portal/teacher/tasks', [
            'group_id' => $this->group->id,
            'kind' => 'core',
            'audience' => 'all',
            'item_ids' => [$this->element->uid],
            'start_at' => '2026-12-22T08:00:00Z',
        ])->assertCreated()->assertJsonPath('meta.created', 1);

        $taskId = $created->json('data.0.id');

        $this->getJson('/api/v1/portal/teacher/tasks?from=2026-12-21&to=2026-12-23')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.title', 'تدرب: اقرأ الكلمة');

        $this->patchJson('/api/v1/portal/teacher/tasks/'.$taskId, [
            'start_at' => '2026-12-24T08:00:00Z',
        ])->assertOk()->assertJsonPath('data.attributes.start_at', '2026-12-24T08:00:00+00:00');

        $this->getJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/task-report?from=2026-12-24&to=2026-12-24')
            ->assertOk()
            ->assertJsonPath('data.attributes.rows.0.cells.0.state', 'not_started');

        $this->deleteJson('/api/v1/portal/teacher/tasks/'.$taskId)->assertNoContent();
        $this->getJson('/api/v1/portal/teacher/tasks')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function a_teacher_can_create_edit_join_and_delete_a_session(): void
    {
        $id = $this->postJson('/api/v1/portal/teacher/sessions', [
            'group_id' => $this->group->id,
            'title' => 'القراءة الجهرية',
            'start_at' => now()->addHour()->toIso8601String(),
            'end_at' => now()->addHours(2)->toIso8601String(),
            'mode' => 'virtual',
            'recorded' => true,
        ])->assertCreated()->json('data.id');

        $this->patchJson('/api/v1/portal/teacher/sessions/'.$id, ['title' => 'القراءة'])
            ->assertOk()
            ->assertJsonPath('data.attributes.title', 'القراءة');

        config([
            'kalemon.bbb.url' => 'https://vc.example.test/bigbluebutton/',
            'kalemon.bbb.secret' => 'test-secret',
        ]);
        Http::fake([
            'https://vc.example.test/bigbluebutton/api/create*' => Http::response(
                '<response><returncode>SUCCESS</returncode></response>',
                200,
            ),
        ]);

        $this->postJson('/api/v1/portal/teacher/sessions/'.$id.'/join')
            ->assertOk()
            ->assertJsonPath('data.attributes.join_url', fn ($url) => is_string($url) && str_contains($url, '/bigbluebutton/api/join?'));

        $this->getJson('/api/v1/portal/teacher/sessions/'.$id.'/attendance')->assertOk();

        $this->deleteJson('/api/v1/portal/teacher/sessions/'.$id)->assertNoContent();
    }

    #[Test]
    public function a_teacher_can_publish_edit_and_delete_a_post(): void
    {
        $id = $this->postJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/posts', [
            'body' => 'تذكير بواجب اليوم',
            'type' => 'reminder',
            'to_guardians' => true,
        ])->assertCreated()->json('data.id');

        $this->getJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/posts')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.body', 'تذكير بواجب اليوم');

        $this->patchJson('/api/v1/portal/teacher/posts/'.$id, ['body' => 'تذكير محدّث'])
            ->assertOk()
            ->assertJsonPath('data.attributes.body', 'تذكير محدّث');

        $this->getJson('/api/v1/portal/teacher/posts/'.$id.'/readers')->assertOk();
        $this->deleteJson('/api/v1/portal/teacher/posts/'.$id)->assertNoContent();
    }

    #[Test]
    public function a_teacher_can_grant_and_revoke_a_badge_until_tomorrow(): void
    {
        $badge = Badge::factory()->create(['status' => 'active', 'name_ar' => 'مثابر']);

        $grantId = $this->postJson('/api/v1/portal/teacher/badge-grants', [
            'badge_id' => 'p'.$badge->id,
            'student_id' => $this->student->id,
            'reason' => 'أعاد التدريب حتى أتقنه',
        ])->assertCreated()->json('data.id');

        $this->getJson('/api/v1/portal/teacher/badge-grants')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.reason', 'أعاد التدريب حتى أتقنه')
            ->assertJsonPath('data.0.attributes.can_revoke', true);

        $this->deleteJson('/api/v1/portal/teacher/badge-grants/'.$grantId)->assertNoContent();
        $this->getJson('/api/v1/portal/teacher/badge-grants')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function a_teacher_can_message_a_student_and_read_the_thread(): void
    {
        $threadId = $this->postJson('/api/v1/portal/teacher/messages', [
            'recipient_type' => 'student',
            'recipient_id' => $this->student->id,
            'subject' => 'متابعة',
            'body' => 'أحسنت في القراءة',
            'request_read_receipt' => true,
        ])->assertCreated()->json('data.id');

        $this->getJson('/api/v1/portal/teacher/threads')
            ->assertOk()
            ->assertJsonPath('data.0.id', (string) $threadId);

        $this->postJson('/api/v1/portal/teacher/threads/'.$threadId.'/messages', ['body' => 'واصل'])
            ->assertCreated();

        $this->getJson('/api/v1/portal/teacher/threads/'.$threadId.'/messages')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->postJson('/api/v1/portal/teacher/threads/'.$threadId.'/read')->assertOk();
        $this->getJson('/api/v1/portal/teacher/recipients?type=student')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.name', 'عائشة يونس');
    }

    #[Test]
    public function a_teacher_can_read_a_student_profile_and_invite_a_guardian(): void
    {
        $this->getJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/students/'.$this->student->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'عائشة يونس');

        $this->getJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/students/'.$this->student->id.'/reports')->assertOk();
        $this->getJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/students/'.$this->student->id.'/tasks')->assertOk();
        $this->getJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/students/'.$this->student->id.'/attendance')->assertOk();
        $this->getJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/students/'.$this->student->id.'/audit')->assertOk();

        $this->postJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/students/'.$this->student->id.'/guardian-invite')
            ->assertCreated()
            ->assertJsonPath('meta.code', fn ($code) => is_string($code) && $code !== '');
    }

    #[Test]
    public function notifications_can_be_listed_and_marked_read(): void
    {
        $this->teacher->user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'teacher',
            'data' => ['type' => 'message', 'title' => 'رسالة جديدة', 'body' => 'وصلت رسالة', 'link' => '/teacher/messages'],
        ]);

        $id = $this->getJson('/api/v1/portal/teacher/notifications')
            ->assertOk()
            ->json('data.0.id');

        $this->postJson('/api/v1/portal/teacher/notifications/'.$id.'/read')->assertOk();
        $this->postJson('/api/v1/portal/teacher/notifications/read-all')->assertOk();
        $this->getJson('/api/v1/portal/teacher/notifications?filter=unread')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    #[Test]
    public function a_school_admin_cannot_use_the_teacher_routes(): void
    {
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/teacher/groups')->assertForbidden();
    }

    #[Test]
    public function another_teacher_cannot_change_this_teachers_task(): void
    {
        $taskId = $this->postJson('/api/v1/portal/teacher/tasks', [
            'group_id' => $this->group->id,
            'kind' => 'core',
            'audience' => 'all',
            'item_ids' => [$this->element->uid],
            'start_at' => '2026-12-22T08:00:00Z',
        ])->assertCreated()->json('data.0.id');

        $this->asTeacher($this->otherTeacher);
        $this->patchJson('/api/v1/portal/teacher/tasks/'.$taskId, ['start_at' => '2026-12-25T08:00:00Z'])->assertNotFound();
    }

    #[Test]
    public function group_curriculum_returns_published_division_and_unit_exams(): void
    {
        $division = Division::query()->where('course_version_id', $this->course->published_version_id)->firstOrFail();
        $unit = Unit::query()->where('division_id', $division->id)->firstOrFail();
        $otherUnit = Unit::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'division_id' => $division->id,
            'status' => ContentStatus::Published,
            'sort_order' => 2,
        ]);

        $divisionExam = Exam::factory()->create([
            'course_id' => $this->course->id,
            'title' => 'اختبار المستوى',
            'scope' => ExamScope::Division,
            'division_uid' => $division->uid,
            'status' => ContentStatus::Published,
        ]);
        $unitExam = Exam::factory()->create([
            'course_id' => $this->course->id,
            'title' => 'اختبار الوحدة',
            'scope' => ExamScope::Unit,
            'division_uid' => $division->uid,
            'unit_uid' => $unit->uid,
            'status' => ContentStatus::Published,
        ]);
        Exam::factory()->create([
            'course_id' => $this->course->id,
            'scope' => ExamScope::Unit,
            'division_uid' => $division->uid,
            'unit_uid' => $otherUnit->uid,
            'status' => ContentStatus::Draft,
        ]);

        $this->getJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/curriculum')
            ->assertOk()
            ->assertJsonPath('data.attributes.levels.0.level_test.id', 'exam:'.$divisionExam->id)
            ->assertJsonPath('data.attributes.levels.0.exam.id', $divisionExam->id)
            ->assertJsonPath('data.attributes.levels.0.exam.scope', 'division')
            ->assertJsonPath('data.attributes.levels.0.units.0.unit_test.id', 'exam:'.$unitExam->id)
            ->assertJsonPath('data.attributes.levels.0.units.0.exam.id', $unitExam->id)
            ->assertJsonPath('data.attributes.levels.0.units.0.exam.scope', 'unit')
            ->assertJsonPath('data.attributes.levels.0.units.1.exam', null);
    }
}
