<?php

namespace App\Models;

use App\Enums\GuardianLinkStatus;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Enums\UserType;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Every account that can log in: platform staff, school staff, learners and guardians.
 */
#[Fillable(['type', 'name', 'email', 'password', 'platform_role', 'status', 'locale', 'last_active_at', 'gender'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => UserType::class,
            'platform_role' => PlatformRole::class,
            'status' => UserStatus::class,
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'last_active_at' => 'datetime',
        ];
    }

    /**
     * School memberships (admin / teacher).
     *
     * @return HasMany<InstitutionMember, $this>
     */
    public function institutionMemberships(): HasMany
    {
        return $this->hasMany(InstitutionMember::class);
    }

    /**
     * The learner profile when this account belongs to a learner.
     *
     * @return HasOne<Learner, $this>
     */
    public function learner(): HasOne
    {
        return $this->hasOne(Learner::class);
    }

    /**
     * Students linked to this guardian by a school (accepted links only).
     *
     * @return BelongsToMany<Learner, $this>
     */
    public function linkedLearners(): BelongsToMany
    {
        return $this->belongsToMany(Learner::class, 'learner_guardians', 'guardian_id', 'learner_id')
            ->wherePivot('status', GuardianLinkStatus::Linked->value);
    }

    /**
     * The schools whose parents list this guardian is on (with the per-school status).
     *
     * @return HasMany<InstitutionGuardian, $this>
     */
    public function guardianSchools(): HasMany
    {
        return $this->hasMany(InstitutionGuardian::class, 'guardian_id');
    }

    /**
     * Every guardian link (invited or linked).
     *
     * @return HasMany<LearnerGuardian, $this>
     */
    public function guardianLinks(): HasMany
    {
        return $this->hasMany(LearnerGuardian::class, 'guardian_id');
    }

    /**
     * Children this guardian account looks after.
     *
     * @return HasMany<Learner, $this>
     */
    public function guardedLearners(): HasMany
    {
        return $this->hasMany(Learner::class, 'guardian_id');
    }

    public function isPlatformUser(): bool
    {
        return $this->type === UserType::Platform;
    }

    /**
     * Whether the user is on the platform team with one of the given roles.
     */
    public function hasPlatformRole(PlatformRole ...$roles): bool
    {
        return $this->isPlatformUser() && in_array($this->platform_role, $roles, true);
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }
}
