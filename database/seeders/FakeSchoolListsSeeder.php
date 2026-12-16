<?php

namespace Database\Seeders;

use App\Enums\GroupDuration;
use App\Enums\GroupTeacherRole;
use App\Enums\GuardianSource;
use App\Enums\InstitutionRole;
use App\Enums\TeachingMode;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionGuardian;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Extra rows on the demo school lists so the portal APIs and the frontend can page through them.
 *
 * Not part of DatabaseSeeder: it uses factories (Faker), which the production image does not
 * install. Run it the same way as the Bareq lesson:
 *
 *   php artisan kalemon:fake-school-lists
 *
 * Safe to run again. It never changes course content.
 */
class FakeSchoolListsSeeder extends Seeder
{
    private const DOMAIN = 'lists.demo-school.kalemon.app';

    private const COUNT = 25;

    public function run(): void
    {
        if (! class_exists(\Faker\Factory::class)) {
            $this->command?->warn('Faker is not installed, so the school list sample was skipped.');

            return;
        }

        $school = Institution::query()->where('name', PortalDemoSchoolSeeder::SCHOOL_NAME)->first();

        if ($school === null) {
            $this->command?->warn('The demo school is missing. Run php artisan db:seed first, then kalemon:fake-school-lists.');

            return;
        }

        $course = Course::query()->where('code', 'MST')->whereNotNull('published_version_id')->first()
            ?? Course::query()->whereNotNull('published_version_id')->orderBy('id')->first();

        if ($course === null) {
            $this->command?->warn('No published course to hang groups on. Seed the demo courses first.');

            return;
        }

        config(['app.faker_locale' => 'ar_SA']);

        DB::transaction(function () use ($school, $course): void {
            $this->raiseSeats($school);
            $teachers = $this->teachers($school);
            $students = $this->students($school);
            $this->parents($school, $students);
            $this->staff($school);
            $this->groups($school, $course, $teachers, $students);
        });

        $this->command?->info('Fake list data is on «'.$school->name.'». Course content, including the Bareq lesson, was not changed.');
        $this->command?->line('Logins use @'.self::DOMAIN.' and the password password. Example: student01@'.self::DOMAIN);
        $this->command?->table(
            ['List', 'Fake rows'],
            [
                ['Students', $this->taggedCount('student')],
                ['Teachers', $this->taggedCount('teacher')],
                ['Staff', $this->taggedCount('staff')],
                ['Parents', $this->taggedCount('parent')],
                ['Groups', LearnerGroup::query()->where('institution_id', $school->id)->where('name', 'like', 'مجموعة تجريبية %')->count()],
            ],
        );
    }

    private function raiseSeats(Institution $school): void
    {
        $school->update([
            'student_seats' => max($school->student_seats, self::COUNT + 20),
            'teacher_seats' => max($school->teacher_seats, self::COUNT + 5),
            'staff_seats' => max($school->staff_seats, self::COUNT + 5),
        ]);
    }

    /**
     * @return list<InstitutionMember>
     */
    private function teachers(Institution $school): array
    {
        $this->fill('teacher', function (int $number) use ($school): void {
            $user = $this->account('teacher', $number, User::factory()->school());
            InstitutionMember::factory()->create([
                'institution_id' => $school->id,
                'user_id' => $user->id,
                'role' => InstitutionRole::Teacher,
                'is_supervisor' => $number % 4 === 0,
                'pending_grading_count' => $number % 5 === 0 ? 3 : 0,
            ]);
        });

        return $this->members($school, InstitutionRole::Teacher, 'teacher');
    }

    /**
     * @return list<Learner>
     */
    private function students(Institution $school): array
    {
        $this->fill('student', function (int $number) use ($school): void {
            $user = $this->account('student', $number, User::factory()->learner(), $number % 6 !== 0);
            Learner::factory()->student($school)->create([
                'institution_id' => $school->id,
                'user_id' => $user->id,
                'name' => $user->name,
                'guardian_id' => null,
            ]);
        });

        return Learner::query()
            ->where('institution_id', $school->id)
            ->whereHas('user', fn ($query) => $query->where('email', 'like', 'student%@'.self::DOMAIN))
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * @param  list<Learner>  $students
     */
    private function parents(Institution $school, array $students): void
    {
        $this->fill('parent', function (int $number) use ($school, $students): void {
            $user = $this->account('parent', $number, User::factory()->guardian());
            InstitutionGuardian::query()->create([
                'institution_id' => $school->id,
                'guardian_id' => $user->id,
                'source' => GuardianSource::Manual,
                'status' => InstitutionGuardian::ACTIVE,
            ]);

            $student = $students[$number - 1] ?? null;

            if ($student === null || $number % 8 === 0) {
                return;
            }

            DB::table('learner_guardians')->insert([
                'learner_id' => $student->id,
                'guardian_id' => $user->id,
                'contact' => $user->email,
                'contact_type' => 'email',
                'status' => 'linked',
                'linked_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    private function staff(Institution $school): void
    {
        $roles = InstitutionRole::assignableStaff();

        $this->fill('staff', function (int $number) use ($school, $roles): void {
            $user = $this->account('staff', $number, User::factory()->school(), $number % 7 !== 0);
            InstitutionMember::factory()->create([
                'institution_id' => $school->id,
                'user_id' => $user->id,
                'role' => $roles[$number % count($roles)],
                'status' => $number % 9 === 0 ? 'suspended' : 'active',
            ]);
        });
    }

    /**
     * @param  list<InstitutionMember>  $teachers
     * @param  list<Learner>  $students
     */
    private function groups(Institution $school, Course $course, array $teachers, array $students): void
    {
        $modes = [TeachingMode::InClass, TeachingMode::Hybrid, TeachingMode::SelfPaced];
        $existing = LearnerGroup::query()
            ->where('institution_id', $school->id)
            ->where('name', 'like', 'مجموعة تجريبية %')
            ->count();

        for ($number = $existing + 1; $number <= self::COUNT; $number++) {
            $temporary = $number % 11 === 0;
            $group = LearnerGroup::factory()->create([
                'institution_id' => $school->id,
                'course_id' => $course->id,
                'name' => sprintf('مجموعة تجريبية %02d', $number),
                'teaching_mode' => $modes[$number % count($modes)],
                'duration_type' => $temporary ? GroupDuration::Temporary : GroupDuration::Permanent,
                'expires_at' => $temporary ? now()->addMonth()->toDateString() : null,
            ]);

            $attached = [];

            foreach ([$students[($number - 1) % max(count($students), 1)] ?? null, $students[$number % max(count($students), 1)] ?? null] as $person) {
                if (! $person instanceof Learner) {
                    continue;
                }

                $index = array_search($person, $students, true);

                if ($index !== false && ($index + 1) % 7 === 0) {
                    continue;
                }

                $attached[] = $person->id;
            }

            if ($attached !== []) {
                $group->learners()->syncWithoutDetaching($attached);
            }

            if ($number % 5 !== 0 && $teachers !== []) {
                $group->teachers()->syncWithoutDetaching([
                    $teachers[($number - 1) % count($teachers)]->id => ['role' => GroupTeacherRole::Lead->value],
                ]);
            }
        }
    }

    private function fill(string $prefix, callable $create): void
    {
        $have = $this->taggedCount($prefix);

        for ($number = $have + 1; $number <= self::COUNT; $number++) {
            $create($number);
        }
    }

    private function account(string $prefix, int $number, Factory $factory, bool $seen = true): User
    {
        return $factory->create([
            'name' => fake()->name(),
            'email' => sprintf('%s%02d@%s', $prefix, $number, self::DOMAIN),
            'last_active_at' => $seen ? now()->subDays($number % 10) : null,
        ]);
    }

    /**
     * @return list<InstitutionMember>
     */
    private function members(Institution $school, InstitutionRole $role, string $prefix): array
    {
        return InstitutionMember::query()
            ->where('institution_id', $school->id)
            ->where('role', $role)
            ->whereHas('user', fn ($query) => $query->where('email', 'like', $prefix.'%@'.self::DOMAIN))
            ->orderBy('id')
            ->get()
            ->all();
    }

    private function taggedCount(string $prefix): int
    {
        return User::query()->where('email', 'like', $prefix.'%@'.self::DOMAIN)->count();
    }
}
