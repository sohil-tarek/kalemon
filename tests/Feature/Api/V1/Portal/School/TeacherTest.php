<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\LearnerGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TeacherTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $admin;

    private Course $nour;

    private Course $manabet;

    private LearnerGroup $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->school = Institution::factory()->create(['teacher_seats' => 5]);
        $this->admin = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        $this->nour = Course::factory()->create(['name' => 'نور']);
        $this->manabet = Course::factory()->create(['name' => 'منابت']);
        foreach ([$this->nour, $this->manabet] as $course) {
            $this->school->courses()->attach($course->id, ['is_enabled' => true, 'enabled_at' => now()]);
        }
        $this->group = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $this->nour->id, 'name' => 'نور الصف الخامس']);
        Sanctum::actingAs($this->admin->user, ['school', 'portal:school_admin']);
    }

    private function teacher(array $overrides = []): InstitutionMember
    {
        $id = $this->postJson('/api/v1/portal/school/teachers', [
            'full_name' => 'أ. خالد منصور',
            'email' => 'khaled.m@alrowad.edu',
            'password' => 'Kalemon-3101',
            'course_ids' => [$this->nour->id, $this->manabet->id],
            'is_supervisor' => true,
            ...$overrides,
        ])->assertCreated()->json('data.id');

        return InstitutionMember::query()->findOrFail($id);
    }

    #[Test]
    public function the_admin_adds_a_teacher_who_can_log_in(): void
    {
        $this->postJson('/api/v1/portal/school/teachers', [
            'full_name' => 'أ. خالد منصور', 'email' => 'Khaled.M@alrowad.edu', 'password' => 'Kalemon-3101',
            'course_ids' => [$this->nour->id], 'is_supervisor' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'teachers')
            ->assertJsonPath('data.attributes.email', 'khaled.m@alrowad.edu')
            ->assertJsonPath('data.attributes.avatar_initial', 'خ')
            ->assertJsonPath('data.attributes.courses.0.name', 'نور')
            ->assertJsonPath('data.attributes.is_supervisor', true)
            ->assertJsonPath('data.attributes.groups_count', 0)
            ->assertJsonPath('data.attributes.pending_grading_count', 0)
            ->assertJsonPath('data.attributes.source', 'manual')
            ->assertJsonPath('data.attributes.is_new', true)
            ->assertJsonPath('data.attributes.status', 'active')
            ->assertJsonPath('data.meta.can.disable', true);

        $this->postJson('/api/v1/portal/auth/login', ['email' => 'khaled.m@alrowad.edu', 'password' => 'Kalemon-3101'])
            ->assertOk()
            ->assertJsonPath('meta.role', 'teacher');

        $this->postJson('/api/v1/portal/school/teachers', ['full_name' => 'x', 'email' => 'khaled.m@alrowad.edu', 'password' => 'short', 'course_ids' => [Course::factory()->create()->id]])
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/email'])
            ->assertJsonFragment(['pointer' => '/password'])
            ->assertJsonFragment(['pointer' => '/course_ids/0']);
    }

    #[Test]
    public function seats_come_from_the_platform_and_are_read_only_here(): void
    {
        $this->school->update(['teacher_seats' => 1]);
        $this->teacher();

        $this->postJson('/api/v1/portal/school/teachers', ['full_name' => 'ب', 'email' => 'b@x.com', 'password' => 'Kalemon-1111'])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'SEATS_EXCEEDED')
            ->assertJsonPath('meta.type', 'teacher');

        $this->getJson('/api/v1/portal/school/seats?type=teacher')->assertOk()->assertJsonPath('data.attributes', ['used' => 1, 'limit' => 1, 'available' => 0]);
        $this->getJson('/api/v1/portal/school/seats')->assertJsonPath('data.attributes.teacher.limit', 1);
        $this->getJson('/api/v1/portal/school/courses')->assertJsonCount(2, 'data');
    }

    #[Test]
    public function a_teacher_with_groups_cannot_be_disabled_or_deleted(): void
    {
        $teacher = $this->teacher();
        $this->group->teachers()->attach($teacher->id);

        $this->getJson("/api/v1/portal/school/teachers/{$teacher->id}")
            ->assertJsonPath('data.attributes.groups.0.name', 'نور الصف الخامس')
            ->assertJsonPath('data.meta.can.disable', false);

        $this->postJson("/api/v1/portal/school/teachers/{$teacher->id}/disable")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'TEACHER_HAS_GROUPS')
            ->assertJsonPath('meta.groups.0.name', 'نور الصف الخامس');

        $this->deleteJson("/api/v1/portal/school/teachers/{$teacher->id}")->assertStatus(409)->assertJsonPath('errors.0.code', 'TEACHER_HAS_GROUPS');

        $this->group->teachers()->detach($teacher->id);
        $this->postJson("/api/v1/portal/school/teachers/{$teacher->id}/disable")->assertOk()->assertJsonPath('data.attributes.status', 'disabled');
        $this->assertSame(UserStatus::Suspended, $teacher->fresh()->status);

        $this->postJson('/api/v1/portal/auth/login', ['email' => 'khaled.m@alrowad.edu', 'password' => 'Kalemon-3101'])->assertForbidden();
        Sanctum::actingAs($this->admin->user, ['school', 'portal:school_admin']);

        $this->postJson("/api/v1/portal/school/teachers/{$teacher->id}/enable")->assertOk()->assertJsonPath('data.attributes.status', 'active');

        $teacher->user->forceFill(['last_active_at' => now()])->save();
        $this->deleteJson("/api/v1/portal/school/teachers/{$teacher->id}")->assertStatus(409)->assertJsonPath('errors.0.code', 'TEACHER_HAS_LOGGED_IN');

        $fresh = $this->teacher(['email' => 'oops@x.com']);
        $this->deleteJson("/api/v1/portal/school/teachers/{$fresh->id}")->assertNoContent();
        $this->assertNull(User::query()->where('email', 'oops@x.com')->first());
    }

    #[Test]
    public function supervisor_changes_are_audited(): void
    {
        $teacher = $this->teacher(['is_supervisor' => false]);

        $this->patchJson("/api/v1/portal/school/teachers/{$teacher->id}", ['is_supervisor' => true, 'full_name' => 'أ. خالد'])
            ->assertOk()
            ->assertJsonPath('data.attributes.is_supervisor', true)
            ->assertJsonPath('data.attributes.full_name', 'أ. خالد');

        $log = AuditLog::query()->where('action', 'school.teacher_supervisor_changed')->sole();
        $this->assertSame(['before' => false, 'after' => true], $log->metadata);
        $this->assertSame($this->school->id, $log->institution_id);
    }

    #[Test]
    public function list_filters_sorts_and_stats(): void
    {
        $khaled = $this->teacher();
        $nader = $this->teacher(['full_name' => 'أ. نادر فهمي', 'email' => 'nader@x.com', 'is_supervisor' => false]);
        $khaled->update(['pending_grading_count' => 11]);
        $this->group->teachers()->attach($khaled->id);
        $nader->forceFill(['created_at' => now()->subDays(30)])->save();
        InstitutionMember::factory()->create(); // another school

        $this->getJson('/api/v1/portal/school/teachers')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.per_page', 20)->assertJsonPath('meta.current_page', 1);
        $this->getJson('/api/v1/portal/school/teachers?sort=name')->assertJsonPath('data.0.attributes.full_name', 'أ. خالد منصور');
        $this->getJson('/api/v1/portal/school/teachers?sort=-pending_grading_count')->assertJsonPath('data.0.attributes.pending_grading_count', 11);
        $this->getJson('/api/v1/portal/school/teachers?filter[segment]=no_groups')->assertJsonCount(1, 'data')->assertJsonPath('data.0.attributes.full_name', 'أ. نادر فهمي');
        $this->getJson('/api/v1/portal/school/teachers?filter[segment]=supervisors')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/teachers?filter[segment]=pending_grading')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/teachers?filter[added]=week')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/teachers?filter[search]=nader@')->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/portal/school/teachers/stats')
            ->assertOk()
            ->assertJsonPath('data.attributes.total', 2)
            ->assertJsonPath('data.attributes.seats', ['used' => 2, 'limit' => 5, 'available' => 3])
            ->assertJsonPath('data.attributes.no_groups', ['count' => 1, 'sample_names' => ['أ. نادر فهمي']])
            ->assertJsonPath('data.attributes.pending_grading_total', 11)
            ->assertJsonPath('data.attributes.supervisors', 1)
            ->assertJsonPath('data.attributes.added_last_7_days', 1);
    }

    #[Test]
    public function bulk_assign_disable_delete_and_export(): void
    {
        $a = $this->teacher(['email' => 'a@x.com', 'course_ids' => [$this->manabet->id]]);
        $b = $this->teacher(['email' => 'b@x.com']);

        $this->postJson('/api/v1/portal/school/teachers/bulk/assign-group', ['teacher_ids' => [$a->id, 999999], 'group_id' => $this->group->id])
            ->assertOk()
            ->assertJsonPath('meta.succeeded', [$a->id])
            ->assertJsonPath('meta.failed.0.reason', 'not_found');
        $this->assertTrue($a->courses()->whereKey($this->nour->id)->exists(), 'The group course joins the teacher courses.');

        $this->postJson('/api/v1/portal/school/teachers/bulk/disable', ['teacher_ids' => [$a->id, $b->id]])
            ->assertOk()
            ->assertJsonPath('meta.succeeded', [$b->id])
            ->assertJsonPath('meta.failed.0.reason', 'has_groups')
            ->assertJsonPath('meta.failed.0.groups.0.name', 'نور الصف الخامس');

        $this->postJson('/api/v1/portal/school/teachers/bulk/delete', ['teacher_ids' => [$a->id, $b->id]])
            ->assertOk()
            ->assertJsonPath('meta.succeeded', [$b->id])
            ->assertJsonPath('meta.failed.0.reason', 'has_groups');

        $this->postJson('/api/v1/portal/school/teachers/bulk/export', ['teacher_ids' => [$a->id], 'format' => 'csv'])
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8');
    }

    #[Test]
    public function teachers_import_from_a_file(): void
    {
        Storage::fake('local');
        $csv = "الاسم,البريد الإلكتروني,الكورسات,معلم مسؤول\n"
            ."أ. سارة,sara.t@x.com,نور|منابت,نعم\n"
            ."أ. منى,mona.t@x.com,كورس غير موجود,لا\n"
            ."أ. زيد,zaid.t@x.com,,\n";

        $id = $this->post('/api/v1/portal/school/teachers/import/upload', ['file' => UploadedFile::fake()->createWithContent('t.csv', $csv)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.kind', 'teachers')
            ->assertJsonPath('data.attributes.mapping.courses', 2)
            ->assertJsonPath('data.attributes.mapping.is_supervisor', 3)
            ->json('data.id');

        $this->postJson("/api/v1/portal/school/students/import/{$id}/validate")->assertNotFound();

        $this->postJson("/api/v1/portal/school/teachers/import/{$id}/validate")
            ->assertOk()
            ->assertJsonPath('data.attributes.report.valid_count', 2)
            ->assertJsonFragment(['row' => 3, 'field' => 'courses']);

        $this->postJson("/api/v1/portal/school/teachers/import/{$id}/commit")
            ->assertOk()
            ->assertJsonPath('data.attributes.result.created_count', 2)
            ->assertJsonCount(2, 'meta.credentials');

        $sara = User::query()->where('email', 'sara.t@x.com')->firstOrFail()->institutionMemberships()->sole();
        $this->assertTrue($sara->is_supervisor);
        $this->assertSame('csv_import', $sara->source->value);
        $this->assertSame(2, $sara->courses()->count());
    }
}
