<?php

namespace App\Models;

use App\Enums\VersionSource;
use App\Enums\VersionStatus;
use Database\Factories\CourseVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A whole-course snapshot. Only the draft version may be edited (rule 6).
 */
#[Fillable(['course_id', 'version_number', 'status', 'based_on_version_id', 'source', 'change_summary', 'published_by', 'published_at', 'created_by'])]
class CourseVersion extends Model
{
    /** @use HasFactory<CourseVersionFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => VersionStatus::class,
            'source' => VersionSource::class,
            'published_at' => 'datetime',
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
     * @return BelongsTo<CourseVersion, $this>
     */
    public function basedOn(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class, 'based_on_version_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<Division, $this>
     */
    public function divisions(): HasMany
    {
        return $this->hasMany(Division::class)->orderBy('sort_order');
    }

    /**
     * @return HasMany<Unit, $this>
     */
    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }

    /**
     * @return HasMany<UnitOutcome, $this>
     */
    public function unitOutcomes(): HasMany
    {
        return $this->hasMany(UnitOutcome::class);
    }

    /**
     * @return HasMany<Lesson, $this>
     */
    public function lessons(): HasMany
    {
        return $this->hasMany(Lesson::class);
    }

    /**
     * @return HasMany<LessonOutcome, $this>
     */
    public function lessonOutcomes(): HasMany
    {
        return $this->hasMany(LessonOutcome::class);
    }

    /**
     * @return HasMany<LessonElement, $this>
     */
    public function lessonElements(): HasMany
    {
        return $this->hasMany(LessonElement::class);
    }

    /**
     * @return HasMany<VocabularyItem, $this>
     */
    public function vocabularyItems(): HasMany
    {
        return $this->hasMany(VocabularyItem::class);
    }

    /**
     * Whether content in this version may be changed.
     */
    public function isEditable(): bool
    {
        return $this->status === VersionStatus::Draft;
    }
}
