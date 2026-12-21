<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A group stays on one course and may cover several divisions of that course.
     * The division uid stays the same across course versions.
     */
    public function up(): void
    {
        Schema::create('learner_group_divisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_group_id')->constrained()->cascadeOnDelete();
            $table->ulid('division_uid');
            $table->unique(['learner_group_id', 'division_uid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learner_group_divisions');
    }
};
