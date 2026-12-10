<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('audit:check')]
#[Description('Check that the database itself refuses changes to audit_logs (append-only triggers).')]
class CheckAuditLog extends Command
{
    public function handle(): int
    {
        $id = DB::table('audit_logs')->value('id');
        if ($id === null) {
            $this->warn('audit_logs is empty: nothing to try.');

            return self::SUCCESS;
        }

        $refused = function (callable $attempt): bool {
            DB::beginTransaction();
            try {
                $attempt();

                return false;
            } catch (Throwable) {
                return true;
            } finally {
                DB::rollBack();
            }
        };

        $update = $refused(fn () => DB::table('audit_logs')->where('id', $id)->update(['target_label' => 'x']));
        $delete = $refused(fn () => DB::table('audit_logs')->where('id', $id)->delete());

        $this->line('UPDATE refused: '.($update ? 'yes' : 'NO'));
        $this->line('DELETE refused: '.($delete ? 'yes' : 'NO'));

        if (! $update || ! $delete) {
            $this->error('The database triggers are missing. Re-run the migration with a database user allowed to CREATE TRIGGER.');

            return self::FAILURE;
        }

        $this->info('audit_logs is append-only in the database.');

        return self::SUCCESS;
    }
}
