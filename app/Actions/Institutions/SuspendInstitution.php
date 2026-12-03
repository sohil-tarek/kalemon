<?php

namespace App\Actions\Institutions;

use App\Enums\AuditCategory;
use App\Enums\InstitutionStatus;
use App\Models\Institution;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Suspends a school (معلّقة). Nothing is deleted; the school portal will refuse access.
 */
class SuspendInstitution
{
    public function handle(Institution $institution, ?string $reason = null): Institution
    {
        return DB::transaction(function () use ($institution, $reason): Institution {
            $previous = $institution->status;
            $institution->update(['status' => InstitutionStatus::Suspended]);

            Audit::record('institution.suspended', AuditCategory::Institutions, $institution, $institution->name, [
                'previous_status' => $previous->value,
                'reason' => $reason,
            ]);

            return $institution;
        });
    }
}
