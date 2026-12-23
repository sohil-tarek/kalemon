<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quiz, recording, writing and game attempts a student sends from the lesson player.
     */
    public function up(): void
    {
        Schema::create('learner_element_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->ulid('lesson_uid');
            $table->ulid('element_uid');
            $table->string('kind', 32);
            $table->json('payload')->nullable();
            $table->decimal('score', 5, 2)->nullable();
            $table->boolean('passed')->nullable();
            $table->timestamps();

            $table->index(['learner_id', 'element_uid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learner_element_attempts');
    }
};
