<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The badge library (مكتبة الشارات) and the badges learners earned.
     */
    public function up(): void
    {
        Schema::create('badges', function (Blueprint $table) {
            $table->id();
            $table->string('name_ar', 60);
            $table->string('name_en', 60)->nullable();
            $table->string('message_ar', 160);
            $table->string('message_en', 160)->nullable();
            $table->string('image_url', 500)->nullable();
            $table->string('type', 32);                       // BadgeType
            $table->json('visibility');                       // list of BadgeVisibility
            $table->string('status', 16)->default('draft');   // BadgeStatus
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'type']);
            $table->index('name_ar');
        });

        Schema::create('badge_awards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('badge_id')->constrained();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('awarded_by')->nullable()->constrained('users');
            $table->timestamp('awarded_at');
            $table->timestamps();

            $table->index(['badge_id', 'awarded_at']);
            $table->index('learner_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('badge_awards');
        Schema::dropIfExists('badges');
    }
};
