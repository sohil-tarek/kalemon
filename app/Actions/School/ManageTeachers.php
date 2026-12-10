<?php

namespace App\Actions\School;

use App\Enums\AuditCategory;
use App\Enums\InstitutionRole;
use App\Enums\MemberSource;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Exceptions\BusinessRuleException;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Invitation;
use App\Models\User;
use App\Services\Portal\TeacherGradingHook;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Teachers of a school (school portal · /school/teachers). A teacher is a school member with
 * their own login (email + password set by the school). Seats are set by the Kalemon team only.
 */
class ManageTeachers
{
    public function __construct(private TeacherGradingHook $grading) {}

    /**
     * @param  array{full_name: string, email: string, password: string, course_ids?: list<int>, is_supervisor?: bool}  $data
     */
    public function create(Institution $school, array $data, MemberSource $source = MemberSource::Manual): InstitutionMember
    {
        $this->ensureSeats($school, 1);

        return DB::transaction(function () use ($school, $data, $source): InstitutionMember {
            $user = User::query()->create([
                'type' => UserType::School,
                'name' => $data['full_name'],
                'gender' => $data['gender'] ?? null,
                'email' => strtolower($data['email']),
                'password' => $data['password'],
                'status' => UserStatus::Active,
                'locale' => 'ar',
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

            $teacher = $school->members()->create([
                'user_id' => $user->id,
                'role' => InstitutionRole::Teacher,
                'status' => UserStatus::Active,
                'is_supervisor' => (bool) ($data['is_supervisor'] ?? false),
                'source' => $source,
            ]);
            $teacher->courses()->sync($data['course_ids'] ?? []);

            Audit::record('school.teacher_created', AuditCategory::Institutions, $teacher, $user->name, [
                'email' => $user->email,
                'source' => $source->value,
                'is_supervisor' => $teacher->is_supervisor,
                'course_ids' => $data['course_ids'] ?? [],
            ], $school->id);

            return $teacher;
        });
    }

    /**
     * Partial change. `course_ids` replaces the list. A change of `is_supervisor` (a permission)
     * gets its own audit row.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(InstitutionMember $teacher, array $data, Institution $school): InstitutionMember
    {
        return DB::transaction(function () use ($teacher, $data, $school): InstitutionMember {
            $user = $teacher->user;
            $changed = [];

            if (array_key_exists('full_name', $data)) {
                $user->name = $data['full_name'];
            }
            if (array_key_exists('gender', $data)) {
                $user->gender = $data['gender'];
            }

            if (array_key_exists('email', $data)) {
                $user->email = strtolower($data['email']);
            }

            $changed = array_keys($user->getDirty());

            if (filled($data['password'] ?? null)) {
                $user->password = $data['password'];
                $changed[] = 'password';
            }

            $user->save();

            if (array_key_exists('course_ids', $data)) {
                $sync = $teacher->courses()->sync($data['course_ids']);
                if (array_filter($sync) !== []) {
                    $changed[] = 'courses';
                }
            }

            if (array_key_exists('is_supervisor', $data) && (bool) $data['is_supervisor'] !== $teacher->is_supervisor) {
                $teacher->update(['is_supervisor' => (bool) $data['is_supervisor']]);
                Audit::record('school.teacher_supervisor_changed', AuditCategory::Institutions, $teacher, $user->name, [
                    'before' => ! $teacher->is_supervisor,
                    'after' => $teacher->is_supervisor,
                ], $school->id);
            }

            if ($changed !== []) {
                Audit::record('school.teacher_updated', AuditCategory::Institutions, $teacher, $user->name, [
                    'changed' => array_values(array_unique($changed)),
                ], $school->id);
            }

            return $teacher->refresh();
        });
    }

    /**
     * Refused while the teacher has groups (TEACHER_HAS_GROUPS, with the groups): move them first.
     */
    public function disable(InstitutionMember $teacher, Institution $school): InstitutionMember
    {
        $this->ensureNoGroups($teacher);

        if ($teacher->status === UserStatus::Suspended) {
            return $teacher;
        }

        return DB::transaction(function () use ($teacher, $school): InstitutionMember {
            $teacher->update(['status' => UserStatus::Suspended]);
            $this->logOutIfNoTeachingLeft($teacher);
            $this->grading->teacherDisabled($teacher);
            Audit::record('school.teacher_disabled', AuditCategory::Institutions, $teacher, $teacher->user->name, [], $school->id);

            return $teacher;
        });
    }

    public function enable(InstitutionMember $teacher, Institution $school): InstitutionMember
    {
        if ($teacher->status !== UserStatus::Suspended) {
            return $teacher;
        }

        $this->ensureSeats($school, 1);

        return DB::transaction(function () use ($teacher, $school): InstitutionMember {
            $teacher->update(['status' => UserStatus::Active]);
            Audit::record('school.teacher_enabled', AuditCategory::Institutions, $teacher, $teacher->user->name, [], $school->id);

            return $teacher;
        });
    }

    /**
     * Only a teacher added by mistake: no groups (TEACHER_HAS_GROUPS) and never logged in
     * (TEACHER_HAS_LOGGED_IN, disable instead). The login goes too unless the account is in
     * another school.
     */
    public function delete(InstitutionMember $teacher, Institution $school): void
    {
        $this->ensureNoGroups($teacher);

        if ($teacher->user?->last_active_at !== null) {
            throw BusinessRuleException::make('TEACHER_HAS_LOGGED_IN', 409, ['suggested_action' => 'disable']);
        }

        DB::transaction(function () use ($teacher, $school): void {
            $user = $teacher->user;
            Audit::record('school.teacher_deleted', AuditCategory::Institutions, null, $user->name, ['email' => $user->email], $school->id);
            $this->grading->teacherDeleted($teacher);

            Invitation::query()->whereMorphedTo('invitable', $teacher)->delete();
            $teacher->courses()->detach();
            $teacher->delete();

            if (! $user->institutionMemberships()->exists()) {
                Invitation::query()->where('email', $user->email)->delete();
                $user->tokens()->delete();
                $user->delete();
            }
        });
    }

    public function ensureNoGroups(InstitutionMember $teacher): void
    {
        $groups = $teacher->groups()->orderBy('name')->get(['learner_groups.id', 'learner_groups.name']);

        if ($groups->isNotEmpty()) {
            throw BusinessRuleException::make('TEACHER_HAS_GROUPS', 409, [
                'groups' => $groups->map(fn ($group): array => ['id' => $group->id, 'name' => $group->name])->all(),
            ]);
        }
    }

    /**
     * Teacher seats are set by the Kalemon team (platform API); the school only reads them.
     */
    public function ensureSeats(Institution $school, int $adding): void
    {
        $used = $school->usedTeacherSeats();

        if ($used + $adding > $school->teacher_seats) {
            throw BusinessRuleException::make('SEATS_EXCEEDED', 409, [
                'type' => 'teacher',
                'seats' => $school->teacher_seats,
                'used' => $used,
            ]);
        }
    }

    public static function generatePassword(): string
    {
        return ManageStudents::generatePassword();
    }

    private function logOutIfNoTeachingLeft(InstitutionMember $teacher): void
    {
        $stillTeaching = $teacher->user->institutionMemberships()
            ->where('role', InstitutionRole::Teacher)
            ->where('status', UserStatus::Active)
            ->exists();

        if (! $stillTeaching) {
            $teacher->user->tokens()->get()
                ->filter(fn ($token): bool => in_array('portal:teacher', $token->abilities ?? [], true))
                ->each->delete();
        }
    }
}
