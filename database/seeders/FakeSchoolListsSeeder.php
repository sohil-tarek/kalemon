<?php

namespace Database\Seeders;

use App\Enums\GroupDuration;
use App\Enums\GroupTeacherRole;
use App\Enums\GuardianSource;
use App\Enums\InstitutionRole;
use App\Enums\LearnerStatus;
use App\Enums\TeachingMode;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionGuardian;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Extra rows on the demo school lists so the portal APIs and the frontend can page through them.
 *
 * No factories and no Faker, so it runs on production. Safe to run again. It never changes
 * course content.
 *
 *   php artisan kalemon:fake-school-lists
 */
class FakeSchoolListsSeeder extends Seeder
{
    private const DOMAIN = 'lists.demo-school.kalemon.app';

    private const COUNT = 25;

    /** @var list<string> */
    private const NAMES = [
        'آدم', 'ليان', 'سليم', 'جُمان', 'نور', 'يوسف', 'مريم', 'عمر', 'سلمى', 'كريم',
        'هدى', 'فهد', 'لينا', 'طارق', 'دانة', 'باسل', 'ريما', 'ماجد', 'سيف', 'جنى',
        'حسن', 'لمى', 'وليد', 'تالا', 'رامي',
    ];

    public function run(): void
    {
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

        DB::transaction(function () use ($school, $course): void {
            $this->raiseSeats($school);
            $teachers = $this->teachers($school);
            $students = $this->students($school);
            $this->parents($school, $students);
            $this->staff($school);
            $this->groups($school, $course, $teachers, $students);
        });

        $password = config('kalemon.portal_demo.password') ? 'the demo school password (PORTAL_DEMO_PASSWORD)' : 'password';

        $this->command?->info('Fake list data is on «'.$school->name.'». Course content, including the Bareq lesson, was not changed.');
        $this->command?->line('Example login: student01@'.self::DOMAIN.' — password is '.$password.'.');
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
            $user = $this->account('teacher', $number, UserType::School);
            InstitutionMember::query()->create([
                'institution_id' => $school->id,
                'user_id' => $user->id,
                'role' => InstitutionRole::Teacher,
                'status' => UserStatus::Active,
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
            $user = $this->account('student', $number, UserType::Learner, $number % 6 !== 0);
            Learner::query()->create([
                'institution_id' => $school->id,
                'user_id' => $user->id,
                'name' => $user->name,
                'birth_year' => (int) now()->subYears(8 + ($number % 5))->format('Y'),
                'is_adult' => false,
                'country_code' => 'EG',
                'status' => LearnerStatus::Active,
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
            $user = $this->account('parent', $number, UserType::Guardian);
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
            $user = $this->account('staff', $number, UserType::School, $number % 7 !== 0);
            InstitutionMember::query()->create([
                'institution_id' => $school->id,
                'user_id' => $user->id,
                'role' => $roles[$number % count($roles)],
                'status' => $number % 9 === 0 ? UserStatus::Suspended : UserStatus::Active,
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
            $group = LearnerGroup::query()->create([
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
        for ($number = $this->taggedCount($prefix) + 1; $number <= self::COUNT; $number++) {
            $create($number);
        }
    }

    private function account(string $prefix, int $number, UserType $type, bool $seen = true): User
    {
        return User::query()->forceCreate([
            'type' => $type,
            'name' => self::NAMES[($number - 1) % count(self::NAMES)].' '.$number,
            'email' => sprintf('%s%02d@%s', $prefix, $number, self::DOMAIN),
            'password' => config('kalemon.portal_demo.password') ?: 'password',
            'status' => UserStatus::Active,
            'locale' => 'ar',
            'email_verified_at' => now(),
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
