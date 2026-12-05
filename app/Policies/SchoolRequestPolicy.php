<?php

namespace App\Policies;

use App\Enums\PlatformRole;
use App\Enums\SchoolRequestType;
use App\Models\SchoolRequest;
use App\Models\User;

/**
 * School requests: the owner handles everything; technical support handles support requests and
 * content reports; central editors see and handle content reports. Seat changes are the owner's.
 */
class SchoolRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::TechnicalSupport, PlatformRole::CentralContentEditor);
    }

    public function view(User $user, SchoolRequest $request): bool
    {
        return in_array($request->type, self::visibleTypes($user), true);
    }

    public function handle(User $user, SchoolRequest $request): bool
    {
        return $request->type === SchoolRequestType::Seats
            ? $user->hasPlatformRole(PlatformRole::Owner)
            : $this->view($user, $request);
    }

    /**
     * @return list<SchoolRequestType>
     */
    public static function visibleTypes(User $user): array
    {
        return match (true) {
            $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::TechnicalSupport) => SchoolRequestType::cases(),
            $user->hasPlatformRole(PlatformRole::CentralContentEditor) => [SchoolRequestType::ContentReport],
            default => [],
        };
    }
}
