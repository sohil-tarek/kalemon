<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_types', function (Blueprint $table): void {
            $table->string('image_path', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_types', function (Blueprint $table): void {
            $table->dropColumn('image_path');
        });
    }
};
