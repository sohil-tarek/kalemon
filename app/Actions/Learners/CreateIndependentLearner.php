<?php

namespace App\Actions\Learners;

use App\Enums\AuditCategory;
use App\Enums\InviteeType;
use App\Enums\LearnerStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Course;
use App\Models\Learner;
use App\Models\User;
use App\Services\InvitationService;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Creates an independent learner (no school) and enrolls them in the chosen courses.
 *
 * - Adult: gets their own login; an invitation goes to their email.
 * - Child: linked to a guardian account by email. A new guardian is invited; an existing,
 *   active guardian simply sees the new child, so the learner is active straight away.
 */
class CreateIndependentLearner
{
    public function __construct(
        private InvitationService $invitations,
        private EnrollLearner $enrollLearner,
    ) {}

    /**
     * @param  array{name: string, is_adult: bool, birth_year?: int|null, country_code?: string|null,
     *     email?: string|null, guardian_email?: string|null, guardian_name?: string|null, course_ids: list<int>}  $data
     */
    public function handle(array $data): Learner
    {
        return DB::transaction(function () use ($data): Learner {
            [$learner, $inviteTo] = $data['is_adult'] ? $this->createAdult($data) : $this->createChild($data);

            Audit::record('learner.created', AuditCategory::Access, $learner, $learner->name, [
                'is_adult' => $learner->is_adult,
                'course_ids' => $data['course_ids'],
            ]);

            foreach (Course::query()->whereKey($data['course_ids'])->get() as $course) {
                $this->enrollLearner->handle($learner, $course);
            }

            if ($inviteTo !== null) {
                $this->invitations->invite(
                    $inviteTo,
                    $learner->is_adult ? InviteeType::Learner : InviteeType::Guardian,
                    $learner,
                );
            }

            return $learner;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Learner, 1: string}
     */
    private function createAdult(array $data): array
    {
        $user = User::query()->create([
            'type' => UserType::Learner,
            'name' => $data['name'],
            'email' => $data['email'],
            'status' => UserStatus::Invited,
        ]);

        $learner = Learner::query()->create([
            'user_id' => $user->id,
            'name' => $data['name'],
            'birth_year' => $data['birth_year'] ?? null,
            'is_adult' => true,
            'country_code' => $data['country_code'] ?? null,
            'status' => LearnerStatus::PendingInvite,
        ]);

        return [$learner, $user->email];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: Learner, 1: string|null}
     */
    private function createChild(array $data): array
    {
        $guardian = User::query()->firstOrCreate(
            ['email' => $data['guardian_email']],
            ['type' => UserType::Guardian, 'name' => $data['guardian_name'] ?? null, 'status' => UserStatus::Invited],
        );

        $guardianIsActive = $guardian->status === UserStatus::Active;

        $learner = Learner::query()->create([
            'guardian_id' => $guardian->id,
            'name' => $data['name'],
            'birth_year' => $data['birth_year'],
            'is_adult' => false,
            'country_code' => $data['country_code'] ?? null,
            'status' => $guardianIsActive ? LearnerStatus::Active : LearnerStatus::PendingInvite,
        ]);

        return [$learner, $guardianIsActive ? null : $guardian->email];
    }
}
