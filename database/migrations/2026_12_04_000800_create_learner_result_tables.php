<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Exam attempts, answers and outcome mastery. See docs/database.md §7.
     */
    public function up(): void
    {
        Schema::create('exam_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_id')->constrained();
            $table->foreignId('learner_id')->constrained();
            $table->foreignId('course_version_id')->constrained(); // the version the learner saw
            $table->unsignedTinyInteger('attempt_no');
            $table->decimal('score', 5, 2)->nullable();
            $table->boolean('passed')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->unique(['exam_id', 'learner_id', 'attempt_no']);
            $table->index('learner_id');
        });

        Schema::create('attempt_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_attempt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->json('answer')->nullable();
            $table->boolean('is_correct')->nullable();
            $table->timestamp('answered_at')->nullable();

            $table->unique(['exam_attempt_id', 'question_id']);
        });

        Schema::create('outcome_mastery', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->ulid('unit_outcome_uid');
            $table->decimal('mastery_level', 5, 2)->default(0);
            $table->timestamp('updated_at')->nullable();

            $table->unique(['learner_id', 'unit_outcome_uid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outcome_mastery');
        Schema::dropIfExists('attempt_answers');
        Schema::dropIfExists('exam_attempts');
    }
};
