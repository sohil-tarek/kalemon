<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Teacher portal: tasks, sessions, posts, messages, and badge-grant details.
     */
    public function up(): void
    {
        Schema::table('badge_awards', function (Blueprint $table) {
            $table->foreignId('learner_group_id')->nullable()->after('learner_id')->constrained()->nullOnDelete();
            $table->string('reason', 480)->nullable()->after('awarded_by');
            $table->timestamp('revocable_until')->nullable()->after('awarded_at');
            $table->timestamp('revoked_at')->nullable()->after('revocable_until');
        });

        Schema::create('teacher_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_member_id')->constrained('institution_members')->cascadeOnDelete();
            $table->string('item_id', 40);
            $table->string('item_kind', 16); // element | exam
            $table->string('title', 190);
            $table->string('kind', 16); // core | review | remedial
            $table->string('audience', 16); // all | selected
            $table->timestamp('start_at');
            $table->timestamp('due_at')->nullable();
            $table->timestamps();

            $table->index(['learner_group_id', 'start_at']);
            $table->index(['institution_id', 'item_id']);
        });

        Schema::create('teacher_task_students', function (Blueprint $table) {
            $table->foreignId('teacher_task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->primary(['teacher_task_id', 'learner_id']);
        });

        Schema::create('teacher_task_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->string('state', 24); // done | done_late | opened_incomplete | not_started
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['teacher_task_id', 'learner_id']);
        });

        Schema::create('teacher_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_member_id')->constrained('institution_members')->cascadeOnDelete();
            $table->uuid('series_id')->nullable();
            $table->string('title', 190);
            $table->timestamp('start_at');
            $table->timestamp('end_at');
            $table->string('mode', 16); // virtual | onsite
            $table->string('room', 80)->nullable();
            $table->boolean('recorded')->default(true);
            $table->string('join_url', 500)->nullable();
            $table->string('recording_url', 500)->nullable();
            $table->timestamps();

            $table->index(['learner_group_id', 'start_at']);
            $table->index('series_id');
        });

        Schema::create('teacher_session_attendance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16); // present | late | absent
            $table->timestamp('watched_recording_at')->nullable();
            $table->timestamps();

            $table->unique(['teacher_session_id', 'learner_id']);
        });

        Schema::create('teacher_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_member_id')->constrained('institution_members')->cascadeOnDelete();
            $table->text('body');
            $table->string('type', 16); // announcement | reminder
            $table->boolean('to_guardians')->default(false);
            $table->timestamps();

            $table->index(['learner_group_id', 'created_at']);
        });

        Schema::create('teacher_post_reads', function (Blueprint $table) {
            $table->foreignId('teacher_post_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->timestamp('read_at');
            $table->primary(['teacher_post_id', 'learner_id']);
        });

        Schema::create('teacher_threads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_member_id')->constrained('institution_members')->cascadeOnDelete();
            $table->foreignId('learner_group_id')->nullable()->constrained()->nullOnDelete();
            $table->string('participant_role', 16); // student | guardian
            $table->foreignId('participant_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('learner_id')->nullable()->constrained()->nullOnDelete();
            $table->string('subject', 190);
            $table->boolean('request_read_receipt')->default(false);
            $table->timestamp('teacher_read_at')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->index(['teacher_member_id', 'last_message_at']);
        });

        Schema::create('teacher_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_thread_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('direction', 8); // in | out
            $table->text('body');
            $table->string('original_locale', 8)->default('ar');
            $table->text('translation')->nullable();
            $table->string('delivered_locale', 8)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['teacher_thread_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_messages');
        Schema::dropIfExists('teacher_threads');
        Schema::dropIfExists('teacher_post_reads');
        Schema::dropIfExists('teacher_posts');
        Schema::dropIfExists('teacher_session_attendance');
        Schema::dropIfExists('teacher_sessions');
        Schema::dropIfExists('teacher_task_progress');
        Schema::dropIfExists('teacher_task_students');
        Schema::dropIfExists('teacher_tasks');

        Schema::table('badge_awards', function (Blueprint $table) {
            $table->dropConstrainedForeignId('learner_group_id');
            $table->dropColumn(['reason', 'revocable_until', 'revoked_at']);
        });
    }
};
