<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lesson elements (versioned; created after exams because a quiz element
     * points to an exam) and the element ↔ vocabulary pivot.
     * See docs/database.md §5.
     */
    public function up(): void
    {
        Schema::create('lesson_elements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_version_id')->constrained();
            $table->ulid('uid');
            $table->string('status', 32)->default('draft');    // ContentStatus
            $table->foreignId('lesson_id')->constrained();
            $table->foreignId('content_type_id')->constrained();
            $table->foreignId('lesson_outcome_id')->nullable()->constrained(); // required before publish (rule 7)
            $table->string('title', 190);
            $table->string('phase', 32);                       // ElementPhase
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->json('data')->nullable();                  // values keyed by content_type_fields.field_key
            $table->foreignId('exam_id')->nullable()->constrained()->nullOnDelete(); // "اختبر نفسك"
            $table->timestamps();

            $table->unique(['course_version_id', 'uid']);
            $table->index('uid');
            $table->index(['lesson_id', 'phase', 'sort_order']);
        });

        Schema::create('element_vocabulary', function (Blueprint $table) {
            $table->foreignId('lesson_element_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vocabulary_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->primary(['lesson_element_id', 'vocabulary_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('element_vocabulary');
        Schema::dropIfExists('lesson_elements');
    }
};
