<?php

namespace Tests\Feature\Api\V1\Portal\Student;

use App\Enums\ContentStatus;
use App\Enums\ElementPhase;
use App\Enums\GroupTeacherRole;
use App\Enums\TeachingMode;
use App\Models\Badge;
use App\Models\BadgeAward;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\LearnerUpload;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\SchoolBadge;
use App\Models\TeacherMessage;
use App\Models\TeacherSession;
use App\Models\TeacherSessionAttendance;
use App\Models\TeacherTask;
use App\Models\TeacherThread;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\BareqSampleLessonSeeder;
use Database\Seeders\ContentTypeSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DemoCourseSeeder;
use Database\Seeders\PlatformTeamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StudentFrontendBugTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private Learner $student;

    private Course $course;

    private Division $level;

    private Unit $unit;

    private Lesson $lesson;

    private LessonElement $element;

    private LearnerGroup $group;

    private InstitutionMember $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->withHeader('Accept-Language', 'ar');
        $this->school = Institution::factory()->create();
        $this->student = Learner::factory()->student($this->school)->create([
            'name' => 'علي',
            'user_id' => User::factory()->learner()->create()->id,
        ]);
        $this->course = Course::factory()->published()->create([
            'name' => 'بارق تعلم مدمج',
            'code' => 'BRQ',
            'is_pinned' => true,
        ]);
        $this->school->courses()->attach($this->course->id, ['is_enabled' => true, 'enabled_at' => now()]);

        $versionId = $this->course->published_version_id;
        $this->level = Division::factory()->create([
            'course_version_id' => $versionId,
            'status' => ContentStatus::Published,
            'code' => 'L1',
            'name' => 'المستوى الأول',
            'sort_order' => 1,
            'is_visible_to_students' => false,
        ]);
        $this->unit = Unit::factory()->create([
            'course_version_id' => $versionId,
            'division_id' => $this->level->id,
            'status' => ContentStatus::Published,
            'title' => 'الوحدة الأولى',
            'sort_order' => 1,
        ]);
        $this->lesson = Lesson::factory()->create([
            'course_version_id' => $versionId,
            'unit_id' => $this->unit->id,
            'status' => ContentStatus::Published,
            'code' => 'B89',
            'title' => 'شاهد وتعلم',
            'sort_order' => 1,
        ]);
        $this->element = LessonElement::factory()->create([
            'lesson_id' => $this->lesson->id,
            'course_version_id' => $versionId,
            'status' => ContentStatus::Published,
            'title' => 'شاهد وتعلم',
            'phase' => ElementPhase::WarmUp,
            'sort_order' => 1,
        ]);

        Enrollment::factory()->create([
            'learner_id' => $this->student->id,
            'course_id' => $this->course->id,
            'current_division_uid' => $this->level->uid,
            'current_unit_uid' => $this->unit->uid,
        ]);

        $this->teacher = InstitutionMember::factory()->create([
            'institution_id' => $this->school->id,
            'user_id' => User::factory()->school()->create(['name' => 'هدى سالم'])->id,
        ]);
        $this->group = LearnerGroup::factory()->create([
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'name' => 'مجموعة تجريبية',
            'teaching_mode' => TeachingMode::Hybrid,
        ]);
        $this->group->syncDivisions([$this->level->uid]);
        $this->group->teachers()->attach($this->teacher->id, ['role' => GroupTeacherRole::Lead->value]);
        $this->group->learners()->attach($this->student->id);

        Sanctum::actingAs($this->student->user, ['learner', 'portal:student']);
    }

    #[Test]
    public function a_published_course_with_unset_visibility_still_shows_its_levels(): void
    {
        $this->getJson('/api/v1/portal/student/courses/BRQ')
            ->assertOk()
            ->assertJsonPath('data.attributes.divisions.0.uid', $this->level->uid)
            ->assertJsonPath('data.attributes.divisions.0.units.0.lessons.0.uid', $this->lesson->uid);

        $this->getJson('/api/v1/portal/student/courses')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.levels_count', 1)
            ->assertJsonPath('data.0.attributes.lessons_count', 1);
    }

    #[Test]
    public function a_student_can_open_start_complete_and_save_an_attempt_for_a_regular_element(): void
    {
        $this->getJson('/api/v1/portal/student/courses/BRQ/lessons/'.$this->lesson->uid)
            ->assertOk()
            ->assertJsonPath('data.attributes.elements.0.uid', $this->element->uid);

        $this->getJson('/api/v1/portal/student/elements/'.$this->element->uid)
            ->assertOk()
            ->assertJsonPath('data.attributes.title', 'شاهد وتعلم');

        $this->postJson('/api/v1/portal/student/elements/'.$this->element->uid.'/start')
            ->assertOk()
            ->assertJsonPath('data.attributes.started', true);

        $this->postJson('/api/v1/portal/student/lessons/'.$this->lesson->uid.'/elements/'.$this->element->uid.'/attempts', [
            'kind' => 'game',
            'result' => ['ok' => true],
        ])->assertOk();

        $this->postJson('/api/v1/portal/student/elements/'.$this->element->uid.'/complete')
            ->assertOk()
            ->assertJsonPath('data.attributes.stars_awarded', 1);
    }

    #[Test]
    public function activity_and_notifications_include_messages_and_tasks(): void
    {
        $thread = $this->thread();
        TeacherMessage::query()->create([
            'teacher_thread_id' => $thread->id,
            'sender_user_id' => $this->teacher->user_id,
            'direction' => 'out',
            'body' => 'أحسنت في المهمة الأولى',
            'original_locale' => 'ar',
        ]);
        TeacherTask::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'item_id' => $this->element->uid,
            'item_kind' => 'element',
            'title' => 'شاهد وتعلم',
            'kind' => 'core',
            'audience' => 'all',
            'start_at' => now()->startOfDay(),
        ]);

        $this->getJson('/api/v1/portal/student/activity')
            ->assertOk()
            ->assertJsonPath('data.attributes.counts.messages', 1)
            ->assertJsonPath('data.attributes.counts.tasks', 1);

        $this->getJson('/api/v1/portal/student/notifications')
            ->assertOk()
            ->assertJsonPath('meta.unread', fn (int $unread): bool => $unread >= 2);
    }

    #[Test]
    public function attendance_uses_the_same_ended_sessions_on_dashboard_group_and_report(): void
    {
        $other = Course::factory()->published()->create([
            'name' => 'بارق المستويات',
            'code' => 'MST',
        ]);
        $this->school->courses()->attach($other->id, ['is_enabled' => true, 'enabled_at' => now()]);
        Enrollment::factory()->create([
            'learner_id' => $this->student->id,
            'course_id' => $other->id,
        ]);
        $otherGroup = LearnerGroup::factory()->create([
            'institution_id' => $this->school->id,
            'course_id' => $other->id,
            'name' => 'مجموعة المستويات',
            'teaching_mode' => TeachingMode::Hybrid,
        ]);
        $otherGroup->learners()->attach($this->student->id);

        $this->student->update(['active_course_id' => $this->course->id]);

        $present = $this->endedSession('حصة تجريبية افتراضية', now()->subDay());
        $this->endedSession('حصة حضورية', now()->subHours(5));
        $this->endedSession('حصة افتراضية', now()->subHours(2));
        TeacherSessionAttendance::query()->create([
            'teacher_session_id' => $present->id,
            'learner_id' => $this->student->id,
            'status' => 'present',
        ]);

        $this->getJson('/api/v1/portal/student/group?course=BRQ')
            ->assertOk()
            ->assertJsonPath('data.attributes.attendance.attended', 1)
            ->assertJsonPath('data.attributes.attendance.total', 3);

        $this->getJson('/api/v1/portal/student/dashboard')
            ->assertOk()
            ->assertJsonPath('data.attributes.kpis.attendance.attended', 1)
            ->assertJsonPath('data.attributes.kpis.attendance.total', 3);

        $this->getJson('/api/v1/portal/student/report?period=month')
            ->assertOk()
            ->assertJsonPath('data.attributes.attendance.attended', 1)
            ->assertJsonPath('data.attributes.attendance.total', 3);
    }

    #[Test]
    public function a_granted_school_badge_appears_unlocked_and_matches_the_count(): void
    {
        foreach (['اجتياز المستوى 1', 'اجتياز المستوى 2', 'اجتياز المستوى 3', 'اجتياز المستوى 4'] as $name) {
            Badge::factory()->active()->create(['name_ar' => $name]);
        }
        $schoolBadge = SchoolBadge::query()->create([
            'institution_id' => $this->school->id,
            'name' => 'نجمة الأسبوع',
            'status' => SchoolBadge::AVAILABLE,
            'approval_status' => SchoolBadge::APPROVED,
        ]);
        BadgeAward::query()->create([
            'school_badge_id' => $schoolBadge->id,
            'learner_id' => $this->student->id,
            'learner_group_id' => $this->group->id,
            'awarded_by' => $this->teacher->user_id,
            'reason' => 'أداء ممتاز',
            'awarded_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/portal/student/progress')->assertOk();
        $badges = collect($response->json('data.attributes.badges'));

        $this->assertSame(1, $response->json('data.attributes.badges_unlocked'));
        $this->assertSame(1, $badges->where('unlocked', true)->count());
        $this->assertTrue($badges->contains(fn (array $badge): bool => $badge['name'] === 'نجمة الأسبوع' && $badge['unlocked'] === true));
    }

    #[Test]
    public function a_voice_message_is_stored_from_an_upload(): void
    {
        $thread = $this->thread();
        $upload = LearnerUpload::query()->create([
            'learner_id' => $this->student->id,
            'institution_id' => $this->school->id,
            'purpose' => 'message_audio',
            'path' => 'learner-uploads/'.$this->student->id.'/voice.webm',
            'mime' => 'audio/webm',
            'size' => 1200,
            'duration_sec' => 5,
        ]);
        Storage::disk('public')->put($upload->path, 'voice');

        $this->postJson('/api/v1/portal/student/threads/'.$thread->id.'/messages', [
            'upload_id' => $upload->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.attributes.audio_url', fn ($url): bool => is_string($url) && $url !== '');

        $this->post('/api/v1/portal/student/threads/'.$thread->id.'/messages', [
            'audio' => UploadedFile::fake()->create('reply.webm', 20, 'audio/webm'),
            'duration_sec' => 4,
        ], ['Accept' => 'application/vnd.api+json'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.audio_url', fn ($url): bool => is_string($url) && $url !== '');
    }

    #[Test]
    public function the_pinned_course_opens_first_and_the_sample_lesson_has_content(): void
    {
        $levels = Course::factory()->published()->create([
            'name' => 'بارق المستويات',
            'code' => 'LVL',
            'is_pinned' => false,
        ]);
        $this->school->courses()->attach($levels->id, ['is_enabled' => true, 'enabled_at' => now()]);
        Enrollment::factory()->create([
            'learner_id' => $this->student->id,
            'course_id' => $levels->id,
        ]);

        $this->getJson('/api/v1/portal/student/courses')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.code', 'BRQ');

        $this->getJson('/api/v1/portal/student/resume')
            ->assertOk()
            ->assertJsonPath('data.attributes.course_code', 'BRQ');

        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class, DemoCourseSeeder::class]);
        $mst = Course::query()->where('code', 'MST')->firstOrFail();
        $this->school->courses()->syncWithoutDetaching([$mst->id => ['is_enabled' => true, 'enabled_at' => now()]]);
        Enrollment::factory()->create([
            'learner_id' => $this->student->id,
            'course_id' => $mst->id,
        ]);
        $lesson = Lesson::query()
            ->where('course_version_id', $mst->published_version_id)
            ->where('code', 'L1-01-01')
            ->firstOrFail();
        $lesson->elements()->delete();
        $this->seed(BareqSampleLessonSeeder::class);

        $visible = Division::query()
            ->where('course_version_id', $mst->published_version_id)
            ->where('is_visible_to_students', true)
            ->exists();
        if (! $visible) {
            Division::query()
                ->where('course_version_id', $mst->published_version_id)
                ->update(['is_visible_to_students' => true]);
        }

        $this->getJson('/api/v1/portal/student/courses/MST/lessons/L1-01-01')
            ->assertOk()
            ->assertJsonPath('data.attributes.elements.0.title', fn ($title): bool => is_string($title) && $title !== '');
    }

    private function thread(): TeacherThread
    {
        return TeacherThread::query()->create([
            'institution_id' => $this->school->id,
            'teacher_member_id' => $this->teacher->id,
            'learner_group_id' => $this->group->id,
            'participant_role' => 'student',
            'participant_user_id' => $this->student->user_id,
            'learner_id' => $this->student->id,
            'subject' => 'الدرس',
            'last_message_at' => now(),
        ]);
    }

    private function endedSession(string $title, mixed $start): TeacherSession
    {
        return TeacherSession::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'title' => $title,
            'start_at' => $start,
            'end_at' => $start->copy()->addMinutes(45),
            'mode' => 'virtual',
            'recorded' => true,
        ]);
    }
}
