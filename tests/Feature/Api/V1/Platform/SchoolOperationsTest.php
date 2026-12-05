<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\SchoolRequestStatus;
use App\Enums\SchoolRequestType;
use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\Learner;
use App\Models\SchoolRequest;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SchoolOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    #[Test]
    public function the_owner_completes_a_seats_request_and_the_school_gets_the_seats(): void
    {
        $this->actingAsEmail(config('kalemon.owner.email'));
        $request = SchoolRequest::query()->where('type', SchoolRequestType::Seats)->firstOrFail();

        $this->getJson('/api/v1/platform/school-requests?filter[status]=open')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.attributes.status', 'open');

        $this->postJson("/api/v1/platform/school-requests/{$request->id}/complete", ['resolution_note' => 'تمت الزيادة.'])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'done')
            ->assertJsonPath('data.attributes.resolution_note', 'تمت الزيادة.');

        $this->assertSame(12, $request->institution()->value('teacher_seats'));
        $log = AuditLog::query()->where('action', 'school_request.done')->firstOrFail();
        $this->assertSame(['from' => 10, 'to' => 12], $log->metadata['seats']['teacher_seats']);

        $this->postJson("/api/v1/platform/school-requests/{$request->id}/reject", ['resolution_note' => 'x'])
            ->assertStatus(409)->assertJsonPath('errors.0.code', 'REQUEST_ALREADY_HANDLED');
    }

    #[Test]
    public function seats_cannot_drop_below_what_the_school_uses(): void
    {
        $this->actingAsEmail(config('kalemon.owner.email'));
        $institution = Institution::query()->whereHas('learners')->firstOrFail();
        $request = SchoolRequest::factory()->create([
            'institution_id' => $institution->id,
            'type' => SchoolRequestType::Seats,
            'requested_value' => ['student_seats' => ['from' => $institution->student_seats, 'to' => 0]],
        ]);

        $this->postJson("/api/v1/platform/school-requests/{$request->id}/complete")
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'SEATS_BELOW_USAGE');
        $this->assertSame(SchoolRequestStatus::Open, $request->refresh()->status);
    }

    #[Test]
    public function support_rejects_with_a_note_but_cannot_change_seats_and_editors_only_see_content_reports(): void
    {
        $this->actingAsEmail('khaled@kalemon.app');
        $report = SchoolRequest::query()->where('type', SchoolRequestType::ContentReport)->firstOrFail();
        $seats = SchoolRequest::query()->where('type', SchoolRequestType::Seats)->firstOrFail();

        $this->postJson("/api/v1/platform/school-requests/{$report->id}/reject")
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/resolution_note');
        $this->postJson("/api/v1/platform/school-requests/{$report->id}/reject", ['resolution_note' => 'التشكيل صحيح في النسخة الحالية.'])
            ->assertOk()->assertJsonPath('data.attributes.status', 'rejected');
        $this->postJson("/api/v1/platform/school-requests/{$seats->id}/complete")->assertForbidden();

        $this->actingAsEmail('mona@kalemon.app');
        $this->getJson('/api/v1/platform/school-requests')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.type', 'content_report');
        $this->getJson("/api/v1/platform/school-requests/{$seats->id}")->assertForbidden();

        $this->actingAsEmail('reem@kalemon.app');
        $this->getJson('/api/v1/platform/school-requests')->assertForbidden();
    }

    #[Test]
    public function a_ticket_opens_a_learners_data_to_its_assignee_only_while_open(): void
    {
        $this->actingAsEmail('khaled@kalemon.app');
        $learner = Learner::query()->whereNotNull('institution_id')->firstOrFail();

        $ticket = $this->postJson('/api/v1/platform/tickets', ['learner_id' => $learner->id, 'reason' => 'الطالب لا يرى درجاته.'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'support_tickets')
            ->assertJsonPath('data.attributes.institution_id', $learner->institution_id)
            ->assertJsonPath('data.attributes.grants_data_access', true)
            ->json('data');

        $this->getJson("/api/v1/platform/tickets/{$ticket['id']}/learner")
            ->assertOk()
            ->assertJsonPath('meta.learner.id', $learner->id)
            ->assertJsonPath('meta.ticket_no', $ticket['attributes']['ticket_no']);

        $access = AuditLog::query()->where('action', 'ticket.learner_viewed')->firstOrFail();
        $this->assertSame('access', $access->category->value);
        $this->assertStringContainsString('#'.$ticket['attributes']['ticket_no'], $access->target_label);

        $this->actingAsEmail(config('kalemon.owner.email'));
        $this->getJson("/api/v1/platform/tickets/{$ticket['id']}/learner")
            ->assertForbidden()->assertJsonPath('errors.0.code', 'DATA_ACCESS_REQUIRES_TICKET');

        $this->actingAsEmail('khaled@kalemon.app');
        $this->postJson("/api/v1/platform/tickets/{$ticket['id']}/close", ['note' => 'تم الحل.'])
            ->assertOk()->assertJsonPath('data.attributes.status', 'closed')->assertJsonPath('data.attributes.grants_data_access', false);
        $this->getJson("/api/v1/platform/tickets/{$ticket['id']}/learner")->assertForbidden();
        $this->patchJson("/api/v1/platform/tickets/{$ticket['id']}", ['reason' => 'x'])->assertStatus(409)->assertJsonPath('errors.0.code', 'TICKET_CLOSED');
    }

    #[Test]
    public function tickets_get_running_numbers_and_go_to_support_staff_only(): void
    {
        $this->actingAsEmail(config('kalemon.owner.email'));
        $khaled = User::query()->where('email', 'khaled@kalemon.app')->firstOrFail();
        $mona = User::query()->where('email', 'mona@kalemon.app')->firstOrFail();
        $request = SchoolRequest::query()->firstOrFail();

        $first = $this->postJson('/api/v1/platform/tickets', ['reason' => 'متابعة الطلب', 'school_request_id' => $request->id, 'assigned_to' => $khaled->id])
            ->assertCreated()->json('data.attributes.ticket_no');
        $this->postJson('/api/v1/platform/tickets', ['reason' => 'أخرى'])->assertCreated()->assertJsonPath('data.attributes.ticket_no', $first + 1);
        $this->postJson('/api/v1/platform/tickets', ['reason' => 'محرر', 'assigned_to' => $mona->id])
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/assigned_to');

        $this->actingAsEmail('khaled@kalemon.app');
        $this->getJson('/api/v1/platform/tickets?filter[mine]=true')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(2, SupportTicket::query()->count());

        $this->actingAsEmail('mona@kalemon.app');
        $this->getJson('/api/v1/platform/tickets')->assertForbidden();
    }

    private function actingAsEmail(string $email): void
    {
        Sanctum::actingAs(User::query()->where('email', $email)->firstOrFail(), ['platform']);
    }
}
