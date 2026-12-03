<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Brands, institutions, school staff memberships, invitations.
     * See docs/database.md §2.
     */
    public function up(): void
    {
        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('code', 10)->unique(); // outcome-code prefix, e.g. "B"
            $table->timestamps();
        });

        Schema::create('institutions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 190);
            $table->char('country_code', 2);
            $table->foreign('country_code')->references('code')->on('countries');
            $table->string('timezone', 64);                 // IANA, e.g. Asia/Dubai
            $table->string('status', 32)->default('active'); // InstitutionStatus: active, trial, suspended
            $table->date('trial_ends_at')->nullable();
            $table->unsignedInteger('student_seats')->default(0);
            $table->unsignedInteger('teacher_seats')->default(0);
            $table->date('contract_start')->nullable();
            $table->date('contract_end')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index('status');
        });

        // School admins and teachers. Students live in `learners`.
        Schema::create('institution_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('role', 32);                       // InstitutionRole: school_admin, teacher
            $table->string('status', 32)->default('invited'); // UserStatus
            $table->timestamps();

            $table->unique(['institution_id', 'user_id']);
            $table->index(['institution_id', 'role', 'status']); // teacher-seat check (rule 12)
        });

        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->string('email', 190);
            $table->string('invitee_type', 32);        // InviteeType
            $table->nullableMorphs('invitable');       // the row this invitation activates
            $table->foreignId('institution_id')->nullable()->constrained();
            $table->char('token_hash', 64)->unique();  // sha256 of the emailed token
            $table->string('status', 32)->default('pending'); // InvitationStatus
            $table->timestamp('expires_at');           // created_at + 7 days (rule 13)
            $table->unsignedSmallInteger('resent_count')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('invited_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['email', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
        Schema::dropIfExists('institution_members');
        Schema::dropIfExists('institutions');
        Schema::dropIfExists('brands');
    }
};
