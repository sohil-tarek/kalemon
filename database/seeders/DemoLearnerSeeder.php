<?php

namespace Database\Seeders;

use App\Enums\EnrollmentStatus;
use App\Enums\LearnerStatus;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Course;
use App\Models\Division;
use App\Models\Learner;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\Concerns\DemoNames;
use Illuminate\Database\Seeder;

class DemoLearnerSeeder extends Seeder
{
    use DemoNames;

    /**
     * Independent learners: a child with a guardian, an adult, one pending invitation, and a
     * batch of children with guardians — all enrolled in المستويات.
     *
     * Resumable and Faker-free, like DemoInstitutionSeeder.
     */
    public function run(): void
    {
        $levels = Course::query()->where('code', 'MST')->firstOrFail();
        $level1 = Division::query()->inVersion($levels->published_version_id)->where('code', 'L1')->firstOrFail();
        $firstUnit = Unit::query()->inVersion($levels->published_version_id)->where('code', 'L1-01')->firstOrFail();

        $lina = $this->child('لينا حدّاد', 'haddad.family@example.com', 'CA', (int) now()->subYears(9)->format('Y'), LearnerStatus::Active, guardianActive: true);

        $adultUser = User::query()->firstOrCreate(['email' => 'maryam.schulz@example.com'], [
            'type' => UserType::Learner,
            'name' => 'مريم شولتز',
            'password' => 'password',
            'status' => UserStatus::Active,
        ]);
        $maryam = Learner::query()->firstOrCreate(['user_id' => $adultUser->id], [
            'name' => 'مريم شولتز',
            'is_adult' => true,
            'country_code' => 'DE',
            'status' => LearnerStatus::Active,
            'last_active_at' => now()->subHours(3),
        ]);

        $pending = $this->child('عمر سليمان', 'suleiman.family@example.com', 'GB', (int) now()->subYears(7)->format('Y'), LearnerStatus::PendingInvite, guardianActive: false);

        $others = collect(range(0, 14))->map(fn (int $i): Learner => $this->child(
            $this->demoName(100 + $i),
            "family{$i}@example.com",
            'US',
            $this->childBirthYear($i),
            LearnerStatus::Active,
            guardianActive: true,
        ));

        foreach ([$lina, $maryam, $pending, ...$others] as $index => $learner) {
            $learner->enrollments()->firstOrCreate(['course_id' => $levels->id], [
                'current_division_uid' => $level1->uid,
                'current_unit_uid' => $firstUnit->uid,
                'progress_percent' => ($index * 7) % 40,
                'status' => EnrollmentStatus::Active,
            ]);
        }
    }

    private function child(string $name, string $guardianEmail, string $country, int $birthYear, LearnerStatus $status, bool $guardianActive): Learner
    {
        $guardian = User::query()->firstOrCreate(['email' => $guardianEmail], [
            'type' => UserType::Guardian,
            'password' => $guardianActive ? 'password' : null,
            'status' => $guardianActive ? UserStatus::Active : UserStatus::Invited,
        ]);

        return Learner::query()->firstOrCreate(['guardian_id' => $guardian->id, 'name' => $name], [
            'birth_year' => $birthYear,
            'is_adult' => false,
            'country_code' => $country,
            'status' => $status,
            'last_active_at' => $status === LearnerStatus::Active ? now()->subDays(1) : null,
        ]);
    }
}
