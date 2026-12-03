<?php

namespace Database\Seeders;

use App\Enums\InstitutionRole;
use App\Enums\InstitutionStatus;
use App\Enums\LearnerStatus;
use App\Enums\SchoolRequestStatus;
use App\Enums\SchoolRequestType;
use App\Enums\TeachingMode;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\Lesson;
use App\Models\User;
use Database\Seeders\Concerns\DemoNames;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

class DemoInstitutionSeeder extends Seeder
{
    use DemoNames;

    /**
     * Three demo schools from the prototype (two active, one on trial), their admins,
     * teachers and students, one class group, and two open school requests.
     *
     * Resumable: every step only adds what is missing, so a run that stopped halfway
     * is completed by the next run. Uses no factories (Faker is not installed in production).
     */
    public function run(): void
    {
        $owner = User::query()->where('email', config('kalemon.owner.email'))->firstOrFail();
        $levels = Course::query()->where('code', 'MST')->firstOrFail();
        $k12 = Course::query()->where('code', 'K12')->firstOrFail();

        $international = $this->institution($owner, 'المدرسة الدولية', [
            'country_code' => 'AE',
            'timezone' => 'Asia/Dubai',
            'status' => InstitutionStatus::Active,
            'student_seats' => 320,
            'teacher_seats' => 20,
            'contract_start' => '2027-01-01',
            'contract_end' => '2027-12-31',
        ], [$levels, $k12]);
        $ahmed = $this->member($international, 'أحمد الكبيسي', 'ahmed@intl-school.example', InstitutionRole::SchoolAdmin);

        $malaysia = $this->institution($owner, 'مدرسة النور الدولية', [
            'country_code' => 'MY',
            'timezone' => 'Asia/Kuala_Lumpur',
            'status' => InstitutionStatus::Active,
            'student_seats' => 200,
            'teacher_seats' => 10,
            'contract_start' => '2027-01-01',
            'contract_end' => '2027-12-31',
        ], [$levels]);
        $aisha = $this->member($malaysia, 'عائشة عبد الله', 'aisha@alnoor-school.example', InstitutionRole::SchoolAdmin);

        $jakarta = $this->institution($owner, 'مدرسة جاكرتا العربية', [
            'country_code' => 'ID',
            'timezone' => 'Asia/Jakarta',
            'status' => InstitutionStatus::Trial,
            'trial_ends_at' => now()->addDays(30)->toDateString(),
            'student_seats' => 100,
            'teacher_seats' => 8,
            'contract_start' => now()->addDays(30)->toDateString(),
            'contract_end' => now()->addDays(30)->addYear()->toDateString(),
        ], [$levels]);
        $this->member($jakarta, 'رحمة سوسانتو', 'rahma@jakarta-arabic.example', InstitutionRole::SchoolAdmin, UserStatus::Invited);

        $teachers = collect(['فاطمة الزهراء', 'يوسف المنصوري', 'هدى السالم'])->map(
            fn (string $name, int $i): InstitutionMember => $this->member($international, $name, "teacher{$i}@intl-school.example", InstitutionRole::Teacher)
        );

        $students = $this->students($international, 24, offset: 0);
        $this->students($malaysia, 8, offset: 40);

        $group = $international->groups()->firstOrCreate(['name' => 'الصف الرابع (أ)'], [
            'course_id' => $levels->id,
            'teaching_mode' => TeachingMode::InClass,
        ]);
        $group->learners()->syncWithoutDetaching($students->take(12)->pluck('id'));
        $group->teachers()->syncWithoutDetaching([$teachers->first()->id]);

        $international->schoolRequests()->firstOrCreate(['title' => 'خطأ في تشكيل كلمة في درس صوت «م»'], [
            'submitted_by' => $ahmed->user_id,
            'type' => SchoolRequestType::ContentReport,
            'details' => 'كلمة «مدرسة» تظهر بدون تشكيل في عنصر المفردات.',
            'related_lesson_uid' => Lesson::query()->where('code', 'L1-01-01')->value('uid'),
            'status' => SchoolRequestStatus::Open,
        ]);

        $malaysia->schoolRequests()->firstOrCreate(['title' => 'زيادة مقاعد المعلمين'], [
            'submitted_by' => $aisha->user_id,
            'type' => SchoolRequestType::Seats,
            'details' => 'نحتاج معلّمَين إضافيين للفصل الدراسي الثاني.',
            'requested_value' => ['teacher_seats' => ['from' => 10, 'to' => 12]],
            'status' => SchoolRequestStatus::Open,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<Course>  $courses
     */
    private function institution(User $owner, string $name, array $attributes, array $courses): Institution
    {
        $institution = Institution::query()->firstOrCreate(['name' => $name], [...$attributes, 'created_by' => $owner->id]);

        foreach ($courses as $course) {
            $institution->courses()->syncWithoutDetaching([$course->id => [
                'is_enabled' => true,
                'enabled_at' => now(),
                'enabled_by' => $owner->id,
            ]]);
        }

        return $institution;
    }

    private function member(Institution $institution, string $name, string $email, InstitutionRole $role, UserStatus $status = UserStatus::Active): InstitutionMember
    {
        $user = User::query()->firstOrCreate(['email' => $email], [
            'type' => UserType::School,
            'name' => $name,
            'password' => $status === UserStatus::Active ? 'password' : null,
            'status' => $status,
            'locale' => 'ar',
        ]);

        return $institution->members()->firstOrCreate(['user_id' => $user->id], ['role' => $role, 'status' => $status]);
    }

    /**
     * Tops the school up to `$count` demo students.
     *
     * @return Collection<int, Learner>
     */
    private function students(Institution $institution, int $count, int $offset): Collection
    {
        for ($i = $institution->learners()->count(); $i < $count; $i++) {
            $institution->learners()->create([
                'name' => $this->demoName($offset + $i),
                'birth_year' => $this->childBirthYear($i),
                'is_adult' => false,
                'country_code' => $institution->country_code,
                'status' => LearnerStatus::Active,
            ]);
        }

        return $institution->learners()->orderBy('id')->get();
    }
}
