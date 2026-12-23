<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Student portal state the module and lesson-player specs need: preferences, stars,
     * element opens, review cards, Can-Do self-ratings, and learner uploads.
     */
    public function up(): void
    {
        Schema::table('learners', function (Blueprint $table) {
            $table->foreignId('active_course_id')->nullable()->after('institution_id')->constrained('courses')->nullOnDelete();
            $table->unsignedInteger('stars')->default(0)->after('active_course_id');
            $table->string('gloss_lang', 8)->default('en')->after('stars');
            $table->string('timezone', 64)->nullable()->after('gloss_lang');
        });

        Schema::create('learner_element_starts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->ulid('lesson_uid');
            $table->ulid('element_uid');
            $table->timestamp('started_at');
            $table->timestamps();

            $table->unique(['learner_id', 'element_uid']);
        });

        Schema::create('learner_review_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vocabulary_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('interval_days')->default(1);
            $table->unsignedSmallInteger('known_count')->default(0);
            $table->timestamp('due_at');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['learner_id', 'vocabulary_item_id']);
            $table->index(['learner_id', 'due_at']);
        });

        Schema::create('learner_can_do_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->ulid('lesson_outcome_uid');
            $table->string('rating', 16);
            $table->timestamps();

            $table->unique(['learner_id', 'lesson_outcome_uid']);
        });

        Schema::create('learner_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->nullable()->constrained()->nullOnDelete();
            $table->string('purpose', 40);
            $table->string('path');
            $table->string('mime', 80);
            $table->unsignedInteger('size');
            $table->unsignedInteger('duration_sec')->nullable();
            $table->timestamps();
        });

        Schema::table('teacher_threads', function (Blueprint $table) {
            $table->timestamp('student_read_at')->nullable()->after('teacher_read_at');
        });

        Schema::table('teacher_messages', function (Blueprint $table) {
            $table->string('audio_url', 500)->nullable()->after('body');
            $table->unsignedInteger('duration_sec')->nullable()->after('audio_url');
        });

        Schema::table('support_tickets', function (Blueprint $table) {
            $table->string('topic', 40)->nullable()->after('reason');
            $table->text('body')->nullable()->after('topic');
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->dropColumn(['topic', 'body']);
        });

        Schema::table('teacher_messages', function (Blueprint $table) {
            $table->dropColumn(['audio_url', 'duration_sec']);
        });

        Schema::table('teacher_threads', function (Blueprint $table) {
            $table->dropColumn('student_read_at');
        });

        Schema::dropIfExists('learner_uploads');
        Schema::dropIfExists('learner_can_do_ratings');
        Schema::dropIfExists('learner_review_cards');
        Schema::dropIfExists('learner_element_starts');

        Schema::table('learners', function (Blueprint $table) {
            $table->dropConstrainedForeignId('active_course_id');
            $table->dropColumn(['stars', 'gloss_lang', 'timezone']);
        });
    }
};
