<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * School portal · parents page: a school's own list of guardians (with source and a per-school
     * active / disabled status), and one-time link codes a school gives to a student's family.
     */
    public function up(): void
    {
        Schema::create('institution_guardians', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained();
            $table->foreignId('guardian_id')->constrained('users');
            $table->string('source', 16)->default('manual'); // GuardianSource: manual, link_invite, import, link_code
            $table->string('status', 16)->default('active'); // active, disabled (this school only)
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->unique(['institution_id', 'guardian_id']);
            $table->index(['institution_id', 'status']);
        });

        Schema::table('learners', function (Blueprint $table) {
            // One-time code the school hands to the family; a guardian enters it to link this student.
            $table->char('link_code_hash', 64)->nullable()->unique()->after('source');
            $table->timestamp('link_code_expires_at')->nullable()->after('link_code_hash');
        });

        // Guardians already invited from the students page belong to that school's list.
        $rows = DB::table('learner_guardians')
            ->join('learners', 'learners.id', '=', 'learner_guardians.learner_id')
            ->whereNotNull('learner_guardians.guardian_id')
            ->whereNotNull('learners.institution_id')
            ->select('learners.institution_id', 'learner_guardians.guardian_id')
            ->distinct()
            ->get();

        foreach ($rows as $row) {
            DB::table('institution_guardians')->insertOrIgnore([
                'institution_id' => $row->institution_id,
                'guardian_id' => $row->guardian_id,
                'source' => 'link_invite',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('learners', function (Blueprint $table) {
            $table->dropUnique(['link_code_hash']);
            $table->dropColumn(['link_code_hash', 'link_code_expires_at']);
        });
        Schema::dropIfExists('institution_guardians');
    }
};
