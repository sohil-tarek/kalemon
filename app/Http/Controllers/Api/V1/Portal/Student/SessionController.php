<?php

namespace App\Http\Controllers\Api\V1\Portal\Student;

use App\Http\Controllers\Controller;
use App\Services\Portal\StudentSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SessionController extends Controller
{
    use StudentJson;

    public function __construct(private StudentSessions $sessions) {}

    public function index(Request $request): JsonResponse
    {
        $from = $request->query('from');
        $to = $request->query('to');
        $rows = collect($this->sessions->sessions(
            $this->learner($request),
            is_string($from) ? $from : null,
            is_string($to) ? $to : null,
        ))->map(fn (array $session): array => $this->row('sessions', $session['id'], $session))->all();

        return $this->list($rows);
    }

    public function join(Request $request, string $session): JsonResponse
    {
        $payload = $this->sessions->join($this->learner($request), $session);

        return $this->json('sessions', $session, $payload);
    }

    public function ics(Request $request, string $session): Response
    {
        return response($this->sessions->ics($this->learner($request), $session), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="session-'.$session.'.ics"',
        ]);
    }
}
