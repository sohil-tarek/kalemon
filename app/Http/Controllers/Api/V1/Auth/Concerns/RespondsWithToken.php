<?php

namespace App\Http\Controllers\Api\V1\Auth\Concerns;

use App\Enums\TokenAudience;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * The response shape for every endpoint that logs a user in.
 */
trait RespondsWithToken
{
    protected function tokenResponse(User $user, string $token, int $status = 200): JsonResponse
    {
        return (new UserResource($user))
            ->additional(['meta' => [
                'token' => $token,
                'token_type' => 'Bearer',
                'audience' => TokenAudience::forUserType($user->type)->value,
            ]])
            ->response()
            ->setStatusCode($status);
    }

    /**
     * A JSON:API document that only carries `meta` (no primary data).
     *
     * @param  array<string, mixed>  $meta
     */
    protected function metaResponse(array $meta, int $status = 200): JsonResponse
    {
        return new JsonResponse(['meta' => $meta], $status, ['Content-Type' => 'application/vnd.api+json']);
    }
}
