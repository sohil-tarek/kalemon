<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Courses, versions, per-institution enablement, axes.
     * See docs/database.md §4.
     */
    public function up(): void
    {
        Schema::create('courses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brand_id')->constrained();
            $table->string('name', 150);
            $table->string('code', 5)->unique();               // MST, K12, NUR …
            $table->text('description')->nullable();
            $table->string('category', 32);                    // CourseCategory
            $table->string('content_language', 64);
            $table->string('division_type', 32);               // DivisionType
            $table->string('status', 32)->default('under_construction'); // CourseStatus
            $table->boolean('visible_to_all_schools')->default(false);    // rule 9
            // published_version_id / draft_version_id are added below, after course_versions exists.
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('course_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained();
            $table->string('version_number', 10);              // 0.1, 1.0, 1.1
            $table->string('status', 32)->default('draft');    // VersionStatus: draft, published, archived
            $table->foreignId('based_on_version_id')->nullable()->constrained('course_versions');
            $table->string('source', 32)->default('manual');   // VersionSource: manual, excel_import
            $table->text('change_summary')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users');
            $table->timestamp('published_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->unique(['course_id', 'version_number']);
            $table->index(['course_id', 'status']);
        });

        // Circular FK: at most one draft and one published version per course (rule 6).
        Schema::table('courses', function (Blueprint $table) {
            $table->foreignId('published_version_id')->nullable()->after('visible_to_all_schools')
                ->constrained('course_versions')->nullOnDelete();
            $table->foreignId('draft_version_id')->nullable()->after('published_version_id')
                ->constrained('course_versions')->nullOnDelete();
        });

        Schema::create('institution_course', function (Blueprint $table) {
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained();
            $table->boolean('is_enabled')->default(true);
            $table->timestamp('enabled_at')->nullable();
            $table->timestamp('disabled_at')->nullable();      // rule 11: archives enrollments, deletes nothing
            $table->foreignId('enabled_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->primary(['institution_id', 'course_id']);
        });

        // Axes are per course and NOT versioned. In-use axes can only be archived (rule 5).
        Schema::create('axes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained();
            $table->char('code', 1);                           // L, P, R, W, I, T
            $table->string('name', 100);
            $table->string('color', 9)->nullable();            // hex
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('status', 32)->default('active');   // ActiveStatus: active, archived
            $table->timestamps();

            $table->unique(['course_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('axes');
        Schema::dropIfExists('institution_course');
        Schema::table('courses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('draft_version_id');
            $table->dropConstrainedForeignId('published_version_id');
        });
        Schema::dropIfExists('course_versions');
        Schema::dropIfExists('courses');
    }
};
