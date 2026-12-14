<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Enums\InstitutionRole;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StaffRoleTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $principal;

    private Course $bareq;

    protected function setUp(): void
    {
        parent::setUp();

        $this->school = Institution::factory()->create();
        $this->principal = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        $this->bareq = Course::factory()->create(['name' => 'بارق']);
        $this->school->courses()->attach($this->bareq->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $this->withHeader('Accept-Language', 'ar');
        $this->asPrincipal();
    }

    #[Test]
    public function the_screen_is_served_from_one_catalog(): void
    {
        $coordinator = $this->coordinator();

        $this->getJson('/api/v1/portal/school/roles/overview')
            ->assertOk()
            ->assertJsonPath('data.staffTotal', 2)
            ->assertJsonPath('data.withRole', 2)
            ->assertJsonPath('data.withoutRole', 0);

        $this->getJson('/api/v1/portal/school/roles')
            ->assertOk()
            ->assertJsonPath('data.0.key', 'school_director')
            ->assertJsonPath('data.0.label', 'مدير المدرسة')
            ->assertJsonPath('data.0.assignable', false)
            ->assertJsonPath('data.1.key', 'coordinator')
            ->assertJsonPath('data.1.delegatablePermissionsCount', 21);

        $this->getJson('/api/v1/portal/school/permissions/matrix')
            ->assertOk()
            ->assertJsonPath('data.legend.0.level', 'full')
            ->assertJsonPath('data.groups.3.permissions.1.key', 'roles.assign')
            ->assertJsonPath('data.groups.3.permissions.1.levels.school_director', 'full')
            ->assertJsonPath('data.groups.3.permissions.1.levels.coordinator', 'none');

        $this->getJson('/api/v1/portal/school/roles/assignment-options')
            ->assertOk()
            ->assertJsonPath('data.roles.0.key', 'coordinator')
            ->assertJsonPath('data.scopeTargets.curricula.0.name', 'بارق')
            ->assertJsonFragment(['staffId' => (string) $coordinator->id]);

        $this->getJson('/api/v1/portal/school/staff-roles?roleKey=coordinator')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.role.key', 'coordinator')
            ->assertJsonPath('data.0.role.label', 'المنسق')
            ->assertJsonPath('summary.staffTotal', 2);
    }

    #[Test]
    public function assigning_a_role_replaces_the_previous_one(): void
    {
        $member = $this->coordinator();

        $this->postJson($this->roleUrl($member), [
            'roleKey' => 'academic_supervisor',
            'scope' => ['type' => 'curriculum', 'targetIds' => [(string) $this->bareq->id]],
            'permissionKeys' => ['library.approve_contributions', 'badges.grant_revoke'],
        ])->assertCreated()
            ->assertJsonPath('data.role.key', 'academic_supervisor')
            ->assertJsonPath('data.scope.type', 'curriculum')
            ->assertJsonPath('data.scope.targets.0.name', 'بارق')
            ->assertJsonPath('data.delegatedPermissions.0.key', 'library.approve_contributions')
            ->assertJsonPath('data.editable', true);

        $this->assertSame(InstitutionRole::AcademicSupervisor, $member->refresh()->role);
        $this->assertSame(1, InstitutionMember::query()->whereKey($member->id)->count());
        $this->assertTrue(AuditLog::query()->where('action', 'school.roles_assigned')->where('target_id', $member->id)->exists());
    }

    #[Test]
    public function only_the_director_may_change_roles(): void
    {
        $member = $this->coordinator();
        Sanctum::actingAs($member->user, ['school', 'portal:staff']);

        $this->postJson($this->roleUrl($member), [
            'roleKey' => 'coordinator',
            'scope' => ['type' => 'school'],
            'permissionKeys' => [],
        ])->assertForbidden()->assertJsonPath('errors.0.code', 'FORBIDDEN');
    }

    #[Test]
    public function the_director_and_teachers_are_not_managed_here(): void
    {
        $this->postJson($this->roleUrl($this->principal), [
            'roleKey' => 'coordinator',
            'scope' => ['type' => 'school'],
            'permissionKeys' => [],
        ])->assertStatus(409)->assertJsonPath('errors.0.code', 'ROLE_MANAGED_BY_PLATFORM')
            ->assertJsonPath('errors.0.detail', 'يُدار من لوحة المنصة');

        $this->postJson($this->roleUrl($this->coordinator()), [
            'roleKey' => 'teacher',
            'scope' => ['type' => 'school'],
            'permissionKeys' => [],
        ])->assertStatus(409)->assertJsonPath('errors.0.code', 'ROLE_MANAGED_BY_PLATFORM');

        $this->deleteJson($this->roleUrl($this->principal))
            ->assertStatus(409)->assertJsonPath('errors.0.code', 'ROLE_MANAGED_BY_PLATFORM');
    }

    #[Test]
    public function permissions_must_be_delegatable_and_the_scope_must_match_the_role(): void
    {
        $member = $this->coordinator();

        $this->postJson($this->roleUrl($member), [
            'roleKey' => 'coordinator',
            'scope' => ['type' => 'school'],
            'permissionKeys' => ['roles.assign', 'students.manage'],
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'PERMISSION_NOT_DELEGATABLE')
            ->assertJsonPath('meta.keys.0', 'roles.assign');

        $this->postJson($this->roleUrl($member), [
            'roleKey' => 'coordinator',
            'scope' => ['type' => 'curriculum', 'targetIds' => [(string) $this->bareq->id]],
            'permissionKeys' => [],
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'SCOPE_NOT_ALLOWED');

        $this->postJson($this->roleUrl($member), [
            'roleKey' => 'academic_supervisor',
            'scope' => ['type' => 'curriculum', 'targetIds' => []],
            'permissionKeys' => [],
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'SCOPE_TARGET_REQUIRED');

        $this->postJson($this->roleUrl($member), [
            'roleKey' => 'stage_supervisor',
            'scope' => ['type' => 'stage', 'targetIds' => ['not-a-stage']],
            'permissionKeys' => [],
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'SCOPE_TARGET_INVALID');
    }

    #[Test]
    public function a_staff_member_of_another_school_is_hidden_and_removing_a_role_clears_it(): void
    {
        $other = Institution::factory()->create();
        $foreign = InstitutionMember::factory()->create(['institution_id' => $other->id, 'role' => InstitutionRole::Coordinator]);

        $this->patchJson($this->roleUrl($foreign), ['permissionKeys' => []])->assertNotFound();

        $member = $this->coordinator();
        $this->deleteJson($this->roleUrl($member))
            ->assertOk()
            ->assertJsonPath('data.role', null)
            ->assertJsonPath('data.delegatedPermissions', [])
            ->assertJsonPath('data.editable', true);

        $this->assertSame(InstitutionRole::None, $member->refresh()->role);
        $this->getJson('/api/v1/portal/school/staff-roles?hasRole=false')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.staffId', (string) $member->id);
    }

    private function coordinator(): InstitutionMember
    {
        return InstitutionMember::factory()->create([
            'institution_id' => $this->school->id,
            'role' => InstitutionRole::Coordinator,
        ]);
    }

    private function asPrincipal(): void
    {
        Sanctum::actingAs($this->principal->user, ['school', 'portal:school_admin']);
    }

    private function roleUrl(InstitutionMember $member): string
    {
        return '/api/v1/portal/school/staff/'.$member->id.'/role';
    }
}
