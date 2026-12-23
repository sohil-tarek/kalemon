<?php

namespace App\Services\Meetings;

use App\Exceptions\BusinessRuleException;
use App\Models\TeacherSession;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;

class BigBlueButton
{
    private string $algorithm = 'sha256';

    public function moderatorJoinUrl(TeacherSession $session, string $fullName, string $userId): string
    {
        $this->ensureConfigured();

        $meetingId = 'kalemon-session-'.$session->id;
        $this->createMeeting($session, $meetingId);

        return $this->signedUrl('join', [
            'fullName' => $fullName,
            'meetingID' => $meetingId,
            'role' => 'MODERATOR',
            'userID' => $userId,
            'redirect' => 'true',
            'logoutURL' => rtrim((string) config('kalemon.portal_frontend_url'), '/').'/teacher/schedule',
        ]);
    }

    public function attendeeJoinUrl(TeacherSession $session, string $fullName, string $userId): string
    {
        $this->ensureConfigured();

        $meetingId = 'kalemon-session-'.$session->id;
        $this->createMeeting($session, $meetingId);

        return $this->signedUrl('join', [
            'fullName' => $fullName,
            'meetingID' => $meetingId,
            'role' => 'VIEWER',
            'userID' => $userId,
            'redirect' => 'true',
            'logoutURL' => rtrim((string) config('kalemon.portal_frontend_url'), '/').'/student/schedule',
        ]);
    }

    private function createMeeting(TeacherSession $session, string $meetingId): void
    {
        $minutes = 30;
        if ($session->end_at->isFuture()) {
            $minutes = max(30, (int) now()->diffInMinutes($session->end_at) + 15);
        }

        $xml = $this->call('create', [
            'name' => $session->title,
            'meetingID' => $meetingId,
            'attendeePW' => $this->password('attendee', $session->id),
            'moderatorPW' => $this->password('moderator', $session->id),
            'record' => $session->recorded ? 'true' : 'false',
            'duration' => (string) $minutes,
            'logoutURL' => rtrim((string) config('kalemon.portal_frontend_url'), '/').'/teacher/schedule',
        ]);

        if ((string) $xml->returncode !== 'SUCCESS') {
            throw BusinessRuleException::make('BBB_UNAVAILABLE', 503);
        }
    }

    /**
     * @param  array<string, string>  $params
     */
    private function call(string $name, array $params): SimpleXMLElement
    {
        $response = Http::timeout(20)->get($this->signedUrl($name, $params));
        if (! $response->successful()) {
            throw BusinessRuleException::make('BBB_UNAVAILABLE', 503);
        }

        $xml = @simplexml_load_string($response->body());
        if (! $xml instanceof SimpleXMLElement) {
            throw BusinessRuleException::make('BBB_UNAVAILABLE', 503);
        }

        if ((string) $xml->messageKey === 'checksumError' && $this->algorithm !== 'sha1') {
            $this->algorithm = 'sha1';
            $response = Http::timeout(20)->get($this->signedUrl($name, $params));
            $xml = @simplexml_load_string($response->body());
            if (! $xml instanceof SimpleXMLElement) {
                throw BusinessRuleException::make('BBB_UNAVAILABLE', 503);
            }
        }

        return $xml;
    }

    /**
     * @param  array<string, string>  $params
     */
    private function signedUrl(string $name, array $params): string
    {
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $checksum = hash($this->algorithm, $name.$query.(string) config('kalemon.bbb.secret'));

        return $this->apiBase().'/'.$name.'?'.$query.'&checksum='.$checksum;
    }

    private function apiBase(): string
    {
        $base = rtrim((string) config('kalemon.bbb.url'), '/');
        if (! str_ends_with($base, '/api')) {
            $base .= '/api';
        }

        return $base;
    }

    private function password(string $role, int $sessionId): string
    {
        return substr(hash_hmac('sha256', $role.':'.$sessionId, (string) config('app.key')), 0, 32);
    }

    private function ensureConfigured(): void
    {
        if (blank(config('kalemon.bbb.url')) || blank(config('kalemon.bbb.secret'))) {
            throw BusinessRuleException::make('BBB_NOT_CONFIGURED', 503);
        }
    }
}
