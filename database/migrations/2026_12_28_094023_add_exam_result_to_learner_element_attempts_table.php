<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A lesson quiz attempt knows its exam and how each question was graded when it was sent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learner_element_attempts', function (Blueprint $table): void {
            $table->foreignId('exam_id')->nullable()->after('element_uid')->constrained()->nullOnDelete();
            $table->json('results')->nullable()->after('payload'); // question id => true | false | null (waits for grading)
        });

        $this->backfillExams();
    }

    public function down(): void
    {
        Schema::table('learner_element_attempts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('exam_id');
            $table->dropColumn('results');
        });
    }

    /**
     * Existing quiz attempts: the exam of their element (its newest version), from the exam link or
     * from the element's exam field.
     */
    private function backfillExams(): void
    {
        $attempts = DB::table('learner_element_attempts')->where('kind', 'quiz')->distinct()->get(['element_uid', 'course_id']);

        foreach ($attempts as $attempt) {
            $element = DB::table('lesson_elements')->where('uid', $attempt->element_uid)->orderByDesc('id')->first(['exam_id', 'content_type_id', 'data']);

            if ($element === null) {
                continue;
            }

            $data = json_decode((string) $element->data, true) ?: [];
            $examId = $element->exam_id ?? DB::table('content_type_fields')
                ->where('content_type_id', $element->content_type_id)
                ->where('data_kind', 'exam')
                ->pluck('field_key')
                ->map(fn (string $key): mixed => $data[$key] ?? null)
                ->first(fn (mixed $value): bool => is_numeric($value));

            if ($examId !== null && DB::table('exams')->where('id', $examId)->where('course_id', $attempt->course_id)->exists()) {
                DB::table('learner_element_attempts')
                    ->where('kind', 'quiz')
                    ->where('element_uid', $attempt->element_uid)
                    ->where('course_id', $attempt->course_id)
                    ->update(['exam_id' => $examId]);
            }
        }
    }
};
