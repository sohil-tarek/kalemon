<?php

namespace App\Services\Reports;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Marks today as a learning day for a student (the reports' «أيام التعلم» rollup). Called on
 * login and on requests (at most every few minutes, with last_active_at).
 */
class ActivityRecorder
{
    public function record(User $user): void
    {
        if ($user->type !== UserType::Learner) {
            return;
        }

        $learner = $user->learner()->first(['id', 'institution_id']);

        if ($learner === null) {
            return;
        }

        DB::table('learner_activity_days')->insertOrIgnore([
            'learner_id' => $learner->id,
            'institution_id' => $learner->institution_id,
            'day' => now()->toDateString(),
        ]);
    }
}
