<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SessionController extends Controller
{
    /**
     * The logged-in user and the abilities of the current token.
     */
    public function show(Request $request): UserResource
    {
        return (new UserResource($request->user()))->additional(['meta' => [
            'abilities' => $request->user()->currentAccessToken()->abilities ?? [],
        ]]);
    }

    /**
     * Revoke the current token.
     */
    public function destroy(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }
}
