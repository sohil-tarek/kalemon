<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * School requests, support tickets (student-data access), Excel imports,
     * the append-only audit log, and Laravel notifications.
     * See docs/database.md §8.
     */
    public function up(): void
    {
        Schema::create('school_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained();
            $table->foreignId('submitted_by')->constrained('users');
            $table->string('type', 32);                        // SchoolRequestType
            $table->string('title', 190);
            $table->text('details')->nullable();
            $table->ulid('related_lesson_uid')->nullable();
            $table->ulid('related_element_uid')->nullable();
            $table->json('requested_value')->nullable();       // {"teacher_seats":{"from":10,"to":12}}
            $table->string('status', 32)->default('open');     // SchoolRequestStatus
            $table->text('resolution_note')->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users');
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'type']);
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('ticket_no')->unique();    // #482
            $table->foreignId('institution_id')->nullable()->constrained();
            $table->foreignId('learner_id')->nullable()->constrained(); // whose data may be opened (rule 18)
            $table->foreignId('school_request_id')->nullable()->constrained();
            $table->foreignId('opened_by')->constrained('users');
            $table->foreignId('assigned_to')->nullable()->constrained('users');
            $table->text('reason');
            $table->string('status', 32)->default('open');     // TicketStatus: open, closed
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['learner_id', 'status']);
        });

        Schema::create('excel_imports', function (Blueprint $table) {
            $table->id();
            $table->string('goal', 32);                        // ImportGoal
            $table->foreignId('course_id')->nullable()->constrained();
            $table->foreignId('file_media_id')->constrained('media_assets');
            $table->string('status', 32)->default('uploaded'); // ImportStatus
            $table->json('validation_report')->nullable();
            $table->foreignId('resulting_version_id')->nullable()->unique()->constrained('course_versions');
            $table->foreignId('uploaded_by')->constrained('users');
            $table->timestamps();

            $table->index('status');
        });

        // Append-only (rule 19): no updated_at; the model refuses update/delete.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->timestamp('occurred_at', 3)->useCurrent();
            $table->foreignId('actor_id')->nullable()->constrained('users'); // null = system
            $table->string('action', 64);                      // e.g. institution.created
            $table->string('category', 32);                   // AuditCategory
            $table->nullableMorphs('target');
            $table->string('target_label')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();

            $table->index(['category', 'occurred_at']);
            $table->index(['actor_id', 'occurred_at']);
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('excel_imports');
        Schema::dropIfExists('support_tickets');
        Schema::dropIfExists('school_requests');
    }
};
