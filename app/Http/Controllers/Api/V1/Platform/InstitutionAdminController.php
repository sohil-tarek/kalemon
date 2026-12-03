<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Institutions\InviteSchoolAdmin;
use App\Actions\Institutions\ResendSchoolAdminInvitation;
use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Institutions\InviteSchoolAdminRequest;
use App\Http\Resources\InstitutionMemberResource;
use App\Models\Institution;
use App\Models\InstitutionMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Routing\Attributes\Controllers\Authorize;

/**
 * School admins (مدير المدرسة) of one institution.
 */
class InstitutionAdminController extends Controller
{
    /**
     * The institution's admins; add ?include=user for names and emails.
     */
    #[Authorize('view', 'institution')]
    public function index(Institution $institution): AnonymousResourceCollection
    {
        return InstitutionMemberResource::collection($institution->admins()->with('user')->get());
    }

    /**
     * Invite another school admin. They must turn on 2FA at first login.
     */
    #[Authorize('manageAdmins', 'institution')]
    public function store(InviteSchoolAdminRequest $request, Institution $institution, InviteSchoolAdmin $inviteSchoolAdmin): JsonResponse
    {
        $admin = $inviteSchoolAdmin->handle($institution, $request->string('name')->value(), $request->string('email')->value());

        return (new InstitutionMemberResource($admin->load('user')))->response()->setStatusCode(201);
    }

    /**
     * Resend the invitation to an admin who has not accepted yet.
     */
    #[Authorize('manageAdmins', 'institution')]
    public function resendInvitation(Institution $institution, InstitutionMember $admin, ResendSchoolAdminInvitation $resendInvitation): InstitutionMemberResource
    {
        if ($admin->status !== UserStatus::Invited) {
            throw BusinessRuleException::make('INVITATION_USED');
        }

        $invitation = $resendInvitation->handle($admin);

        return (new InstitutionMemberResource($admin->load('user')))->additional(['meta' => [
            'invitation_expires_at' => $invitation->expires_at->toIso8601ZuluString(),
        ]]);
    }
}
