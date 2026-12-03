<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Learners (school students + independent learners in one table), class groups,
     * enrollments. See docs/database.md §3.
     *
     * Note: the table is `learner_groups`, not `groups`, because GROUPS is a
     * reserved word in MySQL 8.
     */
    public function up(): void
    {
        Schema::create('learners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained();   // only if the learner logs in
            $table->foreignId('institution_id')->nullable()->constrained();      // null = independent learner
            $table->foreignId('guardian_id')->nullable()->constrained('users');  // required for independent minors
            $table->string('name', 150);
            $table->unsignedSmallInteger('birth_year')->nullable();
            $table->boolean('is_adult')->default(false);
            $table->char('country_code', 2)->nullable();
            $table->foreign('country_code')->references('code')->on('countries');
            $table->string('status', 32)->default('pending_invite'); // LearnerStatus
            $table->timestamp('last_active_at')->nullable();
            $table->timestamps();

            $table->index(['institution_id', 'status']);              // student-seat check (rule 12)
            $table->index('last_active_at');
        });

        Schema::create('learner_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained();
            $table->foreignId('course_id')->constrained();
            $table->string('name', 150);
            $table->string('teaching_mode', 32)->default('hybrid'); // TeachingMode
            $table->timestamps();
        });

        Schema::create('learner_group_learner', function (Blueprint $table) {
            $table->foreignId('learner_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();

            $table->primary(['learner_group_id', 'learner_id']);
        });

        Schema::create('learner_group_teacher', function (Blueprint $table) {
            $table->foreignId('learner_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_member_id')->constrained()->cascadeOnDelete();

            $table->primary(['learner_group_id', 'institution_member_id']);
        });

        Schema::create('enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained();
            $table->foreignId('course_id')->constrained();
            $table->ulid('current_division_uid')->nullable();
            $table->ulid('current_unit_uid')->nullable();
            $table->decimal('progress_percent', 5, 2)->default(0);
            $table->string('status', 32)->default('active');  // EnrollmentStatus: active, archived
            $table->timestamp('archived_at')->nullable();      // rule 11
            $table->timestamps();

            $table->unique(['learner_id', 'course_id']);
            $table->index(['course_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollments');
        Schema::dropIfExists('learner_group_teacher');
        Schema::dropIfExists('learner_group_learner');
        Schema::dropIfExists('learner_groups');
        Schema::dropIfExists('learners');
    }
};
