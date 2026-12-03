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
use Illuminate\Database\Seeder;

class DemoInstitutionSeeder extends Seeder
{
    /**
     * Three demo schools from the prototype (two active, one on trial), their admins,
     * a few teachers and students, one class group, and two open school requests.
     */
    public function run(): void
    {
        $owner = User::query()->where('email', config('kalemon.owner.email'))->firstOrFail();
        $levels = Course::query()->where('code', 'MST')->firstOrFail();
        $k12 = Course::query()->where('code', 'K12')->firstOrFail();

        $international = $this->createInstitution($owner, [
            'name' => 'المدرسة الدولية',
            'country_code' => 'AE',
            'timezone' => 'Asia/Dubai',
            'status' => InstitutionStatus::Active,
            'student_seats' => 320,
            'teacher_seats' => 20,
            'contract_start' => '2027-01-01',
            'contract_end' => '2027-12-31',
        ], [$levels, $k12]);
        $ahmed = $this->createMember($international, 'أحمد الكبيسي', 'ahmed@intl-school.example', InstitutionRole::SchoolAdmin);

        $malaysia = $this->createInstitution($owner, [
            'name' => 'مدرسة النور الدولية',
            'country_code' => 'MY',
            'timezone' => 'Asia/Kuala_Lumpur',
            'status' => InstitutionStatus::Active,
            'student_seats' => 200,
            'teacher_seats' => 10,
            'contract_start' => '2027-01-01',
            'contract_end' => '2027-12-31',
        ], [$levels]);
        $aisha = $this->createMember($malaysia, 'عائشة عبد الله', 'aisha@alnoor-school.example', InstitutionRole::SchoolAdmin);

        $jakarta = $this->createInstitution($owner, [
            'name' => 'مدرسة جاكرتا العربية',
            'country_code' => 'ID',
            'timezone' => 'Asia/Jakarta',
            'status' => InstitutionStatus::Trial,
            'trial_ends_at' => now()->addDays(30)->toDateString(),
            'student_seats' => 100,
            'teacher_seats' => 8,
            'contract_start' => now()->addDays(30)->toDateString(),
            'contract_end' => now()->addDays(30)->addYear()->toDateString(),
        ], [$levels]);
        $this->createMember($jakarta, 'رحمة سوسانتو', 'rahma@jakarta-arabic.example', InstitutionRole::SchoolAdmin, UserStatus::Invited);

        $teachers = collect(['فاطمة الزهراء', 'يوسف المنصوري', 'هدى السالم'])->map(
            fn (string $name, int $i): InstitutionMember => $this->createMember($international, $name, "teacher{$i}@intl-school.example", InstitutionRole::Teacher)
        );

        $students = Learner::factory()->count(24)->student($international)->create(['status' => LearnerStatus::Active]);
        Learner::factory()->count(8)->student($malaysia)->create(['status' => LearnerStatus::Active]);

        $group = $international->groups()->create([
            'course_id' => $levels->id,
            'name' => 'الصف الرابع (أ)',
            'teaching_mode' => TeachingMode::InClass,
        ]);
        $group->learners()->attach($students->take(12)->pluck('id'));
        $group->teachers()->attach($teachers->first()->id);

        $international->schoolRequests()->create([
            'submitted_by' => $ahmed->user_id,
            'type' => SchoolRequestType::ContentReport,
            'title' => 'خطأ في تشكيل كلمة في درس صوت «م»',
            'details' => 'كلمة «مدرسة» تظهر بدون تشكيل في عنصر المفردات.',
            'related_lesson_uid' => Lesson::query()->where('code', 'L1-01-01')->value('uid'),
            'status' => SchoolRequestStatus::Open,
        ]);

        $malaysia->schoolRequests()->create([
            'submitted_by' => $aisha->user_id,
            'type' => SchoolRequestType::Seats,
            'title' => 'زيادة مقاعد المعلمين',
            'details' => 'نحتاج معلّمَين إضافيين للفصل الدراسي الثاني.',
            'requested_value' => ['teacher_seats' => ['from' => 10, 'to' => 12]],
            'status' => SchoolRequestStatus::Open,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<Course>  $courses
     */
    private function createInstitution(User $owner, array $attributes, array $courses): Institution
    {
        $institution = Institution::query()->create([...$attributes, 'created_by' => $owner->id]);

        foreach ($courses as $course) {
            $institution->courses()->attach($course->id, [
                'is_enabled' => true,
                'enabled_at' => now(),
                'enabled_by' => $owner->id,
            ]);
        }

        return $institution;
    }

    private function createMember(Institution $institution, string $name, string $email, InstitutionRole $role, UserStatus $status = UserStatus::Active): InstitutionMember
    {
        $user = User::query()->create([
            'type' => UserType::School,
            'name' => $name,
            'email' => $email,
            'password' => $status === UserStatus::Active ? 'password' : null,
            'status' => $status,
            'locale' => 'ar',
        ]);

        return $institution->members()->create(['user_id' => $user->id, 'role' => $role, 'status' => $status]);
    }
}
