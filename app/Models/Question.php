<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Enums\QuestionType;
use Database\Factories\QuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A question-bank item. Points to its lesson outcome by uid, so it survives new versions.
 */
#[Fillable(['course_id', 'lesson_outcome_uid', 'unit_outcome_uid', 'axis_id', 'type', 'mark', 'prompt', 'prompt_audio_media_id', 'prompt_image_media_id', 'explanation', 'explanation_image_media_id', 'status', 'created_by'])]
class Question extends Model
{
    /** @use HasFactory<QuestionFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => QuestionType::class,
            'mark' => 'integer',
            'status' => ContentStatus::class,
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
     * @return BelongsTo<Axis, $this>
     */
    public function axis(): BelongsTo
    {
        return $this->belongsTo(Axis::class);
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function promptAudio(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'prompt_audio_media_id');
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function promptImage(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'prompt_image_media_id');
    }

    /**
     * @return BelongsTo<MediaAsset, $this>
     */
    public function explanationImage(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'explanation_image_media_id');
    }

    /**
     * The stored options in the shape QuestionStructure checks.
     *
     * @return list<array<string, mixed>>
     */
    public function optionsForChecks(): array
    {
        return $this->options()->get()
            ->map(fn (QuestionOption $option): array => [
                ...$option->only(['text', 'media_id', 'is_correct', 'correct_position', 'match_key']),
                'side' => $option->side?->value,
            ])
            ->all();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<QuestionOption, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class)->orderBy('sort_order');
    }

    /**
     * @return BelongsToMany<Exam, $this>
     */
    public function exams(): BelongsToMany
    {
        return $this->belongsToMany(Exam::class, 'exam_questions');
    }
}
