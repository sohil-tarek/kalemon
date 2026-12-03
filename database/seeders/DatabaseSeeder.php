<?php

namespace Database\Seeders;

use App\Models\Course;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Reference data (countries, core content types, the platform owner) is seeded everywhere
     * and is safe to run again. Demo data from the admin prototype is seeded in local and
     * testing, or anywhere SEED_DEMO_DATA=true, and is skipped once it exists, so the whole
     * seeder is safe to run on every deploy.
     */
    public function run(): void
    {
        $this->call([
            CountrySeeder::class,
            PlatformTeamSeeder::class,
            ContentTypeSeeder::class,
        ]);

        if (self::shouldSeedDemoData() && ! Course::query()->where('code', 'MST')->exists()) {
            $this->call([
                DemoCourseSeeder::class,
                DemoInstitutionSeeder::class,
                DemoLearnerSeeder::class,
            ]);
        }
    }

    public static function shouldSeedDemoData(): bool
    {
        return app()->environment(['local', 'testing']) || config('kalemon.seed_demo_data');
    }
}
