<?php

namespace App\Console\Commands;

use Database\Seeders\FakeSchoolListsSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('kalemon:fake-school-lists')]
#[Description('Add factory data for the school lists so pagination and filters can be tested')]
class FakeSchoolLists extends Command
{
    public function handle(): int
    {
        $this->call('db:seed', [
            '--class' => FakeSchoolListsSeeder::class,
            '--force' => true,
        ]);

        return self::SUCCESS;
    }
}
