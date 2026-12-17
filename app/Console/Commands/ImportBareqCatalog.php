<?php

namespace App\Console\Commands;

use Database\Seeders\BareqCatalogSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('kalemon:import-bareq-catalog')]
#[Description('Load the Bareq level catalog (levels, units and lessons, no activity elements) into course BQ')]
class ImportBareqCatalog extends Command
{
    public function handle(): int
    {
        $this->call('db:seed', [
            '--class' => BareqCatalogSeeder::class,
            '--force' => true,
        ]);

        return self::SUCCESS;
    }
}
