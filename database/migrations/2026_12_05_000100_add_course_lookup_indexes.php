<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lookups by course on the two course pivots. Their primary keys start with the other column,
 * and PostgreSQL does not index foreign keys by itself, so "per course" reads (the course list's
 * institution count and content types, the dashboard's course health) scanned the whole pivot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('institution_course', function (Blueprint $table) {
            $table->index(['course_id', 'is_enabled']);
        });

        Schema::table('content_type_course', function (Blueprint $table) {
            $table->index('course_id');
        });
    }

    public function down(): void
    {
        Schema::table('institution_course', function (Blueprint $table) {
            $table->dropIndex(['course_id', 'is_enabled']);
        });

        Schema::table('content_type_course', function (Blueprint $table) {
            $table->dropIndex(['course_id']);
        });
    }
};
