<?php

namespace Database\Seeders;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class PlatformTeamSeeder extends Seeder
{
    /**
     * The platform owner everywhere (from config/kalemon.php `owner`), plus demo team members
     * when demo data is seeded. Existing accounts are never overwritten, so this is safe to re-run.
     */
    public function run(): void
    {
        $this->createOwner();

        if (! DatabaseSeeder::shouldSeedDemoData()) {
            return;
        }

        foreach ([
            ['منى', 'mona@kalemon.app', PlatformRole::CentralContentEditor],
            ['خالد', 'khaled@kalemon.app', PlatformRole::TechnicalSupport],
            ['ريم', 'reem@kalemon.app', PlatformRole::PlatformAnalytics],
        ] as [$name, $email, $role]) {
            User::query()->firstOrCreate(['email' => $email], [
                'type' => UserType::Platform,
                'name' => $name,
                'platform_role' => $role,
                'status' => UserStatus::Active,
                'password' => 'password',
                'locale' => 'ar',
            ]);
        }
    }

    private function createOwner(): void
    {
        $owner = config('kalemon.owner');

        if (User::query()->where('email', $owner['email'])->exists()) {
            return;
        }

        $password = $owner['password'] ?? (app()->environment(['local', 'testing']) ? 'password' : Str::password(20));

        User::query()->create([
            'type' => UserType::Platform,
            'name' => $owner['name'],
            'email' => $owner['email'],
            'platform_role' => PlatformRole::Owner,
            'status' => UserStatus::Active,
            'password' => $password,
            'locale' => 'ar',
        ]);

        if ($owner['password'] === null && ! app()->environment(['local', 'testing'])) {
            $this->command?->warn("Owner account {$owner['email']} created with password: {$password}");
            $this->command?->warn('Save it now — it will not be shown again. Log in and change it.');
        }
    }
}
