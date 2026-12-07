<?php

namespace App\Actions\Courses;

use App\Enums\ActiveStatus;
use App\Enums\AuditCategory;
use App\Enums\ContentStatus;
use App\Enums\CourseStatus;
use App\Enums\DivisionType;
use App\Enums\VersionSource;
use App\Enums\VersionStatus;
use App\Models\Brand;
use App\Models\ContentType;
use App\Models\Course;
use App\Models\Division;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * The "New course" wizard (4 steps) in one transaction: the course, its first draft version
 * 0.1 with its divisions, its axes, and the content types it may use (rule 10).
 */
class CreateCourse
{
    /**
     * The six standard axes, used when the wizard sends none.
     *
     * @var list<array{code: string, name: string, color: string}>
     */
    public const DEFAULT_AXES = [
        ['code' => 'L', 'name' => 'الاستماع', 'color' => '#2563EB'],
        ['code' => 'P', 'name' => 'النطق', 'color' => '#DB2777'],
        ['code' => 'R', 'name' => 'القراءة', 'color' => '#059669'],
        ['code' => 'W', 'name' => 'الكتابة', 'color' => '#D97706'],
        ['code' => 'I', 'name' => 'التفاعل', 'color' => '#7C3AED'],
        ['code' => 'T', 'name' => 'التذوّق', 'color' => '#0891B2'],
    ];

    /**
     * @param  array{brand_id?: int|null, name: string, code: string, description?: string|null, category: string,
     *     content_language: string, division_type: DivisionType, division_count?: int|null,
     *     divisions?: list<array{code: string, name: string}>|null, axes?: list<array{code: string, name: string, color?: string|null}>|null,
     *     content_type_ids?: list<int>|null}  $data
     */
    public function handle(array $data): Course
    {
        return DB::transaction(function () use ($data): Course {
            $userId = request()->user()?->getKey();

            $course = Course::query()->create([
                'brand_id' => $data['brand_id'] ?? Brand::query()->orderBy('id')->value('id') ?? Brand::query()->create(['name' => 'بارق', 'code' => 'B'])->id,
                'name' => $data['name'],
                'code' => strtoupper($data['code']),
                'description' => $data['description'] ?? null,
                'category' => $data['category'],
                'content_language' => $data['content_language'],
                'division_type' => $data['division_type'],
                'status' => CourseStatus::UnderConstruction,
                'visible_to_all_schools' => false,
                'created_by' => $userId,
            ]);

            $draft = $course->versions()->create([
                'version_number' => '0.1',
                'status' => VersionStatus::Draft,
                'source' => VersionSource::Manual,
                'created_by' => $userId,
            ]);
            $course->update(['draft_version_id' => $draft->id]);

            $divisions = $data['divisions'] ?? self::defaultDivisions($data['division_type'], (int) ($data['division_count'] ?? 0));

            foreach (array_values($divisions) as $i => $division) {
                Division::query()->create([
                    'course_version_id' => $draft->id,
                    'status' => ContentStatus::Draft,
                    'code' => $division['code'],
                    'name' => $division['name'],
                    'sort_order' => $i + 1,
                    'is_visible_to_students' => false,
                ]);
            }

            foreach (array_values($data['axes'] ?? self::DEFAULT_AXES) as $i => $axis) {
                $course->axes()->create([
                    'code' => strtoupper($axis['code']),
                    'name' => $axis['name'],
                    'color' => $axis['color'] ?? null,
                    'sort_order' => $i + 1,
                    'status' => ActiveStatus::Active,
                ]);
            }

            // No list given: every active content type is allowed for the course.
            $course->contentTypes()->sync($data['content_type_ids']
                ?? ContentType::query()->where('status', ActiveStatus::Active)->pluck('id')->all());

            Audit::record('course.created', AuditCategory::Content, $course, $course->name, [
                'code' => $course->code,
                'divisions' => count($divisions),
            ]);

            return $course;
        });
    }

    /**
     * Division codes and names generated from the division type (L1…, KG1/KG2/G1…, S1…, C1…).
     *
     * @return list<array{code: string, name: string}>
     */
    public static function defaultDivisions(DivisionType $type, int $count): array
    {
        $ordinals = ['الأول', 'الثاني', 'الثالث', 'الرابع', 'الخامس', 'السادس', 'السابع', 'الثامن', 'التاسع', 'العاشر'];

        return match ($type) {
            DivisionType::Levels => array_map(fn (int $n): array => [
                'code' => "L{$n}",
                'name' => 'المستوى '.($ordinals[$n - 1] ?? $n),
            ], range(1, max(1, $count))),
            DivisionType::Grades => $count === 14
                ? [['code' => 'KG1', 'name' => 'الروضة الأولى'], ['code' => 'KG2', 'name' => 'الروضة الثانية'],
                    ...array_map(fn (int $n): array => ['code' => "G{$n}", 'name' => "الصف {$n}"], range(1, 12))]
                : array_map(fn (int $n): array => ['code' => "G{$n}", 'name' => "الصف {$n}"], range(1, max(1, $count))),
            DivisionType::Stages => array_map(fn (int $n): array => ['code' => "S{$n}", 'name' => "المرحلة {$n}"], range(1, max(1, $count))),
            DivisionType::Custom => array_map(fn (int $n): array => ['code' => "C{$n}", 'name' => "القسم {$n}"], range(1, max(1, $count))),
        };
    }
}
