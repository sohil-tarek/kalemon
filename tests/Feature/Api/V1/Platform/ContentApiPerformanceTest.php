<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Opening one unit must be cheap: the content tree prepares its rows in bulk (ContentPreloader)
 * instead of 1–3 queries per lesson, element and outcome.
 */
class ContentApiPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        Sanctum::actingAs(User::query()->where('email', config('kalemon.owner.email'))->firstOrFail(), ['platform']);
        $course = Course::query()->where('code', 'MST')->firstOrFail();
        $this->base = "/api/v1/platform/courses/{$course->id}/versions/published";
        $this->unit = Unit::query()->where('course_version_id', $course->published_version_id)->where('code', 'L1-01')->value('uid');
    }

    #[Test]
    public function one_unit_with_its_lessons_and_their_outcomes_loads_in_a_few_queries(): void
    {
        $response = $this->measure("{$this->base}/units/{$this->unit}?include=lessons,lessons.elements,outcomes", 25);
        $response->assertJsonPath('data.attributes.lessons_count', 3);

        $included = collect($response->json('included'));
        $this->assertSame(3, $included->where('type', 'lessons')->count());
        $this->assertSame(2, $included->firstWhere('type', 'lessons')['attributes']['outcomes_count']);

        $lessons = $this->measure("{$this->base}/lessons?filter[unit]={$this->unit}&include=outcomes,elements", 25);
        $lessons->assertJsonCount(3, 'data');
        $outcomes = collect($lessons->json('included'))->where('type', 'lesson_outcomes');
        $this->assertCount(4, $outcomes);
        $this->assertSame(['يميّز صوت «م» في بداية الكلمة.'], $outcomes->where('attributes.number', 1)->pluck('attributes.text')->take(1)->values()->all());
    }

    #[Test]
    public function more_lessons_do_not_mean_more_queries(): void
    {
        $url = "{$this->base}/lessons?filter[unit]={$this->unit}&include=outcomes,elements";
        $this->getJson($url)->assertOk(); // the first request also records the user's last activity
        $before = $this->queries($url);

        $unit = Unit::query()->where('uid', $this->unit)->firstOrFail();
        foreach (range(4, 9) as $i) {
            $lesson = Lesson::query()->create(['course_version_id' => $unit->course_version_id, 'unit_id' => $unit->id, 'code' => "L1-01-0{$i}", 'title' => "درس {$i}", 'function' => 'core', 'sort_order' => $i, 'status' => 'draft']);
            $lesson->outcomes()->create(['course_version_id' => $unit->course_version_id, 'unit_outcome_id' => $unit->outcomes()->value('id'), 'number' => 1, 'text' => 'ناتج', 'status' => 'draft']);
        }

        $this->assertSame($before, $this->queries($url));
    }

    private function measure(string $url, int $max): TestResponse
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual($max, $count, "{$url} ran {$count} queries.");

        return $response;
    }

    private function queries(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
