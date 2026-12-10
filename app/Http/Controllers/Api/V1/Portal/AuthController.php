<?php

namespace App\Http\Controllers\Api\V1\Portal;

use App\Actions\Auth\AcceptInvitation;
use App\Actions\Auth\AttemptLogin;
use App\Enums\AuditCategory;
use App\Enums\InviteeType;
use App\Enums\PortalRole;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Auth\Concerns\RespondsWithToken;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\AcceptInvitationRequest;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Portal\ChangePasswordRequest;
use App\Http\Requests\Portal\PortalLoginRequest;
use App\Http\Requests\Portal\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\InstitutionMember;
use App\Models\Invitation;
use App\Models\Learner;
use App\Models\User;
use App\Notifications\VerifyGuardianEmail;
use App\Services\InvitationService;
use App\Services\Portal\PortalAccess;
use App\Support\Audit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

/**
 * Login and account endpoints of the school portal (داشبورد المدارس): school admins, teachers,
 * guardians and students. One login for everyone with email + password: the role comes back in
 * `meta.role`, the token carries it (`portal:<role>`) and later requests need only the token.
 * Platform-team accounts are refused (USE_PLATFORM_LOGIN).
 */
class AuthController extends Controller
{
    use RespondsWithToken;

    public function __construct(private PortalAccess $access) {}

    /**
     * Email + password. The role comes back in `meta.role` and is kept in the token. An app may
     * also send `role`; the account must hold it (ROLE_MISMATCH). No 2FA step.
     */
    public function login(PortalLoginRequest $request, AttemptLogin $attemptLogin): JsonResponse
    {
        $role = $request->role();

        $result = $attemptLogin->handle(
            $request->string('email')->lower()->value(),
            $request->string('password')->value(),
            $request->deviceName(),
            function (User $user) use (&$role): array {
                $role ??= $this->access->defaultRole($user);
                $this->access->authorize($user, $role);

                return [$role->ability()];
            },
            twoFactor: false,
        );

        return $this->portalResponse($result['user'], $role, $result['token']);
    }

    /**
     * The logged-in account and its roles (re-checked on every call).
     */
    public function me(Request $request): JsonResponse
    {
        return $this->portalResponse($request->user(), $request->attributes->get('portal_role'));
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->fill($request->validated())->save();

        return $this->portalResponse($user, $request->attributes->get('portal_role'));
    }

    /**
     * Change the password. Other devices are logged out; this one stays.
     */
    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        $current = $user->currentAccessToken();

        DB::transaction(function () use ($user, $current, $request): void {
            $user->forceFill(['password' => $request->string('password')->value()])->save();
            $user->tokens()->whereKeyNot($current?->getKey())->delete();
            Audit::record('portal.password_changed', AuditCategory::Access, $user, $user->email);
        });

        return $this->metaResponse(['message' => __('passwords.changed')]);
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->noContent();
    }

    /**
     * What the invitation screen shows before the password is set.
     */
    public function showInvitation(string $token, InvitationService $invitations): JsonResponse
    {
        $invitation = $this->portalInvitation($token, $invitations);
        $invitable = $invitation->invitable;

        $name = match (true) {
            $invitable instanceof InstitutionMember => $invitable->user?->name,
            $invitable instanceof Learner => $invitation->invitee_type === InviteeType::Guardian ? $invitable->guardian?->name : $invitable->name,
            $invitable instanceof User => $invitable->name,
            default => null,
        };

        return new JsonResponse(['data' => [
            'type' => 'invitations',
            'id' => (string) $invitation->id,
            'attributes' => [
                'email' => $invitation->email,
                'invitee_type' => $invitation->invitee_type->value,
                'invitee_type_label' => $invitation->invitee_type->label(),
                'name' => $name,
                'learner_name' => $invitable instanceof Learner ? $invitable->name : null,
                'institution' => $invitation->institution === null ? null : ['id' => $invitation->institution->id, 'name' => $invitation->institution->name],
                'expires_at' => $invitation->expires_at?->toIso8601ZuluString(),
            ],
        ]], 200, ['Content-Type' => 'application/vnd.api+json']);
    }

    public function acceptInvitation(AcceptInvitationRequest $request, string $token, InvitationService $invitations, AcceptInvitation $acceptInvitation): JsonResponse
    {
        $role = PortalRole::forInvitee($this->portalInvitation($token, $invitations)->invitee_type);

        $result = $acceptInvitation->handle(
            $token,
            $request->string('password')->value(),
            $request->filled('name') ? $request->string('name')->value() : null,
            $request->deviceName(),
            [$role->ability()],
        );

        return $this->portalResponse($result['user'], $role, $result['token']);
    }

    /**
     * Emails a reset link that opens the portal. Same answer whether the email exists or not.
     */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $email = $request->string('email')->lower()->value();

        $exists = User::query()
            ->where('email', $email)
            ->where('status', UserStatus::Active)
            ->where('type', '!=', UserType::Platform)
            ->exists();

        if ($exists) {
            Password::sendResetLink(['email' => $email]);
        }

        return $this->metaResponse(['message' => __('passwords.sent')], 202);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $user = User::query()->where('email', $request->string('email')->lower()->value())->first();

        if ($user === null || $user->type === UserType::Platform) {
            throw BusinessRuleException::make('INVALID_RESET_TOKEN', 422);
        }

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

    /**
     * The link in the confirmation email (signed, valid 7 days): confirms the guardian's email and
     * opens the portal login (`?email_verified=1`, or `?email_verified=0` for a bad link).
     */
    public function verifyEmail(Request $request, string $user, string $hash): RedirectResponse
    {
        $login = rtrim(config('kalemon.portal_frontend_url'), '/').'/login';
        $account = User::query()->find((int) $user);

        if (! $request->hasValidRelativeSignature() || $account === null || ! hash_equals(sha1(strtolower($account->email)), $hash)) {
            return redirect()->away($login.'?email_verified=0');
        }

        if ($account->email_verified_at === null) {
            $account->forceFill(['email_verified_at' => now()])->save();
            Audit::record('portal.email_verified', AuditCategory::Access, $account, $account->email);
        }

        return redirect()->away($login.'?email_verified=1');
    }

    /**
     * Sends the confirmation email again. Same answer whether the email exists or not.
     */
    public function resendVerification(ForgotPasswordRequest $request): JsonResponse
    {
        $user = User::query()
            ->where('email', $request->string('email')->lower()->value())
            ->where('type', UserType::Guardian)
            ->where('status', UserStatus::Active)
            ->whereNull('email_verified_at')
            ->first();

        if ($user !== null) {
            $school = $user->guardianSchools()->with('institution:id,name')->first()?->institution;
            $user->notify(new VerifyGuardianEmail($school?->name ?? config('app.name')));
        }

        return $this->metaResponse(['message' => __('passwords.verification_sent')], 202);
    }

    private function portalInvitation(string $token, InvitationService $invitations): Invitation
    {
        $invitation = $invitations->findUsable($token);

        if ($invitation->invitee_type === InviteeType::PlatformUser) {
            throw new ModelNotFoundException;
        }

        return $invitation;
    }

    /**
     * The user plus `meta.role` and `meta.roles` (that role's entries: one per school for
     * school roles, with the children for a guardian).
     */
    private function portalResponse(User $user, PortalRole $role, ?string $token = null, int $status = 200): JsonResponse
    {
        $roles = $this->access->roles($user, $role);

        return (new UserResource($user))
            ->additional(['meta' => array_filter([
                'token' => $token,
                'token_type' => $token === null ? null : 'Bearer',
                'role' => $role->value,
                'role_label' => $role->label(),
                'roles' => $roles,
            ], fn (mixed $value): bool => $value !== null)])
            ->response()
            ->setStatusCode($status);
    }
}
