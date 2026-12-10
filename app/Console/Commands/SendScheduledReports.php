<?php

namespace App\Console\Commands;

use App\Actions\School\ManageReportSchedules;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('reports:send-scheduled')]
#[Description('Email the scheduled school reports that are due.')]
class SendScheduledReports extends Command
{
    public function handle(ManageReportSchedules $schedules): int
    {
        $this->info('Sent '.$schedules->sendDue().' report email(s).');

        return self::SUCCESS;
    }
}
