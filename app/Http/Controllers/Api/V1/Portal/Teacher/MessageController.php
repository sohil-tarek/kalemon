<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Learner;
use App\Models\TeacherMessage;
use App\Models\TeacherThread;
use App\Models\User;
use App\Services\Portal\TeacherScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MessageController extends Controller
{
    use TeacherJson;

    public function __construct(private TeacherScope $scope) {}

    public function threads(Request $request): JsonResponse
    {
        $type = $request->query('type', 'all');
        $rows = TeacherThread::query()
            ->where('teacher_member_id', $this->scope->memberId())
            ->when($type === 'guardians', fn ($query) => $query->where('participant_role', 'guardian'))
            ->when($type === 'students', fn ($query) => $query->where('participant_role', 'student'))
            ->with(['learner:id,name', 'participant:id,name', 'group:id,name'])
            ->latest('last_message_at')
            ->get()
            ->map(fn (TeacherThread $thread): array => $this->row('teacher-threads', $thread->id, $this->threadAttributes($thread)))
            ->all();

        return $this->list($rows);
    }

    public function messages(Request $request, string $thread): JsonResponse
    {
        $found = $this->scope->thread($thread);
        $query = $found->messages()->orderByDesc('id');
        if ($request->filled('before')) {
            $query->where('id', '<', (int) $request->query('before'));
        }
        $rows = $query->limit(50)->get()->sortBy('id')->values()
            ->map(fn (TeacherMessage $message): array => $this->row('teacher-messages', $message->id, [
                'thread_id' => $message->teacher_thread_id,
                'direction' => $message->direction,
                'body' => $message->body,
                'original_locale' => $message->original_locale,
                'translation' => $message->translation,
                'delivered_locale' => $message->delivered_locale,
                'sent_at' => $message->created_at?->toIso8601String(),
                'read_at' => $message->read_at?->toIso8601String(),
            ]))->all();

        return $this->list($rows);
    }

    public function reply(Request $request, string $thread): JsonResponse
    {
        $found = $this->scope->thread($thread);
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        $message = $this->append($found, $request->user(), $data['body']);

        return $this->json('teacher-messages', $message->id, [
            'body' => $message->body,
            'direction' => 'out',
            'sent_at' => $message->created_at?->toIso8601String(),
        ], [], 201);
    }

    public function read(string $thread): JsonResponse
    {
        $found = $this->scope->thread($thread);
        $found->update(['teacher_read_at' => now()]);
        $found->messages()->where('direction', 'in')->whereNull('read_at')->update(['read_at' => now()]);

        return $this->json('teacher-threads', $found->id, $this->threadAttributes($found->fresh(['learner', 'participant', 'group'])));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'recipient_type' => ['required', 'in:guardian,student'],
            'recipient_id' => ['required', 'integer'],
            'subject' => ['required', 'string', 'max:190'],
            'body' => ['required', 'string', 'max:4000'],
            'request_read_receipt' => ['sometimes', 'boolean'],
        ]);

        [$learner, $user, $groupId] = $this->recipient($data['recipient_type'], (int) $data['recipient_id']);
        $thread = TeacherThread::query()->create([
            'institution_id' => $this->scope->schoolId(),
            'teacher_member_id' => $this->scope->memberId(),
            'learner_group_id' => $groupId,
            'participant_role' => $data['recipient_type'],
            'participant_user_id' => $user?->id,
            'learner_id' => $learner->id,
            'subject' => $data['subject'],
            'request_read_receipt' => (bool) ($data['request_read_receipt'] ?? false),
            'teacher_read_at' => now(),
            'last_message_at' => now(),
        ]);
        $this->append($thread, $request->user(), $data['body'], $user);

        return $this->json('teacher-threads', $thread->id, $this->threadAttributes($thread->fresh(['learner', 'participant', 'group'])), [], 201);
    }

    public function broadcast(Request $request): JsonResponse
    {
        $data = $request->validate([
            'group_id' => ['required', 'integer'],
            'audience' => ['required', 'in:students,guardians'],
            'subject' => ['required', 'string', 'max:190'],
            'body' => ['required', 'string', 'max:4000'],
            'request_read_receipt' => ['sometimes', 'boolean'],
        ]);
        $group = $this->scope->group($data['group_id']);
        $created = 0;
        foreach ($group->learners()->with(['guardian', 'guardianLinks.guardian', 'user'])->get() as $student) {
            $recipientId = $data['audience'] === 'students'
                ? $student->id
                : ($student->guardian ?? $student->guardianLinks->first()?->guardian)?->id;
            if ($recipientId === null) {
                continue;
            }
            [$learner, $user, $groupId] = $this->recipient($data['audience'] === 'students' ? 'student' : 'guardian', (int) $recipientId);
            $thread = TeacherThread::query()->create([
                'institution_id' => $this->scope->schoolId(),
                'teacher_member_id' => $this->scope->memberId(),
                'learner_group_id' => $groupId,
                'participant_role' => $data['audience'] === 'students' ? 'student' : 'guardian',
                'participant_user_id' => $user?->id,
                'learner_id' => $learner->id,
                'subject' => $data['subject'],
                'request_read_receipt' => (bool) ($data['request_read_receipt'] ?? false),
                'teacher_read_at' => now(),
                'last_message_at' => now(),
            ]);
            $this->append($thread, $request->user(), $data['body'], $user);
            $created++;
        }

        return $this->json('teacher-broadcast', $group->id, ['created' => $created], ['created' => $created], 201);
    }

    public function archive(string $thread): JsonResponse
    {
        $found = $this->scope->thread($thread);
        $found->update(['archived_at' => now()]);

        return $this->json('teacher-threads', $found->id, $this->threadAttributes($found->fresh(['learner', 'participant', 'group'])));
    }

    public function unarchive(string $thread): JsonResponse
    {
        $found = $this->scope->thread($thread);
        $found->update(['archived_at' => null]);

        return $this->json('teacher-threads', $found->id, $this->threadAttributes($found->fresh(['learner', 'participant', 'group'])));
    }

    public function destroy(string $thread): JsonResponse
    {
        $found = $this->scope->thread($thread);
        if ($found->participant_role === 'student') {
            throw BusinessRuleException::make('STUDENT_THREAD_NOT_DELETABLE', 409);
        }
        $found->delete();

        return new JsonResponse(null, 204);
    }

    public function recipients(Request $request): JsonResponse
    {
        $type = $request->validate(['type' => ['required', 'in:guardian,student']])['type'];
        $groups = $this->scope->groups()->with(['learners.guardian', 'learners.guardianLinks.guardian'])->get();
        $rows = [];
        foreach ($groups as $group) {
            foreach ($group->learners as $student) {
                if ($type === 'student') {
                    $rows[] = $this->row('recipients', $student->id, [
                        'name' => $student->name,
                        'group_id' => $group->id,
                        'group_name' => $group->name,
                        'role' => 'student',
                    ]);
                } else {
                    $guardian = $student->guardian ?? $student->guardianLinks->first()?->guardian;
                    if ($guardian !== null) {
                        $rows[] = $this->row('recipients', $guardian->id, [
                            'name' => $guardian->name,
                            'student_id' => $student->id,
                            'student_name' => $student->name,
                            'group_id' => $group->id,
                            'group_name' => $group->name,
                            'role' => 'guardian',
                        ]);
                    }
                }
            }
        }

        return $this->list($rows);
    }

    private function append(TeacherThread $thread, User $sender, string $body, ?User $recipient = null): TeacherMessage
    {
        $locale = $recipient?->locale;
        $message = TeacherMessage::query()->create([
            'teacher_thread_id' => $thread->id,
            'sender_user_id' => $sender->id,
            'direction' => 'out',
            'body' => $body,
            'original_locale' => 'ar',
            'translation' => null,
            'delivered_locale' => $locale && $locale !== 'ar' ? $locale : 'ar',
        ]);
        $thread->update(['last_message_at' => now(), 'teacher_read_at' => now()]);

        return $message;
    }

    /**
     * @return array{0: Learner, 1: User|null, 2: int}
     */
    private function recipient(string $type, int $id): array
    {
        $groups = $this->scope->groups()->with(['learners.guardian', 'learners.guardianLinks.guardian'])->get();
        foreach ($groups as $group) {
            foreach ($group->learners as $student) {
                if ($type === 'student' && $student->id === $id) {
                    return [$student, $student->user, $group->id];
                }
                $guardian = $student->guardian ?? $student->guardianLinks->first()?->guardian;
                if ($type === 'guardian' && $guardian?->id === $id) {
                    return [$student, $guardian, $group->id];
                }
            }
        }

        throw BusinessRuleException::make('NOT_YOUR_STUDENT', 403);
    }

    /**
     * @return array<string, mixed>
     */
    private function threadAttributes(TeacherThread $thread): array
    {
        $name = $thread->participant_role === 'guardian'
            ? ($thread->participant?->name ?? '').' · '.($thread->learner?->name ?? '')
            : ($thread->learner?->name ?? '');

        return [
            'participant_name' => trim($name, ' ·'),
            'participant_role' => $thread->participant_role,
            'group_id' => $thread->learner_group_id,
            'group_name' => $thread->group?->name,
            'subject' => $thread->subject,
            'unread' => $thread->teacher_read_at === null || ($thread->last_message_at !== null && $thread->teacher_read_at->lt($thread->last_message_at)),
            'last_at' => $thread->last_message_at?->toIso8601String(),
        ];
    }
}
