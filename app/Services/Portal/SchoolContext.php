<?php

namespace App\Services\Portal;

use App\Models\Institution;
use App\Models\InstitutionMember;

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
}
