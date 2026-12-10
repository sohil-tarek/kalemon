<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * School portal · badges and certificates (/school/badges): the school's own badges, the
     * platform badges a school stopped, the school policies and template, certificates with
     * their download / share events, and the database notifications teachers receive.
     */
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->string('badge_upload_policy', 16)->default('with_approval')->after('report_weekly_days_target');        // none | with_approval | free
            $table->string('certificate_issue_policy', 24)->default('teacher_with_approval')->after('badge_upload_policy'); // teacher_free | teacher_with_approval | admin_only
            $table->json('certificate_types')->nullable()->after('certificate_issue_policy');   // {"level_completion": true, …}; null = all on
            $table->json('certificate_template')->nullable()->after('certificate_types');
            $table->decimal('level_mastery_threshold', 5, 2)->default(80)->after('certificate_template'); // % per outcome
        });

        Schema::create('school_badges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('criteria', 300)->nullable();                 // «متى تُمنح؟»
            $table->string('color', 7)->nullable();                      // #RRGGBB
            $table->string('image_url', 500)->nullable();
            $table->string('status', 16)->default('available');          // available | stopped
            $table->string('approval_status', 16)->default('approved');  // pending | approved | rejected
            $table->string('rejection_note', 500)->nullable();
            $table->foreignId('uploaded_by_member_id')->nullable()->constrained('institution_members')->nullOnDelete(); // a teacher
            $table->boolean('no_real_faces_pledge')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['institution_id', 'approval_status', 'status']);
        });

        // A platform (Kalemon) badge stopped by one school only; the badge itself is untouched.
        Schema::create('school_badge_stops', function (Blueprint $table) {
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('badge_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stopped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('stopped_at');

            $table->primary(['institution_id', 'badge_id']);
        });

        Schema::table('badge_awards', function (Blueprint $table) {
            $table->foreignId('badge_id')->nullable()->change();
            $table->foreignId('school_badge_id')->nullable()->after('badge_id')->constrained()->nullOnDelete();
            $table->index('school_badge_id');
        });

        Schema::create('certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_group_id')->nullable()->constrained()->nullOnDelete();
            $table->string('student_name', 150);                     // as printed
            $table->string('group_name', 150)->nullable();
            $table->foreignId('course_id')->nullable()->constrained()->nullOnDelete();
            $table->ulid('division_uid')->nullable();                 // the level / stage, for level_completion
            $table->string('type', 24);                              // level_completion | course_completion | excellence
            $table->string('title', 150);
            $table->string('description', 500);
            $table->string('issued_by_type', 16);                     // system | teacher | admin
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approval_status', 16)->default('approved'); // pending | approved | rejected
            $table->string('rejection_note', 500)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('issued_at')->nullable();               // null until approved
            $table->string('status', 16)->default('new');            // new | downloaded | shared
            $table->json('template');                                // snapshot at issue: colors, school name, signatories
            $table->string('share_token', 64)->nullable()->unique();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['institution_id', 'approval_status', 'issued_at']);
            $table->index(['learner_id', 'type', 'course_id']);
        });

        Schema::create('certificate_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_id')->constrained()->cascadeOnDelete();
            $table->string('event', 16);                             // downloaded | shared
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_type', 16)->nullable();            // school | guardian | student
            $table->timestamp('occurred_at');

            $table->index(['certificate_id', 'event']);
        });

        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('type');
                $table->morphs('notifiable');
                $table->text('data');
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_events');
        Schema::dropIfExists('certificates');
        Schema::table('badge_awards', function (Blueprint $table) {
            $table->dropConstrainedForeignId('school_badge_id');
        });
        Schema::dropIfExists('school_badge_stops');
        Schema::dropIfExists('school_badges');
        Schema::table('institutions', function (Blueprint $table) {
            $table->dropColumn(['badge_upload_policy', 'certificate_issue_policy', 'certificate_types', 'certificate_template', 'level_mastery_threshold']);
        });
    }
};
