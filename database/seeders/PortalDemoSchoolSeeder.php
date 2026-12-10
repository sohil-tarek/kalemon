<?php

namespace Database\Seeders;

use App\Enums\GuardianSource;
use App\Enums\InstitutionRole;
use App\Enums\InstitutionStatus;
use App\Enums\LearnerStatus;
use App\Enums\TeachingMode;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionGuardian;
use App\Models\Learner;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * One demo school to try the school portal with, one account per role:
 *
 *   admin@demo-school.kalemon.app    school_admin
 *   teacher@demo-school.kalemon.app  teacher
 *   staff@demo-school.kalemon.app    staff (coordinator, whole school)
 *   student@demo-school.kalemon.app  student (child of the guardian below)
 *   parent@demo-school.kalemon.app   guardian (two children in the school)
 *
 * Password: PORTAL_DEMO_PASSWORD (`password` in local/testing). On a server without it the
 * seeder does nothing, so no account gets a known password by accident. Running it again only
 * adds what is missing and re-applies the password. Faker-free (safe in production).
 *
 *   php artisan db:seed --class=PortalDemoSchoolSeeder --force
 */
class PortalDemoSchoolSeeder extends Seeder
{
    public const SCHOOL_NAME = 'مدرسة كلمن التجريبية';

    public const EMAILS = [
        'school_admin' => 'admin@demo-school.kalemon.app',
        'teacher' => 'teacher@demo-school.kalemon.app',
        'staff' => 'staff@demo-school.kalemon.app',
        'student' => 'student@demo-school.kalemon.app',
        'guardian' => 'parent@demo-school.kalemon.app',
    ];

    public function run(): void
    {
        $password = config('kalemon.portal_demo.password')
            ?: (app()->environment(['local', 'testing']) ? 'password' : null);

        if ($password === null) {
            $this->command?->warn('PortalDemoSchoolSeeder skipped: set PORTAL_DEMO_PASSWORD to seed the demo school.');

            return;
        }

        DB::transaction(fn () => $this->seed($password));

        $this->command?->info('Demo school ready: '.implode(', ', self::EMAILS).' (password from PORTAL_DEMO_PASSWORD).');
    }

    private function seed(string $password): void
    {
        $owner = User::query()->where('type', UserType::Platform)->orderBy('id')->first();

        $school = Institution::query()->firstOrCreate(['name' => self::SCHOOL_NAME], [
            'country_code' => 'EG',
            'timezone' => 'Africa/Cairo',
            'status' => InstitutionStatus::Active,
            'student_seats' => 100,
            'teacher_seats' => 10,
            'contract_start' => now()->toDateString(),
            'contract_end' => now()->addYear()->toDateString(),
            'created_by' => $owner?->id,
        ]);

        $courses = Course::query()->whereNotNull('published_version_id')->orderBy('id')->get();

        foreach ($courses as $course) {
            $school->courses()->syncWithoutDetaching([$course->id => [
                'is_enabled' => true,
                'enabled_at' => now(),
                'enabled_by' => $owner?->id,
            ]]);
        }

        $admin = $this->account(self::EMAILS['school_admin'], UserType::School, 'مدير المدرسة التجريبية', $password);
        $school->members()->firstOrCreate(['user_id' => $admin->id], ['role' => InstitutionRole::SchoolAdmin, 'status' => UserStatus::Active]);

        $teacherUser = $this->account(self::EMAILS['teacher'], UserType::School, 'معلّم تجريبي', $password);
        $teacher = $school->members()->firstOrCreate(['user_id' => $teacherUser->id], ['role' => InstitutionRole::Teacher, 'status' => UserStatus::Active]);

        $staffUser = $this->account(self::EMAILS['staff'], UserType::School, 'منسق تجريبي', $password);
        $school->members()->firstOrCreate(['user_id' => $staffUser->id], ['role' => InstitutionRole::Coordinator, 'status' => UserStatus::Active]);

        $guardian = $this->account(self::EMAILS['guardian'], UserType::Guardian, 'ولي أمر تجريبي', $password);
        $studentUser = $this->account(self::EMAILS['student'], UserType::Learner, 'طالب تجريبي', $password);

        $student = Learner::query()->firstOrCreate(['user_id' => $studentUser->id], [
            'institution_id' => $school->id,
            'guardian_id' => $guardian->id,
            'name' => 'طالب تجريبي',
            'birth_year' => (int) now()->subYears(10)->format('Y'),
            'is_adult' => false,
            'country_code' => 'EG',
            'status' => LearnerStatus::Active,
        ]);

        InstitutionGuardian::query()->firstOrCreate(
            ['institution_id' => $school->id, 'guardian_id' => $guardian->id],
            ['source' => GuardianSource::Manual, 'status' => InstitutionGuardian::ACTIVE],
        );

        $sibling = Learner::query()->firstOrCreate(['guardian_id' => $guardian->id, 'name' => 'طالبة تجريبية'], [
            'institution_id' => $school->id,
            'birth_year' => (int) now()->subYears(8)->format('Y'),
            'is_adult' => false,
            'country_code' => 'EG',
            'status' => LearnerStatus::Active,
        ]);

        if ($courses->isNotEmpty()) {
            $group = $school->groups()->firstOrCreate(['name' => 'الفصل التجريبي'], [
                'course_id' => $courses->first()->id,
                'teaching_mode' => TeachingMode::InClass,
            ]);
            $group->learners()->syncWithoutDetaching([$student->id, $sibling->id]);
            $group->teachers()->syncWithoutDetaching([$teacher->id]);
        }
    }

    private function account(string $email, UserType $type, string $name, string $password): User
    {
        $user = User::query()->firstOrNew(['email' => $email]);

        if ($user->exists && $user->type !== $type) {
            throw new \RuntimeException("{$email} already exists as a {$user->type->value} account.");
        }

        $user->forceFill([
            'type' => $type,
            'name' => $user->name ?? $name,
            'password' => $password,
            'status' => UserStatus::Active,
            'email_verified_at' => $user->email_verified_at ?? now(),
            'locale' => $user->locale ?? 'ar',
        ])->save();

        return $user;
    }
}
