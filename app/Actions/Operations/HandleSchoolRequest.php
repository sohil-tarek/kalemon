<?php

namespace App\Actions\Operations;

use App\Enums\AuditCategory;
use App\Enums\SchoolRequestStatus;
use App\Enums\SchoolRequestType;
use App\Exceptions\BusinessRuleException;
use App\Models\SchoolRequest;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * School requests (طلبات المدارس): "نفّذ" marks a request done — a seats request also changes the
 * school's seats (rule 12) — and "رفض بملاحظة" rejects it with a note.
 */
class HandleSchoolRequest
{
    private const SEAT_FIELDS = ['student_seats', 'teacher_seats'];

    public function complete(SchoolRequest $request, ?string $note = null): SchoolRequest
    {
        $this->ensureOpen($request);

        return DB::transaction(function () use ($request, $note): SchoolRequest {
            $metadata = $request->type === SchoolRequestType::Seats ? ['seats' => $this->applySeats($request)] : [];

            $this->close($request, SchoolRequestStatus::Done, $note);
            Audit::record('school_request.done', AuditCategory::Institutions, $request, $this->label($request), $metadata);

            return $request;
        });
    }

    public function reject(SchoolRequest $request, string $note): SchoolRequest
    {
        $this->ensureOpen($request);

        return DB::transaction(function () use ($request, $note): SchoolRequest {
            $this->close($request, SchoolRequestStatus::Rejected, $note);
            Audit::record('school_request.rejected', AuditCategory::Institutions, $request, $this->label($request), ['note' => $note]);

            return $request;
        });
    }

    /**
     * Sets the requested seats ({"teacher_seats": {"from": 10, "to": 12}}). Never below the seats in use.
     *
     * @return array<string, array{from: int, to: int}>
     */
    private function applySeats(SchoolRequest $request): array
    {
        $institution = $request->institution()->lockForUpdate()->firstOrFail();
        $changes = [];

        foreach (self::SEAT_FIELDS as $field) {
            $to = $request->requested_value[$field]['to'] ?? null;

            if ($to === null) {
                continue;
            }

            if (! is_numeric($to) || (int) $to < 0) {
                throw BusinessRuleException::make('INVALID_SEATS_REQUEST', 422);
            }

            $used = $field === 'student_seats' ? $institution->usedStudentSeats() : $institution->usedTeacherSeats();

            if ((int) $to < $used) {
                throw BusinessRuleException::make('SEATS_BELOW_USAGE', meta: ['field' => $field, 'used' => $used]);
            }

            $changes[$field] = ['from' => (int) $institution->{$field}, 'to' => (int) $to];
            $institution->{$field} = (int) $to;
        }

        if ($changes === []) {
            throw BusinessRuleException::make('INVALID_SEATS_REQUEST', 422);
        }

        $institution->save();

        return $changes;
    }

    private function close(SchoolRequest $request, SchoolRequestStatus $status, ?string $note): void
    {
        $request->update([
            'status' => $status,
            'resolution_note' => $note,
            'handled_by' => request()->user()?->getKey(),
            'handled_at' => now(),
        ]);
    }

    private function ensureOpen(SchoolRequest $request): void
    {
        if ($request->status !== SchoolRequestStatus::Open) {
            throw BusinessRuleException::make('REQUEST_ALREADY_HANDLED');
        }
    }

    private function label(SchoolRequest $request): string
    {
        return $request->loadMissing('institution')->institution->name.' › '.$request->title;
    }
}
