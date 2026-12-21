<?php

namespace Tests\Feature\Api\V1\Portal\Student;

use App\Enums\ContentStatus;
use App\Enums\StudentSource;
use App\Models\Course;
use App\Models\Division;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class GroupPromoCodeTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private Course $course;

    private LearnerGroup $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('Accept-Language', 'ar');
        $this->school = Institution::factory()->create(['student_seats' => 5]);
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        $teacher = InstitutionMember::factory()->create(['institution_id' => $this->school->id]);
        $this->course = Course::factory()->create(['name' => 'بارق']);
        $this->school->courses()->attach($this->course->id, ['is_enabled' => true, 'enabled_at' => now()]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);
        $id = $this->postJson('/api/v1/portal/school/groups', [
            'course_id' => $this->course->id,
            'name' => 'بارق L1-أ',
            'learning_mode' => 'class',
            'lead_teacher_id' => $teacher->id,
        ])->assertCreated()->json('data.id');

        $this->group = LearnerGroup::query()->findOrFail($id);
    }

    #[Test]
    public function a_group_can_cover_several_divisions_of_its_course(): void
    {
        $course = Course::factory()->published()->create();
        $this->school->courses()->attach($course->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $first = Division::factory()->create([
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
            'code' => 'L1',
            'name' => 'المستوى الأول',
            'sort_order' => 1,
        ]);
        $second = Division::factory()->create([
            'course_version_id' => $course->published_version_id,
            'status' => ContentStatus::Published,
            'code' => 'L2',
            'name' => 'المستوى الثاني',
            'sort_order' => 2,
        ]);
        $foreign = Division::factory()->create(['code' => 'L9', 'name' => 'مستوى كورس تاني']);

        $this->getJson('/api/v1/portal/school/courses')
            ->assertOk()
            ->assertJsonFragment(['uid' => $first->uid, 'code' => 'L1', 'name' => 'المستوى الأول']);

        $this->patchJson('/api/v1/portal/school/groups/'.$this->group->id, [
            'division_uids' => [$second->uid, $foreign->uid],
        ])->assertUnprocessable();

        $this->group->update(['course_id' => $course->id]);

        $this->patchJson('/api/v1/portal/school/groups/'.$this->group->id, [
            'division_uids' => [$second->uid, $first->uid],
        ])
            ->assertOk()
            ->assertJsonPath('data.attributes.course_id', $course->id)
            ->assertJsonPath('data.attributes.divisions.0.code', 'L1')
            ->assertJsonPath('data.attributes.divisions.1.code', 'L2');
    }

    #[Test]
    public function a_group_can_cover_several_grades_of_one_course(): void
    {
        $this->patchJson('/api/v1/portal/school/groups/'.$this->group->id, [
            'grade_levels' => [5, 4, 5],
        ])->assertUnprocessable();

        $this->patchJson('/api/v1/portal/school/groups/'.$this->group->id, [
            'grade_levels' => [5, 4],
        ])
            ->assertOk()
            ->assertJsonPath('data.attributes.grade_levels', [4, 5])
            ->assertJsonPath('data.attributes.grade_level', 4)
            ->assertJsonPath('data.attributes.course_id', $this->course->id);
    }

    #[Test]
    public function creating_a_group_returns_a_promo_code(): void
    {
        $this->assertNotNull($this->group->promo_code);
        $this->assertSame(8, strlen($this->group->promo_code));

        $this->getJson('/api/v1/portal/school/groups/'.$this->group->id)
            ->assertOk()
            ->assertJsonPath('data.attributes.promo_code', $this->group->promo_code);
    }

    #[Test]
    public function a_student_of_the_school_joins_the_group_with_the_code(): void
    {
        $student = $this->schoolStudent();
        $this->actingAsStudent($student);

        $this->postJson('/api/v1/portal/student/promo-code', ['code' => strtolower($this->group->promo_code)])
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'بارق L1-أ')
            ->assertJsonPath('data.attributes.institution.id', $this->school->id);

        $this->assertTrue($this->group->learners()->whereKey($student->id)->exists());
    }

    #[Test]
    public function an_independent_learner_joins_the_school_and_the_group(): void
    {
        $user = User::factory()->learner()->create();
        $learner = Learner::factory()->adult()->create(['user_id' => $user->id]);
        $this->actingAsStudent($learner);

        $this->postJson('/api/v1/portal/student/promo-code', ['code' => $this->group->promo_code])->assertOk();

        $learner->refresh();
        $this->assertSame($this->school->id, $learner->institution_id);
        $this->assertSame(StudentSource::PromoCode, $learner->source);
        $this->assertTrue($this->group->learners()->whereKey($learner->id)->exists());
    }

    #[Test]
    public function a_wrong_code_an_archived_group_and_another_school_are_refused(): void
    {
        $student = $this->schoolStudent();
        $this->actingAsStudent($student);

        $this->postJson('/api/v1/portal/student/promo-code', ['code' => 'ZZZZZZZZ'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.code', 'PROMO_CODE_INVALID');

        $this->group->update(['archived_at' => now()]);
        $this->postJson('/api/v1/portal/student/promo-code', ['code' => $this->group->promo_code])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'GROUP_ARCHIVED');

        $this->group->update(['archived_at' => null]);
        $other = Institution::factory()->create();
        $outsider = Learner::factory()->student($other)->create(['user_id' => User::factory()->learner()->create()->id]);
        $this->actingAsStudent($outsider);

        $this->postJson('/api/v1/portal/student/promo-code', ['code' => $this->group->promo_code])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'PROMO_CODE_OTHER_SCHOOL');
    }

    private function schoolStudent(): Learner
    {
        return Learner::factory()->student($this->school)->create([
            'user_id' => User::factory()->learner()->create()->id,
        ]);
    }

    private function actingAsStudent(Learner $learner): void
    {
        Sanctum::actingAs($learner->user, ['learner', 'portal:student']);
    }
}
