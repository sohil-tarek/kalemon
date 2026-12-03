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
use Illuminate\Database\Seeder;

class DemoLearnerSeeder extends Seeder
{
    /**
     * Independent learners: a child with a guardian, an adult, one pending invitation,
     * and a batch of random learners — all enrolled in المستويات.
     */
    public function run(): void
    {
        $levels = Course::query()->where('code', 'MST')->firstOrFail();
        $level1 = Division::query()->inVersion($levels->published_version_id)->where('code', 'L1')->firstOrFail();
        $firstUnit = Unit::query()->inVersion($levels->published_version_id)->where('code', 'L1-01')->firstOrFail();

        $guardian = User::query()->create([
            'type' => UserType::Guardian,
            'email' => 'haddad.family@example.com',
            'password' => 'password',
            'status' => UserStatus::Active,
        ]);

        $lina = Learner::query()->create([
            'guardian_id' => $guardian->id,
            'name' => 'لينا حدّاد',
            'birth_year' => (int) now()->subYears(9)->format('Y'),
            'is_adult' => false,
            'country_code' => 'CA',
            'status' => LearnerStatus::Active,
            'last_active_at' => now()->subDay(),
        ]);

        $adultUser = User::query()->create([
            'type' => UserType::Learner,
            'name' => 'مريم شولتز',
            'email' => 'maryam.schulz@example.com',
            'password' => 'password',
            'status' => UserStatus::Active,
        ]);

        $maryam = Learner::query()->create([
            'user_id' => $adultUser->id,
            'name' => 'مريم شولتز',
            'is_adult' => true,
            'country_code' => 'DE',
            'status' => LearnerStatus::Active,
            'last_active_at' => now()->subHours(3),
        ]);

        $pending = Learner::factory()->create([
            'name' => 'عمر سليمان',
            'country_code' => 'GB',
            'status' => LearnerStatus::PendingInvite,
            'last_active_at' => null,
        ]);

        $others = Learner::factory()->count(15)->create(['country_code' => 'US']);

        foreach ([$lina, $maryam, $pending, ...$others] as $learner) {
            $learner->enrollments()->create([
                'course_id' => $levels->id,
                'current_division_uid' => $level1->uid,
                'current_unit_uid' => $firstUnit->uid,
                'progress_percent' => fake()->randomFloat(2, 0, 40),
                'status' => EnrollmentStatus::Active,
            ]);
        }
    }
}
