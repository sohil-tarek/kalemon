<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Enums\GroupTeacherRole;
use App\Enums\TeachingMode;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class GroupTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private Course $bareq;

    private Course $noor;

    private InstitutionMember $sami;

    private InstitutionMember $nader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'ar');
        $this->school = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        $this->bareq = Course::factory()->create(['name' => 'بارق']);
        $this->noor = Course::factory()->create(['name' => 'نور']);
        foreach ([$this->bareq, $this->noor] as $course) {
            $this->school->courses()->attach($course->id, ['is_enabled' => true, 'enabled_at' => now()]);
        }
        $this->sami = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        $this->nader = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);
    }

    private function group(array $overrides = []): LearnerGroup
    {
        $id = $this->postJson('/api/v1/portal/school/groups', [
            'course_id' => $this->bareq->id,
            'name' => 'بارق L2-ج',
            'learning_mode' => 'class',
            'lead_teacher_id' => $this->sami->id,
            ...$overrides,
        ])->assertCreated()->json('data.id');

        return LearnerGroup::query()->findOrFail($id);
    }

    private function student(): Learner
    {
        return Learner::factory()->student($this->school)->create();
    }

    #[Test]
    public function creating_moves_students_from_their_other_group_of_the_same_course(): void
    {
        $marta = $this->student();
        $jana = $this->student();
        $old = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $this->bareq->id, 'name' => 'بارق L2-ب']);
        $noorGroup = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $this->noor->id, 'name' => 'نور الصف الخامس']);
        $old->learners()->attach($marta->id);
        $noorGroup->learners()->attach($jana->id);

        $this->getJson("/api/v1/portal/school/students?minimal=1&course={$this->bareq->id}")
            ->assertOk()
            ->assertJsonFragment(['current_group_in_course' => ['id' => $old->id, 'name' => 'بارق L2-ب']]);

        $this->postJson('/api/v1/portal/school/groups', [
            'course_id' => $this->bareq->id, 'name' => 'بارق L2-ج', 'learning_mode' => 'class',
            'lead_teacher_id' => $this->sami->id, 'assistant_teacher_id' => $this->nader->id,
            'student_ids' => [$marta->id, $jana->id],
        ])
            ->assertCreated()
            ->assertJsonPath('data.attributes.course.name', 'بارق')
            ->assertJsonPath('data.attributes.lead_teacher.id', $this->sami->id)
            ->assertJsonPath('data.attributes.assistant_teacher.id', $this->nader->id)
            ->assertJsonPath('data.attributes.students_count', 2)
            ->assertJsonPath('data.attributes.status', 'active')
            ->assertJsonPath('meta.added', 2)
            ->assertJsonPath('meta.moved', [['student_id' => $marta->id, 'from_group_id' => $old->id]]);

        $this->assertSame(0, $old->learners()->count());
        $this->assertSame(1, $noorGroup->learners()->count(), 'Another course keeps its group.');
        $this->assertTrue(AuditLog::query()->where('action', 'school.group_students_added')->exists());
    }

    #[Test]
    public function the_lead_teacher_is_required_at_creation_and_can_be_removed_later(): void
    {
        $this->postJson('/api/v1/portal/school/groups', ['course_id' => $this->bareq->id, 'name' => 'x', 'learning_mode' => 'self'])
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/lead_teacher_id']);

        $disabled = InstitutionMember::factory()->create(['institution_id' => $this->school->id, 'status' => UserStatus::Suspended]);
        $this->postJson('/api/v1/portal/school/groups', ['course_id' => $this->bareq->id, 'name' => 'x', 'learning_mode' => 'self', 'lead_teacher_id' => $disabled->id])
            ->assertStatus(422);

        $group = $this->group();
        $group->learners()->attach($this->student()->id);

        // The teachers page refuses to disable Sami while he has the group…
        $this->postJson("/api/v1/portal/school/teachers/{$this->sami->id}/disable")->assertStatus(409);

        // …so the group's teacher is removed first: the group stays, with its students.
        $this->patchJson("/api/v1/portal/school/groups/{$group->id}", ['lead_teacher_id' => null])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'needs_teacher')
            ->assertJsonPath('data.attributes.students_count', 1);

        $this->postJson("/api/v1/portal/school/teachers/{$this->sami->id}/disable")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'school.group_teacher_changed']);
    }

    #[Test]
    public function archive_and_delete_leave_the_students_without_a_group(): void
    {
        $group = $this->group();
        $student = $this->student();
        $group->learners()->attach($student->id);

        $this->postJson("/api/v1/portal/school/groups/{$group->id}/archive")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'archived')
            ->assertJsonPath('data.attributes.students_count', 0)
            ->assertJsonPath('data.meta.can.unarchive', true);

        $this->patchJson("/api/v1/portal/school/groups/{$group->id}", ['name' => 'y'])->assertStatus(409)->assertJsonPath('errors.0.code', 'GROUP_ARCHIVED');
        $this->getJson('/api/v1/portal/school/groups')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/portal/school/groups?filter[status]=archived')->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/portal/school/teachers/{$this->sami->id}/disable")->assertOk(); // archived groups do not block

        $this->postJson("/api/v1/portal/school/groups/{$group->id}/unarchive")->assertOk()->assertJsonPath('data.attributes.status', 'active');

        $other = $this->group(['name' => 'بارق L3', 'lead_teacher_id' => $this->nader->id]);
        $other->learners()->attach($student->id);
        $this->deleteJson("/api/v1/portal/school/groups/{$other->id}")->assertNoContent();
        $this->assertModelMissing($other);
        $this->assertModelExists($student);
        $this->assertSame(0, $student->groups()->count());
    }

    #[Test]
    public function temporary_groups_are_archived_after_their_end_date(): void
    {
        $this->postJson('/api/v1/portal/school/groups', ['course_id' => $this->noor->id, 'name' => 'مؤقتة', 'learning_mode' => 'self', 'lead_teacher_id' => $this->sami->id, 'duration_type' => 'temporary'])
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/expires_at']);

        $group = $this->group(['name' => 'مؤقتة', 'duration_type' => 'temporary', 'expires_at' => now()->addDays(5)->toDateString()]);
        $group->learners()->attach($this->student()->id);

        $this->travel(6)->days();
        $this->artisan('groups:archive-expired')->assertSuccessful();

        $this->assertNotNull($group->fresh()->archived_at);
        $this->assertSame(0, $group->learners()->count());
        $this->postJson("/api/v1/portal/school/groups/{$group->id}/unarchive")->assertStatus(409)->assertJsonPath('errors.0.code', 'GROUP_EXPIRED');
        $this->postJson("/api/v1/portal/school/groups/{$group->id}/unarchive", ['duration_type' => 'permanent'])->assertOk();
    }

    #[Test]
    public function list_filters_stats_and_bulk(): void
    {
        $a = $this->group(['name' => 'بارق L1-أ']);
        $b = $this->group(['name' => 'نور ذاتي · مجموعة أ', 'course_id' => $this->noor->id, 'learning_mode' => 'self', 'lead_teacher_id' => $this->nader->id]);
        $c = $this->group(['name' => 'بارق مؤقتة', 'duration_type' => 'temporary', 'expires_at' => now()->addMonth()->toDateString()]);
        $a->learners()->attach([$this->student()->id, $this->student()->id]);
        $this->patchJson("/api/v1/portal/school/groups/{$b->id}", ['lead_teacher_id' => null])->assertOk();
        $archived = $this->group(['name' => 'قديمة']);
        $this->postJson("/api/v1/portal/school/groups/{$archived->id}/archive")->assertOk();

        $this->getJson('/api/v1/portal/school/groups')->assertJsonCount(3, 'data')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 20);
        $this->getJson('/api/v1/portal/school/groups?filter[status]=needs_teacher')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/groups?filter[status]=temporary')->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/portal/school/groups?filter[course]={$this->noor->id}")->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/groups?filter[teacher]=none')->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/portal/school/groups?filter[teacher]={$this->sami->id}")->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/portal/school/groups?filter[mode]=self')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/groups?sort=-students_count')->assertJsonPath('data.0.attributes.name', 'بارق L1-أ');
        $this->getJson('/api/v1/portal/school/teachers?minimal=1')->assertJsonCount(2, 'data');

        $this->getJson('/api/v1/portal/school/groups/stats')
            ->assertOk()
            ->assertJsonPath('data.attributes.active', 3)
            ->assertJsonPath('data.attributes.temporary', 1)
            ->assertJsonPath('data.attributes.students_total', 2)
            ->assertJsonPath('data.attributes.students_avg_per_group', 1)
            ->assertJsonPath('data.attributes.needs_teacher', ['count' => 1, 'sample_names' => ['نور ذاتي · مجموعة أ']])
            ->assertJsonPath('data.attributes.archived', 1);

        $this->getJson("/api/v1/portal/school/groups/{$a->id}")->assertJsonCount(2, 'meta.students');
        $this->getJson("/api/v1/portal/school/groups/{$a->id}/students")->assertJsonPath('meta.total', 2);

        $this->postJson('/api/v1/portal/school/groups/bulk/assign-teacher', ['group_ids' => [$b->id, $archived->id], 'teacher_id' => $this->sami->id])
            ->assertOk()
            ->assertJsonPath('meta.succeeded', [$b->id])
            ->assertJsonPath('meta.failed.0.reason', 'archived');
        $this->assertSame(GroupTeacherRole::Lead->value, $b->teachers()->sole()->pivot->role);

        $this->postJson('/api/v1/portal/school/groups/bulk/export', ['group_ids' => [$a->id, $b->id], 'format' => 'csv'])->assertOk();
        $this->postJson('/api/v1/portal/school/groups/bulk/archive', ['group_ids' => [$c->id]])->assertJsonPath('meta.succeeded', [$c->id]);
        $this->postJson('/api/v1/portal/school/groups/bulk/delete', ['group_ids' => [$c->id, 999999]])
            ->assertJsonPath('meta.succeeded', [$c->id])
            ->assertJsonPath('meta.failed.0.reason', 'not_found');
    }

    #[Test]
    public function the_teachers_page_assigns_through_the_same_service(): void
    {
        $group = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $this->noor->id, 'teaching_mode' => TeachingMode::Hybrid]);

        $this->postJson('/api/v1/portal/school/teachers/bulk/assign-group', ['teacher_ids' => [$this->sami->id, $this->nader->id], 'group_id' => $group->id])
            ->assertOk()
            ->assertJsonPath('meta.succeeded', [$this->sami->id])
            ->assertJsonPath('meta.failed.0.reason', 'one_per_role');

        $this->postJson('/api/v1/portal/school/teachers/bulk/assign-group', ['teacher_ids' => [$this->nader->id], 'group_id' => $group->id, 'role' => 'assistant'])
            ->assertJsonPath('meta.succeeded', [$this->nader->id]);

        $this->getJson("/api/v1/portal/school/groups/{$group->id}")
            ->assertJsonPath('data.attributes.lead_teacher.id', $this->sami->id)
            ->assertJsonPath('data.attributes.assistant_teacher.id', $this->nader->id);
    }
}
