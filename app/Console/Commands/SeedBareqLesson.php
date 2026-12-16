<?php

namespace App\Console\Commands;

use Database\Seeders\BareqSampleLessonSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('kalemon:seed-bareq-lesson')]
#[Description('Load the Bareq level-1 sample lesson (صوت م, 16 activities) into the demo course')]
class SeedBareqLesson extends Command
{
    public function handle(): int
    {
        $this->call('db:seed', [
            '--class' => BareqSampleLessonSeeder::class,
            '--force' => true,
        ]);

        return self::SUCCESS;
    }
}
