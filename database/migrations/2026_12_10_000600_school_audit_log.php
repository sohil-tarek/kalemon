<?php

use App\Support\SchoolAuditCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * School audit page (/school/audit): the four school categories, indexes for the school's
     * queries, users.gender (for conjugating sentences), and database triggers that make
     * audit_logs append-only: UPDATE is always refused; DELETE only while Kalemon's retention
     * purge holds the audit_purge_window open (audit:purge).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->char('gender', 1)->nullable()->after('name'); // m | f; null = neutral wording
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('school_category', 24)->nullable()->after('category');
            $table->index(['institution_id', 'school_category', 'occurred_at']);
            $table->index(['institution_id', 'actor_id', 'occurred_at']);
        });

        // Backfill before the triggers exist (this is the last update the table ever gets).
        DB::table('audit_logs')->whereNotNull('institution_id')->select(['id', 'action', 'actor_id'])->orderBy('id')
            ->chunkById(1000, function ($rows): void {
                foreach ($rows->groupBy(fn ($r) => SchoolAuditCategory::for($r->action, $r->actor_id === null ? null : (int) $r->actor_id)) as $category => $group) {
                    DB::table('audit_logs')->whereIn('id', $group->pluck('id'))->update(['school_category' => $category]);
                }
            });

        Schema::create('audit_purge_window', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('is_open')->default(false);
        });
        DB::table('audit_purge_window')->insert(['id' => 1, 'is_open' => false]);

        $this->createTriggers();
    }

    public function down(): void
    {
        $this->dropTriggers();
        Schema::dropIfExists('audit_purge_window');
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['institution_id', 'school_category', 'occurred_at']);
            $table->dropIndex(['institution_id', 'actor_id', 'occurred_at']);
            $table->dropColumn('school_category');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('gender');
        });
    }

    private function createTriggers(): void
    {
        $driver = DB::getDriverName();

        try {
            match ($driver) {
                'sqlite' => DB::unprepared(<<<'SQL'
                    CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs
                    BEGIN SELECT RAISE(ABORT, 'audit_logs is append-only'); END;
                    CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs
                    WHEN (SELECT is_open FROM audit_purge_window WHERE id = 1) IS NOT 1
                    BEGIN SELECT RAISE(ABORT, 'audit_logs is append-only'); END;
                    SQL),
                'mysql', 'mariadb' => (function (): void {
                    DB::unprepared("CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only'");
                    DB::unprepared("CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW BEGIN IF COALESCE((SELECT is_open FROM audit_purge_window WHERE id = 1), 0) = 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only'; END IF; END");
                })(),
                'pgsql' => DB::unprepared(<<<'SQL'
                    CREATE OR REPLACE FUNCTION audit_logs_append_only() RETURNS trigger AS $$
                    BEGIN
                        IF TG_OP = 'UPDATE' OR COALESCE((SELECT is_open FROM audit_purge_window WHERE id = 1), false) = false THEN
                            RAISE EXCEPTION 'audit_logs is append-only';
                        END IF;
                        RETURN OLD;
                    END; $$ LANGUAGE plpgsql;
                    CREATE TRIGGER audit_logs_append_only BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION audit_logs_append_only();
                    SQL),
                default => null,
            };
        } catch (Throwable $e) {
            // Some shared hosts refuse CREATE TRIGGER (binary logging without SUPER). The app
            // still refuses changes in the model; `php artisan audit:check` reports this state.
            Log::warning('audit_logs triggers not created: '.$e->getMessage());
        }
    }

    private function dropTriggers(): void
    {
        match (DB::getDriverName()) {
            'sqlite', 'mysql', 'mariadb' => (function (): void {
                DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_update');
                DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_delete');
            })(),
            'pgsql' => DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_append_only ON audit_logs; DROP FUNCTION IF EXISTS audit_logs_append_only();'),
            default => null,
        };
    }
};
