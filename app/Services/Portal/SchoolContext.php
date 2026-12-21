<?php

namespace App\Services\Portal;

use App\Enums\InstitutionRole;
use App\Enums\InstitutionStatus;
use App\Enums\PortalRole;
use App\Enums\UserStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\InstitutionMember;
use Illuminate\Http\Request;

/**
 * The school a school-portal request works on, and the membership of the user in it.
 * Set by the `portal.school` middleware.
 */
class SchoolContext
{
    public function __construct(public readonly InstitutionMember $member) {}

    public function school(): Institution
    {
        return $this->member->institution;
    }

    public function schoolId(): int
    {
        return $this->member->institution_id;
    }

    /**
     * The school for this request. Optional `school_id` selects one of the caller's schools.
     */
    public function schoolFor(Request $request): Institution
    {
        if (! $request->filled('school_id')) {
            return $this->school();
        }

        $schoolId = (int) $request->validate([
            'school_id' => ['required', 'integer', 'exists:institutions,id'],
        ])['school_id'];

        if ($schoolId === $this->schoolId()) {
            return $this->school();
        }

        $member = $request->user()->institutionMemberships()
            ->where('institution_id', $schoolId)
            ->whereIn('role', match ($request->attributes->get('portal_role')) {
                PortalRole::Staff => InstitutionRole::assignableStaff(),
                default => [InstitutionRole::SchoolAdmin],
            })
            ->where('status', UserStatus::Active)
            ->whereHas('institution', fn ($query) => $query->where('status', '!=', InstitutionStatus::Suspended))
            ->with('institution')
            ->first();

        if ($member === null) {
            throw BusinessRuleException::make('FORBIDDEN', 403);
        }

        return $member->institution;
    }
}
