<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\PlatformRole;
use App\Models\AuditLog;
use App\Models\Division;
use App\Models\MediaAsset;
use App\Models\User;
use App\Models\VocabularyItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MediaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Sanctum::actingAs(User::factory()->platform(PlatformRole::CentralContentEditor)->create(), ['platform']);
    }

    #[Test]
    public function an_image_is_uploaded_stored_and_listed(): void
    {
        $response = $this->post('/api/v1/platform/media', [
            'kind' => 'image',
            'file' => UploadedFile::fake()->image('banana.png', 400, 300),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.type', 'media_assets')
            ->assertJsonPath('data.attributes.kind', 'image')
            ->assertJsonPath('data.attributes.original_name', 'banana.png')
            ->assertJsonPath('data.attributes.mime_type', 'image/png');

        $media = MediaAsset::query()->firstOrFail();
        Storage::disk('public')->assertExists($media->path);
        $this->assertStringContainsString('/storage/media/image/', $response->json('data.attributes.url'));
        $this->assertTrue(AuditLog::query()->where('action', 'media.uploaded')->exists());

        $this->getJson('/api/v1/platform/media?filter[kind]=image')->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function wrong_types_and_oversized_files_are_refused(): void
    {
        $this->post('/api/v1/platform/media', ['kind' => 'image', 'file' => UploadedFile::fake()->create('evil.svg', 10, 'image/svg+xml')], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/file');

        $this->post('/api/v1/platform/media', ['kind' => 'transcript', 'file' => UploadedFile::fake()->create('meem.vtt', 2048, 'text/vtt')], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/file');

        $this->post('/api/v1/platform/media', ['kind' => 'video', 'file' => UploadedFile::fake()->create('clip.mp4', 20, 'video/mp4')], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.kind', 'video');

        $this->post('/api/v1/platform/media', ['kind' => 'archive', 'file' => UploadedFile::fake()->create('pack.zip', 20, 'application/zip')], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.kind', 'archive');

        $this->post('/api/v1/platform/media', ['kind' => 'video', 'file' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain')], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/file');

        $this->post('/api/v1/platform/media', ['kind' => 'transcript', 'file' => UploadedFile::fake()->createWithContent('meem.vtt', "WEBVTT\n\n00:00.000 --> 00:02.000\nمَ مُ مِ")], ['Accept' => 'application/json'])
            ->assertCreated();
    }

    #[Test]
    public function youtube_and_vimeo_links_are_accepted_with_an_embed_url(): void
    {
        $this->postJson('/api/v1/platform/media/videos', ['url' => 'https://youtu.be/dQ12abcXYZ0', 'duration_seconds' => 95])
            ->assertCreated()
            ->assertJsonPath('data.attributes.kind', 'video')
            ->assertJsonPath('data.attributes.external_provider', 'youtube')
            ->assertJsonPath('data.attributes.embed_url', 'https://www.youtube-nocookie.com/embed/dQ12abcXYZ0')
            ->assertJsonPath('data.attributes.duration_seconds', 95);

        $this->postJson('/api/v1/platform/media/videos', ['url' => 'https://vimeo.com/123456789'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.embed_url', 'https://player.vimeo.com/video/123456789');

        $this->postJson('/api/v1/platform/media/videos', ['url' => 'https://example.com/video.mp4'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'UNSUPPORTED_VIDEO_URL');
    }

    #[Test]
    public function a_file_in_use_cannot_be_deleted_and_an_unused_one_is_removed_from_disk(): void
    {
        $audioId = $this->post('/api/v1/platform/media', ['kind' => 'audio', 'file' => UploadedFile::fake()->create('mawz.mp3', 100, 'audio/mpeg')], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');
        $audio = MediaAsset::query()->findOrFail($audioId);
        VocabularyItem::query()->create([
            'course_version_id' => Division::factory()->create()->course_version_id,
            'division_id' => Division::query()->value('id'),
            'status' => 'draft', 'word' => 'موز', 'audio_media_id' => $audio->id, 'has_human_audio' => true,
        ]);

        $this->deleteJson("/api/v1/platform/media/{$audioId}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'MEDIA_IN_USE');

        $imageId = $this->post('/api/v1/platform/media', ['kind' => 'image', 'file' => UploadedFile::fake()->image('x.jpg')], ['Accept' => 'application/json'])->json('data.id');
        $path = MediaAsset::query()->findOrFail($imageId)->path;

        $this->deleteJson("/api/v1/platform/media/{$imageId}")->assertNoContent();
        Storage::disk('public')->assertMissing($path);
    }

    #[Test]
    public function analytics_can_browse_but_not_upload(): void
    {
        Sanctum::actingAs(User::factory()->platform(PlatformRole::PlatformAnalytics)->create(), ['platform']);

        $this->getJson('/api/v1/platform/media')->assertOk();
        $this->post('/api/v1/platform/media', ['kind' => 'image', 'file' => UploadedFile::fake()->image('x.png')], ['Accept' => 'application/json'])->assertForbidden();
    }
}
