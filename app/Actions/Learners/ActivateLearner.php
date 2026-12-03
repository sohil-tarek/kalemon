<?php

namespace App\Actions\Learners;

use App\Enums\AuditCategory;
use App\Enums\LearnerStatus;
use App\Enums\UserStatus;
use App\Models\Learner;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Lifts a suspension. If the adult (or the child's guardian) never accepted the invitation,
 * the learner goes back to "pending invite".
 */
class ActivateLearner
{
    public function handle(Learner $learner): Learner
    {
        return DB::transaction(function () use ($learner): Learner {
            $account = $learner->user ?? $learner->guardian;
            $accepted = $account !== null && $account->status === UserStatus::Active;

            $learner->update(['status' => $accepted ? LearnerStatus::Active : LearnerStatus::PendingInvite]);

            Audit::record('learner.activated', AuditCategory::Access, $learner, $learner->name);

            return $learner;
        });
    }
}
