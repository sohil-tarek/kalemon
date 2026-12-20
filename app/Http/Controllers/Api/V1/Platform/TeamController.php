<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Actions\Team\ActivateTeamMember;
use App\Actions\Team\InviteTeamMember;
use App\Actions\Team\ResendTeamInvitation;
use App\Actions\Team\SuspendTeamMember;
use App\Actions\Team\UpdateTeamMember;
use App\Enums\PlatformRole;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Team\InviteTeamMemberRequest;
use App\Http\Requests\Platform\Team\UpdateTeamMemberRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\JsonApiPagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\AnonymousResourceCollection;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Platform team (فريق المنصة): owner-only management of platform staff.
 */
class TeamController extends Controller
{
    /**
     * List team members.
     *
     * Filters: filter[platform_role], filter[status] (comma = OR), filter[search] (name or email).
     * Sorts: name, email, created_at, last_active_at (prefix "-" for descending). Default: name.
     */
    #[Authorize('viewAny', User::class)]
    public function index(Request $request): AnonymousResourceCollection
    {
        $members = QueryBuilder::for(User::query()->where('type', UserType::Platform))
            ->allowedFilters(
                AllowedFilter::exact('platform_role'),
                AllowedFilter::exact('status'),
                AllowedFilter::callback('search', function (Builder $query, mixed $value): void {
                    $term = '%'.(is_array($value) ? implode(',', $value) : $value).'%';
                    $query->where(fn (Builder $inner) => $inner->whereLike('name', $term)->orWhereLike('email', $term));
                }),
            )
            ->allowedSorts('name', 'email', 'created_at', 'last_active_at')
            ->defaultSort('name');

        return UserResource::collection(JsonApiPagination::paginate($members, $request, JsonApiPagination::PLATFORM_LIST_SIZE));
    }

    #[Authorize('view', 'member')]
    public function show(User $member): UserResource
    {
        return new UserResource($member);
    }

    /**
     * Invite a new member. They receive an email link valid for 7 days.
     */
    #[Authorize('create', User::class)]
    public function store(InviteTeamMemberRequest $request, InviteTeamMember $inviteTeamMember): JsonResponse
    {
        $member = $inviteTeamMember->handle(
            $request->string('name')->value(),
            $request->string('email')->value(),
            $request->enum('platform_role', PlatformRole::class),
        );

        return (new UserResource($member))->response()->setStatusCode(201);
    }

    /**
     * Rename a member or change their role.
     */
    #[Authorize('update', 'member')]
    public function update(UpdateTeamMemberRequest $request, User $member, UpdateTeamMember $updateTeamMember): UserResource
    {
        return new UserResource($updateTeamMember->handle($member, $request->changes()));
    }

    /**
     * Suspend a member. Their sessions end immediately.
     */
    #[Authorize('suspend', 'member')]
    public function suspend(User $member, SuspendTeamMember $suspendTeamMember): UserResource
    {
        return new UserResource($suspendTeamMember->handle($member));
    }

    #[Authorize('activate', 'member')]
    public function activate(User $member, ActivateTeamMember $activateTeamMember): UserResource
    {
        return new UserResource($activateTeamMember->handle($member));
    }

    /**
     * Email a fresh invitation link to a member who has not accepted yet.
     */
    #[Authorize('resendInvitation', 'member')]
    public function resendInvitation(User $member, ResendTeamInvitation $resendTeamInvitation): UserResource
    {
        $invitation = $resendTeamInvitation->handle($member);

        return (new UserResource($member))->additional(['meta' => [
            'invitation_expires_at' => $invitation->expires_at->toIso8601ZuluString(),
        ]]);
    }
}
