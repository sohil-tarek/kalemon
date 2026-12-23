<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One completed lesson element per student. The element uid stays the same across course versions.
     */
    public function up(): void
    {
        Schema::create('learner_element_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->ulid('lesson_uid');
            $table->ulid('element_uid');
            $table->timestamp('completed_at');
            $table->timestamps();

            $table->unique(['learner_id', 'element_uid']);
            $table->index(['learner_id', 'course_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learner_element_progress');
    }
};
