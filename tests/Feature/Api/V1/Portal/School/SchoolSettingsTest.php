<?php

namespace Tests\Feature\Api\V1\Portal\School;

use App\Enums\InstitutionRole;
use App\Models\AuditLog;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\ReportSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SchoolSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Institution $school;

    private InstitutionMember $principal;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->school = Institution::factory()->create([
            'name' => 'مدرسة الرواد الدولية',
            'timezone' => 'Asia/Dubai',
            'student_seats' => 500,
            'teacher_seats' => 20,
        ]);
        $this->principal = InstitutionMember::factory()->admin()->create(['institution_id' => $this->school->id]);
        $this->withHeader('Accept-Language', 'ar');
        Sanctum::actingAs($this->principal->user, ['school', 'portal:school_admin']);
    }

    #[Test]
    public function the_page_is_filled_from_one_call(): void
    {
        $this->school->update(['student_seats' => 0]);

        $this->getJson('/api/v1/portal/school/settings')
            ->assertOk()
            ->assertJsonPath('data.identity.nameAr', 'مدرسة الرواد الدولية')
            ->assertJsonPath('data.identity.email', $this->principal->user->email)
            ->assertJsonPath('data.identity.emailEditable', false)
            ->assertJsonPath('data.identity.timezone.value', 'Asia/Dubai')
            ->assertJsonPath('data.identity.timezone.label', 'دبي (UTC+4)')
            ->assertJsonPath('data.identity.logo.initial', 'م')
            ->assertJsonPath('data.identity.logo.url', null)
            ->assertJsonPath('data.seats.students.limit', 0)
            ->assertJsonPath('data.seats.students.atLimit', true)
            ->assertJsonPath('data.seats.teachers.limit', 20)
            ->assertJsonPath('data.permissions.canEdit', true);

        $this->getJson('/api/v1/portal/school/settings/timezones')
            ->assertOk()
            ->assertJsonPath('data.0.value', 'Asia/Kuala_Lumpur')
            ->assertJsonPath('data.0.utcOffset', '+08:00')
            ->assertJsonPath('data.2.value', 'Africa/Cairo');

        $this->getJson('/api/v1/portal/school/settings/seats')
            ->assertOk()
            ->assertJsonPath('data.students.used', 0)
            ->assertJsonPath('data.teachers.used', 0);
    }

    #[Test]
    public function the_arabic_name_is_required_and_the_english_name_stays_latin(): void
    {
        $this->patchJson('/api/v1/portal/school/settings', ['nameAr' => '  '])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/nameAr');

        $this->patchJson('/api/v1/portal/school/settings', ['nameAr' => 'أ'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/nameAr');

        $this->patchJson('/api/v1/portal/school/settings', ['nameAr' => 'Al Rowad'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.detail', 'اسم المدرسة بالعربية لازم يحتوي على حروف عربية.');

        $this->patchJson('/api/v1/portal/school/settings', ['nameEn' => 'مدرسة الرواد'])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/nameEn');

        $this->patchJson('/api/v1/portal/school/settings', [
            'nameAr' => '  الرواد الدولية  ',
            'nameEn' => 'Al-Rowad International School',
        ])->assertOk()
            ->assertJsonPath('data.nameAr', 'الرواد الدولية')
            ->assertJsonPath('data.nameEn', 'Al-Rowad International School');

        $this->assertSame('الرواد الدولية', $this->school->refresh()->name);
    }

    #[Test]
    public function the_email_cannot_be_changed_and_the_school_comes_from_the_session(): void
    {
        $other = Institution::factory()->create(['name' => 'مدرسة أخرى']);

        $this->patchJson('/api/v1/portal/school/settings', ['email' => 'other@example.com'])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.code', 'EMAIL_NOT_EDITABLE')
            ->assertJsonPath('errors.0.detail', 'يُحدّد عند إنشاء المدرسة في لوحة المنصة، ولا يُعدّل من هنا.')
            ->assertJsonPath('meta.field', 'email');

        $this->patchJson('/api/v1/portal/school/settings', [
            'nameAr' => 'مدرسة الرواد',
            'institutionId' => $other->id,
            'seats' => ['students' => ['limit' => 1]],
        ])->assertOk();

        $this->assertSame('مدرسة الرواد', $this->school->refresh()->name);
        $this->assertSame(500, $this->school->student_seats);
        $this->assertSame('مدرسة أخرى', $other->refresh()->name);
    }

    #[Test]
    public function changing_the_timezone_reschedules_reports_and_is_audited(): void
    {
        $this->school->update(['certificate_template' => ['school_display_name' => 'مدرسة الرواد الدولية']]);
        $schedule = ReportSchedule::query()->create([
            'institution_id' => $this->school->id,
            'report_id' => 'R-30',
            'frequency' => 'monthly',
            'format' => 'pdf',
            'send_time' => '07:00',
            'recipient_ids' => [],
            'filters' => [],
            'status' => ReportSchedule::ACTIVE,
            'next_run_at' => now()->addYear(),
        ]);
        $previous = $schedule->next_run_at?->toIso8601String();

        $this->patchJson('/api/v1/portal/school/settings', [
            'timezone' => 'Pacific/Auckland',
        ])->assertStatus(422)->assertJsonPath('errors.0.source.pointer', '/timezone');

        $this->patchJson('/api/v1/portal/school/settings', [
            'nameAr' => 'مدرسة الرواد الدولية',
            'timezone' => 'Asia/Riyadh',
        ])->assertOk()
            ->assertJsonPath('data.timezone.value', 'Asia/Riyadh')
            ->assertJsonPath('data.timezone.utcOffset', '+03:00')
            ->assertJsonPath('data.settingsVersion', 1);

        $this->assertNotSame($previous, $schedule->refresh()->next_run_at?->toIso8601String());
        $this->assertSame('مدرسة الرواد الدولية', $this->school->refresh()->certificate_template['school_display_name']);

        $audit = AuditLog::query()->where('action', 'school.settings_updated')->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->principal->user_id, $audit->actor_id);
        $this->assertSame('timezone', $audit->metadata['changes'][0]['field']);
        $this->assertSame('Asia/Dubai', $audit->metadata['changes'][0]['old']);
        $this->assertSame('Asia/Riyadh', $audit->metadata['changes'][0]['new']);
    }

    #[Test]
    public function only_someone_with_school_settings_may_edit(): void
    {
        $coordinator = InstitutionMember::factory()->create([
            'institution_id' => $this->school->id,
            'role' => InstitutionRole::Coordinator,
            'delegated_permissions' => [],
        ]);
        Sanctum::actingAs($coordinator->user, ['school', 'portal:staff']);

        $this->getJson('/api/v1/portal/school/settings')
            ->assertOk()
            ->assertJsonPath('data.permissions.canEdit', false);

        $this->patchJson('/api/v1/portal/school/settings', ['nameAr' => 'اسم جديد'])->assertForbidden();
        $this->post('/api/v1/portal/school/settings/logo', ['file' => $this->png()])->assertForbidden();
        $this->deleteJson('/api/v1/portal/school/settings/logo')->assertForbidden();

        $coordinator->update(['delegated_permissions' => ['school.settings']]);
        Sanctum::actingAs($coordinator->user, ['school', 'portal:staff']);

        $this->patchJson('/api/v1/portal/school/settings', ['nameEn' => 'Rowad'])
            ->assertOk()
            ->assertJsonPath('data.nameEn', 'Rowad');
    }

    #[Test]
    public function the_logo_must_be_a_square_png_or_a_sanitized_svg(): void
    {
        $this->post('/api/v1/portal/school/settings/logo', [
            'file' => UploadedFile::fake()->createWithContent('logo.jpg', 'not-an-image'),
        ])->assertStatus(415)->assertJsonPath('errors.0.code', 'UNSUPPORTED_LOGO_FORMAT');

        $this->post('/api/v1/portal/school/settings/logo', [
            'file' => UploadedFile::fake()->create('logo.png', 1100, 'image/png'),
        ])->assertStatus(413)->assertJsonPath('errors.0.code', 'LOGO_TOO_LARGE');

        $this->post('/api/v1/portal/school/settings/logo', [
            'file' => $this->png(128, 200),
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'LOGO_NOT_SQUARE');

        $this->post('/api/v1/portal/school/settings/logo', [
            'file' => $this->png(64, 64),
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'LOGO_TOO_SMALL');

        $this->post('/api/v1/portal/school/settings/logo', [
            'file' => UploadedFile::fake()->createWithContent('logo.svg', '<svg width="128" height="128"><foreignObject width="128" height="128"/></svg>'),
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'LOGO_UNSAFE');

        $upload = $this->post('/api/v1/portal/school/settings/logo', [
            'file' => UploadedFile::fake()->createWithContent(
                'rowad-logo.svg',
                '<svg xmlns="http://www.w3.org/2000/svg" width="128" height="128" onload="alert(1)"><script>alert(1)</script><rect width="128" height="128" fill="#0E7C66" href="https://evil.test"/></svg>',
            ),
        ])->assertOk()
            ->assertJsonPath('data.fileName', 'rowad-logo.svg')
            ->assertJsonPath('data.initial', 'م');

        $path = parse_url((string) $upload->json('data.url'), PHP_URL_PATH);
        $this->get($path)
            ->assertOk()
            ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $body = $this->get($path)->getContent();
        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('onload', $body);
        $this->assertStringNotContainsString('https://evil.test', $body);

        $audit = AuditLog::query()->where('action', 'school.settings_logo_uploaded')->first();
        $this->assertSame('rowad-logo.svg', $audit?->metadata['changes'][0]['new']);
        $this->assertArrayNotHasKey('bytes', $audit?->metadata ?? []);

        $this->deleteJson('/api/v1/portal/school/settings/logo')
            ->assertOk()
            ->assertJsonPath('data.url', null)
            ->assertJsonPath('data.initial', 'م');

        $this->assertNull($this->school->refresh()->logo_path);
        $this->get($path)->assertNotFound();
    }

    private function png(int $width = 128, int $height = 128): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return UploadedFile::fake()->createWithContent('logo.png', $bytes);
    }
}
