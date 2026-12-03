<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Question bank and exams. They are version-independent: they point to
     * content by `uid`, so they keep working across course versions.
     * See docs/database.md §7.
     */
    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained();
            $table->ulid('lesson_outcome_uid');
            $table->ulid('unit_outcome_uid');                  // denormalised for auto-draw quotas
            $table->foreignId('axis_id')->constrained('axes'); // denormalised for filters
            $table->string('type', 32);                        // QuestionType
            $table->text('prompt');
            $table->foreignId('prompt_audio_media_id')->nullable()->constrained('media_assets');
            $table->string('status', 32)->default('draft');    // ContentStatus
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['course_id', 'unit_outcome_uid', 'status']); // bank readiness (rule 15)
            $table->index('lesson_outcome_uid');
        });

        Schema::create('question_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->string('text', 500)->nullable();
            $table->foreignId('media_id')->nullable()->constrained('media_assets');
            $table->boolean('is_correct')->default(false);
            $table->unsignedSmallInteger('correct_position')->nullable(); // ordering
            $table->string('match_key', 20)->nullable();                  // matching
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('exams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained();
            $table->string('title', 190);
            $table->string('scope', 32);                       // ExamScope: lesson, unit, division
            $table->ulid('division_uid')->nullable();
            $table->ulid('unit_uid')->nullable();
            $table->ulid('lesson_uid')->nullable();
            $table->string('selection_method', 32);            // ExamSelection: auto_by_outcomes, manual
            $table->unsignedTinyInteger('pass_threshold')->default(70);
            $table->unsignedTinyInteger('max_attempts')->default(3);
            $table->unsignedSmallInteger('time_limit_minutes')->nullable(); // null = no timer
            $table->boolean('shuffle_questions')->default(true);
            $table->boolean('counts_toward_mastery')->default(true);
            $table->string('status', 32)->default('draft');    // ContentStatus
            $table->foreignId('duplicated_from_id')->nullable()->constrained('exams')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['course_id', 'scope', 'status']);
        });

        Schema::create('exam_outcome_quotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->ulid('unit_outcome_uid');
            $table->unsignedSmallInteger('question_count');

            $table->unique(['exam_id', 'unit_outcome_uid']);
        });

        Schema::create('exam_questions', function (Blueprint $table) {
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained();
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->primary(['exam_id', 'question_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_questions');
        Schema::dropIfExists('exam_outcome_quotas');
        Schema::dropIfExists('exams');
        Schema::dropIfExists('question_options');
        Schema::dropIfExists('questions');
    }
};
