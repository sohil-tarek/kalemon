<?php

namespace App\Actions\Institutions;

use App\Enums\AuditCategory;
use App\Enums\InstitutionStatus;
use App\Models\Institution;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Lifts a suspension. A school whose trial has not ended goes back to "trial".
 */
class ActivateInstitution
{
    public function handle(Institution $institution): Institution
    {
        return DB::transaction(function () use ($institution): Institution {
            $stillInTrial = $institution->trial_ends_at !== null && $institution->trial_ends_at->isFuture();

            $institution->update(['status' => $stillInTrial ? InstitutionStatus::Trial : InstitutionStatus::Active]);

            Audit::record('institution.activated', AuditCategory::Institutions, $institution, $institution->name);

            return $institution;
        });
    }
}
