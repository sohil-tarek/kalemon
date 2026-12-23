<?php

namespace Tests\Feature\Api\V1\Portal\Teacher;

use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\LearnerGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TeacherSessionJoinTest extends TestCase
{
    use RefreshDatabase;

    private InstitutionMember $teacher;

    private LearnerGroup $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'ar');
        $school = Institution::factory()->create();
        $this->teacher = InstitutionMember::factory()->create(['institution_id' => $school->id]);
        $course = Course::factory()->published()->create(['name' => 'بارق']);
        $this->group = LearnerGroup::factory()->create([
            'institution_id' => $school->id,
            'course_id' => $course->id,
            'name' => 'بارق L2-أ',
        ]);
        $this->group->teachers()->attach($this->teacher->id, ['role' => 'lead']);

        Sanctum::actingAs($this->teacher->user, ['school', 'portal:teacher']);

        config([
            'kalemon.bbb.url' => 'https://vc.example.test/bigbluebutton/',
            'kalemon.bbb.secret' => 'test-secret',
            'kalemon.portal_frontend_url' => 'https://portal.example.test',
        ]);
    }

    #[Test]
    public function joining_a_virtual_session_creates_a_bigbluebutton_meeting_and_returns_a_moderator_link(): void
    {
        Http::fake([
            'https://vc.example.test/bigbluebutton/api/create*' => Http::response(
                '<response><returncode>SUCCESS</returncode><meetingID>kalemon-session-1</meetingID></response>',
                200,
            ),
        ]);

        $id = $this->postJson('/api/v1/portal/teacher/sessions', [
            'group_id' => $this->group->id,
            'title' => 'القراءة الجهرية',
            'start_at' => now()->addHour()->toIso8601String(),
            'end_at' => now()->addHours(2)->toIso8601String(),
            'mode' => 'virtual',
            'recorded' => true,
        ])->assertCreated()->json('data.id');

        $joinUrl = $this->postJson('/api/v1/portal/teacher/sessions/'.$id.'/join')
            ->assertOk()
            ->json('data.attributes.join_url');

        $this->assertIsString($joinUrl);
        $this->assertStringStartsWith('https://vc.example.test/bigbluebutton/api/join?', $joinUrl);
        $this->assertStringContainsString('meetingID=kalemon-session-'.$id, $joinUrl);
        $this->assertStringContainsString('role=MODERATOR', $joinUrl);
        $this->assertStringContainsString('checksum=', $joinUrl);
        $this->assertStringNotContainsString('test-secret', $joinUrl);

        Http::assertSent(function (Request $request) use ($id): bool {
            return str_starts_with($request->url(), 'https://vc.example.test/bigbluebutton/api/create?')
                && str_contains($request->url(), 'meetingID=kalemon-session-'.$id)
                && str_contains($request->url(), 'record=true')
                && str_contains($request->url(), 'checksum=');
        });
    }

    #[Test]
    public function joining_an_onsite_session_is_rejected(): void
    {
        $id = $this->postJson('/api/v1/portal/teacher/sessions', [
            'group_id' => $this->group->id,
            'title' => 'حصة حضورية',
            'start_at' => now()->addHour()->toIso8601String(),
            'end_at' => now()->addHours(2)->toIso8601String(),
            'mode' => 'onsite',
            'room' => 'قاعة 1',
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/portal/teacher/sessions/'.$id.'/join')
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'SESSION_ONSITE');
    }
}
