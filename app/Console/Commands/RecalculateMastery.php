<?php

namespace App\Console\Commands;

use App\Models\Learner;
use App\Services\Assessment\SkillMastery;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('mastery:recalculate')]
#[Description('Work out every learner\'s skill mastery again from their exams, lesson quizzes and teacher grades.')]
class RecalculateMastery extends Command
{
    public function handle(SkillMastery $mastery): int
    {
        $pairs = DB::table('exam_attempts')
            ->join('exams', 'exams.id', '=', 'exam_attempts.exam_id')
            ->whereNotNull('exam_attempts.submitted_at')
            ->select('exam_attempts.learner_id', 'exams.course_id')
            ->union(DB::table('learner_element_attempts')
                ->where('kind', 'quiz')
                ->whereNotNull('exam_id')
                ->select('learner_id', 'course_id'))
            ->union(DB::table('teacher_submissions')
                ->join('teacher_grading_items', 'teacher_grading_items.id', '=', 'teacher_submissions.grading_item_id')
                ->where('teacher_submissions.status', 'graded')
                ->select('teacher_submissions.learner_id', 'teacher_grading_items.course_id'))
            ->get();

        foreach ($pairs->groupBy('learner_id') as $learnerId => $rows) {
            $learner = Learner::query()->find($learnerId);

            foreach ($learner === null ? [] : $rows as $row) {
                $mastery->refresh($learner, (int) $row->course_id);
            }
        }

        $this->info('Recalculated the mastery of '.$pairs->pluck('learner_id')->unique()->count().' learner(s).');

        return self::SUCCESS;
    }
}
