<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The skill a grading item raises when it counts toward mastery. NULL = by what the student sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teacher_grading_items', function (Blueprint $table): void {
            $table->string('skill', 24)->nullable()->after('counts_toward_mastery'); // SkillMastery::SKILLS
        });
    }

    public function down(): void
    {
        Schema::table('teacher_grading_items', function (Blueprint $table): void {
            $table->dropColumn('skill');
        });
    }
};
