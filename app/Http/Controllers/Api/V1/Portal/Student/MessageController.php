<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Http\Controllers\Controller;
use App\Services\Portal\StudentMessages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MessageController extends Controller
{
    use StudentJson;

    public function __construct(private StudentMessages $messages) {}

    public function threads(Request $request): JsonResponse
    {
        $rows = collect($this->messages->threads($this->learner($request)))
            ->map(fn (array $thread): array => $this->row('threads', $thread['id'], $thread))
            ->all();

        return $this->list($rows);
    }

    public function messages(Request $request, string $thread): JsonResponse
    {
        $before = $request->query('before');
        $rows = collect($this->messages->messages($this->learner($request), $thread, is_string($before) ? $before : null))
            ->map(fn (array $message): array => $this->row('messages', $message['id'], $message))
            ->all();

        return $this->list($rows);
    }

    public function send(Request $request, string $thread): JsonResponse
    {
        $input = $request->validate([
            'body' => ['nullable', 'string', 'max:4000'],
            'upload_id' => ['nullable', 'integer'],
            'audio_url' => ['nullable', 'string', 'max:500'],
            'duration_sec' => ['nullable', 'integer', 'min:1', 'max:60'],
            'audio' => ['nullable', 'file'],
            'file' => ['nullable', 'file'],
        ]);
        $file = $request->file('audio') ?? $request->file('file');
        abort_if(($input['body'] ?? '') === '' && ! isset($input['upload_id']) && ! isset($input['audio_url']) && $file === null, 422);
        $payload = $this->messages->send($this->learner($request), $thread, $input, $file);

        return $this->json('messages', $payload['id'], $payload, [], 201);
    }

    public function read(Request $request, string $thread): JsonResponse
    {
        return $this->json('threads', $thread, $this->messages->read($this->learner($request), $thread));
    }

    public function quickReplies(): JsonResponse
    {
        $rows = collect($this->messages->quickReplies())
            ->map(fn (array $reply): array => $this->row('quick_replies', $reply['id'], $reply))
            ->all();

        return $this->list($rows);
    }
}
