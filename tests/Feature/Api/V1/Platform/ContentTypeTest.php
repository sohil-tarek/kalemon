<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\PlatformRole;
use App\Enums\ProposalStatus;
use App\Models\AuditLog;
use App\Models\ContentType;
use App\Models\ContentTypeProposal;
use App\Models\Course;
use App\Models\LessonElement;
use App\Models\User;
use Database\Seeders\ContentTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ContentTypeTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ContentTypeSeeder::class);
        $this->owner = User::factory()->owner()->create();
        $this->editor = User::factory()->platform(PlatformRole::CentralContentEditor)->create(['name' => 'منى']);
        Sanctum::actingAs($this->owner, ['platform']);
    }

    #[Test]
    public function the_list_puts_core_types_first_and_shows_their_fields(): void
    {
        $this->getJson('/api/v1/platform/content-types')
            ->assertOk()
            ->assertJsonCount(7, 'data')
            ->assertJsonPath('data.0.attributes.is_core', true)
            ->assertJsonPath('data.6.attributes.name', 'قصة مصوّرة')
            ->assertJsonPath('data.6.meta.can.delete', true);

        $video = ContentType::query()->where('symbol', 'ف')->firstOrFail();
        $this->getJson("/api/v1/platform/content-types/{$video->id}")
            ->assertOk()
            ->assertJsonPath('data.attributes.fields.0.key', 'video_url')
            ->assertJsonPath('data.attributes.fields.1.is_required', true)
            ->assertJsonPath('data.meta.can.edit_definition', false);

        $this->getJson('/api/v1/platform/content-types?filter[is_core]=false')->assertJsonCount(1, 'data');
    }

    #[Test]
    public function the_owner_adds_a_custom_type_with_fields_and_courses(): void
    {
        $course = Course::factory()->create();

        $this->postJson('/api/v1/platform/content-types', [
            'name' => 'بطاقات تكرار',
            'symbol' => 'ب',
            'fields' => [
                ['field_key' => 'cards', 'name' => 'البطاقات', 'data_kind' => 'image_text', 'is_required' => true],
                ['field_key' => 'interval_days', 'name' => 'أيام التكرار', 'data_kind' => 'number'],
            ],
            'course_ids' => [$course->id],
        ])->assertCreated()
            ->assertJsonPath('data.attributes.is_core', false)
            ->assertJsonPath('data.attributes.fields.1.key', 'interval_days')
            ->assertJsonPath('data.attributes.course_ids', [$course->id]);

        $this->postJson('/api/v1/platform/content-types', ['name' => 'x', 'symbol' => 'ب', 'fields' => [['field_key' => 'Bad Key', 'name' => 'x', 'data_kind' => 'nope']]])
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/symbol'])
            ->assertJsonFragment(['pointer' => '/fields/0/field_key'])
            ->assertJsonFragment(['pointer' => '/fields/0/data_kind']);
    }

    #[Test]
    public function a_content_type_accepts_url_text_and_file_inputs(): void
    {
        $this->postJson('/api/v1/platform/content-types', [
            'name' => 'نشاط بملفات',
            'symbol' => 'ر',
            'fields' => [
                ['field_key' => 'link', 'name' => 'رابط', 'data_kind' => 'url'],
                ['field_key' => 'body', 'name' => 'نص', 'data_kind' => 'text'],
                ['field_key' => 'clip', 'name' => 'فيديو', 'data_kind' => 'video_file'],
                ['field_key' => 'voice', 'name' => 'صوت', 'data_kind' => 'audio_file'],
                ['field_key' => 'cover', 'name' => 'صورة', 'data_kind' => 'image'],
                ['field_key' => 'pack', 'name' => 'أرشيف', 'data_kind' => 'archive_file'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.attributes.fields.0.data_kind', 'url')
            ->assertJsonPath('data.attributes.fields.1.data_kind', 'text')
            ->assertJsonPath('data.attributes.fields.2.data_kind', 'video_file')
            ->assertJsonPath('data.attributes.fields.2.data_kind_label', 'Video file')
            ->assertJsonPath('data.attributes.fields.3.data_kind', 'audio_file')
            ->assertJsonPath('data.attributes.fields.4.data_kind', 'image')
            ->assertJsonPath('data.attributes.fields.5.data_kind', 'archive_file');

        $this->postJson('/api/v1/platform/content-types', [
            'name' => 'اختبار الدرس',
            'symbol' => 'خا',
            'fields' => [
                ['field_key' => 'exam_id', 'name' => 'الاختبار', 'data_kind' => 'exam'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.attributes.fields.0.data_kind', 'exam')
            ->assertJsonPath('data.attributes.fields.0.data_kind_label', 'Exam');
    }

    #[Test]
    public function core_types_only_change_the_courses_they_are_available_in(): void
    {
        $video = ContentType::query()->where('symbol', 'ف')->firstOrFail();
        $course = Course::factory()->create();

        $this->patchJson("/api/v1/platform/content-types/{$video->id}", ['name' => 'فيديو جديد'])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'CORE_CONTENT_TYPE_LOCKED');

        $this->patchJson("/api/v1/platform/content-types/{$video->id}", ['course_ids' => [$course->id]])
            ->assertOk()
            ->assertJsonPath('data.attributes.course_ids', [$course->id]);

        $this->postJson("/api/v1/platform/content-types/{$video->id}/archive")->assertForbidden();
        $this->deleteJson("/api/v1/platform/content-types/{$video->id}")->assertForbidden();
    }

    #[Test]
    public function a_content_type_stores_an_image_and_returns_its_url(): void
    {
        Storage::fake('public');

        $created = $this->post('/api/v1/platform/content-types', [
            'name' => 'بطاقات تكرار',
            'symbol' => 'ب',
            'image' => UploadedFile::fake()->image('type.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $url = $created->json('data.attributes.image_url');
        $id = $created->json('data.id');
        $this->assertIsString($url);
        $this->assertStringContainsString('/storage/content/', $url);
        $this->getJson("/api/v1/platform/content-types/{$id}")
            ->assertOk()
            ->assertJsonPath('data.attributes.image_url', $url);

        $replaced = $this->post("/api/v1/platform/content-types/{$id}", [
            '_method' => 'PATCH',
            'image' => UploadedFile::fake()->image('type.png'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertNotSame($url, $replaced->json('data.attributes.image_url'));

        $video = ContentType::query()->where('symbol', 'ف')->firstOrFail();
        $core = $this->patch("/api/v1/platform/content-types/{$video->id}", [
            'image' => UploadedFile::fake()->image('video.jpg'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertStringContainsString('/storage/content/', (string) $core->json('data.attributes.image_url'));
        $this->getJson("/api/v1/platform/content-types/{$video->id}")
            ->assertOk()
            ->assertJsonPath('data.attributes.image_url', $core->json('data.attributes.image_url'));
    }

    #[Test]
    public function a_used_custom_type_is_archived_instead_of_deleted(): void
    {
        $story = ContentType::query()->where('symbol', 'ق')->firstOrFail();
        LessonElement::factory()->create(['content_type_id' => $story->id]);

        $this->deleteJson("/api/v1/platform/content-types/{$story->id}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'CONTENT_TYPE_IN_USE');

        $this->postJson("/api/v1/platform/content-types/{$story->id}/archive")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'archived');

        $this->postJson("/api/v1/platform/content-types/{$story->id}/restore")->assertOk();

        $unused = ContentType::factory()->create();
        $this->deleteJson("/api/v1/platform/content-types/{$unused->id}")->assertNoContent();
    }

    #[Test]
    public function an_editor_proposes_and_the_owner_approves_which_creates_the_type(): void
    {
        Sanctum::actingAs($this->editor, ['platform']);

        $this->postJson('/api/v1/platform/content-types', ['name' => 'x', 'symbol' => 'x'])->assertForbidden();

        $proposalId = $this->postJson('/api/v1/platform/content-type-proposals', ['name' => 'بطاقات تكرار', 'description' => 'بطاقات للمراجعة المتباعدة.'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.status', 'pending')
            ->assertJsonPath('data.attributes.proposer_name', 'منى')
            ->assertJsonPath('data.meta.can.review', false)
            ->json('data.id');

        $this->postJson("/api/v1/platform/content-type-proposals/{$proposalId}/approve", ['symbol' => 'ب'])->assertForbidden();

        Sanctum::actingAs($this->owner, ['platform']);

        $this->postJson("/api/v1/platform/content-type-proposals/{$proposalId}/approve", ['fields' => []])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/symbol');

        $this->postJson("/api/v1/platform/content-type-proposals/{$proposalId}/approve?include=contentType", [
            'symbol' => 'ب',
            'fields' => [['field_key' => 'cards', 'name' => 'البطاقات', 'data_kind' => 'image_text', 'is_required' => true]],
        ])->assertOk()
            ->assertJsonPath('data.attributes.status', 'approved')
            ->assertJsonFragment(['type' => 'content_types', 'name' => 'بطاقات تكرار']);

        $this->assertTrue(ContentType::query()->where('symbol', 'ب')->where('is_core', false)->exists());

        $this->postJson("/api/v1/platform/content-type-proposals/{$proposalId}/reject", ['review_note' => 'x'])->assertForbidden();
        $this->assertTrue(AuditLog::query()->where('action', 'content_type_proposal.approved')->exists());
    }

    #[Test]
    public function the_owner_rejects_with_a_note_and_editors_only_see_their_own_proposals(): void
    {
        $mine = ContentTypeProposal::query()->create(['proposed_by' => $this->editor->id, 'name' => 'خريطة ذهنية', 'status' => ProposalStatus::Pending]);
        $otherEditor = User::factory()->platform(PlatformRole::CentralContentEditor)->create();
        ContentTypeProposal::query()->create(['proposed_by' => $otherEditor->id, 'name' => 'لعبة', 'status' => ProposalStatus::Pending]);

        $this->postJson("/api/v1/platform/content-type-proposals/{$mine->id}/reject", [])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/review_note');

        $this->postJson("/api/v1/platform/content-type-proposals/{$mine->id}/reject", ['review_note' => 'يغطيه نوع التدريب.'])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'rejected')
            ->assertJsonPath('data.attributes.review_note', 'يغطيه نوع التدريب.');

        $this->getJson('/api/v1/platform/content-type-proposals')->assertJsonCount(2, 'data');

        Sanctum::actingAs($this->editor, ['platform']);
        $this->getJson('/api/v1/platform/content-type-proposals')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.name', 'خريطة ذهنية');

        Sanctum::actingAs(User::factory()->platform(PlatformRole::PlatformAnalytics)->create(), ['platform']);
        $this->getJson('/api/v1/platform/content-type-proposals')->assertForbidden();
    }
}
