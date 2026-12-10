<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

#[Signature('audit:purge {--dry-run : Only count the rows}')]
#[Description('Kalemon retention: archive audit rows older than AUDIT_RETENTION_YEARS to CSV, then delete them.')]
class PurgeAuditLog extends Command
{
    public function handle(): int
    {
        $years = config('kalemon.audit_retention_years');
        if ($years === null || $years < 1) {
            $this->info('Retention is not set: the audit log is kept forever.');

            return self::SUCCESS;
        }

        $cutoff = now()->subYears($years);
        $old = DB::table('audit_logs')->where('occurred_at', '<', $cutoff);
        $count = (clone $old)->count();
        if ($count === 0 || $this->option('dry-run')) {
            $this->info("{$count} row(s) older than {$cutoff->toDateString()}.");

            return self::SUCCESS;
        }

        $path = 'audit-archive/audit-before-'.$cutoff->format('Y-m-d').'-'.now()->format('His').'.csv';
        $stream = fopen('php://temp', 'w+');
        fputcsv($stream, ['id', 'occurred_at', 'actor_id', 'institution_id', 'action', 'category', 'school_category', 'target_type', 'target_id', 'target_label', 'metadata', 'ip_address']);
        (clone $old)->orderBy('id')->chunk(2000, function ($rows) use ($stream): void {
            foreach ($rows as $r) {
                fputcsv($stream, [$r->id, $r->occurred_at, $r->actor_id, $r->institution_id, $r->action, $r->category, $r->school_category, $r->target_type, $r->target_id, $r->target_label, $r->metadata, $r->ip_address]);
            }
        });
        rewind($stream);
        Storage::disk('local')->put($path, $stream);

        DB::transaction(function () use ($old): void {
            DB::table('audit_purge_window')->where('id', 1)->update(['is_open' => true]);
            (clone $old)->delete();
            DB::table('audit_purge_window')->where('id', 1)->update(['is_open' => false]);
        });

        $this->info("Archived {$count} row(s) to storage/app/private/{$path} and deleted them.");

        return self::SUCCESS;
    }
}
