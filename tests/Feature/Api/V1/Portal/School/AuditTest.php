<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Enums\AuditCategory;
use App\Enums\InstitutionRole;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Support\Audit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

class AuditTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'ar');
        $this->school = Institution::factory()->create(['timezone' => 'Africa/Cairo']);
        $this->admin = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        $this->admin->user->update(['name' => 'منى الشريف', 'gender' => 'f']);
        Sanctum::actingAs($this->admin->user, ['school', 'portal:school_admin']);
    }

    #[Test]
    public function events_come_as_keys_and_params_with_the_actor_gender(): void
    {
        $this->patchJson('/api/v1/portal/school/badges/policy', ['teacher_upload' => 'free'])->assertOk();
        AuditLog::query()->create(['occurred_at' => now(), 'institution_id' => $this->school->id, 'action' => 'school.certificate_issued', 'category' => AuditCategory::Content, 'school_category' => 'system', 'target_label' => 'مارتا']);
        Audit::record('school.badge_created', AuditCategory::Content, null, 'x', [], Institution::factory()->create()->id);

        $rows = $this->getJson('/api/v1/portal/school/audit')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.period', '7d')
            ->json('data');

        $policy = collect($rows)->firstWhere('attributes.action_key', 'school.badge_policy_changed')['attributes'];
        $this->assertSame(['type' => 'user', 'id' => $this->admin->user->id, 'name' => 'منى الشريف', 'gender' => 'f', 'avatar_initial' => 'م'], $policy['actor']);
        $this->assertSame('policy_settings', $policy['category']);
        $this->assertSame('يرفعون باعتمادي', $policy['params']['from']);
        $this->assertSame('يرفعون بلا اعتماد', $policy['params']['to']);
        $this->assertSame('with_approval', $policy['before']);

        $system = collect($rows)->firstWhere('attributes.action_key', 'school.certificate_issued')['attributes'];
        $this->assertSame('system', $system['actor']['type']);

        $this->getJson('/api/v1/portal/school/audit/stats?period=7d')
            ->assertOk()
            ->assertJsonPath('data.attributes.total', 2)
            ->assertJsonPath('data.attributes.today', 2)
            ->assertJsonPath('data.attributes.by_system', 1);
    }

    #[Test]
    public function filters_and_cursor_pages(): void
    {
        foreach (range(1, 7) as $i) {
            Audit::record('school.group_created', AuditCategory::Content, null, "مجموعة {$i}", [], $this->school->id);
        }
        AuditLog::query()->create(['occurred_at' => now()->subDays(20), 'actor_id' => $this->admin->user->id, 'institution_id' => $this->school->id, 'action' => 'school.students_imported', 'category' => AuditCategory::Institutions, 'school_category' => 'users_import', 'target_label' => 'ملف طلاب الصف الخامس.xlsx', 'metadata' => ['created' => 45]]);

        $first = $this->getJson('/api/v1/portal/school/audit?page[size]=6')->assertOk()->assertJsonCount(6, 'data')->assertJsonPath('meta.total', 7);
        $this->getJson('/api/v1/portal/school/audit?page[size]=6&page[cursor]='.$first->json('meta.page.next_cursor'))->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/portal/school/audit?filter[period]=30d&filter[category]=users_import')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.attributes.params.created', 45)
            ->assertJsonPath('data.0.attributes.params.target', 'ملف طلاب الصف الخامس.xlsx');

        $from = now('Africa/Cairo')->subDays(21)->toDateString();
        $to = now('Africa/Cairo')->subDays(19)->toDateString();
        $this->getJson("/api/v1/portal/school/audit?filter[period]=today&filter[from]={$from}&filter[to]={$to}")
            ->assertJsonPath('meta.period', 'custom')->assertJsonPath('meta.total', 1);

        $this->getJson('/api/v1/portal/school/audit?filter[period]=all&filter[search]=استورد')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/portal/school/audit?filter[period]=all&filter[search]=منى')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/portal/school/audit?filter[period]=all&filter[actor]='.$this->admin->user->id)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/portal/school/audit?filter[period]=all&filter[actor]=system')->assertJsonPath('meta.total', 7); // recorded outside a request = the system
        $this->getJson('/api/v1/portal/school/audit/actors')->assertOk()->assertJsonPath('data.0.id', 'system')->assertJsonPath('data.1.name', 'منى الشريف');
        $this->getJson('/api/v1/portal/school/audit/actions')->assertOk()->assertJsonFragment(['key' => 'school.badge_policy_changed', 'category' => 'policy_settings']);
    }

    #[Test]
    public function export_is_itself_audited(): void
    {
        Audit::record('school.group_created', AuditCategory::Content, null, 'مجموعة', [], $this->school->id);

        $response = $this->post('/api/v1/portal/school/audit/export', ['filters' => ['period' => '30d']])->assertOk();
        $this->assertStringContainsString('مجموعة', $response->streamedContent());
        $this->assertTrue(AuditLog::query()->where('action', 'school.audit_exported')->where('target_label', 'آخر 30 يومًا')->exists());
    }

    #[Test]
    public function the_database_refuses_changes_and_there_is_no_route_for_them(): void
    {
        $log = Audit::record('school.group_created', AuditCategory::Content, null, 'x', [], $this->school->id);

        foreach ([fn () => DB::table('audit_logs')->where('id', $log->id)->update(['target_label' => 'y']), fn () => DB::table('audit_logs')->where('id', $log->id)->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('The database accepted a change to audit_logs.');
            } catch (Throwable $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        $writes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_contains($r->uri(), 'audit') && array_intersect($r->methods(), ['PATCH', 'PUT', 'DELETE']) !== []);
        $this->assertCount(0, $writes);
        $this->artisan('audit:check')->assertSuccessful();
    }

    #[Test]
    public function retention_purge_archives_and_deletes_only_through_the_window(): void
    {
        AuditLog::query()->create(['occurred_at' => now()->subYears(4), 'institution_id' => $this->school->id, 'action' => 'school.group_created', 'category' => AuditCategory::Content, 'school_category' => 'system']);
        Audit::record('school.group_created', AuditCategory::Content, null, 'x', [], $this->school->id);

        $this->artisan('audit:purge')->expectsOutputToContain('kept forever');
        config(['kalemon.audit_retention_years' => 3]);
        $this->artisan('audit:purge')->assertSuccessful();

        $this->assertSame(1, AuditLog::query()->count());
        $this->assertSame(0, DB::table('audit_purge_window')->value('is_open'));
    }

    #[Test]
    public function access_needs_its_own_permission_and_scoped_staff_see_their_scope(): void
    {
        $coordinator = InstitutionMember::factory()->create(['institution_id' => $this->school->id, 'role' => InstitutionRole::Coordinator, 'delegated_permissions' => ['manage_staff']]);
        Sanctum::actingAs($coordinator->user, ['school', 'portal:staff']);
        $this->getJson('/api/v1/portal/school/audit')->assertForbidden();

        $course = Course::factory()->create();
        $inScope = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $course->id, 'grade_level' => 8]);
        $outScope = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $course->id, 'grade_level' => 3]);
        $student = Learner::factory()->student($this->school)->create();
        $inScope->learners()->attach($student->id);

        Sanctum::actingAs($this->admin->user, ['school', 'portal:school_admin']);
        Audit::record('school.group_updated', AuditCategory::Content, $inScope, 'in', [], $this->school->id);
        Audit::record('school.group_updated', AuditCategory::Content, $outScope, 'out', [], $this->school->id);
        Audit::record('school.student_updated', AuditCategory::Content, $student, 'student', [], $this->school->id);
        $this->patchJson('/api/v1/portal/school/badges/policy', ['teacher_upload' => 'none']);

        $supervisor = InstitutionMember::factory()->create(['institution_id' => $this->school->id, 'role' => InstitutionRole::StageSupervisor, 'scope_type' => 'stage', 'scope_values' => ['middle'], 'delegated_permissions' => ['audit_log']]);
        Sanctum::actingAs($supervisor->user, ['school', 'portal:staff']);
        $labels = collect($this->getJson('/api/v1/portal/school/audit?filter[period]=all')->assertOk()->json('data'))->pluck('attributes.params.target')->sort()->values()->all();
        $this->assertSame(['in', 'student'], $labels);

        Sanctum::actingAs($this->admin->user, ['school', 'portal:school_admin']);
        $this->getJson('/api/v1/portal/school/audit?filter[period]=all')->assertJsonPath('meta.total', 4);
    }

    #[Test]
    public function gender_can_be_set_on_people(): void
    {
        $this->patchJson('/api/v1/portal/auth/me', ['gender' => 'x'])->assertStatus(422);
        $this->patchJson('/api/v1/portal/auth/me', ['gender' => 'f'])->assertOk()->assertJsonPath('data.attributes.gender', 'f');
        $this->postJson('/api/v1/portal/school/teachers', ['full_name' => 'طارق يوسف', 'email' => 'tarek@school.test', 'password' => 'Kalemon-1234', 'gender' => 'm'])
            ->assertCreated()->assertJsonPath('data.attributes.gender', 'm');
    }
}
