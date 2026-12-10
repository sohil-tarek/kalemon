<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * School portal · reports: daily rollups the reports read (never the base tables), per-school
     * report settings, a grade on groups (so grade / stage scopes can be enforced), and scheduled
     * reports.
     */
    public function up(): void
    {
        // One row per student per day with any activity (written on login / requests).
        Schema::create('learner_activity_days', function (Blueprint $table) {
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->nullable()->constrained();
            $table->date('day');

            $table->primary(['learner_id', 'day']);
            $table->index(['institution_id', 'day']);
        });

        // A daily snapshot of where each student is in each course, in levels (1.5 = half of level 2).
        Schema::create('learner_progress_days', function (Blueprint $table) {
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained();
            $table->date('day');
            $table->decimal('level_position', 6, 3);

            $table->primary(['learner_id', 'course_id', 'day']);
            $table->index(['course_id', 'day']);
        });

        Schema::table('institutions', function (Blueprint $table) {
            $table->decimal('report_growth_threshold', 4, 2)->default(0.5)->after('staff_seats'); // «نصف مستوى»
            $table->unsignedTinyInteger('report_weekly_days_target')->default(3)->after('report_growth_threshold');
        });

        Schema::table('learner_groups', function (Blueprint $table) {
            $table->unsignedTinyInteger('grade_level')->nullable()->after('teaching_mode'); // 1–12, for grade / stage scopes
        });

        Schema::create('report_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained();
            $table->string('report_id', 8);                      // R-30 … R-36
            $table->string('frequency', 16);                     // weekly, monthly, quarterly
            $table->string('format', 8);                         // pdf, xlsx
            $table->unsignedTinyInteger('weekday')->nullable();  // 0 = Sunday … 6 (weekly only)
            $table->string('send_time', 5)->default('07:00');    // HH:MM in the school's timezone
            $table->json('recipient_ids');                       // institution_members ids (staff only)
            $table->json('filters');                             // snapshot, never a reference
            $table->string('status', 16)->default('active');     // active, paused
            $table->string('paused_reason', 32)->nullable();     // manual, no_recipients
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['status', 'next_run_at']);
            $table->index('institution_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_schedules');
        Schema::table('learner_groups', function (Blueprint $table) {
            $table->dropColumn('grade_level');
        });
        Schema::table('institutions', function (Blueprint $table) {
            $table->dropColumn(['report_growth_threshold', 'report_weekly_days_target']);
        });
        Schema::dropIfExists('learner_progress_days');
        Schema::dropIfExists('learner_activity_days');
    }
};
