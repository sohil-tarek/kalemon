<?php

namespace App\Policies;

use App\Enums\PlatformRole;
use App\Enums\ProposalStatus;
use App\Models\ContentTypeProposal;
use App\Models\User;

/**
 * Content-type proposals: central editors propose, the owner approves or rejects (rule 17).
 * Editors only see their own proposals.
 */
class ContentTypeProposalPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::CentralContentEditor);
    }

    public function view(User $user, ContentTypeProposal $proposal): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner) || $proposal->proposed_by === $user->id;
    }

    public function create(User $user): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner, PlatformRole::CentralContentEditor);
    }

    public function review(User $user, ContentTypeProposal $proposal): bool
    {
        return $user->hasPlatformRole(PlatformRole::Owner) && $proposal->status === ProposalStatus::Pending;
    }
}
