<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Models\Course;
use App\Models\Institution;
use App\Models\InstitutionMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SchoolCourseTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function school_id_returns_only_the_courses_that_school_has_switched_on(): void
    {
        $school = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $school->id]);
        $on = Course::factory()->create(['name' => 'بارق']);
        $off = Course::factory()->create(['name' => 'نور']);
        Course::factory()->create(['name' => 'حكايات']);
        $school->courses()->attach($on->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $school->courses()->attach($off->id, ['is_enabled' => false, 'disabled_at' => now()]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/courses')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $on->id);

        $this->getJson('/api/v1/portal/school/courses?school_id='.$school->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.name', 'بارق');

        $this->getJson('/api/v1/portal/school/courses?school_id=999999')
            ->assertUnprocessable();
    }

    #[Test]
    public function school_id_of_another_school_is_refused(): void
    {
        $school = Institution::factory()->create();
        $other = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $school->id]);
        $course = Course::factory()->create(['name' => 'بارق']);
        $other->courses()->attach($course->id, ['is_enabled' => true, 'enabled_at' => now()]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/courses?school_id='.$other->id)
            ->assertForbidden();
    }

    #[Test]
    public function an_admin_of_two_schools_can_ask_for_the_other_school_by_school_id(): void
    {
        $first = Institution::factory()->create();
        $second = Institution::factory()->create();
        $admin = InstitutionMember::factory()->admin()->create(['institution_id' => $first->id]);
        InstitutionMember::factory()->admin()->create(['institution_id' => $second->id, 'user_id' => $admin->user_id]);
        $firstCourse = Course::factory()->create(['name' => 'بارق']);
        $secondCourse = Course::factory()->create(['name' => 'نور']);
        $first->courses()->attach($firstCourse->id, ['is_enabled' => true, 'enabled_at' => now()]);
        $second->courses()->attach($secondCourse->id, ['is_enabled' => true, 'enabled_at' => now()]);

        Sanctum::actingAs($admin->user, ['school', 'portal:school_admin']);

        $this->getJson('/api/v1/portal/school/courses')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $firstCourse->id);

        $this->getJson('/api/v1/portal/school/courses?school_id='.$second->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $secondCourse->id);
    }
}
