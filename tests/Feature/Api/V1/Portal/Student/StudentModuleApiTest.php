<?php

namespace Tests\Feature\Api\V1\Portal\Student;

use App\Enums\ContentStatus;
use App\Enums\ElementPhase;
use App\Enums\ExamScope;
use App\Enums\ExamSelection;
use App\Enums\GroupTeacherRole;
use App\Enums\TeachingMode;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Division;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\LessonOutcome;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\TeacherGradingItem;
use App\Models\TeacherMessage;
use App\Models\TeacherPost;
use App\Models\TeacherSession;
use App\Models\TeacherSubmission;
use App\Models\TeacherTask;
use App\Models\TeacherThread;
use App\Models\Unit;
use App\Models\User;
use App\Models\VocabularyItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StudentModuleApiTest extends TestCase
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
            'user_id' => User::factory()->learner()->create([
                'email' => 'ali@example.com',
            ])->id,
        ]);
        $this->course = Course::factory()->published()->create([
            'name' => 'بارق',
            'code' => 'BAREQ',
        ]);
        $this->school->courses()->attach($this->course->id, ['is_enabled' => true, 'enabled_at' => now()]);

        $versionId = $this->course->published_version_id;
        $this->level = Division::factory()->create([
            'course_version_id' => $versionId,
            'status' => ContentStatus::Published,
            'code' => 'L1',
            'name' => 'تعلم الحروف',
            'sort_order' => 1,
            'is_visible_to_students' => true,
        ]);
        $this->unit = Unit::factory()->create([
            'course_version_id' => $versionId,
            'division_id' => $this->level->id,
            'status' => ContentStatus::Published,
            'title' => 'أصوات حولي',
            'sort_order' => 1,
        ]);
        $this->lesson = Lesson::factory()->create([
            'course_version_id' => $versionId,
            'unit_id' => $this->unit->id,
            'status' => ContentStatus::Published,
            'code' => 'm',
            'title' => 'صوت م',
            'sort_order' => 1,
        ]);
        $this->element = LessonElement::factory()->create([
            'lesson_id' => $this->lesson->id,
            'course_version_id' => $versionId,
            'status' => ContentStatus::Published,
            'title' => 'تهيأ للدرس',
            'phase' => ElementPhase::WarmUp,
            'sort_order' => 1,
        ]);

        Enrollment::factory()->create([
            'learner_id' => $this->student->id,
            'course_id' => $this->course->id,
            'current_division_uid' => $this->level->uid,
            'current_unit_uid' => $this->unit->uid,
            'progress_percent' => 0,
        ]);

        $this->teacher = InstitutionMember::factory()->create([
            'institution_id' => $this->school->id,
            'user_id' => User::factory()->school()->create(['name' => 'هدى سالم'])->id,
        ]);
        $this->group = LearnerGroup::factory()->create([
            'institution_id' => $this->school->id,
            'course_id' => $this->course->id,
            'name' => 'بارق L1-أ',
            'promo_code' => 'BQL1A234',
            'teaching_mode' => TeachingMode::Hybrid,
        ]);
        $this->group->syncDivisions([$this->level->uid]);
        $this->group->teachers()->attach($this->teacher->id, ['role' => GroupTeacherRole::Lead->value]);
        $this->group->learners()->attach($this->student->id);

        Sanctum::actingAs($this->student->user, ['learner', 'portal:student']);
    }

    #[Test]
    public function dashboard_resume_and_active_course_use_the_enrolled_course(): void
    {
        $this->getJson('/api/v1/portal/student/dashboard')
            ->assertOk()
            ->assertJsonPath('data.type', 'student_dashboard')
            ->assertJsonPath('data.attributes.student_name', 'علي')
            ->assertJsonPath('data.attributes.resume.lesson_uid', $this->lesson->uid);

        $this->getJson('/api/v1/portal/student/resume')
            ->assertOk()
            ->assertJsonPath('data.attributes.course_id', $this->course->id)
            ->assertJsonPath('data.attributes.lesson_uid', $this->lesson->uid)
            ->assertJsonPath('data.attributes.element_uid', $this->element->uid);

        $this->postJson('/api/v1/portal/student/active-course', ['course_id' => $this->course->id])
            ->assertOk()
            ->assertJsonPath('data.attributes.course_id', $this->course->id);

        $this->getJson('/api/v1/portal/student/courses/bareq/tree')
            ->assertOk()
            ->assertJsonPath('data.attributes.divisions.0.uid', $this->level->uid);
    }

    #[Test]
    public function the_player_aliases_open_start_complete_and_submit_an_element(): void
    {
        $this->getJson('/api/v1/portal/student/lessons/'.$this->lesson->uid)
            ->assertOk()
            ->assertJsonPath('data.attributes.elements.0.uid', $this->element->uid);

        $this->postJson('/api/v1/portal/student/elements/'.$this->element->uid.'/start')
            ->assertOk()
            ->assertJsonPath('data.attributes.started', true)
            ->assertJsonPath('data.attributes.completed', false);

        $this->getJson('/api/v1/portal/student/lessons/'.$this->lesson->uid)
            ->assertOk()
            ->assertJsonPath('data.attributes.elements.0.completed', false);

        $this->postJson('/api/v1/portal/student/elements/'.$this->element->uid.'/complete')
            ->assertOk()
            ->assertJsonPath('data.attributes.stars_awarded', 1)
            ->assertJsonPath('data.attributes.lesson_complete', true);

        $this->postJson('/api/v1/portal/student/elements/'.$this->element->uid.'/complete')
            ->assertOk()
            ->assertJsonPath('data.attributes.stars_awarded', 0);

        $item = TeacherGradingItem::query()->create([
            'institution_id' => $this->school->id,
            'member_id' => $this->teacher->id,
            'course_id' => $this->course->id,
            'lesson_id' => $this->lesson->id,
            'title' => 'انطق معي',
            'prompt' => 'سجّل صوتك',
            'response_types' => ['audio', 'text'],
            'grading_mode' => 'skill_scale',
            'published' => true,
        ]);
        $item->groups()->sync([$this->group->id]);

        $this->postJson('/api/v1/portal/student/elements/'.$this->element->uid.'/submit', [
            'text' => 'مَ',
        ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'submissions');
    }

    #[Test]
    public function stories_quizzes_can_dos_and_feedback_follow_the_player_spec(): void
    {
        $story = LessonElement::factory()->create([
            'lesson_id' => $this->lesson->id,
            'course_version_id' => $this->course->published_version_id,
            'status' => ContentStatus::Published,
            'title' => 'قصة',
            'sort_order' => 2,
            'data' => [
                'pages' => [
                    ['text' => 'هَذِهِ مَوْزَةٌ', 'gloss' => 'This is a banana.'],
                ],
            ],
        ]);

        $this->getJson('/api/v1/portal/student/stories/'.$story->uid)
            ->assertOk()
            ->assertJsonPath('data.attributes.pages.0.text', 'هَذِهِ مَوْزَةٌ');

        $this->postJson('/api/v1/portal/student/stories/'.$story->uid.'/complete')
            ->assertOk()
            ->assertJsonPath('data.attributes.lesson_complete', false);

        $exam = Exam::factory()->create([
            'course_id' => $this->course->id,
            'scope' => ExamScope::Lesson,
            'lesson_uid' => $this->lesson->uid,
            'title' => 'اختبر نفسك',
            'selection_method' => ExamSelection::Manual,
            'status' => ContentStatus::Published,
            'pass_threshold' => 80,
            'max_attempts' => 3,
        ]);
        $question = Question::factory()->published()->create([
            'course_id' => $this->course->id,
            'prompt' => 'ما هذا؟',
        ]);
        $correct = QuestionOption::factory()->correct()->create([
            'question_id' => $question->id,
            'text' => 'كتاب',
            'sort_order' => 1,
        ]);
        $exam->questions()->attach($question->id, ['sort_order' => 1]);

        $attemptId = $this->postJson('/api/v1/portal/student/quizzes/'.$exam->id.'/attempts')
            ->assertCreated()
            ->assertJsonPath('data.attributes.questions.0.id', $question->id)
            ->json('data.id');

        $this->postJson('/api/v1/portal/student/quiz-attempts/'.$attemptId.'/answers', [
            'question_id' => $question->id,
            'answer' => ['option_id' => $correct->id],
        ])->assertOk();

        $this->postJson('/api/v1/portal/student/quiz-attempts/'.$attemptId.'/finish')
            ->assertOk()
            ->assertJsonPath('data.attributes.passed', true)
            ->assertJsonPath('data.attributes.correct', 1)
            ->assertJsonPath('data.attributes.total', 1);

        $this->getJson('/api/v1/portal/student/quiz-attempts/'.$attemptId)
            ->assertOk()
            ->assertJsonPath('data.attributes.passed', true);

        $outcome = LessonOutcome::factory()->create([
            'lesson_id' => $this->lesson->id,
            'course_version_id' => $this->course->published_version_id,
            'status' => ContentStatus::Published,
            'text' => 'أستطيع تمييز صوت م',
        ]);

        $this->postJson('/api/v1/portal/student/can-dos/'.$outcome->uid.'/self-rating', [
            'rating' => 'easy',
        ])
            ->assertOk()
            ->assertJsonPath('data.attributes.rating', 'easy');

        $item = TeacherGradingItem::query()->create([
            'institution_id' => $this->school->id,
            'member_id' => $this->teacher->id,
            'course_id' => $this->course->id,
            'lesson_id' => $this->lesson->id,
            'title' => 'اكتب',
            'response_types' => ['text'],
            'grading_mode' => 'skill_scale',
            'published' => true,
        ]);
        $item->criteria()->create(['label' => 'الشكل واضح', 'sort_order' => 0]);
        $submission = TeacherSubmission::query()->create([
            'institution_id' => $this->school->id,
            'grading_item_id' => $item->id,
            'learner_id' => $this->student->id,
            'learner_group_id' => $this->group->id,
            'type' => 'text',
            'status' => 'graded',
            'body' => 'مَ',
            'submitted_at' => now()->subHour(),
            'graded_at' => now(),
            'grade' => [
                'criteria_met' => [(string) $item->criteria()->first()->id],
                'comment_text' => 'أحسنت',
                'next_step' => 'أعد كتابة الحرف',
            ],
        ]);

        $this->getJson('/api/v1/portal/student/submissions/'.$submission->id.'/feedback')
            ->assertOk()
            ->assertJsonPath('data.attributes.comment_text', 'أحسنت')
            ->assertJsonPath('data.attributes.criteria.0.met', true)
            ->assertJsonMissingPath('data.attributes.verdict');
    }

    #[Test]
    public function review_week_sessions_and_announcements_are_available(): void
    {
        $word = VocabularyItem::query()->create([
            'course_version_id' => $this->course->published_version_id,
            'uid' => (string) Str::ulid(),
            'status' => ContentStatus::Published,
            'division_id' => $this->level->id,
            'word' => 'مشط',
            'word_vocalized' => 'مِشْطٌ',
            'has_human_audio' => true,
        ]);

        $this->getJson('/api/v1/portal/student/review')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.word', 'مِشْطٌ');

        $this->postJson('/api/v1/portal/student/review/'.$word->id, ['known' => true])
            ->assertOk()
            ->assertJsonPath('data.attributes.known', true);

        $this->postJson('/api/v1/portal/student/review/complete')
            ->assertOk()
            ->assertJsonPath('data.attributes.reviewed', 1);

        TeacherTask::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'item_id' => $this->element->uid,
            'item_kind' => 'element',
            'title' => 'مهمة اليوم',
            'kind' => 'core',
            'audience' => 'all',
            'start_at' => now()->startOfDay(),
        ]);

        $session = TeacherSession::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'title' => 'حصة صوت م',
            'start_at' => now()->addMinutes(5),
            'end_at' => now()->addMinutes(50),
            'mode' => 'virtual',
            'recorded' => true,
        ]);

        $this->getJson('/api/v1/portal/student/week')
            ->assertOk()
            ->assertJsonPath('data.attributes.tasks.0.title', 'مهمة اليوم')
            ->assertJsonPath('data.attributes.sessions.0.id', $session->id);

        $this->getJson('/api/v1/portal/student/sessions')
            ->assertOk()
            ->assertJsonPath('data.0.id', (string) $session->id);

        $this->get('/api/v1/portal/student/sessions/'.$session->id.'/ics')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=UTF-8');

        $join = $this->postJson('/api/v1/portal/student/sessions/'.$session->id.'/join');
        if (blank(config('kalemon.bbb.url')) || blank(config('kalemon.bbb.secret'))) {
            $join->assertStatus(503);
        } else {
            $join->assertOk()->assertJsonPath('data.attributes.join_url', fn ($url): bool => is_string($url) && $url !== '');
        }

        $post = TeacherPost::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'author_member_id' => $this->teacher->id,
            'body' => 'غدًا نراجع صوت م',
            'type' => 'announcement',
        ]);

        $this->getJson('/api/v1/portal/student/group/announcements')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.body', 'غدًا نراجع صوت م')
            ->assertJsonPath('data.0.attributes.read', false);

        $this->postJson('/api/v1/portal/student/group/announcements/'.$post->id.'/read')
            ->assertOk()
            ->assertJsonPath('data.attributes.read', true);
    }

    #[Test]
    public function messages_progress_certificates_account_and_help_work(): void
    {
        $thread = TeacherThread::query()->create([
            'institution_id' => $this->school->id,
            'teacher_member_id' => $this->teacher->id,
            'learner_group_id' => $this->group->id,
            'participant_role' => 'student',
            'participant_user_id' => $this->student->user_id,
            'learner_id' => $this->student->id,
            'subject' => 'الدرس',
            'last_message_at' => now(),
        ]);
        TeacherMessage::query()->create([
            'teacher_thread_id' => $thread->id,
            'sender_user_id' => $this->teacher->user_id,
            'direction' => 'out',
            'body' => 'أحسنت يا علي',
            'original_locale' => 'ar',
        ]);

        $this->getJson('/api/v1/portal/student/threads')
            ->assertOk()
            ->assertJsonPath('data.0.id', (string) $thread->id);

        $this->getJson('/api/v1/portal/student/threads/'.$thread->id.'/messages')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.body', 'أحسنت يا علي');

        $this->postJson('/api/v1/portal/student/threads/'.$thread->id.'/messages', [
            'body' => 'شكراً، فهمتُ',
        ])->assertCreated();

        $this->postJson('/api/v1/portal/student/threads/'.$thread->id.'/read')
            ->assertOk();

        $this->getJson('/api/v1/portal/student/quick-replies')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.text', 'شكراً، فهمتُ 🙂');

        $this->getJson('/api/v1/portal/student/progress')
            ->assertOk()
            ->assertJsonPath('data.type', 'student_progress')
            ->assertJsonPath('data.attributes.stars', 0);

        $certificate = Certificate::query()->create([
            'institution_id' => $this->school->id,
            'learner_id' => $this->student->id,
            'learner_group_id' => $this->group->id,
            'student_name' => 'علي',
            'group_name' => $this->group->name,
            'course_id' => $this->course->id,
            'type' => 'excellence',
            'title' => 'شهادة تميز',
            'description' => 'أنهى الوحدة',
            'issued_by_type' => 'teacher',
            'issued_by' => $this->teacher->user_id,
            'approval_status' => 'approved',
            'issued_at' => now(),
            'status' => 'new',
            'template' => ['school_display_name' => 'مدرسة الرواد', 'colors' => ['primary' => '#163545', 'accent' => '#f0c419', 'background' => '#ffffff'], 'signatories' => []],
        ]);

        $this->getJson('/api/v1/portal/student/certificates')
            ->assertOk()
            ->assertJsonPath('data.0.id', (string) $certificate->id);

        $this->get('/api/v1/portal/student/certificates/'.$certificate->id.'/download')
            ->assertOk();

        $this->postJson('/api/v1/portal/student/certificates/'.$certificate->id.'/share')
            ->assertOk()
            ->assertJsonPath('data.attributes.share_url', fn ($url): bool => is_string($url) && $url !== '');

        $this->getJson('/api/v1/portal/student/report?period=month')
            ->assertOk()
            ->assertJsonPath('data.type', 'student_report');

        $this->getJson('/api/v1/portal/student/activity')
            ->assertOk()
            ->assertJsonPath('data.type', 'student_activity');

        $this->student->user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'portal',
            'data' => ['type' => 'task', 'title' => 'مهمة اليوم', 'body' => 'افتح المهمة'],
        ]);

        $unread = $this->getJson('/api/v1/portal/student/notifications?filter=unread')
            ->assertOk()
            ->assertJsonPath('meta.unread', fn (int $count): bool => $count >= 1);
        $notificationId = collect($unread->json('data'))
            ->first(fn (array $row): bool => ($row['attributes']['title'] ?? '') === 'مهمة اليوم')['id'];

        $this->postJson('/api/v1/portal/student/notifications/'.$notificationId.'/read')
            ->assertOk()
            ->assertJsonPath('data.attributes.read', true);

        $this->postJson('/api/v1/portal/student/notifications/read-all')
            ->assertOk();

        $this->getJson('/api/v1/portal/student/account')
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'علي')
            ->assertJsonPath('data.attributes.email', 'ali@example.com');

        $this->putJson('/api/v1/portal/student/preferences', [
            'gloss_lang' => 'ar',
            'ui_lang' => 'en',
            'timezone' => 'Asia/Riyadh',
        ])
            ->assertOk()
            ->assertJsonPath('data.attributes.preferences.gloss_lang', 'ar')
            ->assertJsonPath('data.attributes.preferences.timezone', 'Asia/Riyadh');

        $this->postJson('/api/v1/portal/student/password', [
            'current' => 'password',
            'new' => 'NewPassword1!',
        ])->assertOk();

        $this->postJson('/api/v1/portal/student/support-tickets', [
            'topic' => 'lesson',
            'body' => 'لا أستطيع فتح الدرس',
        ])
            ->assertCreated()
            ->assertJsonPath('data.attributes.topic', 'lesson');

        $this->post('/api/v1/portal/student/uploads', [
            'purpose' => 'recording',
            'file' => UploadedFile::fake()->create('voice.webm', 20, 'audio/webm'),
        ], ['Accept' => 'application/vnd.api+json'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.purpose', 'recording');
    }

    #[Test]
    public function tasks_can_be_filtered_by_bucket(): void
    {
        TeacherTask::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'item_id' => $this->element->uid,
            'item_kind' => 'element',
            'title' => 'مهمة اليوم',
            'kind' => 'core',
            'audience' => 'all',
            'start_at' => now()->startOfDay(),
        ]);
        TeacherTask::query()->create([
            'institution_id' => $this->school->id,
            'learner_group_id' => $this->group->id,
            'created_by_member_id' => $this->teacher->id,
            'item_id' => $this->element->uid,
            'item_kind' => 'element',
            'title' => 'مهمة قادمة',
            'kind' => 'core',
            'audience' => 'all',
            'start_at' => now()->addDays(3),
        ]);

        $this->getJson('/api/v1/portal/student/tasks?filter=today')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.title', 'مهمة اليوم');
    }
}
