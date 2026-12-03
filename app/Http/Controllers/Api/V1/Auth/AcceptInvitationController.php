<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\AcceptInvitation;
use App\Http\Controllers\Api\V1\Auth\Concerns\RespondsWithToken;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\AcceptInvitationRequest;
use Illuminate\Http\JsonResponse;

class AcceptInvitationController extends Controller
{
    use RespondsWithToken;

    /**
     * Accept an invitation: set a password and get logged in.
     */
    public function __invoke(AcceptInvitationRequest $request, string $token, AcceptInvitation $acceptInvitation): JsonResponse
    {
        $result = $acceptInvitation->handle(
            $token,
            $request->string('password')->value(),
            $request->filled('name') ? $request->string('name')->value() : null,
            $request->deviceName(),
        );

        return $this->tokenResponse($result['user'], $result['token']);
    }
}
