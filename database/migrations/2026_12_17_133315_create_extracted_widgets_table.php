<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('extracted_widgets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('media_asset_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('name', 190);
            $table->string('path', 500);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('extracted_widgets');
    }
};
