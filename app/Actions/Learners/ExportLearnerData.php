<?php

namespace App\Actions\Learners;

use App\Enums\AuditCategory;
use App\Models\Learner;
use App\Support\Audit;

/**
 * Everything Kalemon stores about one learner, for a personal-data request (تصدير بياناته).
 * Every export is logged with category `access`.
 */
class ExportLearnerData
{
    /**
     * @return array<string, mixed>
     */
    public function handle(Learner $learner): array
    {
        $learner->load([
            'user', 'guardian', 'country',
            'enrollments.course',
            'examAttempts.exam', 'examAttempts.answers',
            'mastery',
        ]);

        Audit::record('learner.data_exported', AuditCategory::Access, $learner, $learner->name);

        return [
            'exported_at' => now()->toIso8601ZuluString(),
            'learner' => [
                'id' => $learner->id,
                'name' => $learner->name,
                'birth_year' => $learner->birth_year,
                'is_adult' => $learner->is_adult,
                'country' => $learner->country?->name_en,
                'status' => $learner->status->value,
                'last_active_at' => $learner->last_active_at?->toIso8601ZuluString(),
                'created_at' => $learner->created_at?->toIso8601ZuluString(),
            ],
            'account' => $learner->user === null ? null : [
                'email' => $learner->user->email,
                'locale' => $learner->user->locale,
                'two_factor_enabled' => $learner->user->hasTwoFactorEnabled(),
                'created_at' => $learner->user->created_at?->toIso8601ZuluString(),
            ],
            'guardian' => $learner->guardian === null ? null : [
                'name' => $learner->guardian->name,
                'email' => $learner->guardian->email,
            ],
            'enrollments' => $learner->enrollments->map(fn ($enrollment): array => [
                'course' => $enrollment->course->name,
                'status' => $enrollment->status->value,
                'progress_percent' => (float) $enrollment->progress_percent,
                'enrolled_at' => $enrollment->created_at?->toIso8601ZuluString(),
                'archived_at' => $enrollment->archived_at?->toIso8601ZuluString(),
            ])->all(),
            'exam_attempts' => $learner->examAttempts->map(fn ($attempt): array => [
                'exam' => $attempt->exam->title,
                'attempt_no' => $attempt->attempt_no,
                'score' => $attempt->score === null ? null : (float) $attempt->score,
                'passed' => $attempt->passed,
                'started_at' => $attempt->started_at?->toIso8601ZuluString(),
                'submitted_at' => $attempt->submitted_at?->toIso8601ZuluString(),
                'answers' => $attempt->answers->map(fn ($answer): array => [
                    'question_id' => $answer->question_id,
                    'answer' => $answer->answer,
                    'is_correct' => $answer->is_correct,
                ])->all(),
            ])->all(),
            'outcome_mastery' => $learner->mastery->map(fn ($mastery): array => [
                'unit_outcome_uid' => $mastery->unit_outcome_uid,
                'mastery_level' => (float) $mastery->mastery_level,
                'updated_at' => $mastery->updated_at?->toIso8601ZuluString(),
            ])->all(),
        ];
    }
}
