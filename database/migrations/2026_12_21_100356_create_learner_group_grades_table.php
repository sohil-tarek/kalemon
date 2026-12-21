<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A group stays on one course and may cover several school grades (1–12).
     */
    public function up(): void
    {
        Schema::create('learner_group_grades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learner_group_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('grade_level');
            $table->unique(['learner_group_id', 'grade_level']);
        });

        $rows = DB::table('learner_groups')->whereNotNull('grade_level')->get(['id', 'grade_level']);
        foreach ($rows as $row) {
            DB::table('learner_group_grades')->insert([
                'learner_group_id' => $row->id,
                'grade_level' => $row->grade_level,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('learner_group_grades');
    }
};
