<?php

namespace Tests\Feature\Database;

use App\Models\Course;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    }

    /**
     * Calls the seeder directly: `db:seed` asks for confirmation when the environment is production.
     */
    private function runSeeder(): void
    {
        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();
    }
}
