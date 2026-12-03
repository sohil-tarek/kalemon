<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kalemon: countries lookup + one users table for every account that can log in
     * (platform staff, school admins/teachers, students, adult learners, guardians).
     * See docs/database.md §1.
     */
    public function up(): void
    {
        Schema::create('countries', function (Blueprint $table) {
            $table->char('code', 2)->primary();   // ISO 3166-1 alpha-2
            $table->string('name_ar', 100);
            $table->string('name_en', 100);
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32);                       // UserType: platform, school, learner, guardian
            $table->string('name', 150)->nullable();          // guardians may have no name
            $table->string('email', 190)->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password')->nullable();           // null until the invitation is accepted
            $table->string('platform_role', 32)->nullable();  // PlatformRole, only for type = platform
            $table->string('status', 32)->default('invited'); // UserStatus: invited, active, suspended
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->string('locale', 5)->default('ar');
            $table->timestamp('last_active_at')->nullable();
            $table->rememberToken();
            $table->timestamps();

            $table->index(['type', 'status']);
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
        Schema::dropIfExists('countries');
    }
};
