<?php

namespace Tests\Feature\Database;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Institution;
use App\Models\Learner;
use App\Models\LessonElement;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProductionSeedTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function production_seeds_only_reference_data_and_never_a_known_owner_password(): void
    {
        $this->app['env'] = 'production';
        config(['kalemon.owner.email' => 'owner@example.com', 'kalemon.owner.password' => null]);

        $this->runSeeder();

        $owner = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $this->assertFalse(Hash::check('password', $owner->password));
        $this->assertSame(1, User::query()->count());
        $this->assertSame(0, Course::query()->count());
    }

    #[Test]
    public function seeding_again_does_not_reset_the_owner_password(): void
    {
        $this->app['env'] = 'production';
        config(['kalemon.owner.email' => 'owner@example.com', 'kalemon.owner.password' => 'FirstPassword1']);
        $this->runSeeder();

        User::query()->where('email', 'owner@example.com')->firstOrFail()->update(['password' => 'ChangedLater1']);
        $this->runSeeder();

        $this->assertTrue(Hash::check('ChangedLater1', User::query()->where('email', 'owner@example.com')->value('password')));
    }

    #[Test]
    public function demo_data_can_be_switched_on_for_a_server(): void
    {
        $this->app['env'] = 'production';
        config(['kalemon.seed_demo_data' => true, 'kalemon.owner.password' => 'Secret123']);

        $this->runSeeder();

        $this->assertSame(3, Course::query()->count());
        $this->assertTrue(User::query()->where('email', 'mona@kalemon.app')->exists());

        $this->runSeeder();
        $this->assertSame(3, Course::query()->count(), 'Seeding again must not duplicate the demo data.');
        $this->assertSame(16, LessonElement::query()->count());
    }

    #[Test]
    public function an_already_seeded_course_picks_up_the_bareq_sample_lesson_once(): void
    {
        $this->app['env'] = 'production';
        config(['kalemon.seed_demo_data' => true, 'kalemon.owner.password' => 'Secret123']);
        $this->runSeeder();

        LessonElement::query()->delete();

        $this->runSeeder();
        $this->assertSame(16, LessonElement::query()->count());

        $this->runSeeder();
        $this->assertSame(16, LessonElement::query()->count());
    }

    #[Test]
    public function seeders_never_use_factories_or_faker(): void
    {
        foreach (glob(database_path('seeders').'/{,*/}*.php', GLOB_BRACE) as $file) {
            // Local list sample only. DatabaseSeeder never calls it; production has no Faker.
            if (basename($file) === 'FakeSchoolListsSeeder.php') {
                continue;
            }

            $code = (string) file_get_contents($file);

            $this->assertStringNotContainsString('::factory(', $code, basename($file).' uses a factory (needs Faker, which production does not install).');
            $this->assertDoesNotMatchRegularExpression('/\bfake\(/', $code, basename($file).' calls fake().');
        }
    }

    #[Test]
    public function a_demo_seed_that_stopped_halfway_is_completed_by_the_next_run(): void
    {
        $this->app['env'] = 'production';
        config(['kalemon.seed_demo_data' => true, 'kalemon.owner.password' => 'Secret123']);
        $this->runSeeder();

        $completeCounts = [Learner::query()->count(), Institution::query()->count(), Enrollment::query()->count()];

        // Simulate the crash seen on Render: schools exist, but their students and the independent learners do not.
        Enrollment::query()->delete();
        DB::table('learner_group_learner')->delete();
        Learner::query()->delete();

        $this->runSeeder();
        $this->assertSame($completeCounts, [Learner::query()->count(), Institution::query()->count(), Enrollment::query()->count()]);

        $this->runSeeder();
        $this->assertSame($completeCounts, [Learner::query()->count(), Institution::query()->count(), Enrollment::query()->count()]);
    }

    /**
     * Calls the seeder directly: `db:seed` asks for confirmation when the environment is production.
     */
    private function runSeeder(): void
    {
        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();
    }
}
