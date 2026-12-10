<?php

namespace App\Services\Portal;

use App\Enums\AuditCategory;
use App\Enums\GuardianLinkStatus;
use App\Enums\GuardianSource;
use App\Enums\InviteeType;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Institution;
use App\Models\InstitutionGuardian;
use App\Models\Learner;
use App\Models\LearnerGuardian;
use App\Models\User;
use App\Services\InvitationService;
use App\Support\Audit;

/**
 * Links a guardian to a student by email or phone (the school's "parent contact").
 *
 * Email of an active guardian account → linked at once. Otherwise an invited guardian account is
 * made (or reused) and an invitation is emailed; the link becomes `linked` when it is accepted.
 * Phone → the link waits as `invited` (no SMS is sent yet).
 */
class GuardianLinker
{
    public function __construct(private InvitationService $invitations) {}

    public static function isEmail(string $contact): bool
    {
        return filter_var($contact, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function normalise(string $contact): string
    {
        $contact = trim($contact);

        return self::isEmail($contact) ? strtolower($contact) : preg_replace('/[\s\-]/', '', $contact);
    }

    public function link(Learner $learner, string $contact, Institution $school): LearnerGuardian
    {
        $contact = self::normalise($contact);
        $existing = $learner->guardianLinks()->where('contact', $contact)->first();

        if ($existing !== null) {
            return $existing;
        }

        if (! self::isEmail($contact)) {
            $link = $learner->guardianLinks()->create(['contact' => $contact, 'contact_type' => 'phone', 'status' => GuardianLinkStatus::Invited]);
            $this->audit($learner, $link, $school);

            return $link;
        }

        $guardian = User::query()->firstOrCreate(['email' => $contact], [
            'type' => UserType::Guardian,
            'status' => UserStatus::Invited,
            'password' => null,
            'locale' => 'ar',
        ]);

        InstitutionGuardian::query()->firstOrCreate(
            ['institution_id' => $school->id, 'guardian_id' => $guardian->id],
            ['source' => GuardianSource::LinkInvite, 'status' => InstitutionGuardian::ACTIVE, 'created_by' => request()->user()?->getKey()],
        );

        if ($guardian->status === UserStatus::Active) {
            $link = $learner->guardianLinks()->create([
                'contact' => $contact,
                'contact_type' => 'email',
                'guardian_id' => $guardian->id,
                'status' => GuardianLinkStatus::Linked,
                'linked_at' => now(),
            ]);
            $this->audit($learner, $link, $school);

            return $link;
        }

        $link = $learner->guardianLinks()->create([
            'contact' => $contact,
            'contact_type' => 'email',
            'guardian_id' => $guardian->id,
            'status' => GuardianLinkStatus::Invited,
        ]);

        $invitation = $this->invitations->invite($contact, InviteeType::Guardian, $link, $school);
        $link->update(['invitation_id' => $invitation->id]);
        $this->audit($learner, $link, $school);

        return $link;
    }

    private function audit(Learner $learner, LearnerGuardian $link, Institution $school): void
    {
        Audit::record('school.guardian_linked', AuditCategory::Institutions, $learner, $learner->name, [
            'contact' => $link->contact,
            'status' => $link->status->value,
        ], $school->id);
    }
}
