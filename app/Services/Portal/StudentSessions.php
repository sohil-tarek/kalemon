<?php

namespace App\Services\Portal;

use App\Exceptions\BusinessRuleException;
use App\Models\Learner;
use App\Models\TeacherSession;
use App\Models\TeacherSessionAttendance;
use App\Services\Meetings\BigBlueButton;

/**
 * Class sessions the student can see, join, and add to a calendar.
 */
class StudentSessions
{
    public function __construct(
        private StudentGroup $groups,
        private BigBlueButton $meetings,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function sessions(Learner $learner, ?string $from = null, ?string $to = null): array
    {
        $groupIds = $this->groups->groups($learner)->pluck('id');

        return TeacherSession::query()
            ->whereIn('learner_group_id', $groupIds)
            ->when($from, fn ($query, $value) => $query->whereDate('start_at', '>=', $value))
            ->when($to, fn ($query, $value) => $query->whereDate('start_at', '<=', $value))
            ->with(['group.course', 'group.teachers.user'])
            ->orderBy('start_at')
            ->get()
            ->map(fn (TeacherSession $session): array => $this->row($learner, $session))
            ->all();
    }

    public function session(Learner $learner, string $sessionId): TeacherSession
    {
        $groupIds = $this->groups->groups($learner)->pluck('id');
        $session = TeacherSession::query()
            ->whereIn('learner_group_id', $groupIds)
            ->whereKey((int) $sessionId)
            ->with(['group.course', 'group.teachers.user'])
            ->first();
        abort_if($session === null, 404);

        return $session;
    }

    /**
     * @return array<string, mixed>
     */
    public function join(Learner $learner, string $sessionId): array
    {
        $session = $this->session($learner, $sessionId);
        if ($session->mode === 'onsite') {
            throw BusinessRuleException::make('SESSION_ONSITE', 422);
        }

        $opens = $session->start_at->copy()->subMinutes(10);
        if (now()->lt($opens) || now()->gt($session->end_at)) {
            throw BusinessRuleException::make('SESSION_JOIN_CLOSED', 409);
        }

        $joinUrl = $this->meetings->attendeeJoinUrl(
            $session,
            $learner->name,
            'student-'.$learner->id,
        );

        return [
            'id' => $session->id,
            'join_url' => $joinUrl,
        ];
    }

    public function ics(Learner $learner, string $sessionId): string
    {
        $session = $this->session($learner, $sessionId);
        $stamp = now()->utc()->format('Ymd\THis\Z');
        $start = $session->start_at->utc()->format('Ymd\THis\Z');
        $end = $session->end_at->utc()->format('Ymd\THis\Z');
        $title = addcslashes($session->title, ',;\\');

        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Kalemon//Student//AR\r\nBEGIN:VEVENT\r\nUID:session-{$session->id}@kalemon\r\nDTSTAMP:{$stamp}\r\nDTSTART:{$start}\r\nDTEND:{$end}\r\nSUMMARY:{$title}\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    /**
     * @return array<string, mixed>
     */
    public function row(Learner $learner, TeacherSession $session): array
    {
        $session->loadMissing(['group.course', 'group.teachers.user']);
        $attendance = TeacherSessionAttendance::query()
            ->where('teacher_session_id', $session->id)
            ->where('learner_id', $learner->id)
            ->first();
        $opens = $session->start_at->copy()->subMinutes(10);
        $joinable = $session->mode !== 'onsite' && now()->gte($opens) && now()->lte($session->end_at);

        return [
            'id' => $session->id,
            'title' => $session->title,
            'teacher_name' => $session->group?->leadTeacher()?->user?->name,
            'group_name' => $session->group?->name,
            'course_name' => $session->group?->course?->name,
            'start_at' => $session->start_at->toIso8601String(),
            'end_at' => $session->end_at->toIso8601String(),
            'duration_min' => (int) $session->start_at->diffInMinutes($session->end_at),
            'mode' => $session->mode,
            'room' => $session->room,
            'state' => $session->state(),
            'joinable' => $joinable,
            'my_attendance' => $attendance?->status,
            'recording_url' => $session->recording_url,
        ];
    }
}
