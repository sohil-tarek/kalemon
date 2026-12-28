<?php

namespace App\Console\Commands;

use App\Actions\Assessment\RelinkQuestionSkills as RelinkAction;
use App\Models\Course;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('questions:relink-skills {courses* : Course ids} {--apply : Save the changes (without it: preview only)}')]
#[Description('Link bank questions to the skill they really test, adding the missing outcomes. Previews unless --apply is given.')]
class RelinkQuestionSkills extends Command
{
    public function handle(RelinkAction $relink): int
    {
        $apply = (bool) $this->option('apply');

        foreach (Course::query()->findMany($this->argument('courses')) as $course) {
            try {
                $plan = $relink->plan($course);
            } catch (RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->show($course, $plan);

            if ($apply) {
                $relink->apply($course, $plan);
                $this->info('Saved.');
            }
        }

        $this->newLine();
        $this->line($apply
            ? 'Now run: php artisan mastery:recalculate'
            : 'Preview only: nothing was saved. Add --apply to save it.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function show(Course $course, array $plan): void
    {
        $this->newLine();
        $this->info("Course {$course->id} · {$course->code}");
        $this->table(['Change', 'Count'], [
            ['New unit outcomes', count($plan['unit_outcomes'])],
            ['New lesson outcomes', count($plan['lesson_outcomes'])],
            ['Questions moved', count($plan['moves'])],
            ['Questions already right', $plan['kept']],
            ['Left as they are (should be replaced)', $plan['replace']->count()],
        ]);
        $this->table(['From', 'To', 'Questions'], collect($plan['moves'])
            ->countBy(fn (array $move): string => $move['from'].'|'.$move['to'])
            ->sortDesc()
            ->map(fn (int $count, string $pair): array => [...explode('|', $pair), $count])
            ->values()
            ->all());

        if ($this->output->isVerbose()) {
            foreach ($plan['unit_outcomes'] as $row) {
                $this->line("  + {$row['code']}  {$row['text']}");
            }

            foreach ($plan['lesson_outcomes'] as $row) {
                $this->line("  + {$row['lesson']->code} ({$row['axis']->code})  {$row['text']}");
            }
        }
    }
}
