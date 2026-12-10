<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Who is using the school portal (داشبورد المدارس): school admin, staff (coordinators,
 * supervisors, administrators — same school dashboard, limited permissions), teacher, guardian
 * or student.
 */
enum PortalRole: string
{
    use HasLabel;

    case SchoolAdmin = 'school_admin';
    case Teacher = 'teacher';
    case Staff = 'staff';
    case Guardian = 'guardian';
    case Student = 'student';

    /**
     * The token ability that carries this role, e.g. `portal:teacher`.
     */
    public function ability(): string
    {
        return 'portal:'.$this->value;
    }

    public function userType(): UserType
    {
        return match ($this) {
            self::SchoolAdmin, self::Teacher, self::Staff => UserType::School,
            self::Guardian => UserType::Guardian,
            self::Student => UserType::Learner,
        };
    }

    /**
     * The role an invitation leads to (null for Kalemon team invitations).
     */
    public static function forInvitee(InviteeType $type): ?self
    {
        return match ($type) {
            InviteeType::SchoolAdmin => self::SchoolAdmin,
            InviteeType::Teacher => self::Teacher,
            InviteeType::Guardian => self::Guardian,
            InviteeType::Learner => self::Student,
            InviteeType::PlatformUser => null,
        };
    }
}
