<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pinned courses are listed before all others, everywhere courses are listed.
 * «بارق تعلم مدمج» starts pinned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->boolean('is_pinned')->default(false)->after('visible_to_all_schools');
        });

        DB::table('courses')->where('name', 'بارق تعلم مدمج')->update(['is_pinned' => true]);
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->dropColumn('is_pinned');
        });
    }
};
