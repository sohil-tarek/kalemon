<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The school's academic calendar (terms, holidays, weekly days off): «الأسبوع 12 من الفصل»,
     * the «this_term» report period and working-day counts. Empty = the defaults
     * (terms from 1 Sep and 1 Feb, Friday and Saturday off).
     */
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->json('academic_terms')->nullable()->after('level_mastery_threshold');   // [{name, start_date, end_date}]
            $table->json('holidays')->nullable()->after('academic_terms');                 // [{name, start_date, end_date}]
            $table->json('weekend_days')->nullable()->after('holidays');                   // [5, 6] = Friday, Saturday (0 = Sunday)
        });
    }

    public function down(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->dropColumn(['academic_terms', 'holidays', 'weekend_days']);
        });
    }
};
