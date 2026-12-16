<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Enums\ElementPhase;
use App\Enums\ExamScope;
use App\Models\ContentType;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Exam;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\Question;
use App\Models\VocabularyItem;
use App\Support\BareqLessonPlayer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * The review sample at bareq-l1.bareq.me (lesson «صَوْتُ م», 16 activities) as course content.
 *
 * Safe to run on every deploy. It fills lesson L1-01-01 of course MST when the sample is
 * missing, and again when those activities have titles but no player page to show.
 */
class BareqSampleLessonSeeder extends Seeder
{
    private const MEDIA = 'https://bareq-l1.bareq.me';

    private const MARKER = 'تَهَيَّأ لِلدَّرْسِ';

    /**
     * Player activity for each row of activities(), in lesson order.
     *
     * @var list<string>
     */
    private const CODES = [
        'E01', 'E02', 'E03', 'E04', 'E05', 'E06', 'E07', 'E08',
        'E09', 'E10', 'E11', 'E12', 'E13', 'E14', 'E15', 'E16',
    ];

    public function run(): void
    {
        $course = Course::query()->where('code', 'MST')->first();

        if ($course === null || $course->published_version_id === null) {
            $this->command?->warn('Course MST is not seeded yet. Seed the demo courses first (SEED_DEMO_DATA=true).');

            return;
        }

        foreach (collect([$course->published_version_id, $course->draft_version_id])->filter()->unique() as $versionId) {
            $this->syncVersion($course, (int) $versionId);
        }

        $this->report($course);
    }

    /**
     * Prints where the sample lives, so a second run still shows the lesson to open.
     */
    private function report(Course $course): void
    {
        $this->command?->info("Course {$course->id}: {$course->name} ({$course->code})");

        foreach (collect([$course->published_version_id, $course->draft_version_id])->filter()->unique() as $versionId) {
            $version = CourseVersion::query()->find($versionId);
            $lesson = Lesson::query()->where('course_version_id', $versionId)->where('code', 'L1-01-01')->first();

            if ($lesson === null) {
                $this->command?->warn('Lesson L1-01-01 (صَوْتُ «م») is not in version '.$version?->version_number.'.');

                continue;
            }

            $count = $lesson->elements()->count();
            $this->command?->line("Version {$version?->version_number} ({$version?->status->value}): lesson {$lesson->uid}");
            $this->command?->line("  {$lesson->code} — {$lesson->title} — {$count} activities");

            if ($version?->id === $course->published_version_id) {
                $this->command?->line("  GET /api/v1/platform/courses/{$course->id}/versions/published/lessons/{$lesson->uid}");
            }
        }
    }

    private function syncVersion(Course $course, int $versionId): bool
    {
        $lesson = Lesson::query()->where('course_version_id', $versionId)->where('code', 'L1-01-01')->first();

        if ($lesson === null || $this->previewIsReady($lesson)) {
            return false;
        }

        $outcomes = $lesson->outcomes()->orderBy('number')->get();

        if ($outcomes->isEmpty()) {
            return false;
        }

        $lesson->elements()->delete();

        $listen = $outcomes[0];
        $speak = $outcomes[1] ?? $listen;
        $vocabulary = $this->vocabulary($versionId, (int) $lesson->unit->division_id);
        $questionIds = Question::query()
            ->where('course_id', $course->id)
            ->whereIn('lesson_outcome_uid', $outcomes->pluck('uid'))
            ->orderBy('id')
            ->pluck('id')
            ->all();
        $examId = Exam::query()
            ->where('course_id', $course->id)
            ->where('scope', ExamScope::Lesson)
            ->where('lesson_uid', $lesson->uid)
            ->value('id');
        $types = ContentType::query()->pluck('id', 'symbol');

        foreach ($this->activities($listen, $speak, $questionIds) as $order => [$symbol, $phase, $title, $outcome, $data]) {
            $data['url'] = BareqLessonPlayer::path(self::CODES[$order]);

            $element = $lesson->elements()->create([
                'course_version_id' => $versionId,
                'status' => ContentStatus::Published,
                'content_type_id' => $types[$symbol],
                'lesson_outcome_id' => $outcome->id,
                'title' => $title,
                'phase' => $phase,
                'sort_order' => $order + 1,
                'data' => $data,
                'exam_id' => $symbol === 'خ' ? $examId : null,
            ]);

            if ($symbol === 'م') {
                $element->vocabularyItems()->attach(
                    $vocabulary->mapWithKeys(fn (VocabularyItem $item, int $index): array => [$item->id => ['sort_order' => $index + 1]])
                );
            }
        }

        return true;
    }

    /**
     * The sample is ready when the first activity already points at its player page.
     */
    private function previewIsReady(Lesson $lesson): bool
    {
        $element = $lesson->elements()->where('title', self::MARKER)->first();
        $data = $element?->data;
        $url = is_array($data) ? ($data['url'] ?? null) : null;

        return is_string($url) && str_starts_with($url, '/lesson-preview/E01');
    }

    /**
     * @return Collection<int, VocabularyItem>
     */
    private function vocabulary(int $versionId, int $divisionId): Collection
    {
        $words = [
            ['مكتب', 'مَكْتَبٌ'], ['مشط', 'مُشْطٌ'], ['مفتاح', 'مِفْتَاحٌ'], ['تمساح', 'تِمْسَاحٌ'],
            ['مانجو', 'مَانْجُو'], ['نمور', 'نُمُورٌ'], ['قميص', 'قَمِيصٌ'],
        ];

        return collect($words)->map(fn (array $word): VocabularyItem => VocabularyItem::query()->firstOrCreate(
            ['course_version_id' => $versionId, 'word' => $word[0]],
            [
                'status' => ContentStatus::Published,
                'division_id' => $divisionId,
                'word_vocalized' => $word[1],
                'has_human_audio' => true,
            ],
        ));
    }

    /**
     * The 16 activities, in lesson order, mapped onto the platform content types.
     *
     * @param  list<int>  $questionIds
     * @return list<array{0: string, 1: ElementPhase, 2: string, 3: LessonOutcome, 4: array<string, mixed>}>
     */
    private function activities(LessonOutcome $listen, LessonOutcome $speak, array $questionIds): array
    {
        $video = fn (string $id, int $seconds): array => [
            'video_url' => self::MEDIA."/media/video7/{$id}.mp4",
            'transcript' => self::MEDIA."/media/video7/{$id}.cues.json",
            'duration' => $seconds,
            'support_languages' => ['ar'],
        ];
        $practice = fn (string $instructions): array => [
            'instructions' => $instructions,
            'questions' => $questionIds,
        ];

        return [
            ['ت', ElementPhase::WarmUp, 'تَهَيَّأ لِلدَّرْسِ', $listen, $practice('يسمع الطفل أربع كلمات مع صورها (مَكْتَب، مانْجو، مُشْط، مِفْتاح) ثم يختار الصوت الذي يتكرّر فيها. الهدف: أن يلاحظ صوتًا يتكرّر في بدايات كلمات مختلفة.')],
            ['ف', ElementPhase::Presentation, 'اِسْتَمِع وَاكْتَشِف', $listen, $video('E02', 120)],
            ['ت', ElementPhase::Practice, 'اِسْتَمِع وَمَيِّز', $listen, $practice('يميّز صوت الميم في أوّل الكلمة ووسطها وآخرها، ويفرّقه عن ب و ف. المستوى ١: أربع صور في كل جولة. المستوى ٢: فقاعات يختلف المشتّت فيها عن الصواب في الحرف الأوّل فقط.')],
            ['م', ElementPhase::Presentation, 'كَلِمَاتِي', $speak, ['instructions' => 'لكل كلمة: الصورة، ثم الاستماع، ثم «قُل»، ثم المعنى في جملة. الكلمات: مَكْتَب، مُشْط، مِفْتاح، تِمْساح، مانْجو، نُمور، قَميص.']],
            ['ح', ElementPhase::Practice, 'اُنْطُق مَعِي', $speak, ['prompt' => 'ينطق مَ مِ مُ مَا مِي مُو نطقًا مفهومًا، ويفرّق سمعًا بين القصير والطويل، ثم يساعد بارقًا: «مَكْتَب» أم «بَكْتَب».']],
            ['ن', ElementPhase::Presentation, 'اِكْتَشِفِ الْحَرْفَ', $listen, [
                'explanation' => 'يربط صوت الميم بالرمز «م» ويجده داخل الكلمة. يظهر الشكل «م» واسمه «حَرْفُ المِيمِ»، ثم مَ مِ مُ، ثم يلمس الميم في مُشْط ومِفْتاح ونُمور.',
                'examples' => [
                    ['text' => 'مُشْط', 'image' => self::MEDIA.'/media/img7/card_musht.webp'],
                    ['text' => 'مِفْتَاح', 'image' => self::MEDIA.'/media/img7/card_miftah.webp'],
                    ['text' => 'نُمُور', 'image' => self::MEDIA.'/media/img7/card_numur.webp'],
                ],
            ]],
            ['ف', ElementPhase::Presentation, 'أَيْنَ الْحَرْفُ؟', $listen, $video('E07', 90)],
            ['ت', ElementPhase::Practice, 'اِقْرَأ وَرَكِّب', $listen, $practice('يقرأ سلاسل مَ ← ما ← مانْجو ومُ ← مو ← نُمور، ويركّب الكلمة من مقطعين، ثم يفكّك مَوْز وقَمَر وفَم ليضع الميم في موضعها.')],
            ['ت', ElementPhase::Application, 'اُكْتُب', $speak, $practice('تتبّع م، ثم نسخها، ثم إنتاج موجّه (ـوْز، قَـ ـر، فَـ) ثم إنتاج مستقل للكلمات نفسها.')],
            ['ت', ElementPhase::Application, 'اِلْعَب', $speak, $practice('الجولة ١: جمع الأشياء التي تبدأ بصوت الميم في غرفة ماجد. الجولة ٢: إكمال الكلمة من صورتها بالقطعة الناقصة.')],
            ['خ', ElementPhase::Closure, 'اِخْتَبِر نَفْسَكَ', $speak, ['instructions' => 'سبعة عشر بندًا للمهارات التسع، بلا تلميح، ثم مراجعة قصيرة لكل مهارة لم تُتقن.']],
            ['ف', ElementPhase::Closure, 'الْأُنْشُودَةُ', $speak, $video('E12', 60)],
            ['ق', ElementPhase::Closure, 'قِصَّةٌ', $speak, [
                'pages' => [
                    ['text' => 'ماجد يلبس قميصه ويسرّح شعره ويضع مانجو وموزًا في حقيبته.', 'image' => self::MEDIA.'/media/img7/story_s1.webp'],
                    ['text' => 'الجدّة تأخذه مع سيف إلى حديقة الحيوان.', 'image' => self::MEDIA.'/media/img7/story_s3.webp'],
                    ['text' => 'يرون النمور والتمساح، وبارق يختبئ من فمه الكبير.', 'image' => self::MEDIA.'/media/img7/story_s4.webp'],
                    ['text' => 'يرسم ماجد يومه ويكتب «م»: حَرْفُ المِيمِ… صَوْتُهُ مَ!', 'image' => self::MEDIA.'/media/img7/story_s8.webp'],
                ],
                'recording' => self::MEDIA.'/media/video7/E13.mp4',
            ]],
            ['ن', ElementPhase::Closure, 'خَرِيطَةٌ مَفَاهِيمِيَّةٌ', $listen, [
                'explanation' => 'يسحب ثلاث عشرة قطعة إلى فروع خريطة الميم: الأشكال (مـ ـمـ ـم م)، الحركات (مَ مِ مُ مَا مِي مُو)، والكلمات (مَكْتَب، مانْجو، نُمور).',
                'examples' => [
                    ['text' => 'الأشكال', 'image' => self::MEDIA.'/media/img7/map_icon_forms.webp'],
                    ['text' => 'الحركات', 'image' => self::MEDIA.'/media/img7/map_icon_vowels.webp'],
                    ['text' => 'الكلمات', 'image' => self::MEDIA.'/media/img7/map_icon_words.webp'],
                ],
            ]],
            ['ت', ElementPhase::Application, 'لَوِّن', $speak, $practice('صفحة «م» كبيرة مع بارق، وصفحة أشياء الدرس. لمس الشيء يُسمع اسمه.')],
            ['ح', ElementPhase::Closure, 'مَهَمَّةٌ مَعَ الْأُسْرَةِ', $speak, ['prompt' => 'يبحث الطفل مع أسرته عن ثلاثة أشياء في البيت يبدأ اسمها بصوت م ويرسمها. تُطبع البطاقة ومعها دور وليّ الأمر ودليل الإتقان.']],
        ];
    }
}
