<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Enums\ElementPhase;
use App\Models\Concerns\Versioned;
use Database\Factories\LessonElementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One piece of lesson content (video, vocabulary, practice …). `data` holds the content-type field values.
 */
#[Fillable(['course_version_id', 'uid', 'status', 'lesson_id', 'content_type_id', 'lesson_outcome_id', 'title', 'phase', 'sort_order', 'data', 'exam_id', 'image_path'])]
class LessonElement extends Model
{
    /** @use HasFactory<LessonElementFactory> */
    use HasFactory, Versioned;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'phase' => ElementPhase::class,
            'sort_order' => 'integer',
            'data' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Lesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    /**
     * @return BelongsTo<ContentType, $this>
     */
    public function contentType(): BelongsTo
    {
        return $this->belongsTo(ContentType::class);
    }

    /**
     * @return BelongsTo<LessonOutcome, $this>
     */
    public function lessonOutcome(): BelongsTo
    {
        return $this->belongsTo(LessonOutcome::class);
    }

    /**
     * @return BelongsTo<Exam, $this>
     */
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    /**
     * @return BelongsToMany<VocabularyItem, $this>
     */
    public function vocabularyItems(): BelongsToMany
    {
        return $this->belongsToMany(VocabularyItem::class, 'element_vocabulary')
            ->withPivot('sort_order')
            ->orderByPivot('sort_order');
    }
}
