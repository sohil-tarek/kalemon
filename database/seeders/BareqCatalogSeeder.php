<?php

namespace Database\Seeders;

use App\Enums\ActiveStatus;
use App\Enums\ChangeState;
use App\Enums\ContentStatus;
use App\Enums\CourseCategory;
use App\Enums\CourseStatus;
use App\Enums\DivisionType;
use App\Enums\LessonFunction;
use App\Enums\PlatformRole;
use App\Enums\UserType;
use App\Enums\VersionSource;
use App\Enums\VersionStatus;
use App\Models\Axis;
use App\Models\Brand;
use App\Models\ContentType;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Lesson;
use App\Models\LessonElement;
use App\Models\Unit;
use App\Models\User;
use App\Services\CourseVersionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The Bareq level catalog (4 levels, 23 units, 115 lessons) as its own course.
 *
 * Activity elements are not imported: the export has titles only. Cover images are
 * not stored, because the source files point at a private S3 bucket.
 */
class BareqCatalogSeeder extends Seeder
{
    public const COURSE_CODE = 'BQ';

    public function run(): void
    {
        $existing = Course::query()->where('code', self::COURSE_CODE)->first();

        if ($existing !== null) {
            $this->report($existing);

            return;
        }

        $owner = $this->author();

        if ($owner === null) {
            $this->command?->warn('No platform user exists yet, so the catalog was not loaded.');

            return;
        }

        $path = database_path('seeders/data/bareq-catalog.json');
        $catalog = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $levels = is_array($catalog) ? ($catalog['levels'] ?? null) : null;

        if (! is_array($levels) || $levels === []) {
            $this->command?->warn('The Bareq catalog file is missing or empty.');

            return;
        }

        $course = DB::transaction(function () use ($owner, $levels): Course {
            $brand = Brand::query()->firstOrCreate(['code' => 'B'], ['name' => 'بارق']);
            $course = Course::query()->create([
                'brand_id' => $brand->id,
                'code' => self::COURSE_CODE,
                'name' => 'منهج بارق',
                'description' => 'المستويات الأربعة من منهج بارق، بالوحدات والدروس، بلا عناصر الأنشطة.',
                'category' => CourseCategory::AllAges,
                'content_language' => 'arabic_with_learner_language_support',
                'division_type' => DivisionType::Levels,
                'status' => CourseStatus::Available,
                'visible_to_all_schools' => true,
                'created_by' => $owner->id,
            ]);

            $this->axes($course);
            $version = CourseVersion::query()->create([
                'course_id' => $course->id,
                'version_number' => '1.0',
                'status' => VersionStatus::Published,
                'source' => VersionSource::Manual,
                'change_summary' => 'فهرس المستويات والوحدات والدروس',
                'published_by' => $owner->id,
                'published_at' => now(),
                'created_by' => $owner->id,
            ]);

            foreach (array_values($levels) as $index => $level) {
                $levelNumber = $index + 1;
                $division = Division::query()->create([
                    'course_version_id' => $version->id,
                    'status' => ContentStatus::Published,
                    'code' => 'L'.$levelNumber,
                    'name' => $level['title'],
                    'sort_order' => $levelNumber,
                    'is_visible_to_students' => true,
                ]);

                foreach ($level['units'] as $unitRow) {
                    $unit = Unit::query()->create([
                        'course_version_id' => $version->id,
                        'status' => ContentStatus::Published,
                        'change_state' => ChangeState::Unchanged,
                        'division_id' => $division->id,
                        'code' => sprintf('L%d-%02d', $levelNumber, $unitRow['order']),
                        'title' => $unitRow['title'],
                        'sort_order' => $unitRow['order'],
                        'introduced_in_version_id' => $version->id,
                    ]);

                    foreach ($unitRow['lessons'] as $lessonRow) {
                        Lesson::query()->create([
                            'course_version_id' => $version->id,
                            'status' => ContentStatus::Published,
                            'change_state' => ChangeState::Unchanged,
                            'unit_id' => $unit->id,
                            'code' => sprintf('L%d-%02d-%02d', $levelNumber, $unitRow['order'], $lessonRow['order']),
                            'title' => $lessonRow['title'],
                            'function' => LessonFunction::Core,
                            'sort_order' => $lessonRow['order'],
                        ]);
                    }
                }
            }

            $course->update(['published_version_id' => $version->id]);
            $course->contentTypes()->sync(ContentType::query()->where('is_core', true)->pluck('id'));

            return $course;
        });

        app(CourseVersionService::class)->startDraft($course->fresh(), 'نسخة للمراجعة');
        $this->report($course->fresh());
    }

    /**
     * The configured owner when that account exists. Production can use a different
     * OWNER_EMAIL than the account that was actually created, so any platform user will do.
     */
    private function author(): ?User
    {
        $configured = User::query()->where('email', config('kalemon.owner.email'))->first();

        if ($configured !== null) {
            return $configured;
        }

        return User::query()->where('platform_role', PlatformRole::Owner)->first()
            ?? User::query()->where('type', UserType::Platform)->orderBy('id')->first();
    }

    private function axes(Course $course): void
    {
        $axes = [
            ['L', 'الاستماع', '#2563EB'], ['P', 'النطق', '#DB2777'], ['R', 'القراءة', '#059669'],
            ['W', 'الكتابة', '#D97706'], ['I', 'التفاعل', '#7C3AED'], ['T', 'التذوّق', '#0891B2'],
        ];

        foreach ($axes as $i => [$code, $name, $color]) {
            Axis::query()->create([
                'course_id' => $course->id,
                'code' => $code,
                'name' => $name,
                'color' => $color,
                'sort_order' => $i + 1,
                'status' => ActiveStatus::Active,
            ]);
        }
    }

    private function report(Course $course): void
    {
        $versionId = $course->published_version_id;
        $divisions = Division::query()->where('course_version_id', $versionId)->count();
        $units = Unit::query()->where('course_version_id', $versionId)->count();
        $lessons = Lesson::query()->where('course_version_id', $versionId)->count();
        $elements = LessonElement::query()->where('course_version_id', $versionId)->count();

        $this->command?->info("Course {$course->id}: {$course->name} ({$course->code})");
        $this->command?->line("  {$divisions} levels, {$units} units, {$lessons} lessons, {$elements} elements");
        $this->command?->line("  GET /api/v1/platform/courses/{$course->id}/versions/published/divisions");
    }
}
