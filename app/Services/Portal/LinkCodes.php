<?php

namespace App\Services\Portal;

use App\Actions\School\ManageParents;
use App\Enums\AuditCategory;
use App\Enums\GuardianSource;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\InstitutionGuardian;
use App\Models\Learner;
use App\Models\LearnerGuardian;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * One-time link codes: the school makes a code for ONE student and hands it to the family; a
 * logged-in guardian enters it to link that child. A code works once, for 14 days, and a new
 * code replaces the old one — nobody can link a student they were not given the code of.
 * Only a hash is stored.
 */
class LinkCodes
{
    public const DAYS = 14;

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I

    public function __construct(private ManageParents $parents) {}

    /**
     * @return array{code: string, expires_at: string}
     */
    public function generate(Learner $learner, Institution $school): array
    {
        $raw = '';
        for ($i = 0; $i < 8; $i++) {
            $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $code = substr($raw, 0, 4).'-'.substr($raw, 4);

        $learner->forceFill([
            'link_code_hash' => self::hash($code),
            'link_code_expires_at' => now()->addDays(self::DAYS),
        ])->save();

        Audit::record('school.student_link_code_created', AuditCategory::Access, $learner, $learner->name, [
            'expires_at' => $learner->link_code_expires_at->toIso8601String(),
        ], $school->id);

        return ['code' => $code, 'expires_at' => $learner->link_code_expires_at->toIso8601String()];
    }

    /**
     * Links the code's student to the guardian and uses the code up.
     */
    public function redeem(User $guardian, string $code): Learner
    {
        if ($guardian->email_verified_at === null && $guardian->guardianSchools()->exists()) {
            throw BusinessRuleException::make('EMAIL_NOT_VERIFIED', 403);
        }

        $learner = Learner::query()
            ->where('link_code_hash', self::hash($code))
            ->where('link_code_expires_at', '>', now())
            ->with('institution')
            ->first() ?? throw BusinessRuleException::make('LINK_CODE_INVALID', 422);

        $school = $learner->institution ?? throw BusinessRuleException::make('LINK_CODE_INVALID', 422);
        $row = InstitutionGuardian::query()->where('institution_id', $school->id)->where('guardian_id', $guardian->id)->first();

        if ($row?->status === InstitutionGuardian::DISABLED) {
            throw BusinessRuleException::make('ACCOUNT_SUSPENDED', 403);
        }

        return DB::transaction(function () use ($learner, $school, $guardian, $row): Learner {
            $row ??= InstitutionGuardian::query()->create([
                'institution_id' => $school->id,
                'guardian_id' => $guardian->id,
                'source' => GuardianSource::LinkCode,
                'status' => InstitutionGuardian::ACTIVE,
            ]);

            if (! LearnerGuardian::query()->where('learner_id', $learner->id)->where('guardian_id', $guardian->id)->exists()) {
                $this->parents->linkLearner($row, $learner, $school, 'link_code');
            }

            $learner->forceFill(['link_code_hash' => null, 'link_code_expires_at' => null])->save();

            return $learner;
        });
    }

    public static function hash(string $code): string
    {
        return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code)));
    }
}
