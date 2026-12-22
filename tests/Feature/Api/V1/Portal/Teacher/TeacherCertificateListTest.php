<?php

namespace Tests\Feature\Api\V1\Portal\Teacher;

use App\Models\Badge;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TeacherCertificateListTest extends TestCase
{
    use RefreshDatabase;

    private InstitutionMember $teacher;

    private LearnerGroup $group;

    private Learner $firstStudent;

    private Learner $secondStudent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'ar');
        $school = Institution::factory()->create([
            'certificate_issue_policy' => 'teacher_free',
            'badge_upload_policy' => 'free',
        ]);
        $this->teacher = InstitutionMember::factory()->create(['institution_id' => $school->id]);
        $course = Course::factory()->published()->create(['name' => 'بارق']);
        $this->group = LearnerGroup::factory()->create([
            'institution_id' => $school->id,
            'course_id' => $course->id,
            'name' => 'بارق L2-أ',
        ]);
        $this->group->teachers()->attach($this->teacher->id, ['role' => 'lead']);
        $this->firstStudent = Learner::factory()->student($school)->create(['name' => 'عائشة يونس']);
        $this->secondStudent = Learner::factory()->student($school)->create(['name' => 'سند يوسف']);
        $this->group->learners()->attach([$this->firstStudent->id, $this->secondStudent->id]);

        Sanctum::actingAs($this->teacher->user, ['school', 'portal:teacher']);
    }

    #[Test]
    public function listing_two_certificates_includes_the_issuer_and_the_template(): void
    {
        $firstId = $this->postJson('/api/v1/portal/teacher/certificates', [
            'student_id' => $this->firstStudent->id,
            'reason' => 'تميّز في القراءة',
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/portal/teacher/certificates', [
            'student_id' => $this->secondStudent->id,
            'reason' => 'تميّز في الكتابة',
        ])->assertCreated();

        $this->getJson('/api/v1/portal/teacher/certificates')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.attributes.issuer_name', $this->teacher->user->name)
            ->assertJsonPath('data.0.attributes.template.school_display_name', fn ($name) => is_string($name) && $name !== '');

        $this->getJson('/api/v1/portal/teacher/certificates/'.$firstId)
            ->assertOk()
            ->assertJsonPath('data.attributes.template.school_display_name', fn ($name) => is_string($name) && $name !== '');

        $pdf = $this->get('/api/v1/portal/teacher/certificates/'.$firstId.'/download');
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    #[Test]
    public function showing_a_badge_returns_its_image(): void
    {
        $badge = Badge::factory()->create([
            'status' => 'active',
            'name_ar' => 'مثابر',
            'image_url' => 'https://cdn.example.com/badges/persist.png',
        ]);

        $this->getJson('/api/v1/portal/teacher/badges/p'.$badge->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.image_url', 'https://cdn.example.com/badges/persist.png');
    }

    #[Test]
    public function a_guardian_invite_returns_the_code_on_the_student(): void
    {
        $this->postJson('/api/v1/portal/teacher/groups/'.$this->group->id.'/students/'.$this->firstStudent->id.'/guardian-invite')
            ->assertCreated()
            ->assertJsonPath('data.attributes.code', fn ($code) => is_string($code) && $code !== '')
            ->assertJsonPath('meta.code', fn ($code) => is_string($code) && $code !== '');
    }
}
