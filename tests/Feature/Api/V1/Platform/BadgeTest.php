<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\PlatformRole;
use App\Models\AuditLog;
use App\Models\Badge;
use App\Models\BadgeAward;
use App\Models\Learner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BadgeTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->owner()->create();
        Sanctum::actingAs($this->owner, ['platform']);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'name_ar' => 'نجم المثابرة',
            'name_en' => 'Persistence star',
            'message_ar' => 'أحسنت! أكملت 7 أيام متتالية.',
            'type' => 'effort',
            'visibility' => ['bareq', 'levels'],
            ...$overrides,
        ];
    }

    private function award(Badge $badge, int $times = 1): void
    {
        foreach (range(1, $times) as $i) {
            BadgeAward::query()->create(['badge_id' => $badge->id, 'learner_id' => Learner::factory()->create()->id, 'awarded_at' => now()]);
        }
    }

    #[Test]
    public function creating_a_badge_starts_as_a_draft_and_is_audited(): void
    {
        $id = $this->postJson('/api/v1/platform/badges', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.type', 'badges')
            ->assertJsonPath('data.attributes.status', 'draft')
            ->assertJsonPath('data.attributes.status_label', 'Draft')
            ->assertJsonPath('data.attributes.awarded_count', 0)
            ->assertJsonPath('data.attributes.missing_for_activation', ['image_url'])
            ->assertJsonPath('data.meta.can.activate', false)
            ->json('data.id');

        $log = AuditLog::query()->where('action', 'badge.created')->sole();
        $this->assertSame((int) $id, $log->target_id);
        $this->assertSame('نجم المثابرة', $log->metadata['after']['name_ar']);
        $this->assertNull($log->metadata['before']);
    }

    #[Test]
    public function the_name_is_unique_and_required_fields_are_checked(): void
    {
        Badge::factory()->create(['name_ar' => 'نجم المثابرة']);

        $this->postJson('/api/v1/platform/badges', $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/name_ar');

        $this->postJson('/api/v1/platform/badges', $this->payload(['name_ar' => 'جديدة', 'visibility' => [], 'type' => 'x', 'message_ar' => str_repeat('ب', 161)]))
            ->assertStatus(422)
            ->assertJsonFragment(['pointer' => '/visibility'])
            ->assertJsonFragment(['pointer' => '/type'])
            ->assertJsonFragment(['pointer' => '/message_ar']);

        // A deleted badge frees its name.
        Badge::query()->where('name_ar', 'نجم المثابرة')->first()->delete();
        $this->postJson('/api/v1/platform/badges', $this->payload())->assertCreated();
    }

    #[Test]
    public function update_is_partial_and_audits_before_and_after(): void
    {
        $badge = Badge::factory()->create(['name_ar' => 'قديمة']);

        $this->patchJson("/api/v1/platform/badges/{$badge->id}", ['name_ar' => 'جديدة', 'name_en' => 'New'])
            ->assertOk()
            ->assertJsonPath('data.attributes.name_ar', 'جديدة')
            ->assertJsonPath('data.attributes.message_ar', $badge->message_ar);

        $log = AuditLog::query()->where('action', 'badge.updated')->sole();
        $this->assertSame(['name_ar' => 'قديمة', 'name_en' => null], $log->metadata['before']);
        $this->assertSame(['name_ar' => 'جديدة', 'name_en' => 'New'], $log->metadata['after']);

        $this->patchJson("/api/v1/platform/badges/{$badge->id}", ['status' => 'active'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/status');
    }

    #[Test]
    public function a_badge_cannot_be_activated_without_an_image(): void
    {
        $badge = Badge::factory()->create(['image_url' => null]);

        $this->patchJson("/api/v1/platform/badges/{$badge->id}/status", ['status' => 'active'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'BADGE_NOT_READY')
            ->assertJsonPath('meta.missing', ['image_url']);

        $this->postJson('/api/v1/platform/badges', $this->payload(['status' => 'active']))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'BADGE_NOT_READY');

        $this->patchJson("/api/v1/platform/badges/{$badge->id}", ['image_url' => 'https://cdn.example.com/b.png'])->assertOk();
        $this->patchJson("/api/v1/platform/badges/{$badge->id}/status", ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'active');

        // An active badge must stay complete.
        $this->patchJson("/api/v1/platform/badges/{$badge->id}", ['image_url' => null])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'BADGE_NOT_READY');

        $this->assertDatabaseHas('audit_logs', ['action' => 'badge.status_changed', 'target_id' => $badge->id]);
    }

    #[Test]
    public function disabling_keeps_earned_badges(): void
    {
        $badge = Badge::factory()->active()->create();
        $this->award($badge, 2);

        $this->patchJson("/api/v1/platform/badges/{$badge->id}/status", ['status' => 'disabled'])
            ->assertOk()
            ->assertJsonPath('data.attributes.status_label', 'Disabled')
            ->assertJsonPath('data.attributes.awarded_count', 2);

        $this->assertSame(2, BadgeAward::query()->count());
        $this->assertFalse($badge->fresh()->canBeAwarded());
    }

    #[Test]
    public function an_awarded_badge_cannot_be_deleted(): void
    {
        $badge = Badge::factory()->active()->create();
        $this->award($badge);

        $this->getJson("/api/v1/platform/badges/{$badge->id}")->assertJsonPath('data.meta.can.delete', false);

        $this->deleteJson("/api/v1/platform/badges/{$badge->id}")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'BADGE_HAS_AWARDS')
            ->assertJsonPath('meta.awarded_count', 1)
            ->assertJsonPath('meta.suggested_action', 'disable');

        $unused = Badge::factory()->create();
        $this->deleteJson("/api/v1/platform/badges/{$unused->id}")->assertNoContent();
        $this->assertSoftDeleted($unused);
        $this->getJson("/api/v1/platform/badges/{$unused->id}")->assertNotFound();
        $this->assertDatabaseHas('audit_logs', ['action' => 'badge.deleted', 'target_id' => $unused->id]);
    }

    #[Test]
    public function the_list_filters_searches_and_counts_awards(): void
    {
        $a = Badge::factory()->active()->create(['name_ar' => 'بطل الإتمام', 'type' => 'completion', 'visibility' => ['noor']]);
        Badge::factory()->create(['name_ar' => 'مثابر', 'visibility' => ['bareq', 'k12']]);
        Badge::factory()->create(['name_ar' => 'متوقفة', 'status' => 'disabled', 'visibility' => ['levels']]);
        $this->award($a, 3);

        $this->getJson('/api/v1/platform/badges?sort=-awarded_count')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.attributes.awarded_count', 3)
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/v1/platform/badges?filter[status]=disabled')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/platform/badges?filter[type]=completion')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/platform/badges?filter[visibility]=k12,noor')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/platform/badges?filter[search]=مثابر')->assertJsonCount(1, 'data');
    }

    #[Test]
    public function roles_limit_who_writes_and_deletes(): void
    {
        $badge = Badge::factory()->create();

        Sanctum::actingAs(User::factory()->platform(PlatformRole::CentralContentEditor)->create(), ['platform']);
        $this->postJson('/api/v1/platform/badges', $this->payload())->assertCreated();
        $this->getJson("/api/v1/platform/badges/{$badge->id}")->assertJsonPath('data.meta.can.delete', false);
        $this->deleteJson("/api/v1/platform/badges/{$badge->id}")->assertForbidden();

        Sanctum::actingAs(User::factory()->platform(PlatformRole::TechnicalSupport)->create(), ['platform']);
        $this->getJson('/api/v1/platform/badges')->assertOk();
        $this->patchJson("/api/v1/platform/badges/{$badge->id}", ['name_ar' => 'x'])->assertForbidden();
        $this->patchJson("/api/v1/platform/badges/{$badge->id}/status", ['status' => 'disabled'])->assertForbidden();
    }

    #[Test]
    public function the_image_upload_accepts_only_square_png_or_svg_of_512_or_more(): void
    {
        Storage::fake('public');

        $url = $this->post('/api/v1/platform/badges/upload-image', ['file' => UploadedFile::fake()->image('star.png', 512, 512)], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.image_url');
        $this->assertStringContainsString('/badges/', $url);

        $svg = UploadedFile::fake()->createWithContent('star.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1024 1024"><circle cx="512" cy="512" r="400"/></svg>');
        $this->post('/api/v1/platform/badges/upload-image', ['file' => $svg], ['Accept' => 'application/json'])->assertCreated();

        $cases = [
            UploadedFile::fake()->image('wide.png', 800, 512),
            UploadedFile::fake()->image('small.png', 256, 256),
            UploadedFile::fake()->image('photo.jpg', 600, 600),
            UploadedFile::fake()->createWithContent('evil.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="600" height="600" onload="alert(1)"></svg>'),
            UploadedFile::fake()->image('big.png', 600, 600)->size(3000),
        ];

        foreach ($cases as $file) {
            $this->post('/api/v1/platform/badges/upload-image', ['file' => $file], ['Accept' => 'application/json'])
                ->assertStatus(422)
                ->assertJsonPath('errors.0.source.pointer', '/file');
        }
    }
}
