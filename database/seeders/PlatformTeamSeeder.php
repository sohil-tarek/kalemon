<?php

namespace Database\Seeders;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\User;
use Illuminate\Database\Seeder;

class PlatformTeamSeeder extends Seeder
{
    /**
     * The platform owner everywhere; the rest of the team only in local / testing.
     * Local password for every seeded account: "password".
     */
    public function run(): void
    {
        $team = [['سارة', 'sara@kalemon.app', PlatformRole::Owner]];

        if (app()->environment(['local', 'testing'])) {
            $team[] = ['منى', 'mona@kalemon.app', PlatformRole::CentralContentEditor];
            $team[] = ['خالد', 'khaled@kalemon.app', PlatformRole::TechnicalSupport];
            $team[] = ['ريم', 'reem@kalemon.app', PlatformRole::PlatformAnalytics];
        }

        foreach ($team as [$name, $email, $role]) {
            User::query()->updateOrCreate(['email' => $email], [
                'type' => UserType::Platform,
                'name' => $name,
                'platform_role' => $role,
                'status' => UserStatus::Active,
                'password' => 'password',
                'locale' => 'ar',
            ]);
        }
    }
}
