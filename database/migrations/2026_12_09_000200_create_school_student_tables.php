<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * School portal · students page: where a student came from, guardian links (many-to-many,
     * by invitation), student imports from a file, and the school an audit row belongs to.
     */
    public function up(): void
    {
        Schema::table('learners', function (Blueprint $table) {
            $table->string('source', 16)->default('manual')->after('status'); // StudentSource: manual, import
        });

        // A guardian ↔ student link. One student may have several guardians and one guardian
        // several students. `guardian_id` is null while only a phone number is known.
        Schema::create('learner_guardians', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guardian_id')->nullable()->constrained('users');
            $table->string('contact', 190);                    // email or phone the link was sent to
            $table->string('contact_type', 8);                 // email, phone
            $table->string('status', 16)->default('invited');  // GuardianLinkStatus: invited, linked
            $table->foreignId('invitation_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('linked_at')->nullable();
            $table->timestamps();

            $table->unique(['learner_id', 'contact']);
            $table->index(['guardian_id', 'status']);
        });

        Schema::create('student_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained();
            $table->foreignId('uploaded_by')->nullable()->constrained('users');
            $table->string('disk', 32);
            $table->string('path');
            $table->string('original_name', 250);
            $table->string('status', 32)->default('uploaded'); // StudentImportStatus
            $table->json('headers');                           // the file's header row
            $table->json('mapping');                           // field => column index
            $table->json('report')->nullable();                // last validation: errors per row
            $table->json('result')->nullable();                // after commit: created / skipped
            $table->timestamps();

            $table->index(['institution_id', 'created_at']);
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->foreignId('institution_id')->nullable()->after('actor_id')->constrained();
            $table->index(['institution_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['institution_id', 'occurred_at']);
            $table->dropConstrainedForeignId('institution_id');
        });
        Schema::dropIfExists('student_imports');
        Schema::dropIfExists('learner_guardians');
        Schema::table('learners', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
