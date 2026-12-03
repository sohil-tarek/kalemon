<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\AttemptLogin;
use App\Http\Controllers\Api\V1\Auth\Concerns\RespondsWithToken;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\JsonResponse;

class LoginController extends Controller
{
    use RespondsWithToken;

    /**
     * Log in with email and password.
     *
     * Returns a Bearer token, or `meta.two_factor_required` with a `challenge_token`
     * to send to POST /auth/two-factor/challenge.
     */
    public function __invoke(LoginRequest $request, AttemptLogin $attemptLogin): JsonResponse
    {
        $result = $attemptLogin->handle($request->string('email')->lower()->value(), $request->string('password')->value(), $request->deviceName());

        if ($result['challenge_token'] !== null) {
            return $this->metaResponse([
                'two_factor_required' => true,
                'challenge_token' => $result['challenge_token'],
                'expires_in' => config('kalemon.two_factor_challenge_minutes') * 60,
            ]);
        }

        return $this->tokenResponse($result['user'], $result['token']);
    }
}
