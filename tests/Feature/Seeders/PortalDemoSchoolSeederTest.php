<?php

namespace Tests\Feature\Seeders;

use App\Models\Institution;
use App\Models\User;
use Database\Seeders\CountrySeeder;
use Database\Seeders\PortalDemoSchoolSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PortalDemoSchoolSeederTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function every_demo_account_logs_in_to_the_portal_with_its_role(): void
    {
        config(['kalemon.portal_demo.password' => 'Demo2026pass']);
        $this->seed(CountrySeeder::class);
        $this->seed(PortalDemoSchoolSeeder::class);
        $this->seed(PortalDemoSchoolSeeder::class); // safe to run again

        $this->assertSame(1, Institution::query()->where('name', PortalDemoSchoolSeeder::SCHOOL_NAME)->count());

        foreach (PortalDemoSchoolSeeder::EMAILS as $role => $email) {
            $this->postJson('/api/v1/portal/auth/login', ['email' => $email, 'password' => 'Demo2026pass', 'role' => $role])
                ->assertOk()
                ->assertJsonPath('meta.role', $role);
        }

        $this->postJson('/api/v1/portal/auth/login', ['email' => PortalDemoSchoolSeeder::EMAILS['guardian'], 'password' => 'Demo2026pass', 'role' => 'guardian'])
            ->assertJsonCount(2, 'meta.roles.0.children');
    }

    #[Test]
    public function a_server_without_the_password_seeds_nothing(): void
    {
        config(['kalemon.portal_demo.password' => null]);
        $this->app['env'] = 'production';

        $this->seed(PortalDemoSchoolSeeder::class);

        $this->assertSame(0, User::query()->count());
    }
}
