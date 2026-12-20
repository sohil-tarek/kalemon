<?php

namespace App\Models;

use App\Enums\CourseCategory;
use App\Enums\CourseStatus;
use App\Enums\DivisionType;
use Database\Factories\CourseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A course built once by the platform team and shared with schools and learners.
 */
#[Fillable(['brand_id', 'name', 'code', 'description', 'category', 'content_language', 'division_type', 'status', 'visible_to_all_schools', 'is_pinned', 'published_version_id', 'draft_version_id', 'created_by'])]
class Course extends Model
{
    /** @use HasFactory<CourseFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => CourseCategory::class,
            'division_type' => DivisionType::class,
            'status' => CourseStatus::class,
            'visible_to_all_schools' => 'boolean',
            'is_pinned' => 'boolean',
        ];
    }

    /**
     * The order of every course list: pinned courses first, then by name.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ordered(Builder $query): void
    {
        $query->pinnedFirst()->orderBy('courses.name');
    }

    /**
     * Pinned courses before all others; any further sort applies within each group.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function pinnedFirst(Builder $query): void
    {
        $query->orderByDesc('courses.is_pinned');
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<CourseVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(CourseVersion::class);
    }

    /**
     * @return BelongsTo<CourseVersion, $this>
     */
    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class, 'published_version_id');
    }

    /**
     * @return BelongsTo<CourseVersion, $this>
     */
    public function draftVersion(): BelongsTo
    {
        return $this->belongsTo(CourseVersion::class, 'draft_version_id');
    }

    /**
     * @return HasMany<Axis, $this>
     */
    public function axes(): HasMany
    {
        return $this->hasMany(Axis::class)->orderBy('sort_order');
    }

    /**
     * @return BelongsToMany<Institution, $this>
     */
    public function institutions(): BelongsToMany
    {
        return $this->belongsToMany(Institution::class, 'institution_course')
            ->using(InstitutionCourse::class)
            ->withPivot(['is_enabled', 'enabled_at', 'disabled_at', 'enabled_by'])
            ->withTimestamps();
    }

    /**
     * @return BelongsToMany<ContentType, $this>
     */
    public function contentTypes(): BelongsToMany
    {
        return $this->belongsToMany(ContentType::class, 'content_type_course');
    }

    /**
     * @return HasMany<Question, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(Question::class);
    }

    /**
     * @return HasMany<Exam, $this>
     */
    public function exams(): HasMany
    {
        return $this->hasMany(Exam::class);
    }

    /**
     * @return HasMany<Enrollment, $this>
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    public function isArchived(): bool
    {
        return $this->status === CourseStatus::Archived;
    }

    /**
     * Published and online: can be switched on for schools and learners.
     */
    public function isLive(): bool
    {
        return $this->published_version_id !== null && $this->status === CourseStatus::Available;
    }

    /**
     * Has a published version but was taken offline (unpublished).
     */
    public function isOffline(): bool
    {
        return $this->published_version_id !== null && $this->status === CourseStatus::UnderConstruction;
    }
}
