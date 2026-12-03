<?php

namespace App\Actions\Learners;

use App\Enums\AuditCategory;
use App\Enums\LearnerStatus;
use App\Models\Learner;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Suspends an independent learner. An adult's own login is closed and logged out too.
 * A guardian's account is not touched (they may look after other children).
 */
class SuspendLearner
{
    public function handle(Learner $learner): Learner
    {
        return DB::transaction(function () use ($learner): Learner {
            $previous = $learner->status;
            $learner->update(['status' => LearnerStatus::Suspended]);
            $learner->user?->tokens()->delete();

            Audit::record('learner.suspended', AuditCategory::Access, $learner, $learner->name, ['previous_status' => $previous->value]);

            return $learner;
        });
    }
}
