<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Auth\Concerns\RespondsWithToken;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;

class PasswordResetController extends Controller
{
    use RespondsWithToken;

    /**
     * Email a reset link. Always answers the same way so emails cannot be probed.
     */
    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        $email = $request->string('email')->lower()->value();

        if (User::query()->where('email', $email)->where('status', UserStatus::Active)->exists()) {
            Password::sendResetLink(['email' => $email]);
        }

        return $this->metaResponse(['message' => __('passwords.sent')], 202);
    }

    /**
     * Set a new password with the emailed token. All existing tokens are revoked.
     */
    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password): void {
                $user->forceFill(['password' => $password])->save();
                $user->tokens()->delete();
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw BusinessRuleException::make('INVALID_RESET_TOKEN', 422);
        }

        return $this->metaResponse(['message' => __('passwords.reset')]);
    }
}
