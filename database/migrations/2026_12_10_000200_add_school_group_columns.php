<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * School portal · groups page: permanent / temporary groups (auto-archived after expires_at),
     * archiving, and the teacher's role in a group (one lead, at most one assistant).
     */
    public function up(): void
    {
        Schema::table('learner_groups', function (Blueprint $table) {
            $table->string('duration_type', 16)->default('permanent')->after('teaching_mode'); // GroupDuration
            $table->date('expires_at')->nullable()->after('duration_type');
            $table->timestamp('archived_at')->nullable()->after('expires_at');
            $table->foreignId('created_by')->nullable()->after('archived_at')->constrained('users');

            $table->index(['institution_id', 'archived_at']);
            $table->index(['duration_type', 'expires_at']);
        });

        Schema::table('learner_group_teacher', function (Blueprint $table) {
            $table->string('role', 16)->default('lead'); // GroupTeacherRole: lead, assistant
        });
    }

    public function down(): void
    {
        Schema::table('learner_group_teacher', function (Blueprint $table) {
            $table->dropColumn('role');
        });
        Schema::table('learner_groups', function (Blueprint $table) {
            $table->dropIndex(['institution_id', 'archived_at']);
            $table->dropIndex(['duration_type', 'expires_at']);
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['duration_type', 'expires_at', 'archived_at']);
        });
    }
};
