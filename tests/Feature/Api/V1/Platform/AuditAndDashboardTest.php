<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\AuditCategory;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\User;
use App\Support\Audit;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuditAndDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    #[Test]
    public function the_owner_reads_and_filters_the_log_with_readable_sentences(): void
    {
        $owner = $this->actingAsEmail(config('kalemon.owner.email'));
        $course = Course::query()->where('code', 'MST')->firstOrFail();
        $this->postJson("/api/v1/platform/courses/{$course->id}/versions")->assertCreated();
        Audit::record('ticket.learner_viewed', AuditCategory::Access, null, 'بيانات طالب');

        $this->getJson('/api/v1/platform/audit-logs?filter[category]=content')
            ->assertOk()
            ->assertJsonPath('data.0.type', 'audit_logs')
            ->assertJsonPath('data.0.attributes.action', 'version.draft_started')
            ->assertJsonPath('data.0.attributes.actor_name', $owner->name)
            ->assertJsonPath('data.0.attributes.target_type', 'course_version');

        $sentence = $this->getJson('/api/v1/platform/audit-logs?filter[action]=version.draft_started', ['Accept-Language' => 'en'])
            ->json('data.0.attributes.sentence');
        $this->assertStringStartsWith($owner->name, $sentence);
        $this->assertStringContainsString('المستويات', $sentence);

        $this->getJson('/api/v1/platform/audit-logs?filter[target_type]=course_version&filter[from]='.now()->toDateString())
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/platform/audit-logs?filter[to]=2000-01-01')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/platform/audit-logs?filter[search]=بيانات')->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function the_log_exports_to_csv_and_the_export_is_logged(): void
    {
        $this->actingAsEmail(config('kalemon.owner.email'));
        Audit::record('course.created', AuditCategory::Content, null, 'كورس تجريبي');

        $response = $this->get('/api/v1/platform/audit-logs/export?filter[category]=content')->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('كورس تجريبي', $csv);
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertTrue(AuditLog::query()->where('action', 'audit_log.exported')->where('category', 'access')->exists());
    }

    #[Test]
    public function the_log_cannot_be_changed_and_only_the_owner_reads_it(): void
    {
        $log = Audit::record('course.created', AuditCategory::Content, null, 'x');

        $this->expectException(LogicException::class);

        try {
            $this->actingAsEmail('reem@kalemon.app');
            $this->getJson('/api/v1/platform/audit-logs')->assertForbidden();
            $this->get('/api/v1/platform/audit-logs/export', ['Accept' => 'application/json'])->assertForbidden();
        } finally {
            $log->update(['action' => 'changed']);
        }
    }

    #[Test]
    public function the_dashboard_shows_numbers_course_health_and_the_decision_queue(): void
    {
        $this->actingAsEmail('reem@kalemon.app');
        Audit::record('ticket.learner_viewed', AuditCategory::Access, null, 'سرّي');

        $meta = $this->getJson('/api/v1/platform/dashboard')->assertOk()->json('meta');

        $this->assertSame(['total', 'active', 'trial', 'suspended'], array_keys($meta['stats']['institutions']));
        $this->assertGreaterThan(0, $meta['stats']['institutions']['total']);
        $this->assertGreaterThan(0, $meta['stats']['published_lessons']);
        $this->assertSame(2, $meta['decision_queue']['open_school_requests']);

        $mst = collect($meta['course_health'])->firstWhere('code', 'MST');
        $this->assertTrue($mst['is_published']);
        $this->assertGreaterThan(0, $mst['lessons_total']);
        $this->assertGreaterThanOrEqual($mst['lessons_published'], $mst['lessons_total']);
        $this->assertSame(array_sum(array_column($meta['course_health'], 'outcome_gaps')), $meta['decision_queue']['outcome_gaps']);

        $this->assertNotContains('access', array_column($meta['recent_activity'], 'category'));

        $this->actingAsEmail(config('kalemon.owner.email'));
        $this->assertSame('access', $this->getJson('/api/v1/platform/dashboard')->json('meta.recent_activity.0.category'));
    }

    private function actingAsEmail(string $email): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();
        Sanctum::actingAs($user, ['platform']);

        return $user;
    }
}
