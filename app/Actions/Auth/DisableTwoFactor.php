<?php

namespace App\Actions\Auth;

use App\Enums\AuditCategory;
use App\Enums\InstitutionRole;
use App\Exceptions\BusinessRuleException;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Turns 2FA off. Not allowed for school admins, for whom it is mandatory (rule 13).
 */
class DisableTwoFactor
{
    public function handle(User $user): void
    {
        $isSchoolAdmin = $user->institutionMemberships()->where('role', InstitutionRole::SchoolAdmin)->exists();

        if ($isSchoolAdmin) {
            throw BusinessRuleException::make('TWO_FACTOR_MANDATORY');
        }

        DB::transaction(function () use ($user): void {
            $user->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();

            Audit::record('user.two_factor_disabled', AuditCategory::Access, $user, $user->email);
        });
    }
}
