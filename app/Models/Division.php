<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Enums\ExamScope;
use App\Models\Concerns\Versioned;
use Database\Factories\DivisionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A level, grade or stage of a course version.
 */
#[Fillable(['course_version_id', 'uid', 'status', 'code', 'name', 'sort_order', 'is_visible_to_students', 'image_path'])]
class Division extends Model
{
    /** @use HasFactory<DivisionFactory> */
    use HasFactory, Versioned;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'is_visible_to_students' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<Unit, $this>
     */
    public function units(): HasMany
    {
        return $this->hasMany(Unit::class)->orderBy('sort_order');
    }

    /**
     * @return HasMany<VocabularyItem, $this>
     */
    public function vocabularyItems(): HasMany
    {
        return $this->hasMany(VocabularyItem::class);
    }

    /**
     * The division's exam (at most one per division in the course).
     *
     * @return HasOne<Exam, $this>
     */
    public function exam(): HasOne
    {
        return $this->hasOne(Exam::class, 'division_uid', 'uid')
            ->where('scope', ExamScope::Division);
    }
}
