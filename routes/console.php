<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Temporary class groups are archived the day after their end date (school portal · groups).
Schedule::command('groups:archive-expired')->dailyAt('00:10');

// Queued emails (invitations, email confirmations, credentials) are sent by the same cron that
// runs the scheduler, so no separate queue worker is needed on the server.
Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=3')->everyMinute()->withoutOverlapping();

// School reports: the daily progress rollup, and the scheduled report emails.
Schedule::command('reports:snapshot-progress')->dailyAt('00:30');
Schedule::command('reports:send-scheduled')->everyFiveMinutes()->withoutOverlapping();

// Certificates of level / course completion (mastery ≥ the school threshold), hourly.
Schedule::command('certificates:issue-auto')->hourlyAt(20)->withoutOverlapping();

// Audit log retention (Kalemon's decision; does nothing while AUDIT_RETENTION_YEARS is empty).
Schedule::command('audit:purge')->monthlyOn(1, '03:10');
