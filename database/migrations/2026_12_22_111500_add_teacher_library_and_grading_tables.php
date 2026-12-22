<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teacher_session_attendance', function (Blueprint $table) {
            $table->string('note', 240)->nullable()->after('status');
        });

        Schema::table('teacher_threads', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('last_message_at');
        });

        Schema::create('teacher_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('institution_members')->cascadeOnDelete();
            $table->string('purpose', 32);
            $table->string('path', 500);
            $table->string('mime', 120);
            $table->unsignedInteger('size');
            $table->unsignedInteger('duration_sec')->nullable();
            $table->timestamps();
        });

        Schema::create('teacher_grading_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('institution_members')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lesson_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 190);
            $table->text('prompt')->nullable();
            $table->foreignId('prompt_audio_upload_id')->nullable()->constrained('teacher_uploads')->nullOnDelete();
            $table->foreignId('prompt_example_upload_id')->nullable()->constrained('teacher_uploads')->nullOnDelete();
            $table->json('response_types');
            $table->json('limits')->nullable();
            $table->string('grading_mode', 24);
            $table->unsignedTinyInteger('max_attempts')->default(8);
            $table->boolean('counts_toward_mastery')->default(false);
            $table->string('after_item_id', 40)->nullable();
            $table->boolean('published')->default(false);
            $table->timestamps();
        });

        Schema::create('teacher_grading_criteria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_grading_item_id')->constrained()->cascadeOnDelete();
            $table->string('label', 190);
            $table->unsignedSmallInteger('sort_order')->default(0);
        });

        Schema::create('teacher_grading_item_groups', function (Blueprint $table) {
            $table->foreignId('teacher_grading_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_group_id')->constrained()->cascadeOnDelete();
            $table->primary(['teacher_grading_item_id', 'learner_group_id'], 'grading_item_group_pk');
        });

        Schema::create('teacher_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('grading_item_id')->constrained('teacher_grading_items')->cascadeOnDelete();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_task_id')->nullable()->constrained('teacher_tasks')->nullOnDelete();
            $table->string('type', 16);
            $table->unsignedTinyInteger('attempt')->default(1);
            $table->string('status', 24)->default('pending');
            $table->text('body')->nullable();
            $table->string('audio_url', 500)->nullable();
            $table->unsignedInteger('duration_sec')->nullable();
            $table->json('grade')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('graded_at')->nullable();
            $table->foreignId('graded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['institution_id', 'status']);
        });

        Schema::create('teacher_quizzes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('institution_members')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lesson_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 190);
            $table->string('kind', 16);
            $table->unsignedSmallInteger('duration_min')->nullable();
            $table->json('questions')->nullable();
            $table->boolean('published')->default(false);
            $table->timestamp('closes_at')->nullable();
            $table->timestamps();
        });

        Schema::create('teacher_quiz_groups', function (Blueprint $table) {
            $table->foreignId('teacher_quiz_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_group_id')->constrained()->cascadeOnDelete();
            $table->primary(['teacher_quiz_id', 'learner_group_id']);
        });

        Schema::create('teacher_resources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('institution_members')->cascadeOnDelete();
            $table->foreignId('course_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lesson_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('upload_id')->nullable()->constrained('teacher_uploads')->nullOnDelete();
            $table->string('title', 190);
            $table->string('kind', 16);
            $table->string('url', 500)->nullable();
            $table->boolean('published')->default(false);
            $table->string('school_library', 16)->default('none');
            $table->timestamps();
        });

        Schema::create('teacher_resource_groups', function (Blueprint $table) {
            $table->foreignId('teacher_resource_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_group_id')->constrained()->cascadeOnDelete();
            $table->primary(['teacher_resource_id', 'learner_group_id']);
        });

        Schema::create('teacher_message_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('institution_members')->cascadeOnDelete();
            $table->string('title', 120);
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_message_templates');
        Schema::dropIfExists('teacher_resource_groups');
        Schema::dropIfExists('teacher_resources');
        Schema::dropIfExists('teacher_quiz_groups');
        Schema::dropIfExists('teacher_quizzes');
        Schema::dropIfExists('teacher_submissions');
        Schema::dropIfExists('teacher_grading_item_groups');
        Schema::dropIfExists('teacher_grading_criteria');
        Schema::dropIfExists('teacher_grading_items');
        Schema::dropIfExists('teacher_uploads');

        Schema::table('teacher_threads', function (Blueprint $table) {
            $table->dropColumn('archived_at');
        });
        Schema::table('teacher_session_attendance', function (Blueprint $table) {
            $table->dropColumn('note');
        });
    }
};
