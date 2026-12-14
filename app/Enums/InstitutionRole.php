<?php

namespace App\Enums;

use App\Enums\Concerns\HasLabel;

/**
 * Role of a member inside one institution: the school admin (principal, made by the Kalemon
 * team), teachers, and administrative staff (school portal · staff page).
 */
enum InstitutionRole: string
{
    use HasLabel;

    case SchoolAdmin = 'school_admin';
    case Teacher = 'teacher';
    case Coordinator = 'coordinator';
    case StageSupervisor = 'stage_supervisor';
    case AcademicSupervisor = 'academic_supervisor';
    case Administrator = 'administrator';
    case None = 'none';

    /**
     * Staff roles a school may give (everything but the principal and teachers).
     *
     * @return list<self>
     */
    public static function assignableStaff(): array
    {
        return [self::Coordinator, self::StageSupervisor, self::AcademicSupervisor, self::Administrator];
    }

    /**
     * Roles shown on the staff page (the principal included).
     *
     * @return list<self>
     */
    public static function staff(): array
    {
        return [self::SchoolAdmin, ...self::assignableStaff()];
    }

    public function isStaff(): bool
    {
        return in_array($this, self::staff(), true);
    }

    /**
     * Higher can manage lower or equal, never higher (no privilege escalation).
     */
    public function rank(): int
    {
        return match ($this) {
            self::SchoolAdmin => 100,
            self::Coordinator => 40,
            self::StageSupervisor => 30,
            self::AcademicSupervisor => 20,
            self::Administrator => 10,
            self::Teacher, self::None => 0,
        };
    }

    /**
     * The staff page calls the school admin `principal`.
     */
    public function staffValue(): string
    {
        return $this === self::SchoolAdmin ? 'principal' : $this->value;
    }

    public static function fromStaffValue(string $value): ?self
    {
        return $value === 'principal' ? self::SchoolAdmin : self::tryFrom($value);
    }
}
