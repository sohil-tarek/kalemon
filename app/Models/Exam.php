<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Enums\ExamSelection;
use Database\Factories\ExamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A lesson, unit or division exam drawn from the question bank.
 */
#[Fillable(['course_id', 'title', 'scope', 'division_uid', 'unit_uid', 'lesson_uid', 'selection_method', 'pass_threshold', 'max_attempts', 'time_limit_minutes', 'shuffle_questions', 'counts_toward_mastery', 'status', 'duplicated_from_id', 'created_by'])]
class Exam extends Model
{
    /** @use HasFactory<ExamFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scope' => ExamScope::class,
            'selection_method' => ExamSelection::class,
            'status' => ContentStatus::class,
            'pass_threshold' => 'integer',
            'max_attempts' => 'integer',
            'time_limit_minutes' => 'integer',
            'shuffle_questions' => 'boolean',
            'counts_toward_mastery' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<Exam, $this>
     */
    public function duplicatedFrom(): BelongsTo
    {
        return $this->belongsTo(Exam::class, 'duplicated_from_id');
    }

    /**
     * @return HasMany<ExamOutcomeQuota, $this>
     */
    public function quotas(): HasMany
    {
        return $this->hasMany(ExamOutcomeQuota::class);
    }

    /**
     * @return BelongsToMany<Question, $this>
     */
    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(Question::class, 'exam_questions')
            ->withPivot('sort_order')
            ->orderByPivot('sort_order');
    }

    /**
     * @return HasMany<ExamAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(ExamAttempt::class);
    }

    /**
     * The published questions of an attempt: the manual pick, or the bank questions of the quota outcomes.
     *
     * @return Collection<int, Question>
     */
    public function attemptQuestions(): Collection
    {
        $this->loadMissing(['questions.options', 'quotas']);

        if ($this->selection_method === ExamSelection::Manual) {
            return $this->questions
                ->filter(fn (Question $question): bool => $question->status === ContentStatus::Published)
                ->values();
        }

        return Question::query()
            ->where('course_id', $this->course_id)
            ->where('status', ContentStatus::Published)
            ->whereIn('unit_outcome_uid', $this->quotas->pluck('unit_outcome_uid'))
            ->with('options')
            ->orderBy('id')
            ->get();
    }
}
