<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * Reference data (countries, core content types, the platform owner) is seeded everywhere.
     * Demo data from the admin prototype is only seeded in local and testing environments.
     */
    public function run(): void
    {
        $this->call([
            CountrySeeder::class,
            PlatformTeamSeeder::class,
            ContentTypeSeeder::class,
        ]);

        if (app()->environment(['local', 'testing'])) {
            $this->call([
                DemoCourseSeeder::class,
                DemoInstitutionSeeder::class,
                DemoLearnerSeeder::class,
            ]);
        }
    }
}
