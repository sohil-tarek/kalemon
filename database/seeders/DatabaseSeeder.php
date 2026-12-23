<?php

namespace Database\Seeders;

use App\Models\Course;
use App\Models\Institution;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Reference data (countries, core content types, the platform owner) is seeded everywhere
     * and is safe to run again. Demo data from the admin prototype is seeded in local and
     * testing, or anywhere SEED_DEMO_DATA=true. Every part is safe to run on every deploy, and
     * none of it uses factories or Faker (dev-only packages that are not installed in production).
     */
    public function run(): void
    {
        $this->call([
            CountrySeeder::class,
            PlatformTeamSeeder::class,
            ContentTypeSeeder::class,
        ]);

        if (self::shouldSeedDemoData()) {
            $this->seedDemoData();
        } elseif (Course::query()->where('code', 'MST')->exists()) {
            DB::transaction(fn () => $this->call(BareqSampleLessonSeeder::class));
        }

        // The school-portal demo school (after the demo courses, so it gets them): on a server
        // only with PORTAL_DEMO_PASSWORD. The list sample needs that school and does not use Faker.
        $this->call(PortalDemoSchoolSeeder::class);

        if (Institution::query()->where('name', PortalDemoSchoolSeeder::SCHOOL_NAME)->exists()) {
            DB::transaction(fn () => $this->call(FakeSchoolListsSeeder::class));
        }
    }

    private function seedDemoData(): void
    {

        // Each demo seeder runs in its own transaction: a failure leaves no half-written rows.
        // The course seeder runs once; the other two only fill in what is missing.
        if (! Course::query()->where('code', 'MST')->exists()) {
            DB::transaction(fn () => $this->call(DemoCourseSeeder::class));
        }

        // Fills «صَوْتُ م» on databases seeded before the Bareq sample lesson existed.
        DB::transaction(fn () => $this->call(BareqSampleLessonSeeder::class));

        DB::transaction(fn () => $this->call(DemoInstitutionSeeder::class));
        DB::transaction(fn () => $this->call(DemoLearnerSeeder::class));
    }

    public static function shouldSeedDemoData(): bool
    {
        return app()->environment(['local', 'testing']) || config('kalemon.seed_demo_data');
    }
}
