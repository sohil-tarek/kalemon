<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Enums\InstitutionRole;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StaffTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $principal;

    private Course $bareq;

    protected function setUp(): void
    {
        parent::setUp();

        $this->school = Institution::factory()->create(['staff_seats' => 5]);
        $this->principal = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        $this->bareq = Course::factory()->create(['name' => 'بارق']);
        $this->school->courses()->attach($this->bareq->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $this->withHeader('Accept-Language', 'ar');
        $this->asPrincipal();
    }

    private function asPrincipal(): void
    {
        Sanctum::actingAs($this->principal->user, ['school', 'portal:school_admin']);
    }

    private function as(InstitutionMember $member): void
    {
        Sanctum::actingAs($member->user, ['school', 'portal:staff']);
    }

    private function staff(array $overrides = []): InstitutionMember
    {
        $id = $this->postJson('/api/v1/portal/school/staff', [
            'full_name' => 'د. عادل النجار',
            'email' => 'adel.n@alrowad.edu',
            'password' => 'Kalemon-1303',
            'role' => 'academic_supervisor',
            'scope' => ['type' => 'courses', 'values' => [$this->bareq->id]],
            ...$overrides,
        ])->assertCreated()->json('data.id');

        return InstitutionMember::query()->findOrFail($id);
    }

    #[Test]
    public function the_principal_adds_staff_who_log_in_to_the_school_dashboard(): void
    {
        $this->postJson('/api/v1/portal/school/staff', [
            'full_name' => 'د. عادل النجار', 'email' => 'adel.n@alrowad.edu', 'password' => 'Kalemon-1303',
            'role' => 'academic_supervisor', 'scope' => ['type' => 'courses', 'values' => [$this->bareq->id]],
        ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'staff')
            ->assertJsonPath('data.attributes.avatar_initial', 'ع')
            ->assertJsonPath('data.attributes.role', 'academic_supervisor')
            ->assertJsonPath('data.attributes.scope.type', 'courses')
            ->assertJsonPath('data.attributes.scope.label', 'منهج بارق')
            ->assertJsonPath('data.attributes.delegated_permissions', [])
            ->assertJsonPath('data.attributes.has_all_permissions', false)
            ->assertJsonPath('data.attributes.status', 'never_logged_in')
            ->assertJsonPath('data.attributes.source', 'manual');

        $log = AuditLog::query()->where('action', 'school.staff_created')->sole();
        $this->assertSame('academic_supervisor', $log->metadata['role']);
        $this->assertSame($this->school->id, $log->institution_id);

        $token = $this->postJson('/api/v1/portal/auth/login', ['email' => 'adel.n@alrowad.edu', 'password' => 'Kalemon-1303'])
            ->assertOk()
            ->assertJsonPath('meta.role', 'staff')
            ->assertJsonPath('meta.roles.0.staff_role', 'academic_supervisor')
            ->json('meta.token');

        // A staff member sees the lists but cannot add anyone without a delegation.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/portal/school/staff')->assertOk();
        $this->withToken($token)->postJson('/api/v1/portal/school/students', [])->assertForbidden();
    }

    #[Test]
    public function permissions_and_the_principal_role_are_never_given_here(): void
    {
        $this->postJson('/api/v1/portal/school/staff', ['full_name' => 'x', 'email' => 'x@x.com', 'password' => 'Kalemon-1111', 'role' => 'principal'])
            ->assertForbidden()
            ->assertJsonPath('errors.0.code', 'STAFF_MANAGED_BY_PLATFORM');

        $this->postJson('/api/v1/portal/school/staff', ['full_name' => 'x', 'email' => 'x@x.com', 'password' => 'Kalemon-1111', 'role' => 'coordinator', 'has_all_permissions' => true, 'delegated_permissions' => ['imports']])
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/has_all_permissions'])
            ->assertJsonFragment(['pointer' => '/delegated_permissions']);

        $this->postJson('/api/v1/portal/school/staff', ['full_name' => 'x', 'email' => 'x@x.com', 'password' => 'Kalemon-1111', 'role' => 'coordinator', 'scope' => ['type' => 'grades', 'values' => [13]]])
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/scope']);
    }

    #[Test]
    public function the_principal_account_is_untouchable_from_the_portal(): void
    {
        $coordinator = $this->staff(['role' => 'coordinator', 'email' => 'c@x.com']);
        $coordinator->update(['delegated_permissions' => ['manage_staff']]);
        $this->as($coordinator);

        foreach ([
            ['patchJson', "/api/v1/portal/school/staff/{$this->principal->id}", ['full_name' => 'x']],
            ['postJson', "/api/v1/portal/school/staff/{$this->principal->id}/disable", []],
            ['deleteJson', "/api/v1/portal/school/staff/{$this->principal->id}", []],
        ] as [$method, $url, $body]) {
            $this->{$method}($url, $body)->assertForbidden()->assertJsonPath('errors.0.code', 'STAFF_MANAGED_BY_PLATFORM');
        }

        $this->getJson("/api/v1/portal/school/staff/{$this->principal->id}")
            ->assertJsonPath('data.attributes.role', 'principal')
            ->assertJsonPath('data.attributes.source', 'platform_panel')
            ->assertJsonPath('data.attributes.has_all_permissions', true)
            ->assertJsonPath('data.meta.can.disable', false)
            ->assertJsonPath('data.meta.managed_by_platform', true);
    }

    #[Test]
    public function no_escalation_and_no_acting_on_yourself(): void
    {
        $supervisor = $this->staff(['role' => 'stage_supervisor', 'email' => 's@x.com']);
        $supervisor->update(['delegated_permissions' => ['manage_staff']]);
        $coordinator = $this->staff(['role' => 'coordinator', 'email' => 'c@x.com']);
        $this->as($supervisor);

        $this->postJson('/api/v1/portal/school/staff', ['full_name' => 'x', 'email' => 'x@x.com', 'password' => 'Kalemon-1111', 'role' => 'coordinator'])
            ->assertForbidden()
            ->assertJsonPath('errors.0.code', 'ROLE_ESCALATION');
        $this->postJson("/api/v1/portal/school/staff/{$coordinator->id}/disable")->assertForbidden()->assertJsonPath('errors.0.code', 'ROLE_ESCALATION');
        $this->postJson("/api/v1/portal/school/staff/{$supervisor->id}/disable")->assertStatus(409)->assertJsonPath('errors.0.code', 'CANNOT_ACT_ON_SELF');
        $this->patchJson("/api/v1/portal/school/staff/{$supervisor->id}", ['role' => 'administrator'])->assertStatus(409)->assertJsonPath('errors.0.code', 'CANNOT_ACT_ON_SELF');

        $this->postJson('/api/v1/portal/school/staff', ['full_name' => 'إداري', 'email' => 'a@x.com', 'password' => 'Kalemon-1111', 'role' => 'administrator'])->assertCreated();
    }

    #[Test]
    public function the_last_account_with_all_permissions_stays(): void
    {
        $a = $this->staff(['role' => 'coordinator', 'email' => 'a@x.com']);
        $b = $this->staff(['role' => 'coordinator', 'email' => 'b@x.com']);
        $actor = $this->staff(['role' => 'coordinator', 'email' => 'actor@x.com']);
        $a->update(['has_all_permissions' => true]);
        $b->update(['has_all_permissions' => true]);
        $actor->update(['delegated_permissions' => ['manage_staff']]);
        $this->principal->update(['status' => UserStatus::Suspended]);
        $this->as($actor);

        $this->postJson("/api/v1/portal/school/staff/{$a->id}/disable")->assertOk();
        $this->getJson("/api/v1/portal/school/staff/{$b->id}")->assertJsonPath('data.meta.can.disable', false);
        $this->postJson("/api/v1/portal/school/staff/{$b->id}/disable")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'LAST_FULL_PERMISSIONS');
        $this->deleteJson("/api/v1/portal/school/staff/{$b->id}")->assertStatus(409)->assertJsonPath('errors.0.code', 'LAST_FULL_PERMISSIONS');
    }

    #[Test]
    public function update_audits_role_and_scope_with_before_and_after(): void
    {
        $staff = $this->staff();

        $this->patchJson("/api/v1/portal/school/staff/{$staff->id}", ['role' => 'stage_supervisor', 'scope' => ['type' => 'grades', 'values' => [6, 4, 5]]])
            ->assertOk()
            ->assertJsonPath('data.attributes.role', 'stage_supervisor')
            ->assertJsonPath('data.attributes.scope.values', [4, 5, 6])
            ->assertJsonPath('data.attributes.scope.label', 'الصفوف 4-6');

        $role = AuditLog::query()->where('action', 'school.staff_role_changed')->sole();
        $this->assertSame(['before' => 'academic_supervisor', 'after' => 'stage_supervisor'], $role->metadata);
        $this->assertSame('منهج بارق', AuditLog::query()->where('action', 'school.staff_scope_changed')->sole()->metadata['before']['label']);
    }

    #[Test]
    public function delete_and_disable_rules_and_seats(): void
    {
        $this->school->update(['staff_seats' => 1]);
        $staff = $this->staff();

        $this->postJson('/api/v1/portal/school/staff', ['full_name' => 'x', 'email' => 'x@x.com', 'password' => 'Kalemon-1111', 'role' => 'administrator'])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'SEATS_EXCEEDED')
            ->assertJsonPath('meta.type', 'staff');

        $staff->user->forceFill(['last_active_at' => now()])->save();
        $this->deleteJson("/api/v1/portal/school/staff/{$staff->id}")->assertStatus(409)->assertJsonPath('errors.0.code', 'STAFF_HAS_LOGGED_IN');

        $this->postJson("/api/v1/portal/school/staff/{$staff->id}/disable")->assertOk()->assertJsonPath('data.attributes.status', 'disabled');
        $this->postJson('/api/v1/portal/auth/login', ['email' => 'adel.n@alrowad.edu', 'password' => 'Kalemon-1303'])->assertForbidden();
        $this->asPrincipal();
        $this->postJson("/api/v1/portal/school/staff/{$staff->id}/enable")->assertOk()->assertJsonPath('data.attributes.status', 'active');
    }

    #[Test]
    public function list_stats_and_bulk(): void
    {
        $a = $this->staff(['email' => 'a@x.com', 'full_name' => 'أ. أحمد', 'role' => 'coordinator']);
        $b = $this->staff(['email' => 'b@x.com', 'full_name' => 'أ. بسمة', 'role' => 'administrator']);
        $a->user->forceFill(['last_active_at' => now()])->save();
        $this->principal->user->forceFill(['last_active_at' => now()])->save();

        $this->getJson('/api/v1/portal/school/staff')->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 10)->assertJsonPath('meta.current_page', 1);
        $this->getJson('/api/v1/portal/school/staff?sort=role')->assertJsonPath('data.0.attributes.role', 'principal')->assertJsonPath('data.1.attributes.role', 'coordinator');
        $this->getJson('/api/v1/portal/school/staff?filter[search]=إداري')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/portal/school/staff?filter[segment]=never')->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/portal/school/staff/stats')
            ->assertOk()
            ->assertJsonPath('data.attributes.total', 3)
            ->assertJsonPath('data.attributes.distinct_roles', 3)
            ->assertJsonPath('data.attributes.full_permissions', 1)
            ->assertJsonPath('data.attributes.full_permission_names', [$this->principal->user->name])
            ->assertJsonPath('data.attributes.seats.used', 2);

        $this->postJson('/api/v1/portal/school/staff/bulk/change-scope', ['staff_ids' => [$a->id, $this->principal->id], 'scope' => ['type' => 'stage', 'values' => ['middle']]])
            ->assertOk()
            ->assertJsonPath('meta.succeeded', [$a->id])
            ->assertJsonPath('meta.failed.0.reason', 'managed_by_platform');
        $this->assertSame('المرحلة المتوسطة', $this->getJson("/api/v1/portal/school/staff/{$a->id}")->json('data.attributes.scope.label'));

        $this->postJson('/api/v1/portal/school/staff/bulk/disable', ['staff_ids' => [$a->id, $b->id]])->assertJsonPath('meta.succeeded', [$a->id, $b->id]);
        $this->postJson('/api/v1/portal/school/staff/bulk/enable', ['staff_ids' => [$a->id]])->assertJsonPath('meta.succeeded', [$a->id]);
        $this->postJson('/api/v1/portal/school/staff/bulk/delete', ['staff_ids' => [$a->id, $b->id]])
            ->assertJsonPath('meta.succeeded', [$b->id])
            ->assertJsonPath('meta.failed.0.reason', 'has_logged_in');
        $this->postJson('/api/v1/portal/school/staff/bulk/export', ['staff_ids' => [$a->id], 'format' => 'csv'])->assertOk();
    }

    #[Test]
    public function import_refuses_permissions_and_the_principal_role(): void
    {
        Storage::fake('local');
        $csv = "الاسم,البريد الإلكتروني,الدور,النطاق,الصلاحيات\n"
            ."منسق المدرسة,coord@x.com,منسق,المدرسة كاملة,\n"
            ."مديرة جديدة,boss@x.com,مديرة المدرسة,,\n"
            ."طماع,greedy@x.com,إداري,,كل الصلاحيات\n"
            ."مشرفة,sup@x.com,مشرف مرحلة,الصفوف 4-6,\n";

        $id = $this->post('/api/v1/portal/school/staff/import/upload', ['file' => UploadedFile::fake()->createWithContent('s.csv', $csv)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.kind', 'staff')
            ->assertJsonPath('data.attributes.mapping.permissions', 4)
            ->json('data.id');

        $this->postJson("/api/v1/portal/school/staff/import/{$id}/validate")
            ->assertOk()
            ->assertJsonPath('data.attributes.report.valid_count', 2)
            ->assertJsonFragment(['row' => 3, 'field' => 'role'])
            ->assertJsonFragment(['row' => 4, 'field' => 'permissions']);

        $this->postJson("/api/v1/portal/school/staff/import/{$id}/commit")->assertOk()->assertJsonPath('data.attributes.result.created_count', 2);

        $sup = User::query()->where('email', 'sup@x.com')->firstOrFail()->institutionMemberships()->sole();
        $this->assertSame(InstitutionRole::StageSupervisor, $sup->role);
        $this->assertSame([4, 5, 6], $sup->scope_values);
        $this->assertFalse($sup->has_all_permissions);
        $this->assertSame('csv_import', $sup->source->value);
    }
}
