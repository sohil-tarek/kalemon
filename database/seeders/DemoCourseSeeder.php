<?php

namespace Database\Seeders;

use App\Enums\ActiveStatus;
use App\Enums\ChangeState;
use App\Enums\ContentStatus;
use App\Enums\CourseCategory;
use App\Enums\CourseStatus;
use App\Enums\DivisionType;
use App\Enums\ElementPhase;
use App\Enums\ExamScope;
use App\Enums\ExamSelection;
use App\Enums\LessonFunction;
use App\Enums\QuestionType;
use App\Enums\VersionSource;
use App\Enums\VersionStatus;
use App\Models\Axis;
use App\Models\Brand;
use App\Models\ContentType;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Exam;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\User;
use App\Models\VocabularyItem;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

class DemoCourseSeeder extends Seeder
{
    private User $owner;

    private User $editor;

    /**
     * Demo courses from the admin prototype: المستويات (MST, published 1.0 with real content),
     * K-12 (published, structure only) and نور (still under construction, draft 0.1).
     */
    public function run(): void
    {
        $this->owner = User::query()->where('email', config('kalemon.owner.email'))->firstOrFail();
        $this->editor = User::query()->where('email', 'mona@kalemon.app')->firstOrFail();

        $brand = Brand::query()->updateOrCreate(['code' => 'B'], ['name' => 'بارق']);

        $this->seedLevelsCourse($brand);
        $this->seedK12Course($brand);
        $this->seedNoorCourse($brand);
    }

    private function seedLevelsCourse(Brand $brand): void
    {
        $course = $this->createCourse($brand, 'MST', 'المستويات', 'مسار متدرّج لتعلّم العربية في ستة مستويات.', CourseCategory::AllAges, DivisionType::Levels, CourseStatus::Available);
        $axes = $this->createAxes($course);
        $version = $this->createVersion($course, '1.0', VersionStatus::Published);

        $levelNames = ['الأول', 'الثاني', 'الثالث', 'الرابع', 'الخامس', 'السادس'];
        $divisions = collect($levelNames)->map(fn (string $name, int $i): Division => Division::query()->create([
            'course_version_id' => $version->id,
            'status' => ContentStatus::Published,
            'code' => 'L'.($i + 1),
            'name' => 'المستوى '.$name,
            'sort_order' => $i + 1,
            'is_visible_to_students' => $i < 4,
        ]));
        $level1 = $divisions->first();

        $vocabulary = collect([
            ['ماء', 'مَاءٌ'], ['موز', 'مَوْزٌ'], ['مدرسة', 'مَدْرَسَةٌ'], ['باب', 'بَابٌ'], ['بيت', 'بَيْتٌ'],
        ])->map(fn (array $word): VocabularyItem => VocabularyItem::query()->create([
            'course_version_id' => $version->id,
            'status' => ContentStatus::Published,
            'division_id' => $level1->id,
            'word' => $word[0],
            'word_vocalized' => $word[1],
            'has_human_audio' => true,
        ]));

        $soundsUnit = $this->createUnit($version, $level1, 'L1-01', 'أصواتٌ وحروف', $axes['P'], 1);
        $this->createUnit($version, $level1, 'L1-02', 'تحيّاتٌ وتعارف', $axes['I'], 2);

        $unitOutcomes = collect([
            'L' => 'يميّز أصوات الحروف المدروسة عند سماعها.',
            'P' => 'ينطق أصوات الحروف المدروسة نطقًا سليمًا.',
            'R' => 'يتعرّف أشكال الحروف المدروسة في الكلمات.',
            // W is left unfed on purpose: it shows up as an outcome gap (rule 3).
            'W' => 'يكتب الحروف المدروسة كتابةً صحيحة.',
        ])->map(fn (string $text, string $axisCode): UnitOutcome => UnitOutcome::query()->create([
            'course_version_id' => $version->id,
            'status' => ContentStatus::Published,
            'unit_id' => $soundsUnit->id,
            'axis_id' => $axes[$axisCode]->id,
            'code' => "{$course->brand->code}-L1-01.{$axisCode}",
            'text' => $text,
        ]));

        $meem = $this->createLesson($version, $soundsUnit, 'L1-01-01', 'صَوْتُ «م»', LessonFunction::Core, 1);
        $baa = $this->createLesson($version, $soundsUnit, 'L1-01-02', 'صَوْتُ «ب»', LessonFunction::Core, 2);
        $this->createLesson($version, $soundsUnit, 'L1-01-03', 'أُنشودة الحروف', LessonFunction::Enrichment, 3);

        $meemOutcomes = [
            $this->createLessonOutcome($version, $meem, $unitOutcomes['L'], 1, 'يميّز صوت «م» في بداية الكلمة.'),
            $this->createLessonOutcome($version, $meem, $unitOutcomes['P'], 2, 'ينطق صوت «م» مع الحركات الثلاث.'),
        ];
        $baaOutcomes = [
            $this->createLessonOutcome($version, $baa, $unitOutcomes['P'], 1, 'ينطق صوت «ب» نطقًا سليمًا.'),
            $this->createLessonOutcome($version, $baa, $unitOutcomes['R'], 2, 'يتعرّف الحرف «ب» في كلمات قصيرة.'),
        ];

        foreach ([...$meemOutcomes, ...$baaOutcomes] as $outcome) {
            $this->createQuestions($course, $outcome);
        }

        $selfCheck = Exam::query()->create([
            'course_id' => $course->id,
            'title' => 'اختبر نفسك · صَوْتُ «م»',
            'scope' => ExamScope::Lesson,
            'division_uid' => $level1->uid,
            'unit_uid' => $soundsUnit->uid,
            'lesson_uid' => $meem->uid,
            'selection_method' => ExamSelection::Manual,
            'pass_threshold' => 60,
            'max_attempts' => 3,
            'shuffle_questions' => true,
            'counts_toward_mastery' => false,
            'status' => ContentStatus::Published,
            'created_by' => $this->editor->id,
        ]);
        $selfCheck->questions()->attach(
            $course->questions()->whereIn('lesson_outcome_uid', collect($meemOutcomes)->pluck('uid'))->pluck('id')
                ->mapWithKeys(fn (int $id, int $i): array => [$id => ['sort_order' => $i + 1]])
        );

        $unitExam = Exam::query()->create([
            'course_id' => $course->id,
            'title' => 'اختبار الوحدة · أصواتٌ وحروف',
            'scope' => ExamScope::Unit,
            'division_uid' => $level1->uid,
            'unit_uid' => $soundsUnit->uid,
            'selection_method' => ExamSelection::AutoByOutcomes,
            'pass_threshold' => 70,
            'max_attempts' => 3,
            'shuffle_questions' => true,
            'counts_toward_mastery' => true,
            'status' => ContentStatus::Draft,
            'created_by' => $this->editor->id,
        ]);
        foreach (['L' => 3, 'P' => 3, 'R' => 2] as $axisCode => $count) {
            $unitExam->quotas()->create(['unit_outcome_uid' => $unitOutcomes[$axisCode]->uid, 'question_count' => $count]);
        }

        $this->createMeemElements($version, $meem, $meemOutcomes, $vocabulary, $selfCheck);

        $course->update(['published_version_id' => $version->id]);
        $course->contentTypes()->sync(ContentType::query()->pluck('id'));
    }

    private function seedK12Course(Brand $brand): void
    {
        $course = $this->createCourse($brand, 'K12', 'K-12', 'منهج العربية للمدارس من الروضة حتى الصف الثاني عشر.', CourseCategory::ChildrenOnly, DivisionType::Grades, CourseStatus::Available);
        $this->createAxes($course);
        $version = $this->createVersion($course, '1.0', VersionStatus::Published);

        $grades = ['KG1' => 'الروضة الأولى', 'KG2' => 'الروضة الثانية'];
        foreach (range(1, 12) as $grade) {
            $grades["G{$grade}"] = "الصف {$grade}";
        }

        $order = 0;
        foreach ($grades as $code => $name) {
            Division::query()->create([
                'course_version_id' => $version->id,
                'status' => ContentStatus::Published,
                'code' => $code,
                'name' => $name,
                'sort_order' => ++$order,
                'is_visible_to_students' => true,
            ]);
        }

        $course->update(['published_version_id' => $version->id]);
        $course->contentTypes()->sync(ContentType::query()->where('is_core', true)->pluck('id'));
    }

    private function seedNoorCourse(Brand $brand): void
    {
        $course = $this->createCourse($brand, 'NUR', 'نور', 'كورس للبالغين المبتدئين في أربع مراحل.', CourseCategory::Adults, DivisionType::Stages, CourseStatus::UnderConstruction);
        $this->createAxes($course);
        $version = $this->createVersion($course, '0.1', VersionStatus::Draft);

        foreach (range(1, 4) as $stage) {
            Division::query()->create([
                'course_version_id' => $version->id,
                'status' => ContentStatus::Draft,
                'code' => "S{$stage}",
                'name' => "المرحلة {$stage}",
                'sort_order' => $stage,
                'is_visible_to_students' => false,
            ]);
        }

        $course->update(['draft_version_id' => $version->id]);
        $course->contentTypes()->sync(ContentType::query()->where('is_core', true)->pluck('id'));
    }

    private function createCourse(Brand $brand, string $code, string $name, string $description, CourseCategory $category, DivisionType $divisionType, CourseStatus $status): Course
    {
        return Course::query()->create([
            'brand_id' => $brand->id,
            'code' => $code,
            'name' => $name,
            'description' => $description,
            'category' => $category,
            'content_language' => 'arabic_with_learner_language_support',
            'division_type' => $divisionType,
            'status' => $status,
            'visible_to_all_schools' => $status === CourseStatus::Available,
            'created_by' => $this->owner->id,
        ]);
    }

    /**
     * @return Collection<string, Axis>
     */
    private function createAxes(Course $course): Collection
    {
        $axes = [
            ['L', 'الاستماع', '#2563EB'], ['P', 'النطق', '#DB2777'], ['R', 'القراءة', '#059669'],
            ['W', 'الكتابة', '#D97706'], ['I', 'التفاعل', '#7C3AED'], ['T', 'التذوّق', '#0891B2'],
        ];

        return collect($axes)->mapWithKeys(fn (array $axis, int $i): array => [$axis[0] => Axis::query()->create([
            'course_id' => $course->id,
            'code' => $axis[0],
            'name' => $axis[1],
            'color' => $axis[2],
            'sort_order' => $i + 1,
            'status' => ActiveStatus::Active,
        ])]);
    }

    private function createVersion(Course $course, string $number, VersionStatus $status): CourseVersion
    {
        $published = $status === VersionStatus::Published;

        return CourseVersion::query()->create([
            'course_id' => $course->id,
            'version_number' => $number,
            'status' => $status,
            'source' => VersionSource::Manual,
            'change_summary' => $published ? 'الإصدار الأول' : null,
            'published_by' => $published ? $this->owner->id : null,
            'published_at' => $published ? now() : null,
            'created_by' => $this->owner->id,
        ]);
    }

    private function createUnit(CourseVersion $version, Division $division, string $code, string $title, Axis $dominantAxis, int $order): Unit
    {
        return Unit::query()->create([
            'course_version_id' => $version->id,
            'status' => ContentStatus::Published,
            'change_state' => ChangeState::Unchanged,
            'division_id' => $division->id,
            'code' => $code,
            'title' => $title,
            'dominant_axis_id' => $dominantAxis->id,
            'sort_order' => $order,
            'introduced_in_version_id' => $version->id,
        ]);
    }

    private function createLesson(CourseVersion $version, Unit $unit, string $code, string $title, LessonFunction $function, int $order): Lesson
    {
        return Lesson::query()->create([
            'course_version_id' => $version->id,
            'status' => ContentStatus::Published,
            'change_state' => ChangeState::Unchanged,
            'unit_id' => $unit->id,
            'code' => $code,
            'title' => $title,
            'function' => $function,
            'sort_order' => $order,
        ]);
    }

    private function createLessonOutcome(CourseVersion $version, Lesson $lesson, UnitOutcome $feeds, int $number, string $text): LessonOutcome
    {
        return LessonOutcome::query()->create([
            'course_version_id' => $version->id,
            'status' => ContentStatus::Published,
            'lesson_id' => $lesson->id,
            'unit_outcome_id' => $feeds->id,
            'number' => $number,
            'text' => $text,
        ]);
    }

    /**
     * Three published bank questions per lesson outcome.
     */
    private function createQuestions(Course $course, LessonOutcome $outcome): void
    {
        $unitOutcome = $outcome->unitOutcome;
        $samples = [
            [QuestionType::MultipleChoice, 'اسمع، ثم اختر الكلمة التي تبدأ بالصوت المطلوب.', [['موز', true], ['باب', false], ['بيت', false]]],
            [QuestionType::TrueFalse, 'هل تبدأ كلمة «ماء» بالصوت المطلوب؟', [['صح', true], ['خطأ', false]]],
            [QuestionType::AudioDiscrimination, 'اسمع الكلمتين: هل الصوت الأول متشابه؟', [['متشابه', false], ['مختلف', true]]],
        ];

        foreach ($samples as [$type, $prompt, $options]) {
            $question = $course->questions()->create([
                'lesson_outcome_uid' => $outcome->uid,
                'unit_outcome_uid' => $unitOutcome->uid,
                'axis_id' => $unitOutcome->axis_id,
                'type' => $type,
                'prompt' => $prompt,
                'status' => ContentStatus::Published,
                'created_by' => $this->editor->id,
            ]);

            foreach ($options as $i => [$text, $isCorrect]) {
                $question->options()->create(['text' => $text, 'is_correct' => $isCorrect, 'sort_order' => $i + 1]);
            }
        }
    }

    /**
     * @param  array<int, LessonOutcome>  $outcomes
     * @param  Collection<int, VocabularyItem>  $vocabulary
     */
    private function createMeemElements(CourseVersion $version, Lesson $lesson, array $outcomes, Collection $vocabulary, Exam $selfCheck): void
    {
        $type = fn (string $symbol): int => ContentType::query()->where('symbol', $symbol)->value('id');

        $elements = [
            ['ف', ElementPhase::WarmUp, 'فيديو: صوت الميم', $outcomes[0], ['video_url' => 'https://www.youtube.com/watch?v=EXAMPLE0001', 'transcript' => 'transcripts/L1-01-01-meem.vtt', 'duration' => 95, 'support_languages' => ['en', 'ms', 'id']]],
            ['م', ElementPhase::Presentation, 'كلمات تبدأ بالميم', $outcomes[0], ['instructions' => 'اسمع الكلمة وكرّرها.']],
            ['ت', ElementPhase::Practice, 'تدريب: ميّز صوت الميم', $outcomes[0], ['instructions' => 'اختر الإجابة الصحيحة.', 'questions' => $selfCheck->questions()->pluck('questions.id')->all()]],
            ['ح', ElementPhase::Application, 'قُلْ معي: مَ مُ مِ', $outcomes[1], ['prompt' => 'سجّل صوتك وأنت تنطق الميم مع الحركات الثلاث.']],
            ['خ', ElementPhase::Closure, 'اختبر نفسك', $outcomes[1], ['instructions' => 'أجب عن الأسئلة التالية.']],
        ];

        foreach ($elements as $i => [$symbol, $phase, $title, $outcome, $data]) {
            $element = $lesson->elements()->create([
                'course_version_id' => $version->id,
                'status' => ContentStatus::Published,
                'content_type_id' => $type($symbol),
                'lesson_outcome_id' => $outcome->id,
                'title' => $title,
                'phase' => $phase,
                'sort_order' => $i + 1,
                'data' => $data,
                'exam_id' => $symbol === 'خ' ? $selfCheck->id : null,
            ]);

            if ($symbol === 'م') {
                $element->vocabularyItems()->attach(
                    $vocabulary->take(3)->values()->mapWithKeys(fn (VocabularyItem $item, int $order): array => [$item->id => ['sort_order' => $order + 1]])
                );
            }
        }
    }
}
