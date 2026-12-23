<?php

namespace App\Services\Portal;

use App\Models\Learner;
use App\Models\LearnerUpload;
use App\Models\TeacherMessage;
use App\Models\TeacherThread;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Messages between the student and the group teacher. Guardians can read the same thread.
 */
class StudentMessages
{
    public function __construct(private StudentAccount $account) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function threads(Learner $learner): array
    {
        return TeacherThread::query()
            ->where('learner_id', $learner->id)
            ->where('participant_role', 'student')
            ->with(['group.teachers.user', 'group'])
            ->latest('last_message_at')
            ->get()
            ->map(fn (TeacherThread $thread): array => $this->thread($thread))
            ->all();
    }

    public function threadFor(Learner $learner, string $threadId): TeacherThread
    {
        $thread = TeacherThread::query()
            ->where('learner_id', $learner->id)
            ->where('participant_role', 'student')
            ->whereKey((int) $threadId)
            ->with(['group.teachers.user', 'group'])
            ->first();
        abort_if($thread === null, 404);

        return $thread;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function messages(Learner $learner, string $threadId, ?string $before = null): array
    {
        $thread = $this->threadFor($learner, $threadId);
        $query = $thread->messages()->orderByDesc('id');
        if ($before !== null && $before !== '') {
            $query->where('id', '<', (int) $before);
        }

        return $query->limit(50)->get()->sortBy('id')->values()
            ->map(fn (TeacherMessage $message): array => [
                'id' => $message->id,
                'thread_id' => $message->teacher_thread_id,
                'direction' => $message->direction === 'out' ? 'in' : 'out',
                'body' => $message->body,
                'audio_url' => $message->audio_url,
                'duration_sec' => $message->duration_sec,
                'sent_at' => $message->created_at?->toIso8601String(),
                'read_at' => $message->read_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function send(Learner $learner, string $threadId, array $input, ?UploadedFile $file = null): array
    {
        $thread = $this->threadFor($learner, $threadId);
        $audioUrl = $input['audio_url'] ?? null;
        $duration = isset($input['duration_sec']) ? (int) $input['duration_sec'] : null;
        if ($file !== null) {
            $upload = $this->account->upload($learner, 'message_audio', $file);
            $input['upload_id'] = $upload['id'];
        }
        if (isset($input['upload_id'])) {
            $upload = LearnerUpload::query()
                ->where('learner_id', $learner->id)
                ->whereKey((int) $input['upload_id'])
                ->first();
            abort_if($upload === null, 404);
            $audioUrl = Storage::disk(config('kalemon.media.disk'))->url($upload->path);
            $duration = $upload->duration_sec ?? $duration;
        }

        $message = TeacherMessage::query()->create([
            'teacher_thread_id' => $thread->id,
            'sender_user_id' => $learner->user_id,
            'direction' => 'in',
            'body' => $input['body'] ?? '',
            'audio_url' => $audioUrl,
            'duration_sec' => $duration,
            'original_locale' => 'ar',
            'delivered_locale' => 'ar',
        ]);
        $thread->update(['last_message_at' => now(), 'student_read_at' => now()]);

        return [
            'id' => $message->id,
            'thread_id' => $thread->id,
            'direction' => 'out',
            'body' => $message->body,
            'audio_url' => $message->audio_url,
            'duration_sec' => $message->duration_sec,
            'sent_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function read(Learner $learner, string $threadId): array
    {
        $thread = $this->threadFor($learner, $threadId);
        $thread->update(['student_read_at' => now()]);
        $thread->messages()->where('direction', 'out')->whereNull('read_at')->update(['read_at' => now()]);

        return $this->thread($thread->fresh(['group.teachers.user', 'group']));
    }

    /**
     * @return list<array{id: string, text: string}>
     */
    public function quickReplies(): array
    {
        return [
            ['id' => 'thanks', 'text' => 'شكراً، فهمتُ 🙂'],
            ['id' => 'confused', 'text' => 'لم أفهم الدرس'],
            ['id' => 'done', 'text' => 'أنجزت المهمة وأرسلتها'],
            ['id' => 'later', 'text' => 'هل أستطيع تأجيل المهمة؟'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function thread(TeacherThread $thread): array
    {
        $unread = $thread->messages()
            ->where('direction', 'out')
            ->whereNull('read_at')
            ->exists();

        return [
            'id' => $thread->id,
            'teacher_name' => $thread->group?->leadTeacher()?->user?->name,
            'group_name' => $thread->group?->name,
            'subject' => $thread->subject,
            'unread' => $unread,
            'last_at' => $thread->last_message_at?->toIso8601String(),
        ];
    }
}
