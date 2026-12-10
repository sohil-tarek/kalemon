<?php

namespace App\Console\Commands;

use App\Actions\School\ManageCertificates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('certificates:issue-auto')]
#[Description('Issue level / course completion certificates to school students who mastered them.')]
class IssueAutomaticCertificates extends Command
{
    public function handle(ManageCertificates $certificates): int
    {
        $this->info('Issued '.$certificates->autoIssue().' certificate(s).');

        return self::SUCCESS;
    }
}
