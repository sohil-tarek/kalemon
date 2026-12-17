<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\ChangeState;
use App\Enums\FieldDataKind;
use App\Models\AuditLog;
use App\Models\ContentType;
use App\Models\Course;
use App\Models\Division;
use App\Models\Exam;
use App\Models\ExtractedWidget;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\User;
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
use ZipArchive;

class ContentTreeTest extends TestCase
{
    use RefreshDatabase;

    private Course $levels;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class, DemoCourseSeeder::class]);
        $this->levels = Course::query()->where('code', 'MST')->firstOrFail();
        Sanctum::actingAs(User::query()->where('email', 'mona@kalemon.app')->firstOrFail(), ['platform']);

        $this->postJson("/api/v1/platform/courses/{$this->levels->id}/versions")->assertCreated();
        $this->levels->refresh();
        $this->base = "/api/v1/platform/courses/{$this->levels->id}/versions/draft";
    }

    #[Test]
    public function opening_a_lesson_returns_its_elements(): void
    {
        $lesson = $this->uidOf('lessons', 'L1-01-01');

        $response = $this->getJson("{$this->base}/lessons/{$lesson}")
            ->assertOk()
            ->assertJsonPath('data.attributes.code', 'L1-01-01')
            ->assertJsonCount(16, 'data.relationships.elements.data');

        $elements = collect($response->json('included'))->where('type', 'lesson_elements');

        $this->assertTrue($elements->pluck('attributes.title')->contains('تَهَيَّأ لِلدَّرْسِ'));
        $this->assertTrue($elements->pluck('attributes.title')->contains('اِسْتَمِع وَاكْتَشِف'));
        $this->assertSame(
            'https://kalemon.almotahidaeducation.com/lesson-preview/E01#E01',
            $elements->firstWhere('attributes.title', 'تَهَيَّأ لِلدَّرْسِ')['attributes']['data']['url'],
        );
    }

    #[Test]
    public function an_editor_builds_a_unit_from_scratch_in_the_draft(): void
    {
        $level1 = $this->uidOf('divisions', 'L1');
        $listening = $this->levels->axes()->where('code', 'L')->value('id');

        $unit = $this->postJson("{$this->base}/units", ['division_uid' => $level1, 'code' => 'L1-03', 'title' => 'ألوان', 'dominant_axis_id' => $listening])
            ->assertCreated()
            ->assertJsonPath('data.type', 'units')
            ->assertJsonPath('data.attributes.change_state', 'added')
            ->assertJsonPath('data.attributes.sort_order', 3)
            ->json('data.id');

        $unitOutcome = $this->postJson("{$this->base}/unit-outcomes", ['unit_uid' => $unit, 'axis_id' => $listening, 'text' => 'يميّز أسماء الألوان.'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.code', 'B-L1-03.L')
            ->assertJsonPath('data.attributes.is_gap', true)
            ->json('data.id');

        $this->postJson("{$this->base}/unit-outcomes", ['unit_uid' => $unit, 'axis_id' => $listening, 'text' => 'مكرر'])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'OUTCOME_AXIS_TAKEN');

        $lesson = $this->postJson("{$this->base}/lessons", ['unit_uid' => $unit, 'code' => 'L1-03-01', 'title' => 'الأحمر والأزرق', 'function' => 'core'])
            ->assertCreated()
            ->json('data.id');

        $lessonOutcome = $this->postJson("{$this->base}/lesson-outcomes", ['lesson_uid' => $lesson, 'unit_outcome_uid' => $unitOutcome, 'text' => 'يميّز كلمة أحمر.'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.number', 1)
            ->json('data.id');

        $word = $this->postJson("{$this->base}/vocabulary", ['division_uid' => $level1, 'word' => 'أحمر', 'word_vocalized' => 'أَحْمَرُ', 'has_human_audio' => true])
            ->assertCreated()
            ->json('data.id');

        $vocabularyType = ContentType::query()->where('symbol', 'م')->value('id');
        $this->postJson("{$this->base}/elements", [
            'lesson_uid' => $lesson,
            'content_type_id' => $vocabularyType,
            'lesson_outcome_uid' => $lessonOutcome,
            'title' => 'كلمات الألوان',
            'phase' => 'presentation',
            'data' => ['instructions' => 'اسمع وكرّر.'],
            'vocabulary_item_uids' => [$word],
        ])->assertCreated()
            ->assertJsonPath('data.attributes.vocabulary_item_uids', [$word])
            ->assertJsonPath('data.attributes.data.instructions', 'اسمع وكرّر.');

        $this->getJson("{$this->base}/unit-outcomes/{$unitOutcome}")->assertJsonPath('data.attributes.is_gap', false);

        $this->getJson("{$this->base}/units?filter[division]={$level1}&include=lessons")
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.2.attributes.title', 'ألوان');

        $this->getJson("{$this->base}/lessons/{$lesson}/publish-checks")
            ->assertOk()
            ->assertJsonPath('meta.blocking', [])
            ->assertJsonFragment(['code' => 'OUTCOME_WITHOUT_QUESTIONS']);

        $this->assertSame(6, AuditLog::query()->where('action', 'like', 'content.%_created')->count());
    }

    #[Test]
    public function a_lesson_outcome_must_feed_an_outcome_of_its_own_unit(): void
    {
        $lesson = Lesson::query()->inVersion($this->levels->draft_version_id)->where('code', 'L1-01-01')->firstOrFail();
        $otherUnit = Unit::query()->inVersion($this->levels->draft_version_id)->where('code', 'L1-02')->firstOrFail();
        $foreign = UnitOutcome::query()->create([
            'course_version_id' => $this->levels->draft_version_id, 'status' => 'draft', 'unit_id' => $otherUnit->id,
            'axis_id' => $this->levels->axes()->where('code', 'I')->value('id'), 'code' => 'B-L1-02.I', 'text' => 'x',
        ]);

        $this->postJson("{$this->base}/lesson-outcomes", ['lesson_uid' => $lesson->uid, 'unit_outcome_uid' => $foreign->uid, 'text' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/unit_outcome_uid');
    }

    #[Test]
    public function element_data_is_checked_against_the_content_type(): void
    {
        $lesson = $this->uidOf('lessons', 'L1-01-01');
        $video = ContentType::query()->where('symbol', 'ف')->value('id');

        $this->postJson("{$this->base}/elements", [
            'lesson_uid' => $lesson, 'content_type_id' => $video, 'title' => 'فيديو', 'phase' => 'warm_up',
            'data' => ['video_url' => 'not a url', 'colour' => 'red'],
        ])->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/data/colour'])
            ->assertJsonFragment(['pointer' => '/data/video_url']);

        $kalemonOnlyType = ContentType::factory()->create();
        $this->postJson("{$this->base}/elements", ['lesson_uid' => $lesson, 'content_type_id' => $kalemonOnlyType->id, 'title' => 'x', 'phase' => 'practice'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/content_type_id');
    }

    #[Test]
    public function editing_copied_content_marks_it_and_its_unit_as_modified(): void
    {
        $lesson = $this->uidOf('lessons', 'L1-01-01');
        $element = LessonElement::query()->inVersion($this->levels->draft_version_id)->where('title', 'اِسْتَمِع وَاكْتَشِف')->firstOrFail();

        $this->patchJson("{$this->base}/elements/{$element->uid}", ['data' => ['duration' => 90]])
            ->assertOk()
            ->assertJsonPath('data.attributes.data.duration', 90)
            ->assertJsonPath('data.attributes.data.video_url', 'https://bareq-l1.bareq.me/media/video7/E02.mp4');

        $draftLesson = Lesson::query()->inVersion($this->levels->draft_version_id)->where('uid', $lesson)->firstOrFail();
        $this->assertSame(ChangeState::Modified, $draftLesson->change_state);
        $this->assertSame(ChangeState::Modified, $draftLesson->unit->change_state);
        $this->assertSame(ChangeState::Unchanged, Unit::query()->inVersion($this->levels->draft_version_id)->where('code', 'L1-02')->firstOrFail()->change_state);

        $changes = $this->getJson("/api/v1/platform/courses/{$this->levels->id}/versions/compare")->json('meta.changes');
        $this->assertSame(['data'], $changes['lesson_elements']['modified'][0]['fields']);
    }

    #[Test]
    public function published_content_cannot_be_changed_or_deleted_only_archived(): void
    {
        $published = "/api/v1/platform/courses/{$this->levels->id}/versions/published";
        $lesson = $this->uidOf('lessons', 'L1-01-01');

        $this->patchJson("{$published}/lessons/{$lesson}", ['title' => 'x'])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'VERSION_NOT_EDITABLE');

        $this->deleteJson("{$this->base}/lessons/{$lesson}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'CANNOT_DELETE_PUBLISHED');

        $this->postJson("{$this->base}/lessons/{$lesson}/archive")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'archived');

        $this->postJson("{$this->base}/lessons/{$lesson}/restore")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'published');
    }

    #[Test]
    public function a_new_unit_is_deleted_with_everything_under_it(): void
    {
        $unit = $this->postJson("{$this->base}/units", ['division_uid' => $this->uidOf('divisions', 'L2'), 'code' => 'L2-01', 'title' => 'جديدة'])->json('data.id');
        $lesson = $this->postJson("{$this->base}/lessons", ['unit_uid' => $unit, 'code' => 'L2-01-01', 'title' => 'درس'])->json('data.id');
        $this->postJson("{$this->base}/elements", ['lesson_uid' => $lesson, 'content_type_id' => ContentType::query()->where('symbol', 'ح')->value('id'), 'title' => 'تحدّث', 'phase' => 'practice'])->assertCreated();

        $this->deleteJson("{$this->base}/units/{$unit}")->assertNoContent();

        $this->assertSame(0, Lesson::query()->where('uid', $lesson)->count());
        $this->getJson("{$this->base}/units/{$unit}")->assertNotFound();
    }

    #[Test]
    public function an_outcome_that_is_still_used_cannot_be_deleted(): void
    {
        $unit = $this->postJson("{$this->base}/units", ['division_uid' => $this->uidOf('divisions', 'L2'), 'code' => 'L2-02', 'title' => 'x'])->json('data.id');
        $outcome = $this->postJson("{$this->base}/unit-outcomes", ['unit_uid' => $unit, 'axis_id' => $this->levels->axes()->where('code', 'R')->value('id'), 'text' => 'x'])->json('data.id');
        $lesson = $this->postJson("{$this->base}/lessons", ['unit_uid' => $unit, 'code' => 'L2-02-01', 'title' => 'x'])->json('data.id');
        $this->postJson("{$this->base}/lesson-outcomes", ['lesson_uid' => $lesson, 'unit_outcome_uid' => $outcome, 'text' => 'x'])->assertCreated();

        $this->deleteJson("{$this->base}/unit-outcomes/{$outcome}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'OUTCOME_IN_USE');
    }

    #[Test]
    public function lessons_are_reordered_within_one_unit(): void
    {
        $lessons = Lesson::query()->inVersion($this->levels->draft_version_id)->where('code', 'like', 'L1-01-%')->orderBy('sort_order')->pluck('uid')->all();

        $this->postJson("{$this->base}/lessons/reorder", ['uids' => array_reverse($lessons)])->assertNoContent();

        $this->assertSame(array_reverse($lessons), Lesson::query()->inVersion($this->levels->draft_version_id)->where('code', 'like', 'L1-01-%')->orderBy('sort_order')->pluck('uid')->all());

        $unitUids = Unit::query()->inVersion($this->levels->draft_version_id)->pluck('uid')->all();
        $this->postJson("{$this->base}/lessons/reorder", ['uids' => [$lessons[0], ...$unitUids]])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'REORDER_UNKNOWN_ITEMS');
    }

    #[Test]
    public function analytics_can_read_the_tree_but_not_change_it(): void
    {
        Sanctum::actingAs(User::query()->where('email', 'reem@kalemon.app')->firstOrFail(), ['platform']);

        $this->getJson("{$this->base}/divisions?include=units")->assertOk()->assertJsonCount(6, 'data');
        $this->postJson("{$this->base}/divisions", ['code' => 'L7', 'name' => 'x'])->assertForbidden();
    }

    #[Test]
    public function a_level_unit_lesson_and_element_store_an_image_and_return_its_url(): void
    {
        Storage::fake('public');

        $level = $this->post("{$this->base}/divisions", [
            'code' => 'L9',
            'name' => 'مستوى بصورة',
            'image' => UploadedFile::fake()->image('level.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $levelUrl = $level->json('data.attributes.image_url');
        $levelUid = $level->json('data.id');
        $this->assertIsString($levelUrl);
        $this->assertStringContainsString('/storage/content/', $levelUrl);
        $this->getJson("{$this->base}/divisions/{$levelUid}")
            ->assertOk()
            ->assertJsonPath('data.attributes.image_url', $levelUrl);

        $replaced = $this->patch("{$this->base}/divisions/{$levelUid}", [
            'image' => UploadedFile::fake()->image('level.png'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertNotSame($levelUrl, $replaced->json('data.attributes.image_url'));

        $unit = $this->post("{$this->base}/units", [
            'division_uid' => $levelUid,
            'code' => 'L9-01',
            'title' => 'وحدة بصورة',
            'image' => UploadedFile::fake()->image('unit.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertStringContainsString('/storage/content/', (string) $unit->json('data.attributes.image_url'));

        $lesson = $this->post("{$this->base}/lessons", [
            'unit_uid' => $unit->json('data.id'),
            'code' => 'L9-01-01',
            'title' => 'درس بصورة',
            'image' => UploadedFile::fake()->image('lesson.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertStringContainsString('/storage/content/', (string) $lesson->json('data.attributes.image_url'));

        $element = $this->post("{$this->base}/elements", [
            'lesson_uid' => $lesson->json('data.id'),
            'content_type_id' => ContentType::query()->where('symbol', 'ح')->value('id'),
            'title' => 'عنصر بصورة',
            'phase' => 'practice',
            'data' => ['prompt' => 'قل الكلمة.'],
            'image' => UploadedFile::fake()->image('element.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $elementUrl = $element->json('data.attributes.image_url');
        $this->assertStringContainsString('/storage/content/', (string) $elementUrl);
        $this->getJson("{$this->base}/elements/{$element->json('data.id')}")
            ->assertOk()
            ->assertJsonPath('data.attributes.image_url', $elementUrl);
    }

    #[Test]
    public function an_element_stores_url_text_and_uploaded_video_and_archive_files(): void
    {
        Storage::fake('public');

        $type = ContentType::factory()->create(['name' => 'نشاط بملفات', 'symbol' => 'ر']);
        $type->courses()->attach($this->levels->id);

        foreach ([
            ['link', 'رابط', FieldDataKind::Url],
            ['body', 'نص', FieldDataKind::Text],
            ['clip', 'فيديو', FieldDataKind::VideoFile],
            ['voice', 'صوت', FieldDataKind::AudioFile],
            ['cover', 'صورة', FieldDataKind::Image],
            ['pack', 'أرشيف', FieldDataKind::ArchiveFile],
        ] as $index => [$key, $name, $kind]) {
            $type->fields()->create([
                'field_key' => $key,
                'name' => $name,
                'data_kind' => $kind,
                'is_required' => false,
                'sort_order' => $index + 1,
            ]);
        }

        $videoId = (int) $this->post('/api/v1/platform/media', [
            'kind' => 'video',
            'file' => UploadedFile::fake()->create('clip.mp4', 20, 'video/mp4'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $archiveId = (int) $this->post('/api/v1/platform/media', [
            'kind' => 'archive',
            'file' => $this->zipUpload('pack.zip', ['index.html' => '<p>pack</p>']),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $lesson = $this->uidOf('lessons', 'L1-01-01');

        $this->postJson("{$this->base}/elements", [
            'lesson_uid' => $lesson,
            'content_type_id' => $type->id,
            'title' => 'نشاط بملفات',
            'phase' => 'practice',
            'data' => [
                'link' => 'https://example.com/a',
                'body' => 'اقرأ',
                'clip' => $videoId,
                'pack' => $archiveId,
            ],
        ])->assertCreated()
            ->assertJsonPath('data.attributes.data.link', 'https://example.com/a')
            ->assertJsonPath('data.attributes.data.body', 'اقرأ')
            ->assertJsonPath('data.attributes.data.clip', $videoId)
            ->assertJsonPath('data.attributes.data.pack', $archiveId);

        $this->postJson("{$this->base}/elements", [
            'lesson_uid' => $lesson,
            'content_type_id' => $type->id,
            'title' => 'نوع خاطئ',
            'phase' => 'practice',
            'data' => ['clip' => $archiveId],
        ])->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/data/clip');
    }

    #[Test]
    public function a_zip_element_is_unpacked_and_viewed_from_its_index_html(): void
    {
        Storage::fake('public');

        $type = ContentType::factory()->create(['name' => 'ودجت', 'symbol' => 'و']);
        $type->courses()->attach($this->levels->id);
        $type->fields()->create([
            'field_key' => 'pack',
            'name' => 'أرشيف',
            'data_kind' => FieldDataKind::ArchiveFile,
            'is_required' => false,
            'sort_order' => 1,
        ]);

        $mediaId = (int) $this->post('/api/v1/platform/media', [
            'kind' => 'archive',
            'file' => $this->zipUpload('castle.zip', [
                'play/index.html' => '<h1>castle</h1>',
                'play/app.js' => 'var ready = true;',
            ]),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $created = $this->postJson("{$this->base}/elements", [
            'lesson_uid' => $this->uidOf('lessons', 'L1-01-01'),
            'content_type_id' => $type->id,
            'title' => 'ودجت القلعة',
            'phase' => 'practice',
            'data' => ['pack' => $mediaId],
        ])->assertCreated()
            ->assertJsonPath('data.attributes.widget_name', 'castle')
            ->assertJsonPath('data.attributes.widget_path', 'widgets/castle/play');

        $url = $created->json('data.attributes.widget_url');
        $this->assertIsString($url);
        $this->assertStringContainsString('/storage/widgets/castle/play/index.html', $url);
        $this->assertSame('<h1>castle</h1>', Storage::disk('public')->get('widgets/castle/play/index.html'));
        $this->assertTrue(ExtractedWidget::query()->where('media_asset_id', $mediaId)->where('name', 'castle')->where('path', 'widgets/castle/play')->exists());
        $this->assertSame('var ready = true;', Storage::disk('public')->get('widgets/castle/play/app.js'));

        $this->getJson("{$this->base}/elements/{$created->json('data.id')}")
            ->assertOk()
            ->assertJsonPath('data.attributes.widget_url', $url);

        $broken = (int) $this->post('/api/v1/platform/media', [
            'kind' => 'archive',
            'file' => $this->zipUpload('notes.zip', ['readme.txt' => 'no page']),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $this->postJson("{$this->base}/elements", [
            'lesson_uid' => $this->uidOf('lessons', 'L1-01-01'),
            'content_type_id' => $type->id,
            'title' => 'بدون صفحة',
            'phase' => 'practice',
            'data' => ['pack' => $broken],
        ])->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/data/pack');
    }

    #[Test]
    public function an_exam_field_stores_the_exam_id_on_the_element(): void
    {
        $type = ContentType::factory()->create(['name' => 'اختبار الدرس', 'symbol' => 'ط']);
        $type->courses()->attach($this->levels->id);
        $type->fields()->create([
            'field_key' => 'exam_id',
            'name' => 'الاختبار',
            'data_kind' => FieldDataKind::Exam,
            'is_required' => false,
            'sort_order' => 1,
        ]);
        $exam = Exam::factory()->create(['course_id' => $this->levels->id, 'title' => 'اختبار تجريبي']);

        $this->postJson("{$this->base}/elements", [
            'lesson_uid' => $this->uidOf('lessons', 'L1-01-01'),
            'content_type_id' => $type->id,
            'title' => 'اختبر نفسك',
            'phase' => 'closure',
            'data' => ['exam_id' => $exam->id],
        ])->assertCreated()
            ->assertJsonPath('data.attributes.data.exam_id', $exam->id)
            ->assertJsonPath('data.attributes.exam_id', $exam->id);
    }

    /**
     * @param  array<string, string>  $files
     */
    private function zipUpload(string $name, array $files): UploadedFile
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'kalemon-'.uniqid('', true).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach ($files as $entry => $contents) {
            $zip->addFromString($entry, $contents);
        }
        $zip->close();

        return new UploadedFile($path, $name, 'application/zip', null, true);
    }

    private function uidOf(string $segment, string $code): string
    {
        $model = ['divisions' => Division::class, 'lessons' => Lesson::class][$segment];

        return $model::query()->inVersion($this->levels->draft_version_id)->where('code', $code)->value('uid');
    }
}
