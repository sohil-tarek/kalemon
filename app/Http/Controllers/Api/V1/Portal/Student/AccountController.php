<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Http\Controllers\Controller;
use App\Services\Portal\StudentAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    use StudentJson;

    public function __construct(private StudentAccount $account) {}

    public function show(Request $request): JsonResponse
    {
        $learner = $this->learner($request);

        return $this->json('student_account', $learner->id, $this->account->account($learner));
    }

    public function preferences(Request $request): JsonResponse
    {
        $input = $request->validate([
            'gloss_lang' => ['sometimes', Rule::in(['en', 'ar', 'fr', 'none'])],
            'ui_lang' => ['sometimes', Rule::in(['ar', 'en'])],
            'timezone' => ['sometimes', 'timezone'],
        ]);

        return $this->json('student_account', $this->learner($request)->id, $this->account->preferences($this->learner($request), $input));
    }

    public function password(Request $request): JsonResponse
    {
        $input = $request->validate([
            'current' => ['required', 'string'],
            'new' => ['required', 'string'],
        ]);
        $this->account->changePassword($this->learner($request), $input['current'], $input['new']);

        return $this->json('student_account', $this->learner($request)->id, ['password_changed' => true]);
    }

    public function notifications(Request $request): JsonResponse
    {
        $filter = $request->query('filter');
        $payload = $this->account->notifications($this->learner($request), is_string($filter) ? $filter : null);
        $rows = collect($payload['rows'])
            ->map(fn (array $row): array => $this->row('notifications', $row['id'], $row))
            ->all();

        return $this->list($rows, ['unread' => $payload['unread']]);
    }

    public function readNotification(Request $request, string $notification): JsonResponse
    {
        $this->account->readNotification($this->learner($request), $notification);

        return $this->json('notifications', $notification, ['read' => true]);
    }

    public function readAllNotifications(Request $request): JsonResponse
    {
        $this->account->readAllNotifications($this->learner($request));

        return $this->json('notifications', 'all', ['read' => true]);
    }

    public function ticket(Request $request): JsonResponse
    {
        $input = $request->validate([
            'topic' => ['required', Rule::in(['technical', 'lesson', 'session', 'account', 'other'])],
            'body' => ['required', 'string', 'max:4000'],
        ]);
        $payload = $this->account->openTicket($this->learner($request), $input['topic'], $input['body']);

        return $this->json('support_tickets', $payload['id'], $payload, [], 201);
    }

    public function upload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'purpose' => ['required', 'string'],
            'file' => ['required', 'file'],
        ]);
        $payload = $this->account->upload($this->learner($request), $data['purpose'], $request->file('file'));

        return $this->json('uploads', $payload['id'], $payload, [], 201);
    }
}
