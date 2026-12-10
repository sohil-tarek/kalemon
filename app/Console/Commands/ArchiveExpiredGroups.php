<?php

namespace App\Console\Commands;

use App\Actions\School\ManageGroups;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('groups:archive-expired')]
#[Description('Archive temporary class groups whose end date has passed (their students become «بلا مجموعة»).')]
class ArchiveExpiredGroups extends Command
{
    public function handle(ManageGroups $groups): int
    {
        $this->info('Archived '.$groups->archiveExpired().' expired group(s).');

        return self::SUCCESS;
    }
}
