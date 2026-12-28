<?php

namespace Tests\Feature\Api\V1\Platform;

use App\Enums\MediaKind;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\MediaAsset;
use App\Models\User;
use Database\Seeders\ContentTypeSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\DemoCourseSeeder;
use Database\Seeders\PlatformTeamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class QuestionTypesTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $outcomeUid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([CountrySeeder::class, PlatformTeamSeeder::class, ContentTypeSeeder::class, DemoCourseSeeder::class]);
        $course = Course::query()->where('code', 'MST')->firstOrFail();
        $this->base = "/api/v1/platform/courses/{$course->id}/questions";
        $lesson = Lesson::query()->where('course_version_id', $course->published_version_id)->where('code', 'L1-01-01')->firstOrFail();
        $this->outcomeUid = LessonOutcome::query()->where('lesson_id', $lesson->id)->where('number', 1)->value('uid');
        Sanctum::actingAs(User::query()->where('email', 'mona@kalemon.app')->firstOrFail(), ['platform']);
    }

    #[Test]
    public function the_type_list_has_all_nine_types_with_labels(): void
    {
        $types = collect($this->getJson('/api/v1/enums')->json('data'))->firstWhere('id', 'question_type')['attributes']['options'];

        $this->assertSame(
            ['multiple_choice', 'multiple_select', 'true_false', 'matching', 'ordering', 'drag_drop', 'dropdown', 'audio_discrimination', 'voice_recording'],
            array_column($types, 'value'),
        );
        $this->assertContains('Drag and drop', array_column($types, 'label'));
    }

    #[Test]
    public function multiple_select_needs_at_least_one_correct_option_but_not_all(): void
    {
        $this->question('multiple_select', [$this->option('أ', true), $this->option('ب', true), $this->option('ج', true)])
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/options/correct');
        $this->question('multiple_select', [$this->option('أ'), $this->option('ب')])->assertUnprocessable();

        $this->question('multiple_select', [$this->option('أ', true), $this->option('ب', true), $this->option('ج')])
            ->assertCreated()
            ->assertJsonPath('data.attributes.type', 'multiple_select')
            ->assertJsonPath('data.attributes.type_label', 'Multiple select');
    }

    #[Test]
    public function multiple_choice_allows_up_to_ten_options(): void
    {
        $options = array_map(fn (int $i): array => $this->option("خيار {$i}", $i === 1), range(1, 10));

        $this->question('multiple_choice', $options)->assertCreated()->assertJsonCount(10, 'data.attributes.options');
        $this->question('multiple_choice', [...$options, $this->option('خيار 11')])->assertUnprocessable();
    }

    #[Test]
    public function dropdown_needs_one_blank_in_the_prompt_and_one_correct_option(): void
    {
        $options = [$this->option('القطّ', true), $this->option('الكلب'), $this->option('الطائر')];

        $this->question('dropdown', $options, ['prompt' => 'يشرب الحليب.'])
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/prompt');
        $this->question('dropdown', $options, ['prompt' => '___ يشرب ___.'])->assertUnprocessable();
        $this->question('dropdown', [$this->option('القطّ', true), $this->option('الكلب', true)], ['prompt' => '___ يشرب الحليب.'])
            ->assertUnprocessable();

        $id = $this->question('dropdown', $options, ['prompt' => '___ يشرب الحليب.'])->assertCreated()->json('data.id');

        $this->patchJson("{$this->base}/{$id}", ['prompt' => 'بلا فراغ'])
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/prompt');
        $this->postJson("{$this->base}/{$id}/publish")->assertOk();
    }

    #[Test]
    public function matching_and_drag_drop_store_pairs_with_their_sides(): void
    {
        $pairs = [
            ['text' => 'قطّ', 'match_key' => 'a', 'side' => 'first'],
            ['text' => 'مواء', 'match_key' => 'a', 'side' => 'second'],
            ['text' => 'كلب', 'match_key' => 'b', 'side' => 'first'],
            ['text' => 'نباح', 'match_key' => 'b', 'side' => 'second'],
        ];

        $this->question('drag_drop', $pairs)
            ->assertCreated()
            ->assertJsonPath('data.attributes.options.0.side', 'first')
            ->assertJsonPath('data.attributes.options.1.side', 'second')
            ->assertJsonPath('data.attributes.options.1.match_key', 'a');

        // Without sides, the first option of each key is the first side.
        $this->question('matching', array_map(fn (array $option): array => array_diff_key($option, ['side' => true]), $pairs))
            ->assertCreated()
            ->assertJsonPath('data.attributes.options.2.side', 'first')
            ->assertJsonPath('data.attributes.options.3.side', 'second');

        $sameSide = $pairs;
        $sameSide[1]['side'] = 'first';
        $this->question('drag_drop', $sameSide)->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/options/match_key');

        $sixPairs = [];
        foreach (range(1, 6) as $i) {
            $sixPairs[] = ['text' => "عنصر {$i}", 'match_key' => "k{$i}", 'side' => 'first'];
            $sixPairs[] = ['text' => "مكان {$i}", 'match_key' => "k{$i}", 'side' => 'second'];
        }
        $this->question('matching', array_slice($sixPairs, 0, 10))->assertCreated();
        $this->question('matching', $sixPairs)->assertUnprocessable();
    }

    #[Test]
    public function the_prompt_options_and_explanation_take_text_and_or_an_image(): void
    {
        $image = MediaAsset::factory()->create()->id;
        $audio = MediaAsset::factory()->create(['kind' => MediaKind::Audio, 'mime_type' => 'audio/mpeg'])->id;
        $options = [['media_id' => $image, 'is_correct' => true], $this->option('ب')];

        $this->question('multiple_choice', $options, ['prompt' => null])
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/prompt');
        $this->question('multiple_choice', [['is_correct' => true], $this->option('ب')])
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/options/content');
        $this->question('multiple_choice', $options, ['prompt_image_media_id' => $audio])->assertUnprocessable();

        $id = $this->question('multiple_choice', $options, [
            'prompt' => null,
            'prompt_image_media_id' => $image,
            'explanation' => 'لأن الكلمة تبدأ بصوت «م».',
            'explanation_image_media_id' => $image,
        ])
            ->assertCreated()
            ->assertJsonPath('data.attributes.prompt', null)
            ->assertJsonPath('data.attributes.prompt_image_media_id', $image)
            ->assertJsonPath('data.attributes.explanation', 'لأن الكلمة تبدأ بصوت «م».')
            ->assertJsonPath('data.attributes.explanation_image_media_id', $image)
            ->assertJsonPath('data.attributes.options.0.media_id', $image)
            ->json('data.id');

        $this->patchJson("{$this->base}/{$id}", ['prompt_image_media_id' => null])
            ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/prompt');
        $this->patchJson("{$this->base}/{$id}", ['explanation' => null, 'explanation_image_media_id' => null])
            ->assertOk()->assertJsonPath('data.attributes.explanation', null);
        $this->postJson("{$this->base}/{$id}/publish")->assertOk();
    }

    #[Test]
    public function a_question_stores_and_returns_its_mark(): void
    {
        $options = [$this->option('أ', true), $this->option('ب')];

        $this->question('multiple_choice', $options)->assertCreated()->assertJsonPath('data.attributes.mark', 1);
        $id = $this->question('multiple_choice', $options, ['mark' => 5])
            ->assertCreated()->assertJsonPath('data.attributes.mark', 5)->json('data.id');

        $this->getJson("{$this->base}/{$id}")->assertOk()->assertJsonPath('data.attributes.mark', 5);
        $this->patchJson("{$this->base}/{$id}", ['explanation' => 'شرح'])->assertOk()->assertJsonPath('data.attributes.mark', 5);
        $this->patchJson("{$this->base}/{$id}", ['mark' => 3])->assertOk()->assertJsonPath('data.attributes.mark', 3);

        $listed = collect($this->getJson($this->base)->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame(3, $listed['attributes']['mark']);

        foreach ([0, 101, 1.5, 'abc', null] as $invalid) {
            $this->question('multiple_choice', $options, ['mark' => $invalid])
                ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/mark');
        }
    }

    #[Test]
    public function the_bank_filters_by_the_new_types(): void
    {
        $this->question('multiple_select', [$this->option('أ', true), $this->option('ب')])->assertCreated();
        $this->question('dropdown', [$this->option('أ', true), $this->option('ب')], ['prompt' => '___ هنا'])->assertCreated();

        $this->getJson("{$this->base}?filter[type]=dropdown")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.attributes.type', 'dropdown');
        $this->getJson("{$this->base}?filter[type]=multiple_select,dropdown")->assertJsonCount(2, 'data');
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @param  array<string, mixed>  $extra
     */
    private function question(string $type, array $options, array $extra = []): TestResponse
    {
        return $this->postJson($this->base, [
            'lesson_outcome_uid' => $this->outcomeUid,
            'type' => $type,
            'prompt' => 'سؤال',
            'options' => $options,
            ...$extra,
        ]);
    }

    /**
     * @return array{text: string, is_correct: bool}
     */
    private function option(string $text, bool $isCorrect = false): array
    {
        return ['text' => $text, 'is_correct' => $isCorrect];
    }
}
