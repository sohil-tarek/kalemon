<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Enums\LearnerStatus;
use App\Enums\StudentSource;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\User;
use App\Notifications\StudentCredentialsNotification;
use App\Services\Portal\GuardianLinker;
use App\Support\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Students of a school (school portal · /school/students). A student is a learner of the school
 * with their own login (email + password set by the school). Every change is in the school's
 * audit log.
 */
class ManageStudents
{
    public function __construct(private GuardianLinker $guardians) {}

    /**
     * @param  array{full_name: string, email: string, password: string, age: int, group_ids?: list<int>, parent_contact?: string|null, send_credentials_to_parent?: bool}  $data
     */
    public function create(Institution $school, array $data, StudentSource $source = StudentSource::Manual): Learner
    {
        $this->ensureSeats($school, 1);

        $learner = DB::transaction(function () use ($school, $data, $source): Learner {
            $user = User::query()->create([
                'type' => UserType::Learner,
                'name' => $data['full_name'],
                'email' => strtolower($data['email']),
                'password' => $data['password'],
                'status' => UserStatus::Active,
                'locale' => 'ar',
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

            $learner = Learner::query()->create([
                'user_id' => $user->id,
                'institution_id' => $school->id,
                'name' => $data['full_name'],
                ...$this->ageAttributes((int) $data['age']),
                'country_code' => $school->country_code,
                'status' => LearnerStatus::Active,
                'source' => $source,
            ]);

            $learner->groups()->sync($data['group_ids'] ?? []);

            Audit::record('school.student_created', AuditCategory::Institutions, $learner, $learner->name, [
                'email' => $user->email,
                'source' => $source->value,
                'group_ids' => $data['group_ids'] ?? [],
            ], $school->id);

            if (filled($data['parent_contact'] ?? null)) {
                $this->guardians->link($learner, $data['parent_contact'], $school);
            }

            return $learner;
        });

        if (($data['send_credentials_to_parent'] ?? false) && GuardianLinker::isEmail((string) ($data['parent_contact'] ?? ''))) {
            Notification::route('mail', GuardianLinker::normalise($data['parent_contact']))
                ->notify(new StudentCredentialsNotification($learner->name, $learner->user->email, $data['password'], $school->name));
        }

        return $learner;
    }

    /**
     * Partial change. `group_ids` replaces the student's groups; `parent_contact` adds a link.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Learner $learner, array $data, Institution $school): Learner
    {
        return DB::transaction(function () use ($learner, $data, $school): Learner {
            $user = $learner->user;
            $changed = [];

            if (array_key_exists('full_name', $data)) {
                $learner->name = $data['full_name'];
                $user?->forceFill(['name' => $data['full_name']]);
            }

            if (array_key_exists('age', $data)) {
                $learner->fill($this->ageAttributes((int) $data['age']));
            }

            if (array_key_exists('email', $data)) {
                $user?->forceFill(['email' => strtolower($data['email'])]);
            }

            if (filled($data['password'] ?? null)) {
                $user?->forceFill(['password' => $data['password']]);
                $changed[] = 'password';
            }

            $changed = [...array_keys($learner->getDirty()), ...array_keys(array_diff_key($user?->getDirty() ?? [], ['password' => true])), ...$changed];
            $learner->save();
            $user?->save();

            if (array_key_exists('group_ids', $data)) {
                $sync = $learner->groups()->sync($data['group_ids']);
                if (array_filter($sync) !== []) {
                    $changed[] = 'groups';
                }
            }

            if (filled($data['parent_contact'] ?? null)) {
                $this->guardians->link($learner, $data['parent_contact'], $school);
            }

            if ($changed !== []) {
                Audit::record('school.student_updated', AuditCategory::Institutions, $learner, $learner->name, [
                    'changed' => array_values(array_unique($changed)),
                ], $school->id);
            }

            return $learner->refresh();
        });
    }

    /**
     * The student stays in their groups, lists and counters but cannot log in.
     */
    public function disable(Learner $learner, Institution $school): Learner
    {
        if ($learner->status === LearnerStatus::Suspended) {
            return $learner;
        }

        return DB::transaction(function () use ($learner, $school): Learner {
            $learner->update(['status' => LearnerStatus::Suspended]);
            $learner->user?->forceFill(['status' => UserStatus::Suspended])->save();
            $learner->user?->tokens()->delete();
            Audit::record('school.student_disabled', AuditCategory::Institutions, $learner, $learner->name, [], $school->id);

            return $learner;
        });
    }

    public function enable(Learner $learner, Institution $school): Learner
    {
        if ($learner->status !== LearnerStatus::Suspended) {
            return $learner;
        }

        $this->ensureSeats($school, 1);

        return DB::transaction(function () use ($learner, $school): Learner {
            $learner->update(['status' => LearnerStatus::Active]);
            $learner->user?->forceFill(['status' => UserStatus::Active])->save();
            Audit::record('school.student_enabled', AuditCategory::Institutions, $learner, $learner->name, [], $school->id);

            return $learner;
        });
    }

    /**
     * Only for accounts added by mistake: a student who ever logged in cannot be deleted
     * (STUDENT_HAS_LOGGED_IN, disable instead).
     */
    public function delete(Learner $learner, Institution $school): void
    {
        if ($this->hasLoggedIn($learner)) {
            throw BusinessRuleException::make('STUDENT_HAS_LOGGED_IN', 409, ['suggested_action' => 'disable']);
        }

        DB::transaction(function () use ($learner, $school): void {
            Audit::record('school.student_deleted', AuditCategory::Institutions, null, $learner->name, [
                'email' => $learner->user?->email,
            ], $school->id);

            $user = $learner->user;
            $learner->groups()->detach();
            $learner->guardianLinks()->delete();
            $learner->enrollments()->delete();
            $learner->delete();

            if ($user !== null) {
                $user->tokens()->delete();
                $user->delete();
            }
        });
    }

    public function hasLoggedIn(Learner $learner): bool
    {
        return $learner->user?->last_active_at !== null;
    }

    /**
     * Puts each student in the group, leaving any other group of the same course
     * (one group per course).
     *
     * @param  Collection<int, Learner>  $learners
     */
    public function moveToGroup(Collection $learners, LearnerGroup $group, Institution $school): void
    {
        DB::transaction(function () use ($learners, $group, $school): void {
            foreach ($learners as $learner) {
                $sameCourse = $learner->groups()->where('course_id', $group->course_id)->where('learner_groups.id', '!=', $group->id)->pluck('learner_groups.id');
                $learner->groups()->detach($sameCourse);
                $learner->groups()->syncWithoutDetaching([$group->id]);
            }

            Audit::record('school.students_moved', AuditCategory::Institutions, $group, $group->name, [
                'student_ids' => $learners->pluck('id')->all(),
            ], $school->id);
        });
    }

    /**
     * Kalemon-8975 style: easy to read out, letters + digits.
     */
    public static function generatePassword(): string
    {
        return 'Kalemon-'.random_int(1000, 9999);
    }

    public function ensureSeats(Institution $school, int $adding): void
    {
        if ($school->usedStudentSeats() + $adding > $school->student_seats) {
            throw BusinessRuleException::make('SEATS_EXCEEDED', 409, [
                'seats' => $school->student_seats,
                'used' => $school->usedStudentSeats(),
            ]);
        }
    }

    /**
     * @return array{birth_year: int, is_adult: bool}
     */
    private function ageAttributes(int $age): array
    {
        return ['birth_year' => (int) now()->format('Y') - $age, 'is_adult' => $age >= 18];
    }
}
