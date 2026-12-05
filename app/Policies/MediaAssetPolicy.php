<?php

namespace App\Policies;

use App\Enums\PlatformRole;
use App\Models\MediaAsset;
use App\Models\User;

/**
 * Media library: the platform team reads; the owner and central editors upload and delete.
 */
class MediaAssetPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformUser();
    }

    public function view(User $user, MediaAsset $media): bool
    {
        return $user->isPlatformUser();
    }

    public function create(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::CentralContentEditor);
    }

    public function delete(User $user, MediaAsset $media): bool
    {
        return $this->create($user);
    }
}
