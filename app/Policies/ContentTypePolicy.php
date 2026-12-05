<?php

namespace App\Policies;

use App\Enums\ActiveStatus;
use App\Enums\PlatformRole;
use App\Models\ContentType;
use App\Models\User;

/**
 * Content types (أنواع المحتوى): the whole platform team reads them; only the owner adds or
 * changes them (business.md §2.1, rule 17). Editors propose new ones instead.
 */
class ContentTypePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformUser();
    }

    public function view(User $user, ContentType $contentType): bool
    {
        return $user->isPlatformUser();
    }

    public function create(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }

    public function update(User $user, ContentType $contentType): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner);
    }

    public function archive(User $user, ContentType $contentType): bool
    {
        return $this->update($user, $contentType) && ! $contentType->is_core && $contentType->status === ActiveStatus::Active;
    }

    public function restore(User $user, ContentType $contentType): bool
    {
        return $this->update($user, $contentType) && $contentType->status === ActiveStatus::Archived;
    }

    public function delete(User $user, ContentType $contentType): bool
    {
        return $this->update($user, $contentType) && ! $contentType->is_core;
    }
}
