<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * School identity edited from the portal settings screen. The Arabic name stays in `name`.
     */
    public function up(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->string('name_en', 120)->nullable()->after('name');
            $table->string('logo_disk', 32)->nullable()->after('name_en');
            $table->string('logo_path', 255)->nullable()->after('logo_disk');
            $table->string('logo_file_name', 190)->nullable()->after('logo_path');
            $table->unsignedInteger('logo_size_bytes')->nullable()->after('logo_file_name');
            $table->unsignedInteger('settings_version')->default(0)->after('logo_size_bytes');
        });
    }

    public function down(): void
    {
        Schema::table('institutions', function (Blueprint $table) {
            $table->dropColumn(['name_en', 'logo_disk', 'logo_path', 'logo_file_name', 'logo_size_bytes', 'settings_version']);
        });
    }
};
