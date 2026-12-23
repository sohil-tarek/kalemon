<?php

namespace App\Services\Portal;

use App\Enums\AuditCategory;
use App\Enums\TicketStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Learner;
use App\Models\LearnerUpload;
use App\Models\SupportTicket;
use App\Models\TeacherMessage;
use App\Models\TeacherTask;
use App\Models\TeacherTaskProgress;
use App\Support\Audit;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Account, preferences, password, notifications, support tickets and uploads.
 */
class StudentAccount
{
    public function __construct(
        private StudentCourses $courses,
        private StudentGroup $groups,
        private StudentDashboard $dashboard,
        private StudentTasks $tasks,
    ) {}

    /** @var array<string, array{mimes: list<string>, max_kb: int}> */
    private const PURPOSES = [
        'recording' => ['mimes' => ['mp3', 'm4a', 'wav', 'webm', 'ogg'], 'max_kb' => 10240],
        'handwriting' => ['mimes' => ['png', 'jpg', 'jpeg', 'webp'], 'max_kb' => 10240],
        'colouring' => ['mimes' => ['png', 'jpg', 'jpeg', 'webp'], 'max_kb' => 10240],
        'family' => ['mimes' => ['png', 'jpg', 'jpeg', 'pdf', 'mp3', 'm4a', 'webm'], 'max_kb' => 20480],
        'message_audio' => ['mimes' => ['mp3', 'm4a', 'wav', 'webm', 'ogg'], 'max_kb' => 10240],
    ];

    /**
     * @return array<string, mixed>
     */
    public function account(Learner $learner): array
    {
        $learner->loadMissing(['user', 'institution']);
        $group = null;
        try {
            $group = $this->groups->group($learner);
            $group->loadMissing(['teachers.user', 'course']);
        } catch (\Throwable) {
            $group = null;
        }

        return [
            'name' => $learner->name,
            'email' => $learner->user?->email,
            'school' => $learner->institution?->name,
            'group' => $group?->name,
            'teacher' => $group?->leadTeacher()?->user?->name,
            'courses' => $this->courses->courses($learner)->map(fn ($course): array => [
                'id' => $course->id,
                'name' => $course->name,
                'active' => $this->dashboard->activeCourse($learner)?->id === $course->id,
            ])->values()->all(),
            'stars' => (int) $learner->stars,
            'preferences' => [
                'gloss_lang' => $learner->gloss_lang ?? 'en',
                'ui_lang' => $learner->user?->locale ?? 'ar',
                'timezone' => $learner->timezone ?? $learner->institution?->timezone,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preferences(Learner $learner, array $input): array
    {
        $learner->update(array_filter([
            'gloss_lang' => $input['gloss_lang'] ?? null,
            'timezone' => $input['timezone'] ?? null,
        ], fn ($value) => $value !== null));

        if (isset($input['ui_lang'])) {
            $learner->user?->update(['locale' => $input['ui_lang']]);
        }

        return $this->account($learner->fresh(['user', 'institution']));
    }

    public function changePassword(Learner $learner, string $current, string $new): void
    {
        $user = $learner->user;
        abort_if($user === null, 404);

        if (! Hash::check($current, $user->password)) {
            throw BusinessRuleException::make('INVALID_CREDENTIALS', 422);
        }

        validator(['password' => $new], ['password' => ['required', 'string', Password::defaults()]])->validate();

        $token = $user->currentAccessToken();
        DB::transaction(function () use ($user, $token, $new): void {
            $user->forceFill(['password' => $new])->save();
            $user->tokens()->whereKeyNot($token?->getKey())->delete();
            Audit::record('portal.password_changed', AuditCategory::Access, $user, $user->email);
        });
    }

    /**
     * @return array{rows: list<array<string, mixed>>, unread: int}
     */
    public function notifications(Learner $learner, ?string $filter = null): array
    {
        $query = $learner->user->notifications()->latest();
        if ($filter === 'unread') {
            $query->whereNull('read_at');
        }

        $stored = $query->limit(50)->get()->map(fn (DatabaseNotification $notification): array => [
            'id' => $notification->id,
            'type' => $notification->data['type'] ?? 'notice',
            'title' => $notification->data['title'] ?? '',
            'body' => $notification->data['body'] ?? '',
            'link' => $notification->data['link'] ?? null,
            'read' => $notification->read_at !== null,
            'created_at' => $notification->created_at?->toIso8601String(),
        ]);
        $rows = $stored->concat($this->derivedNotifications($learner))->sortByDesc('created_at')->values();
        if ($filter === 'unread') {
            $rows = $rows->where('read', false)->values();
        }

        return [
            'rows' => $rows->take(50)->all(),
            'unread' => $rows->where('read', false)->count(),
        ];
    }

    public function readNotification(Learner $learner, string $notificationId): void
    {
        if (str_starts_with($notificationId, 'message-')) {
            TeacherMessage::query()
                ->whereKey((int) substr($notificationId, 8))
                ->whereHas('thread', fn ($query) => $query->where('learner_id', $learner->id)->where('participant_role', 'student'))
                ->update(['read_at' => now()]);

            return;
        }

        $found = $learner->user->notifications()->whereKey($notificationId)->firstOrFail();
        $found->markAsRead();
    }

    public function readAllNotifications(Learner $learner): void
    {
        $learner->user->unreadNotifications->markAsRead();
        TeacherMessage::query()
            ->whereHas('thread', fn ($query) => $query->where('learner_id', $learner->id)->where('participant_role', 'student'))
            ->where('direction', 'out')
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function derivedNotifications(Learner $learner): array
    {
        $messages = TeacherMessage::query()
            ->whereHas('thread', fn ($query) => $query->where('learner_id', $learner->id)->where('participant_role', 'student'))
            ->where('direction', 'out')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn (TeacherMessage $message): array => [
                'id' => 'message-'.$message->id,
                'type' => 'message',
                'title' => 'رسالة من معلمتك',
                'body' => $message->audio_url ? 'رسالة صوتية' : (string) $message->body,
                'link' => '/student/messages',
                'read' => $message->read_at !== null,
                'created_at' => $message->created_at?->toIso8601String(),
            ]);

        $doneIds = TeacherTaskProgress::query()
            ->where('learner_id', $learner->id)
            ->whereIn('state', ['done', 'done_late'])
            ->pluck('teacher_task_id');
        $tasks = $this->tasks->tasks($learner)
            ->filter(fn (TeacherTask $task): bool => $task->start_at !== null && $task->start_at->lte(now()))
            ->take(20)
            ->map(fn (TeacherTask $task): array => [
                'id' => 'task-'.$task->id,
                'type' => 'task',
                'title' => $task->title,
                'body' => 'لديك مهمة جديدة',
                'link' => '/student/tasks',
                'read' => $doneIds->contains($task->id),
                'created_at' => $task->start_at?->toIso8601String(),
            ]);

        return $messages->concat($tasks)->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function openTicket(Learner $learner, string $topic, string $body): array
    {
        $ticket = SupportTicket::query()->create([
            'ticket_no' => ((int) SupportTicket::query()->max('ticket_no')) + 1,
            'institution_id' => $learner->institution_id,
            'learner_id' => $learner->id,
            'opened_by' => $learner->user_id,
            'reason' => $topic.': '.$body,
            'topic' => $topic,
            'body' => $body,
            'status' => TicketStatus::Open,
            'opened_at' => now(),
        ]);

        return [
            'id' => $ticket->id,
            'ticket_no' => $ticket->ticket_no,
            'topic' => $ticket->topic,
            'body' => $ticket->body,
            'status' => $ticket->status->value,
            'created_at' => $ticket->opened_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function upload(Learner $learner, string $purpose, UploadedFile $file): array
    {
        if (! isset(self::PURPOSES[$purpose])) {
            throw BusinessRuleException::make('UPLOAD_TYPE_UNSUPPORTED', 422);
        }

        $rules = self::PURPOSES[$purpose];
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: '');
        if (! in_array($extension, $rules['mimes'], true) || $file->getSize() > $rules['max_kb'] * 1024) {
            throw BusinessRuleException::make($file->getSize() > $rules['max_kb'] * 1024 ? 'UPLOAD_TOO_LARGE' : 'UPLOAD_TYPE_UNSUPPORTED', 422);
        }

        $path = 'learner-uploads/'.$learner->id.'/'.Str::uuid().'.'.$extension;
        Storage::disk(config('kalemon.media.disk'))->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'public']);

        $upload = LearnerUpload::query()->create([
            'learner_id' => $learner->id,
            'institution_id' => $learner->institution_id,
            'purpose' => $purpose,
            'path' => $path,
            'mime' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize(),
        ]);

        return [
            'id' => $upload->id,
            'url' => Storage::disk(config('kalemon.media.disk'))->url($path),
            'mime' => $upload->mime,
            'size' => $upload->size,
            'purpose' => $upload->purpose,
        ];
    }
}
