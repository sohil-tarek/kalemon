<?php

namespace App\Http\Controllers\Api\V1\Portal\Teacher;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class NotificationController extends Controller
{
    use TeacherJson;

    public function index(Request $request): JsonResponse
    {
        $query = $request->user()->notifications()->latest();
        if ($request->query('filter') === 'unread') {
            $query->whereNull('read_at');
        }

        $rows = $query->limit(50)->get()->map(fn (DatabaseNotification $notification): array => $this->row('notifications', $notification->id, [
            'type' => $notification->data['type'] ?? $notification->data['kind'] ?? 'notice',
            'title' => $notification->data['title'] ?? $notification->data['message'] ?? '',
            'body' => $notification->data['body'] ?? $notification->data['message'] ?? '',
            'link' => $notification->data['link'] ?? null,
            'read' => $notification->read_at !== null,
            'created_at' => $notification->created_at?->toIso8601String(),
        ]))->all();

        return $this->list($rows, ['unread' => $request->user()->unreadNotifications()->count()]);
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        $found = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $found->markAsRead();

        return $this->json('notifications', $found->id, ['read' => true]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return $this->json('notifications', 'all', ['read' => true]);
    }
}
