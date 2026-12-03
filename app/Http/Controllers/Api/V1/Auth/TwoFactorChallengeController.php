<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\CompleteTwoFactorChallenge;
use App\Http\Controllers\Api\V1\Auth\Concerns\RespondsWithToken;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\TwoFactorChallengeRequest;
use Illuminate\Http\JsonResponse;

class TwoFactorChallengeController extends Controller
{
    use RespondsWithToken;

    /**
     * Second login step: send the authenticator code (or a recovery code).
     */
    public function __invoke(TwoFactorChallengeRequest $request, CompleteTwoFactorChallenge $completeChallenge): JsonResponse
    {
        $result = $completeChallenge->handle(
            $request->string('challenge_token')->value(),
            $request->filled('code') ? $request->string('code')->value() : null,
            $request->filled('recovery_code') ? $request->string('recovery_code')->value() : null,
            $request->deviceName(),
        );

        return $this->tokenResponse($result['user'], $result['token']);
    }
}
