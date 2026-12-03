<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Versioned content tree: divisions → units → unit_outcomes → lessons → lesson_outcomes,
     * plus the per-division vocabulary list. lesson_elements is created after exams.
     *
     * Every versioned row has course_version_id + a ULID `uid` that stays the same
     * when a draft is copied from the published version. See docs/database.md §5.
     */
    public function up(): void
    {
        Schema::create('divisions', function (Blueprint $table) {
            $this->versioned($table);
            $table->string('code', 20);                        // L1, KG1, G5
            $table->string('name', 150);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_visible_to_students')->default(false); // rule 9
            $table->timestamps();

            $table->unique(['course_version_id', 'code']);
        });

        Schema::create('units', function (Blueprint $table) {
            $this->versioned($table, changeState: true);
            $table->foreignId('division_id')->constrained();
            $table->string('code', 20);                        // L1-01
            $table->string('title', 190);
            $table->foreignId('dominant_axis_id')->nullable()->constrained('axes');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('introduced_in_version_id')->nullable()->constrained('course_versions');
            $table->timestamps();

            $table->unique(['course_version_id', 'code']);
            $table->index(['division_id', 'sort_order']);
        });

        Schema::create('unit_outcomes', function (Blueprint $table) {
            $this->versioned($table);
            $table->foreignId('unit_id')->constrained();
            $table->foreignId('axis_id')->constrained('axes');
            $table->string('code', 40);                        // B-L1-01.L
            $table->text('text');
            $table->timestamps();

            $table->unique(['unit_id', 'axis_id']);            // rule 2: one outcome per axis per unit
            $table->unique(['course_version_id', 'code']);
        });

        Schema::create('lessons', function (Blueprint $table) {
            $this->versioned($table, changeState: true);
            $table->foreignId('unit_id')->constrained();
            $table->string('code', 30);
            $table->string('title', 190);
            $table->string('function', 32)->default('core');   // LessonFunction: core, enrichment
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['unit_id', 'sort_order']);
        });

        Schema::create('lesson_outcomes', function (Blueprint $table) {
            $this->versioned($table);
            $table->foreignId('lesson_id')->constrained();
            $table->foreignId('unit_outcome_id')->constrained(); // "feeds"; axis comes from here
            $table->unsignedSmallInteger('number');
            $table->text('text');
            $table->timestamps();

            $table->unique(['lesson_id', 'number']);
        });

        Schema::create('vocabulary_items', function (Blueprint $table) {
            $this->versioned($table);
            $table->foreignId('division_id')->constrained();
            $table->string('word', 100);
            $table->string('word_vocalized', 150)->nullable();
            $table->foreignId('image_media_id')->nullable()->constrained('media_assets');
            $table->foreignId('audio_media_id')->nullable()->constrained('media_assets');
            $table->boolean('has_human_audio')->default(false); // blocking publish check (rule 7)
            $table->timestamps();

            $table->index(['division_id', 'word']);
        });
    }

    /** Columns shared by every versioned content table. */
    private function versioned(Blueprint $table, bool $changeState = false): void
    {
        $table->id();
        $table->foreignId('course_version_id')->constrained();
        $table->ulid('uid');
        $table->string('status', 32)->default('draft');       // ContentStatus: draft, published, archived
        if ($changeState) {
            $table->string('change_state', 32)->default('added'); // ChangeState: unchanged, added, modified
        }
        $table->unique(['course_version_id', 'uid']);
        $table->index('uid');                                  // cross-version lookups
    }

    public function down(): void
    {
        Schema::dropIfExists('vocabulary_items');
        Schema::dropIfExists('lesson_outcomes');
        Schema::dropIfExists('lessons');
        Schema::dropIfExists('unit_outcomes');
        Schema::dropIfExists('units');
        Schema::dropIfExists('divisions');
    }
};
