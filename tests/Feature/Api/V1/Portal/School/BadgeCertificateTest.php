<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Enums\InstitutionRole;
use App\Models\AuditLog;
use App\Models\Badge;
use App\Models\BadgeAward;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\SchoolBadge;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\User;
use App\Notifications\BadgeDecisionNotification;
use App\Notifications\CertificateDecisionNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BadgeCertificateTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $admin;

    private InstitutionMember $teacher;

    private Course $bareq;

    private LearnerGroup $group;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('kalemon.media.disk'));
        $this->withHeader('Accept-Language', 'ar');
        $this->school = Institution::factory()->create(['name' => 'مدرسة الرواد الدولية']);
        $this->admin = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        $this->teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        $this->bareq = Course::factory()->create(['name' => 'بارق']);
        $this->group = LearnerGroup::factory()->create(['institution_id' => $this->school->id, 'course_id' => $this->bareq->id, 'name' => 'بارق L1-أ']);
        $this->group->teachers()->attach($this->teacher->id, ['role' => 'lead']);
        $this->asAdmin();
    }

    private function asAdmin(): void
    {
        Sanctum::actingAs($this->admin->user, ['school', 'portal:school_admin']);
    }

    private function asTeacher(): void
    {
        Sanctum::actingAs($this->teacher->user, ['school', 'portal:teacher']);
    }

    private function student(): Learner
    {
        $student = Learner::factory()->student($this->school)->create(['name' => 'مارتا يوسف']);
        $this->group->learners()->attach($student->id);

        return $student;
    }

    #[Test]
    public function platform_badges_can_only_be_stopped_for_this_school(): void
    {
        $platform = Badge::factory()->active()->create(['name_ar' => 'مثابر']);
        $other = Institution::factory()->create();
        $student = $this->student();
        BadgeAward::query()->create(['badge_id' => $platform->id, 'learner_id' => $student->id, 'awarded_at' => now()]);

        $this->getJson('/api/v1/portal/school/badges')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'p'.$platform->id)
            ->assertJsonPath('data.0.attributes.origin', 'platform')
            ->assertJsonPath('data.0.attributes.awarded_count', 1)
            ->assertJsonPath('meta.counts.available', 1);

        $this->patchJson('/api/v1/portal/school/badges/p'.$platform->id, ['name' => 'x'])
            ->assertForbidden()->assertJsonPath('errors.0.code', 'PLATFORM_BADGE_READ_ONLY');
        $this->deleteJson('/api/v1/portal/school/badges/p'.$platform->id)->assertForbidden();

        $this->postJson('/api/v1/portal/school/badges/p'.$platform->id.'/stop')->assertOk()->assertJsonPath('data.attributes.status', 'stopped');
        $this->getJson('/api/v1/portal/school/badges?filter[status]=stopped')->assertJsonCount(1, 'data');
        $this->assertSame('active', $platform->fresh()->status->value, 'The platform badge itself is untouched.');
        $this->assertFalse(DB::table('school_badge_stops')->where('institution_id', $other->id)->exists());
        $this->assertSame(1, BadgeAward::query()->count(), 'Students keep what they earned.');

        $this->postJson('/api/v1/portal/school/badges/p'.$platform->id.'/resume')->assertOk()->assertJsonPath('data.attributes.status', 'available');
        $this->assertTrue(AuditLog::query()->where('action', 'school.badge_stopped')->where('institution_id', $this->school->id)->exists());
    }

    #[Test]
    public function the_upload_policy_drives_teacher_uploads_and_approvals(): void
    {
        Notification::fake();
        $this->asTeacher();
        $url = $this->postJson('/api/v1/portal/teacher/badges/upload-image', ['file' => UploadedFile::fake()->image('b.png', 256, 256)])
            ->assertCreated()->json('data.image_url');

        $this->postJson('/api/v1/portal/teacher/badges', ['name' => 'قارئ جيد', 'criteria' => 'قرأ 5 قصص', 'image_url' => $url])
            ->assertStatus(422)->assertJsonFragment(['pointer' => '/no_real_faces_pledge']);
        $id = $this->postJson('/api/v1/portal/teacher/badges', ['name' => 'قارئ جيد', 'criteria' => 'قرأ 5 قصص', 'image_url' => $url, 'no_real_faces_pledge' => true])
            ->assertCreated()->assertJsonPath('data.attributes.approval_status', 'pending')->json('data.id');
        $this->getJson('/api/v1/portal/teacher/badges')->assertOk()->assertJsonPath('meta.my_uploads.0.id', $id);

        $this->asAdmin();
        $this->getJson('/api/v1/portal/school/badges')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/portal/school/badges/pending')->assertOk()->assertJsonPath('data.0.attributes.uploaded_by.id', $this->teacher->id);
        $this->getJson('/api/v1/portal/school/badges/summary')->assertJsonPath('data.attributes.pending_total', 1);

        $this->postJson("/api/v1/portal/school/badges/{$id}/reject", [])->assertStatus(422);
        $this->postJson("/api/v1/portal/school/badges/{$id}/reject", ['note' => 'غيّر الصورة'])
            ->assertOk()->assertJsonPath('data.attributes.approval_status', 'rejected')->assertJsonPath('data.attributes.rejection_note', 'غيّر الصورة');
        Notification::assertSentTo($this->teacher->user, BadgeDecisionNotification::class);

        $this->asTeacher();
        $this->patchJson("/api/v1/portal/teacher/badges/{$id}", ['criteria' => 'قرأ 6 قصص'])->assertOk()->assertJsonPath('data.attributes.approval_status', 'pending');

        $this->asAdmin();
        $this->postJson("/api/v1/portal/school/badges/{$id}/approve")->assertOk()->assertJsonPath('data.attributes.approval_status', 'approved');
        $this->getJson('/api/v1/portal/school/badges')->assertJsonCount(1, 'data');

        $this->patchJson('/api/v1/portal/school/badges/policy', ['teacher_upload' => 'none'])->assertOk()->assertJsonPath('data.attributes.teacher_upload', 'none');
        $this->assertTrue(AuditLog::query()->where('action', 'school.badge_policy_changed')->exists());
        $this->asTeacher();
        $this->postJson('/api/v1/portal/teacher/badges', ['name' => 'x', 'no_real_faces_pledge' => true])->assertForbidden()->assertJsonPath('errors.0.code', 'BADGE_UPLOAD_DISABLED');

        $this->asAdmin();
        $this->patchJson('/api/v1/portal/school/badges/policy', ['teacher_upload' => 'free']);
        $this->asTeacher();
        $this->postJson('/api/v1/portal/teacher/badges', ['name' => 'مبدع', 'no_real_faces_pledge' => true])->assertCreated()->assertJsonPath('data.attributes.approval_status', 'approved');
    }

    #[Test]
    public function changing_the_policy_to_free_keeps_pending_uploads_pending(): void
    {
        $pending = SchoolBadge::query()->create(['institution_id' => $this->school->id, 'name' => 'x', 'approval_status' => 'pending', 'uploaded_by_member_id' => $this->teacher->id]);
        $this->patchJson('/api/v1/portal/school/badges/policy', ['teacher_upload' => 'free'])->assertOk();
        $this->assertSame('pending', $pending->fresh()->approval_status);
    }

    #[Test]
    public function svg_images_are_cleaned_and_unknown_elements_refused(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" onload="alert(1)"><script>alert(1)</script><circle cx="32" cy="32" r="30" fill="url(https://evil.test/x)" stroke="#000"/><a href="https://evil.test">x</a></svg>';
        $this->postJson('/api/v1/portal/school/badges/upload-image', ['file' => UploadedFile::fake()->createWithContent('b.svg', $svg)])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'BADGE_IMAGE_UNSAFE');

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" onload="alert(1)"><script>alert(1)</script><circle cx="32" cy="32" r="30" fill="url(https://evil.test/x)" stroke="#000"/></svg>';
        $url = $this->postJson('/api/v1/portal/school/badges/upload-image', ['file' => UploadedFile::fake()->createWithContent('b.svg', $svg)])
            ->assertCreated()->json('data.image_url');

        $files = Storage::disk(config('kalemon.media.disk'))->allFiles('school-badges/'.$this->school->id);
        $stored = Storage::disk(config('kalemon.media.disk'))->get($files[0]);
        $this->assertStringNotContainsString('script', $stored);
        $this->assertStringNotContainsString('onload', $stored);
        $this->assertStringNotContainsString('evil', $stored);
        $this->assertStringContainsString('<circle', $stored);

        $this->postJson('/api/v1/portal/school/badges/upload-image', ['file' => UploadedFile::fake()->create('big.png', 600, 'image/png')])->assertStatus(422);

        $this->postJson('/api/v1/portal/school/badges', ['name' => 'مثابر', 'image_url' => 'https://elsewhere.test/a.png'])->assertStatus(422);
        $this->postJson('/api/v1/portal/school/badges', ['name' => 'مثابر', 'criteria' => 'حضر كل الحصص', 'color' => '#22AA66', 'image_url' => $url])
            ->assertCreated()->assertJsonPath('data.attributes.approval_status', 'approved')->assertJsonPath('data.attributes.origin', 'school');
    }

    #[Test]
    public function excellence_certificates_follow_the_issue_policy(): void
    {
        Notification::fake();
        $student = $this->student();
        $outsider = Learner::factory()->student($this->school)->create();

        $this->asTeacher();
        $this->postJson('/api/v1/portal/teacher/certificates', ['student_id' => $outsider->id, 'reason' => 'تميّز في القراءة'])
            ->assertForbidden()->assertJsonPath('errors.0.code', 'NOT_YOUR_STUDENT');
        $id = $this->postJson('/api/v1/portal/teacher/certificates', ['student_id' => $student->id, 'reason' => 'تميّز في القراءة الجهرية'])
            ->assertCreated()->assertJsonPath('data.attributes.approval_status', 'pending')->json('data.id');

        $this->asAdmin();
        $this->getJson('/api/v1/portal/school/certificates')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/portal/school/certificates/pending')->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.attributes.group.name', 'بارق L1-أ');
        $this->postJson("/api/v1/portal/school/certificates/{$id}/approve")->assertOk()->assertJsonPath('data.attributes.approval_status', 'approved');
        Notification::assertSentTo($this->teacher->user, CertificateDecisionNotification::class);

        $this->getJson('/api/v1/portal/school/certificates')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.title', 'شهادة تميّز')
            ->assertJsonPath('data.0.attributes.status', 'new')
            ->assertJsonPath('meta.counts.excellence', 1)
            ->assertJsonPath('meta.page.total', 1);

        $this->patchJson('/api/v1/portal/school/certificates/policy', ['issue_by' => 'admin_only'])->assertOk();
        $this->asTeacher();
        $this->postJson('/api/v1/portal/teacher/certificates', ['student_id' => $student->id, 'reason' => 'x x x'])->assertForbidden()->assertJsonPath('errors.0.code', 'CERTIFICATE_ISSUE_ADMIN_ONLY');

        $this->asAdmin();
        $this->patchJson('/api/v1/portal/school/certificates/types', ['types' => [['type' => 'excellence', 'enabled' => false]]])->assertOk()->assertJsonPath('data.2.enabled', false);
        $this->postJson('/api/v1/portal/school/certificates', ['student_id' => $student->id, 'reason' => 'x x x'])->assertStatus(409)->assertJsonPath('errors.0.code', 'CERTIFICATE_TYPE_DISABLED');
    }

    #[Test]
    public function the_template_is_frozen_on_each_certificate(): void
    {
        $student = $this->student();
        $this->patchJson('/api/v1/portal/school/certificates/template', [
            'color_scheme' => 'bariq',
            'school_display_name' => 'مدرسة الرواد',
            'signatory_1' => ['title' => 'مديرة المدرسة', 'name' => 'منى الشريف'],
        ])->assertOk()->assertJsonPath('data.attributes.signatory_2.source', 'group_teacher');

        $id = $this->postJson('/api/v1/portal/school/certificates', ['student_id' => $student->id, 'reason' => 'أظهر تميّزًا في الكتابة'])
            ->assertCreated()->json('data.id');

        $this->patchJson('/api/v1/portal/school/certificates/template', ['color_scheme' => 'navy_gold', 'school_display_name' => 'اسم جديد'])->assertOk();

        $this->getJson("/api/v1/portal/school/certificates/{$id}")
            ->assertOk()
            ->assertJsonPath('data.attributes.template.color_scheme', 'bariq')
            ->assertJsonPath('data.attributes.template.school_display_name', 'مدرسة الرواد')
            ->assertJsonPath('data.attributes.template.signatories.0.name', 'منى الشريف')
            ->assertJsonPath('data.attributes.template.signatories.1.name', $this->teacher->user->name);

        $this->get("/api/v1/portal/school/certificates/{$id}/document")->assertOk()->assertSee('مدرسة الرواد', false)->assertSee('مارتا يوسف', false);
    }

    #[Test]
    public function sharing_tracks_events_and_revoking_kills_the_link(): void
    {
        $student = $this->student();
        $guardian = User::factory()->guardian()->create(['email_verified_at' => now()]);
        $student->update(['guardian_id' => $guardian->id]);
        $id = $this->postJson('/api/v1/portal/school/certificates', ['student_id' => $student->id, 'reason' => 'تميّز في المحادثة'])->json('data.id');

        Sanctum::actingAs($guardian, ['learner', 'portal:guardian']);
        $this->getJson('/api/v1/portal/guardian/certificates')->assertOk()->assertJsonCount(1, 'data');
        $url = $this->postJson("/api/v1/portal/guardian/certificates/{$id}/share")
            ->assertOk()->assertJsonPath('data.attributes.status', 'shared')->json('data.attributes.share_url');
        $token = substr($url, strrpos($url, '/') + 1);
        $this->assertSame(48, strlen($token));

        $this->getJson("/api/v1/portal/shared-certificates/{$token}")
            ->assertOk()
            ->assertJsonPath('data.attributes.student_name', 'مارتا يوسف')
            ->assertJsonMissingPath('data.attributes.student');

        $this->asAdmin();
        $this->getJson('/api/v1/portal/school/certificates/stats')
            ->assertOk()
            ->assertJsonPath('data.attributes.issued', 1)
            ->assertJsonPath('data.attributes.by_type.excellence', 1)
            ->assertJsonPath('data.attributes.shared', 1)
            ->assertJsonPath('data.attributes.shared_by_guardians', 1)
            ->assertJsonPath('data.attributes.downloaded', 0);

        $this->postJson("/api/v1/portal/school/certificates/{$id}/revoke", [])->assertStatus(422);
        $this->postJson("/api/v1/portal/school/certificates/{$id}/revoke", ['reason' => 'صدرت بالخطأ'])->assertOk()->assertJsonPath('data.attributes.status', 'revoked');
        $this->getJson("/api/v1/portal/shared-certificates/{$token}")->assertNotFound()->assertJsonPath('errors.0.code', 'CERTIFICATE_LINK_INVALID');
        $this->getJson('/api/v1/portal/school/certificates?filter[status]=revoked')->assertJsonCount(1, 'data');

        Sanctum::actingAs($guardian, ['learner', 'portal:guardian']);
        $this->getJson('/api/v1/portal/guardian/certificates')->assertJsonCount(0, 'data');

        $this->asAdmin();
        $this->post('/api/v1/portal/school/certificates/export', ['filters' => ['period' => 'all', 'status' => 'revoked']])
            ->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    #[Test]
    public function the_engine_issues_level_and_course_certificates_once(): void
    {
        $course = Course::factory()->create(['name' => 'نور']);
        $version = CourseVersion::factory()->published()->for($course)->create();
        $course->update(['published_version_id' => $version->id]);
        $l1 = Division::factory()->create(['course_version_id' => $version->id, 'code' => 'L1', 'name' => 'المستوى الأول', 'sort_order' => 1]);
        $l2 = Division::factory()->create(['course_version_id' => $version->id, 'code' => 'L2', 'name' => 'المستوى الثاني', 'sort_order' => 2]);
        $o1 = UnitOutcome::factory()->create(['unit_id' => Unit::factory()->create(['division_id' => $l1->id])->id]);
        $o2 = UnitOutcome::factory()->create(['unit_id' => Unit::factory()->create(['division_id' => $l2->id])->id]);

        $student = $this->student();
        DB::table('enrollments')->insert(['learner_id' => $student->id, 'course_id' => $course->id, 'progress_percent' => 50, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('outcome_mastery')->insert([
            ['learner_id' => $student->id, 'unit_outcome_uid' => $o1->uid, 'mastery_level' => 85, 'updated_at' => now()],
            ['learner_id' => $student->id, 'unit_outcome_uid' => $o2->uid, 'mastery_level' => 60, 'updated_at' => now()],
        ]);

        $this->artisan('certificates:issue-auto')->assertSuccessful();
        $this->assertSame(1, Certificate::query()->count());
        $level = Certificate::query()->firstOrFail();
        $this->assertSame('level_completion', $level->type);
        $this->assertSame('أتمّ منهج نور · المستوى الأول بإتقان', $level->description);
        $this->assertSame('system', $level->issued_by_type);

        DB::table('outcome_mastery')->where('unit_outcome_uid', $o2->uid)->update(['mastery_level' => 90]);
        $this->artisan('certificates:issue-auto')->assertSuccessful();
        $this->artisan('certificates:issue-auto')->assertSuccessful();
        $this->assertSame(2, Certificate::query()->where('type', 'level_completion')->count());
        $this->assertSame(1, Certificate::query()->where('type', 'course_completion')->count());
    }

    #[Test]
    public function staff_need_the_delegation_to_manage(): void
    {
        $coordinator = InstitutionMember::factory()->create(['institution_id' => $this->school->id, 'role' => InstitutionRole::Coordinator]);
        Sanctum::actingAs($coordinator->user, ['school', 'portal:staff']);

        $this->getJson('/api/v1/portal/school/badges')->assertOk();
        $this->getJson('/api/v1/portal/school/certificates/stats')->assertOk();
        $this->patchJson('/api/v1/portal/school/badges/policy', ['teacher_upload' => 'free'])->assertForbidden();
        $this->patchJson('/api/v1/portal/school/certificates/template', ['color_scheme' => 'bariq'])->assertForbidden();

        $coordinator->update(['delegated_permissions' => ['badges', 'certificates']]);
        $this->patchJson('/api/v1/portal/school/badges/policy', ['teacher_upload' => 'free'])->assertOk();
    }
}
