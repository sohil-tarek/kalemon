<?php

namespace Tests\Feature\Api\V1\Portal\Teacher;

use App\Enums\ContentStatus;
use App\Models\Axis;
use App\Models\Course;
use App\Models\Division;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\SchoolBadge;
use App\Models\TeacherGradingItem;
use App\Models\TeacherSubmission;
use App\Models\Unit;
use App\Models\UnitOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TeacherModuleAdditionsTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $teacher;

    private Course $course;

    private LearnerGroup $group;

    private Learner $student;

    private Lesson $lesson;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('kalemon.media.disk'));
        $this->withHeader('Accept-Language', 'ar');
        $this->school = Institution::factory()->create([
            'certificate_issue_policy' => 'teacher_free',
            'badge_upload_policy' => 'free',
        ]);
        $this->teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        $this->course = Course::factory()->published()->create(['name' => 'بارق']);
        $version = $this->course->publishedVersion;
        $division = Division::factory()->create(['course_version_id' => $version->id, 'name' => 'المستوى الثاني']);
        $unit = Unit::factory()->create(['course_version_id' => $version->id, 'division_id' => $division->id, 'title' => 'أسرتي']);
        $this->lesson = Lesson::factory()->create(['course_version_id' => $version->id, 'unit_id' => $unit->id, 'title' => 'مفردات الأسرة']);
        $this->group = LearnerGroup::factory()->create([
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'name' => 'بارق L2-أ',
        ]);
        $this->group->teachers()->attach($this->teacher->id, ['role' => 'lead']);
        $this->student = Learner::factory()->student($this->school)->create(['name' => 'عائشة يونس']);
        $this->group->learners()->attach($this->student->id);

        Sanctum::actingAs($this->teacher->user, ['school', 'portal:teacher']);
    }

    #[Test]
    public function the_dashboard_returns_the_counts_the_page_renders(): void
    {
        $this->getJson('/api/v1/portal/teacher/dashboard')
            ->assertOk()
            ->assertJsonPath('data.attributes.today', now()->toDateString())
            ->assertJsonPath('data.attributes.attention.grading.pending_count', 0)
            ->assertJsonPath('data.attributes.attention.at_risk.count', 0)
            ->assertJsonPath('data.attributes.weekly_tasks.0.empty_reason', 'blended_no_tasks');
    }

    #[Test]
    public function a_teacher_can_save_session_attendance(): void
    {
        $sessionId = $this->postJson('/api/v1/portal/teacher/sessions', [
            'group_id' => $this->group->id,
            'title' => 'القراءة الجهرية',
            'start_at' => now()->subHour()->toIso8601String(),
            'end_at' => now()->subMinutes(20)->toIso8601String(),
            'mode' => 'virtual',
            'recorded' => true,
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/portal/teacher/sessions/'.$sessionId.'/attendance', [
            'records' => [
                ['student_id' => $this->student->id, 'status' => 'late', 'note' => 'وصل متأخراً'],
            ],
        ])->assertOk()->assertJsonPath('data.attributes.students.0.status', 'late');

        $this->patchJson('/api/v1/portal/teacher/sessions/'.$sessionId.'/attendance', [
            'records' => [
                ['student_id' => $this->student->id, 'status' => 'present'],
            ],
        ])->assertOk()->assertJsonPath('data.attributes.students.0.status', 'present');
    }

    #[Test]
    public function a_teacher_can_upload_a_file_for_a_named_purpose(): void
    {
        $this->post('/api/v1/portal/teacher/uploads', [
            'purpose' => 'post_attachment',
            'file' => UploadedFile::fake()->create('note.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/vnd.api+json'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.mime', 'application/pdf');
    }

    #[Test]
    public function a_teacher_can_grade_and_reopen_a_submission(): void
    {
        $itemId = $this->postJson('/api/v1/portal/teacher/grading-items', [
            'title' => 'شجرة أسرتي',
            'prompt' => 'اكتب عن أسرتك',
            'course_id' => $this->course->id,
            'response_types' => ['text'],
            'grading_mode' => 'skill_scale',
            'criteria' => ['جملة كاملة عن الأسرة', 'الإملاء سليم', 'يستخدم كلمة من الدرس'],
            'max_attempts' => 8,
            'counts_toward_mastery' => true,
            'lesson_id' => $this->lesson->id,
            'group_ids' => [$this->group->id],
            'published' => true,
        ])->assertCreated()->json('data.id');

        $item = TeacherGradingItem::query()->findOrFail($itemId);
        $submission = TeacherSubmission::query()->create([
            'institution_id' => $this->school->id,
            'grading_item_id' => $item->id,
            'learner_id' => $this->student->id,
            'learner_group_id' => $this->group->id,
            'type' => 'text',
            'attempt' => 1,
            'status' => 'pending',
            'body' => 'هذه أسرتي',
            'submitted_at' => now(),
        ]);

        $this->getJson('/api/v1/portal/teacher/submissions/pending-count')
            ->assertOk()
            ->assertJsonPath('data.attributes.count', 1);

        $this->getJson('/api/v1/portal/teacher/submissions?status=pending')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.student_name', 'عائشة يونس');

        $this->postJson('/api/v1/portal/teacher/submissions/'.$submission->id.'/grade', [
            'criteria_met' => $item->criteria()->pluck('id')->map(fn ($id) => (string) $id)->all(),
            'comment_text' => 'أحسنت',
        ])->assertOk()
            ->assertJsonPath('data.attributes.verdict', 'mastered')
            ->assertJsonPath('data.attributes.counts_toward_mastery', true);

        $this->getJson('/api/v1/portal/teacher/submissions/'.$submission->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.grade.comment_text', 'أحسنت');

        $this->postJson('/api/v1/portal/teacher/submissions/'.$submission->id.'/reopen')
            ->assertOk()
            ->assertJsonPath('data.attributes.attempt', 2);
    }

    #[Test]
    public function a_teacher_can_create_sample_submissions_for_the_grading_page(): void
    {
        $this->postJson('/api/v1/portal/teacher/submissions/samples')
            ->assertCreated()
            ->assertJsonPath('meta.counts.pending', 2)
            ->assertJsonPath('meta.counts.graded', 1)
            ->assertJsonPath('meta.counts.supervisor', 1);

        $pending = $this->getJson('/api/v1/portal/teacher/submissions?status=pending')
            ->assertOk()
            ->assertJsonPath('meta.counts.pending', 2)
            ->json('data');

        $this->assertCount(2, $pending);
        $this->assertSame('عائشة يونس', $pending[0]['attributes']['student_name']);
        $this->assertSame('شجرة أسرتي', $pending[0]['attributes']['title']);
        $this->assertContains($pending[0]['attributes']['response_type'], ['text', 'audio']);
        $this->assertSame('بارق', $pending[0]['attributes']['course_name']);

        $this->postJson('/api/v1/portal/teacher/submissions/samples')
            ->assertOk()
            ->assertJsonPath('meta.created', 0);

        $this->assertSame(4, TeacherSubmission::query()->count());
    }

    #[Test]
    public function a_teacher_can_manage_library_quizzes_and_resources(): void
    {
        $quizId = $this->postJson('/api/v1/portal/teacher/quizzes', [
            'title' => 'اختبار قصير',
            'kind' => 'quiz',
            'duration_min' => 10,
            'course_id' => $this->course->id,
            'lesson_id' => $this->lesson->id,
            'group_ids' => [$this->group->id],
            'questions' => [
                ['prompt' => 'ما هذا؟', 'options' => ['أسرة', 'بيت'], 'correct' => 0],
            ],
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/portal/teacher/quizzes/'.$quizId.'/publish')->assertOk()
            ->assertJsonPath('data.attributes.published', true);

        $resourceId = $this->postJson('/api/v1/portal/teacher/resources', [
            'title' => 'ملف الأسرة',
            'kind' => 'link',
            'url' => 'https://example.com/family',
            'course_id' => $this->course->id,
            'lesson_id' => $this->lesson->id,
            'group_ids' => [$this->group->id],
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/portal/teacher/resources/'.$resourceId.'/share-school')
            ->assertOk()
            ->assertJsonPath('data.attributes.school_library', 'pending');

        $this->getJson('/api/v1/portal/teacher/curriculum?course_id='.$this->course->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.levels.0.units.0.lessons.0.title', 'مفردات الأسرة');

        $this->getJson('/api/v1/portal/teacher/curriculum/lessons/'.$this->lesson->id.'/items')
            ->assertOk();

        $this->getJson('/api/v1/portal/teacher/curriculum/lessons/'.$this->lesson->uid)
            ->assertOk()
            ->assertJsonPath('data.attributes.title', 'مفردات الأسرة');
    }

    #[Test]
    public function a_teacher_can_stop_and_delete_an_own_unused_badge(): void
    {
        $this->getJson('/api/v1/portal/teacher/badges/policy')
            ->assertOk()
            ->assertJsonPath('data.attributes.requires_approval', false);

        $badge = SchoolBadge::query()->create([
            'institution_id' => $this->school->id,
            'name' => 'قارئ',
            'approval_status' => 'approved',
            'status' => 'available',
            'uploaded_by_member_id' => $this->teacher->id,
        ]);

        $this->postJson('/api/v1/portal/teacher/badges/s'.$badge->id.'/stop')->assertOk();
        $this->postJson('/api/v1/portal/teacher/badges/s'.$badge->id.'/resume')->assertOk();
        $this->deleteJson('/api/v1/portal/teacher/badges/s'.$badge->id)->assertNoContent();
    }

    #[Test]
    public function a_teacher_can_revoke_a_certificate_they_issued(): void
    {
        $id = $this->postJson('/api/v1/portal/teacher/certificates', [
            'student_id' => $this->student->id,
            'reason' => 'تميّز في القراءة',
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/portal/teacher/certificates/'.$id.'/revoke', ['reason' => 'صدرت بالخطأ'])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'revoked');
    }

    #[Test]
    public function a_teacher_can_broadcast_delete_a_student_thread_and_save_a_message_template(): void
    {
        $this->postJson('/api/v1/portal/teacher/messages/broadcast', [
            'group_id' => $this->group->id,
            'audience' => 'students',
            'subject' => 'تذكير',
            'body' => 'واجب اليوم',
        ])->assertCreated()->assertJsonPath('meta.created', 1);

        $threadId = $this->getJson('/api/v1/portal/teacher/threads')->assertOk()->json('data.0.id');
        $this->deleteJson('/api/v1/portal/teacher/threads/'.$threadId)->assertNoContent();
        $this->getJson('/api/v1/portal/teacher/threads')->assertOk()->assertJsonCount(0, 'data');

        $templateId = $this->postJson('/api/v1/portal/teacher/message-templates', [
            'title' => 'تذكير',
            'body' => 'لا تنس الواجب',
        ])->assertCreated()->json('data.id');

        $this->getJson('/api/v1/portal/teacher/message-templates')
            ->assertOk()
            ->assertJsonPath('data.0.id', (string) $templateId);
    }

    #[Test]
    public function a_task_can_be_rescheduled_with_patch_and_reassigned_with_put(): void
    {
        $element = LessonElement::factory()->create([
            'course_version_id' => $this->course->published_version_id,
            'lesson_id' => $this->lesson->id,
            'title' => 'تدرب',
        ]);

        $taskId = $this->postJson('/api/v1/portal/teacher/tasks', [
            'group_id' => $this->group->id,
            'kind' => 'core',
            'audience' => 'all',
            'item_ids' => [$element->uid],
            'start_at' => '2026-12-22T08:00:00Z',
        ])->assertCreated()->json('data.0.id');

        $this->putJson('/api/v1/portal/teacher/tasks/'.$taskId, [
            'audience' => 'selected',
            'student_ids' => [$this->student->id],
            'start_at' => '2026-12-23T08:00:00Z',
        ])->assertOk()->assertJsonPath('data.attributes.audience', 'selected');
    }

    #[Test]
    public function a_mastered_grade_raises_the_skill_in_the_skill_map(): void
    {
        $outcomes = [];
        foreach (['W', 'R'] as $code) {
            $outcomes[$code] = UnitOutcome::factory()->create([
                'course_version_id' => $this->lesson->course_version_id,
                'status' => ContentStatus::Published,
                'unit_id' => $this->lesson->unit_id,
                'axis_id' => Axis::query()->where('course_id', $this->group->course_id)->where('code', $code)->value('id')
                    ?? Axis::factory()->create(['course_id' => $this->group->course_id, 'code' => $code])->id,
            ]);
        }
        $itemId = $this->postJson('/api/v1/portal/teacher/grading-items', [
            'title' => 'شجرة أسرتي',
            'course_id' => $this->group->course_id,
            'lesson_id' => $this->lesson->id,
            'response_types' => ['text'],
            'grading_mode' => 'skill_scale',
            'criteria' => ['جملة كاملة'],
            'counts_toward_mastery' => true,
            'group_ids' => [$this->group->id],
            'published' => true,
        ])->assertCreated()->assertJsonPath('data.attributes.skill', null)->json('data.id');
        $submission = TeacherSubmission::query()->create([
            'institution_id' => $this->school->id,
            'grading_item_id' => $itemId,
            'learner_id' => $this->student->id,
            'learner_group_id' => $this->group->id,
            'type' => 'text',
            'attempt' => 1,
            'status' => 'pending',
            'submitted_at' => now(),
        ]);
        $criterion = (string) TeacherGradingItem::query()->findOrFail($itemId)->criteria()->value('id');
        $grade = fn (array $met) => $this->postJson("/api/v1/portal/teacher/submissions/{$submission->id}/grade", ['criteria_met' => $met])->assertOk();
        $assertSkills = function (string $writing, string $reading): void {
            $skills = collect($this->getJson("/api/v1/portal/teacher/groups/{$this->group->id}/skill-map")->assertOk()->json('data.attributes.students'))
                ->firstWhere('id', $this->student->id)['skills'];
            $this->assertSame([$writing, $reading], [$skills['writing'], $skills['reading']]);
        };

        $grade([]);
        $assertSkills('not_started', 'not_started');
        $grade([$criterion]);
        $assertSkills('exceeded', 'not_started');

        // The teacher can choose the skill; without one it follows what the student sent.
        $this->patchJson("/api/v1/portal/teacher/grading-items/{$itemId}", ['skill' => 'reading'])->assertOk()->assertJsonPath('data.attributes.skill', 'reading');
        $this->patchJson("/api/v1/portal/teacher/grading-items/{$itemId}", ['skill' => 'dancing'])->assertUnprocessable();
        $grade([$criterion]);
        $assertSkills('not_started', 'exceeded');

        // Reopening takes the grade back.
        $this->postJson("/api/v1/portal/teacher/submissions/{$submission->id}/reopen")->assertOk();
        $assertSkills('not_started', 'not_started');
    }
}
