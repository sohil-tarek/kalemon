<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Question stem and explanation are "text and/or image"; matching and drag-and-drop pairs know
 * which option is the first side (الطرف الأول / العنصر) and which the second (الطرف الثاني / المكان).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->text('prompt')->nullable()->change();
            $table->foreignId('prompt_image_media_id')->nullable()->after('prompt_audio_media_id')->constrained('media_assets');
            $table->text('explanation')->nullable()->after('prompt_image_media_id');
            $table->foreignId('explanation_image_media_id')->nullable()->after('explanation')->constrained('media_assets');
        });

        Schema::table('question_options', function (Blueprint $table): void {
            $table->string('side', 8)->nullable()->after('match_key'); // first | second (matching, drag_drop)
        });

        $this->backfillMatchingSides();
    }

    public function down(): void
    {
        Schema::table('question_options', function (Blueprint $table): void {
            $table->dropColumn('side');
        });

        Schema::table('questions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('explanation_image_media_id');
            $table->dropColumn('explanation');
            $table->dropConstrainedForeignId('prompt_image_media_id');
        });
    }

    /**
     * Existing matching pairs: the earlier option of each match key is the first side.
     */
    private function backfillMatchingSides(): void
    {
        $options = DB::table('question_options')
            ->join('questions', 'questions.id', '=', 'question_options.question_id')
            ->where('questions.type', 'matching')
            ->whereNotNull('question_options.match_key')
            ->orderBy('question_options.question_id')
            ->orderBy('question_options.sort_order')
            ->orderBy('question_options.id')
            ->get(['question_options.id', 'question_options.question_id', 'question_options.match_key']);

        $seen = [];

        foreach ($options as $option) {
            $key = $option->question_id.'|'.$option->match_key;
            $side = isset($seen[$key]) ? 'second' : 'first';
            $seen[$key] = true;

            DB::table('question_options')->where('id', $option->id)->update(['side' => $side]);
        }
    }
};
