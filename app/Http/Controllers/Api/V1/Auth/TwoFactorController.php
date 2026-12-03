<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\ConfirmTwoFactor;
use App\Actions\Auth\DisableTwoFactor;
use App\Actions\Auth\EnableTwoFactor;
use App\Http\Controllers\Api\V1\Auth\Concerns\RespondsWithToken;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ConfirmTwoFactorRequest;
use App\Http\Requests\Auth\DisableTwoFactorRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TwoFactorController extends Controller
{
    use RespondsWithToken;

    /**
     * Start 2FA setup. Show `otpauth_uri` as a QR code, then call confirm with the first code.
     */
    public function enable(Request $request, EnableTwoFactor $enableTwoFactor): JsonResponse
    {
        return $this->metaResponse($enableTwoFactor->handle($request->user()));
    }

    /**
     * Finish 2FA setup. The recovery codes are returned only this once.
     */
    public function confirm(ConfirmTwoFactorRequest $request, ConfirmTwoFactor $confirmTwoFactor): JsonResponse
    {
        $recoveryCodes = $confirmTwoFactor->handle($request->user(), $request->string('code')->value());

        return $this->metaResponse(['two_factor_enabled' => true, 'recovery_codes' => $recoveryCodes]);
    }

    /**
     * Turn 2FA off (needs the current password; not allowed for school admins).
     */
    public function destroy(DisableTwoFactorRequest $request, DisableTwoFactor $disableTwoFactor): Response
    {
        $disableTwoFactor->handle($request->user());

        return response()->noContent();
    }
}
