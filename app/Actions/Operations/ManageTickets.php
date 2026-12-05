<?php

namespace App\Actions\Operations;

use App\Enums\AuditCategory;
use App\Enums\PlatformRole;
use App\Enums\TicketStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Learner;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Support tickets (تذاكر الدعم). A ticket with a learner is the only way support staff may open that
 * learner's data (rule 18): only the assignee, only while it is open, and every look is audited
 * in the "access" category ("وصول طارئ لبيانات طالب بتذكرة #482").
 */
class ManageTickets
{
    /**
     * @param  array{reason: string, institution_id?: int|null, learner_id?: int|null, school_request_id?: int|null, assigned_to?: int|null}  $data
     */
    public function open(array $data, User $by): SupportTicket
    {
        $learner = isset($data['learner_id']) ? Learner::query()->findOrFail($data['learner_id']) : null;
        $institutionId = $data['institution_id'] ?? $learner?->institution_id;

        if ($learner !== null && $learner->institution_id !== null && $institutionId !== $learner->institution_id) {
            throw ValidationException::withMessages(['learner_id' => __('validation.exists', ['attribute' => 'learner_id'])]);
        }

        $assignee = $this->assignee($data['assigned_to'] ?? $by->id);

        return DB::transaction(function () use ($data, $by, $learner, $institutionId, $assignee): SupportTicket {
            $ticket = SupportTicket::query()->create([
                'ticket_no' => (int) SupportTicket::query()->orderByDesc('ticket_no')->lockForUpdate()->value('ticket_no') + 1,
                'institution_id' => $institutionId,
                'learner_id' => $learner?->id,
                'school_request_id' => $data['school_request_id'] ?? null,
                'opened_by' => $by->id,
                'assigned_to' => $assignee->id,
                'reason' => $data['reason'],
                'status' => TicketStatus::Open,
                'opened_at' => now(),
            ]);

            Audit::record('ticket.opened', $learner !== null ? AuditCategory::Access : AuditCategory::Institutions, $ticket, $this->label($ticket), [
                'ticket_no' => $ticket->ticket_no,
                'learner_id' => $learner?->id,
                'granted_to' => $assignee->id,
            ]);

            return $ticket;
        });
    }

    /**
     * @param  array{reason?: string, assigned_to?: int}  $changes
     */
    public function update(SupportTicket $ticket, array $changes): SupportTicket
    {
        $this->ensureOpen($ticket);

        if (isset($changes['assigned_to'])) {
            $changes['assigned_to'] = $this->assignee($changes['assigned_to'])->id;
        }

        return DB::transaction(function () use ($ticket, $changes): SupportTicket {
            $ticket->fill(array_intersect_key($changes, array_flip(['reason', 'assigned_to'])));
            $dirty = $ticket->getDirty();
            $ticket->save();

            if ($dirty !== []) {
                Audit::record('ticket.updated', $ticket->learner_id !== null ? AuditCategory::Access : AuditCategory::Institutions, $ticket, $this->label($ticket), [
                    'ticket_no' => $ticket->ticket_no,
                    'fields' => array_keys($dirty),
                ]);
            }

            return $ticket;
        });
    }

    /**
     * Closing a ticket ends the access to the learner's data.
     */
    public function close(SupportTicket $ticket, ?string $note = null): SupportTicket
    {
        $this->ensureOpen($ticket);

        return DB::transaction(function () use ($ticket, $note): SupportTicket {
            $ticket->update(['status' => TicketStatus::Closed, 'closed_at' => now()]);
            Audit::record('ticket.closed', $ticket->learner_id !== null ? AuditCategory::Access : AuditCategory::Institutions, $ticket, $this->label($ticket), array_filter([
                'ticket_no' => $ticket->ticket_no,
                'note' => $note,
            ]));

            return $ticket;
        });
    }

    /**
     * The learner's data, opened through this ticket. Audited on every call.
     *
     * @return array<string, mixed>
     */
    public function learnerRecord(SupportTicket $ticket, User $viewer): array
    {
        if ($ticket->status !== TicketStatus::Open || $ticket->learner_id === null || $ticket->assigned_to !== $viewer->id) {
            throw BusinessRuleException::make('DATA_ACCESS_REQUIRES_TICKET', 403);
        }

        $learner = $ticket->learner()->with(['institution:id,name', 'enrollments.course:id,code,name', 'mastery'])->firstOrFail();
        $attempts = $learner->examAttempts()->with('exam:id,title')->latest('started_at')->limit(20)->get();

        Audit::record('ticket.learner_viewed', AuditCategory::Access, $learner, __('audit.ticket_access_label', ['name' => $learner->name, 'no' => $ticket->ticket_no]), [
            'ticket_no' => $ticket->ticket_no,
        ]);

        return [
            'ticket_no' => $ticket->ticket_no,
            'learner' => [
                'id' => $learner->id,
                'name' => $learner->name,
                'birth_year' => $learner->birth_year,
                'is_adult' => $learner->is_adult,
                'country_code' => $learner->country_code,
                'status' => $learner->status->value,
                'institution' => $learner->institution?->only(['id', 'name']),
                'last_active_at' => $learner->last_active_at?->toIso8601ZuluString(),
            ],
            'enrollments' => $learner->enrollments->map(fn ($enrollment): array => [
                'course' => $enrollment->course?->only(['id', 'code', 'name']),
                'status' => $enrollment->status?->value,
                'progress_percent' => $enrollment->progress_percent === null ? null : (float) $enrollment->progress_percent,
                'current_division_uid' => $enrollment->current_division_uid,
                'current_unit_uid' => $enrollment->current_unit_uid,
            ])->all(),
            'recent_attempts' => $attempts->map(fn ($attempt): array => [
                'exam' => $attempt->exam?->only(['id', 'title']),
                'attempt_no' => $attempt->attempt_no,
                'score' => $attempt->score === null ? null : (float) $attempt->score,
                'passed' => $attempt->passed,
                'started_at' => $attempt->started_at?->toIso8601ZuluString(),
                'submitted_at' => $attempt->submitted_at?->toIso8601ZuluString(),
            ])->all(),
            'mastery' => $learner->mastery->map(fn ($row): array => [
                'unit_outcome_uid' => $row->unit_outcome_uid,
                'mastery_level' => (float) $row->mastery_level,
            ])->all(),
        ];
    }

    /**
     * Tickets go to technical support or the owner.
     */
    private function assignee(int $userId): User
    {
        $user = User::query()->find($userId);

        if ($user === null || ! $user->isActive() || ! $user->hasPlatformRole(PlatformRole::TechnicalSupport, PlatformRole::Owner)) {
            throw ValidationException::withMessages(['assigned_to' => __('errors.codes.TICKET_ASSIGNEE_INVALID')]);
        }

        return $user;
    }

    private function ensureOpen(SupportTicket $ticket): void
    {
        if ($ticket->status !== TicketStatus::Open) {
            throw BusinessRuleException::make('TICKET_CLOSED');
        }
    }

    private function label(SupportTicket $ticket): string
    {
        return '#'.$ticket->ticket_no.($ticket->learner_id !== null ? ' › '.$ticket->loadMissing('learner')->learner->name : '');
    }
}
