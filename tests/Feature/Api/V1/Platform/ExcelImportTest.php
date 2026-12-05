<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\ChangeState;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\ExcelImport;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\MediaAsset;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\User;
use App\Services\Import\CourseWorkbook;
use App\Support\Xlsx\XlsxReader;
use App\Support\Xlsx\XlsxWriter;
use Database\Seeders\ContentTypeSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DemoCourseSeeder;
use Database\Seeders\PlatformTeamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExcelImportTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/platform/imports';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(config('kalemon.media.disk'));
        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class, DemoCourseSeeder::class]);
        $this->actingAsEmail('mona@kalemon.app');
    }

    #[Test]
    public function the_template_downloads_as_a_workbook_with_every_sheet(): void
    {
        $response = $this->get(self::BASE.'/template')->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));

        $path = tempnam(sys_get_temp_dir(), 't');
        file_put_contents($path, $response->getContent());
        $sheets = (new XlsxReader)->read($path);

        $this->assertSame(array_column(CourseWorkbook::SHEETS, 0), array_keys($sheets));
        $this->assertSame('code (رمز الوحدة)', $sheets['الوحدات'][0][0]);

        $this->get(self::BASE.'/template?goal=update_course')->assertOk();
    }

    #[Test]
    public function a_new_course_is_created_from_a_workbook_into_a_draft(): void
    {
        $import = $this->upload('create_course', $this->newCourseWorkbook())
            ->assertCreated()
            ->assertJsonPath('data.type', 'excel_imports')
            ->assertJsonPath('data.attributes.status', 'validated')
            ->assertJsonPath('data.attributes.report.ok', true)
            ->assertJsonPath('data.attributes.report.summary.units.added', 2)
            ->assertJsonPath('data.attributes.report.summary.lesson_outcomes.added', 2)
            ->assertJsonPath('data.attributes.file.original_name', 'course.xlsx')
            ->assertJsonMissingPath('data.attributes.report.plan')
            ->json('data.id');

        $this->postJson(self::BASE."/{$import}/apply")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'imported');

        $course = Course::query()->where('code', 'NHW')->firstOrFail();
        $draft = CourseVersion::query()->findOrFail($course->draft_version_id);
        $this->assertSame('excel_import', $draft->source->value);
        $this->assertSame('0.1', $draft->version_number);
        $this->assertSame(['N', 'S'], $course->axes()->orderBy('sort_order')->pluck('code')->all());
        $this->assertSame(2, Unit::query()->inVersion($draft)->count());
        $this->assertSame(3, Lesson::query()->inVersion($draft)->count());
        $this->assertSame('NHW-01-02', Lesson::query()->inVersion($draft)->where('code', 'NHW-01-02')->value('code'));
        $this->assertSame(2, Lesson::query()->inVersion($draft)->where('code', 'NHW-01-02')->value('sort_order'));
        $this->assertSame('B-NHW-01.N', UnitOutcome::query()->inVersion($draft)->orderBy('id')->value('code'));
        $this->assertSame(2, LessonOutcome::query()->inVersion($draft)->count());
        $this->assertTrue(AuditLog::query()->where('action', 'import.applied')->exists());

        $this->postJson(self::BASE."/{$import}/apply")->assertStatus(409)->assertJsonPath('errors.0.code', 'IMPORT_ALREADY_APPLIED');
        $this->deleteJson(self::BASE."/{$import}")->assertStatus(409);
    }

    #[Test]
    public function the_report_points_to_each_bad_cell_and_blocks_the_import(): void
    {
        $book = $this->newCourseWorkbook();
        $book['الوحدات'][] = ['NHW-01', 'G1', 'مكررة', 'N'];
        $book['الوحدات'][] = ['NHW-03', 'G9', 'قسم غير موجود', 'N'];
        $book['الدروس'][] = ['NHW-02-02', 'NHW-02', 'وظيفة خطأ', 'extra'];
        $book['نواتج الدروس'][] = ['NHW-01-01', 2, 'محور بلا ناتج', 'S'];

        $id = $this->upload('create_course', $book)
            ->assertCreated()
            ->assertJsonPath('data.attributes.status', 'failed_validation')
            ->assertJsonPath('data.attributes.report.ok', false)
            ->json('data.id');

        $errors = collect(ExcelImport::query()->findOrFail($id)->validation_report['errors']);
        $this->assertEqualsCanonicalizing([
            ['units', 4, 'code', 'duplicate'],
            ['units', 5, 'division_code', 'unknown_reference'],
            ['lessons', 5, 'function', 'invalid_choice'],
            ['lesson_outcomes', 4, 'feeds', 'no_unit_outcome'],
        ], $errors->map(fn (array $e): array => [$e['sheet'], $e['row'], $e['column'], $e['code']])->all());
        $this->assertSame('الوحدات', $errors->firstWhere('sheet', 'units')['sheet_name']);

        $this->postJson(self::BASE."/{$id}/apply")->assertStatus(409)->assertJsonPath('errors.0.code', 'IMPORT_NOT_VALIDATED');

        $book = $this->newCourseWorkbook();
        unset($book['الوحدات'][0][2]);
        $this->upload('create_course', $book)->assertJsonPath('data.attributes.report.errors.0.code', 'missing_column');
    }

    #[Test]
    public function an_update_adds_and_changes_rows_in_a_new_draft_and_deletes_nothing(): void
    {
        $course = Course::query()->where('code', 'MST')->firstOrFail();
        $published = $course->published_version_id;
        $lessonsBefore = Lesson::query()->inVersion($published)->count();

        $id = $this->upload('update_course', [
            'الوحدات' => [['code', 'division_code', 'title'], ['L1-01', 'L1', 'أصواتٌ وحروفٌ أولى']],
            'الدروس' => [['code', 'unit_code', 'title', 'function'], ['L1-01-04', 'L1-01', 'صَوْتُ «ت»', 'core'], ['L1-01-01', 'L1-01', 'صَوْتُ «م»']],
            'نواتج الدروس' => [['lesson_code', 'number', 'text', 'feeds'], ['L1-01-04', 1, 'يميّز صوت «ت».', 'B-L1-01.L']],
        ], $course)
            ->assertCreated()
            ->assertJsonPath('data.attributes.status', 'validated')
            ->assertJsonPath('data.attributes.report.summary.units.changed', 1)
            ->assertJsonPath('data.attributes.report.summary.lessons.added', 1)
            ->assertJsonPath('data.attributes.report.summary.lessons.unchanged', 1)
            ->json('data.id');

        $this->postJson(self::BASE."/{$id}/apply")->assertOk();

        $course->refresh();
        $this->assertSame($published, $course->published_version_id);
        $draft = $course->draft_version_id;
        $this->assertSame($lessonsBefore + 1, Lesson::query()->inVersion($draft)->count());
        $this->assertSame($lessonsBefore, Lesson::query()->inVersion($published)->count());

        $unit = Unit::query()->inVersion($draft)->where('code', 'L1-01')->firstOrFail();
        $this->assertSame('أصواتٌ وحروفٌ أولى', $unit->title);
        $this->assertSame(ChangeState::Modified, $unit->change_state);
        $this->assertSame(ChangeState::Added, Lesson::query()->inVersion($draft)->where('code', 'L1-01-04')->value('change_state'));
        $this->assertSame(ChangeState::Unchanged, Lesson::query()->inVersion($draft)->where('code', 'L1-01-01')->firstOrFail()->change_state);
        $this->assertSame(4, Lesson::query()->inVersion($draft)->where('code', 'L1-01-04')->value('sort_order'));

        $this->upload('update_course', ['الوحدات' => [['code', 'division_code', 'title'], ['L1-01', 'L2', 'نقل']]], $course)
            ->assertJsonPath('data.attributes.status', 'failed_validation')
            ->assertJsonFragment(['code' => 'draft_exists'])
            ->assertJsonFragment(['code' => 'cannot_move']);
    }

    #[Test]
    public function a_broken_file_is_reported_and_can_be_deleted(): void
    {
        $file = UploadedFile::fake()->createWithContent('broken.xlsx', 'not a zip');

        $id = $this->post(self::BASE, ['goal' => 'create_course', 'file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.attributes.status', 'failed_validation')
            ->assertJsonPath('data.attributes.report.errors.0.code', 'unreadable')
            ->json('data.id');

        $this->deleteJson(self::BASE."/{$id}")->assertNoContent();
        $this->assertSame(0, MediaAsset::query()->where('kind', 'xlsx')->count());

        $this->post(self::BASE, ['goal' => 'update_course', 'file' => UploadedFile::fake()->createWithContent('a.xlsx', 'x')], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/course_id');
    }

    #[Test]
    public function only_the_owner_and_content_editors_use_imports(): void
    {
        $this->actingAsEmail('reem@kalemon.app');

        $this->getJson(self::BASE)->assertForbidden();
        $this->get(self::BASE.'/template', ['Accept' => 'application/json'])->assertForbidden();
    }

    /**
     * @param  array<string, list<list<string|int|null>>>  $sheets
     */
    private function upload(string $goal, array $sheets, ?Course $course = null): TestResponse
    {
        $file = UploadedFile::fake()->createWithContent('course.xlsx', (new XlsxWriter)->build($sheets));

        return $this->post(self::BASE, array_filter(['goal' => $goal, 'course_id' => $course?->id, 'file' => $file]), ['Accept' => 'application/json']);
    }

    /**
     * @return array<string, list<list<string|int|null>>>
     */
    private function newCourseWorkbook(): array
    {
        return [
            'الكورس' => [['name (الاسم)', 'code', 'division_type', 'category', 'content_language'], ['النحو الميسّر', 'nhw', 'stages', 'adults', 'العربية']],
            'المحاور' => [['code', 'name', 'color'], ['N', 'النحو', '#123456'], ['S', 'الصرف', null]],
            'الأقسام' => [['code', 'name', 'order'], ['G1', 'المرحلة الأولى', 1], ['G2', 'المرحلة الثانية', 2]],
            'الوحدات' => [['code', 'division_code', 'title', 'dominant_axis'], ['NHW-01', 'G1', 'الجملة الاسمية', 'N'], ['NHW-02', 'G2', 'الجملة الفعلية', 'S']],
            'نواتج الوحدات' => [['unit_code', 'axis', 'text'], ['NHW-01', 'N', 'يميّز المبتدأ والخبر.'], ['NHW-02', 'S', 'يصرّف الفعل الماضي.']],
            'الدروس' => [['code', 'unit_code', 'title', 'function'], ['NHW-01-01', 'NHW-01', 'المبتدأ', 'core'], ['NHW-01-02', 'NHW-01', 'الخبر', null], ['NHW-02-01', 'NHW-02', 'الفعل الماضي', 'enrichment']],
            'نواتج الدروس' => [['lesson_code', 'number', 'text', 'feeds'], ['NHW-01-01', 1, 'يحدّد المبتدأ.', 'N'], ['NHW-02-01', 1, 'يصرّف «كتب».', 'S']],
        ];
    }

    private function actingAsEmail(string $email): void
    {
        Sanctum::actingAs(User::query()->where('email', $email)->firstOrFail(), ['platform']);
    }
}
