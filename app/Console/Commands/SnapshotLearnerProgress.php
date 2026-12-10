<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\Division;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('reports:snapshot-progress')]
#[Description('Store today\'s position (in levels) of every school student in each course — the rollup the growth reports read.')]
class SnapshotLearnerProgress extends Command
{
    public function handle(): int
    {
        $levels = Course::query()->whereNotNull('published_version_id')->get(['id', 'published_version_id'])
            ->mapWithKeys(fn (Course $c): array => [$c->id => max(1, Division::query()->inVersion($c->published_version_id)->count())]);
        $today = now()->toDateString();
        $count = 0;

        DB::table('enrollments')
            ->join('learners', 'learners.id', '=', 'enrollments.learner_id')
            ->whereNotNull('learners.institution_id')
            ->where('enrollments.status', 'active')
            ->select('enrollments.learner_id', 'enrollments.course_id', 'enrollments.progress_percent')
            ->orderBy('enrollments.id')
            ->chunk(1000, function ($rows) use ($levels, $today, &$count): void {
                $insert = [];
                foreach ($rows as $row) {
                    $insert[] = [
                        'learner_id' => $row->learner_id,
                        'course_id' => $row->course_id,
                        'day' => $today,
                        'level_position' => round((float) $row->progress_percent / 100 * ($levels[$row->course_id] ?? 1), 3),
                    ];
                }
                DB::table('learner_progress_days')->upsert($insert, ['learner_id', 'course_id', 'day'], ['level_position']);
                $count += count($insert);
            });

        $this->info("Stored {$count} progress snapshot(s).");

        return self::SUCCESS;
    }
}
