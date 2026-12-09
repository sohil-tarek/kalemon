<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * School portal · teachers page: supervisor flag, where the teacher came from, a kept
     * counter of answers waiting for grading, the courses a teacher teaches, and one imports
     * table for students and teachers.
     */
    public function up(): void
    {
        Schema::table('institution_members', function (Blueprint $table) {
            // «معلم مسؤول»: follows self-paced learners. A real permission, managed from the
            // teachers page (not the roles page) — see SchoolPermissions::isSupervisor().
            $table->boolean('is_supervisor')->default(false)->after('status');
            $table->string('source', 16)->default('manual')->after('is_supervisor'); // MemberSource: manual, invite, csv_import
            // Kept counter (not counted per request). Filled by grading, built later.
            $table->unsignedInteger('pending_grading_count')->default(0)->after('source');
        });

        // Members that existed before were all invited.
        DB::table('institution_members')->update(['source' => 'invite']);

        Schema::create('institution_member_course', function (Blueprint $table) {
            $table->foreignId('institution_member_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained();

            $table->primary(['institution_member_id', 'course_id']);
        });

        Schema::rename('student_imports', 'school_imports');

        Schema::table('school_imports', function (Blueprint $table) {
            $table->string('kind', 16)->default('students')->after('institution_id'); // students, teachers
        });
    }

    public function down(): void
    {
        Schema::table('school_imports', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
        Schema::rename('school_imports', 'student_imports');
        Schema::dropIfExists('institution_member_course');
        Schema::table('institution_members', function (Blueprint $table) {
            $table->dropColumn(['is_supervisor', 'source', 'pending_grading_count']);
        });
    }
};
