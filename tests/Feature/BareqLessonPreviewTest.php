<?php

namespace Tests\Feature;

use App\Models\Lesson;
use App\Models\LessonElement;
use Database\Seeders\ContentTypeSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DemoCourseSeeder;
use Database\Seeders\PlatformTeamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BareqLessonPreviewTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_preview_loads_the_player_without_the_login_gate(): void
    {
        Http::fake([
            'https://bareq-l1.bareq.me/' => Http::response(
                '<!doctype html><html><head><script src="js/auth.js"></script></head><body>player</body></html>',
                200,
            ),
        ]);

        $this->get('/lesson-preview/E02')
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertSee('<base href="https://bareq-l1.bareq.me/">', false)
            ->assertSee('player', false)
            ->assertDontSee('js/auth.js', false);
    }

    #[Test]
    public function an_unknown_activity_is_not_a_preview(): void
    {
        $this->get('/lesson-preview/E99')->assertNotFound();
    }

    #[Test]
    public function a_lesson_that_only_has_titles_gets_the_player_link(): void
    {
        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class, DemoCourseSeeder::class]);

        $lesson = Lesson::query()->where('code', 'L1-01-01')->firstOrFail();

        $lesson->elements->each(function (LessonElement $element): void {
            $element->update(['data' => ['instructions' => 'عنوان فقط']]);
        });

        $this->artisan('kalemon:seed-bareq-lesson')->assertSuccessful();

        $ready = $lesson->elements()->where('title', 'تَهَيَّأ لِلدَّرْسِ')->firstOrFail();

        $this->assertSame(16, $lesson->elements()->count());
        $this->assertSame('/lesson-preview/E01#E01', $ready->data['url']);
    }
}
