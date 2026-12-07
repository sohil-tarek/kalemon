<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Models\ContentType;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\MediaAsset;
use App\Models\Question;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * BACKEND_REQUESTS #1: a wrong key or shape in an element's `data` must name the key,
 * point at it (/data/<key>) and say what is expected.
 */
class ElementDataMessagesTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $lesson;

    private int $video;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Sanctum::actingAs(User::query()->where('email', 'mona@kalemon.app')->firstOrFail(), ['platform']);
        $course = Course::query()->where('code', 'MST')->firstOrFail();
        $this->postJson("/api/v1/platform/courses/{$course->id}/versions")->assertCreated();
        $this->base = "/api/v1/platform/courses/{$course->id}/versions/draft";
        $this->lesson = Lesson::query()->where('course_version_id', $course->fresh()->draft_version_id)->where('code', 'L1-01-01')->value('uid');
        $this->video = ContentType::query()->where('symbol', 'ف')->value('id');
    }

    #[Test]
    public function an_unknown_key_is_named_with_the_allowed_keys(): void
    {
        $error = $this->createVideo(['url' => 'https://youtu.be/abc'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/url')
            ->json('errors.0.detail');

        $this->assertStringContainsString('«url»', $error);
        $this->assertStringContainsString('video_url, transcript, duration, support_languages', $error);

        $this->createVideo(['url' => 'https://youtu.be/abc'], 'en')
            ->assertJsonPath('errors.0.detail', 'The key "url" is not a field of the content type "فيديو". Allowed keys: video_url, transcript, duration, support_languages.');

        $this->createVideo(['video_url' => 'https://youtu.be/abc'])->assertCreated();
    }

    #[Test]
    public function wrong_value_shapes_say_what_is_expected(): void
    {
        $this->createVideo(['support_languages' => 'en'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/support_languages')
            ->assertJsonPath('errors.0.detail', '«support_languages» يجب أن تكون قائمة رموز لغات، مثال: ["en","ms"] (كل رمز حتى 10 أحرف).');

        $this->createVideo(['duration' => '3:20'])
            ->assertJsonPath('errors.0.source.pointer', '/data/duration')
            ->assertJsonPath('errors.0.detail', '«duration» هي المدة بالثواني: عدد صحيح من 0 إلى 86400.');

        $this->createVideo(['video_url' => 'youtube'])
            ->assertJsonPath('errors.0.source.pointer', '/data/video_url');

        $this->createVideo([['video_url' => 'https://youtu.be/abc']])
            ->assertJsonPath('errors.0.source.pointer', '/data')
            ->assertJsonPath('errors.0.detail', 'الحقل data يجب أن يكون كائنًا (object) مفاتيحه هي حقول النوع: video_url, transcript, duration, support_languages.');

        $this->createVideo(['support_languages' => ['en', 'ms'], 'duration' => 200])->assertCreated();
    }

    #[Test]
    public function complex_fields_take_question_ids_cards_and_uploaded_files(): void
    {
        $course = Course::query()->where('code', 'MST')->firstOrFail();
        $questions = Question::query()->where('course_id', $course->id)->limit(2)->pluck('id')->all();
        $training = ContentType::query()->where('symbol', 'ت')->value('id');
        $story = ContentType::query()->where('symbol', 'ق')->value('id');
        $course->contentTypes()->syncWithoutDetaching([$story]);

        $this->element($training, ['questions' => [999999]])
            ->assertJsonPath('errors.0.source.pointer', '/data/questions/0')
            ->assertJsonPath('errors.0.detail', fn (string $detail): bool => str_contains($detail, '[12, 15, 18]'));
        $this->element($training, ['questions' => $questions])->assertCreated();

        $transcript = MediaAsset::query()->create(['kind' => 'transcript', 'disk' => 'public', 'path' => 't.vtt', 'original_name' => 't.vtt', 'mime_type' => 'text/vtt', 'size_bytes' => 10]);
        $image = MediaAsset::query()->create(['kind' => 'image', 'disk' => 'public', 'path' => 'p.png', 'original_name' => 'p.png', 'mime_type' => 'image/png', 'size_bytes' => 10]);

        $this->createVideo(['transcript' => $image->id])->assertJsonPath('errors.0.source.pointer', '/data/transcript');
        $element = $this->createVideo(['video_url' => 'https://youtu.be/abc', 'transcript' => $transcript->id])->assertCreated();
        $this->assertSame($transcript->id, $element->json('data.attributes.data.transcript'));

        $this->element($story, ['pages' => [['audio' => 'x.mp3']]])->assertJsonPath('errors.0.source.pointer', '/data/pages/0/text');
        $this->element($story, ['pages' => [['image' => $image->id, 'text' => 'ذهبتْ ماما إلى السوق.', 'colour' => 'red']]])->assertJsonPath('errors.0.source.pointer', '/data/pages/0');
        $this->element($story, ['pages' => [['image' => $image->id, 'text' => 'ذهبتْ ماما إلى السوق.']], 'comprehension_questions' => $questions])->assertCreated();

        $this->deleteJson("/api/v1/platform/media/{$transcript->id}")->assertStatus(409)->assertJsonPath('errors.0.code', 'MEDIA_IN_USE');
        $this->deleteJson("/api/v1/platform/media/{$image->id}")->assertStatus(409)->assertJsonPath('errors.0.code', 'MEDIA_IN_USE');
    }

    #[Test]
    public function required_fields_are_allowed_empty_in_the_draft_and_named_by_the_publish_checks(): void
    {
        $this->createVideo(['video_url' => 'https://youtu.be/abc'])->assertCreated();

        $missing = collect($this->getJson("{$this->base}/lessons/{$this->lesson}/publish-checks", ['Accept-Language' => 'ar'])->assertOk()->json('meta.blocking'))
            ->where('code', 'REQUIRED_FIELD_MISSING')->firstWhere('field_key', 'transcript');

        $this->assertNotNull($missing);
        $this->assertSame('الحقل المطلوب «ملف التفريغ» (transcript) فارغ في العنصر «فيديو».', $missing['detail']);
    }

    #[Test]
    public function draft_and_published_aliases_say_when_the_version_does_not_exist(): void
    {
        $k12 = Course::query()->where('code', 'K12')->firstOrFail();

        $this->getJson("/api/v1/platform/courses/{$k12->id}/versions/draft/divisions")
            ->assertNotFound()->assertJsonPath('errors.0.code', 'NO_DRAFT_VERSION');
        $this->getJson("/api/v1/platform/courses/{$k12->id}/versions/published/divisions")->assertOk();
        $this->getJson("{$this->base}/divisions")->assertOk();
    }

    #[Test]
    public function course_and_axis_code_errors_state_the_rule(): void
    {
        Sanctum::actingAs(User::query()->where('email', config('kalemon.owner.email'))->firstOrFail(), ['platform']);
        $course = Course::query()->where('code', 'MST')->firstOrFail();

        $this->patchJson("/api/v1/platform/courses/{$course->id}", ['code' => 'ABCDEF'], ['Accept-Language' => 'ar'])
            ->assertJsonPath('errors.0.source.pointer', '/code')
            ->assertJsonPath('errors.0.detail', __('courses.course_code_format', [], 'ar'));

        $this->postJson("/api/v1/platform/courses/{$course->id}/axes", ['code' => 'QA1', 'name' => 'محور'], ['Accept-Language' => 'ar'])
            ->assertJsonPath('errors.0.source.pointer', '/code')
            ->assertJsonPath('errors.0.detail', __('courses.axis_code_format', [], 'ar'));
    }

    #[Test]
    public function the_element_list_can_include_each_elements_lesson(): void
    {
        $response = $this->getJson("{$this->base}/elements?filter[lesson]={$this->lesson}&include=lesson")->assertOk();

        $lessons = collect($response->json('included'))->where('type', 'lessons');
        $this->assertCount(1, $lessons);
        $this->assertSame('L1-01-01', $lessons->first()['attributes']['code']);
        $this->assertNotEmpty($lessons->first()['attributes']['title']);
        $this->assertSame($this->lesson, $response->json('data.0.relationships.lesson.data.id'));

        // Without the include, nothing changes.
        $this->assertNull($this->getJson("{$this->base}/elements?filter[lesson]={$this->lesson}")->json('included'));
    }

    /**
     * @param  array<mixed>  $data
     */
    private function element(int $type, array $data): TestResponse
    {
        return $this->postJson("{$this->base}/elements", [
            'lesson_uid' => $this->lesson, 'content_type_id' => $type, 'title' => 'عنصر', 'phase' => 'practice', 'data' => $data,
        ]);
    }

    /**
     * @param  array<mixed>  $data
     */
    private function createVideo(array $data, string $locale = 'ar'): TestResponse
    {
        return $this->postJson("{$this->base}/elements", [
            'lesson_uid' => $this->lesson, 'content_type_id' => $this->video, 'title' => 'فيديو', 'phase' => 'warm_up', 'data' => $data,
        ], ['Accept-Language' => $locale]);
    }
}
