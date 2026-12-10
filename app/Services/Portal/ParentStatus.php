<?php

namespace App\Services\Portal;

use App\Enums\UserStatus;
use App\Models\InstitutionGuardian;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * A guardian's link status on one school's parents list, worked out (never stored), so the
 * steps cannot be skipped:
 *
 *   invite_sent   → invited, has not accepted (no password yet)
 *   pending_email → has a password, has not confirmed the email
 *   linked        → email confirmed, working
 *   disabled      → turned off by this school
 *
 * Accepting an invitation confirms the email too (the link came to that inbox), so an invited
 * guardian goes straight to linked.
 */
class ParentStatus
{
    public const ALL = ['linked', 'pending_email', 'invite_sent', 'disabled'];

    public static function of(User $guardian, InstitutionGuardian $row): string
    {
        return match (true) {
            $row->status === InstitutionGuardian::DISABLED, $guardian->status === UserStatus::Suspended => 'disabled',
            $guardian->status === UserStatus::Invited => 'invite_sent',
            $guardian->email_verified_at === null => 'pending_email',
            default => 'linked',
        };
    }

    /**
     * Narrows a query on institution_guardians (joined to users as `users`) to one status.
     *
     * @param  Builder<InstitutionGuardian>  $query
     */
    public static function scope(Builder $query, string $status): void
    {
        match ($status) {
            'disabled' => $query->where(fn (Builder $q) => $q->where('institution_guardians.status', InstitutionGuardian::DISABLED)->orWhere('users.status', UserStatus::Suspended->value)),
            'invite_sent' => $query->where('institution_guardians.status', InstitutionGuardian::ACTIVE)->where('users.status', UserStatus::Invited->value),
            'pending_email' => $query->where('institution_guardians.status', InstitutionGuardian::ACTIVE)->where('users.status', UserStatus::Active->value)->whereNull('users.email_verified_at'),
            // «طلبات ربط» on the dashboard: invited or waiting for the email confirmation.
            'awaiting' => $query->where('institution_guardians.status', InstitutionGuardian::ACTIVE)
                ->where(fn (Builder $q) => $q->where('users.status', UserStatus::Invited->value)->orWhere(fn (Builder $p) => $p->where('users.status', UserStatus::Active->value)->whereNull('users.email_verified_at'))),
            'linked' => $query->where('institution_guardians.status', InstitutionGuardian::ACTIVE)->where('users.status', UserStatus::Active->value)->whereNotNull('users.email_verified_at'),
            default => null,
        };
    }
}
