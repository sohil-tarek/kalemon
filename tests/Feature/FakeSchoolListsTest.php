<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Institution;
use App\Models\Learner;
use App\Models\LearnerGroup;
use App\Models\LessonElement;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PortalDemoSchoolSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FakeSchoolListsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_does_nothing_before_the_demo_school_exists(): void
    {
        $this->artisan('kalemon:fake-school-lists')->assertSuccessful();
        $this->assertSame(0, Learner::query()->count());
    }

    #[Test]
    public function it_fills_the_school_lists_without_touching_the_bareq_lesson(): void
    {
        $this->seed(DatabaseSeeder::class);

        $elements = LessonElement::query()->count();
        $courses = Course::query()->count();
        $schools = Institution::query()->count();
        $bareq = LessonElement::query()->where('title', 'تَهَيَّأ لِلدَّرْسِ')->count();

        $this->artisan('kalemon:fake-school-lists')->assertSuccessful();
        $this->artisan('kalemon:fake-school-lists')->assertSuccessful();

        $school = Institution::query()->where('name', PortalDemoSchoolSeeder::SCHOOL_NAME)->firstOrFail();

        $this->assertSame(25, User::query()->where('email', 'like', 'student%@lists.demo-school.kalemon.app')->count());
        $this->assertSame(25, User::query()->where('email', 'like', 'teacher%@lists.demo-school.kalemon.app')->count());
        $this->assertSame(25, User::query()->where('email', 'like', 'staff%@lists.demo-school.kalemon.app')->count());
        $this->assertSame(25, User::query()->where('email', 'like', 'parent%@lists.demo-school.kalemon.app')->count());
        $this->assertSame(25, LearnerGroup::query()->where('institution_id', $school->id)->where('name', 'like', 'مجموعة تجريبية %')->count());
        $this->assertGreaterThanOrEqual(21, Learner::query()->where('institution_id', $school->id)->count());

        $this->assertTrue(User::query()->where('email', PortalDemoSchoolSeeder::EMAILS['student'])->exists());
        $this->assertSame($elements, LessonElement::query()->count());
        $this->assertSame($bareq, LessonElement::query()->where('title', 'تَهَيَّأ لِلدَّرْسِ')->count());
        $this->assertSame($courses, Course::query()->count());
        $this->assertSame($schools, Institution::query()->count());
    }
}
