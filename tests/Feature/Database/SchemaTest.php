<?php

namespace Tests\Feature\Database;

use App\Enums\AuditCategory;
use App\Enums\ContentStatus;
use App\Enums\LearnerStatus;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Division;
use App\Models\Exam;
use App\Models\Institution;
use App\Models\InstitutionMember;
use App\Models\Learner;
use App\Models\LessonElement;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Unit;
use App\Models\UnitOutcome;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function factories_build_a_consistent_content_tree(): void
    {
        $element = LessonElement::factory()->create();
        $question = Question::factory()->published()->create();
        QuestionOption::factory()->correct()->for($question)->create();

        $this->assertSame($element->course_version_id, $element->lesson->course_version_id);
        $this->assertSame($element->lesson->course_version_id, $element->lesson->unit->division->course_version_id);
        $this->assertSame(26, strlen($element->uid));
        $this->assertSame($question->axis_id, UnitOutcome::query()->where('uid', $question->unit_outcome_uid)->value('axis_id'));
        $this->assertTrue($question->options()->first()->is_correct);
    }

    #[Test]
    public function a_copied_row_keeps_its_uid(): void
    {
        $division = Division::factory()->create();
        $draft = CourseVersion::factory()->for($division->courseVersion->course)->create(['version_number' => '1.1']);

        $copy = $division->replicateIntoVersion($draft);
        $copy->save();

        $this->assertSame($division->uid, $copy->uid);
        $this->assertNotSame($division->id, $copy->id);
        $this->assertSame(2, Division::query()->where('uid', $division->uid)->count());
    }

    #[Test]
    public function a_unit_can_have_only_one_outcome_per_axis(): void
    {
        $outcome = UnitOutcome::factory()->create();

        $this->expectException(QueryException::class);

        UnitOutcome::factory()->create(['unit_id' => $outcome->unit_id, 'axis_id' => $outcome->axis_id]);
    }

    #[Test]
    public function audit_log_rows_are_immutable(): void
    {
        $log = AuditLog::query()->create([
            'actor_id' => User::factory()->owner()->create()->id,
            'action' => 'institution.created',
            'category' => AuditCategory::Institutions,
            'target_label' => 'المدرسة الدولية',
        ]);

        $this->expectException(LogicException::class);

        $log->update(['action' => 'changed']);
    }

    #[Test]
    public function seat_counts_only_include_people_who_use_a_seat(): void
    {
        $institution = Institution::factory()->create();
        Learner::factory()->count(3)->student($institution)->create(['status' => LearnerStatus::Active]);
        Learner::factory()->student($institution)->create(['status' => LearnerStatus::Inactive]);
        InstitutionMember::factory()->count(2)->for($institution)->create();
        InstitutionMember::factory()->admin()->for($institution)->create();

        $this->assertSame(3, $institution->usedStudentSeats());
        $this->assertSame(2, $institution->usedTeacherSeats());
    }

    #[Test]
    public function the_demo_seed_matches_the_prototype(): void
    {
        $this->seed(DatabaseSeeder::class);

        $levels = Course::query()->where('code', 'MST')->firstOrFail();
        $divisions = Division::query()->inVersion($levels->published_version_id)->get();
        $soundsUnit = Unit::query()->inVersion($levels->published_version_id)->where('code', 'L1-01')->firstOrFail();

        $this->assertSame('1.0', $levels->publishedVersion->version_number);
        $this->assertCount(6, $divisions);
        $this->assertSame(4, $divisions->where('is_visible_to_students', true)->count());
        $this->assertSame(['B-L1-01.W'], UnitOutcome::query()->where('unit_id', $soundsUnit->id)->gaps()->pluck('code')->all());
        $this->assertSame(12, Question::query()->where('status', ContentStatus::Published)->count());
        $this->assertSame(6, Exam::query()->where('title', 'like', 'اختبر نفسك%')->firstOrFail()->questions()->count());
        $this->assertSame(16, LessonElement::query()->whereHas('lesson', fn ($query) => $query->where('code', 'L1-01-01'))->count());
        $this->assertTrue(LessonElement::query()->where('title', 'تَهَيَّأ لِلدَّرْسِ')->exists());
        $this->assertSame(0, LessonElement::query()->whereNull('lesson_outcome_id')->count());
        $this->assertSame(4, Institution::query()->count()); // 3 from the prototype + the portal demo school
        $this->assertTrue(User::query()->where('email', 'sara@kalemon.app')->firstOrFail()->isPlatformUser());
    }
}
